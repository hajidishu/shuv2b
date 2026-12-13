<?php

namespace App\Services;

use App\Models\ServerV2node;
use Illuminate\Validation\ValidationException;

class V2nodeForwarding
{
    // https://www.cloudflare.com/ips-v4 and https://www.cloudflare.com/ips-v6
    public const CLOUDFLARE = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
        '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
        '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
        '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
        '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    public static function normalize(array $params, ?ServerV2node $old = null): array
    {
        if (isset($params['trusted_proxies'])) {
            $ranges = [];
            foreach ($params['trusted_proxies'] as $value) {
                $parts = is_string($value) ? explode('/', trim($value), 2) : [''];
                $address = filter_var($parts[0], FILTER_VALIDATE_IP);
                $bits = strpos($parts[0], ':') === false ? 32 : 128;
                $prefix = $parts[1] ?? (string)$bits;
                if (!$address || !preg_match('/^[1-9][0-9]{0,2}$/D', $prefix) || (int)$prefix > $bits) {
                    throw ValidationException::withMessages(['trusted_proxies' => '请填写有效的 IPv4、IPv6 或 CIDR，不支持 /0。']);
                }
                $ranges[inet_ntop(inet_pton($address)) . (isset($parts[1]) ? '/' . $prefix : '')] = true;
            }
            $params['trusted_proxies'] = array_keys($ranges);
        }
        if (isset($params['trusted_x_forwarded_for'])) {
            $headers = [];
            foreach ($params['trusted_x_forwarded_for'] as $header) {
                if (!is_string($header) || !preg_match("/^[a-zA-Z0-9!#$%&'*+.^_\x60|~-]+$/D", $header)) {
                    throw ValidationException::withMessages(['trusted_x_forwarded_for' => '请求头名称无效，不能包含空格或换行。']);
                }
                $headers[strtolower($header)] ??= $header;
            }
            $params['trusted_x_forwarded_for'] = array_values($headers);
            if (strlen(json_encode($params['trusted_x_forwarded_for'])) > 255) {
                throw ValidationException::withMessages(['trusted_x_forwarded_for' => '请求头列表过长，请减少条目。']);
            }
        }

        $network = $params['network'] ?? '';
        $http = in_array($network, ['ws', 'grpc', 'http', 'httpupgrade', 'xhttp'], true)
            && in_array($params['protocol'], ['vless', 'vmess', 'trojan', 'anytls'], true);
        $settings = array_key_exists('network_settings', $params) ? $params['network_settings'] : $old?->network_settings;
        $tcp = ($http || $network === 'tcp') && !in_array($params['protocol'], ['tuic', 'hysteria2', 'naive', 'mieru'], true);
        if ($network === 'xhttp') {
            $tls = array_key_exists('tls_settings', $params) ? $params['tls_settings'] : $old?->tls_settings;
            $tcp = $tcp && (isset($settings['http_version']) ? $settings['http_version'] !== 'h3'
                : (int)$params['tls'] === 0 || ($tls['alpn'] ?? []) !== ['h3']);
        }
        $accept = $tcp && filter_var($settings['acceptProxyProtocol'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if (isset($settings['acceptProxyProtocol'])) {
            if ($tcp) $settings['acceptProxyProtocol'] = $accept;
            else unset($settings['acceptProxyProtocol']);
            $params['network_settings'] = $settings ?: null;
        }
        if (!$http && (isset($params['trusted_x_forwarded_for']) || isset($old->trusted_x_forwarded_for))) {
            $params['trusted_x_forwarded_for'] = null;
        }
        if (!$http && !$accept) {
            unset($params['trusted_proxies']);
            if (isset($old->trusted_proxies)) $params['trusted_proxies'] = null;
        } elseif (!$old && !array_key_exists('trusted_proxies', $params)) {
            $params['trusted_proxies'] = self::CLOUDFLARE;
        }
        return $params;
    }
}
