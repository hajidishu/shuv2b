import { useEffect, useRef } from "react";
import { EditorView, basicSetup } from "codemirror";
import { HighlightStyle, syntaxHighlighting, syntaxTree } from "@codemirror/language";
import { linter, type Diagnostic } from "@codemirror/lint";
import { yaml } from "@codemirror/lang-yaml";
import { Decoration, ViewPlugin, type ViewUpdate } from "@codemirror/view";
import { tags } from "@lezer/highlight";
import { isAlias, isMap, isScalar, isSeq, parseDocument, type Node } from "yaml";
import { ApiError, request } from "./api";

type PolicyIssue = {
    path: Array<string | number>;
    message: string;
    severity: "error" | "warning";
};

type Props = {
    value?: string;
    onChange?: (value: string) => void;
    id?: string;
    "aria-describedby"?: string;
    "aria-invalid"?: boolean | "true" | "false" | "grammar" | "spelling";
};

const colors = syntaxHighlighting(HighlightStyle.define([
    { tag: tags.definition(tags.propertyName), color: "#145ea8" },
    { tag: [tags.string, tags.content], color: "#a64b15" },
    { tag: tags.comment, color: "#4b763b" },
    { tag: tags.separator, color: "#657489" },
]));

const literalColors = ViewPlugin.fromClass(class {
    decorations;

    constructor(view: EditorView) {
        this.decorations = this.color(view);
    }

    update({ view }: ViewUpdate) {
        this.decorations = this.color(view);
    }

    private color(view: EditorView) {
        const marks: Array<ReturnType<Decoration["range"]>> = [];
        for (const range of view.visibleRanges) {
            const cursor = syntaxTree(view.state).cursor();
            cursor.iterate((node) => {
                if (node.to <= range.from || node.from >= range.to) return false;
                if (node.name !== "Literal" || node.node.parent?.name === "Key") return;
                const text = view.state.sliceDoc(node.from, node.to);
                const style = /^(?:true|false|null|~)$/i.test(text) ? "constant" :
                    /^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:e[+-]?\d+)?$/i.test(text) ? "number" : null;
                if (style) marks.push(Decoration.mark({ class: "oxrift-yaml-" + style }).range(node.from, node.to));
            });
        }
        return Decoration.set(marks, true);
    }
}, { decorations: (plugin) => plugin.decorations });

const editorTheme = EditorView.theme({
    "&": { border: "1px solid #d9d9d9", borderRadius: "4px", backgroundColor: "#fff" },
    "&.cm-focused": { outline: "1px solid #1677ff", outlineOffset: "-1px" },
    ".cm-scroller": { minHeight: "190px", maxHeight: "52vh", overflow: "auto", fontFamily: "Consolas, ui-monospace, monospace" },
    ".cm-content, .cm-gutter": { paddingBlock: "6px" },
    ".cm-gutters": { borderRight: "1px solid #edf0f4", backgroundColor: "#f8f9fb", color: "#677789" },
    ".cm-activeLine, .cm-activeLineGutter": { backgroundColor: "transparent" },
    "&.cm-focused .cm-activeLine, &.cm-focused .cm-activeLineGutter": { backgroundColor: "#f0f6ff" },
    ".oxrift-yaml-number, .oxrift-yaml-number span": { color: "#7042b5" },
    ".oxrift-yaml-constant, .oxrift-yaml-constant span": { color: "#087c87" },
    ".oxrift-yaml-warning, .oxrift-yaml-warning span": { color: "#925800" },
    ".oxrift-yaml-error, .oxrift-yaml-error span": { color: "#bd1923" },
});

function issueRange(root: Node | null, issue: PolicyIssue) {
    let current = root;
    let key: Node | null = null;
    for (const part of issue.path) {
        if (isMap(current)) {
            const pair = current.items.find((item) => isScalar(item.key) &&
                String(item.key.value) === String(part));
            if (!pair) break;
            key = isScalar(pair.key) ? pair.key : null;
            current = pair.value as Node | null;
        } else if (isSeq(current) && typeof part === "number" && part < current.items.length) {
            key = null;
            current = current.items[part] as Node | null;
        } else break;
    }
    const token = issue.severity === "warning" ? key ?? current : isScalar(current) || isAlias(current) ? current : key;
    const range = token?.range;
    return { from: range?.[0] ?? 0, to: range?.[1] ?? 1 };
}

function styledDiagnostic(from: number, to: number, message: string, severity: Diagnostic["severity"]): Diagnostic {
    return { from, to, message, severity, markClass: "oxrift-yaml-" + severity };
}

export default function OxriftYamlInput(props: Props) {
    const { id, value } = props;
    const host = useRef<HTMLDivElement>(null);
    const view = useRef<EditorView>();
    const onChange = useRef(props.onChange);
    const pending = useRef<AbortController>();
    onChange.current = props.onChange;

    useEffect(() => {
        if (!host.current) return;
        const editor = new EditorView({
            parent: host.current,
            doc: value ?? "",
            extensions: [
                basicSetup,
                yaml(),
                colors,
                literalColors,
                editorTheme,
                EditorView.lineWrapping,
                EditorView.contentAttributes.of({ "aria-label": "Oxrift 路由配置（YAML）", spellcheck: "false" }),
                EditorView.updateListener.of((update) => {
                    if (update.docChanged) {
                        pending.current?.abort();
                        if (!update.transactions.some((transaction) => transaction.isUserEvent("form.sync"))) {
                            onChange.current?.(update.state.doc.toString());
                        }
                    }
                }),
                linter(async (current) => {
                    const text = current.state.doc.toString();
                    if (!text.trim()) return [];
                    const parsed = parseDocument(text, { prettyErrors: false });
                    if (parsed.errors.length) {
                        return parsed.errors.map(({ pos, code }) => {
                            const from = Math.min(text.length, pos[0]);
                            const token = syntaxTree(current.state).resolveInner(from, 1);
                            const duplicateEnd = code === "DUPLICATE_KEY" && token.from === from &&
                                (token.name === "Key" || token.parent?.name === "Key") ? token.to : from;
                            const to = Math.min(text.length, Math.max(from + 1, pos[1], duplicateEnd));
                            const message = code === "DUPLICATE_KEY" ? "同一映射中的字段名不能重复。" :
                                code === "BAD_INDENT" || code === "TAB_AS_INDENT" ? "YAML 缩进有误，请使用空格对齐层级。" :
                                "YAML 语法有误，请检查引号、冒号或括号。";
                            return styledDiagnostic(from, to, message, "error");
                        });
                    }
                    if (!isMap(parsed.contents)) return [
                        styledDiagnostic(0, 1, "请填写 YAML 映射。", "error"),
                    ];

                    const controller = new AbortController();
                    pending.current = controller;
                    try {
                        const { data } = await request("/server/route/diagnose", { native_config: text }, "POST", false, controller.signal);
                        return (data as PolicyIssue[]).map((issue) => {
                            const range = issueRange(parsed.contents, issue);
                            return styledDiagnostic(range.from, range.to, issue.message, issue.severity);
                        });
                    } catch (error) {
                        if (controller.signal.aborted) return [];
                        if (error instanceof ApiError && error.status === 422 && error.fields.native_config?.length) {
                            const message: string = error.fields.native_config[0];
                            const line = Math.min(Number(message.match(/第 (\d+) 行/)?.[1] ?? 1), current.state.doc.lines);
                            const { from, to } = current.state.doc.line(line);
                            return [styledDiagnostic(from, to, message, "error")];
                        }
                        return [styledDiagnostic(0, 0, "暂时无法校验路由策略。", "info")];
                    } finally {
                        if (pending.current === controller) pending.current = undefined;
                    }
                }, { delay: 400 }),
            ],
        });
        view.current = editor;
        return () => {
            pending.current?.abort();
            editor.destroy();
            view.current = undefined;
        };
    }, []);

    useEffect(() => {
        const editor = view.current;
        if (editor && editor.state.doc.toString() !== (value ?? "")) {
            editor.dispatch({ changes: { from: 0, to: editor.state.doc.length, insert: value ?? "" }, userEvent: "form.sync" });
        }
    }, [value]);

    useEffect(() => {
        const content = view.current?.contentDOM;
        if (!content) return;
        content.id = id ?? "";
        for (const attr of ["aria-describedby", "aria-invalid"] as const) {
            if (props[attr] == null) content.removeAttribute(attr);
            else content.setAttribute(attr, String(props[attr]));
        }
    }, [id, props["aria-describedby"], props["aria-invalid"]]);

    return <div ref={host} />;
}
