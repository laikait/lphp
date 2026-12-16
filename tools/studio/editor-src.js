import { basicSetup } from 'codemirror';
import { EditorView, keymap, Decoration } from '@codemirror/view';
import { EditorState, Compartment, StateField } from '@codemirror/state';
import { indentWithTab } from '@codemirror/commands';
import { snippetCompletion } from '@codemirror/autocomplete';
import { php, phpLanguage } from '@codemirror/lang-php';
import { json } from '@codemirror/lang-json';
import { css } from '@codemirror/lang-css';
import { javascript } from '@codemirror/lang-javascript';
import { html } from '@codemirror/lang-html';
import { oneDark } from '@codemirror/theme-one-dark';
import { MergeView } from '@codemirror/merge';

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
function complete(context) {
    const word = context.matchBefore(/[\w$]*/);
    if (!word.text && !context.explicit) return null;
    const words = new Set(
        [...context.state.doc.toString().matchAll(/\$?\b[A-Za-z_]\w{2,}/g)].map((m) => m[0])
    );
    return {
        from: word.from,
        options: [...snippets, ...[...words, ...(window.studioSymbols || [])].map((label) => ({ label }))],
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
const twig = () => [html(), twigHighlight];
const language = (path) => ({ php, json, css, js: javascript, html, twig })[path.split('.').pop()]?.() || [];
const theme = () => (document.documentElement.dataset.theme === 'dark' ? oneDark : []);
const mode = new Compartment(),
    colors = new Compartment();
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
                if (e.docChanged) change();
            }),
        ],
    });
    const state = (path, doc) =>
        EditorState.create({
            doc,
            extensions: [
                basicSetup,
                mode.of(language(path)),
                colors.of(theme()),
                keymap.of([indentWithTab]),
                phpLanguage.data.of({ autocomplete: complete }),
                EditorView.updateListener.of((e) => {
                    if (e.docChanged) change();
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
