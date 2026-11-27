<?php

namespace App\Utils;

class Ech
{
    /** Accept stored Base64/PEM and repair the panel's former bare ECHConfig encoding. */
    public static function configList($value): string
    {
        $values = is_array($value) ? $value : [$value];
        $text = implode("\n", $values);
        if (preg_match('/-----BEGIN ECH CONFIGS-----([\s\S]*?)-----END ECH CONFIGS-----/', $text, $match)) {
            $values = [$match[1]];
        }
        $configs = '';
        foreach ($values as $encoded) {
            $encoded = preg_replace('/\s+/', '', (string)$encoded);
            $bytes = base64_decode($encoded, true);
            if ($bytes === false || strlen($bytes) < 4) return $encoded;
            if (substr($bytes, 0, 2) === "\xfe\x0d" && unpack('n', substr($bytes, 2, 2))[1] === strlen($bytes) - 4) {
                $configs .= $bytes;
            } elseif (unpack('n', substr($bytes, 0, 2))[1] === strlen($bytes) - 2) {
                $configs .= substr($bytes, 2);
            } else {
                return $encoded;
            }
        }
        return $configs === '' ? '' : base64_encode(pack('n', strlen($configs)) . $configs);
    }

    public static function uri(array $settings): ?string
    {
        if (($settings['ech'] ?? '') === 'cloudflare') return 'cloudflare-ech.com+https://doh.pub/dns-query';
        if (($settings['ech'] ?? '') === 'custom' && !empty($settings['ech_config'])) {
            return self::configList($settings['ech_config']);
        }
        return null;
    }

    public static function clash(array $settings): array
    {
        if (($settings['ech'] ?? '') === 'cloudflare') return ['enable' => true, 'query-server-name' => 'cloudflare-ech.com'];
        if (($settings['ech'] ?? '') === 'custom' && !empty($settings['ech_config'])) {
            return ['enable' => true, 'config' => [self::configList($settings['ech_config'])]];
        }
        return [];
    }

    public static function applySingbox(array $outbound, array $settings): array
    {
        if (empty($outbound['tls']['enabled'])) return $outbound;
        if (($settings['ech'] ?? '') === 'cloudflare') {
            // Standard sing-box resolves HTTPS records for server_name; query_server_name is a fork extension.
            $outbound['tls']['ech'] = ['enabled' => true];
        } elseif (($settings['ech'] ?? '') === 'custom' && !empty($settings['ech_config'])) {
            $outbound['tls']['ech'] = ['enabled' => true, 'config' => [
                "-----BEGIN ECH CONFIGS-----\n" . chunk_split(self::configList($settings['ech_config']), 64, "\n") . "-----END ECH CONFIGS-----",
            ]];
        }
        return $outbound;
    }
}
