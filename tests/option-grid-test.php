<?php

/**
 * The size and color grid: system/library/option_grid.php, catalog/controller/option_grid.php,
 * its place on the product page and its lines in a quote request.
 *
 * Required by tests/run.php after its harness (check(), assertSame(), assertTrue(),
 * RecordingApiClient, RegTestCache, PRODUCT_HTML).
 *
 * The cart arithmetic asserted here is OpenCart's own (system/library/cart/cart.php in
 * 4.0.2.3 and 4.1.0.4), worked out by hand from that source, not from this extension.
 *
 * Mutations, each turns a check here red:
 *   G1 optionsOf(): accept every option type -> "a text option keeps the form".
 *   G2 evaluate(): leave the cart out of $counted -> "options count together with the cart".
 *   G3 priceOf(): ignore a 4.1 row's type -> "4.1 percent".
 *   G4 priceOf(): let a 4.0 discount beat the special -> "4.0 special".
 *   G5 pricesShown(): drop config_customer_price -> "never where the store hides prices".
 *   G6 storeProblems(): drop the quote-only branch -> "quote-only never fills the cart".
 *   G7 controller add(): drop the token -> "a request without the token adds nothing".
 *   G8 isSupported(): answer true for no answer -> "an older TackQuote is not asked".
 *   G9 quoteLines(): return the lines it knows -> "an option that is gone is said".
 *   G16 storeIds(): drop the capability check -> "only when TackQuote takes them".
 *   G17 sendQuote(): drop the second request -> "sent again without them".
 *   G18 sendQuote(): drop the cache write -> "and left out from then on".
 *   G19 sendQuote(): drop the `=== 400` check -> "any other failure is sent once".
 *   G10 storeProblems(): judge the minimum on one box -> "the minimum counts all options".
 *   G11 placeGrid(): drop fits() -> "a product with a text option gets no element".
 *   G13 say(): drop the English load -> "reads English, never a key".
 *   G14 evaluate(): let layout() ask, or drop rulesBroken() -> "typed numbers never reach TackQuote".
 *   G15 countAsk(): always yes, or layout(): forget the old one -> "a robot walking through products".
 *   G16 choose(): let a required option pass, keep an unknown value, forget a price, or send a
 *       file's code; quoteList()/quote(): do not ask choose() -> "the product page's own button".
 *   G20 quoteLines(): drop isId() -> "a line with a ticked box or a text names nothing".
 *   G12 describe(): keep a price TackQuote sent -> "TackQuote's price never shows".
 */

use Opencart\Catalog\Controller\Extension\Tack\Event\Quote as GridQuoteEvent;
use Opencart\Catalog\Controller\Extension\Tack\OptionGrid as GridController;
use Opencart\System\Engine\Registry;
use Opencart\System\Library\Extension\Tack\ApiClient as GridApiClient;
use Opencart\System\Library\Extension\Tack\OptionGrid;
use Tack\Test\Config;
use Tack\Test\Customer;
use Tack\Test\Document;
use Tack\Test\Language;
use Tack\Test\Loader;
use Tack\Test\Request;
use Tack\Test\Response;
use Tack\Test\Session;
use Tack\Test\Url;

echo "\nTackQuote for OpenCart — size and color grid\n";

if (!defined('DIR_IMAGE')) {
    define('DIR_IMAGE', sys_get_temp_dir() . '/');
}

if (!defined('DIR_CACHE')) {
    define('DIR_CACHE', sys_get_temp_dir() . '/tackquotes-grid-test-' . getmypid() . '/');
    mkdir(DIR_CACHE);
    register_shutdown_function(static function (): void {
        array_map('unlink', glob(DIR_CACHE . '*') ?: []);
        rmdir(DIR_CACHE);
    });
}

/** Loads the language file a route names, so a key in the wrong file is missed. */
class GridTestLoader extends Loader
{
    public function __construct(private Registry $gridRegistry)
    {
        parent::__construct($gridRegistry, '');
    }

    /** The store's own language, 'en-gb' unless a check says otherwise. */
    public static string $code = 'en-gb';

    public function language(string $route, string $prefix = '', string $code = ''): void
    {
        $file = dirname(__DIR__) . '/catalog/language/' . ($code ?: self::$code) . '/' . str_replace('extension/tack/', '', $route) . '.php';
        if (is_file($file)) { // As core's Language::load(): no file, no words, no error.
            $this->gridRegistry->get('language')->load($file);
        }
    }
}

class GridTestModel
{
    public array $options = [];
    public array $subscriptions = [];
    public array $product = [];

    public function getProduct(int $id): array
    {
        return $id === 42 ? $this->product : [];
    }

    public function getOptions(int $id): array
    {
        return $this->options;
    }

    public function getSubscriptions(int $id): array
    {
        return $this->subscriptions;
    }
}

/** The extension's own table of chosen options, shared with priced-order-test.php. */
class ChoiceRows
{
    /** @var array<int, array<string, string>> */
    public static array $rows = [];
    public static bool $refuses = false;
    /** The database's clock, in months. */
    public static int $month = 0;

    /** The answer to a statement on that table, or null for any other statement. */
    public static function answer(string $sql): ?object
    {
        if (strpos($sql, 'oc_tackquote_choice') === false) {
            return null;
        }
        if (self::$refuses) {
            throw new RuntimeException('CREATE command denied');
        }
        $row = [];
        if (preg_match("/^SELECT `choice_id` .*`hash` = '(\w{64})'$/", $sql, $m) === 1) {
            $id = array_search($m[1], array_column(self::$rows, 'hash', 'choice_id'), true);
            $row = $id === false ? [] : ['choice_id' => (string) $id];
        } elseif (preg_match("/^INSERT IGNORE .* `hash` = '(\w{64})', `product_id` = '(\d+)', `choice` = '(.*)', `date_added` = NOW\(\)$/s", $sql, $m) === 1) {
            self::$rows[] = ['month' => self::$month, 'choice_id' => (int) array_key_last(self::$rows) + (self::$rows ? 2 : 1), 'hash' => $m[1], 'product_id' => $m[2], 'choice' => stripslashes($m[3])];
        } elseif (preg_match("/^UPDATE .* SET `date_added` = NOW\(\) WHERE `choice_id` = '(\d+)'$/", $sql, $m) === 1) {
            self::$rows[(int) $m[1] - 1]['month'] = self::$month;
        } elseif (preg_match('/^DELETE .* WHERE `date_added` < DATE_SUB\(NOW\(\), INTERVAL (\d+) MONTH\) LIMIT \d+$/', $sql, $m) === 1) {
            self::$rows = array_filter(self::$rows, static fn (array $row): bool => $row['month'] >= self::$month - (int) $m[1]);
        } elseif (preg_match("/^SELECT `choice` .*`choice_id` = '(\d+)' AND `product_id` = '(\d+)'$/", $sql, $m) === 1) {
            $row = self::$rows[(int) $m[1] - 1] ?? [];
            $row = ($row['product_id'] ?? '') === $m[2] ? ['choice' => $row['choice']] : [];
        }

        return (object) ['row' => $row, 'rows' => $row ? [$row] : []];
    }
}

/** The two statements the grid runs. `rows` are product_discount rows in the query's order. */
class GridTestDb
{
    public string $price = '20.0000';
    public array $rows = [];

    public function escape(string $value): string
    {
        return addslashes($value);
    }

    public function query(string $sql): object
    {
        $kept = ChoiceRows::answer($sql);
        if ($kept !== null) {
            return $kept;
        }

        return strpos($sql, 'product_discount') === false
            ? (object) ['row' => ['price' => $this->price], 'rows' => []]
            : (object) ['row' => $this->rows[0] ?? [], 'rows' => $this->rows];
    }
}

/** The cart: rows found by the option JSON, as core finds them. */
class GridTestCart
{
    public array $rows = [];

    public function add(int $productId, int $quantity = 1, array $option = [], int $planId = 0): void
    {
        $key = $productId . json_encode($option);
        $chosen = [];
        foreach ($option as $optionId => $valueId) {
            $chosen[] = ['product_option_id' => $optionId, 'product_option_value_id' => $valueId];
        }
        $this->rows[$key] = ['product_id' => $productId, 'option' => $chosen, 'quantity' => ($this->rows[$key]['quantity'] ?? 0) + $quantity];
    }

    public function getProducts(): array
    {
        return array_values($this->rows);
    }
}

class GridTestTax
{
    public function calculate(float $value, int $class, bool $with = true): float
    {
        return $with && $class ? $value * 1.2 : $value;
    }
}

/** Two euros to a store unit, so a price that was not converted shows. */
class GridTestCurrency
{
    public static float $value = 2.0;

    public function getValue(string $code): float
    {
        return self::$value;
    }

    public function format(float $number, string $code, float $value = 0, bool $format = true)
    {
        $amount = round($number * ($value ?: 2.0), 2);

        return $format ? number_format($amount, 2, ',', '.') . ' EUR' : $amount;
    }
}

/** Scripts TackQuote: `$capabilities`, `$rules` and `$totals` are its answers. */
class GridTestClient extends GridApiClient
{
    public static ?array $capabilities = ['option_grid'];
    public static array $sent = [];
    /** The seller's rules: by combination id, and for the whole grid. */
    public static array $rules = [];
    public static array $totals = [];
    public static bool $away = false;
    public static int $pings = 0;

    public function capabilities(): ?array
    {
        ++self::$pings;

        return self::$capabilities;
    }

    public function request(string $method, string $path, ?array $body = null)
    {
        self::$sent[] = [$method, $path, $body];
        if (self::$away) {
            return 'Connection error';
        }
        $cells = [];
        foreach ($body['variants'] as $i => $variant) {
            $cells[] = (self::$rules[$variant['id']] ?? []) + ['id' => $variant['id'], 'row' => $i % 2, 'column' => intdiv($i, 2), 'group' => null, 'label' => $variant['name'], 'min' => 1, 'step' => 1, 'max' => null, 'unitPrice' => 0.01, 'accountPrice' => true];
        }

        return ['status' => 'ok', 'grid' => ['kind' => 'grid', 'cells' => $cells, 'breaks' => 'each'] + self::$totals];
    }
}

class GridTestController extends GridController
{
    protected function apiClient(string $apiUrl, string $apiKey): GridApiClient
    {
        return new GridTestClient($apiUrl, $apiKey);
    }
}

class GridTestEvent extends GridQuoteEvent
{
    protected function grid(): ?OptionGrid
    {
        return (new GridTestController($this->registry))->ready();
    }
}

class GridTestStorefront extends ProbeStorefront
{
}

function gridValue(int $id, string $name, array $more = []): array
{
    return $more + ['product_option_value_id' => $id, 'option_value_id' => $id + 100, 'name' => $name, 'image' => '',
        'quantity' => '50', 'subtract' => '1', 'price' => '0.0000', 'price_prefix' => '+'];
}

function gridOption(int $id, string $name, array $values, string $type = 'select'): array
{
    return ['product_option_id' => $id, 'option_id' => $id + 10, 'name' => $name, 'type' => $type, 'required' => '1', 'product_option_value' => $values];
}

/** Sizes S and M (M costs 3 more), colors Red & White and Blue. The color comes first by id. */
function gridWorld(array $config = [], array $post = [], bool $logged = false): Registry
{
    GridTestClient::$capabilities = ['option_grid'];
    GridTestClient::$sent = [];
    GridTestClient::$rules = GridTestClient::$totals = [];
    array_map('unlink', glob(DIR_CACHE . 'tackquotes_asked_*') ?: []);
    GridTestClient::$away = false;
    GridTestClient::$pings = 0;
    RecordingApiClient::$calls = [];
    RecordingApiClient::$fail = null;

    $model = new GridTestModel();
    $model->product = ['product_id' => '42', 'master_id' => '0', 'name' => 'Work &amp; Play Tee', 'model' => 'TEE', 'quantity' => '40',
        'minimum' => '1', 'price' => '19.0000', 'special' => null, 'tax_class_id' => '9'];
    $model->options = [
        gridOption(8, 'Size', [gridValue(81, 'S'), gridValue(82, 'M', ['price' => '3.0000'])]),
        gridOption(5, 'Color', [gridValue(51, 'Red &amp; White'), gridValue(52, 'Blue')], 'radio'),
    ];

    $registry = new Registry();
    $request = new Request();
    $request->post = $post + ['product_id' => '42'];
    $request->server['REQUEST_METHOD'] = 'POST';
    $registry->set('request', $request);
    $registry->set('response', new Response());
    $registry->set('config', new Config($config + [
        'module_tackquotes_status' => 1,
        'module_tackquotes_api_url' => 'https://api.tackquote.com/v1',
        'module_tackquotes_api_key' => 'sk_live_grid',
        'module_tackquotes_option_grid' => 1,
        'module_tackquotes_inline_button' => 0,
        'config_currency' => 'EUR',
        'config_tax' => 1,
        'config_customer_group_id' => 1,
        'config_language' => 'en-gb',
    ]));
    $registry->set('customer', new Customer($logged, 1));
    $registry->set('language', new Language());
    $registry->set('url', new Url());
    $registry->set('session', new Session());
    $registry->set('document', new Document());
    $registry->set('cache', new RegTestCache());
    $registry->set('db', new GridTestDb());
    $registry->set('cart', new GridTestCart());
    $registry->set('tax', new GridTestTax());
    $registry->set('currency', new GridTestCurrency());
    $registry->set('model_catalog_product', $model);
    $registry->set('load', new GridTestLoader($registry));

    return $registry;
}

/** @return array<string, mixed> the decoded answer of one of the controller's methods */
function gridAsk(Registry $registry, string $method, array $lines = [], array $post = []): array
{
    $request = $registry->get('request');
    // As OpenCart's Request hands it over: HTML-encoded.
    $request->post = array_map(static fn ($v) => htmlspecialchars((string) $v, ENT_COMPAT, 'UTF-8'), $post + [
        'product_id' => '42',
        'lines' => json_encode(array_map(static fn ($id, $quantity) => ['id' => $id, 'quantity' => $quantity], array_keys($lines), $lines)),
        'token' => $registry->get('session')->data['tackquote_grid_token'] ?? '',
    ]);
    (new GridTestController($registry))->$method();

    return json_decode($registry->get('response')->output, true);
}

function gridLines(array $data): array
{
    return array_map(static fn (array $l): array => [$l['id'], $l['unitPrice'] ?? null, $l['lineTotal'] ?? null], $data['data']['lines']);
}

const S_RED = '5:51,8:81';
const M_RED = '5:51,8:82';
const S_BLUE = '5:52,8:81';

check('the shared grid file is TackQuote\'s own, byte for byte', function () use ($root) {
    assertSame('a0ca72f042a1ba00f5c6c2509b7284047933db645749f546473c0dade7d3203f',
        hash_file('sha256', $root . '/catalog/view/javascript/tack/shared/option-grid.js'), 'hash');
});

check('every text the shared grid reads is in the language file, and nothing else', function () use ($root) {
    preg_match_all('/tackquote\.widget\.(\w+)/', (string) file_get_contents($root . '/catalog/view/javascript/tack/shared/option-grid.js'), $m);
    $read = array_values(array_unique($m[1]));
    $ours = OptionGrid::TEXT;
    sort($read);
    sort($ours);
    assertSame([], array_diff($read, $ours), 'keys the grid reads and we lack');
    $_ = [];
    require $root . '/catalog/language/en-gb/module/option_grid.php';
    foreach (array_merge($ours, ['grid_too_many_lines']) as $key) {
        assertTrue(($_[$key] ?? '') !== '', $key . ' has no words');
        assertTrue(!preg_match('/[\x{2013}\x{2014}]/u', $_[$key]), $key . ' has a dash');
    }
});

check('a store in a language we have no words for reads English, never a key', function () {
    GridTestLoader::$code = 'de-de';
    $text = gridAsk(gridWorld(), 'grid')['data']['text'];
    GridTestLoader::$code = 'en-gb';
    assertSame('Add all to cart', $text['tackquote.widget.grid_add_all'], 'words');
});

check('TackQuote is asked for the layout only: no price, no email, no SKU, plain names', function () {
    $registry = gridWorld();
    $got = gridAsk($registry, 'grid');
    assertSame(true, $got['success'], 'success');
    [$method, $path, $body] = GridTestClient::$sent[0];
    assertSame(['POST', '/storefront-pricing/option-grid'], [$method, $path], 'route');
    assertSame(['options', 'variants'], array_keys($body), 'fields');
    assertSame([['name' => 'Size', 'values' => ['S', 'M']], ['name' => 'Color', 'values' => ['Red & White', 'Blue']]], $body['options'], 'options');
    assertSame(['id' => S_RED, 'name' => 'Size: S, Color: Red & White', 'values' => ['S', 'Red & White']], $body['variants'][0], 'first variant');
    assertSame(4, count($body['variants']), 'every combination');
});

check('the cells carry the store\'s own price; TackQuote\'s price never shows', function () {
    $got = gridAsk(gridWorld(), 'grid')['data'];
    // 20 + option, 20% tax, two euros to a unit.
    assertSame([48, 48, 55.2, 55.2], array_column($got['grid']['cells'], 'unitPrice'), 'prices');
    assertTrue(!isset($got['grid']['cells'][0]['accountPrice']), 'account mark gone');
    assertSame(['store', 'EUR', '1.234,56 EUR', true], [$got['prices'], $got['grid']['currency'], $got['money'], $got['cart']], 'the rest');
    assertTrue(!isset($got['grid']['breaks']), 'no quantity discount, no word about one');
    assertSame('Work & Play Tee', $got['name'], 'plain name');
});

check('prices: the seller\'s switch, sign-in, and never where the store hides prices', function () {
    foreach ([
        ['off for visitors', ['module_tackquotes_grid_visitor_prices' => 0], false, null, 'sign_in'],
        ['off, signed in', ['module_tackquotes_grid_visitor_prices' => 0], true, 'store', 'quote'],
        ['store hides prices', ['config_customer_price' => 1], false, null, 'quote'],
        ['store hides, signed in', ['config_customer_price' => 1], true, 'store', 'quote'],
    ] as [$name, $config, $logged, $prices, $noPrice]) {
        $registry = gridWorld($config, [], $logged);
        $got = gridAsk($registry, 'grid')['data'];
        assertSame([$prices, $noPrice], [$got['prices'], $got['noPrice']], $name);
        assertSame($prices !== null, isset($got['grid']['cells'][0]['unitPrice']), $name . ': cell');
        assertSame($prices !== null, isset(gridAsk($registry, 'check', [S_RED => 1])['data']['lines'][0]['unitPrice']), $name . ': typed');
    }
});

check('4.1 discounts: options count together with the cart; fixed, percent and subtract', function () {
    foreach ([
        ['F', '15.0000', 36, 43.2],
        ['P', '10.0000', 43.2, 49.68],
        ['S', '2.0000', 43.2, 50.4],
    ] as [$type, $amount, $s, $m]) {
        $registry = gridWorld();
        $registry->get('db')->rows = [['quantity' => '10', 'type' => $type, 'price' => $amount, 'special' => '0']];
        assertSame('together', gridAsk($registry, 'grid')['data']['grid']['breaks'], 'breaks');
        assertSame([[S_RED, 48, 192], [M_RED, 55.2, 276]], gridLines(gridAsk($registry, 'check', [S_RED => 4, M_RED => 5])), '4.1 below');
        $registry->get('cart')->add(42, 1, [8 => '81', 5 => '52']);
        $registry->get('cart')->add(43, 90, []);
        $got = gridAsk($registry, 'check', [S_RED => 4, M_RED => 5]);
        assertEqualsLoose([[S_RED, $s, $s * 4], [M_RED, $m, $m * 5]], gridLines($got), '4.1 ' . $type . ' with one in the cart');
        assertEqualsLoose($s * 4 + $m * 5, $got['data']['total'], 'total');
    }
});

check('4.0 discounts: a fixed row, and a special wins over it at every quantity', function () {
    $registry = gridWorld();
    $registry->get('db')->rows = [['quantity' => '10', 'price' => '15.0000']];
    assertSame([[S_RED, 36, 360]], gridLines(gridAsk($registry, 'check', [S_RED => 10])), '4.0 discount');
    $registry->get('model_catalog_product')->product['special'] = '17.0000';
    assertSame([[S_RED, 40.8, 408]], gridLines(gridAsk($registry, 'check', [S_RED => 10])), '4.0 special');
    assertTrue(!isset(gridAsk($registry, 'grid')['data']['grid']['breaks']), 'no step to speak of');
});

/** Numbers through JSON and tax can differ in the last bit. */
function assertEqualsLoose($expected, $actual, string $message): void
{
    $round = static function ($v) use (&$round) {
        return is_array($v) ? array_map($round, $v) : (is_numeric($v) ? round((float) $v, 6) : $v);
    };
    assertSame($round($expected), $round($actual), $message);
}

check('no grid: a text option keeps the form, and so do these', function () {
    foreach ([
        'text option' => static fn ($m) => $m->options[] = gridOption(9, 'Engraving', [], 'text'),
        'checkbox' => static fn ($m) => $m->options[] = gridOption(9, 'Extras', [gridValue(91, 'Bag')], 'checkbox'),
        'subscription' => static fn ($m) => $m->subscriptions = [['subscription_plan_id' => 1]],
        'variant of a master' => static fn ($m) => $m->product['master_id'] = '7',
        'no options' => static fn ($m) => $m->options = [],
        'two values with one name' => static fn ($m) => $m->options[0]['product_option_value'][1]['name'] = 'S',
        'too many' => static fn ($m) => $m->options[0]['product_option_value'] = array_map(static fn ($i) => gridValue($i, 'v' . $i), range(1000, 1250)),
        'hidden product' => static fn ($m) => $m->product = [],
    ] as $name => $change) {
        $registry = gridWorld();
        $change($registry->get('model_catalog_product'));
        assertSame('no_grid', gridAsk($registry, 'grid')['code'] ?? null, $name);
        assertSame([], GridTestClient::$sent, $name . ': TackQuote not asked');
    }
});

check('a value that is out of stock is left out, as the product page does', function () {
    $registry = gridWorld();
    $registry->get('model_catalog_product')->options[0]['product_option_value'][1]['quantity'] = '0';
    gridAsk($registry, 'grid');
    assertSame([S_RED, S_BLUE], array_column(GridTestClient::$sent[0][2]['variants'], 'id'), 'variants');
});

check('stock: a number only where the store shows one; sold out or back order as checkout decides', function () {
    $registry = gridWorld(['config_stock_display' => 1]);
    assertSame(40, gridAsk($registry, 'grid')['data']['grid']['cells'][0]['left'], 'left');
    assertTrue(!isset(gridAsk(gridWorld(), 'grid')['data']['grid']['cells'][0]['left']), 'not shown');
    foreach ([[0, 'sold_out'], [1, 'backorder']] as [$allowed, $word]) {
        $registry = gridWorld(['config_stock_checkout' => $allowed]);
        $registry->get('model_catalog_product')->product['quantity'] = '0';
        assertSame($word, gridAsk($registry, 'grid')['data']['grid']['cells'][0]['stock'], $word);
        assertSame($allowed ? 0 : 1, count(gridAsk($registry, 'check', [S_RED => 2])['data']['problems']), $word . ' problems');
    }
});

check('what checkout refuses is said first: one value\'s stock, the product\'s stock, the minimum', function () {
    $registry = gridWorld(['config_stock_display' => 1]);
    $registry->get('cart')->add(42, 5, [8 => '81', 5 => '51']);
    $registry->get('model_catalog_product')->options[0]['product_option_value'][0]['quantity'] = '8';
    $got = gridAsk($registry, 'check', [S_RED => 4])['data']['problems'];
    assertSame([[S_RED, 'INSUFFICIENT_STOCK', 3, 'cart']], array_map(static fn ($p) => [$p['id'], $p['code'], $p['limit'], $p['blocks']], $got), 'value');
    $got = gridAsk($registry, 'check', [M_RED => 20, S_BLUE => 3, '5:52,8:82' => 20])['data']['problems'];
    assertSame([[null, 'INSUFFICIENT_STOCK', 35]], array_map(static fn ($p) => [$p['id'], $p['code'], $p['limit']], $got), 'product');
    assertSame('NOT_AVAILABLE', gridAsk($registry, 'check', ['5:1,8:1' => 1])['data']['problems'][0]['code'], 'gone');
});

check('the minimum counts all options, and what the cart holds', function () {
    $registry = gridWorld();
    $registry->get('model_catalog_product')->product['minimum'] = '6';
    $got = gridAsk($registry, 'check', [S_RED => 2, M_RED => 2])['data']['problems'];
    assertSame([[null, 'MIN_PARENT_QTY', 6, 4]], array_map(static fn ($p) => [$p['id'], $p['code'], $p['limit'], $p['actual']], $got), 'below');
    assertSame([], gridAsk($registry, 'check', [S_RED => 3, M_RED => 3])['data']['problems'], 'reached');
    $registry->get('cart')->add(42, 2, [8 => '81', 5 => '52']);
    assertSame([], gridAsk($registry, 'check', [S_RED => 2, M_RED => 2])['data']['problems'], 'with the cart');
});

check('the seller\'s rule speaks first, and prices still answer while TackQuote is away', function () {
    $registry = gridWorld(['config_stock_display' => 1]);
    GridTestClient::$rules = [S_RED => ['min' => 6, 'step' => 6]];
    gridAsk($registry, 'grid');
    $got = gridAsk($registry, 'check', [S_RED => 45, M_RED => 45])['data']['problems'];
    assertSame([[S_RED, 'ORDER_MULTIPLE'], [M_RED, 'INSUFFICIENT_STOCK']], array_map(static fn ($p) => [$p['id'], $p['code']], $got), 'one for each box');
    $registry = gridWorld();
    GridTestClient::$away = true;
    assertSame([[S_RED, 48, 96]], gridLines(gridAsk($registry, 'check', [S_RED => 2])), 'away');
});

check('add puts each option in the cart as the product page would, once', function () {
    $registry = gridWorld();
    // The same shirt, added from the product page before.
    $registry->get('cart')->add(42, 1, [8 => '81', 5 => '51']);
    $registry->get('session')->data['shipping_method'] = 'flat';
    gridAsk($registry, 'grid');
    $got = gridAsk($registry, 'add', [S_RED => 2, S_BLUE => 4])['data'];
    assertSame([[S_RED, S_BLUE], [], 7], [$got['added'], $got['refused'], $got['cart']['count']], 'answer');
    assertSame(['42{"8":"81","5":"51"}', '42{"8":"81","5":"52"}'], array_keys($registry->get('cart')->rows), 'one row for each option');
    assertTrue(!isset($registry->get('session')->data['shipping_method']), 'shipping is chosen again');
});

check('add refuses what checkout would, and says why', function () {
    $registry = gridWorld();
    $registry->get('model_catalog_product')->options[0]['product_option_value'][0]['quantity'] = '3';
    gridAsk($registry, 'grid');
    $got = gridAsk($registry, 'add', [S_RED => 4, M_RED => 4])['data'];
    assertSame([[M_RED], [S_RED], 'Not enough in stock for this quantity.'], [$got['added'], $got['refused'], $got['reasons'][S_RED]], 'stock');
    $registry->get('model_catalog_product')->product['minimum'] = '50';
    $got = gridAsk($registry, 'add', [M_RED => 1])['data'];
    assertSame([[], 'Order at least 50 in total across all options. You have 1.'], [$got['added'], $got['reasons'][M_RED]], 'minimum');
});

check('quote-only never fills the cart, but the grid still quotes', function () {
    $registry = gridWorld(['module_tackquotes_quote_only' => 1, 'module_tackquotes_quote_only_scope' => 'all']);
    assertSame(false, gridAsk($registry, 'grid')['data']['cart'], 'no cart button');
    $got = gridAsk($registry, 'add', [S_RED => 1])['data'];
    assertSame([[], [S_RED]], [$got['added'], $got['refused']], 'refused');
    assertSame([], $registry->get('cart')->rows, 'cart is empty');
    assertSame('cart', gridAsk($registry, 'check', [S_RED => 1])['data']['problems'][0]['blocks'], 'the quote is open');
});

check('a request without the token adds nothing; a GET is refused', function () {
    $registry = gridWorld();
    gridAsk($registry, 'grid');
    foreach (['', 'wrong'] as $token) {
        assertSame('token', gridAsk($registry, 'add', [S_RED => 1], ['token' => $token])['code'], 'token "' . $token . '"');
    }
    assertSame([], $registry->get('cart')->rows, 'cart is empty');
    // A session that never drew a grid has no token to match.
    assertSame('token', gridAsk(gridWorld(), 'add', [S_RED => 1])['code'], 'no session token');
    $registry->get('request')->server['REQUEST_METHOD'] = 'GET';
    assertSame('method', gridAsk($registry, 'grid')['code'], 'GET');
});

check('off, unconfigured, refused key, older TackQuote: no grid, and the ping is kept', function () {
    foreach ([
        ['module_tackquotes_option_grid' => 0],
        ['module_tackquotes_option_grid' => null],
        ['module_tackquotes_status' => 0],
        ['module_tackquotes_api_key' => ''],
    ] as $config) {
        assertSame('no_grid', gridAsk(gridWorld($config), 'grid')['code'] ?? null, json_encode($config));
        assertSame(0, GridTestClient::$pings, 'not asked');
    }
    $registry = gridWorld();
    \Opencart\System\Library\Extension\Tack\RegistrationForm::markKeyRevoked($registry->get('cache'), 'sk_live_grid');
    assertSame('no_grid', gridAsk($registry, 'grid')['code'] ?? null, 'refused key');

    foreach ([['lifecycle'], null] as $capabilities) {
        $registry = gridWorld();
        GridTestClient::$capabilities = $capabilities;
        assertSame('no_grid', gridAsk($registry, 'grid')['code'] ?? null, 'an older TackQuote is not asked');
        gridAsk($registry, 'grid');
        assertSame([[], 1], [GridTestClient::$sent, GridTestClient::$pings], 'one ping, no grid request');
    }
});

check('the layout is kept until the options change', function () {
    $registry = gridWorld();
    gridAsk($registry, 'grid');
    gridAsk($registry, 'grid');
    assertSame(1, count(GridTestClient::$sent), 'kept');
    $registry->get('model_catalog_product')->options[1]['product_option_value'][1]['name'] = 'Navy';
    gridAsk($registry, 'grid');
    assertSame(2, count(GridTestClient::$sent), 'asked again');
});

/** The kept layout is past its time. */
function gridExpire(Registry $registry): void
{
    $cache = $registry->get('cache');
    $key = 'tackquotes.grid.0-' . (int) $registry->get('config')->get('config_language_id') . '-42';
    $cache->set($key, ['until' => 1] + $cache->get($key));
}

function gridTold(Registry $registry, array $units): array
{
    return array_map(static fn ($p) => [$p['id'], $p['code'], $p['limit'] ?? null, $p['use'] ?? null], gridAsk($registry, 'check', $units)['data']['problems']);
}

check('typed numbers never reach TackQuote: the kept layout holds the seller\'s rules', function () {
    $registry = gridWorld(['config_stock_checkout' => 1]);
    GridTestClient::$rules = [S_RED => ['min' => 12, 'step' => 6, 'max' => 18]];
    gridAsk($registry, 'grid');
    assertSame([[S_RED, 'ORDER_MULTIPLE', 6, 12]], gridTold($registry, [S_RED => 5]), 'step');
    assertSame([[S_RED, 'MIN_ORDER_QTY', 12, 12]], gridTold($registry, [S_RED => 6]), 'smallest');
    assertSame([[S_RED, 'MAX_ORDER_QTY', 18, 18]], gridTold($registry, [S_RED => 24]), 'largest');
    assertSame([[S_RED, 'ORDER_MULTIPLE', 6, 18]], gridTold($registry, [S_RED => 20]), 'never above the largest');
    assertSame([], gridTold($registry, [S_RED => 12, M_RED => 1]), 'fits');

    $registry = gridWorld(['config_stock_checkout' => 1]);
    GridTestClient::$totals = ['minTotal' => 4, 'maxTotal' => 10];
    gridAsk($registry, 'grid');
    assertSame([[null, 'MIN_PARENT_QTY', 4, null]], gridTold($registry, [S_RED => 1, M_RED => 2]), 'smallest total');
    assertSame([[null, 'MAX_PARENT_QTY', 10, null]], gridTold($registry, [S_RED => 6, M_RED => 6]), 'largest total');
    gridExpire($registry);
    for ($i = 1; $i < 60; ++$i) {
        gridTold($registry, [S_RED => $i]);
    }
    assertSame(1, count(GridTestClient::$sent), 'asked once, for the layout');
    assertSame('MIN_PARENT_QTY', gridTold($registry, [S_RED => 1])[0][1], 'an old layout still speaks');

    $registry = gridWorld();
    gridTold($registry, [S_RED => 1]);
    assertSame([], GridTestClient::$sent, 'not without a layout either');
});

check('a robot walking through products stops at 60 calls in five minutes, and shoppers keep the layouts there are', function () {
    $registry = gridWorld();
    for ($i = 0; $i < 90; ++$i) {
        $registry->get('model_catalog_product')->options[1]['product_option_value'][1]['name'] = 'Blue ' . $i;
        gridAsk($registry, 'grid');
    }
    assertSame(60, count(GridTestClient::$sent), 'calls');

    $registry = gridWorld();
    gridAsk($registry, 'grid');
    gridExpire($registry);
    $file = glob(DIR_CACHE . 'tackquotes_asked_*')[0];
    file_put_contents($file, json_encode(['until' => time() + 60, 'asked' => 60]));
    assertSame('ok', gridAsk($registry, 'grid')['data']['status'], 'the old layout');
    assertSame(1, count(GridTestClient::$sent), 'not asked');
    file_put_contents($file, json_encode(['until' => time(), 'asked' => 60]));
    gridAsk($registry, 'grid');
    assertSame(2, count(GridTestClient::$sent), 'after the five minutes');
    $kept = $registry->get('cache')->get('tackquotes.grid.0-' . (int) $registry->get('config')->get('config_language_id') . '-42');
    assertTrue(abs($kept['until'] - time() - 1800) < 5, 'a layout is kept 30 minutes');

    gridExpire($registry);
    $cache = $registry->get('cache');
    $key = 'tackquotes.gridsupport.' . substr(hash('sha256', 'https://api.tackquote.com/v1|sk_live_grid'), 0, 32);
    $cache->set($key, ['until' => 1] + $cache->get($key));
    GridTestClient::$away = true;
    GridTestClient::$capabilities = null;
    $pings = GridTestClient::$pings;
    for ($i = 0; $i < 3; ++$i) {
        assertSame('ok', gridAsk($registry, 'grid')['data']['status'] ?? null, 'TackQuote away: the old layout stays in use');
    }
    assertSame([$pings + 1, 3], [GridTestClient::$pings, count(GridTestClient::$sent)], 'and is asked for once');

    $registry = gridWorld();
    GridTestClient::$away = true;
    gridAsk($registry, 'grid');
    gridAsk($registry, 'grid');
    assertSame(1, count(GridTestClient::$sent), 'no answer: not asked again on the next page');
});

check('the product page gets the element after its form, and keeps the form', function () {
    $page = '<form id="form-product">' . PRODUCT_HTML . '</form><p>After</p>';
    $draw = static function (Registry $registry, string $html): string {
        $route = 'product/product';
        $data = ['product_id' => 42];
        (new GridTestEvent($registry))->productPage($route, $data, $html);

        return $html;
    };
    $mark = '<!-- rendered extension/tack/quote/option_grid -->';
    assertSame(str_replace('</form>', '</form>' . $mark, $page), $draw(gridWorld(), $page), 'placed');
    assertSame($page, $draw(gridWorld(['module_tackquotes_option_grid' => 0]), $page), 'off');
    assertSame(PRODUCT_HTML, $draw(gridWorld(), PRODUCT_HTML), 'a theme without the form');
    $registry = gridWorld();
    $registry->get('model_catalog_product')->options[] = gridOption(9, 'Engraving', [], 'text');
    assertSame($page, $draw($registry, $page), 'a product with a text option gets no element');
    // Quote-only takes the cart button away; the grid stays.
    $html = $draw(gridWorld(['module_tackquotes_quote_only' => 1]), $page);
    assertTrue(strpos($html, 'id="button-cart"') === false && strpos($html, $mark) !== false, 'quote-only');
});

// MUTANTS: `?v=...` dropped from any link in quote/*.twig, or `tackquote_asset_version` from
// either view() call in event/quote.php -> red.
check('every script and style address carries the version of this extension', function () use ($root) {
    [$event, $loader] = makeProductEvent();
    [$route, $data, $output] = ['common/footer', [], ''];
    $event->footer($route, $data, $output);
    $drawer = array_column($loader->viewCalls, 'data', 'route')['extension/tack/quote/drawer'];
    $registry = gridWorld();
    [$route, $data, $html] = ['product/product', ['product_id' => 42], '<form id="form-product">' . PRODUCT_HTML . '</form>'];
    (new GridTestEvent($registry))->productPage($route, $data, $html);
    $grid = array_column($registry->get('load')->viewCalls, 'data', 'route')['extension/tack/quote/option_grid'];
    $seen = [];
    $templates = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/catalog/view/template', FilesystemIterator::SKIP_DOTS));
    foreach ($templates as $file) {
        $with = $file->getFilename() === 'option_grid.twig' ? $grid : $drawer;
        $html = preg_replace_callback('/\{\{ (tackquote_asset_\w+) \}\}/', static fn (array $m): string => (string) ($with[$m[1]] ?? ''), (string) file_get_contents($file->getPathname()));
        preg_match_all('/(?:src|href|data-script)="([^"]+\.(?:js|css)[^"]*)"/', $html, $links);
        $seen = array_merge($seen, $links[1]);
    }
    sort($seen);
    $v = '?v=' . GridApiClient::VERSION;
    $base = 'extension/tack/catalog/view/';
    assertSame([
        $base . 'javascript/tack/option-grid.js' . $v,
        $base . 'javascript/tack/quote-app.js' . $v,
        $base . 'javascript/tack/shared/option-grid.js' . $v,
        $base . 'stylesheet/tack/quote.css' . $v,
    ], $seen, 'addresses');
});

/** Post the quote list with rows from the grid. @return array{0: array, 1: Registry} */
function gridQuote(Registry $registry, array $rows, array $items = []): array
{
    $registry->get('request')->post = [
        'email' => 'buyer@example.com',
        'items' => $items,
        'option_items' => htmlspecialchars((string) json_encode($rows), ENT_COMPAT, 'UTF-8'),
    ];
    (new GridTestStorefront($registry))->quoteList();

    return json_decode($registry->get('response')->output, true);
}

check('a quote line carries the model, the options and the store\'s net price at the total quantity', function () {
    $registry = gridWorld();
    $registry->get('db')->rows = [['quantity' => '10', 'type' => 'F', 'price' => '15.0000']];
    $got = gridQuote($registry, [
        ['product_id' => 42, 'option' => S_RED, 'quantity' => 4],
        ['product_id' => 42, 'option' => M_RED, 'quantity' => 6],
    ]);
    assertTrue(isset($got['success']), json_encode($got));
    assertSame([
        ['sku' => 'TEE', 'name' => 'Work & Play Tee (Size: S, Color: Red & White)', 'quantity' => 4, 'unitPrice' => 30.0],
        ['sku' => 'TEE', 'name' => 'Work & Play Tee (Size: M, Color: Red & White)', 'quantity' => 6, 'unitPrice' => 36.0],
    ], RecordingApiClient::$calls[0]['lineItems'], 'lines');
});

check('a TackQuote that no longer takes the store ids still gets the quote', function () {
    $registry = gridWorld();
    GridTestClient::$capabilities = ['option_grid', 'store_line_ids'];
    $client = new class('https://api.tackquote.com/v1', 'sk_live_grid') extends GridTestClient {
        public int $status = 422;
        public string $says = 'lineItems.0.property storeProductId should not exist';
        public array $quotes = [];

        public function createQuoteRequest(array $payload)
        {
            $this->quotes[] = $payload;
            $named = isset($payload['lineItems'][0]['storeProductId']);
            $this->lastFailure = $named ? ['status' => $this->status, 'code' => ''] : null;

            return $named ? $this->says : ['id' => 'q-1'];
        }
    };
    $grid = new OptionGrid($registry, $client);
    $lines = $grid->quoteLines($grid->product(42), [S_RED => 4]);
    $payload = ['buyerEmail' => 'buyer@example.test', 'lineItems' => $lines];
    assertTrue(is_string($grid->sendQuote($client, $payload)) && count($client->quotes) === 1, 'any other failure is sent once');
    $client->status = 400;
    $client->says = 'firstName must be shorter than or equal to 100 characters';
    assertSame($client->says, $grid->sendQuote($client, $payload), 'a 400 about what the shopper typed is the answer');
    assertSame(2, count($client->quotes), 'sent once');
    assertTrue($grid->storeIds(42, $grid->choose($grid->product(42), S_RED)) !== [], 'and no other shopper loses the store ids');
    $client->says = 'lineItems.0.property storeProductId should not exist';
    assertSame(['id' => 'q-1'], $grid->sendQuote($client, $payload), 'sent again without them');
    assertSame(['buyerEmail' => 'buyer@example.test', 'lineItems' => [
        array_diff_key($lines[0], ['storeProductId' => 1, 'storeOption' => 1]),
    ]], $client->quotes[3], 'nothing else changes');
    assertSame([], $grid->storeIds(42, $grid->choose($grid->product(42), S_RED)), 'and left out from then on');
    assertTrue($grid->isSupported(), 'the grid itself stays');
});

check('a grid line names its product and options in the store, only when TackQuote takes them', function () {
    $named = static function (?array $capabilities): array {
        $registry = gridWorld();
        GridTestClient::$capabilities = $capabilities;
        $grid = new OptionGrid($registry, new GridTestClient('https://api.tackquote.com/v1', 'sk_live_grid'));
        $line = $grid->quoteLines($grid->product(42), [S_RED => 4])[0];

        return array_diff_key($line, array_flip(['sku', 'name', 'quantity', 'unitPrice']));
    };
    assertSame(['storeProductId' => '42', 'storeOption' => S_RED], $named(['option_grid', 'store_line_ids']), 'named');
    // An older TackQuote refuses the whole request for a field it does not know.
    assertSame([], $named(['option_grid']), 'an older TackQuote');
    assertSame([], $named(null), 'no answer');
});

check('select and radio choices are named themselves, any other choice is kept in the store', function () {
    ChoiceRows::$rows = [];
    $registry = gridWorld();
    $registry->get('model_catalog_product')->options = [
        gridOption(5, 'Size', [gridValue(51, 'M')]),
        ['required' => '0'] + gridOption(3, 'Extras', [gridValue(31, 'Bag')], 'checkbox'),
        ['required' => '0'] + gridOption(4, 'Engraving', [], 'text'),
    ];
    GridTestClient::$capabilities = ['option_grid', 'store_line_ids'];
    $grid = new OptionGrid($registry, new GridTestClient('https://api.tackquote.com/v1', 'sk_live_grid'));
    $named = static function (array $chosen) use ($grid): array {
        $product = $grid->product(42);
        $line = $grid->quoteLines($product, [$grid->choose($product, (string) json_encode((object) $chosen))['id'] => 1])[0];

        return array_intersect_key($line, ['storeProductId' => 1, 'storeOption' => 1]);
    };
    assertSame(['storeProductId' => '42', 'storeOption' => '5:51'], $named(['5' => '51']), 'the order can place it');
    assertSame([], ChoiceRows::$rows, 'and nothing is kept for it');
    $keptAs = static fn (int $row): array => ['storeProductId' => '42', 'storeOption' => '9999999999:' . $row];
    assertSame($keptAs(1), $named(['5' => '51', '3' => ['31']]), 'a ticked box');
    assertSame($keptAs(2), $named(['5' => '51', '4' => "Bea's \u{1F381}"]), 'a text');
    assertSame($keptAs(2), $named(['5' => '51', '4' => "Bea's \u{1F381}"]), 'the same choice is kept once');
    assertSame(2, count(ChoiceRows::$rows), 'without another row');
    assertSame(
        ['values' => [5 => ['51']], 'texts' => [4 => "Bea's \u{1F381}"], 'files' => []],
        json_decode(ChoiceRows::$rows[1]['choice'], true),
        'the whole choice'
    );
    // What TackQuote accepts as a storeOption (its STORE_OPTION pattern).
    assertTrue(preg_match('/^[1-9]\d{0,9}:[1-9]\d{0,9}$/', $keptAs(2)['storeOption']) === 1, 'the form');
    assertSame(null, $grid->choose($grid->product(42), '9999999999:1'), 'a browser cannot name a kept choice');
    ChoiceRows::$refuses = true;
    try {
        assertSame(['storeProductId' => '42'], $named(['5' => '51', '4' => 'AB']), 'not kept: the order will ask');
    } finally {
        ChoiceRows::$refuses = false;
    }
});

check('a product whose options were all left out says so, one without options does not', function () {
    $sent = static function (string $way, array $options): array {
        ChoiceRows::$rows = [];
        $registry = gridWorld();
        GridTestCurrency::$value = 1.0;
        RecordingApiClient::$capabilities = ['option_grid', 'store_line_ids'];
        $registry->get('model_catalog_product')->options = $options;
        $way === 'quote' ? gridChosen($registry, 'quote', []) : gridQuote($registry, [], [['product_id' => 42, 'quantity' => 1]]);
        RecordingApiClient::$capabilities = null;
        GridTestCurrency::$value = 2.0;

        return array_intersect_key(RecordingApiClient::$calls[0]['lineItems'][0], ['externalProductId' => 1, 'storeProductId' => 1, 'storeOption' => 1]);
    };
    $engraving = [['required' => '0'] + gridOption(4, 'Engraving', [], 'text')];
    foreach (['quote', 'list'] as $way) {
        assertSame(
            ['externalProductId' => '42', 'storeProductId' => '42', 'storeOption' => '9999999999:1'],
            $sent($way, $engraving),
            $way
        );
        assertSame(['values' => [], 'texts' => [], 'files' => []], json_decode(ChoiceRows::$rows[0]['choice'], true), $way . ': nothing chosen');
        assertSame(['externalProductId' => '42'], $sent($way, []), $way . ': no options');
    }
});

check('an option that is gone is said, and nothing is sent', function () {
    $got = gridQuote(gridWorld(), [
        ['product_id' => 42, 'option' => S_RED, 'quantity' => 4],
        ['product_id' => 42, 'option' => '5:1,8:1', 'quantity' => 1],
    ]);
    assertSame('One of the options on your list is no longer available. Remove it and try again.', $got['error'] ?? null, 'error');
    assertSame([], RecordingApiClient::$calls, 'nothing sent');
});

/** Post to quote() or row() as the product page does. */
function gridChosen(Registry $registry, string $method, $chosen, int $quantity = 1): array
{
    $registry->get('request')->post = [
        'email' => 'buyer@example.com', 'product_id' => '42', 'quantity' => (string) $quantity,
        'option' => htmlspecialchars((string) json_encode((object) $chosen), ENT_COMPAT, 'UTF-8'),
    ];
    (new GridTestStorefront($registry))->$method();

    return json_decode($registry->get('response')->output, true);
}

check('the product page\'s own button asks for the chosen options at their price, grid on or off', function () {
    $registry = gridWorld(['module_tackquotes_option_grid' => 0]);
    $registry->get('db')->rows = [['quantity' => '10', 'type' => 'F', 'price' => '15.0000']];
    $got = gridChosen($registry, 'quote', ['5' => '51', '8' => '82'], 10);
    assertTrue(isset($got['success']), json_encode($got));
    assertSame([['sku' => 'TEE', 'name' => 'Work & Play Tee (Size: M, Color: Red & White)', 'quantity' => 10, 'unitPrice' => 36.0]],
        RecordingApiClient::$calls[0]['lineItems'], 'line');
});

check('a required option without an answer is named, and nothing is sent', function () {
    foreach ([[['8' => '81'], 'Color'], [[], 'Size, Color'], [['8' => '', '5' => []], 'Size, Color']] as [$chosen, $missing]) {
        foreach (['quote', 'row'] as $method) {
            $got = gridChosen(gridWorld(), $method, $chosen);
            assertSame('Choose or fill in the options of Work & Play Tee first: ' . $missing . '.', $got['error'] ?? null, $method);
        }
        assertTrue(strpos($got['href'], 'product_id=42') !== false, 'the product\'s address');
    }
    // From a category tile.
    $got = gridQuote(gridWorld(), [], [['product_id' => 42, 'quantity' => 1]]);
    assertSame('Choose or fill in the options of Work & Play Tee first: Size, Color.', $got['error'] ?? null, 'list');
    assertSame([], RecordingApiClient::$calls, 'nothing sent');
});

check('an answer the product does not have is refused', function () {
    $gone = 'One of these options is no longer available. Reload the page and choose again.';
    foreach ([['8' => '99', '5' => '51'], ['8' => ['81', '82'], '5' => '51'], ['8' => '81', '5' => '51', '77' => '1']] as $chosen) {
        assertSame($gone, gridChosen(gridWorld(), 'quote', $chosen)['error'] ?? null, json_encode($chosen));
    }
    $registry = gridWorld();
    $registry->get('model_catalog_product')->options[0]['product_option_value'][0]['quantity'] = '0';
    assertSame($gone, gridChosen($registry, 'quote', ['8' => '81', '5' => '51'])['error'] ?? null, 'sold out, as the page leaves it out');
    assertSame([], RecordingApiClient::$calls, 'nothing sent');
});

check('a list row has the grid\'s own id, name and shown price', function () {
    assertSame(['option' => M_RED, 'name' => 'Work & Play Tee (Size: M, Color: Red & White)', 'price' => '55,20 EUR'],
        gridChosen(gridWorld(), 'row', ['8' => '82', '5' => '51']), 'row');
    assertSame('', gridChosen(gridWorld(['config_customer_price' => 1]), 'row', ['8' => '82', '5' => '51'])['price'], 'no price where the store hides it');
});

check('checkboxes, text and files can be quoted, and an option not required left out', function () {
    $world = static function (): Registry {
        $registry = gridWorld();
        $registry->get('model_catalog_product')->options = [
            gridOption(3, 'Extras', [gridValue(31, 'Bag', ['price' => '1.0000']), gridValue(32, 'Box', ['price' => '0.5000', 'price_prefix' => '-'])], 'checkbox'),
            gridOption(4, 'Engraving', [], 'text'),
            ['required' => '0'] + gridOption(6, 'Artwork', [], 'file'),
        ];
        $registry->set('model_tool_upload', new class {
            public function getUploadByCode(string $code): array
            {
                return $code === 'c0de' ? ['name' => 'logo.png'] : [];
            }
        });

        return $registry;
    };
    $row = gridChosen($world(), 'row', ['3' => ['32', '31'], '4' => 'Hi & <3', '6' => 'c0de']);
    assertSame('Work & Play Tee (Extras: Bag, Extras: Box, Engraving: Hi & <3, Artwork: logo.png)', $row['name'], 'name');
    $got = gridQuote($world(), [['product_id' => 42, 'option' => $row['option'], 'quantity' => 2]]);
    assertTrue(isset($got['success']), json_encode($got));
    assertSame([['sku' => 'TEE', 'name' => $row['name'], 'quantity' => 2, 'unitPrice' => 41.0]], RecordingApiClient::$calls[0]['lineItems'], 'line');
    $grid = new OptionGrid($world(), new GridTestClient('https://api.tackquote.com/v1', 'sk_live_grid'));
    $chosen = $grid->choose($grid->product(42), (string) json_encode(['3' => ['31'], '4' => '7', '6' => 'c0de']));
    assertSame([6 => 'logo.png'], $chosen['choice']['files'], 'the file is known to be missing on the order');
    assertSame('Work & Play Tee (Extras: Bag, Engraving: 7)', gridChosen($world(), 'row', ['3' => ['31'], '4' => '7'])['name'], 'left out');
    assertTrue(isset(gridChosen($world(), 'quote', ['3' => ['31'], '4' => '7', '6' => 'other'])['error']), 'a file the store does not have');
});

check('a product without options goes as before, with its id', function () {
    $registry = gridWorld(['config_currency' => 'EUR']);
    $registry->get('model_catalog_product')->options = [];
    $registry->get('session')->data['currency'] = 'EUR';
    assertSame(['option' => '', 'name' => 'Work & Play Tee', 'price' => ''], gridChosen($registry, 'row', []), 'row');
    assertTrue(isset(gridQuote($registry, [], [['product_id' => 42, 'quantity' => 1]])['success']), 'sent');
    assertSame('Work &amp; Play Tee', RecordingApiClient::$calls[0]['lineItems'][0]['name'], 'the line of before');
});

check('the quote list keeps its caps with options on it', function () {
    $many = [];
    for ($i = 1; $i <= 501; ++$i) {
        $many[] = ['product_id' => 42, 'option' => '5:' . $i . ',8:81', 'quantity' => 1];
    }
    assertTrue(strpos(gridQuote(gridWorld(), $many)['error'], '500 different options') !== false, 'options');
    $products = array_map(static fn ($i) => ['product_id' => $i, 'option' => S_RED, 'quantity' => 1], range(1, 50));
    assertTrue(strpos(gridQuote(gridWorld(), $products, [['product_id' => 42, 'quantity' => 1]])['error'], '50 different products') !== false, 'products');
    assertSame('Your quote list is empty.', gridQuote(gridWorld(), [])['error'], 'empty');
});

check('posted ids are only option:value pairs', function () {
    foreach (['5:51', S_RED, '1:2,3:4,5:6'] as $id) {
        assertTrue(OptionGrid::isId($id), $id);
    }
    foreach (['', '42', '5:', "5:51\n", '5:51;8:81', '0:1', ['5:51'], 551, '5:51,'] as $id) {
        assertTrue(!OptionGrid::isId($id), json_encode($id));
    }
});

check('save() keeps the two grid switches', function () {
    [$controller, , $model] = makeController(['modify:' . ROUTE], [
        'module_tackquotes_api_url' => 'https://api.tackquote.com/v1',
        'module_tackquotes_option_grid' => '1',
        'module_tackquotes_grid_visitor_prices' => '0',
    ]);
    $controller->save();
    $saved = $model->writes[0]['values'];
    assertSame([1, 0], [$saved['module_tackquotes_option_grid'], $saved['module_tackquotes_grid_visitor_prices']], 'saved');
});

/** The admin controller with TackQuote's ping scripted. */
class GridTestAdmin extends QuietTackquotes
{
    public static array $keys = [];

    protected function connectionClient(string $apiUrl, string $apiKey): GridApiClient
    {
        self::$keys[] = $apiKey;

        return new class($apiUrl, $apiKey) extends GridTestClient {
            public function checkConnection(): array
            {
                return ['result' => self::CONNECTION_OK, 'message' => ''];
            }
        };
    }
}

/** One admin action with a saved key and TackQuote's ping listing these. @return array [controller, response] */
function gridAdmin(?array $capabilities, array $post = [], array $config = []): array
{
    gridWorld();
    GridTestClient::$capabilities = $capabilities;
    GridTestAdmin::$keys = [];

    return makeController(['modify:' . ROUTE], $post, $config + [
        'module_tackquotes_api_url' => 'https://api.tackquote.com/v1',
        'module_tackquotes_api_key' => 'sk_live_grid',
        'module_tackquotes_option_grid' => '1',
    ], GridTestAdmin::class);
}

check('a kept choice goes two years after its last quote, not sooner', function () {
    ChoiceRows::$rows = [];
    $keep = static fn (string $text): string => (new \Opencart\System\Library\Extension\Tack\ChosenOptions(new GridTestDb()))->keep(42, ['values' => [], 'texts' => [5 => $text], 'files' => []]);
    try {
        $keep('quoted once');
        $again = $keep('quoted again');
        ChoiceRows::$month = 20;
        assertSame($again, $keep('quoted again'), 'the same row');
        ChoiceRows::$month = 24;
        $keep('new');
        assertSame(3, count(ChoiceRows::$rows), 'a quote can still be open');
        ChoiceRows::$month = 25;
        $keep('newer');
        assertSame(['quoted again', 'new', 'newer'], array_map(
            static fn (array $row): string => json_decode($row['choice'], true)['texts'][5],
            array_values(ChoiceRows::$rows)
        ), 'only the one not quoted since');
    } finally {
        ChoiceRows::$month = 0;
        ChoiceRows::$rows = [];
    }
});

check('what an older release kept about TackQuote is asked again', function () {
    $registry = gridWorld();
    $key = 'tackquotes.gridsupport.' . substr(hash('sha256', 'https://api.tackquote.com/v1|sk_live_grid'), 0, 32);
    // Written by 1.7.1, minutes before the update.
    $registry->get('cache')->set($key, ['supported' => true, 'needs_key' => false, 'until' => time() + 3000], 3600);
    GridTestClient::$capabilities = ['option_grid', OptionGrid::CAPABILITY_STORE_IDS];
    $pings = GridTestClient::$pings;
    $grid = new OptionGrid($registry, new GridTestClient('https://api.tackquote.com/v1', 'sk_live_grid'));
    $none = ['id' => '', 'choice' => null];
    assertSame(['storeProductId' => '42'], $grid->storeIds(42, $none), 'at once');
    $grid->storeIds(42, $none);
    assertSame($pings + 1, GridTestClient::$pings, 'and asked once');
});

const NEEDS_KEY = ['lifecycle', 'option_grid_needs_key'];

check('no grid in the store while only the key is in the way', function () {
    $registry = gridWorld();
    GridTestClient::$capabilities = NEEDS_KEY;
    $grid = new OptionGrid($registry, new GridTestClient('https://api.tackquote.com/v1', 'sk_live_grid'));
    assertSame([false, true], [$grid->isSupported(), $grid->needsKey()], 'hidden, and why');
    assertSame(1, GridTestClient::$pings, 'asked once for both');
    GridTestClient::$capabilities = null;
    $key = 'tackquotes.gridsupport.' . substr(hash('sha256', 'https://api.tackquote.com/v1|sk_live_grid'), 0, 32);
    $registry->get('cache')->set($key, ['until' => 1] + $registry->get('cache')->get($key));
    assertSame([false, false], [$grid->isSupported(), $grid->needsKey()], 'nothing is said once TackQuote is away');
});

check('the settings page is told only when the key is what is missing', function () {
    $told = static function (?array $capabilities, array $config = []): bool {
        [$controller] = gridAdmin($capabilities, [], $config);

        return (new ReflectionMethod(get_parent_class(QuietTackquotes::class), 'buildFormData'))->invoke($controller)['option_grid_needs_key'];
    };
    assertSame(true, $told(NEEDS_KEY), 'the key is missing a permission');
    assertSame(false, $told(['lifecycle', 'option_grid']), 'the grid works');
    assertSame(false, $told(['lifecycle']), 'an older TackQuote, or an ended subscription');
    assertSame(false, $told(null), 'TackQuote is away');
    assertSame(false, $told(NEEDS_KEY, ['module_tackquotes_option_grid' => '0']), 'the grid is off');
    assertSame(0, GridTestClient::$pings, 'and TackQuote is not asked');
    assertSame(false, $told(NEEDS_KEY, ['module_tackquotes_api_key' => '']), 'no key');
    assertSame(0, GridTestClient::$pings, 'nor without a key');
});

check('Test connection and Save say it for the posted key', function () {
    $post = ['module_tackquotes_api_url' => 'https://api.tackquote.com/v1', 'module_tackquotes_api_key' => 'sk_typed', 'module_tackquotes_option_grid' => '1'];
    [$controller, $response] = gridAdmin(NEEDS_KEY, $post);
    $controller->test();
    $json = decodeJson($response);
    assertTrue(strpos($json['warning'] ?? '', 'Press "Connect with TackQuote" again') !== false && !isset($json['success']), 'test');
    assertSame(['sk_typed', 'sk_typed'], GridTestAdmin::$keys, 'the typed key is the one asked about');
    [$controller, $response] = gridAdmin(NEEDS_KEY, $post);
    $controller->save();
    $success = decodeJson($response)['success'];
    assertTrue(strpos($success, '"Quotes: Write" and "Storefront: Read"') !== false, 'save');
    foreach ([[['option_grid'], $post], [null, $post], [NEEDS_KEY, ['module_tackquotes_option_grid' => '0'] + $post]] as [$capabilities, $posted]) {
        [$controller, $response] = gridAdmin($capabilities, $posted);
        $controller->test();
        assertTrue(isset(decodeJson($response)['success']), 'test says nothing more');
        [$controller, $response] = gridAdmin($capabilities, $posted);
        $controller->save();
        assertTrue(strpos(decodeJson($response)['success'], 'size and color grid') === false, 'save says nothing more');
    }
});

check('the settings page shows the message, and Test connection sends the switch', function () {
    $twig = file_get_contents(dirname(__DIR__) . '/admin/view/template/module/tackquotes.twig');
    assertTrue(preg_match('/{% if option_grid_needs_key %}\s*<div class="alert alert-warning"[^>]*>{{ text_option_grid_needs_key\|e }}/', $twig) === 1, 'message');
    assertTrue(strpos($twig, "body.set('module_tackquotes_option_grid', document.getElementById('input-option-grid').value)") !== false, 'switch');
});
