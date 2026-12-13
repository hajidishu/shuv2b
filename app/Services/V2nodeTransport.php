<?php

namespace App\Services;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class V2nodeTransport
{
    public const OXRIFT_FORMAT = 'oxrift-v1';
    public const MKCP_PROTOCOLS = ['vmess', 'vless', 'trojan'];

    private const MKCP_DEFAULTS = [
        'mtu' => 1350,
        'tti_ms' => 50,
        'uplink_mb_per_sec' => 5,
        'downlink_mb_per_sec' => 20,
        'cwnd_multiplier' => 1,
        'max_sending_window_bytes' => 2097152,
    ];

    public static function isMkcp($network): bool
    {
        return in_array($network, ['kcp', 'mkcp'], true);
    }

    public static function normalizeMkcp(array $params): array
    {
        $settings = $params['network_settings'] ?? [];
        $aliases = [
            'tti' => 'tti_ms',
            'uplinkCapacity' => 'uplink_mb_per_sec',
            'downlinkCapacity' => 'downlink_mb_per_sec',
            'cwndMultiplier' => 'cwnd_multiplier',
            'maxSendingWindow' => 'max_sending_window_bytes',
        ];
        foreach ($aliases as $old => $new) {
            if (!array_key_exists($old, $settings)) continue;
            if (array_key_exists($new, $settings)) {
                throw ValidationException::withMessages(["network_settings.$new" => "请只填写 $new 或 $old。"]);
            }
            $settings[$new] = $settings[$old];
            unset($settings[$old]);
        }
        if (is_array($settings['header'] ?? null) && array_keys($settings['header']) === ['type']) {
            $settings['header'] = $settings['header']['type'];
        }
        if (($settings['header'] ?? null) === 'wechat-video') {
            $settings['header'] = 'wechat_video';
        }
        if (($settings['seed'] ?? null) === '') unset($settings['seed']);

        $rules = [
            'tls' => $params['protocol'] === 'trojan' ? 'in:1' : 'in:0,1',
            'port' => 'numeric|integer|between:1,65535',
            'server_port' => 'numeric|integer|between:1,65535',
            'network_settings.mode' => 'required|in:modern,legacy',
            'network_settings.seed' => 'nullable|string',
            'network_settings.header' => 'nullable|in:none,srtp,utp,wechat_video,dtls,wireguard',
        ];
        $limits = [
            'mtu' => 'between:576,1460',
            'tti_ms' => 'between:10,100',
            'uplink_mb_per_sec' => 'between:0,4294967295',
            'downlink_mb_per_sec' => 'between:0,4294967295',
            'cwnd_multiplier' => 'between:1,32',
            'max_sending_window_bytes' => 'between:576,33554432',
        ];
        foreach ($limits as $key => $range) $rules["network_settings.$key"] = "nullable|numeric|integer|$range";
        $params['network_settings'] = $settings;
        Validator::make($params, $rules)->validate();
        $allowed = self::MKCP_DEFAULTS + array_fill_keys(['mode', 'seed', 'header'], null);
        foreach (array_diff_key($settings, $allowed) as $key => $value) {
            throw ValidationException::withMessages(["network_settings.$key" => '不支持的 mKCP 参数。']);
        }

        $normalized = ['mode' => $settings['mode']];
        foreach (self::MKCP_DEFAULTS as $key => $default) $normalized[$key] = (int)($settings[$key] ?? $default);
        if ($normalized['max_sending_window_bytes'] < $normalized['mtu']) {
            throw ValidationException::withMessages([
                'network_settings.max_sending_window_bytes' => '最大发送窗口不能小于 MTU。',
            ]);
        }
        foreach (['seed', 'header'] as $key) {
            if (!isset($settings[$key])) continue;
            if ($normalized['mode'] !== 'legacy') {
                throw ValidationException::withMessages(["network_settings.$key" => '此参数仅支持 legacy 模式。']);
            }
            $normalized[$key] = $settings[$key];
        }
        if ($normalized['mode'] === 'legacy') $normalized['header'] ??= 'none';
        $params['network'] = 'kcp';
        $params['network_settings'] = $normalized;
        $params['flow'] = null;
        return $params;
    }

    public static function normalizeTuic(array $settings): array
    {
        if (array_key_exists('brutal_mbps', $settings)) {
            Validator::make(['network_settings' => $settings], [
                'network_settings.brutal_mbps' => 'required|numeric|between:0.000008,4294967295',
            ])->validate();
            $settings['brutal_mbps'] = (float)$settings['brutal_mbps'];
        }
        return $settings;
    }

    public static function withoutBrutal(?array $settings): ?array
    {
        if (!isset($settings['brutal_mbps'])) return $settings;
        unset($settings['brutal_mbps']);
        return $settings ?: null;
    }

    public static function isManagedMkcp(array $node): bool
    {
        return ($node['type'] ?? null) === 'v2node' && self::isMkcp($node['network'] ?? null);
    }

    public static function supportsSubscription(array $node, string $format): bool
    {
        if (!self::isManagedMkcp($node)) return true;
        if (($node['protocol'] ?? null) !== 'vmess' || ($node['network_settings']['mode'] ?? null) !== 'legacy') {
            return false;
        }
        return in_array($format, [
            'ClashMeta', 'ClashVerge', 'ClashNyanpasu',
            'General', 'V2rayN', 'V2rayNG',
        ], true);
    }

    public static function mihomoMkcp(array $node): array
    {
        $settings = $node['network_settings'];
        $options = [
            'mtu' => $settings['mtu'],
            'tti' => $settings['tti_ms'],
            'uplink-capacity' => $settings['downlink_mb_per_sec'],
            'downlink-capacity' => $settings['uplink_mb_per_sec'],
            'header' => str_replace('_', '-', $settings['header'] ?? 'none'),
        ] + array_intersect_key($settings, ['seed' => true]);
        $proxy = ['network' => 'mkcp', 'mkcp-opts' => $options];
        if (!empty($node['tls']) && !empty($node['tls_settings']['pinned_peer_cert_sha256'])) {
            $proxy['fingerprint'] = $node['tls_settings']['pinned_peer_cert_sha256'];
        }
        return $proxy;
    }
}
