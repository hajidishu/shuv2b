import {
    nodeFields,
    options,
    naiveTlsNested,
    mieruNested,
    mieruDefaults,
} from "./nodes";
import type { Field, Row } from "../types";

export const mkcpProtocols = ["vmess", "vless", "trojan"];
export const mkcpDefaults = {
    mode: "modern",
    mtu: 1350,
    tti_ms: 50,
    uplink_mb_per_sec: 5,
    downlink_mb_per_sec: 20,
    cwnd_multiplier: 1,
    max_sending_window_bytes: 2097152,
};

function configValues(value: Row | string | null) {
    if (!value || typeof value !== "string") return value;
    try { return JSON.parse(value); } catch { return null; }
}

// Field order, columns and visibility follow the original per-protocol drawers.
export function nodeEditorFields(type: string, values: Row): Field[] {
    const isNaive =
        type === "naive" || (type === "v2node" && values.protocol === "naive");
    const isMieru =
        type === "mieru" || (type === "v2node" && values.protocol === "mieru");
    const source = Object.fromEntries(nodeFields(type).map((f) => [f.key, f]));
    const field = (
        key: string,
        span = 12,
        extra: Partial<Field> = {},
    ): Field => ({ ...source[key], key, span, help: undefined, ...extra });
    const cfg = (key: string, label: string): Field => ({
        ...field(key),
        label,
        drawerWidth: "80%",
        configStyle: true,
    });
    const yesNo = (key: string, span = 6) =>
        field(key, span, {
            kind: "select",
            options: [
                { value: 0, label: "否" },
                { value: 1, label: "是" },
            ],
        });
    const tls = (key: string) => {
        const configuration = cfg(key, "安全性配置"),
            mode = Number(values.tls ?? 0);
        if (isNaive) {
            configuration.nested = naiveTlsNested!.map((item) => ({
                ...item,
                ...(["provider", "dns_env"].includes(item.key)
                    ? { when: (v: Row) => v.cert_mode === "dns" }
                    : {}),
                ...(["cert_file", "key_file"].includes(item.key)
                    ? {
                          when: (v: Row) => v.cert_mode === "file",
                          required: true,
                      }
                    : {}),
            }));
            configuration.jsonDefaults = { server_name: "", cert_mode: "http" };
            return field("tls", type === "v2node" ? 6 : 12, {
                label: "安全性",
                default: 1,
                options: [{ label: "TLS", value: 1 }],
                config: configuration,
            });
        }
        if (type === "vmess")
            configuration.nested = [
                { key: "serverName", label: "Server Name" },
                {
                    key: "allowInsecure",
                    label: "Allow Insecure",
                    kind: "switch",
                },
            ];
        else
            configuration.nested = configuration.nested
                ?.filter((n) =>
                    mode === 2
                        ? [
                              "server_name",
                              "fingerprint",
                              "public_key",
                              "private_key",
                              "short_id",
                              "server_port",
                              "dest",
                              "xver",
                              "allow_insecure",
                              "ech",
                              "ech_server_name",
                              "ech_config",
                              "ech_key",
                          ].includes(n.key)
                        : [
                              "server_name",
                              "allow_insecure",
                              "fingerprint",
                              "cert_mode",
                              "cert_file",
                              "key_file",
                              "pinned_peer_cert_sha256",
                              "provider",
                              "dns_env",
                              "reject_unknown_sni",
                              "ech",
                              "ech_server_name",
                              "ech_config",
                              "ech_key",
                          ].includes(n.key),
                )
                .map((n) => ({
                    ...n,
                    ...(n.key === "ech"
                        ? {
                              options: [
                                  { value: "", label: "无" },
                                  { value: "cloudflare", label: "Cloudflare" },
                                  { value: "custom", label: "自定义 SNI" },
                              ],
                          }
                        : {}),
                    ...(n.key === "cert_mode"
                        ? {
                              label: "证书模式Cert Mode",
                              options: [
                                  { value: "self", label: "自签名" },
                                  {
                                      value: "remote",
                                      label: "自签名(面板下发)",
                                  },
                                  { value: "http", label: "HTTP申请" },
                                  { value: "dns", label: "DNS申请" },
                                  { value: "none", label: "无证书(关闭TLS)" },
                              ],
                          }
                        : {}),
                    ...(["cert_file", "key_file"].includes(n.key)
                        ? { when: (v: Row) => v.cert_mode !== "none" }
                        : {}),
                    ...(n.key === "pinned_peer_cert_sha256"
                        ? { when: (v: Row) => v.cert_mode === "remote" }
                        : {}),
                    ...(["provider", "dns_env"].includes(n.key)
                        ? { when: (v: Row) => v.cert_mode === "dns" }
                        : {}),
                    ...(["ech_server_name", "ech_config", "ech_key"].includes(
                        n.key,
                    )
                        ? { when: (v: Row) => v.ech === "custom" }
                        : {}),
                }));
        configuration.jsonDefaults =
            type === "vmess"
                ? { serverName: "", allowInsecure: 0 }
                : mode === 1
                  ? {
                        server_name: "",
                        cert_mode: "self",
                        provider: "",
                        dns_env: "",
                        reject_unknown_sni: 0,
                        allow_insecure: 0,
                    }
                  : { server_name: "", allow_insecure: 0 };
        return field("tls", type === "v2node" ? 6 : 12, {
            label: "安全性",
            config: mode ? configuration : undefined,
        });
    };
    const isMkcp = type === "v2node" && values.network === "kcp";
    const settings = configValues(values.network_settings);
    const alpn = configValues(values.tls_settings)?.alpn;
    const h3 = values.network === "xhttp" && (settings?.http_version != null
        ? settings.http_version === "h3"
        : Number(values.tls) > 0 && alpn?.length === 1 && alpn[0] === "h3");
    const canProxy = type === "v2node" && !isMkcp &&
        !h3 &&
        !(values.protocol === "shadowsocks" && values.network === "http");
    const acceptProxy = canProxy && [true, 1, "1", "true"].includes(settings?.acceptProxyProtocol);
    const network = (configKey: string) => {
        const config: Field = { ...cfg(configKey, "协议配置"), nested: undefined };
        if (canProxy) {
            config.nested = [{ key: "acceptProxyProtocol", label: "接收 PROXY Protocol（仅 TCP）", kind: "switch" }];
            config.help = "仅在上游发送 PROXY Protocol 时开启。开启后无法直连该端口。";
        }
        if (isMkcp) {
            const legacy = (settings: Row) => settings.mode === "legacy";
            config.jsonDefaults = mkcpDefaults;
            config.discardHiddenNested = true;
            config.nested = [
                { key: "mode", label: "mKCP 模式", kind: "select", options: options("modern", "legacy") },
                { key: "mtu", label: "MTU（字节）", kind: "number" },
                { key: "tti_ms", label: "TTI（毫秒）", kind: "number" },
                { key: "uplink_mb_per_sec", label: "服务端发送容量（MiB/s）", kind: "number" },
                { key: "downlink_mb_per_sec", label: "服务端接收容量（MiB/s）", kind: "number" },
                { key: "cwnd_multiplier", label: "拥塞窗口倍数", kind: "number" },
                { key: "max_sending_window_bytes", label: "最大发送窗口（字节）", kind: "number" },
                { key: "seed", label: "种子", when: legacy },
                { key: "header", label: "包头", kind: "select", options: options("none", "srtp", "utp", "wechat_video", "dtls", "wireguard"), when: legacy },
            ];
        }
        return field("network", 12, {
            config,
            help: isMkcp ? "mKCP 需要支持此传输的 Oxrift 后端，并开放对应的 UDP 端口。" : undefined,
        });
    };
    const top = [
        field("name", 8, { placeholder: "请输入节点名称" }),
        field("rate", 4, {
            label: "倍率",
            ariaLabel: "流量倍率",
            addonAfter: "x",
            placeholder: "请输入节点倍率",
        }),
        field("tags", 12, {
            label: "节点标签",
            placeholder: "输入后回车添加标签",
        }),
        field("group_id", 12, { placeholder: "请选择权限组" }),
    ];
    const addresses = ["v2node", "naive", "mieru"].includes(type)
        ? [
              field("host", 6, { placeholder: "地址或IP" }),
              field("listen_ip", 6, {
                  placeholder: "地址或IP默认为0.0.0.0",
              }),
          ]
        : [
              field("host", 12, {
                  label: "节点地址",
                  ariaLabel: "连接地址",
                  placeholder: "地址或IP",
              }),
          ];
    const insecure = ["hysteria", "tuic", "anytls"].includes(type);
    const ports = [
        field("port", insecure ? 4 : 6, { placeholder: "用户连接端口" }),
        field("server_port", insecure ? 4 : 6, {
            ...(isMieru ? { kind: "text" as const } : {}),
            label: "服务端口",
            placeholder: "服务端开放端口",
        }),
        ...(insecure ? [yesNo("insecure", 4)] : []),
    ];
    const result = [
        ...top,
        ...(type === "hysteria"
            ? [
                  field("version", 3, {
                      label: "HYSTERIA版本",
                      options: [
                          { value: 1, label: "v1" },
                          { value: 2, label: "v2" },
                      ],
                  }),
              ]
            : []),
        ...addresses,
        ...ports,
    ];
    const protocol = type === "v2node" ? values.protocol : type;
    if (type === "v2node") {
        result.push(
            field("protocol", 6, {
                options: [
                    "anytls",
                    "naive",
                    "mieru",
                    "hysteria2",
                    "shadowsocks",
                    "trojan",
                    "tuic",
                    "vless",
                    "vmess",
                ].map((value) => ({
                    value,
                    label: (
                        {
                            anytls: "AnyTLS",
                            naive: "Naive",
                            mieru: "Mieru",
                            hysteria2: "Hysteria2",
                            shadowsocks: "Shadowsocks",
                            trojan: "Trojan",
                            tuic: "Tuic",
                            vless: "VLess",
                            vmess: "VMess",
                        } as Row
                    )[value],
                })),
            }),
        );
        if (protocol && !["shadowsocks", "mieru"].includes(protocol)) {
            const f = tls("tls_settings");
            f.options = (
                protocol === "vmess" || (protocol === "vless" && isMkcp)
                    ? [0, 1]
                    : protocol === "vless"
                      ? [0, 1, 2]
                      : protocol === "anytls"
                        ? [1, 2]
                        : [1]
            ).map((value) => ({
                value,
                label: ["无", "TLS", "Reality"][value],
            }));
            result.push(f);
        }
    } else if (["vmess", "vless", "naive"].includes(type))
        result.push(tls(type === "vmess" ? "tlsSettings" : "tls_settings"));
    if (
        ["vmess", "vless", "trojan"].includes(type) ||
        (type === "v2node" &&
            protocol &&
            !["tuic", "hysteria2", "naive", "mieru"].includes(protocol))
    ) {
        const f = network(
            type === "vmess" ? "networkSettings" : "network_settings",
        );
        if (type === "v2node" || type === "trojan") {
            const transports =
                protocol === "shadowsocks"
                    ? ["tcp", "http"]
                    : protocol === "trojan"
                      ? ["tcp", "ws", "grpc"]
                      : ["tcp", "ws", "grpc", "http", "httpupgrade", "xhttp"];
            if (type === "v2node" && mkcpProtocols.includes(protocol))
                transports.push("kcp");
            f.options = transports.map((value) => ({
                value,
                label: (
                    {
                        tcp: "TCP",
                        ws: "WebSocket",
                        grpc: "gRPC",
                        http: protocol === "shadowsocks" ? "HTTP伪装" : "HTTP/2",
                        httpupgrade: "HTTPUpgrade",
                        xhttp: "XHTTP",
                        kcp: "mKCP",
                    } as Row
                )[value],
            }));
        }
        result.push(f);
        const headers = type === "v2node" && protocol !== "shadowsocks" &&
            ["ws", "grpc", "http", "httpupgrade", "xhttp"].includes(values.network);
        if (f.config && (headers || acceptProxy)) {
            // These are node fields, displayed in the drawer but kept outside network_settings.
            const forwarding: Field[] = [];
            if (headers) forwarding.push(
                field("trusted_x_forwarded_for", 12, {
                    placeholder: "例如 CF-Connecting-IP、X-Forwarded-For",
                    help: "按填写顺序读取。反代须覆盖单值头。使用 X-Forwarded-For 时请列出各级可信代理。",
                }),
            );
            const empty = !String(values.trusted_proxies ?? "").trim();
            const warning = acceptProxy ? "启用 PROXY Protocol 却未配置可信代理时，Oxrift 将拒绝加载节点。"
                : "未配置可信代理时，Oxrift 会忽略转发头。";
            forwarding.push(field("trusted_proxies", 12, {
                help: (empty ? warning : "仅填写实际代理出口，每行一个 IP 或 CIDR。") +
                    "Oxrift 本地 trusted_proxies（含空列表）优先于面板。",
            }));
            f.config.drawerFields = forwarding;
        }
    }
    if (isMieru) {
        for (const port of ports) {
            port.placeholder = "端口或范围，例如 2012-2022";
            port.help = "支持单端口或连续端口范围";
        }
        result.push(
            field("network", 12, {
                label: "传输协议",
                required: true,
                default: "tcp",
                options: [
                    { value: "tcp", label: "TCP" },
                    { value: "udp", label: "UDP" },
                ],
                config: {
                    ...cfg("network_settings", "Mieru 配置"),
                    nested: mieruNested,
                    jsonDefaults: mieruDefaults,
                    help: "MTU 范围为 1280–1500，默认 1400。Mihomo 不支持自定义 MTU；自定义 MTU 的 UDP 节点只下发到原生 Mieru 分享链接。Traffic Pattern 从 mieru export traffic-pattern 获取。",
                },
            }),
        );
    }
    if (isNaive) {
        result.push(
            field("network", 12, {
                label: "监听网络",
                required: false,
                options: [
                    { value: "tcp", label: "TCP（HTTP/2）" },
                    { value: "udp", label: "UDP（QUIC）" },
                    { value: "", label: "TCP + UDP" },
                ],
                help: "仅支持 Naive 原生监听，不支持 WebSocket、gRPC 或 Reality",
            }),
        );
        if (values.network !== "tcp")
            result.push(
                field("congestion_control", 12, {
                    label: "QUIC 拥塞控制（服务端）",
                    default: "bbr",
                    options: options("bbr", "cubic", "reno"),
                }),
            );
    }
    if (["tuic", "hysteria", "anytls", "trojan"].includes(type))
        result.push(
            field("server_name", 12, {
                label: "服务器名称指示(sni)",
                placeholder: "当节点地址与证书不一致时用于证书验证",
            }),
        );
    if (type === "trojan") result.push(yesNo("allow_insecure", 12));
    if (protocol === "shadowsocks") {
        result.push(field("cipher", 12, { label: "加密算法" }));
        if (type !== "v2node") {
            result.push(
                field("obfs", 12, {
                    options: [
                        { label: "无", value: "" },
                        { label: "HTTP", value: "http" },
                    ],
                }),
            );
            if (values.obfs)
                result.push({
                    ...cfg("obfs_settings", "混淆配置"),
                    inlineObfs: true,
                });
        }
    }
    if (protocol === "tuic")
        result.push(
            yesNo("disable_sni"),
            field("udp_relay_mode", 6, { label: "UDP转发模式" }),
            field("congestion_control", 6, { label: "拥塞控制算法" }),
            yesNo("zero_rtt_handshake"),
        );
    if (type === "v2node" && protocol === "tuic") {
        result.push(field("tuic_brutal", 6, {
            help: "支持 TUIC Brutal 的 Oxrift 使用此设置。客户端沿用上方的拥塞控制算法。",
        }));
        if (values.tuic_brutal) result.push(field("brutal_mbps", 18));
    }
    if (protocol === "hysteria2" || type === "hysteria") {
        result.push(
            field("obfs", 6, {
                label: "混淆方式obfs",
                kind: "select",
                options: [
                    { label: "无", value: "" },
                    {
                        label:
                            type === "hysteria" && Number(values.version) === 1
                                ? "xplus"
                                : "salamander",
                        value:
                            type === "hysteria" && Number(values.version) === 1
                                ? "xplus"
                                : "salamander",
                    },
                ],
            }),
        );
        if (values.obfs)
            result.push(
                field("obfs_password", 6, {
                    label: "混淆密码obfs_password",
                    placeholder: "留空自动生成",
                }),
            );
        result.push(
            field("up_mbps", 12, {
                label: "上行带宽",
                addonAfter: "Mbps",
                placeholder: "服务端发送带宽,留空或填0使用BBR",
            }),
            field("down_mbps", 12, {
                label: "下行带宽",
                addonAfter: "Mbps",
                placeholder: "服务端接收带宽,留空或填0使用BBR",
            }),
        );
    }
    if (protocol === "anytls") result.push(cfg("padding_scheme", "填充方案"));
    if (protocol === "vless")
        result.push(
            field("encryption", 12, {
                label: "加密方式",
                kind: "select",
                options: [
                    { label: "无", value: "" },
                    {
                        label: "MLKEM768X25519PLUS",
                        value: "mlkem768x25519plus",
                    },
                ],
                config: values.encryption
                    ? {
                          ...cfg("encryption_settings", "加密配置"),
                          jsonDefaults: {
                              mode: "native",
                              rtt: "0rtt",
                              ticket: "600s",
                          },
                          nested: [
                              {
                                  key: "mode",
                                  label: "Mode",
                                  kind: "select",
                                  options: options(
                                      "native",
                                      "xorpub",
                                      "random",
                                  ),
                              },
                              {
                                  key: "rtt",
                                  label: "RTT",
                                  kind: "select",
                                  options: options("0rtt", "1rtt"),
                              },
                              {
                                  key: "ticket",
                                  label: "Ticket time",
                                  when: (v) => v.rtt === "0rtt",
                              },
                              {
                                  key: "server_padding",
                                  label: "Server Padding",
                              },
                              {
                                  key: "private_key",
                                  label: "Private Key",
                                  kind: "password",
                              },
                              {
                                  key: "client_padding",
                                  label: "Client Padding",
                              },
                              {
                                  key: "password",
                                  label: "Password",
                                  kind: "password",
                              },
                          ],
                      }
                    : undefined,
            }),
            ...(isMkcp ? [] : [field("flow", 12, { label: "XTLS流控算法" })]),
        );
    if (type === "vmess")
        result.push(
            cfg("ruleSettings", "规则配置"),
            cfg("dnsSettings", "DNS 配置"),
        );
    result.push(
        field("parent_id", 12, {
            placeholder: "无",
            helpLink: {
                label: "更多解答",
                href: "https://docs.v2board.com/use/node.html#父节点与子节点关系",
            },
        }),
        field("route_id", 12, {
            label: "路由组",
            placeholder: "请选择路由组",
            help: type === "v2node" ? "Oxrift 按选择顺序合并策略。移除再选可以调整顺序。" : undefined,
        }),
    );
    return result;
}

export function nodeSubmissionFields(fields: Field[]): Field[] {
    return fields.flatMap((f) => f.config ? [f, f.config, ...(f.config.drawerFields ?? [])] : [f]);
}
