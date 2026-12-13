<?php

namespace Tests\P1;

use App\Http\Controllers\V1\Admin\Server\V2nodeController;
use App\Http\Controllers\V1\Admin\Server\BatchController;
use App\Http\Controllers\V1\Client\ClientController;
use App\Http\Controllers\V2\Server\ServerController;
use App\Models\ServerV2node;
use App\Services\LeakProbeService;
use App\Services\ServerService;
use App\Services\DatabaseUpgrade;
use App\Services\V2nodeForwarding;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Yaml\Yaml;

class V2nodeTransportTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['v2board.server_token' => 'fixture-v2node-token']);
        Request::macro('validate', function ($rules) {
            return app('validator')->make($this->all(), $rules)->validate();
        });
        $schema = DB::getSchemaBuilder();
        foreach (LeakProbeService::TYPES as $type) {
            $schema->dropIfExists('v2_server_' . $type);
            $schema->create('v2_server_' . $type, function (Blueprint $table) {
                $table->increments('id');
                $table->integer('parent_id')->nullable();
                $table->string('trusted_x_forwarded_for')->nullable();
                foreach (['name', 'host', 'listen_ip', 'port', 'protocol', 'network', 'flow', 'obfs_password',
                    'cipher', 'encryption', 'congestion_control', 'udp_relay_mode'] as $key) $table->string($key)->nullable();
                foreach (['group_id', 'route_id', 'network_settings', 'tls_settings'] as $key) $table->text($key)->nullable();
                foreach (['server_port', 'sort', 'show', 'tls', 'disable_sni', 'zero_rtt_handshake',
                    'up_mbps', 'down_mbps', 'created_at', 'updated_at'] as $key) $table->integer($key)->nullable();
                $table->integer('rate')->default(1);
            });
        }
        $migration = array_values(array_filter(DatabaseUpgrade::statements(file_get_contents(dirname(__DIR__, 2) . '/database/update.sql')),
            fn ($sql) => str_contains($sql, 'ADD `trusted_proxies`')));
        $this->assertCount(1, $migration);
        $upgrade = new DatabaseUpgrade();
        $upgrade->run($migration[0], true);
        $upgrade->run($migration[0], true);
    }

    private function save(array $fields): ServerV2node
    {
        $fields += [
            'name' => 'Fixture', 'group_id' => [1], 'route_id' => [], 'host' => 'node.example.test',
            'listen_ip' => '0.0.0.0', 'port' => 443, 'server_port' => 443, 'protocol' => 'vmess',
            'network' => 'tcp', 'tls' => 0, 'rate' => 1, 'show' => 1,
            'sort' => ServerV2node::count() + 1, 'disable_sni' => 0,
            'zero_rtt_handshake' => 0,
        ];
        (new V2nodeController())->save(Request::create('/', 'POST', $fields));
        return isset($fields['id']) ? ServerV2node::findOrFail($fields['id']) : ServerV2node::latest('id')->firstOrFail();
    }

    private function configResponse(ServerV2node $node, array $params = [], ?string $tag = null)
    {
        $request = Request::create('/api/v2/server/config', 'GET',
            $params + ['node_id' => $node->id, 'token' => 'fixture-v2node-token']);
        if ($tag !== null) $request->headers->set('If-None-Match', $tag);
        return (new ServerController($request))->config($request);
    }

    public function testProxyRangesAreNodeScopedAndChangeOnlyTheOxriftEtag(): void
    {
        $query = ['routing_format' => 'oxrift-v1'];
        $fields = ['network' => 'ws', 'trusted_x_forwarded_for' => ['CF-Connecting-IP', 'X-Forwarded-For']];
        $a = $this->save($fields);
        $b = $this->save($fields + ['trusted_proxies' => ['::1']]);
        $legacy = $this->configResponse($a);
        $this->assertArrayNotHasKey('trusted_proxies', $legacy->getData(true));
        $this->assertSame($fields['trusted_x_forwarded_for'], $legacy->getData(true)['trusted_x_forwarded_for']);
        $before = $this->configResponse($a, $query);
        $this->assertCount(22, $before->getData(true)['trusted_proxies']);
        $this->assertSame(V2nodeForwarding::CLOUDFLARE, $before->getData(true)['trusted_proxies']);
        $this->assertSame(304, $this->configResponse($a, $query, $before->getEtag())->getStatusCode());
        $ranges = ['127.0.0.1', '192.0.2.0/24', '2001:db8::/48'];
        $this->save($fields + ['id' => $a->id, 'trusted_proxies' => [...$ranges, '127.0.0.1']]);
        $after = $this->configResponse($a, $query, $before->getEtag());
        $this->assertSame(200, $after->getStatusCode());
        $this->assertSame($ranges, $after->getData(true)['trusted_proxies']);
        $this->assertSame(['::1'], $this->configResponse($b, $query)->getData(true)['trusted_proxies']);
        $this->assertSame($legacy->getContent(), $this->configResponse($a)->getContent());
        $this->assertSame(304, $this->configResponse($a, [], $legacy->getEtag())->getStatusCode());
        $user = $this->user(['group_id' => 1, 'transfer_enable' => 1024]);
        foreach ((new ServerService())->getAvailableV2node($user) as $server) {
            $this->assertArrayNotHasKey('trusted_proxies', $server);
        }
        $this->save($fields + ['id' => $a->id, 'trusted_proxies' => []]);
        $empty = $this->configResponse($a, $query, $after->getEtag());
        $this->assertSame(200, $empty->getStatusCode());
        $this->assertSame([], $empty->getData(true)['trusted_proxies']);
        $this->save($fields + ['id' => $a->id]);
        $this->assertSame([], $a->fresh()->trusted_proxies);
        $this->save($fields + ['id' => $a->id, 'trusted_proxies' => null]);
        $this->save($fields + ['id' => $a->id]);
        $this->assertNull($a->fresh()->trusted_proxies);
        $this->assertSame([], $this->configResponse($a, $query)->getData(true)['trusted_proxies']);
    }

    public function testForwardingValidationAndBatchCopy(): void
    {
        foreach ([
            'trusted_proxies' => [['0.0.0.0/0'], ['::/0'], ['127.0.0.1:80'], ['::/129'], ['foo.test'],
                ['192.0.2.1/33'], ['::1/'], ['::1/-1'], [123], array_fill(0, 513, '127.0.0.1')],
            'trusted_x_forwarded_for' => [['Bad Header'], ["X-Real-IP\n"], [''], ['Foo:'], [null], array_fill(0, 33, 'X-IP')],
        ] as $key => $cases) {
            foreach ($cases as $invalid) {
                try {
                    $this->save(['network' => 'ws', $key => $invalid]);
                    $this->fail('Invalid ' . $key);
                } catch (ValidationException $e) {
                    $this->assertArrayHasKey($key, $e->errors());
                }
            }
        }
        $this->assertSame(0, ServerV2node::count());
        $node = $this->save(['network' => 'httpupgrade', 'trusted_proxies' => ['::1'],
            'trusted_x_forwarded_for' => ['CF-Connecting-IP', 'X-Forwarded-For', 'cf-connecting-ip']]);
        $this->assertSame(['CF-Connecting-IP', 'X-Forwarded-For'], $node->trusted_x_forwarded_for);
        $nodes = [['id' => $node->id, 'type' => 'v2node']];
        $batch = new BatchController();
        $batch->execute(Request::create('/', 'POST', ['action' => 'copy', 'nodes' => $nodes]));
        $copy = ServerV2node::where('parent_id', $node->id)->firstOrFail();
        $this->assertSame(['::1'], $copy->trusted_proxies);
        $nodes[] = ['id' => $copy->id, 'type' => 'v2node'];
        foreach ([['192.0.2.0/24'], []] as $ranges) {
            $batch->execute(Request::create('/', 'POST', ['action' => 'update', 'nodes' => $nodes,
                'changes' => ['trusted_proxies' => $ranges]]));
            $this->assertSame($ranges, $node->fresh()->trusted_proxies);
            $this->assertSame($ranges, $copy->fresh()->trusted_proxies);
        }
        $tcp = $this->save(['id' => $node->id, 'network_settings' => ['acceptProxyProtocol' => 1], 'trusted_proxies' => ['::1']]);
        $this->assertNull($tcp->trusted_x_forwarded_for);
        $this->assertTrue($tcp->network_settings['acceptProxyProtocol']);
        $off = $this->save(['id' => $node->id, 'network_settings' => ['acceptProxyProtocol' => 'false']]);
        $this->assertFalse($off->network_settings['acceptProxyProtocol']);
        $this->assertNull($off->trusted_proxies);
    }

    public function testBrutalSettingsStaySeparateFromOrdinaryV2nodeAndUserCredentials(): void
    {
        $tuic = ['protocol' => 'tuic', 'tls' => 1, 'congestion_control' => 'bbr'];
        $node = $this->save($tuic);
        $before = $this->configResponse($node);
        $enabled = $before;
        $modern = ['tuic_format' => 'oxrift-v1'];
        foreach ([0.000008, 18.5, 4294967295] as $rate) {
            $this->save($tuic + ['id' => $node->id, 'network_settings' => ['brutal_mbps' => (string)$rate]]);
            $legacy = $this->configResponse($node, ['mkcp_format' => 'oxrift-v1']);
            $this->assertSame($before->getContent(), $legacy->getContent());
            $this->assertSame($before->getEtag(), $legacy->getEtag());
            $enabled = $this->configResponse($node, $modern, $enabled->getEtag());
            $this->assertSame(200, $enabled->getStatusCode());
            $this->assertEquals($rate, $enabled->getData(true)['oxrift_tuic']['brutal_mbps']);
            $this->assertSame('bbr', $enabled->getData(true)['congestion_control']);
            $this->assertSame(304, $this->configResponse($node, $modern, $enabled->getEtag())->getStatusCode());
        }
        $user = $this->user(['group_id' => 1, 'uuid' => '6150df68-2534-47d9-b580-cbda8cf744c3', 'transfer_enable' => 1024]);
        $public = (new ServerService())->getAvailableV2node($user)[0];
        $this->assertNull($public['network_settings']);
        $this->assertSame('bbr', $public['congestion_control']);
        $this->save($tuic + ['id' => $node->id, 'network_settings' => null]);
        $disabled = $this->configResponse($node, $modern, $enabled->getEtag());
        $this->assertSame(200, $disabled->getStatusCode());
        $this->assertSame($before->getContent(), $disabled->getContent());
        $this->assertSame(304, $this->configResponse($node, $modern, $disabled->getEtag())->getStatusCode());
    }

    public function testLegacyConfigSerializesTlsFieldsAsStringsWithoutChangingStoredValues(): void
    {
        foreach ([
            [1, ['reject_unknown_sni' => 0, 'server_name' => 'node.example.test'], ['reject_unknown_sni' => '0']],
            [1, ['reject_unknown_sni' => true], ['reject_unknown_sni' => '1']],
            [2, ['xver' => 1], ['xver' => '1']],
            [2, ['xver' => '2'], ['xver' => '2']],
        ] as [$mode, $settings, $expected]) {
            $node = $this->save(['protocol' => 'vless', 'tls' => $mode, 'tls_settings' => $settings]);
            $stored = $node->tls_settings;
            foreach ([[], ['routing_format' => 'xray']] as $params) {
                $response = $this->configResponse($node, $params);
                $this->assertSame(200, $response->getStatusCode());
                $this->assertSame(array_replace($stored, $expected), $response->getData(true)['tls_settings']);
                $this->assertSame(304, $this->configResponse($node, $params, $response->getEtag())->getStatusCode());
            }
            $oxrift = $this->configResponse($node, ['routing_format' => 'oxrift-v1']);
            $this->assertSame($stored, $oxrift->getData(true)['tls_settings']);
            $this->assertSame($stored, $node->fresh()->tls_settings);
        }
        $this->assertNull($this->configResponse($this->save([]))->getData(true)['tls_settings']);
    }

    public function testMkcpCapabilityAndEtagsAreSpecificToEachNode(): void
    {
        $tcp = $this->save(['network_settings' => ['header' => ['type' => 'http']]]);
        $params = ['network' => 'mkcp', 'network_settings' => [
            'mode' => 'legacy', 'tti' => '25', 'uplinkCapacity' => 0,
            'header' => ['type' => 'wechat-video'], 'seed' => 'test seed',
        ]];
        $node = $this->save($params);
        $this->assertSame('kcp', $node->network);
        $this->assertSame(['mode' => 'legacy', 'mtu' => 1350, 'tti_ms' => 25,
            'uplink_mb_per_sec' => 0, 'downlink_mb_per_sec' => 20, 'cwnd_multiplier' => 1,
            'max_sending_window_bytes' => 2097152, 'seed' => 'test seed', 'header' => 'wechat_video'],
            $node->network_settings);
        foreach ([[], ['tuic_format' => 'oxrift-v1'], ['mkcp_format' => 'unknown']] as $params) {
            $this->assertSame(422, $this->configResponse($node, $params)->getStatusCode());
        }
        $capability = ['mkcp_format' => 'oxrift-v1'];
        $this->assertSame($this->configResponse($tcp)->getContent(), $this->configResponse($tcp, $capability)->getContent());
        $legacy = $this->configResponse($node, $capability);
        $this->assertSame($node->network_settings, $legacy->getData(true)['network_settings']);
        $this->assertSame(304, $this->configResponse($node, $capability, $legacy->getEtag())->getStatusCode());
        $this->save(['id' => $node->id, 'network' => 'kcp', 'network_settings' => ['mode' => 'modern', 'tti_ms' => 30]]);
        $modern = $this->configResponse($node, $capability, $legacy->getEtag());
        $this->assertSame(200, $modern->getStatusCode());
        $this->assertSame('modern', $modern->getData(true)['network_settings']['mode']);
        $this->assertSame(30, $modern->getData(true)['network_settings']['tti_ms']);
        $this->assertArrayNotHasKey('header', $modern->getData(true)['network_settings']);
        $this->assertArrayNotHasKey('seed', $modern->getData(true)['network_settings']);
        $this->assertSame(304, $this->configResponse($node, $capability, $modern->getEtag())->getStatusCode());
    }

    public function testInvalidNodeSettingsAreRejectedBeforeSaving(): void
    {
        $invalid = [];
        foreach ([null, '', 0, -1, true, 0.000007, 4294967296] as $rate) {
            $invalid[] = ['network_settings.brutal_mbps', [
                'protocol' => 'tuic', 'network_settings' => ['brutal_mbps' => $rate],
            ]];
        }
        foreach (['mode' => 'unknown', 'mtu' => 1461, 'tti_ms' => 9, 'uplink_mb_per_sec' => -1,
            'downlink_mb_per_sec' => 1.5, 'cwnd_multiplier' => 33, 'max_sending_window_bytes' => 1000,
            'header' => 'dtls', 'seed' => 'legacy seed', 'unknown' => true] as $key => $value) {
            $invalid[] = ["network_settings.$key", [
                'network' => 'kcp', 'network_settings' => [$key => $value] + ['mode' => 'modern'],
            ]];
        }
        $invalid[] = ['network_settings.uplink_mb_per_sec', ['network' => 'kcp', 'network_settings' => [
            'mode' => 'modern', 'uplink_mb_per_sec' => true,
        ]]];
        $invalid[] = ['network_settings.mode', ['network' => 'kcp']];
        $invalid[] = ['port', ['network' => 'kcp', 'port' => '443-444', 'network_settings' => ['mode' => 'modern']]];
        $invalid[] = ['server_port', ['network' => 'kcp', 'server_port' => 65536, 'network_settings' => ['mode' => 'modern']]];
        $invalid[] = ['tls', ['protocol' => 'trojan', 'tls' => 0, 'network' => 'kcp']];
        $invalid[] = ['tls', ['protocol' => 'vless', 'tls' => 2, 'network' => 'kcp']];
        $invalid[] = ['network', ['protocol' => 'tuic', 'network' => 'kcp']];
        foreach ($invalid as [$key, $fields]) {
            try {
                $this->save($fields);
                $this->fail("Invalid $key was accepted.");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey($key, $exception->errors());
            }
        }
        $this->assertSame(0, ServerV2node::count());
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testSubscriptionsOnlyRenderRepresentableTransports(): void
    {
        File::swap(new \Illuminate\Filesystem\Filesystem());
        if (!class_exists('File')) class_alias(File::class, 'File');
        $pin = str_repeat('ab', 32);
        $this->save(['name' => 'ordinary TCP', 'tls' => 1, 'tls_settings' => ['pinned_peer_cert_sha256' => $pin]]);
        $legacy = $this->save(['name' => 'legacy VMess', 'tls' => 1,
            'tls_settings' => ['server_name' => 'sni.example.test', 'pinned_peer_cert_sha256' => $pin], 'network' => 'kcp',
            'network_settings' => ['mode' => 'legacy', 'seed' => 'demo seed', 'header' => 'wechat_video', 'tti_ms' => 25]]);
        $modern = $this->save(['name' => 'modern VLESS', 'protocol' => 'vless', 'tls' => 1,
            'tls_settings' => ['server_name' => 'vless.example.test'], 'network' => 'kcp',
            'network_settings' => ['mode' => 'modern', 'mtu' => 1320]]);
        $this->save(['name' => 'legacy Trojan', 'protocol' => 'trojan', 'tls' => 1, 'network' => 'kcp',
            'network_settings' => ['mode' => 'legacy']]);
        $this->save(['name' => 'TUIC', 'protocol' => 'tuic', 'tls' => 1, 'congestion_control' => 'new_reno',
            'network_settings' => ['brutal_mbps' => 18.5]]);
        $hidden = $this->save(['name' => 'other group', 'group_id' => [2], 'network' => 'kcp',
            'network_settings' => ['mode' => 'modern']]);
        $user = $this->user(['group_id' => 1, 'uuid' => '6150df68-2534-47d9-b580-cbda8cf744c3', 'transfer_enable' => 1024]);
        $subscribe = function ($flag, array $query = []) use ($user) {
            $request = Request::create('/api/v1/client/subscribe', 'GET', ['flag' => $flag] + $query);
            $request->user = $user;
            return (new ClientController())->subscribe($request);
        };

        foreach (['mihomo', 'verge', 'nyanpasu'] as $flag) {
            $yaml = Yaml::parse($subscribe($flag));
            $proxies = array_column($yaml['proxies'], null, 'name');
            $proxy = $proxies['legacy VMess'];
            $this->assertSame('mkcp', $proxy['network']);
            $this->assertTrue($proxy['tls']);
            $this->assertSame('sni.example.test', $proxy['servername']);
            $this->assertSame($pin, $proxy['fingerprint']);
            $this->assertArrayNotHasKey('skip-cert-verify', $proxy);
            $this->assertArrayNotHasKey('fingerprint', $proxies['ordinary TCP']);
            $this->assertSame(['mtu' => 1350, 'tti' => 25, 'uplink-capacity' => 20,
                'downlink-capacity' => 5, 'header' => 'wechat-video', 'seed' => 'demo seed'], $proxy['mkcp-opts']);
            $this->assertArrayNotHasKey('modern VLESS', $proxies);
            $this->assertArrayNotHasKey('legacy Trojan', $proxies);
            $this->assertArrayNotHasKey('other group', $proxies);
            $this->assertSame('new_reno', $proxies['TUIC']['congestion-controller']);
        }
        $clash = $subscribe('clash');
        foreach (['legacy VMess', 'legacy Trojan', 'modern VLESS'] as $name) {
            $this->assertStringNotContainsString($name, $clash);
        }
        $links = explode("\r\n", trim(base64_decode($subscribe('general'))));
        $this->assertCount(3, $links);
        $vmess = json_decode(base64_decode(substr($links[1], 8)), true);
        $this->assertSame('kcp', $vmess['net']);
        $this->assertSame('wechat-video', $vmess['type']);
        $this->assertSame('demo seed', $vmess['path']);
        $this->assertStringContainsString('congestion_control=new_reno', $links[2]);

        $json = $subscribe('xray', ['node_id' => (string)$modern->id])->getData(true);
        $outbound = $json['outbounds'][0];
        $this->assertSame('modern VLESS', $json['remarks']);
        $this->assertSame('vless', $outbound['protocol']);
        $this->assertSame('mkcp', $outbound['streamSettings']['method']);
        $this->assertSame('tls', $outbound['streamSettings']['security']);
        $this->assertSame(1320, $outbound['streamSettings']['kcpSettings']['mtu']);
        $this->assertArrayNotHasKey('finalmask', $outbound['streamSettings']);
        $legacyConfig = $subscribe('xray', ['node_id' => (string)$legacy->id])->getData(true);
        $this->assertEquals([['type' => 'mkcp-legacy', 'settings' => ['value' => 'demo seed']],
            ['type' => 'mkcp-legacy', 'settings' => ['header' => 'wechat']]],
            $legacyConfig['outbounds'][0]['streamSettings']['finalmask']['udp']);
        try {
            $subscribe('xray', ['node_id' => (string)$hidden->id]);
            $this->fail('Another permission group exported.');
        } catch (HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
    }
}
