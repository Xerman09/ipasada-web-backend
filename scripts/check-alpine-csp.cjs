#!/usr/bin/env node
/**
 * Phase 31.6: checks every Alpine expression in the Blade views with the parser of Alpine's CSP
 * build (@alpinejs/csp), which the portal runs so its Content Security Policy needs no
 * 'unsafe-eval'. An expression that parser rejects would only fail in the browser, page by page;
 * this finds them all at once. Run: npm run check:alpine
 *
 * Also refused: @js() in views (it writes JSON.parse(...), a global the CSP build cannot call;
 * use @alpine()), and globals such as window, confirm or Math inside expressions.
 */
const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '..');
const dist = fs.readFileSync(path.join(root, 'node_modules/@alpinejs/csp/dist/module.esm.js'), 'utf8');
const start = dist.indexOf('// packages/csp/src/parser.js');
const end = dist.indexOf('// packages/csp/src/evaluator.js');
if (start < 0 || end < 0) throw new Error('The @alpinejs/csp build changed shape; update scripts/check-alpine-csp.cjs.');
const { Tokenizer, Parser } = new Function(`${dist.slice(start, end)}\nreturn { Tokenizer, Parser };`)();

const GLOBALS = new Set([
    'window', 'document', 'confirm', 'alert', 'prompt', 'Math', 'JSON', 'Date', 'Number', 'String', 'Boolean',
    'parseInt', 'parseFloat', 'setTimeout', 'setInterval', 'clearTimeout', 'console', 'localStorage',
    'sessionStorage', 'navigator', 'location', 'fetch', 'Intl', 'Object', 'Array', 'encodeURIComponent',
    'history', 'isNaN', 'URL',
]);

/** Identifiers an expression reads (not property names or object keys). */
function identifiers(node, out = new Set()) {
    if (!node || typeof node !== 'object') return out;
    if (node.type === 'Identifier') out.add(node.name);
    for (const key of Object.keys(node)) {
        if (node.type === 'MemberExpression' && key === 'property' && !node.computed) continue;
        if (node.type === 'ObjectExpression' && key === 'properties') {
            for (const p of node.properties) {
                identifiers(p.value, out);
                if (p.computed) identifiers(p.key, out);
            }
            continue;
        }
        identifiers(node[key], out);
    }
    return out;
}

/** Blade echoes and @alpine()/@js() become a placeholder name, keeping nested braces and parentheses balanced. */
function withoutBlade(text) {
    let out = '';
    let i = 0;
    while (i < text.length) {
        if (text.startsWith('{{', i)) {
            let depth = 0;
            let j = i;
            while (j < text.length) {
                if (text.startsWith('{{', j)) { depth++; j += 2; }
                else if (text.startsWith('}}', j)) { depth--; j += 2; if (!depth) break; }
                else j++;
            }
            out += '__blade';
            i = j;
            continue;
        }
        const directive = text.startsWith('@alpine(', i) ? '@alpine' : text.startsWith('@js(', i) ? '@js' : null;
        if (directive) {
            let depth = 0;
            let j = i + directive.length;
            for (; j < text.length; j++) {
                if (text[j] === '(') depth++;
                else if (text[j] === ')') { depth--; if (!depth) { j++; break; } }
            }
            out += '__blade';
            i = j;
            continue;
        }
        out += text[i++];
    }
    return out;
}

/** HTML start tags with their attribute text (quotes respected, so "=>" or "->" do not end a tag). */
function* tags(text) {
    let i = 0;
    while ((i = text.indexOf('<', i)) !== -1) {
        const m = /^<([a-zA-Z][\w:.-]*)/.exec(text.slice(i, i + 80));
        if (!m) { i++; continue; }
        let j = i + m[0].length;
        let quote = null;
        for (; j < text.length; j++) {
            const c = text[j];
            if (quote) { if (c === quote) quote = null; }
            else if (c === '"' || c === "'") quote = c;
            else if (c === '>') break;
        }
        yield { name: m[1], attrs: text.slice(i + m[0].length, j), at: i };
        i = j;
    }
}

const files = [];
(function collect(dir) {
    for (const f of fs.readdirSync(dir)) {
        const p = path.join(dir, f);
        if (fs.statSync(p).isDirectory()) collect(p);
        else if (f.endsWith('.blade.php')) files.push(p);
    }
})(path.join(root, 'resources/views'));

const attr = /\s((?:x-[a-z][a-z:.-]*)|(?:@[a-z][a-z.:-]*)|(?::[a-z][a-z.-]*))\s*=\s*(["'])([\s\S]*?)\2/g;
const lineOf = (text, index) => text.slice(0, index).split('\n').length;
let problems = 0;
let total = 0;
const report = (file, line, message) => {
    problems++;
    console.log(`${path.relative(root, file)}:${line} ${message}`);
};

for (const file of files) {
    const text = fs.readFileSync(file, 'utf8');
    for (const m of text.matchAll(/@js\(/g)) {
        report(file, lineOf(text, m.index), 'uses @js(); use @alpine() (the CSP build cannot run JSON.parse)');
    }
    for (const tag of tags(text)) {
        if (tag.name.startsWith('x-')) continue; // Blade components: their :attributes are PHP
        attr.lastIndex = 0;
        let m;
        while ((m = attr.exec(tag.attrs))) {
            const [, name, , raw] = m;
            if (/^x-(transition|cloak|ref|teleport|collapse|ignore)/.test(name)) continue;
            let expr = withoutBlade(raw).replace(/&quot;/g, '"').replace(/&#039;/g, "'").replace(/&amp;/g, '&').trim();
            if (!expr) continue;
            if (name === 'x-for') expr = expr.replace(/^[\s\S]*?\s(in|of)\s/, '');
            total++;
            const line = lineOf(text, tag.at);
            try {
                const ast = new Parser(new Tokenizer(expr).tokenize()).parse();
                const globals = [...identifiers(ast)].filter((id) => GLOBALS.has(id));
                if (globals.length) report(file, line, `${name} uses ${globals.join(', ')}: ${expr.slice(0, 120)}`);
            } catch (e) {
                report(file, line, `${name}: ${e.message}: ${expr.slice(0, 120).replace(/\s+/g, ' ')}`);
            }
        }
    }
}

console.log(`${total} Alpine expressions checked, ${problems} problem${problems === 1 ? '' : 's'}.`);
process.exitCode = problems ? 1 : 0;
