function screenAmount(left, op, right) {
    if (left === '' || right === '') return '';
    function units(text) {
        const m = /^(-?)(\d{1,12})(?:\.(\d{1,2}))?$/.exec(text);
        if (!m) throw new Error('Check amount');
        return (m[1] ? -1n : 1n) * BigInt(m[2] + (m[3] || '').padEnd(2, '0'));
    }
    const a = units(left),
        b = units(right);
    let [n, d] = {
        '+': [a + b, 1n],
        '-': [a - b, 1n],
        '*': [a * b, 100n],
        '/': [a * 100n, b],
        '%': [a * b, 10000n],
    }[op];
    if (!d) throw new Error('Cannot divide by zero');
    const minus = n < 0n !== d < 0n;
    if (n < 0n) n = -n;
    if (d < 0n) d = -d;
    const result = (n + d / 2n) / d;
    if (n > 9223372036854775807n || result > 999999999999n) throw new Error('Amount too large');
    return (
        (minus && result ? '-' : '') + String(result / 100n) + '.' + String(result % 100n).padStart(2, '0')
    );
}

function evaluateFormula(formula, read) {
    let result = read(formula.left);
    for (const step of [formula, ...(formula.steps || [])]) {
        const value = /^-?\d+(?:\.\d+)?$/.test(step.right) ? step.right : read(step.right);
        result = screenAmount(result, step.op, value);
    }
    return result;
}
