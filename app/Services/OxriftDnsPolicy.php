<?php

namespace App\Services;

class OxriftDnsPolicy
{
    private const REFERENCES = ['default_nameserver', 'direct_nameserver', 'proxy_server_nameserver', 'fallback_nameserver'];
    private const DOMAINS = ['domains', 'domain_suffixes', 'domain_keywords', 'domain_wildcards', 'domain_regexes', 'geosite', 'rule_set'];

    public function __construct(private OxriftRoutingPolicy $check, private ?object $outbounds, private bool $complete)
    {
    }

    public function inspect($value): void
    {
        $dns = $this->check->mapping($value, ['dns'], array_merge(self::REFERENCES, [
            'nameserver', 'bootstrap_nameserver', 'hosts', 'rules', 'cache', 'fallback_filter', 'fake_ip',
        ]));
        if ($dns === null) return;
        $upstreams = $this->complete || property_exists($dns, 'nameserver')
            ? $this->check->mapping($dns->nameserver ?? null, ['dns', 'nameserver'])
            : null;
        foreach ($upstreams ?? [] as $name => $upstream) {
            $path = ['dns', 'nameserver', (string)$name];
            if (is_string($upstream)) {
                $this->address($upstream, $path);
                continue;
            }
            $options = $this->check->mapping($upstream, $path, ['address', 'via']);
            if ($options === null) continue;
            $this->address($options->address ?? null, [...$path, 'address']);
            if (isset($options->via)) {
                $via = $options->via;
                if (!is_string($via) || $via === '' || ($this->outbounds !== null && !property_exists($this->outbounds, $via))) {
                    $this->check->report([...$path, 'via'], '请引用已定义的出站。');
                } elseif (($options->address ?? null) === 'system' || ($this->outbounds->{$via}->protocol ?? null) === 'reject') {
                    $this->check->report([...$path, 'via'], '系统 DNS 或拒绝出站不可用于代理查询。');
                }
            }
        }
        foreach (self::REFERENCES as $field) {
            if (($this->complete && $field === 'default_nameserver') || isset($dns->{$field})) {
                $this->nameserver($dns->{$field} ?? null, ['dns', $field], $this->complete ? $upstreams : null);
            }
        }
        if (property_exists($dns, 'bootstrap_nameserver')) {
            $path = ['dns', 'bootstrap_nameserver'];
            foreach ($this->check->sequence($dns->bootstrap_nameserver, $path) as $index => $address) {
                $this->address($address, [...$path, $index], true);
            }
        }
        if (property_exists($dns, 'hosts')) {
            $hosts = $this->check->mapping($dns->hosts, ['dns', 'hosts']);
            foreach ($hosts ?? [] as $name => $addresses) {
                $path = ['dns', 'hosts', (string)$name];
                foreach ($this->check->sequence($addresses, $path) as $index => $address) {
                    if (!is_string($address) || !filter_var($address, FILTER_VALIDATE_IP)) {
                        $this->check->report([...$path, $index], '请输入有效的 IPv4 或 IPv6 地址。');
                    }
                }
            }
        }
        if (property_exists($dns, 'rules')) {
            foreach ($this->check->sequence($dns->rules, ['dns', 'rules']) as $index => $value) {
                $path = ['dns', 'rules', $index];
                $rule = $this->check->mapping($value, $path, [...self::DOMAINS, 'nameserver']);
                if ($rule === null) continue;
                $this->nameserver($rule->nameserver ?? null, [...$path, 'nameserver'], $this->complete ? $upstreams : null);
                foreach (self::DOMAINS as $field) {
                    if (!property_exists($rule, $field)) continue;
                    foreach ($this->check->sequence($rule->{$field}, [...$path, $field]) as $item => $pattern) {
                        if (!is_string($pattern) || trim($pattern) === '' ||
                            (in_array($field, ['domains', 'domain_suffixes'], true) && rtrim($pattern, '.') === '')) {
                            $this->check->report([...$path, $field, $item], '请输入有效的域名匹配条件。');
                        }
                    }
                }
            }
        }
        if (property_exists($dns, 'cache')) {
            $entry = $this->check->mapping($dns->cache, ['dns', 'cache'], ['max_entries']);
            if ($entry !== null && property_exists($entry, 'max_entries') &&
                (!is_int($entry->max_entries) || $entry->max_entries < 0 || $entry->max_entries > 65536)) {
                $this->check->report(['dns', 'cache', 'max_entries'], '请输入 0 到 65536 之间的整数。');
            }
        }
    }

    private function nameserver($value, array $path, ?object $upstreams): void
    {
        foreach (is_array($value) && $value ? $value : [$value] as $index => $name) {
            if (!is_string($name) || $name === '' || ($upstreams !== null && !property_exists($upstreams, $name))) {
                $this->check->report(is_array($value) && $value ? [...$path, $index] : $path, '请引用已定义的 DNS 上游。');
            }
        }
    }

    private function address($address, array $path, bool $bootstrap = false): void
    {
        if (!$bootstrap && $address === 'system') return;
        if (!$bootstrap && is_string($address) && preg_match('~\A([a-z][a-z0-9+.-]*)://~i', $address, $scheme) &&
            !in_array($scheme[1], ['udp', 'tcp', 'tls', 'https', 'h3', 'quic'], true)) {
            $this->check->report($path, '面板无法识别此 DNS 协议，请确认节点版本是否支持。', 'warning');
            return;
        }
        if (!is_string($address) || !preg_match(
            '~\A(udp|tcp|tls|https|h3|quic)://(\[[0-9a-fA-F:.]+\]|[a-zA-Z0-9_.-]+)(?::([0-9]+))?([/?][\x21-\x22\x24-\x7e]*)?\z~',
            $address,
            $parts
        )) {
            $this->check->report($path, '请填写有效的 DNS 上游地址。');
            return;
        }
        [, $scheme, $host] = $parts;
        $port = $parts[3] ?? '';
        $suffix = $parts[4] ?? '';
        if ($host[0] === '[' && !filter_var(trim($host, '[]'), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $this->check->report($path, '请输入有效的 IPv6 地址。');
        }
        if ($port !== '' && ((int)$port < 1 || (int)$port > 65535 || ($scheme === 'quic' && (int)$port === 53))) {
            $this->check->report($path, 'DNS 上游端口不适用于该协议。');
        }
        if (in_array($scheme, ['https', 'h3'], true)) {
            if (!str_starts_with($suffix, '/')) $this->check->report($path, 'DoH 地址需要明确的查询路径。');
        } elseif ($suffix !== '' && $suffix !== '/') {
            $this->check->report($path, '此 DNS 协议只接受主机和可选端口。');
        }
        if ($bootstrap && (!in_array($scheme, ['udp', 'tcp'], true) || !filter_var(trim($host, '[]'), FILTER_VALIDATE_IP))) {
            $this->check->report($path, '引导上游必须使用以 IP 为主机的 UDP 或 TCP 地址。');
        }
    }
}
