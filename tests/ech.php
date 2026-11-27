<?php
declare(strict_types=1);

// Synthetic nodes only: no application boot, DNS, SMTP, payment or proxy connections.
spl_autoload_register(function ($class) {
    if (strpos($class, 'App\\') !== 0) return;
    $file = dirname(__DIR__) . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) require $file;
});
set_error_handler(function ($severity, $message, $file, $line) { throw new ErrorException($message, 0, $severity, $file, $line); });
$checks = 0;
function check($condition, string $message): void {
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
}
function invoke($object, string $method, ...$args) {
    $reflection = new ReflectionMethod($object, $method);
    $reflection->setAccessible(true);
    return $reflection->invoke($object, ...$args);
}
function unpem(string $pem): string {
    check(preg_match('/\A-----BEGIN ECH CONFIGS-----\n([A-Za-z0-9+\/=\n]+)-----END ECH CONFIGS-----\z/', $pem, $match) === 1, 'Expected a single ECH CONFIGS PEM block');
    return base64_decode(preg_replace('/\s+/', '', $match[1]), true);
}

$pair = App\Utils\Helper::generateEchKeyPair('public.example.test');
$bytes = base64_decode($pair['ech_config'], true);
check(unpack('n', substr($bytes, 0, 2))[1] === strlen($bytes) - 2, 'Generated ECHConfigList needs its outer vector length');
check(substr($bytes, 2, 2) === "\xfe\x0d", 'Generated ECH version changed');
$bare = base64_encode(substr($bytes, 2));
$pem = "-----BEGIN ECH CONFIGS-----\n" . chunk_split($pair['ech_config'], 64, "\n") . '-----END ECH CONFIGS-----';
$values = [$pair['ech_config'], $bare, $pem, explode("\n", $pem), [$pair['ech_config']]];
foreach ($values as $value) check(App\Utils\Ech::configList($value) === $pair['ech_config'], 'Base64, legacy bare config and PEM must describe the same key');
$merged = base64_decode(App\Utils\Ech::configList([$pair['ech_config'], $bare]), true);
check($merged === pack('n', 2 * (strlen($bytes) - 2)) . substr($bytes, 2) . substr($bytes, 2), 'Multiple config lists must remain one well-formed list');

$uuid = '00000000-0000-4000-8000-000000000001';
$user = ['id'=>1, 'uuid'=>$uuid];
$node = ['type'=>'v2node', 'protocol'=>'vless', 'name'=>'ECH fixture', 'host'=>'node.example.test', 'port'=>443,
    'network'=>'ws', 'network_settings'=>['path'=>'/fixture', 'headers'=>['Host'=>'ws.example.test']], 'tls'=>1, 'flow'=>'',
    'server_name'=>'inner.example.test', 'allow_insecure'=>0, 'insecure'=>0, 'version'=>2, 'up_mbps'=>10, 'down_mbps'=>20,
    'tls_settings'=>['server_name'=>'inner.example.test', 'serverName'=>'inner.example.test', 'allow_insecure'=>0,
        'private_key'=>'fixture-private-never-export', 'ech_key'=>'fixture-private-never-export', 'dns_env'=>'fixture-private-never-export']];

foreach ($values as $value) {
    $custom = $node;
    $custom['tls_settings'] += ['ech'=>'custom', 'ech_config'=>$value];
    foreach (['vless','trojan','hysteria2','anytls'] as $protocol) {
        $custom['protocol'] = $protocol;
        $uri = App\Utils\Helper::buildUri($uuid, $custom);
        parse_str(parse_url(trim($uri), PHP_URL_QUERY), $query);
        check(($query['ech'] ?? null) === $pair['ech_config'], "$protocol link lost or corrupted ECH");
        check(strpos($uri, 'fixture-private-never-export') === false, 'A private node field entered a share link');
    }
    foreach ([App\Protocols\ClashMeta::class, App\Protocols\ClashVerge::class, App\Protocols\ClashNyanpasu::class] as $class) {
        $exporter = new $class($user, []);
        foreach (['buildVless','buildVmess','buildTrojan'] as $method) {
            $proxy = invoke($exporter, $method, $uuid, $custom);
            check(($proxy['ech-opts'] ?? null) === ['enable'=>true, 'config'=>[$pair['ech_config']]], "$class $method ECH changed or disappeared");
            check(strpos(json_encode($proxy), 'fixture-private-never-export') === false, 'A private node field entered a Clash proxy');
        }
    }
    foreach ([App\Protocols\Singbox\Singbox::class, App\Protocols\Singbox\SingboxOld::class] as $class) {
        $exporter = new $class($user, [], ['version'=>'1.12.12']);
        foreach (['buildVless','buildVmess','buildTrojan','buildHysteria2'] as $method) {
            $proxy = invoke($exporter, $method, $uuid, $custom, (object)['speed_limit'=>null]);
            check(($proxy['tls']['ech']['enabled'] ?? false) === true, "$class $method lost ECH");
            check(unpem(implode("\n", $proxy['tls']['ech']['config'])) === $bytes, 'sing-box needs PEM encoding of the same public key');
        }
    }
}

$cf = $node; $cf['tls_settings']['ech'] = 'cloudflare';
foreach (['vless','trojan','hysteria2','anytls'] as $protocol) {
    $cf['protocol'] = $protocol;
    parse_str(parse_url(trim(App\Utils\Helper::buildUri($uuid, $cf)), PHP_URL_QUERY), $query);
    check($query['ech'] === 'cloudflare-ech.com+https://doh.pub/dns-query', 'Existing Cloudflare URI syntax must remain unchanged');
}
check(App\Utils\Ech::clash($cf['tls_settings']) === ['enable'=>true, 'query-server-name'=>'cloudflare-ech.com'], 'Existing Mihomo Cloudflare query must remain unchanged');
$proxy = invoke(new App\Protocols\Singbox\Singbox($user, []), 'buildVless', $uuid, $cf);
check($proxy['tls']['ech'] === ['enabled'=>true], 'Standard sing-box must not receive fork-only query_server_name');

foreach ([App\Protocols\Singbox\Singbox::class, App\Protocols\Singbox\SingboxOld::class] as $class) {
    $exporter = new $class($user, []);
    $proxy = invoke($exporter, 'buildVless', $uuid, $node);
    check(!isset($proxy['tls']['ech']), 'ECH-disabled nodes must not gain ECH');
    $plain = $node; $plain['tls']=0; $plain['tls_settings']['ech']='cloudflare';
    check(!isset(invoke($exporter, 'buildVless', $uuid, $plain)['tls']), 'Non-TLS nodes must stay non-TLS');
    check($proxy['uuid'] === $uuid && $proxy['transport']['path'] === '/fixture', 'Credentials or transport changed');
    $tcp=$node; $tcp['network']='tcp';
    check(!isset(invoke($exporter,'buildVmess',$uuid,$tcp)['transport']), 'VMess TCP must omit transport rather than emit an empty JSON array');
}

$nekoNodes = [];
foreach (['vless','vmess','trojan','hysteria2','anytls'] as $protocol) {
    $custom = $node; $custom['protocol']=$protocol; $custom['tls_settings'] += ['ech'=>'custom','ech_config'=>$bare];
    $nekoNodes[]=$custom;
}
$exporter = new App\Protocols\NekoBox($user, $nekoNodes);
$proxies = invoke($exporter, 'addProxies', invoke($exporter, 'buildProxies'));
check(count($proxies) === 5, 'NekoBox must preserve all ECH-capable native protocols');
foreach ($proxies as $proxy) {
    check(!isset($proxy['domain_resolver']), 'NekoBox outbounds must not refer to a discarded DNS tag');
    check(unpem(implode("\n", $proxy['tls']['ech']['config'])) === $bytes, 'NekoBox must receive ECH without passing through its lossy Clash parser');
    check(strpos(json_encode($proxy), 'fixture-private-never-export') === false, 'NekoBox leaked private settings');
}
check(invoke($exporter, 'loadConfig') === ['outbounds'=>[]], 'NekoBox must not import panel DNS/routing templates');

$desktopNodes=$nekoNodes;
foreach ($desktopNodes as &$desktopNode) if ($desktopNode['protocol']==='hysteria2') $desktopNode['port']='8000-9000';
unset($desktopNode);
$desktop=base64_decode((new App\Protocols\NekoBoxDesktop($user,$desktopNodes))->handle());
$links=explode("\r\n",trim($desktop));
check(count($links)===4, 'The legacy desktop core must not receive unsupported AnyTLS nodes');
foreach ($links as $link) {
    check(strpos($link,'nekoray://custom#')===0, 'Desktop RawUpdater needs native custom share links, not an outbounds JSON document');
    $bean=json_decode(base64_decode(strtr(parse_url($link,PHP_URL_FRAGMENT),'-_','+/')),true);
    check($bean['_v']===0 && $bean['core']==='internal', 'Desktop CustomBean type changed');
    $proxy=json_decode($bean['cs'],true);
    check(unpem(implode("\n",$proxy['tls']['ech']['config']))===$bytes, 'Desktop custom node lost ECH');
    if ($proxy['type']==='hysteria2') {
        check($proxy['server_port']===8000 && $proxy['hop_ports']==='8000-9000' && $proxy['hop_interval']===10, 'Desktop must use its bundled core hop_ports format');
        check(!isset($proxy['server_ports']), 'Desktop must not receive newer-core server_ports');
    }
}

foreach (['tcp','ws','grpc','httpupgrade','xhttp'] as $network) {
    $vmess=$node; $vmess['protocol']='vmess'; $vmess['network']=$network;
    $vmess['network_settings']=['path'=>'/fixture?ed=2048','serviceName'=>'fixture-grpc','headers'=>['Host'=>'ws.example.test']];
    foreach (['custom','cloudflare'] as $mode) {
        $vmess['tls_settings'] += ['ech'=>$mode,'ech_config'=>$bare];
        $vmess['tls_settings']['ech']=$mode;
        $link=trim(base64_decode((new App\Protocols\V2rayN($user,[$vmess]))->handle()));
        check(strpos($link,'vmess://'.$uuid.'@')===0, 'v2rayN ECH VMess must use its supported standard URI importer');
        parse_str(parse_url($link,PHP_URL_QUERY),$query);
        check($query['ech']===App\Utils\Ech::uri($vmess['tls_settings']), 'v2rayN standard VMess lost ECH');
        check($query['type']===$network && $query['sni']==='inner.example.test', 'VMess transport or inner SNI changed');
        if($network==='ws') check($query['path']==='/fixture?ed=2048' && $query['host']==='ws.example.test', 'WebSocket parameters were corrupted');
        if($network==='grpc') check($query['serviceName']==='fixture-grpc', 'gRPC service name changed');
        $legacy=trim(base64_decode((new App\Protocols\V2rayNG($user,[$vmess]))->handle()));
        check(strpos($legacy,'@')===false && json_decode(base64_decode(substr($legacy,8)),true)['id']===$uuid, 'Other clients must retain their original VMess JSON format');
    }
}
echo "PASS $checks ECH encoding and exporter checks\n";
