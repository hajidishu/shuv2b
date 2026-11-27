<?php

namespace Tests\P1;

use App\Http\Controllers\V1\Admin\Server\V2nodeController;
use App\Http\Controllers\V1\Client\ClientController;
use App\Models\ServerV2node;
use App\Services\LeakProbeService;
use App\Utils\Helper;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EchSubscriptionTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Request::macro('validate', function ($rules) { return app('validator')->make($this->all(), $rules)->validate(); });
        foreach (LeakProbeService::TYPES as $type) {
            DB::getSchemaBuilder()->dropIfExists('v2_server_' . $type);
            DB::getSchemaBuilder()->create('v2_server_' . $type, function (Blueprint $t) {
                $t->increments('id');
                foreach (['name','host','listen_ip','port','protocol','network','flow','server_name','obfs','obfs_password','cipher','encryption','congestion_control','udp_relay_mode'] as $key) $t->string($key)->nullable();
                foreach (['group_id','route_id','tags','tls_settings','network_settings','encryption_settings','trusted_x_forwarded_for','padding_scheme'] as $key) $t->text($key)->nullable();
                foreach (['server_port','sort','show','parent_id','version','insecure','tls','disable_sni','zero_rtt_handshake','up_mbps','down_mbps','created_at','updated_at'] as $key) $t->integer($key)->nullable();
                $t->integer('rate')->default(1);
            });
        }
    }

    public function clients(): array
    {
        return [
            [null, 'NekoBox/Android/1.4.2 (Prefer ClashMeta Format)', 'NekoBox'],
            ['nekobox', 'fixture-client', 'NekoBox'],
            ['v2rayn', 'NekoBox/Android/1.4.2 (Prefer ClashMeta Format)', 'V2rayN'],
            [null, 'v2rayN/7.25.6', 'V2rayN'],
            ['v2rayng', 'fixture-client', 'V2rayNG'],
            ['sing-box', 'fixture-client', 'SingboxOld'],
            [null, 'sing-box 1.11.15', 'SingboxOld'],
            [null, 'sing-box 1.12.12', 'Singbox'],
            [null, 'NekoBox/Android/1.4.2 (Prefer ClashMeta Format)', 'NekoBox', 'vmess'],
            ['v2rayn', 'fixture-client', 'V2rayN', 'vmess'],
            ['sing-box', 'fixture-client', 'SingboxOld', 'vmess'],
            [null, 'sing-box 1.11.15', 'SingboxOld', 'vmess'],
            [null, 'sing-box 1.12.12', 'Singbox', 'vmess'],
            [null, 'NekoBox/PC/4.0.1 (Prefer ClashMeta Format)', 'NekoBoxDesktop'],
            [null, 'NekoBox/PC/4.0.1 (Prefer ClashMeta Format)', 'NekoBoxDesktop', 'vmess'],
        ];
    }

    /** @dataProvider clients */
    public function testStoredLegacyEchReachesTheSelectedClientWithoutChangingNodeKeys($flag, $agent, $format, $protocol = 'vless'): void
    {
        $pair = Helper::generateEchKeyPair('public.example.test');
        $legacy = base64_encode(substr(base64_decode($pair['ech_config']), 2));
        $payload = ['group_id'=>[1], 'name'=>'Legacy ECH node', 'host'=>'node.example.test', 'port'=>443,
            'server_port'=>443, 'protocol'=>$protocol, 'network'=>'tcp', 'tls'=>1, 'flow'=>'', 'rate'=>1, 'show'=>1, 'sort'=>1,
            'disable_sni'=>0, 'zero_rtt_handshake'=>0, 'tls_settings'=>['server_name'=>'inner.example.test',
                'ech'=>'custom', 'ech_server_name'=>'public.example.test', 'ech_config'=>$legacy, 'ech_key'=>$pair['ech_key'],
                'private_key'=>'fixture-private-never-export', 'dns_env'=>'fixture-private-never-export']];
        (new V2nodeController())->save(Request::create('/', 'POST', $payload));
        $stored = ServerV2node::first();
        $payload['name']='Ordinary node'; $payload['sort']=2; $payload['tls_settings']=['server_name'=>'plain.example.test'];
        (new V2nodeController())->save(Request::create('/', 'POST', $payload));
        $payload['name']='Other permission group'; $payload['group_id']=[2];
        (new V2nodeController())->save(Request::create('/', 'POST', $payload));
        $user = $this->user(['group_id'=>1, 'transfer_enable'=>1024, 'uuid'=>'00000000-0000-4000-8000-000000000001']);
        if ($protocol === 'vmess') {
            $public=(new \App\Services\ServerService())->getAvailableV2node($user);
            $this->assertSame('inner.example.test', $public[0]['tlsSettings']['serverName']);
            $this->assertArrayNotHasKey('ech_key', $public[0]['tlsSettings']);
            $this->assertArrayNotHasKey('private_key', $public[0]['tlsSettings']);
            $this->assertArrayNotHasKey('dns_env', $public[0]['tlsSettings']);
        }
        $request = Request::create('/api/v1/client/subscribe', 'GET', $flag === null ? [] : ['flag'=>$flag], [], [], ['HTTP_USER_AGENT'=>$agent]);
        $request->user=$user;
        $response=(new ClientController())->subscribe($request);
        $this->assertSame($format, $request->attributes->get('subscription_audit_format'));
        if ($format === 'NekoBoxDesktop') {
            $links=explode("\r\n", trim(base64_decode($response)));
            $this->assertCount(2, $links);
            $nodes=[];
            foreach ($links as $link) {
                $this->assertStringStartsWith('nekoray://custom#', $link);
                $bean=json_decode(base64_decode(strtr(parse_url($link, PHP_URL_FRAGMENT), '-_', '+/')), true);
                $this->assertSame('internal', $bean['core']);
                $nodes[]=json_decode($bean['cs'], true);
            }
            $this->assertTrue($nodes[0]['tls']['ech']['enabled']);
            $this->assertStringContainsString($pair['ech_config'], str_replace("\n", '', implode("\n", $nodes[0]['tls']['ech']['config'])));
            $this->assertArrayNotHasKey('ech', $nodes[1]['tls']);
            $body=json_encode($nodes);
        } elseif (is_string($response)) {
            $links=explode("\r\n", trim(base64_decode($response)));
            $this->assertCount(2, $links);
            parse_str(parse_url($links[0], PHP_URL_QUERY), $query);
            $this->assertSame($pair['ech_config'], $query['ech']);
            if ($protocol === 'vmess') $plain=json_decode(base64_decode(substr($links[1], 8)), true);
            else parse_str(parse_url($links[1], PHP_URL_QUERY), $plain);
            $this->assertArrayNotHasKey('ech', $plain);
            $body=base64_decode($response);
        } else {
            $body=$response->getContent(); $config=json_decode($body, true);
            if (is_string($config)) $config=json_decode($config, true);
            $nodes=array_values(array_filter($config['outbounds'], fn($node) => $node['type']===$protocol));
            $this->assertCount(2, $nodes);
            $this->assertTrue($nodes[0]['tls']['ech']['enabled']);
            $pem=implode("\n", $nodes[0]['tls']['ech']['config']);
            $this->assertStringContainsString($pair['ech_config'], str_replace("\n", '', $pem));
            $this->assertArrayNotHasKey('ech', $nodes[1]['tls']);
            if ($format==='NekoBox') {
                $this->assertCount(2, $config['outbounds']);
                foreach ($nodes as $node) $this->assertArrayNotHasKey('domain_resolver', $node);
            }
        }
        $this->assertStringNotContainsString('fixture-private-never-export', $body);
        $this->assertStringNotContainsString($pair['ech_key'], $body);
        $this->assertSame($stored->tls_settings, $stored->fresh()->tls_settings);
    }
}
