<?php

namespace App\Protocols\Xray;

use App\Services\LeakProbeService;
use App\Services\V2nodeTransport;
use App\Utils\Ech;
use App\Utils\Helper;

class Mkcp
{
    private $user;
    private $servers;
    private $nodeId;

    public function __construct($user, array $servers, $nodeId)
    {
        $this->user = $user;
        $this->servers = $servers;
        $this->nodeId = $nodeId;
    }

    public function handle()
    {
        foreach ($this->servers as $server) {
            if (!V2nodeTransport::isManagedMkcp($server) ||
                ($this->nodeId !== null && (string)$server['id'] !== $this->nodeId)) continue;
            return response()->json([
                'remarks' => $server['name'],
                'inbounds' => [['listen' => '127.0.0.1', 'port' => 10808, 'protocol' => 'socks', 'settings' => ['udp' => true]]],
                'outbounds' => [LeakProbeService::renderedValue($server, self::outbound($this->user['uuid'], $server))],
            ]);
        }
        abort(404, 'No matching mKCP node is available.');
    }

    public static function outbound(string $uuid, array $server): array
    {
        $protocol = $server['protocol'];
        $mkcp = $server['network_settings'];
        $stream = [
            'method' => 'mkcp',
            'security' => $server['tls'] ? 'tls' : 'none',
            'kcpSettings' => [
                'mtu' => $mkcp['mtu'],
                'tti' => $mkcp['tti_ms'],
                'uplinkCapacity' => $mkcp['downlink_mb_per_sec'],
                'downlinkCapacity' => $mkcp['uplink_mb_per_sec'],
                'cwndMultiplier' => $mkcp['cwnd_multiplier'],
                'maxSendingWindow' => $mkcp['max_sending_window_bytes'],
            ],
        ];

        if ($mkcp['mode'] === 'legacy') {
            $masks = [['type' => 'mkcp-legacy', 'settings' => ['value' => $mkcp['seed'] ?? '']]];
            $header = $mkcp['header'] ?? 'none';
            if ($header !== 'none') {
                $masks[] = ['type' => 'mkcp-legacy', 'settings' => [
                    'header' => $header === 'wechat_video' ? 'wechat' : $header,
                ]];
            }
            $stream['finalmask'] = ['udp' => $masks];
        }
        if ($server['tls']) {
            $tls = $server['tls_settings'] ?? [];
            $stream['tlsSettings'] = [
                'serverName' => $tls['server_name'] ?? $tls['serverName'] ?? '',
                'allowInsecure' => (bool)($tls['allow_insecure'] ?? $tls['allowInsecure'] ?? false),
                'fingerprint' => $tls['fingerprint'] ?? '',
                'pinnedPeerCertSha256' => $tls['pinned_peer_cert_sha256'] ?? '',
                'echConfigList' => Ech::uri($tls) ?? '',
            ];
        }
        $settings = [
            'address' => trim($server['host'], '[]'),
            'port' => (int)$server['port'],
            $protocol === 'trojan' ? 'password' : 'id' => $uuid,
        ];
        if ($protocol === 'vmess') $settings['security'] = 'auto';
        if ($protocol === 'vless') $settings['encryption'] = Helper::vlessEncryption($server);
        return ['protocol' => $protocol, 'settings' => $settings, 'streamSettings' => $stream];
    }
}
