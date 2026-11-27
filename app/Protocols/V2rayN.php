<?php

namespace App\Protocols;


use App\Utils\Helper;
use App\Utils\Ech;

class V2rayN
{
    public $flag = 'v2rayn';
    private $servers;
    private $user;

    public function __construct($user, $servers)
    {
        $this->user = $user;
        $this->servers = $servers;
    }

    public function handle()
    {
        $uri = '';

        foreach ($this->servers as $server) {
            $settings = $server['tls_settings'] ?? $server['tlsSettings'] ?? [];
            // Its legacy VMess JSON importer drops ECH; ResolveStdVmess reads the shared URI query instead.
            $standardVmess = ($server['protocol'] ?? $server['type']) === 'vmess' && !empty($server['tls']) && Ech::uri($settings);
            $link = $standardVmess ? Helper::buildVmessUri($this->user['uuid'], $server, true)
                : Helper::buildUri($this->user['uuid'], $server, $this->user['id'] ?? null);
            $uri .= \App\Services\LeakProbeService::renderedValue($server, $link);
        }
        return base64_encode($uri);
    }
}
