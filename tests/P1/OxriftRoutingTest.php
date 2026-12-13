<?php

namespace Tests\P1;

use App\Http\Controllers\V1\Admin\Server\RouteController;
use App\Http\Controllers\V1\Server\UniProxyController;
use App\Http\Controllers\V2\Server\ServerController;
use App\Models\ServerRoute;
use App\Models\ServerV2node;
use App\Models\ServerVmess;
use App\Services\DatabaseUpgrade;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Yaml\Yaml;

class OxriftRoutingTest extends DatabaseTestCase
{
    private const NODE_TOKEN = 'fixture-node-token';
    private const OUTBOUND_PASSWORD = 'fixture-outbound-password';

    protected function setUp(): void
    {
        parent::setUp();
        config(['v2board.server_token' => self::NODE_TOKEN]);
        Request::macro('validate', function ($rules, $messages = [], $attributes = []) {
            return app('validator')->make($this->all(), $rules, $messages, $attributes)->validate();
        });
        $schema = DB::getSchemaBuilder();
        $schema->dropIfExists('v2_server_route');
        $schema->create('v2_server_route', function (Blueprint $table) {
            $table->increments('id');
            $table->string('remarks');
            $table->text('match');
            $table->string('action', 11);
            $table->text('action_value')->nullable();
            $table->integer('created_at')->nullable();
            $table->integer('updated_at')->nullable();
        });
        foreach (['v2node', 'vmess'] as $type) {
            $name = 'v2_server_' . $type;
            $schema->dropIfExists($name);
            $schema->create($name, function (Blueprint $table) {
                $table->increments('id');
                $table->text('route_id')->nullable();
                $table->string('protocol')->default('vless');
                $table->integer('server_port')->default(443);
                $table->integer('created_at')->nullable();
                $table->integer('updated_at')->nullable();
            });
        }
    }

    private function upgrade(): void
    {
        $root = dirname(__DIR__, 2);
        $upgrade = new DatabaseUpgrade();
        $statements = DatabaseUpgrade::statements(file_get_contents($root . '/database/update.sql'));
        $sql = array_values(array_filter($statements, fn ($part) => strpos($part, 'ADD `native_config`') !== false));
        $this->assertCount(1, $sql);
        $upgrade->run($sql[0], true);
        $upgrade->run($sql[0], true);
        $statements = DatabaseUpgrade::statements(file_get_contents($root . '/database/install.sql'));
        foreach ($statements as $statement) {
            if (strpos($statement, 'CREATE TABLE `v2_server_route`') === 0) {
                $upgrade->verify($statement);
                return;
            }
        }
        $this->fail('Route table missing from install.sql.');
    }

    private function policy(): array
    {
        return [
            'schema_version' => 1,
            'outbounds' => [
                'direct' => ['protocol' => 'direct'],
                'block' => ['protocol' => 'reject'],
                'proxy' => [
                    'protocol' => 'shadowsocks',
                    'server' => '127.0.0.1',
                    'port' => 41234,
                    'cipher' => 'chacha20-ietf-poly1305',
                    'password' => self::OUTBOUND_PASSWORD,
                ],
            ],
            'routing' => [
                'rules' => [
                    ['match' => ['domain_suffixes' => ['ads.example.test']], 'outbound' => 'block'],
                    ['match' => ['ip_cidrs' => ['192.0.2.0/24', '2001:db8::/32'], 'network' => 'tcp'], 'outbound' => 'proxy'],
                    ['match' => [], 'outbound' => 'direct'],
                ],
                'default_outbound' => 'direct',
            ],
        ];
    }

    private function save(array $params): void
    {
        $this->assertSame(['data' => true], (new RouteController())->save($this->saveRequest($params)));
    }

    private function saveRequest(array $params): Request
    {
        return Request::create(
            '/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'],
            json_encode($params, JSON_THROW_ON_ERROR)
        );
    }

    private function dns(): array
    {
        return [
            'default_nameserver' => 'office',
            'direct_nameserver' => 'os_dns',
            'proxy_server_nameserver' => 'bootstrap',
            'nameserver' => [
                'os_dns' => 'system',
                'office' => ['address' => 'https://dns.example.test/dns-query?profile=office', 'via' => 'proxy'],
                'bootstrap' => ['address' => 'tcp://[2001:db8::53]', 'via' => 'direct'],
                'dot' => 'tls://dns.example.test:853',
                'lan' => 'udp://192.0.2.53:53',
            ],
            'bootstrap_nameserver' => ['udp://192.0.2.53', 'tcp://[2001:db8::53]:5353'],
            'hosts' => ['app.example.test' => ['192.0.2.10', '2001:db8::10']],
            'rules' => [
                ['domains' => ['office.example.test'], 'nameserver' => 'office'],
                ['domain_suffixes' => ['example.test'], 'domain_keywords' => ['office'],
                    'domain_wildcards' => ['*.example.test'], 'domain_regexes' => ['^dev\.'],
                    'nameserver' => 'lan'],
            ],
            'cache' => ['max_entries' => 0],
        ];
    }

    private function v2(ServerV2node $node, array $params = [], array $headers = [])
    {
        $request = Request::create('/api/v2/server/config', 'GET', $params + [
            'token' => self::NODE_TOKEN, 'node_id' => $node->id,
        ], [], [], $headers);
        try {
            return (new ServerController($request))->config($request);
        } catch (HttpResponseException $e) {
            return $e->getResponse();
        }
    }

    private function v1(ServerVmess $node)
    {
        $request = Request::create('/api/v1/server/UniProxy/config', 'GET', [
            'token' => self::NODE_TOKEN, 'node_id' => $node->id, 'node_type' => 'vmess',
            'routing_format' => ServerRoute::OXRIFT,
        ], [], [], ['HTTP_IF_NONE_MATCH' => 'none']);
        try {
            return (new UniProxyController($request))->config($request);
        } catch (HttpResponseException $e) {
            return $e->getResponse();
        }
    }

    public function testUpgradeAndMixedRoutesPreserveLegacyStructureAndOrder(): void
    {
        $oldAction = '{"protocol":"freedom","settings":{}}';
        DB::table('v2_server_route')->insert([
            'id' => 25, 'remarks' => 'Legacy', 'match' => '[]', 'action' => 'default_out', 'action_value' => $oldAction,
        ]);
        $this->upgrade();
        $this->assertSame(ServerRoute::XRAY, ServerRoute::findOrFail(25)->format);
        $this->assertSame($oldAction, ServerRoute::findOrFail(25)->action_value);
        $this->save(['remarks' => 'Legacy block', 'match' => ['domain:example.test'], 'action' => 'block']);
        $this->save(['remarks' => 'Native', 'format' => ServerRoute::OXRIFT, 'native_config' => $this->policy()]);
        $oxrift = ServerRoute::where('format', ServerRoute::OXRIFT)->firstOrFail();
        $block = ServerRoute::where('remarks', 'Legacy block')->firstOrFail();
        $this->assertSame(ServerRoute::XRAY, $block->format);
        $selected = [$block->id, $oxrift->id, 25];
        $node = ServerV2node::create(['route_id' => $selected]);
        $legacy = ServerVmess::create(['route_id' => $selected]);
        $expected = [
            ['id' => $block->id, 'match' => ['domain:example.test'], 'action' => 'block', 'action_value' => null],
            ['id' => 25, 'match' => [], 'action' => 'default_out', 'action_value' => $oldAction],
        ];
        foreach ([$this->v2($node), $this->v2($node, ['routing_format' => 'xray']), $this->v1($legacy)] as $response) {
            $body = json_decode($response->getContent(), true);
            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame($expected, $body['routes']);
            $this->assertArrayNotHasKey('oxrift_routing', $body);
            $this->assertStringNotContainsString(self::OUTBOUND_PASSWORD, $response->getContent());
        }
        $response = $this->v2($node, ['routing_format' => ServerRoute::OXRIFT]);
        $body = json_decode($response->getContent(), true);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertArrayNotHasKey('routes', $body);
        $this->assertSame($this->policy(), $body['oxrift_routing']);
        $this->assertStringContainsString('"match":{}', $response->getContent());
        $records = new RouteController();
        $list = json_encode($records->fetch(Request::create('/')));
        $this->assertStringNotContainsString(self::OUTBOUND_PASSWORD, $list);
        $detail = $records->fetch(Request::create('/', 'GET', ['id' => $oxrift->id]));
        $this->assertSame(self::OUTBOUND_PASSWORD, $detail['data']['native_config']->outbounds->proxy->password);
    }

    public function testRetainsFormatOnEditAndETagTracksTheSelectedPolicy(): void
    {
        $this->upgrade();
        $policy = $this->policy();
        $this->save(['remarks' => 'Native', 'format' => ServerRoute::OXRIFT, 'native_config' => $policy]);
        $route = ServerRoute::firstOrFail();
        $node = ServerV2node::create(['route_id' => [$route->id]]);
        $params = ['routing_format' => ServerRoute::OXRIFT];
        $response = $this->v2($node, $params);
        $tag = $response->getEtag();
        $this->assertSame('"' . sha1($response->getContent()) . '"', $tag);
        foreach ([$tag, trim($tag, '"')] as $header) {
            $cached = $this->v2($node, $params, ['HTTP_IF_NONE_MATCH' => $header]);
            $this->assertSame(304, $cached->getStatusCode());
            $this->assertSame('', $cached->getContent());
        }
        $policy['routing']['rules'] = array_reverse($policy['routing']['rules']);
        $this->save(['id' => $route->id, 'remarks' => 'Modified', 'native_config' => $policy]);
        $this->assertSame(ServerRoute::OXRIFT, $route->fresh()->format);
        $changed = $this->v2($node, $params, ['HTTP_IF_NONE_MATCH' => $tag]);
        $this->assertSame(200, $changed->getStatusCode());
        $this->assertNotSame($tag, $changed->getEtag());
        $this->assertSame($policy, json_decode($changed->getContent(), true)['oxrift_routing']);
    }

    public function testIncompatibleRoutesAreExplicitAndUnassignedNodesHaveNoRouting(): void
    {
        $this->upgrade();
        $this->save(['remarks' => 'First', 'format' => ServerRoute::OXRIFT, 'native_config' => $this->policy()]);
        $this->save(['remarks' => 'Second', 'format' => ServerRoute::OXRIFT, 'native_config' => $this->policy()]);
        $this->save(['remarks' => 'Legacy', 'match' => ['example.test'], 'action' => 'block']);
        $native = ServerRoute::where('format', ServerRoute::OXRIFT)->pluck('id')->all();
        $xray = ServerRoute::where('format', ServerRoute::XRAY)->firstOrFail()->id;
        $params = ['routing_format' => ServerRoute::OXRIFT];
        $node = ServerV2node::create(['route_id' => []]);
        foreach ([$this->v2($node), $this->v2($node, $params)] as $response) {
            $this->assertSame(200, $response->getStatusCode());
            $body = json_decode($response->getContent(), true);
            $this->assertArrayNotHasKey('routes', $body);
            $this->assertArrayNotHasKey('oxrift_routing', $body);
        }
        $this->assertSame(400, $this->v2($node, ['routing_format' => 'other'])->getStatusCode());
        $node->update(['route_id' => $native]);
        $combined = $this->v2($node, $params);
        $this->assertSame(200, $combined->getStatusCode());
        $this->assertCount(6, $combined->getData(true)['oxrift_routing']['routing']['rules']);
        $node->update(['route_id' => [$native[0]]]);
        $response = $this->v2($node);
        $this->assertSame(409, $response->getStatusCode());
        $this->assertStringContainsString('Node ' . $node->id, $response->getContent());
        $this->assertSame(409, $this->v1(ServerVmess::create(['route_id' => [$native[0]]]))->getStatusCode());
        $node->update(['route_id' => [$xray]]);
        $this->assertSame(409, $this->v2($node, $params)->getStatusCode());
    }

    public function testCombinesSectionsInBindingOrderAndKeepsTheOriginalYaml(): void
    {
        $this->upgrade();
        $fragments = [
            'routing' => "routing:\n  default_outbound: direct\n  rules:\n    - match: { domains: [first.example.test] }\n      outbound: office",
            'dns' => "dns:\n  default_nameserver: office\n  nameserver:\n    office: { address: 'https://dns.example.test/dns-query', via: office }",
            'outbounds' => "outbounds:\n  office: { protocol: direct }",
            'geodata' => "geodata:\n  geoip: { url: 'https://data.example.test/geoip.dat' }",
        ];
        $controller = new RouteController();
        $ids = [];
        foreach ($fragments as $section => $yaml) {
            $this->assertSame([], $controller->diagnose($this->saveRequest(['native_config' => $yaml]))['data']);
            $this->save([
                'remarks' => $section, 'format' => ServerRoute::OXRIFT,
                'native_config' => $yaml,
            ]);
            $ids[$section] = ServerRoute::where('remarks', $section)->firstOrFail()->id;
            $detail = $controller->fetch(Request::create('/', 'GET', ['id' => $ids[$section]]))['data'];
            $this->assertSame($section, $detail['section']);
            $this->assertSame($yaml, $detail['native_config_yaml']);
        }
        $this->save([
            'remarks' => 'extra', 'format' => ServerRoute::OXRIFT, 'section' => 'routing',
            'native_config' => "routing:\n  rules:\n    - match: { domains: [second.example.test] }\n      outbound: direct",
        ]);
        $extra = ServerRoute::where('remarks', 'extra')->firstOrFail()->id;
        $query = ['routing_format' => ServerRoute::OXRIFT, 'dns_format' => ServerRoute::OXRIFT];
        $node = ServerV2node::create(['route_id' => [$extra, ...array_values($ids)]]);
        $response = $this->v2($node, $query);
        $body = $response->getData(true)['oxrift_routing'];
        $this->assertSame(1, $body['schema_version']);
        $this->assertSame(['direct', 'office'], array_column($body['routing']['rules'], 'outbound'));
        $this->assertSame('direct', $body['outbounds']['direct']['protocol']);
        $this->assertSame('office', $body['dns']['nameserver']['office']['via']);
        $this->assertSame('https://data.example.test/geoip.dat', $body['geodata']['geoip']['url']);
        $this->assertSame(304, $this->v2($node, $query, ['HTTP_IF_NONE_MATCH' => $response->getEtag()])->getStatusCode());
        $node->update(['route_id' => [...array_values($ids), $extra]]);
        $this->assertNotSame($response->getEtag(), $this->v2($node, $query)->getEtag());
    }

    public function testFreeformYamlWithSniffComposesWithoutASectionSelector(): void
    {
        $this->upgrade();
        $controller = new RouteController();
        $yaml = <<<'YAML'
# Shared DNS and sniffing
dns:
  default_nameserver: local
  nameserver: { local: system }
routing:
  sniff:
    enabled: true
    only_missing_domain: false
    mode: route_only
    timeout: 100ms
    protocols: { http: [80, '8000-8080'], tls: [443], quic: [443] }
    skip_destination_cidrs: [192.0.2.0/24, '2001:db8::/32']
YAML;
        $rules = <<<'YAML'
outbounds:
  block: { protocol: reject }
routing:
  rules:
    - match:
        and:
          - sniffed_protocols: [tls, quic]
          - or:
              - { domain_source: sni, domain_suffixes: [example.test] }
              - not: { domain_source: original, domains: [other.test] }
      outbound: block
YAML;
        foreach ([$yaml, $rules] as $index => $text) {
            $this->assertSame([], $controller->diagnose($this->saveRequest(['native_config' => $text]))['data']);
            $this->save(['remarks' => "part-$index", 'format' => ServerRoute::OXRIFT, 'native_config' => $text]);
        }
        $ids = ServerRoute::orderBy('id')->pluck('id')->all();
        $query = ['routing_format' => ServerRoute::OXRIFT, 'dns_format' => ServerRoute::OXRIFT];
        $node = ServerV2node::create(['route_id' => [$ids[0]]]);
        $single = $this->v2($node, $query)->getData(true)['oxrift_routing'];
        $this->assertSame(1, $single['schema_version']);
        $this->assertSame('direct', $single['routing']['default_outbound']);
        $this->assertSame('direct', $single['outbounds']['direct']['protocol']);
        $this->assertSame('system', $single['dns']['nameserver']['local']);
        $this->assertSame($yaml, $controller->fetch(Request::create('/', 'GET', ['id' => $ids[0]]))['data']['native_config_yaml']);
        $node->update(['route_id' => $ids]);
        $before = $this->v2($node, $query);
        $combined = $before->getData(true)['oxrift_routing'];
        $this->assertSame(Yaml::parse($yaml)['routing']['sniff'], $combined['routing']['sniff']);
        $this->assertSame(Yaml::parse($rules)['routing']['rules'], $combined['routing']['rules']);
        $this->assertSame('reject', $combined['outbounds']['block']['protocol']);
        $this->save(['id' => $ids[0], 'remarks' => 'updated', 'native_config' => str_replace('100ms', '5s', $yaml)]);
        $changed = $this->v2($node, $query, ['HTTP_IF_NONE_MATCH' => $before->getEtag()]);
        $this->assertSame(200, $changed->getStatusCode());
        $this->assertSame('5s', $changed->getData(true)['oxrift_routing']['routing']['sniff']['timeout']);
        try {
            $this->save(['id' => $ids[1], 'remarks' => 'conflict', 'native_config' => "routing:\n  sniff: { enabled: false }"]);
            $this->fail('Different sniff configurations must not be merged.');
        } catch (ValidationException $error) {
            $this->assertStringContainsString('routing.sniff', $error->errors()['native_config'][0]);
        }
        $this->assertSame($changed->getEtag(), $this->v2($node, $query)->getEtag());
    }

    public function testSniffDiagnosticsAreAdvisoryAndLocateNestedSelectors(): void
    {
        $this->upgrade();
        $policy = $this->policy();
        $policy['routing']['sniff'] = [
            'enabled' => true, 'inbounds' => ['v2node/mock/1'], 'timeout' => '5000ms',
            'mode' => 'override_destination', 'protocols' => ['http' => [80, '8080']],
        ];
        $policy['routing']['rules'][0]['match']['domain_source'] = 'http_host';
        $controller = new RouteController();
        $this->assertSame([], $controller->diagnose($this->saveRequest(['native_config' => $policy]))['data']);
        $policy['routing']['sniff'] = [
            'timeout' => '5001ms', 'inbounds' => 'not-a-list', 'mode' => 'other',
            'protocols' => ['http' => [], 'tls' => [0, '8-1', 65536]], 'skip_destination_cidrs' => ['::/129'],
        ];
        $policy['routing']['rules'][0]['match'] = ['not' => ['or' => [
            ['domain_source' => 'sni'], ['sniffed_protocols' => ['udp']], ['domain_source' => 'other'],
        ]]];
        $issues = $controller->diagnose($this->saveRequest(['native_config' => $policy]))['data'];
        $paths = array_map(fn ($issue) => implode('.', $issue['path']), $issues);
        foreach (['timeout', 'inbounds', 'mode', 'protocols.http', 'protocols.tls.0', 'protocols.tls.1',
                  'protocols.tls.2', 'skip_destination_cidrs.0'] as $key) {
            $this->assertContains('routing.sniff.' . $key, $paths);
        }
        foreach (['0.domain_source', '1.sniffed_protocols.0', '2.domain_source'] as $key) {
            $this->assertContains('routing.rules.0.match.not.or.' . $key, $paths);
        }
        $this->save(['remarks' => 'advisory', 'format' => ServerRoute::OXRIFT, 'native_config' => $policy]);
        $node = ServerV2node::create(['route_id' => [ServerRoute::firstOrFail()->id]]);
        $this->assertSame($policy, $this->v2($node, ['routing_format' => ServerRoute::OXRIFT])->getData(true)['oxrift_routing']);
    }

    public function testDnsOnlyCompositionAndConflictingNamedValues(): void
    {
        $this->upgrade();
        foreach (['system', 'tcp://192.0.2.53'] as $address) {
            $this->save([
                'remarks' => $address, 'format' => ServerRoute::OXRIFT, 'section' => 'dns',
                'native_config' => "dns:\n  default_nameserver: local\n  nameserver:\n    local: '{$address}'",
            ]);
        }
        $ids = ServerRoute::orderBy('id')->pluck('id')->all();
        $query = ['routing_format' => ServerRoute::OXRIFT, 'dns_format' => ServerRoute::OXRIFT];
        $node = ServerV2node::create(['route_id' => [$ids[0]]]);
        $single = $this->v2($node, $query)->getData(true)['oxrift_routing'];
        $this->assertSame('direct', $single['routing']['default_outbound']);
        $this->assertSame(['protocol' => 'direct'], $single['outbounds']['direct']);
        $node->update(['route_id' => $ids]);
        $rejected = $this->v2($node, $query);
        $this->assertSame(409, $rejected->getStatusCode());
        $this->assertStringContainsString('dns.nameserver.local', $rejected->getData(true)['message']);
        $this->assertStringNotContainsString('192.0.2.53', $rejected->getContent());

        try {
            \App\Services\OxriftRouteComposition::validateBinding($ids);
            $this->fail('Accepted conflicting DNS bindings.');
        } catch (ValidationException $error) {
            $this->assertStringContainsString('dns.nameserver.local', $error->errors()['route_id'][0]);
        }

        $request = [
            'id' => $ids[1], 'remarks' => 'Shared DNS', 'section' => 'dns',
            'native_config' => "dns:\n  default_nameserver: local\n  nameserver:\n    local: system",
        ];
        $this->save($request);
        $effective = $this->v2($node, $query);
        $this->assertSame(200, $effective->getStatusCode());
        $request['native_config'] = str_replace('local: system', 'local: tcp://192.0.2.53', $request['native_config']);
        try {
            (new RouteController())->save($this->saveRequest($request));
            $this->fail('Saved a change that conflicts on an assigned node.');
        } catch (ValidationException $error) {
            $this->assertStringContainsString('dns.nameserver.local', $error->errors()['native_config'][0]);
        }
        $this->assertSame($effective->getEtag(), $this->v2($node, $query)->getEtag());
    }

    public function testDeletingLastXrayRouteLeavesLegacyConfigurationAvailable(): void
    {
        $this->upgrade();
        foreach (['First', 'Second'] as $name) {
            $this->save(['remarks' => $name, 'match' => ['example.test'], 'action' => 'block']);
        }
        [$first, $second] = ServerRoute::orderBy('id')->pluck('id')->all();
        $node = ServerV2node::create(['route_id' => [$second, $first]]);
        $legacy = ServerVmess::create(['route_id' => [$second, $first]]);
        $controller = new RouteController();

        $before = $this->v2($node);
        $this->assertSame([$second, $first], array_column($before->getData(true)['routes'], 'id'));
        $controller->drop(Request::create('/', 'POST', ['id' => $second]));
        $remaining = $this->v2($node);
        $this->assertSame(200, $remaining->getStatusCode());
        $this->assertSame([$first], array_column($remaining->getData(true)['routes'], 'id'));

        $controller->drop(Request::create('/', 'POST', ['id' => $first]));
        $this->assertSame([$second, $first], $node->fresh()->route_id);
        $response = $this->v2($node, [], ['HTTP_IF_NONE_MATCH' => $remaining->getEtag()]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([], $response->getData(true)['routes']);
        $this->assertNotSame($remaining->getEtag(), $response->getEtag());
        $this->assertSame(304, $this->v2($node, [], ['HTTP_IF_NONE_MATCH' => $response->getEtag()])->getStatusCode());
        $legacyResponse = $this->v1($legacy);
        $this->assertSame(200, $legacyResponse->getStatusCode());
        $this->assertSame([], $legacyResponse->getData(true)['routes']);
        $this->assertSame(409, $this->v2($node, ['routing_format' => ServerRoute::OXRIFT])->getStatusCode());
    }


    public function testSemanticIssuesAreLocatedAndDoNotPreventSavingOrDelivery(): void
    {
        $this->upgrade();
        $policy = $this->policy();
        $policy['routing']['rules'][0]['match']['ip_cidrs'] = ['192.0.2.1/33'];
        $policy['routing']['rules'][0]['match']['domains'] = 'example.test';
        $policy['routing']['rules'][0]['match']['network'] = 'icmp';
        $policy['routing']['rules'][0]['outbound'] = 'missing';
        $policy['routing']['default_outbound'] = 'missing';
        $policy['outbounds']['proxy']['port'] = 65536;
        $policy['outbounds']['proxy']['future_field'] = 'preserve me';
        $policy['outbounds']['edge.with.dot'] = ['protocol' => 'vless', 'server' => 'example.test', 'port' => 0];
        $controller = new RouteController();
        $issues = $controller->diagnose($this->saveRequest(['native_config' => $policy]))['data'];
        $this->assertSame(0, ServerRoute::count());
        foreach ([
            [['routing', 'rules', 0, 'match', 'ip_cidrs', 0], 'error'],
            [['routing', 'rules', 0, 'match', 'domains'], 'error'],
            [['routing', 'rules', 0, 'match', 'network'], 'error'],
            [['routing', 'rules', 0, 'outbound'], 'error'],
            [['routing', 'default_outbound'], 'error'],
            [['outbounds', 'proxy', 'port'], 'error'],
            [['outbounds', 'proxy', 'future_field'], 'warning'],
            [['outbounds', 'edge.with.dot', 'port'], 'error'],
        ] as [$path, $severity]) {
            $issue = array_values(array_filter($issues, fn ($issue) => $issue['path'] === $path))[0] ?? null;
            $this->assertNotNull($issue, json_encode($path));
            $this->assertSame($severity, $issue['severity']);
        }

        $this->save(['remarks' => 'With warnings', 'format' => ServerRoute::OXRIFT, 'native_config' => $policy]);
        $route = ServerRoute::firstOrFail();
        $node = ServerV2node::create(['route_id' => [$route->id]]);
        $response = $this->v2($node, ['routing_format' => ServerRoute::OXRIFT]);
        $this->assertSame($policy, json_decode($response->getContent(), true)['oxrift_routing']);
    }


    public function testDiagnosticsDoNotExposeOutboundCredentialsOrModifyExistingPolicies(): void
    {
        $this->upgrade();
        $this->save(['remarks' => 'Valid', 'format' => ServerRoute::OXRIFT, 'native_config' => $this->policy()]);
        $route = ServerRoute::firstOrFail();
        $node = ServerV2node::create(['route_id' => [$route->id]]);
        $params = ['routing_format' => ServerRoute::OXRIFT];
        $before = $this->v2($node, $params);
        $policy = $this->policy();
        $policy['outbounds']['proxy']['security'] = ['type' => 'tls', 'ca_file' => 'fixture-private-path'];
        $issues = (new RouteController())->diagnose($this->saveRequest(['native_config' => $policy]))['data'];
        $this->assertSame(['outbounds', 'proxy', 'security', 'ca_file'], $issues[0]['path']);
        $this->assertStringNotContainsString('fixture-private-path', json_encode($issues));
        $this->assertStringNotContainsString(self::OUTBOUND_PASSWORD, json_encode($issues));
        $after = $this->v2($node, $params);
        $this->assertSame($before->getContent(), $after->getContent());
        $this->assertSame($before->getEtag(), $after->getEtag());
    }

    public function testYamlEditorRoundTripsStoredPolicyAndKeepsRejectedEditsOutOfNodeConfig(): void
    {
        $this->upgrade();
        $yaml = <<<'YAML'
# 保存后保留注释和缩进
schema_version: 1
outbounds:
  direct: { protocol: direct }
  proxy:
    protocol: shadowsocks
    server: 127.0.0.1
    port: 41234
    cipher: chacha20-ietf-poly1305
    password: "  123 # fixture  "
routing:
  default_outbound: proxy
  rules:
    - match: { domain_suffixes: [example.test] }
      outbound: proxy
    - match: {}
      outbound: direct
YAML;
        $this->save(['remarks' => 'YAML', 'format' => ServerRoute::OXRIFT, 'native_config' => $yaml]);
        $route = ServerRoute::firstOrFail();
        $node = ServerV2node::create(['route_id' => [$route->id]]);
        $params = ['routing_format' => ServerRoute::OXRIFT];
        $before = $this->v2($node, $params);
        $body = json_decode($before->getContent());
        $this->assertSame('  123 # fixture  ', $body->oxrift_routing->outbounds->proxy->password);
        $this->assertSame(['proxy', 'direct'], array_column($body->oxrift_routing->routing->rules, 'outbound'));
        $this->assertStringContainsString('"match":{}', $before->getContent());

        $controller = new RouteController();
        $detail = $controller->fetch(Request::create('/', 'GET', ['id' => $route->id]))['data'];
        $this->assertIsObject($detail['native_config']);
        $this->assertSame($yaml, $detail['native_config_yaml']);
        $list = $controller->fetch(Request::create('/'))['data'][0];
        $this->assertArrayNotHasKey('native_config_yaml', $list);

        $this->save(['id' => $route->id, 'remarks' => 'YAML edit', 'native_config' => $detail['native_config_yaml']]);
        $this->assertSame($before->getEtag(), $this->v2($node, $params)->getEtag());
        foreach ([
            str_replace('password: "  123 # fixture  "', 'password: [secret-fixture', $yaml),
            '- invalid-root',
            "schema_version: 1\nschema_version: 2",
        ] as $invalid) {
            try {
                $controller->save(Request::create('/', 'POST', [
                    'id' => $route->id, 'remarks' => 'Rejected', 'native_config' => $invalid,
                ]));
                $this->fail('Accepted invalid YAML edit.');
            } catch (ValidationException $e) {
                $this->assertSame(422, $e->status);
                $this->assertStringNotContainsString('secret-fixture', $e->errors()['native_config'][0]);
            }
            $this->assertSame($before->getContent(), $this->v2($node, $params)->getContent());
        }
    }

    public function testDnsYamlRoundTripAndCapabilityScopedEtags(): void
    {
        $this->upgrade();
        $policy = $this->policy() + ['dns' => $this->dns()];
        $this->save(['remarks' => 'DNS policy', 'format' => ServerRoute::OXRIFT, 'native_config' => Yaml::dump($policy, 8)]);
        $native = ServerRoute::where('format', ServerRoute::OXRIFT)->firstOrFail();
        $this->save(['remarks' => 'Xray DNS', 'match' => ['domain:example.test'], 'action' => 'dns', 'action_value' => '192.0.2.53']);
        $xray = ServerRoute::where('format', ServerRoute::XRAY)->firstOrFail();
        $node = ServerV2node::create(['route_id' => [$native->id, $xray->id]]);
        $legacy = ServerVmess::create(['route_id' => [$native->id, $xray->id]]);
        $oldParams = ['routing_format' => ServerRoute::OXRIFT];
        $newParams = $oldParams + ['dns_format' => ServerRoute::OXRIFT];
        $xrayResponse = $this->v2($node);
        $routes = json_decode($xrayResponse->getContent(), true)['routes'];
        $this->assertSame([
            ['id' => $xray->id, 'match' => ['domain:example.test'], 'action' => 'dns', 'action_value' => '192.0.2.53'],
        ], $routes);
        $this->assertSame($routes, json_decode($this->v1($legacy)->getContent(), true)['routes']);
        $oldResponse = $this->v2($node, $oldParams);
        $this->assertArrayNotHasKey('dns', json_decode($oldResponse->getContent(), true)['oxrift_routing']);
        $newResponse = $this->v2($node, $newParams);
        $body = json_decode($newResponse->getContent());
        $this->assertIsObject($body->oxrift_routing->dns->nameserver);
        $this->assertIsObject($body->oxrift_routing->dns->hosts);
        $this->assertIsObject($body->oxrift_routing->dns->cache);
        $this->assertIsArray($body->oxrift_routing->dns->rules);
        $this->assertSame($policy, json_decode($newResponse->getContent(), true)['oxrift_routing']);
        $this->assertNotSame($oldResponse->getEtag(), $newResponse->getEtag());
        $controller = new RouteController();
        $detail = $controller->fetch(Request::create('/', 'GET', ['id' => $native->id]))['data'];
        $this->assertSame($policy, Yaml::parse($detail['native_config_yaml']));
        $this->assertArrayNotHasKey('native_config_yaml', $controller->fetch(Request::create('/'))['data'][0]);

        $policy['dns']['nameserver']['lan'] = 'udp://192.0.2.54:53';
        $this->save(['id' => $native->id, 'remarks' => 'DNS update', 'native_config' => Yaml::dump($policy, 8)]);
        $newTag = $newResponse->getEtag();
        $updated = $this->v2($node, $newParams, ['HTTP_IF_NONE_MATCH' => $newTag]);
        $this->assertSame(200, $updated->getStatusCode());
        $this->assertNotSame($newTag, $updated->getEtag());
        $this->assertSame($policy, json_decode($updated->getContent(), true)['oxrift_routing']);
        $this->assertSame(304, $this->v2($node, $oldParams, ['HTTP_IF_NONE_MATCH' => $oldResponse->getEtag()])->getStatusCode());
        $this->assertSame(304, $this->v2($node, [], ['HTTP_IF_NONE_MATCH' => $xrayResponse->getEtag()])->getStatusCode());
        $this->assertSame(400, $this->v2($node, $oldParams + ['dns_format' => 'other'])->getStatusCode());
        $this->assertSame(400, $this->v2($node, $oldParams + ['dns_format' => ''])->getStatusCode());
        $this->assertSame(200, $this->v2($node, ['dns_format' => 'other'])->getStatusCode());

        unset($policy['dns']);
        $this->save(['id' => $native->id, 'remarks' => 'Inherit DNS', 'native_config' => Yaml::dump($policy, 8)]);
        $removed = $this->v2($node, $newParams, ['HTTP_IF_NONE_MATCH' => $updated->getEtag()]);
        $this->assertSame(200, $removed->getStatusCode());
        $this->assertSame($oldResponse->getEtag(), $removed->getEtag());
        $this->assertSame($policy, json_decode($removed->getContent(), true)['oxrift_routing']);
    }


    public function testDnsAdvisoriesAndNewProtocolsPreserveTheSubmittedPolicy(): void
    {
        $this->upgrade();
        $policy = $this->policy() + ['dns' => $this->dns()];
        $policy['dns']['nameserver']['doh3'] = 'h3://dns.example.test/dns-query';
        $policy['dns']['nameserver']['doq'] = 'quic://dns.example.test';
        $policy['dns']['fallback_nameserver'] = ['doh3', 'doq'];
        $policy['routing']['resolve_destination'] = true;
        $policy['routing']['rules'][1]['match']['geoip'] = ['private'];
        $policy['geodata'] = ['geoip' => ['url' => 'https://data.example.test/geoip.dat']];
        $controller = new RouteController();
        $this->assertSame([], $controller->diagnose($this->saveRequest(['native_config' => $policy]))['data']);

        $policy['dns']['nameserver']['doh3'] = 'h3://dns.example.test';
        $policy['dns']['nameserver']['doq'] = 'quic://dns.example.test:53';
        $policy['dns']['default_nameserver'] = 'missing';
        $issues = $controller->diagnose($this->saveRequest(['native_config' => $policy]))['data'];
        $this->assertSame([
            ['dns', 'nameserver', 'doh3'],
            ['dns', 'nameserver', 'doq'],
            ['dns', 'default_nameserver'],
        ], array_column($issues, 'path'));
        $this->save(['remarks' => 'DNS with advisories', 'format' => ServerRoute::OXRIFT, 'native_config' => $policy]);
        $node = ServerV2node::create(['route_id' => [ServerRoute::firstOrFail()->id]]);
        $full = $this->v2($node, ['routing_format' => ServerRoute::OXRIFT, 'dns_format' => ServerRoute::OXRIFT]);
        $this->assertSame($policy, json_decode($full->getContent(), true)['oxrift_routing']);
        $old = $this->v2($node, ['routing_format' => ServerRoute::OXRIFT]);
        $this->assertArrayNotHasKey('dns', json_decode($old->getContent(), true)['oxrift_routing']);
    }

    public function testDnsContainersAndDottedDomainsSurviveYamlAndJsonRoundTrips(): void
    {
        $this->upgrade();
        $policy = $this->policy();
        $dnsYaml = <<<'YAML'
dns:
  default_nameserver: "0"
  nameserver: {"0": system}
  hosts: {}
  cache: {}
  bootstrap_nameserver: []
  rules:
    - domains: ["Example.org."]
      domain_regexes: ["."]
      nameserver: "0"
    - domain_suffixes: ["example.org."]
      nameserver: "0"
YAML;
        $yaml = Yaml::dump($policy, 8, 2) . $dnsYaml;
        $this->save(['remarks' => 'Typed DNS', 'format' => ServerRoute::OXRIFT, 'native_config' => $yaml]);
        $route = ServerRoute::firstOrFail();
        $node = ServerV2node::create(['route_id' => [$route->id]]);
        $query = ['routing_format' => ServerRoute::OXRIFT, 'dns_format' => ServerRoute::OXRIFT];
        $before = $this->v2($node, $query);
        $dns = json_decode($before->getContent())->oxrift_routing->dns;
        $this->assertSame('system', $dns->nameserver->{'0'});
        $this->assertIsObject($dns->hosts);
        $this->assertIsObject($dns->cache);
        $this->assertSame([], $dns->bootstrap_nameserver);
        $this->assertSame(['Example.org.'], $dns->rules[0]->domains);
        $this->assertSame(['.'], $dns->rules[0]->domain_regexes);
        $this->assertSame(['example.org.'], $dns->rules[1]->domain_suffixes);

        $controller = new RouteController();
        $detail = $controller->fetch(Request::create('/', 'GET', ['id' => $route->id]))['data'];
        $parsed = Yaml::parse($detail['native_config_yaml'], Yaml::PARSE_OBJECT_FOR_MAP);
        $this->assertSame(json_encode($dns), json_encode($parsed->dns));
        foreach ([$detail['native_config_yaml'], $parsed] as $input) {
            $this->save(['id' => $route->id, 'remarks' => 'Typed DNS', 'native_config' => $input]);
            $this->assertSame($before->getEtag(), $this->v2($node, $query)->getEtag());
        }

        $this->assertSame('Typed DNS', $route->fresh()->remarks);
        $this->assertSame($before->getEtag(), $this->v2($node, $query)->getEtag());

        $dns->rules = [];
        $this->save(['id' => $route->id, 'remarks' => 'Empty DNS rules', 'native_config' => $this->policy() + ['dns' => $dns]]);
        $this->assertSame([], json_decode($this->v2($node, $query)->getContent())->oxrift_routing->dns->rules);
    }
}
