<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

class OxriftRoutingPolicy
{
    public const SECTIONS = ['routing', 'dns', 'outbounds', 'geodata'];

    private const SNIFF_PROTOCOLS = ['http', 'tls', 'quic'];
    private const DOMAIN_FIELDS = ['domains', 'domain_suffixes', 'domain_keywords', 'domain_wildcards', 'domain_regexes'];
    private const SELECTOR_FIELDS = [
        ...self::DOMAIN_FIELDS, 'domain_source', 'sniffed_protocols',
        'ip_cidrs', 'source_ip_cidrs', 'geosite', 'rule_set', 'geoip', 'source_geoip',
        'destination_ports', 'source_ports', 'network', 'inbounds', 'and', 'or', 'not',
    ];

    private array $issues = [];

    public static function parse($value): object
    {
        if (is_string($value)) {
            try {
                $value = Yaml::parse($value, Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE | Yaml::PARSE_OBJECT_FOR_MAP);
            } catch (ParseException $error) {
                $line = $error->getParsedLine();
                $message = $line > 0 ? "Oxrift 路由 YAML 第 {$line} 行格式有误。" : 'Oxrift 路由 YAML 格式有误。';
                throw ValidationException::withMessages(['native_config' => [$message]]);
            }
        } else {
            if (is_array($value)) {
                $value = json_decode(json_encode($value));
            }
            // Older structured API clients send an empty match as [] and numeric fields as strings.
            if (($value->schema_version ?? null) === '1') $value->schema_version = 1;
            if (($value->outbounds ?? null) instanceof \stdClass) {
                foreach ($value->outbounds as $outbound) {
                    if (is_string($outbound->port ?? null) && ctype_digit($outbound->port) && (int)$outbound->port <= 65535) {
                        $outbound->port = (int)$outbound->port;
                    }
                }
            }
            if (is_array($value->routing->rules ?? null)) {
                foreach ($value->routing->rules as $rule) {
                    if (($rule->match ?? null) === []) $rule->match = (object)[];
                }
            }
        }

        if (!$value instanceof \stdClass || json_encode($value) === false) {
            throw ValidationException::withMessages(['native_config' => ['请填写可转换为节点配置的 YAML 映射。']]);
        }
        return $value;
    }

    public static function diagnostics(object $config): array
    {
        $check = new self();
        $check->inspect($config);
        return $check->issues;
    }

    public static function section(object $config): string
    {
        $fields = array_values(array_diff(array_keys(get_object_vars($config)), ['schema_version']));
        return count($fields) === 1 && in_array($fields[0], self::SECTIONS, true) ? $fields[0] : 'complete';
    }

    public function report(array $path, string $message, string $severity = 'error'): void
    {
        $this->issues[] = compact('path', 'message', 'severity');
    }

    public function mapping($value, array $path, ?array $fields = null): ?object
    {
        if (!$value instanceof \stdClass) {
            $this->report($path, '应填写映射。');
            return null;
        }
        if ($fields !== null) {
            foreach (array_diff(array_keys(get_object_vars($value)), $fields) as $key) {
                $this->report([...$path, (string)$key], '面板无法识别此字段，请确认节点版本是否支持。', 'warning');
            }
        }
        return $value;
    }

    public function sequence($value, array $path): array
    {
        if (is_array($value)) return $value;
        $this->report($path, '应填写列表。');
        return [];
    }

    private function inspect(object $config): void
    {
        $this->mapping($config, [], ['schema_version', ...self::SECTIONS]);
        if (property_exists($config, 'schema_version') && $config->schema_version !== 1) {
            $this->report(['schema_version'], '托管路由的 schema_version 应为数字 1。');
        }

        $outbounds = property_exists($config, 'outbounds')
            ? $this->mapping($config->outbounds ?? null, ['outbounds'])
            : null;
        foreach ($outbounds ?? [] as $name => $outbound) {
            $this->outbound($outbound, ['outbounds', (string)$name]);
        }

        $routing = property_exists($config, 'routing')
            ? $this->mapping($config->routing, ['routing'], ['rules', 'default_outbound', 'resolve_destination', 'sniff'])
            : null;
        // A fragment may reference outbounds or nameservers from another route.
        $complete = isset($config->schema_version, $outbounds, $routing->default_outbound);
        if ($routing !== null) {
            if (isset($routing->sniff)) $this->sniff($routing->sniff);
            if (property_exists($routing, 'default_outbound')) {
                $this->outboundReference($routing->default_outbound, ['routing', 'default_outbound'], $complete ? $outbounds : null);
            }
            if (property_exists($routing, 'resolve_destination') && !is_bool($routing->resolve_destination)) {
                $this->report(['routing', 'resolve_destination'], '请输入 true 或 false。');
            }
            if (property_exists($routing, 'rules')) {
                foreach ($this->sequence($routing->rules, ['routing', 'rules']) as $index => $rule) {
                    $path = ['routing', 'rules', $index];
                    $rule = $this->mapping($rule, $path, ['match', 'outbound']);
                    if ($rule === null) continue;
                    $this->outboundReference($rule->outbound ?? null, [...$path, 'outbound'], $complete ? $outbounds : null);
                    $this->selector($rule->match ?? null, [...$path, 'match']);
                }
            }
        }

        if (property_exists($config, 'dns')) {
            (new OxriftDnsPolicy($this, $complete ? $outbounds : null, $complete))->inspect($config->dns);
        }
        if (property_exists($config, 'geodata')) {
            $geo = $this->mapping($config->geodata, ['geodata'], ['geosite', 'geoip', 'refresh_interval']);
            foreach (['geosite', 'geoip'] as $field) {
                if (!isset($geo->{$field})) continue;
                $source = $this->mapping($geo->{$field}, ['geodata', $field], ['url', 'sha256', 'file']);
                if ($source === null) continue;
                if (isset($source->file)) {
                    $this->report(['geodata', $field, 'file'], '托管节点需要通过 URL 加载 Geo 数据。');
                } elseif (!is_string($source->url ?? null) || $source->url === '') {
                    $this->report(['geodata', $field, 'url'], '请填写 Geo 数据源 URL。');
                }
            }
        }
    }

    private function sniff($value): void
    {
        $path = ['routing', 'sniff'];
        $sniff = $this->mapping($value, $path, [
            'enabled', 'only_missing_domain', 'mode', 'timeout', 'inbounds', 'skip_destination_cidrs', 'protocols',
        ]);
        if ($sniff === null) return;
        foreach (['enabled', 'only_missing_domain'] as $field) {
            if (property_exists($sniff, $field) && !is_bool($sniff->{$field})) {
                $this->report([...$path, $field], '请输入 true 或 false。');
            }
        }
        if (property_exists($sniff, 'mode') && !in_array($sniff->mode, ['route_only', 'override_destination'], true)) {
            $this->report([...$path, 'mode'], '嗅探模式应为 route_only 或 override_destination。');
        }
        if (isset($sniff->timeout) && (!is_string($sniff->timeout) ||
            !preg_match('/^([0-9]+)(ms|s)$/D', $sniff->timeout, $parts) ||
            (int)$parts[1] < 1 || (int)$parts[1] > ($parts[2] === 's' ? 5 : 5000))) {
            $this->report([...$path, 'timeout'], '请输入不超过 5 秒的正整数时长，例如 100ms 或 1s。');
        }
        $this->inbounds($sniff, $path);
        if (property_exists($sniff, 'skip_destination_cidrs')) {
            $skip = [...$path, 'skip_destination_cidrs'];
            foreach ($this->sequence($sniff->skip_destination_cidrs, $skip) as $i => $cidr) {
                if (!self::validCidr($cidr)) $this->report([...$skip, $i], '请输入有效的 IPv4 或 IPv6 网段。');
            }
        }
        if (!isset($sniff->protocols)) return;
        $path[] = 'protocols';
        $protocols = $this->mapping($sniff->protocols, $path, self::SNIFF_PROTOCOLS);
        if ($protocols === null) return;
        if (($sniff->enabled ?? false) === true && !(array)$protocols) {
            $this->report($path, '启用嗅探时至少需要一种协议。省略 protocols 可使用节点默认配置。');
        }
        foreach ($protocols as $name => $ports) {
            $field = [...$path, $name];
            if ($ports === []) $this->report($field, '请至少填写一个端口。');
            foreach ($this->sequence($ports, $field) as $i => $port) {
                if ((!is_int($port) && !is_string($port)) ||
                    !preg_match('/^([0-9]+)(?:\s*-\s*([0-9]+))?$/D', trim((string)$port), $range) ||
                    (int)$range[1] < 1 || (int)$range[1] > (int)($range[2] ?? $range[1]) ||
                    (int)($range[2] ?? $range[1]) > 65535) {
                    $this->report([...$field, $i], '请填写 1 到 65535 的端口或范围，例如 8000-8080。');
                }
            }
        }
    }

    private function inbounds(object $value, array $path): void
    {
        if (!property_exists($value, 'inbounds')) return;
        $path[] = 'inbounds';
        foreach ($this->sequence($value->inbounds, $path) as $i => $name) {
            if (!is_string($name) || trim($name) === '') {
                $this->report([...$path, $i], '请填写入站名称，或省略 inbounds。');
            }
        }
    }

    private function selector($value, array $path): void
    {
        $selector = $this->mapping($value, $path, self::SELECTOR_FIELDS);
        if ($selector === null) return;
        if (isset($selector->network) && !in_array($selector->network, ['tcp', 'udp'], true)) {
            $this->report([...$path, 'network'], '网络类型应为 tcp 或 udp。');
        }
        $this->inbounds($selector, $path);
        if (property_exists($selector, 'sniffed_protocols')) {
            $field = [...$path, 'sniffed_protocols'];
            foreach ($this->sequence($selector->sniffed_protocols, $field) as $i => $protocol) {
                if (!in_array($protocol, self::SNIFF_PROTOCOLS, true)) {
                    $this->report([...$field, $i], '嗅探协议应为 http、tls 或 quic。');
                }
            }
        }
        if (property_exists($selector, 'domain_source') && $selector->domain_source !== 'auto') {
            if (!in_array($selector->domain_source, ['original', 'sniffed', 'sni', 'http_host'], true)) {
                $this->report([...$path, 'domain_source'], '域名来源应为 auto、original、sniffed、sni 或 http_host。');
            } elseif (!array_filter([...self::DOMAIN_FIELDS, 'geosite', 'rule_set'], fn ($key) => !empty($selector->{$key}))) {
                $this->report([...$path, 'domain_source'], '请在同一层填写域名匹配条件或 geosite。');
            }
        }
        foreach (self::DOMAIN_FIELDS as $field) {
            if (!property_exists($selector, $field)) continue;
            foreach ($this->sequence($selector->{$field}, [...$path, $field]) as $index => $pattern) {
                if (!is_string($pattern) || trim($pattern) === '') {
                    $this->report([...$path, $field, $index], '请输入非空的域名匹配条件。');
                }
            }
        }
        foreach (['ip_cidrs', 'source_ip_cidrs'] as $field) {
            if (!property_exists($selector, $field)) continue;
            foreach ($this->sequence($selector->{$field}, [...$path, $field]) as $index => $cidr) {
                if (!self::validCidr($cidr)) $this->report([...$path, $field, $index], '请输入有效的 IPv4 或 IPv6 网段。');
            }
        }
        foreach (['and', 'or'] as $field) {
            if (!isset($selector->{$field})) continue;
            foreach ($this->sequence($selector->{$field}, [...$path, $field]) as $index => $nested) {
                $this->selector($nested, [...$path, $field, $index]);
            }
        }
        if (isset($selector->not)) $this->selector($selector->not, [...$path, 'not']);
    }

    private static function validCidr($value): bool
    {
        if (!is_string($value)) return false;
        [$ip, $length] = array_pad(explode('/', $value, 2), 2, '');
        $bits = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? 32 : 128;
        return filter_var($ip, FILTER_VALIDATE_IP) !== false && ctype_digit($length) && (int)$length <= $bits;
    }

    private function outbound($value, array $path): void
    {
        $outbound = $this->mapping($value, $path, [
            'protocol', 'name', 'server', 'port', 'uuid', 'encryption', 'flow', 'transport', 'security',
            'hysteria2', 'tuic', 'mieru', 'snell', 'masque', 'packet_encoding', 'multiplex',
            'udp_over_tcp', 'username', 'cipher', 'password',
        ]);
        if ($outbound === null) return;
        $protocol = $outbound->protocol ?? null;
        if (!is_string($protocol) || $protocol === '') {
            $this->report([...$path, 'protocol'], '请输入出站协议。');
            return;
        }
        if (in_array($protocol, ['direct', 'reject'], true)) return;
        if (!in_array($protocol, [
            'http', 'socks5', 'vless', 'vmess', 'trojan', 'shadowsocks',
            'hysteria2', 'tuic', 'anytls', 'mieru', 'snell', 'masque', 'naive',
        ], true)) {
            $this->report([...$path, 'protocol'], '面板无法识别此出站协议，请确认节点版本是否支持。', 'warning');
            return;
        }

        if (!is_string($outbound->server ?? null) || $outbound->server === '') {
            $this->report([...$path, 'server'], '请输入出站地址。');
        }
        if (!is_int($outbound->port ?? null) || $outbound->port < 1 || $outbound->port > 65535) {
            $this->report([...$path, 'port'], '端口应为 1 到 65535 之间的整数。');
        }
        $required = match ($protocol) {
            'vless', 'vmess' => ['uuid'],
            'shadowsocks' => ['cipher', 'password'],
            'tuic' => ['uuid', 'password'],
            'hysteria2', 'trojan', 'anytls' => ['password'],
            default => [],
        };
        foreach ($required as $key) {
            if (!is_string($outbound->{$key} ?? null) || $outbound->{$key} === '') {
                $this->report([...$path, $key], '请输入有效的出站凭据。');
            }
        }
        if (isset($outbound->security)) {
            $security = $this->mapping($outbound->security, [...$path, 'security']);
            $type = $security->type ?? null;
            $fields = match ($type) {
                'tls' => ['type', 'server_name', 'certificate_file', 'ca_file', 'pinned_peer_cert_sha256', 'private_key', 'alpn', 'fingerprint'],
                'reality' => ['type', 'target', 'server_names', 'private_key', 'short_ids', 'public_key', 'server_name', 'short_id', 'fingerprint'],
                'none' => ['type'],
                default => null,
            };
            if ($fields !== null) $this->mapping($security, [...$path, 'security'], $fields);
            foreach (['certificate_file', 'ca_file', 'private_key'] as $field) {
                if (isset($security->{$field})) {
                    $this->report([...$path, 'security', $field], 'Oxrift 托管出站不支持引用本地证书文件或私钥。');
                }
            }
            if (isset($security->public_key) && !is_string($security->public_key)) {
                $this->report([...$path, 'security', 'public_key'], '请直接填写公钥文本。');
            }
        }
        if (in_array($protocol, ['hysteria2', 'tuic'], true) && ($outbound->security->type ?? null) !== 'tls') {
            $this->report([...$path, 'security', 'type'], '此协议的出站需要 TLS。');
        }
    }

    private function outboundReference($name, array $path, ?object $outbounds): void
    {
        if (!is_string($name) || $name === '' || ($outbounds !== null && !property_exists($outbounds, $name))) {
            $this->report($path, '请引用已定义的出站。');
        }
    }
}
