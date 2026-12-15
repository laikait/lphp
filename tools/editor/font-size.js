import { ChevronDown } from 'lucide';
import { element, menu, icon } from './controls.js';

export function fontSizeControl(editor, group, blocks) {
    const wrapper = element('div', 'le-size');
    const input = element('input');
    input.type = 'text';
    input.inputMode = 'numeric';
    input.placeholder = 'Size';
    input.autocomplete = 'off';
    input.title = 'Font size in pixels (8–120)';
    input.setAttribute('aria-label', input.title);
    const options = [8, 10, 12, 14, 16, 18, 20, 24, 28, 32, 36, 40, 48, 56, 64, 72, 96, 120];
    const presets = menu('Font size presets', [['', 'Default'], ...options.map(n => [String(n), n + ' px'])],
        value => apply(value, true));
    const arrow = element('div', 'le-size-arrow');
    arrow.append(icon(ChevronDown), presets);
    wrapper.append(input, element('span', '', 'px'), arrow);
    group.append(blocks, wrapper);

    let dirty = false;
    function refresh() {
        if (dirty) return;
        const value = editor.getAttributes('textStyle').fontSize?.replace(/px$/, '') || '';
        input.value = value;
        presets.value = value;
    }
    function apply(value, focus) {
        dirty = false;
        input.setCustomValidity('');
        if (value && (!/^\d+$/.test(value) || Number(value) < 8 || Number(value) > 120)) {
            if (focus) {
                dirty = true;
                input.setCustomValidity(editor.t('Enter a whole number from 8 to 120.'));
                input.reportValidity();
            } else refresh();
            return;
        }
        const chain = editor.chain();
        if (focus) chain.focus();
        if (value) chain.setFontSize(Number(value) + 'px').run();
        else chain.unsetFontSize().run();
        refresh();
    }
    input.onfocus = () => input.select();
    input.oninput = () => {
        input.setCustomValidity('');
        dirty = true;
    };
    input.onblur = () => { if (dirty) apply(input.value.trim(), false); };
    input.onkeydown = event => {
        if (event.key === 'Enter') {
            event.preventDefault();
            apply(input.value.trim(), true);
        } else if (event.key === 'Escape') {
            event.stopPropagation();
            dirty = false;
            input.setCustomValidity('');
            refresh();
            editor.commands.focus();
        }
    };
    return refresh;
}
