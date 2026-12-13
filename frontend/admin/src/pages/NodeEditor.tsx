import { useEffect, useState, useRef } from "react";
import { Button, Drawer, Form, Input, Modal, Space } from "antd";
import { ApiError, api } from "../api";
import {
    displayValues,
    ErrorNotice,
    Fields,
    payloadValues,
} from "../components";
import { nodeFields, mieruDefaults } from "../schema/nodes";
import {
    mkcpDefaults,
    mkcpProtocols,
    nodeEditorFields,
    nodeSubmissionFields,
} from "../schema/node-editor";
import type { Row } from "../types";
import { referenceValue } from "../domain.mjs";

export default function NodeEditor({
    node,
    cloudflare = [],
    references,
    save,
    close,
}: {
    node: Row;
    cloudflare?: string[];
    references: Row;
    save: (values: Row) => Promise<void>;
    close: () => void;
}) {
    const [form] = Form.useForm(),
        [busy, setBusy] = useState(false),
        [error, setError] = useState("");
    const previousProtocol = useRef(node.protocol);
    const [addingGroup, setAddingGroup] = useState(false),
        [groupName, setGroupName] = useState(""),
        [groupBusy, setGroupBusy] = useState(false),
        [groups, setGroups] = useState<Row[]>();
    const defaults = displayValues(nodeFields(node.type), node);
    if (node.type === "v2node" && node.protocol === "tuic") {
        defaults.brutal_mbps = node.network_settings?.brutal_mbps;
        defaults.tuic_brutal = defaults.brutal_mbps != null;
    }
    if (
        node.type === "mieru" ||
        (node.type === "v2node" && node.protocol === "mieru")
    ) {
        defaults.server_port =
            node.network_settings?.server_port_range ?? node.server_port;
    }
    if (!node.id) {
        defaults.port = node.port;
        defaults.server_port = node.server_port;
        if (node.type === "v2node") {
            defaults.trusted_proxies = cloudflare.join("\n");
            defaults.protocol = node.protocol;
            if (["trojan", "tuic", "hysteria2", "anytls"].includes(node.protocol))
                defaults.tls = 1;
        }
        if (node.type === "shadowsocks")
            defaults.cipher = node.cipher ?? "chacha20-ietf-poly1305";
        if (node.type === "hysteria") defaults.version = node.version ?? 1;
        if (["v2node", "tuic"].includes(node.type))
            defaults.congestion_control = node.congestion_control ?? "cubic";
    }
    const values = Form.useWatch([], { form, preserve: true }) ?? defaults;
    const context = { ...defaults, ...values };
    const fields = nodeEditorFields(node.type, context);
    const submissionFields = nodeSubmissionFields(fields);
    const proxies = submissionFields.find((f) => f.key === "trusted_proxies");
    if (proxies && cloudflare.length)
        proxies.labelAction = {
            label: "添加 Cloudflare 网段",
            onClick: () => {
                const current = String(form.getFieldValue("trusted_proxies") ?? "")
                    .split(/\r?\n/).map((line) => line.trim()).filter(Boolean);
                form.setFieldValue("trusted_proxies", [...new Set([...current, ...cloudflare])].join("\n"));
            },
        };
    const groupField = fields.find((f) => f.key === "group_id");
    if (groupField)
        groupField.labelAction = {
            label: "添加权限组",
            onClick: () => setAddingGroup(true),
        };
    useEffect(() => form.setFieldsValue(defaults), []);
    const submit = async (v: Row) => {
        setBusy(true);
        setError("");
        try {
            // The protocol drawer unmounts on close. Read its preserved values through the active schema.
            const payload = payloadValues(submissionFields, form.getFieldsValue(true));
            if (node.type === "v2node" && context.protocol === "tuic") {
                const settings = {
                    ...(node.protocol === "tuic" ? node.network_settings : {}),
                };
                if (v.tuic_brutal) settings.brutal_mbps = v.brutal_mbps ?? null;
                else delete settings.brutal_mbps;
                payload.network_settings = Object.keys(settings).length ? settings : null;
                delete payload.tuic_brutal;
                delete payload.brutal_mbps;
            }
            if (
                node.type === "mieru" ||
                (node.type === "v2node" && context.protocol === "mieru")
            ) {
                payload.network_settings = {
                    ...(payload.network_settings ?? {}),
                };
                if (!String(v.server_port).includes("-"))
                    delete payload.network_settings.server_port_range;
            }
            // The current V2node API requires these neutral flags even for other protocols.
            // Keep them out of the editor and do not overwrite them on existing nodes.
            if (node.type === "v2node" && !node.id) {
                payload.disable_sni ??= 0;
                payload.zero_rtt_handshake ??= 0;
                if (
                    context.protocol === "naive" &&
                    (v.network == null || v.network === "")
                )
                    payload.network = "";
                else payload.network ??= "tcp";
                payload.tls ??= 0;
            }
            await save(payload);
            close();
        } catch (e) {
            if (e instanceof ApiError) {
                const networkError = Object.entries(e.fields).find(([name]) =>
                    name.startsWith("network_settings.") || name === "trusted_proxies" || name === "trusted_x_forwarded_for",
                );
                setError(networkError?.[1]?.[0] ?? e.message);
                form.setFields(
                    Object.entries(e.fields).map(([name, errors]) => ({
                        name: name === "network_settings.brutal_mbps"
                            ? "brutal_mbps"
                            : name,
                        errors: errors as string[],
                    })),
                );
            } else setError((e as Error).message);
        } finally {
            setBusy(false);
        }
    };
    return (
        <Drawer
            open
            title={node.id ? "编辑节点" : "新建节点"}
            aria-label={node.id ? "编辑节点" : "新建节点"}
            width="80%"
            styles={{ wrapper: { maxWidth: 500 } }}
            className="node-editor"
            onClose={close}
            destroyOnHidden
            footer={
                <Space>
                    <Button onClick={close}>取消</Button>
                    <Button
                        type="primary"
                        aria-label="保存"
                        loading={busy}
                        onClick={() => form.submit()}
                    >
                        提交
                    </Button>
                </Space>
            }
        >
            <ErrorNotice error={error} />
            <Form
                form={form}
                requiredMark={false}
                layout="vertical"
                onFinish={submit}
                onValuesChange={(changed) => {
                    if (node.type === "v2node" && changed.network === "kcp") {
                        form.setFieldValue("network_settings", JSON.stringify(mkcpDefaults));
                        if (Number(form.getFieldValue("tls")) === 2)
                            form.setFieldValue("tls", 1);
                    } else if (
                        node.type === "v2node" &&
                        context.network === "kcp" &&
                        "network" in changed
                    ) {
                        form.setFieldValue("network_settings", null);
                    }
                    if (changed.protocol) {
                        if (node.type === "v2node" && previousProtocol.current === "tuic")
                            form.setFieldsValue({
                                tuic_brutal: false,
                                brutal_mbps: undefined,
                                network_settings: null,
                            });
                        if (
                            node.type === "v2node" &&
                            form.getFieldValue("network") === "kcp" &&
                            !mkcpProtocols.includes(changed.protocol)
                        )
                            form.setFieldsValue({ network: "tcp", network_settings: null });
                        if (
                            previousProtocol.current === "mieru" &&
                            changed.protocol !== "mieru"
                        ) {
                            form.setFieldsValue({
                                network_settings: undefined,
                                server_port:
                                    Number(
                                        String(
                                            form.getFieldValue("server_port"),
                                        ).split("-")[0],
                                    ) || undefined,
                            });
                        }
                        previousProtocol.current = changed.protocol;
                        if (changed.protocol === "mieru") {
                            form.setFieldsValue({
                                tls: 0,
                                tls_settings: undefined,
                                network: "tcp",
                                network_settings: JSON.stringify(mieruDefaults),
                            });
                        } else if (changed.protocol === "naive") {
                            form.setFieldsValue({
                                tls: 1,
                                network: "tcp",
                                congestion_control: "bbr",
                                tls_settings: JSON.stringify({
                                    server_name: "",
                                    cert_mode: "http",
                                }),
                            });
                        } else if (
                            form.getFieldValue("network") == null ||
                            ["udp", ""].includes(form.getFieldValue("network"))
                        ) {
                            form.setFieldValue("network", "tcp");
                        }
                        if (
                            ["anytls", "hysteria2", "trojan", "tuic"].includes(
                                changed.protocol,
                            )
                        )
                            form.setFieldValue("tls", 1);
                        else if (changed.protocol === "shadowsocks")
                            form.setFieldValue("tls", 0);
                        if (
                            changed.protocol === "shadowsocks" ||
                            changed.protocol === "tuic" ||
                            changed.protocol === "hysteria2" ||
                            (changed.protocol === "trojan" &&
                                !["tcp", "ws", "grpc", "kcp"].includes(
                                    form.getFieldValue("network"),
                                ))
                        )
                            form.setFieldValue("network", "tcp");
                    }
                    if (changed.version) form.setFieldValue("obfs", "");
                }}
            >
                <Fields
                    fields={fields}
                    references={{
                        ...references,
                        groups: groups ?? references.groups,
                    }}
                />
            </Form>
            {node.type === "v2node" && context.protocol !== "mieru" && (
                <div className="node-install-command">
                    <label htmlFor="node-install-command">一键安装指令</label>
                    <Input.TextArea
                        id="node-install-command"
                        readOnly
                        value={node.install_command}
                        rows={4}
                    />
                </div>
            )}
            <Modal
                open={addingGroup}
                title="添加权限组"
                okText="添加"
                cancelText="取消"
                confirmLoading={groupBusy}
                onCancel={() => setAddingGroup(false)}
                onOk={async () => {
                    if (!groupName.trim()) return;
                    setGroupBusy(true);
                    try {
                        await api(
                            "/server/group/save",
                            { name: groupName.trim() },
                            "POST",
                        );
                        const list = (await api("/server/group/fetch")).data;
                        setGroups(list);
                        const created = [...list]
                            .reverse()
                            .find((g) => g.name === groupName.trim());
                        if (created)
                            form.setFieldValue("group_id", [
                                ...(form.getFieldValue("group_id") ?? []),
                                referenceValue(created.id),
                            ]);
                        setAddingGroup(false);
                        setGroupName("");
                    } catch (e) {
                        setError((e as Error).message);
                    } finally {
                        setGroupBusy(false);
                    }
                }}
            >
                <Input
                    aria-label="权限组名称"
                    placeholder="请输入组名"
                    value={groupName}
                    onChange={(e) => setGroupName(e.target.value)}
                />
            </Modal>
        </Drawer>
    );
}
