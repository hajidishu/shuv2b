<?php

namespace App\Protocols;

use App\Protocols\Singbox\Singbox;

class NekoBox extends Singbox
{
    public $flag = 'nekobox';

    public function __construct($user, $servers)
    {
        // NekoBox runs Naive through a separate plugin, not a sing-box outbound.
        $servers = array_values(array_filter($servers, fn($node) => ($node['protocol'] ?? $node['type']) !== 'naive'));
        parent::__construct($user, $servers);
    }

    protected function loadConfig()
    {
        return ['outbounds' => []];
    }

    protected function addProxies($proxies)
    {
        foreach ($proxies as &$proxy) {
            // Imported outbounds cannot reference DNS tags from a discarded full subscription config.
            unset($proxy['domain_resolver']);
            if (empty($proxy['transport'])) unset($proxy['transport']);
        }
        return $proxies;
    }
}
