<?php

namespace App\Protocols;

use App\Utils\Helper;

class NekoBoxDesktop extends NekoBox
{
    public $flag = 'nekobox/pc';

    public function __construct($user, $servers)
    {
        // NekoRay 4.0.1 predates AnyTLS support in its bundled core.
        $servers = array_values(array_filter($servers, fn($node) => ($node['protocol'] ?? $node['type']) !== 'anytls'));
        parent::__construct($user, $servers);
    }

    public function handle()
    {
        $links = '';
        foreach ($this->addProxies($this->buildProxies()) as $proxy) {
            if (isset($proxy['server_ports'])) {
                $proxy['server_port'] = (int)explode(':', $proxy['server_ports'][0], 2)[0];
                $proxy['hop_ports'] = implode(',', str_replace(':', '-', $proxy['server_ports']));
                $proxy['hop_interval'] = 10;
                unset($proxy['server_ports']);
            }
            // RawUpdater imports custom beans; CustomBean forwards cs unchanged to its internal core.
            $bean = ['_v' => 0, 'name' => $proxy['tag'], 'core' => 'internal',
                'cs' => json_encode($proxy, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)];
            $links .= 'nekoray://custom#' . Helper::base64EncodeUrlSafe(json_encode($bean, JSON_UNESCAPED_UNICODE)) . "\r\n";
        }
        return base64_encode($links);
    }
}
