import { linter } from '@codemirror/lint';
import { basicSetup } from 'codemirror';
import { EditorView, keymap, Decoration } from '@codemirror/view';
import { EditorState, Compartment, StateField } from '@codemirror/state';
import { indentWithTab } from '@codemirror/commands';
import { snippetCompletion } from '@codemirror/autocomplete';
import { php, phpLanguage } from '@codemirror/lang-php';
import { json } from '@codemirror/lang-json';
import { css } from '@codemirror/lang-css';
import { javascript } from '@codemirror/lang-javascript';
import { html, htmlLanguage } from '@codemirror/lang-html';
import { oneDark } from '@codemirror/theme-one-dark';
import { MergeView, diff } from '@codemirror/merge';

const snippets = [
    snippetCompletion("$routes->get('/${path}', ${Handler}::class)->name('${name}');", {
        label: 'routeGet',
        type: 'function',
    }),
    snippetCompletion("$module->hook('${event}', ${Listener}::class);", {
        label: 'registerHook',
        type: 'function',
    }),
    snippetCompletion("$table->string('${name}', 255)->nullable();", {
        label: 'stringColumn',
        type: 'function',
    }),
    snippetCompletion('return new \\App\\Engine\\Http\\JsonResponse(${data});', {
        label: 'jsonResponse',
        type: 'function',
    }),
];
const twigSnippets = [
    snippetCompletion('{% if ${condition} %}\n    ${content}\n{% endif %}', { label: 'twigIf' }),
    snippetCompletion('{% for ${item} in ${items} %}\n    {{ ${item} }}\n{% endfor %}', { label: 'twigFor' }),
    snippetCompletion('{% block ${name} %}\n    ${content}\n{% endblock %}', { label: 'twigBlock' }),
    snippetCompletion("{% extends '${layout}' %}", { label: 'twigExtends' }),
    snippetCompletion("{% include '${partial}' %}", { label: 'twigInclude' }),
];
function complete(context, twigMode = false) {
    const word = context.matchBefore(/[\w$]*/);
    if (!word.text && !context.explicit) return null;
    const local = context.state.doc.toString();
    if (!twigMode && context.matchBefore(/\$this(?:\?|)->\w*$/)) {
        const members = new Map();
        for (const [, method, prop] of local.matchAll(
            /(?:public|private|protected|var)\s+(?:readonly\s+)?(?:function\s+&?(\w+)|(?:[?\w\\|&]+\s+)?\$(\w+))/g
        )) {
            const label = method || prop;
            members.set(label, {
                label,
                type: method ? 'method' : 'property',
                boost: 10,
                info: window.studioSignatures?.get(label),
            });
        }
        if (members.size) return { from: word.from, options: [...members.values()] };
    }
    const words = new Set([...local.matchAll(/\$?\b[A-Za-z_]\w{2,}/g)].map((m) => m[0]));
    return {
        from: word.from,
        options: [
            ...(twigMode ? twigSnippets : snippets),
            ...(window.studioSnippets || []),
            ...[...new Set([...words, ...(window.studioSymbols || [])])].map((label) => ({
                label,
                info: window.studioSignatures?.get(label),
            })),
        ],
    };
}
// Keep HTML completion and indentation while marking Twig expressions, tags and comments.
function twigMarks(doc) {
    const ranges = [];
    for (const match of doc.toString().matchAll(/\{\{[\s\S]*?\}\}|\{%[\s\S]*?%\}|\{#[\s\S]*?#\}/g)) {
        const kind = { '{': 'output', '%': 'tag', '#': 'comment' }[match[0][1]];
        ranges.push(
            Decoration.mark({ class: 'studio-twig-' + kind }).range(
                match.index,
                match.index + match[0].length
            )
        );
    }
    return Decoration.set(ranges);
}
const twigHighlight = StateField.define({
    create: (state) => twigMarks(state.doc),
    update: (marks, tr) => (tr.docChanged ? twigMarks(tr.newDoc) : marks),
    provide: (field) => EditorView.decorations.from(field),
});
const twig = () => [
    html(),
    twigHighlight,
    htmlLanguage.data.of({ autocomplete: (context) => complete(context, true) }),
];
const language = (path) => ({ php, json, css, js: javascript, html, twig })[path.split('.').pop()]?.() || [];
const theme = () => (document.documentElement.dataset.theme === 'dark' ? oneDark : []);
const mode = new Compartment(),
    colors = new Compartment();
const listeners = new WeakMap();
window.createEditor = (parent, change) => {
    const view = new EditorView({
        parent,
        extensions: [
            basicSetup,
            mode.of([]),
            colors.of(theme()),
            keymap.of([indentWithTab]),
            phpLanguage.data.of({ autocomplete: complete }),
            EditorView.updateListener.of((e) => {
                if (e.docChanged) listeners.get(e.view)?.();
            }),
        ],
    });
    listeners.set(view, change);
    const state = (path, doc) =>
        EditorState.create({
            doc,
            extensions: [
                basicSetup,
                mode.of(language(path)),
                ...(path.endsWith('.php')
                    ? [
                          linter(
                              async (view) => {
                                  const doc = view.state.doc;
                                  try {
                                      const { issues } = await window.studioLint(doc.toString());
                                      return issues.map(({ line, message }) => {
                                          const { from, to } = doc.line(
                                              Math.min(doc.lines, Math.max(1, line))
                                          );
                                          return { from, to, message, severity: 'error' };
                                      });
                                  } catch {
                                      return [];
                                  }
                              },
                              { delay: 600 }
                          ),
                      ]
                    : []),
                colors.of(theme()),
                keymap.of([indentWithTab]),
                phpLanguage.data.of({ autocomplete: complete }),
                EditorView.updateListener.of((e) => {
                    if (e.docChanged) listeners.get(e.view)?.();
                }),
            ],
        });
    return {
        get value() {
            return view.state.doc.toString();
        },
        set value(doc) {
            view.dispatch({ changes: { from: 0, to: view.state.doc.length, insert: doc } });
        },
        get state() {
            return view.state;
        },
        open(path, doc, saved) {
            view.setState(saved || state(path, doc));
            this.theme();
            view.requestMeasure();
        },
        theme() {
            view.dispatch({ effects: colors.reconfigure(theme()) });
        },
        go(line) {
            const pos = view.state.doc.line(Math.min(line, view.state.doc.lines)).from;
            view.dispatch({ selection: { anchor: pos }, scrollIntoView: true });
            view.focus();
        },
        insert(text) {
            view.dispatch(view.state.replaceSelection(text));
            view.focus();
        },
        word() {
            const range = view.state.wordAt(view.state.selection.main.head);
            return range ? view.state.sliceDoc(range.from, range.to) : '';
        },
    };
};
window.compareCode = (parent, path, before, after) => {
    const extensions = [
        language(path),
        theme(),
        EditorState.readOnly.of(true),
        EditorView.editable.of(false),
    ];
    return new MergeView({
        parent,
        a: { doc: before, extensions },
        b: { doc: after, extensions },
        collapseUnchanged: { margin: 3, minSize: 8 },
    });
};

// Reapply edits only if the two sets of changes touch disjoint ranges of a verified base.
function combineView(original, disk, generated) {
    if (original == null) return null;
    const edits = [];
    for (const source of [disk, generated]) {
        for (const { fromA, toA, fromB, toB } of diff(original, source, { scanLimit: 500, timeout: 150 })) {
            edits.push({ from: fromA, to: toA, text: source.slice(fromB, toB) });
        }
    }
    edits.sort((a, b) => a.from - b.from || a.to - b.to);
    const chunks = [];
    let last;
    for (const edit of edits) {
        if (last && last.to >= edit.from) {
            if (last.from === edit.from && last.to === edit.to && last.text === edit.text) continue;
            return null;
        }
        chunks.push(original.slice(last?.to ?? 0, edit.from), edit.text);
        last = edit;
    }
    chunks.push(original.slice(last?.to ?? 0));
    return chunks.join('');
}
window.mergeDesignCode = (parent, { path, original, disk, generated }) => {
    const combined = combineView(original, disk, generated);
    const newline = disk.includes('\r\n') ? '\r\n' : '\n';
    const shared = [language(path), theme(), EditorView.lineWrapping, EditorState.lineSeparator.of(newline)];
    const view = new MergeView({
        parent,
        a: {
            doc: generated.replace(/\r?\n/g, newline),
            extensions: [...shared, EditorState.readOnly.of(true), EditorView.editable.of(false)],
        },
        b: {
            doc: (combined ?? disk).replace(/\r?\n/g, newline),
            extensions: [
                ...shared,
                basicSetup,
                EditorView.contentAttributes.of({ 'aria-label': 'Merged template' }),
            ],
        },
        revertControls: 'a-to-b',
        diffConfig: { scanLimit: 500, timeout: 150 },
    });
    const replace = (text) =>
        view.b.dispatch({
            changes: { from: 0, to: view.b.state.doc.length, insert: text.replace(/\r?\n/g, newline) },
        });
    return {
        combined: combined !== null,
        read: () => view.b.state.sliceDoc(),
        reset: () => replace(disk),
        useCanvas: () => replace(generated),
        destroy: () => view.destroy(),
    };
};
