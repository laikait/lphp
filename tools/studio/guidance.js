'use strict';

let builderKeys = null,
    helpController;
const mode = $('experience');
mode.value = localStorage.getItem('studio.experience') === 'Beginner' ? 'Beginner' : 'Advanced';
function setExperience() {
    const basic = mode.value === 'Beginner';
    document.body.classList.toggle('beginner', basic);
    for (const item of $('tools').children) {
        if (!item.dataset.tool) continue;
        item.hidden =
            basic &&
            ![
                'Dashboard',
                'Projects',
                'Design library',
                'Studio workspace',
                'Application builder',
                'Application pages',
                'Visual builder',
                'Templates',
                'Media',
                'Live dashboard',
                'Query builder',
                'Test studio',
                'Documentation',
                'Backups',
                'Project settings',
                'Config manager',
                'Environment manager',
            ].includes(item.dataset.tool);
    }
    localStorage.setItem('studio.experience', mode.value);
}
mode.onchange = () => {
    setExperience();
    builderKeys?.mode?.(mode.value === 'Beginner');
    message(
        mode.value === 'Beginner'
            ? 'Open Visual builder for the guided steps. Choose Advanced to show all tools.'
            : 'All Studio tools are available.'
    );
};
function focusStudio(enabled) {
    document.body.classList.toggle('studioFocus', enabled);
    if (enabled && document.fullscreenEnabled && !document.fullscreenElement) {
        document.documentElement.requestFullscreen().catch(() => {
            message('Browser full screen is unavailable. Focus mode is still active.');
        });
    } else if (!enabled && document.fullscreenElement) {
        document.exitFullscreen().catch(() => {});
    }
    $('focusStudio').textContent = enabled ? 'Exit focus' : 'Focus';
    $('focusStudio').setAttribute('aria-pressed', String(enabled));
}
document.addEventListener('fullscreenchange', () => {
    if (!document.fullscreenElement) focusStudio(false);
});
$('focusStudio').onclick = () => focusStudio(!document.body.classList.contains('studioFocus'));
const tips = {
    'Screen title':
        'Studio derives the module folder, table and URL from this title. Expand Names and access to customize them.',
    'Group folder':
        'Use capitalized folders separated by slashes, for example Billing/Sales. Leave it empty for a top-level module.',
    'New field': 'Enter a user-facing label. Studio will suggest a database column name.',
    'Data key': 'Use a unique lowercase column name starting with a letter. Use underscores between words.',
    'Field type': 'Choose how people enter the value. Choice and Toggle fields can drive workflow actions.',
    'Form layout':
        'Sections show all groups, Tabs switch between groups and Steps guide users through them in order.',
    'Approval roles in order': 'Use comma-separated role names. Each role needs update access too.',
    'Approvers in order': 'Choose one role per stage. Each stage can approve or reject the record.',
    'Visible with permission':
        'Supply a capability name, for example orders.view. Your controller supplies the permissions map.',
    'View name': 'Use a short name without a file extension. Put the directory in Folder.',
    Folder: 'Choose a path such as client/shop. A project design will be saved under templates/.',
    'Style scope':
        'Base applies across devices. Mobile and Tablet override styles at the configured breakpoints.',
    'Resize grid': 'Choose the number of divisions for width snapping or Free for percentage sizing.',
    'Sample data': 'Enter JSON matching your bindings. Preview changes stay in Studio.',
    Aggregate:
        'Selected columns group results. COUNT counts rows. Other functions use the measure or calculation.',
    'Join table':
        'Choose another table and match the two key columns. Left join keeps unmatched base records.',
    'Widget title': 'The dashboard stores the query definition and reads current rows whenever it refreshes.',
};
function contextualHelp() {
    const help = node(
        'p',
        'Focus a setting for guidance. Ctrl S reviews changes, Ctrl Z undoes an edit and Ctrl Shift F opens search.'
    );
    help.className = 'studioHint';
    help.setAttribute('aria-live', 'polite');
    const lookup = (e) => {
        const el = e.composedPath()[0];
        if (!el.matches?.('input,select,textarea')) return;
        const name =
            el.getAttribute('aria-label') ||
            [...(el.labels || [])]
                .map((l) => l.firstChild?.textContent)
                .join(' ')
                .trim();
        const tip =
            tips[name] ||
            el.title ||
            el.placeholder ||
            (el.disabled ? 'This setting belongs to the saved design.' : null);
        if (tip) help.textContent = name + ' · ' + tip;
        else if (name)
            help.textContent =
                name +
                ' · ' +
                (el.type === 'checkbox'
                    ? 'Turn this option on or off and check the preview.'
                    : el.tagName === 'SELECT'
                      ? 'Choose an option and check the preview before saving.'
                      : 'Edit the value, then review the generated changes.');
    };
    helpController?.abort();
    helpController = new AbortController();
    panel.addEventListener('focusin', lookup, { signal: helpController.signal });
    return help;
}
function moduleGuide({
    setup,
    columns,
    logic,
    title,
    label,
    starter,
    fields,
    select,
    review,
    actions,
    journal,
    saveField,
    addField,
    canInsert,
}) {
    const guide = node('article');
    guide.className = 'studioGuide';
    panel.prepend(guide);
    const tools = bar(guide),
        tabs = bar(guide),
        summary = node('div');
    const undo = button('Undo', () => journal.undo()),
        redo = button('Redo', () => journal.redo());
    const pages = [setup, columns, logic, summary];
    let position = 0,
        enabled = mode.value === 'Beginner';
    const toggle = button('Guided steps', () => {
        enabled = !enabled;
        go(0);
    });
    tools.append(toggle, undo, redo);
    guide.append(contextualHelp(), summary);
    const labels = ['Name and starter', 'Fields and preview', 'Workflows', 'Review'];
    const steps = labels.map((text, i) => button(i + 1 + ' · ' + text, () => go(i)));
    tabs.append(...steps);
    const next = button('Next', () => go(position + 1)),
        prev = button('Back', () => go(position - 1));
    const finish = button('Review files', () => review.click());
    finish.className = 'primary';
    tools.append(prev, next, finish);
    function go(i) {
        position = Math.max(0, Math.min(3, i));
        toggle.textContent = enabled ? 'Show all steps' : 'Guided steps';
        toggle.setAttribute('aria-pressed', String(enabled));
        prev.hidden = tabs.hidden = !enabled;
        prev.disabled = !position;
        next.hidden = !enabled || position === 3;
        finish.hidden = !enabled || position !== 3;
        review.hidden = enabled;
        pages.forEach((el, k) => {
            el.hidden = enabled ? k !== position : k === 3;
        });
        steps.forEach((step, k) => step.setAttribute('aria-current', k === position ? 'step' : 'false'));
        if (enabled && position === 3) {
            summary.replaceChildren(node('h2', title.value || 'Untitled screen'));
            grid(
                summary,
                fields().map((f) => ({
                    field: f.label,
                    column: f.name,
                    type: f.type,
                    required: f.nullable ? 'No' : 'Yes',
                })),
                false
            );
            summary.append(
                node(
                    'p',
                    'Review files opens a diff. Applying creates source files. Run database migrations separately.'
                )
            );
        }
    }
    function invalid(el, text) {
        el.setAttribute('aria-invalid', 'true');
        el.closest('details')?.setAttribute('open', '');
        const tip = node('p', text);
        tip.className = 'fieldProblem';
        tip.setAttribute('role', 'alert');
        el.parentElement.after(tip);
        el.focus();
        const clear = () => {
            el.removeAttribute('aria-invalid');
            tip.remove();
        };
        el.addEventListener('input', clear, { once: true });
        throw Error(text);
    }
    const validate = () => {
        guide.parentElement.querySelectorAll('.fieldProblem').forEach((el) => el.remove());
        panel.querySelectorAll('[aria-invalid=true]').forEach((el) => el.removeAttribute('aria-invalid'));
        if (!title.value.trim()) {
            go(0);
            invalid(title, 'Enter a title such as Customer orders.');
        }
        if (!fields().length) {
            go(1);
            invalid(label, 'Add a field or choose a starter with fields.');
        }
        const used = new Set(['id', 'created_at', 'updated_at', 'deleted_at']);
        for (const [i, f] of fields().entries()) {
            let issue = '';
            if (used.has(f.name) || !/^[a-z][a-z0-9_]{0,62}$/.test(f.name))
                issue =
                    'Choose a unique lowercase data key, for example ' +
                    (screenKey(f.label) || 'field') +
                    '_' +
                    (i + 1) +
                    '.';
            if (f.widget === 'relation' && !f.relation)
                issue = 'Choose the related module and its display column.';
            if (['select', 'radio'].includes(f.widget) && !f.choices?.trim())
                issue = 'Enter comma-separated choices, for example Open,Closed.';
            if (issue) {
                go(1);
                select(i);
                const inputs = [...columns.querySelectorAll('input,select')];
                const find = (text) => inputs.find((el) => el.labels?.[0]?.textContent.startsWith(text));
                invalid(
                    find(
                        f.widget === 'relation'
                            ? 'Related module'
                            : issue.startsWith('Enter')
                              ? 'Choices'
                              : 'Data key'
                    ) ||
                        find('Field label') ||
                        label,
                    issue
                );
            }
            used.add(f.name);
        }
    };
    go(0);
    builderKeys = {
        review,
        undo,
        redo,
        mode: (basic) => {
            enabled = basic;
            go(position);
        },
    };
    if (canInsert) fieldLibrary(actions, saveField, addField);
    return validate;
}
function fieldLibrary(host, read, insert) {
    const details = node('details');
    details.append(node('summary', 'Project field library'));
    host.after(details);
    const row = bar(details),
        list = field(row, 'Reusable field', '', []);
    const scope = 'field.library';
    const update = async () => {
        const { items } = await api('sharedDrafts', { scope });
        list.replaceChildren(...items.map((i) => new Option(i.label, i.id)));
    };
    actionGroup(
        row,
        button('Save selected field', async () => {
            const field = read();
            if (!field) throw Error('Select a field first.');
            const {
                label,
                type,
                widget,
                size,
                scale,
                choices,
                nullable,
                required,
                minimum,
                maximum,
                format,
                width,
                errorText,
                list: visible,
            } = field;
            if (['calculated', 'relation', 'rows'].includes(widget))
                throw Error('Use a standalone field. These settings rely on other columns.');
            await api('sharedDrafts', {
                scope,
                label: label + ' · ' + type,
                data: {
                    label,
                    type,
                    widget,
                    size,
                    scale,
                    choices,
                    nullable,
                    required,
                    minimum,
                    maximum,
                    format,
                    width,
                    errorText,
                    list: visible,
                },
            });
            await update();
        }),
        button('Insert saved field', async () => {
            if (!list.value) throw Error('Save or select a field first.');
            const { data } = await api('sharedDrafts', { scope, id: list.value });
            insert(data);
        })
    );
    details.ontoggle = run(async () => {
        if (details.open) await update();
    });
}
