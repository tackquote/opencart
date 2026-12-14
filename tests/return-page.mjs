// Runs catalog/view/connect/return.html's inline script against fake locations (1.5.0).
// Mutations (applied, red, restored): drop the `//` checks; drop the origin prefix.
// Run: node tests/return-page.mjs catalog/view/connect/return.html   (exit 0 = all passed)
import { readFileSync } from 'node:fs';
const html = readFileSync(process.argv[2], 'utf8');
const script = html.match(/<script>([\s\S]*?)<\/script>/)[1];
const T = '0123456789abcdef0123456789abcdef', C = 'c'.repeat(43), S = 's'.repeat(43);
function run(origin, path, search) {
  let target = null; const text = { textContent: '' };
  const window = { location: { origin, pathname: path, search, replace: (u) => { target = u; } } };
  const document = { getElementById: () => text };
  new Function('window', 'document', 'URLSearchParams', script)(window, document, URLSearchParams);
  return target;
}
const tail = 'extension/tack/catalog/view/connect/return.html';
const q = `?admin=admin&user_token=${T}&code=${C}&state=${S}`;
const cases = [
  ['plain', run('https://shop.test', `/${tail}`, q), `https://shop.test/admin/index.php?route=extension/tack/module/tackquotes.callback&user_token=${T}&code=${C}&state=${S}`],
  ['sub path', run('https://shop.test', `/shop/${tail}`, q), `https://shop.test/shop/admin/index.php?route=extension/tack/module/tackquotes.callback&user_token=${T}&code=${C}&state=${S}`],
  ['// base refused', run('https://shop.test', `//evil.example/${tail}`, q), null],
  ['// inside refused', run('https://shop.test', `/a//b/${tail}`, q), null],
  ['bad admin refused', run('https://shop.test', `/${tail}`, q.replace('admin=admin', 'admin=..%2Fx')), null],
  ['bad token refused', run('https://shop.test', `/${tail}`, q.replace(T, 'zz')), null],
  ['cancel', run('https://shop.test', `/${tail}`, `?admin=admin&user_token=${T}&error=access_denied&state=${S}`), `https://shop.test/admin/index.php?route=extension/tack/module/tackquotes.callback&user_token=${T}&error=access_denied&state=${S}`],
  ['foreign error refused', run('https://shop.test', `/${tail}`, `?admin=admin&user_token=${T}&error=x&state=${S}`), null],
];
let bad = 0;
for (const [name, got, want] of cases) { const ok = got === want; if (!ok) bad++; console.log(`${ok ? 'ok  ' : 'FAIL'} ${name}${ok ? '' : ` got=${got}`}`); }
process.exit(bad ? 1 : 0);
