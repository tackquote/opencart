/**
 * The grid's browser side: catalog/view/javascript/tack/option-grid.js (cart answers, colors,
 * text, quote rows) and its rows on the quote list in quote-app.js, with a few stand-ins for
 * the page.
 *
 * Mutations, each turns a check here red:
 *   J1 cartOf().add(): treat "no answer" as refused (the shopper would add twice).
 *   J2 quote-app.js sameRow(): compare the product only (two options become one row).
 *   J3 quote-app.js submit(): send option rows as plain products (the option is lost).
 *   J4 quote-app.js addItems(): write the list although it is over the cap.
 *   J5 option-grid.js: leave out `themeButton` (the shared grid stops, no grid at all).
 *   J6 palette(): keep green, red and amber whatever the page's color is.
 *   J7 dress(): do not pass --tq-good, --tq-bad and --tq-warn on.
 *   J8 border(): answer null always (no lines around the boxes on a mid-gray page).
 *   J9 dress(): write over a theme's own --tq-input-border.
 *   J10 quote-app.js: add a product page's row without asking for its options, leave out the
 *       chosen ones, or add a tile whose product needs a choice.
 *
 * Run: node tests/option-grid-browser.test.js   (exit 0 = all passed)
 */
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

class El {
  constructor() {
    this.children = [];
    this.on = {};
    this.attrs = {};
    this.value = '';
    this.hidden = false;
    this.disabled = false;
    this.classList = { add() {}, remove() {}, toggle() {} };
  }
  setAttribute(name, value) {
    this.attrs[name] = value;
  }
  getAttribute(name) {
    return this.attrs[name] || null;
  }
  appendChild(child) {
    this.children.push(child);
  }
  addEventListener(name, fn) {
    this.on[name] = fn;
  }
  focus() {}
}

const js = (file) => path.join(__dirname, '../catalog/view/javascript/tack', file);
global.window = {};
global.document = { addEventListener() {}, readyState: 'loading' };
const grid = require(js('option-grid.js'));

test('the cart says what went in, what did not, and when it cannot tell', async () => {
  let changed = 0;
  const cart = (answer) => grid.cartOf('/cart', () => answer, () => { changed += 1; });
  const lines = [{ id: '5:51,8:81', quantity: 2 }];

  const added = await cart(Promise.resolve({ added: ['5:51,8:81'], refused: [], reasons: {} })).add(lines);
  assert.deepEqual([added.added, added.unsure, changed], [['5:51,8:81'], false, 1]);

  const refused = await cart(Promise.reject({ code: 'token' })).add(lines);
  assert.deepEqual([refused.refused, refused.unsure, changed], [['5:51,8:81'], false, 1]);

  const lost = await cart(Promise.reject(null)).add(lines);
  assert.deepEqual([lost.refused, lost.unsure, changed], [[], true, 2]);
});

test("a page that is not the extension's answer is no answer", async () => {
  global.fetch = () => Promise.resolve({ json: () => Promise.reject(new Error('<html>')) });
  await assert.rejects(grid.post('/x', {}), (error) => error === null);
  global.fetch = () => Promise.resolve({ json: () => Promise.resolve({ success: false, code: 'token' }) });
  await assert.rejects(grid.post('/x', {}), (error) => error.code === 'token');
});

test('green, red and amber are used only where they can be read', () => {
  // WCAG 2 contrast, worked out here on its own.
  const light = (c) => {
    const [r, g, b] = c.map((n) => (n / 255 <= 0.04045 ? n / 255 / 12.92 : ((n / 255 + 0.055) / 1.055) ** 2.4));
    return 0.2126 * r + 0.7152 * g + 0.0722 * b + 0.05;
  };
  const on = (gray) => {
    const p = grid.palette({ page: [gray, gray, gray, 1], text: null, fill: null, words: null });
    return [p.good, p.bad, p.warn].map((c) => c.slice(0, 3));
  };
  for (let gray = 0; gray <= 255; gray++) {
    for (const c of on(gray)) {
      const pair = [light(c), light([gray, gray, gray])];
      const ratio = Math.max(...pair) / Math.min(...pair);
      assert.ok(ratio >= 4.5, `${c} on gray ${gray} is ${ratio.toFixed(2)}:1`);
    }
  }

  // On a white and on a black page they are the shared grid's own.
  const sheet = fs.readFileSync(js('shared/option-grid.js'), 'utf8');
  ['good', 'bad', 'warn'].forEach((name, i) => {
    const own = [...sheet.matchAll(new RegExp(`var\\(--tq-${name},#(\\w{6})\\)`, 'g'))].map((m) =>
      m[1].match(/../g).map((hex) => parseInt(hex, 16))
    );
    assert.deepEqual(own, [on(255)[i], on(0)[i]], name);
  });
});

test("the boxes' lines can be seen on a mid-gray page and are today's anywhere else", () => {
  Object.assign(document, { querySelector: () => null, getElementById: () => null });
  // WCAG 2 contrast, worked out here on its own.
  const light = (c) => {
    const [r, g, b] = c.map((n) => (n / 255 <= 0.04045 ? n / 255 / 12.92 : ((n / 255 + 0.055) / 1.055) ** 2.4));
    return 0.2126 * r + 0.7152 * g + 0.0722 * b + 0.05;
  };
  const ratio = (a, b) => Math.max(light(a), light(b)) / Math.min(light(a), light(b));
  const rgb = (c) => `rgb(${c.join(', ')})`;
  // What the page's script puts on the grid for the boxes; `own` is a theme's.
  const line = (page, text, own = '') => {
    const set = {};
    window.getComputedStyle = () => ({ backgroundColor: rgb(page), color: rgb(text), getPropertyValue: () => own });
    grid.dress({ parentElement: null, style: { setProperty: (name, value) => (set[name] = value) } });
    assert.ok(set['--tq-bg'], 'the page was read');
    return set['--tq-input-border'];
  };
  // The shared grid's own line on that page: gray at 40%.
  const sheet = fs.readFileSync(js('shared/option-grid.js'), 'utf8');
  assert.ok(sheet.includes("'var(--tq-input-border,rgba(127,127,127,.4))'"), 'the line this test is about');
  const today = (page) => ratio(page.map((n) => Math.round(127 * 0.4 + n * 0.6)), page);
  const check = (page, text) => {
    const now = line(page, text);
    if (today(page) >= 1.3) assert.equal(now, undefined, `${page} keeps today's line`);
    else assert.ok(now && ratio(now.match(/\d+/g).map(Number), page) >= 3, `${now} on ${page}`);
  };
  for (let gray = 0; gray <= 255; gray++) for (const text of [0, 51, 255]) check([gray, gray, gray], [text, text, text]);
  for (let n = 0; n < 216; n++) check([n % 6, Math.floor(n / 6) % 6, Math.floor(n / 36)].map((c) => c * 51), [34, 34, 34]);

  // White, light and dark pages are not touched; mid-gray ones are.
  for (const gray of [0, 17, 34, 51, 68, 204, 221, 238, 245, 255])
    assert.equal(line([gray, gray, gray], [0, 0, 0]), undefined, `gray ${gray}`);
  for (const gray of [96, 112, 128, 136, 153, 170]) assert.ok(line([gray, gray, gray], [0, 0, 0]), `gray ${gray}`);
  // A theme's own line stays.
  assert.equal(line([128, 128, 128], [0, 0, 0], ' #123456'), undefined);
});

test('a typed box becomes a row that names its options', () => {
  const rows = grid.rowsOf(
    { name: 'Tee', model: 'TEE', grid: { currency: 'EUR' } },
    '42',
    [
      { cell: { id: '5:51,8:81', label: 'S / Red' }, quantity: 3, unitPrice: 48 },
      { cell: { id: '5:52,8:81', label: 'S / Blue' }, quantity: 1 },
    ],
    (amount, currency) => `${amount} ${currency}`
  );
  assert.deepEqual(rows, [
    { productId: 42, option: '5:51,8:81', sku: 'TEE', name: 'Tee (S / Red)', price: '48 EUR', qty: 3 },
    { productId: 42, option: '5:52,8:81', sku: 'TEE', name: 'Tee (S / Blue)', price: '', qty: 1 },
  ]);
});

test('the quote list keeps options apart, refuses what does not fit, and sends each once', async () => {
  const root = new El();
  const found = {};
  root.attrs['data-config'] = JSON.stringify({ submitUrl: '/quote', text: { errorListFull: 'Full' } });
  root.querySelector = (selector) => (found[selector] = found[selector] || new El());
  root.querySelectorAll = () => [];
  const kept = {};
  global.window = {
    localStorage: {
      getItem: (key) => kept[key] || null,
      setItem: (key, value) => { kept[key] = value; },
    },
    addEventListener() {},
    setTimeout: () => 0,
  };
  global.document = {
    body: new El(),
    addEventListener() {},
    getElementById: (id) => (id === 'tackquote-app' ? root : null),
    createElement: () => new El(),
    querySelector: () => null,
    querySelectorAll: () => [],
  };
  // A list written by 1.6.0 has no `option`: it is the product itself, as before.
  kept.tack_quote_list = JSON.stringify([{ productId: 42, name: 'Tee', qty: 2 }]);
  const sent = [];
  global.fetch = (_, options) => {
    sent.push(new URLSearchParams(options.body));
    return Promise.resolve({ json: () => Promise.resolve({ success: 'Sent' }) });
  };
  require(js('quote-app.js'));
  const list = window.TackQuoteList;
  const row = (option, qty) => ({ productId: 42, option, sku: 'TEE', name: `Tee ${option}`, price: '', qty });
  const saved = () => JSON.parse(kept.tack_quote_list).map((item) => [item.option, item.qty]);

  assert.equal(list.add([row('8:81', 3), row('8:82', 1)]), true);
  assert.equal(list.add([row('8:81', 2)]), true);
  assert.deepEqual(saved(), [['', 2], ['8:81', 5], ['8:82', 1]]);

  const many = Array.from({ length: 499 }, (_, i) => row(`9:${i + 1}`, 1));
  assert.equal(list.add(many), false);
  assert.equal(found['[data-tackquote-error]'].textContent, 'Full');
  assert.equal(saved().length, 3, 'all or none');

  found['[name="email"]'].value = 'buyer@example.com';
  found['[data-tackquote-submit]'].on.click();
  await new Promise((resolve) => setImmediate(resolve));
  assert.deepEqual([sent[0].get('items[0][product_id]'), sent[0].get('items[0][quantity]'), sent[0].get('items[1][product_id]')], ['42', '2', null]);
  assert.deepEqual(JSON.parse(sent[0].get('option_items')), [
    { product_id: 42, option: '8:81', quantity: 5 },
    { product_id: 42, option: '8:82', quantity: 1 },
  ]);
  assert.deepEqual(saved(), []);
});

test('the product page\'s button and a tile ask the store about the options', async () => {
  const root = new El();
  root.attrs['data-config'] = JSON.stringify({ submitUrl: '/quote', rowUrl: '/row', listEnabled: true, listingButtons: true, text: { added: 'Added' } });
  root.querySelector = () => new El();
  root.querySelectorAll = () => [];
  const [add, note] = [new El(), new El()];
  const block = new El();
  block.attrs = { 'data-product-id': '42', 'data-name': 'Tee', 'data-sku': 'TEE' };
  block.querySelector = (what) => ({ '[data-tackquote-add]': add, '[data-tackquote-note]': note })[what] || null;
  const fields = [
    { name: 'option[8]', type: 'select-one', value: '82' },
    { name: 'option[5]', type: 'radio', value: '51', checked: true },
    { name: 'option[5]', type: 'radio', value: '52', checked: false },
    { name: 'option[3][]', type: 'checkbox', value: '31', checked: true },
    { name: 'option[3][]', type: 'checkbox', value: '32', checked: true },
    { name: 'option[4]', type: 'text', value: 'Hi' },
  ];
  const tile = new El();
  const card = new El();
  card.querySelector = () => null;
  tile.querySelector = () => null;
  const hidden = { value: '7', closest: (what) => (what === 'form' ? tile : card) };
  const kept = {};
  global.window = {
    localStorage: { getItem: (key) => kept[key] || null, setItem: (key, value) => { kept[key] = value; } },
    setTimeout: () => 0,
    location: {},
  };
  global.document = {
    body: new El(),
    addEventListener() {},
    getElementById: () => root,
    createElement: () => new El(),
    querySelector: (what) => (what === '[data-tackquote-product]' ? block : null),
    querySelectorAll: (what) => (what.startsWith('[name') ? fields : what.startsWith('.product-thumb') ? [hidden] : []),
  };
  let answer;
  const asked = [];
  global.fetch = (url, options) => {
    asked.push([url, ...new URLSearchParams(options.body).values()]);
    return answer ? Promise.resolve({ json: () => Promise.resolve(answer) }) : Promise.reject(new Error('away'));
  };
  delete require.cache[require.resolve(js('quote-app.js'))];
  require(js('quote-app.js'));
  const press = async (button) => {
    button.on.click({ preventDefault() {} });
    await new Promise((resolve) => setImmediate(resolve));
  };
  const saved = () => JSON.parse(kept.tack_quote_list || '[]').map((row) => [row.productId, row.option, row.name, row.price]);

  answer = { error: 'Choose Size', href: '/tee' };
  await press(add);
  assert.deepEqual([note.textContent, saved(), add.disabled], ['Choose Size', [], false]);
  answer = { option: '5:51,8:82', name: 'Tee (Size: M)', price: '$9' };
  await press(add);
  assert.deepEqual(saved(), [[42, '5:51,8:82', 'Tee (Size: M)', '$9']]);
  assert.equal(note.textContent, 'Added');
  assert.deepEqual([asked[1][1], JSON.parse(asked[1][2])], ['42', { 8: '82', 5: '51', 3: ['31', '32'], 4: 'Hi' }]);

  const button = tile.children[0];
  answer = { error: 'Choose Size', href: '/index.php?product_id=7' };
  await press(button);
  assert.deepEqual([window.location.href, saved().length], ['/index.php?product_id=7', 1]);
  answer = null;
  await press(button);
  assert.equal(saved().length, 2, 'no answer: added, and the server says it at the end');
});

test('the page gives the shared grid everything it calls', async () => {
  const shared = fs.readFileSync(js('shared/option-grid.js'), 'utf8');
  const called = [...new Set([...shared.matchAll(/\bctx\.(\w+)\(/g)].map((m) => m[1]))];
  assert.ok(called.includes('canCart') && called.includes('quote'), 'the names were read');

  let given = null;
  const set = {};
  const attributes = { 'data-tackquote-grid': '7', 'data-url': '/option_grid', 'data-script': 's.js' };
  const host = {
    getAttribute: (name) => attributes[name] || '',
    style: { setProperty: (name, value) => (set[name] = value) },
    parentElement: null,
    remove() {
      throw new Error('the grid was taken off the page');
    },
  };
  const window = {
    TackQuoteList: { add() {}, open() {} },
    TackQuoteOptionGrid: { moneyLike: () => String, mount: (_, ctx) => (given = ctx) },
    getComputedStyle: () => ({ backgroundColor: 'rgb(136, 136, 136)', color: 'rgb(0, 0, 0)', getPropertyValue: () => '' }),
  };
  const document = {
    readyState: 'complete',
    querySelectorAll: () => [host],
    querySelector: () => null,
    getElementById: () => null,
  };
  const data = { status: 'ok', token: 't', name: 'Tee', text: {}, money: '$1.00', cart: true };
  const fetch = async () => ({ json: async () => ({ success: true, data }) });
  vm.runInNewContext(fs.readFileSync(js('option-grid.js'), 'utf8'), {
    window,
    document,
    fetch,
    URLSearchParams,
    Intl,
  });
  for (let i = 0; i < 20 && !given; i++) await new Promise((done) => setTimeout(done, 5));
  assert.ok(given, 'the grid was drawn');
  assert.deepEqual([...called, 'openQuote'].filter((name) => typeof given[name] !== 'function'), []);
  for (const name of ['--tq-good', '--tq-bad', '--tq-warn']) assert.equal(set[name], 'rgb(0, 0, 0)', name);
});

test('the layout module\'s button sends the chosen options too', async () => {
  const twig = fs.readFileSync(path.join(__dirname, '../catalog/view/template/module/tackquotes.twig'), 'utf8');
  const script = twig.match(/<script[^>]*><!--([\s\S]*?)\/\/--><\/script>/)[1].replace('{{ tackquote_uid }}', 'one');
  const el = {};
  const fields = [
    { name: 'option[8]', type: 'select-one', value: '82' },
    { name: 'option[5]', type: 'radio', value: '52', checked: false },
    { name: 'option[3][]', type: 'checkbox', value: '31', checked: true },
  ];
  const document = {
    getElementById: (id) => (el[id] = el[id] || Object.assign(new El(), { style: {} })),
    querySelectorAll: () => fields,
  };
  let sent;
  const fetch = (_, options) => {
    sent = new URLSearchParams(options.body);
    return answer ? Promise.resolve({ json: () => Promise.resolve(answer) }) : Promise.reject(new Error('offline'));
  };
  let answer = { success: 'Sent' };
  vm.runInNewContext(script, { document, fetch, URLSearchParams });
  el['one-submit'].on.click();
  assert.deepEqual(JSON.parse(sent.get('option')), { 8: '82', 3: ['31'] });

  // The form follows the page's quantity until the shopper types one in it.
  const open = el['one-open-btn'];
  const own = el['one-quantity'];
  for (const wanted of ['6', '9']) {
    document.getElementById('input-quantity').value = wanted;
    open.on.click();
    assert.equal(own.value, wanted);
  }
  own.value = '3';
  own.on.input();
  open.on.click();
  assert.equal(own.value, '3');

  // Only the newest message is in the page.
  const press = async () => {
    el['one-submit'].on.click();
    await new Promise((resolve) => setImmediate(resolve));
    return ['error', 'success'].map((id) => [el[`one-${id}`].textContent, el[`one-${id}`].style.display]);
  };
  assert.deepEqual(await press(), [['', 'none'], ['Sent', 'block']]);
  // An error, the limit's too, leaves the form filled in and ready to send again.
  el['one-email'].value = 'a@example.com';
  el['one-note'].value = 'Blue please';
  answer = { error: 'Email missing' };
  assert.deepEqual(await press(), [['Email missing', 'block'], ['', 'none']]);
  assert.deepEqual(
    ['email', 'note', 'quantity'].map((id) => el[`one-${id}`].value),
    ['a@example.com', 'Blue please', '3']
  );
  assert.equal(el['one-submit'].disabled, false);
  answer = null;
  assert.deepEqual(await press(), [['Could not reach TackQuote. Please try again.', 'block'], ['', 'none']]);
});

test('no id of one form is in another, and every label names a field of its own form', () => {
  const read = (file) => fs.readFileSync(path.join(__dirname, '../catalog/view/template', file), 'utf8');
  const ids = (twig) => [...twig.matchAll(/\sid="([^"]+)"/g)].map((m) => m[1]);
  const twigs = { module: read('module/tackquotes.twig'), list: read('quote/drawer.twig') };
  for (const twig of Object.values(twigs)) {
    const own = ids(twig);
    assert.ok(own.length > 5);
    assert.equal(new Set(own).size, own.length);
    for (const [, name] of twig.matchAll(/\s(?:for|aria-labelledby|aria-describedby)="([^"]+)"/g)) assert.ok(own.includes(name), name);
  }
  // The module can be on the page twice, so each of its ids starts with its own number.
  assert.deepEqual(ids(twigs.module).filter((id) => !id.startsWith('{{ tackquote_uid }}-')), []);
  assert.deepEqual(ids(twigs.list).filter((id) => !id.startsWith('tackquote-list-') && id !== 'tackquote-app'), []);
});
