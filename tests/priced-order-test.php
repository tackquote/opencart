<?php

/**
 * An accepted quote placed at its agreed prices: catalog/controller/api/order.php
 * `capabilities()` and `priced()`, and system/library/agreed_order.php.
 *
 * Required by tests/run.php after its harness (check(), assertSame(), assertTrue()).
 *
 * PricedDb answers the statements the route sends and keeps the orders that
 * PricedOrderModel writes, so a second request meets the first one's order. The model
 * stands for core's `checkout/order`; which keys it reads was taken from
 * catalog/model/checkout/order.php of 4.0.2.3 and 4.1.0.3.
 *
 * Mutations, each turns a check here red:
 *   P1 priced(): drop authorize() -> "nobody without the token".
 *   P2 placePriced(): drop `$existing = $ledger->find(…)` (use null) -> "sent twice".
 *   P3 priced(): ignore the GET_LOCK answer -> "while the first still runs".
 *   P4 inStoreCurrency(): drop the line check -> "names the line whose price".
 *   P5 inStoreCurrency(): drop the sum check -> "does not add up".
 *   P6 toStore(): always return $kept -> "a rate that cannot hold".
 *   P7 minor(): drop the remainder check -> "finer than the store shows".
 *   P8 agreedProducts(): drop the `required` loop -> "without its required option".
 *   P9 agreedProducts(): drop the own-option check -> "option of another product".
 *   P10 text(): return the raw text -> "cannot put markup".
 *   P11 placePriced(): drop the status check of an existing order -> "left unfinished".
 *   P12 read(): accept any quantity -> "half a piece".
 *   P13 buildOrderData(): drop `language_code` -> "the order carries the agreed prices".
 *   P14 OrderLedger::find(): read `tracking` only -> "an edit in OpenCart".
 *   P24 OrderLedger::find(): drop the LOWER(email) condition -> "somebody else's order".
 *   P25 OrderLedger::keep(): do not set `date_added` -> "changes the buyer's email".
 *   P26 OrderLedger::find(): drop the 600 seconds branch -> "an order of version 1.8.0".
 *   P15 placePriced(): drop the `order_deleted` refusal -> "deleted in the store".
 *   P16 OrderLedger::find(): drop the `tracking` look of an unfinished start -> "stopped before its number".
 *   P17 OrderLedger::capabilities(): list it without usable() -> "without the lock or the table".
 *   P18 placePriced(): drop `$addresses +` -> "ready to ship".
 *   P19 isCancelled(): return false -> "says when the store has cancelled".
 *   P20 agreedProducts(): drop the option_twice refusal -> "one option with two values".
 *   P21 confirm(): drop the register() -> "the order email".
 *   P22 Words::own(): always load English -> "a store in another language".
 *   P23 buildOrderData(): no payment_method -> "the order email".
 */

use Opencart\Catalog\Controller\Extension\Tack\Api\Order as OrderApi;
use Opencart\Catalog\Controller\Extension\Tack\Event\Quote as OrderMailEvent;
use Opencart\System\Engine\Registry;
use Opencart\System\Library\Extension\Tack\AgreedOrder;
use Tack\Test\Config;
use Tack\Test\Request;
use Tack\Test\Response;

echo "\nTackQuote for OpenCart — accepted quotes at their agreed prices\n";

class PricedDb
{
    /** @var array<int, array<string, mixed>> */
    public array $orders = [];
    public bool $locked = false;
    /** @var array<string, array{order_id: int, placed: int}>|null null before the table is made */
    public ?array $ledger = null;
    /** PostgreSQL: no GET_LOCK() and not this CREATE TABLE. */
    public bool $postgres = false;
    public string $optionType = 'select';
    /** @var array<int, array<string, mixed>> more options of product 42 */
    public array $moreOptions = [];
    /** Product 42 is a variant of 41, which has the options, and fixes these of them. */
    public ?string $variantOf41 = null;
    public string $mailView = 'order_add';
    /** @var array<int, array<string, string>> the order emails core would send */
    public array $mails = [];
    /** @var array<int, array<string, string>> the store's `event` table */
    public array $events = [];
    /** @var string[] what was written to the store's error log */
    public array $log = [];
    /** Throws on the status, as a database that went away. */
    public bool $stops = false;
    public int $edits = 0;
    public int $now = 1000000;
    /** @var array<string, array{value: string, decimal_place: string}> */
    public array $currencies = [
        'USD' => ['value' => '1.00000000', 'decimal_place' => '2'],
        'EUR' => ['value' => '0.90000000', 'decimal_place' => '2'],
        'JPY' => ['value' => '150.00000000', 'decimal_place' => '0'],
        'IDR' => ['value' => '16000.00000000', 'decimal_place' => '2'],
    ];

    public function escape(string $value): string
    {
        return addslashes($value);
    }

    public function query(string $sql)
    {
        $kept = ChoiceRows::answer($sql);
        if ($kept !== null) {
            return $kept;
        }
        $rows = [];
        if ($this->postgres && preg_match('/GET_LOCK|CREATE TABLE/', $sql) === 1) {
            throw new RuntimeException('Error: syntax');
        }
        if (strpos($sql, 'CREATE TABLE IF NOT EXISTS `oc_tackquote_order`') === 0) {
            $this->ledger ??= [];
        } elseif (preg_match("/^REPLACE INTO `oc_tackquote_order` SET `reference` = '(\w+)'/", $sql, $m) === 1) {
            $this->ledger[$m[1]] = ['order_id' => 0, 'placed' => 0, 'date_added' => $this->now];
        } elseif (preg_match("/^UPDATE `oc_tackquote_order` SET `order_id` = '(\d+)', `placed` = '(\d)'(, `date_added` = COALESCE\(\(SELECT `o`.`date_added` FROM `oc_order` `o` WHERE `o`.`order_id` = '\\1'\), `date_added`\))? WHERE `reference` = '(\w+)'/", $sql, $m) === 1) {
            if (isset($this->ledger[$m[4]])) {
                $made = $m[3] === '' ? null : ($this->orders[(int) $m[1]]['date_added'] ?? null);
                $this->ledger[$m[4]] = ['order_id' => (int) $m[1], 'placed' => (int) $m[2]] + ($made === null ? [] : ['date_added' => $made]) + $this->ledger[$m[4]];
            }
        } elseif (preg_match("/FROM `oc_tackquote_order` .*`t`.`reference` = '(\w+)'/", $sql, $m) === 1) {
            if (isset($this->ledger[$m[1]])) {
                $kept = $this->ledger[$m[1]];
                $order = $this->orders[$kept['order_id']] ?? null;
                // The statement's own conditions on the joined order.
                $near = '`o`.`order_status_id` > 0 AND (`o`.`date_added` = `t`.`date_added`'
                    . ' OR (ABS(TIMESTAMPDIFF(SECOND, `t`.`date_added`, `o`.`date_added`)) <= 600 AND LOWER(`o`.`email`) = LOWER(\'';
                $email = preg_match("/LOWER\('([^']*)'\)/", $sql, $e) === 1 ? strtolower($e[1]) : null;
                $joined = $order !== null && (strpos($sql, "`o`.`tracking` = '") === false
                    || $order['tracking'] === $m[1]
                    || (strpos($sql, $near) !== false && $order['order_status_id'] > 0
                        && ($kept['date_added'] === $order['date_added']
                            || (abs($kept['date_added'] - $order['date_added']) <= 600 && strtolower($order['email'] ?? '') === $email))));
                $rows = [$kept + ['status' => $joined ? $order['order_status_id'] : null]];
            }
        } elseif (preg_match("/^SELECT `name` FROM `oc_order_status` WHERE `order_status_id` = '(\d+)'/", $sql, $m) === 1) {
            $rows = [['name' => [1 => 'Pending', 7 => 'Canceled', 9 => 'Canceled Reversal'][(int) $m[1]] ?? '']];
        } elseif (strpos($sql, 'FROM `oc_address_format`') !== false) {
            $rows = [['address_format' => '{firstname} {city}']];
        } elseif (strpos($sql, 'GET_LOCK') !== false) {
            $rows = [['got' => $this->locked ? 0 : 1]];
        } elseif (preg_match("/`tracking` = '([^']*)'/", $sql, $m) === 1) {
            foreach ($this->orders as $id => $order) {
                if ($order['tracking'] === $m[1]) {
                    $rows[] = ['order_id' => $id, 'placed' => '0', 'status' => $order['order_status_id']];
                }
            }
        } elseif (preg_match("/FROM `oc_currency` WHERE `code` = '(\w+)'/", $sql, $m) === 1) {
            if (isset($this->currencies[$m[1]])) {
                $rows = [['currency_id' => 7, 'code' => $m[1]] + $this->currencies[$m[1]]];
            }
        } elseif (strpos($sql, '`oc_product_to_store`') !== false) {
            foreach ([[40, 1, 'iPhone'], [42, 1, 'Cinema'], [43, 0, 'Gone']] as [$id, $status, $name]) {
                if (preg_match('/\(([\d,]+)\)$/', $sql, $m) === 1 && in_array((string) $id, explode(',', $m[1]), true)) {
                    $variant = $id === 42 && $this->variantOf41 !== null;
                    $rows[] = ['product_id' => $id, 'master_id' => $variant ? 41 : 0, 'override' => $variant ? $this->variantOf41 : '', 'model' => 'M' . $id, 'status' => $status, 'name' => $name];
                }
            }
        } elseif (strpos($sql, '`oc_product_option` ') !== false) {
            $rows = [
                ['product_id' => 42, 'product_option_id' => 5, 'required' => 1, 'type' => $this->optionType, 'name' => 'Size'],
                ['product_id' => 42, 'product_option_id' => 6, 'required' => 0, 'type' => 'radio', 'name' => 'Color'],
                ...$this->moreOptions,
            ];
            if ($this->variantOf41 !== null) {
                $rows = strpos($sql, '41') === false ? [] : array_map(static fn (array $row): array => ['product_id' => 41] + $row, $rows);
            }
        } elseif (strpos($sql, '`oc_product_option_value` ') !== false) {
            $rows = [
                ['product_id' => 42, 'product_option_id' => 5, 'product_option_value_id' => 50, 'name' => 'Large'],
                ['product_id' => 42, 'product_option_id' => 5, 'product_option_value_id' => 51, 'name' => 'Small'],
                ['product_id' => 42, 'product_option_id' => 6, 'product_option_value_id' => 60, 'name' => 'Red'],
                ['product_id' => 42, 'product_option_id' => 7, 'product_option_value_id' => 70, 'name' => 'Gift box'],
                ['product_id' => 42, 'product_option_id' => 7, 'product_option_value_id' => 71, 'name' => 'Ribbon'],
            ];
            if ($this->variantOf41 !== null) {
                $rows = array_map(static fn (array $row): array => ['product_id' => 41] + $row, $rows);
            }
        } elseif (preg_match("/`o`.`order_id` = '(\d+)'/", $sql, $m) === 1) {
            $order = $this->orders[(int) $m[1]];
            $rows = [[
                'total' => $order['total'], 'order_status_id' => $order['order_status_id'], 'currency_code' => $order['currency_code'],
                'currency_value' => $order['currency_value'], 'order_status' => 'Pending',
                'decimal_place' => $this->currencies[$order['currency_code']]['decimal_place'],
            ]];
        }

        return (object) ['rows' => $rows, 'row' => $rows[0] ?? []];
    }
}

/** Core's `checkout/order`, as far as this route uses it. */
class PricedOrderModel
{
    public function __construct(private PricedDb $db, private ?Registry $registry = null)
    {
    }

    public function addOrder(array $data): int
    {
        // 4.1.0.3 hands these to escape(string): a missing one stops the request.
        foreach (['subscription_id', 'invoice_prefix', 'store_name', 'language_code', 'tracking', 'comment', 'telephone'] as $key) {
            if (!isset($data[$key])) {
                throw new RuntimeException('addOrder() reads ' . $key);
            }
        }
        $id = 100 + count($this->db->orders);
        // Later than the row of the ledger was started.
        $this->db->now += 2;
        $this->db->orders[$id] = $data + ['order_status_id' => 0, 'date_added' => $this->db->now];

        return $id;
    }

    public function editOrder(int $orderId, array $data): void
    {
        ++$this->db->edits;
        $this->db->orders[$orderId] = $data + $this->db->orders[$orderId];
    }

    /** As core's model proxy does: the events first, and what they throw is not caught. */
    public function addHistory(int $orderId, int $statusId, string $comment = '', bool $notify = false): void
    {
        $route = 'checkout/order.addHistory';
        $args = [$orderId, $statusId, $comment, $notify];
        $this->registry->get('event')->trigger('model/checkout/order.addHistory/before', [&$route, &$args]);
        if ($this->db->stops) {
            throw new RuntimeException('Error: server has gone away in /srv/www/store/system/library/db.php');
        }
        $this->setStatus($orderId, $statusId);
        $this->registry->get('event')->trigger('model/checkout/order.addHistory/after', [&$route, &$args]);
    }

    private function setStatus(int $orderId, int $statusId): void
    {
        $this->db->orders[$orderId]['order_status_id'] = $statusId;
        // core's mail/order: the view's before event gets the route and the data by reference.
        $route = 'mail/' . $this->db->mailView;
        $data = [
            'text_greeting' => 'will be processed once payment has been confirmed.',
            'payment_method' => $this->db->orders[$orderId]['payment_method']['name'],
        ];
        foreach ($this->registry->get('event')->registered as [$trigger, $action]) {
            if ($trigger === 'view/' . $route . '/before' && $action === 'extension/tack/event/quote.orderMail') {
                $code = $output = '';
                $args = [&$route, &$data, &$code, &$output];
                (new OrderMailEvent($this->registry))->orderMail(...$args);
            }
        }
        $this->db->mails[] = $data;
    }
}

class PricedApi extends OrderApi
{
    public static string $body = '';

    protected function rawBody(): string
    {
        return self::$body;
    }
}

/** `localisation/country` and `localisation/zone`: 4.1's rows, without the address format's text. */
class PricedPlaces
{
    public function getCountries(): array
    {
        return [['country_id' => 223, 'name' => 'United States', 'iso_code_2' => 'US', 'address_format_id' => 1]];
    }

    public function getZonesByCountryId(int $countryId): array
    {
        return [['zone_id' => 3624, 'code' => 'CA', 'name' => 'California'], ['zone_id' => 3655, 'code' => 'NY', 'name' => 'New York']];
    }
}

class PricedEvents
{
    /** @var array<int, array{0: string, 1: string}> */
    public array $registered = [];

    public function register(string $trigger, \Opencart\System\Engine\Action $action, int $priority = 0): void
    {
        $this->registered[] = [$trigger, $action->route, $action];
    }

    public function unregister(string $trigger, string $route): void
    {
        $this->registered = array_filter($this->registered, static fn (array $row): bool => $row[0] !== $trigger || $row[2]->getId() !== $route);
    }

    public function trigger(string $event, array $args): void
    {
        foreach ($this->registered as [$trigger, , $action]) {
            if (fnmatch($trigger, $event)) {
                $action->execute($this->registry, $args);
            }
        }
    }

    public function __construct(private Registry $registry)
    {
    }
}

class PricedLoader
{
    public function __construct(private Registry $registry)
    {
    }

    /** As core: a language this extension does not ship loads nothing and says nothing. */
    public function language(string $route, string $prefix = '', string $code = ''): void
    {
        $file = __DIR__ . '/../catalog/language/' . ($code ?: $this->registry->get('config')->get('config_language'))
            . '/' . substr($route, strlen('extension/tack/')) . '.php';
        if (is_file($file)) {
            $this->registry->get('language')->load($file);
        }
    }

    public function model(string $route): void
    {
    }
}

/** @return array{0: int, 1: array<string, mixed>} status and JSON */
function pricedCall(PricedDb $db, array $body, string $action = 'priced', string $token = 'feed-token', string $method = 'POST', array $config = []): array
{
    $registry = new Registry();
    $request = new Request();
    $request->server['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
    $request->server['REQUEST_METHOD'] = $method;
    $response = new Response();
    $registry->set('request', $request);
    $registry->set('response', $response);
    $registry->set('db', $db);
    $registry->set('load', new PricedLoader($registry));
    $registry->set('model_checkout_order', new PricedOrderModel($db, $registry));
    $events = new PricedEvents($registry);
    foreach ($db->events as $row) {
        $events->register(substr($row['trigger'], strlen('catalog/')), new \Opencart\System\Engine\Action($row['action']), (int) $row['sort_order']);
    }
    $registry->set('event', $events);
    $registry->set('model_setting_event', new class($db->events) {
        public function __construct(private array $rows)
        {
        }

        public function getEvents(): array
        {
            return $this->rows;
        }
    });
    $registry->set('log', new class($db) {
        public function __construct(private PricedDb $db)
        {
        }

        public function write(string $message): void
        {
            $this->db->log[] = $message;
        }
    });
    $registry->set('language', new \Tack\Test\Language());
    $registry->set('model_localisation_country', new PricedPlaces());
    $registry->set('model_localisation_zone', new PricedPlaces());
    $registry->set('config', new Config($config + [
        'module_tackquotes_connector_token' => 'feed-token', 'config_store_id' => 0, 'config_language_id' => 1,
        'config_customer_group_id' => 1, 'config_order_status_id' => 1, 'config_language' => 'en-gb',
        'config_currency' => 'USD', 'config_processing_status' => ['1', '2'], 'config_complete_status' => ['5'],
        'config_void_status_id' => 16,
    ]));
    PricedApi::$body = (string) json_encode($body);
    ob_start();
    (new PricedApi($registry))->{$action}();
    assertSame('', ob_get_clean(), 'nothing is printed beside the answer');
    preg_match('/ (\d{3}) /', $response->headers[0], $m);

    return [(int) $m[1], (array) json_decode($response->output, true)];
}

/** 10 at 19.99 less 10% and 3 of an option, less 5, plus shipping and tax. */
function pricedQuote(array $over = []): array
{
    return $over + [
        'reference' => 'tqo_0123456789abcdef01234567',
        'customer' => ['email' => 'buyer@example.com', 'firstName' => 'Ana', 'lastName' => 'Diaz'],
        'currency' => 'USD', 'note' => 'TackQuote Q-000123',
        'lines' => [
            ['productId' => 40, 'quantity' => 10, 'unitPrice' => '17.991', 'lineTotal' => '179.91'],
            ['productId' => 42, 'option' => '5:50,6:60', 'quantity' => 3, 'unitPrice' => '5.00', 'lineTotal' => '15.00'],
        ],
        'discount' => '5.00', 'charges' => '0.00', 'shipping' => '12.50', 'tax' => '16.03', 'total' => '218.44',
    ];
}

/** @return array<string, float> title => value */
function pricedRows(array $order): array
{
    return array_column($order['totals'], 'value', 'title');
}

check('capabilities() lists priced orders, and only for the token', function () {
    [$status, $json] = pricedCall(new PricedDb(), [], 'capabilities', 'feed-token', 'GET');
    assertSame(200, $status, 'status');
    assertSame(['priced_orders'], $json['capabilities'], 'capabilities');
    assertSame(401, pricedCall(new PricedDb(), [], 'capabilities', 'wrong', 'GET')[0], 'wrong token');
});

check('the order carries the agreed prices, the option and every amount of the quote', function () {
    $db = new PricedDb();
    [$status, $json] = pricedCall($db, pricedQuote());
    assertSame(201, $status, json_encode($json));
    assertSame('218.44', $json['total'], 'the total the store answers');
    assertSame(false, $json['replayed'], 'a new order');
    $order = $db->orders[100];
    assertSame(17.991, $order['products'][0]['price'], 'agreed unit price');
    assertSame(179.91, $order['products'][0]['total'], 'agreed line total');
    assertSame(['Large', 'Red'], array_column($order['products'][1]['option'], 'value'), 'the chosen options');
    assertSame(
        ['Sub-Total' => 194.91, 'Quote discount' => -5.0, 'Shipping' => 12.5, 'Tax' => 16.03, 'Total' => 218.44],
        pricedRows($order),
        'the rows'
    );
    assertSame(1, $order['order_status_id'], 'out of "Missing orders"');
});

check('the order email does not ask for a payment, in 4.1 and in 4.0', function () {
    foreach (['order_add', 'order_invoice'] as $view) {
        $db = new PricedDb();
        $db->mailView = $view;
        pricedCall($db, pricedQuote());
        assertSame([[
            'text_greeting' => 'Thank you for your order. It was placed from the quote you accepted. Payment is as agreed on that quote.',
            'payment_method' => 'As agreed on the quote',
        ]], $db->mails, $view);
        // Core's admin reads both (admin/controller/sale/order.php of 4.1.0.4).
        assertSame('tackquote.agreed', $db->orders[100]['payment_method']['code'] ?? null, 'code');
    }
});

check('a store in another language keeps its own sentence, never ours in English', function () {
    $db = new PricedDb();
    pricedCall($db, pricedQuote(), config: ['config_language' => 'de-de']);
    assertSame([[
        'text_greeting' => 'will be processed once payment has been confirmed.',
        'payment_method' => 'TackQuote',
    ]], $db->mails, 'German');
    $db = new PricedDb();
    pricedCall($db, pricedQuote(), config: ['config_language' => 'en-us']);
    assertSame('As agreed on the quote', $db->mails[0]['payment_method'], 'another English');
});

check('nobody without the token can place an order', function () {
    $db = new PricedDb();
    assertSame(401, pricedCall($db, pricedQuote(), 'priced', 'wrong')[0], 'status');
    assertSame(405, pricedCall($db, pricedQuote(), 'priced', 'feed-token', 'GET')[0], 'GET');
    assertSame([], $db->orders, 'nothing written');
});

check('the same order sent twice is placed once', function () {
    $db = new PricedDb();
    pricedCall($db, pricedQuote());
    [$status, $json] = pricedCall($db, pricedQuote());
    assertSame(200, $status, 'status');
    assertSame([100, true], [$json['order_id'], $json['replayed']], 'the first order again');
    assertSame(1, count($db->orders), 'one order');
    pricedCall($db, pricedQuote(['reference' => 'tqo_ffffffffffffffffffffffff']));
    assertSame(2, count($db->orders), 'another quote is another order');
});

check('a retry while the first still runs writes nothing', function () {
    $db = new PricedDb();
    $db->locked = true;
    [$status, $json] = pricedCall($db, pricedQuote());
    assertSame([409, 'order_in_progress'], [$status, $json['code']], 'refused');
    assertSame([], $db->orders, 'nothing written');
});

check('an order left unfinished is finished, under its own number', function () {
    $db = new PricedDb();
    $db->orders[100] = ['tracking' => 'tqo_0123456789abcdef01234567', 'order_status_id' => 0, 'products' => []];
    $db->ledger = ['tqo_0123456789abcdef01234567' => ['order_id' => 100, 'placed' => 0]];
    [$status, $json] = pricedCall($db, pricedQuote());
    assertSame([201, 100, false, '218.44'], [$status, $json['order_id'], $json['replayed'], $json['total']], 'the same order');
    assertSame([1, 1, 2], [count($db->orders), $db->orders[100]['order_status_id'], count($db->orders[100]['products'])], 'one order, with all lines');
    assertSame(1, count($db->mails), 'and its email');
    [$status, $json] = pricedCall($db, pricedQuote());
    assertSame([200, true, 1], [$status, $json['replayed'], $db->edits], 'then it is a repeat');
});

/** The events OpenCart installs for a new order, and one of another extension after it. */
const ORDER_EVENTS = [
    ['trigger' => 'catalog/model/checkout/order.addHistory/before', 'action' => 'event/activity.addHistory', 'sort_order' => '1'],
    ['trigger' => 'catalog/model/checkout/order.addHistory/before', 'action' => 'mail/order', 'sort_order' => '1'],
    ['trigger' => 'catalog/model/checkout/order.addHistory/before', 'action' => 'mail/order.alert', 'sort_order' => '1'],
    ['trigger' => 'catalog/model/checkout/*/after', 'action' => 'extension/other/event/erp', 'sort_order' => '1'],
    ['trigger' => 'catalog/model/account/customer.addCustomer/after', 'action' => 'mail/register', 'sort_order' => '1'],
];

/**
 * @param string[] $failing the handlers that print a PHP warning and throw
 *
 * @return array{0: int, 1: array<string, mixed>, 2: PricedDb, 3: array<string, int>} with the handlers that ran
 */
function pricedWithFailing(array $failing): array
{
    $db = new PricedDb();
    $db->events = ORDER_EVENTS;
    $ran = [];
    foreach (ORDER_EVENTS as ['action' => $action]) {
        \Opencart\System\Engine\Action::$does[$action] = function () use ($action, $failing, &$ran): void {
            $ran[$action] = ($ran[$action] ?? 0) + 1;
            if (in_array($action, $failing, true)) {
                echo '<b>Warning</b>: fsockopen() in <b>/srv/www/store/system/library/mail/smtp.php</b>';
                throw new Exception('Error: Username not accepted from server!');
            }
        };
    }
    try {
        [$status, $json] = pricedCall($db, pricedQuote());
    } finally {
        \Opencart\System\Engine\Action::$does = [];
    }

    return [$status, $json, $db, $ran];
}

check('an order is placed when its email fails, and the answer says so', function () {
    [$status, $json, $db, $ran] = pricedWithFailing(['mail/order', 'mail/order.alert']);
    assertSame([201, 100, ['confirmation_email_not_sent', 'store_handler_failed']], [$status, $json['order_id'] ?? null, $json['warnings'] ?? null], 'placed');
    assertSame(1, $db->orders[100]['order_status_id'], 'not under Missing Orders');
    assertSame([100, 1], [$db->ledger['tqo_0123456789abcdef01234567']['order_id'], $db->ledger['tqo_0123456789abcdef01234567']['placed']], 'and known as placed');
    assertSame(
        ['event/activity.addHistory' => 1, 'mail/order' => 1, 'mail/order.alert' => 1, 'extension/other/event/erp' => 1],
        $ran,
        'every handler of the order ran once'
    );
    assertSame(2, count($db->log), 'the reasons are in the store\'s log');
    [$status, $json] = pricedCall($db, pricedQuote());
    assertSame([200, 100, []], [$status, $json['order_id'], $json['warnings']], 'a repeat is that order');
});

check('the warning tells the buyer\'s email from any other handler, each once', function () {
    $other = ['store_handler_failed'];
    foreach ([
        [[], []],
        [['mail/order'], ['confirmation_email_not_sent']],
        [['mail/order.alert'], $other],
        [['extension/other/event/erp'], $other],
        [['event/activity.addHistory', 'extension/other/event/erp'], $other],
    ] as [$failing, $warnings]) {
        [$status, $json, $db] = pricedWithFailing($failing);
        assertSame([201, $warnings, 1], [$status, $json['warnings'], $db->orders[100]['order_status_id']], implode(' ', $failing));
        assertSame(count($failing), count($db->log), 'a line for each');
        foreach ($failing as $i => $route) {
            assertTrue(strpos($db->log[$i], $route . ' failed for order 100') !== false, 'the log names ' . $route);
        }
    }
    $isEmail = ['\Opencart\System\Library\Extension\Tack\GuardedAction', 'isOrderEmail'];
    foreach (['mail/order', 'mail/order.index', 'mail/order|add', 'mail/order/add'] as $route) {
        assertSame(true, $isEmail($route), $route);
    }
    foreach (['mail/order.alert', 'mail/order|alert', 'mail/orders', 'mail/register', 'extension/mailchimp/event/order', 'extension/other/mail/order'] as $route) {
        assertSame(false, $isEmail($route), $route);
    }
});

check('an order that stopped is answered without paths, and the next request finishes it', function () {
    $db = new PricedDb();
    $db->stops = true;
    [$status, $json] = pricedCall($db, pricedQuote());
    assertSame([500, 'order_not_finished'], [$status, $json['code'] ?? null], 'JSON');
    assertTrue(strpos((string) json_encode($json), 'srv') === false, 'no path');
    assertTrue(strpos($db->log[0], 'gone away') !== false, 'the reason is in the log');
    $db->stops = false;
    [$status, $json] = pricedCall($db, pricedQuote());
    assertSame([201, 100, 1], [$status, $json['order_id'] ?? null, count($db->orders)], 'the same order');
});

check('an edit in OpenCart does not make a retry place a second order', function () {
    $db = new PricedDb();
    pricedCall($db, pricedQuote());
    // What core's order API writes when the admin saves an edit: the same order id.
    $db->orders[100]['tracking'] = '';
    [$status, $json] = pricedCall($db, pricedQuote());
    assertSame([200, 100, true], [$status, $json['order_id'] ?? null, $json['replayed'] ?? null], 'the first order again');
    assertSame(1, count($db->orders), 'one order');
});

check('an order deleted in the store is said, not placed again', function () {
    $db = new PricedDb();
    pricedCall($db, pricedQuote());
    unset($db->orders[100]);
    [$status, $json] = pricedCall($db, pricedQuote());
    assertSame([409, 'order_deleted', 100], [$status, $json['code'] ?? null, $json['order_id'] ?? null], 'refused');
    assertSame([], $db->orders, 'nothing written');
});

check('an edit that changes the buyer\'s email does not hide the order', function () {
    $db = new PricedDb();
    pricedCall($db, pricedQuote());
    $db->orders[100] = ['tracking' => '', 'email' => 'other@example.com'] + $db->orders[100];
    [$status, $json] = pricedCall($db, pricedQuote());
    assertSame([200, 100], [$status, $json['order_id'] ?? null], 'the first order again');
});

check('an order of version 1.8.0, kept with the time it started, is still found after an edit', function () {
    $db = new PricedDb();
    pricedCall($db, pricedQuote());
    $db->ledger['tqo_0123456789abcdef01234567']['date_added'] = 1000000;
    $db->orders[100]['tracking'] = '';
    $db->orders[100]['email'] = strtoupper($db->orders[100]['email']);
    [$status, $json] = pricedCall($db, pricedQuote());
    assertSame([200, 100], [$status, $json['order_id'] ?? null], 'the first order again');
    assertSame(1000002, $db->ledger['tqo_0123456789abcdef01234567']['date_added'], 'and kept with its own time now');
});

check('an id the store has given to somebody else\'s order is never ours', function () {
    $shopper = static fn (int $status, int $made): array => ['tracking' => '', 'order_status_id' => $status, 'date_added' => $made, 'email' => 'shopper@example.com', 'products' => ['theirs']];
    // Another day, and the next minute.
    foreach ([[0, 1005000], [1, 1005000], [0, 1000060], [1, 1000060]] as $theirs) {
        // Ours was placed, and deleted in the store.
        $db = new PricedDb();
        pricedCall($db, pricedQuote());
        $db->orders[100] = $shopper(...$theirs);
        [$code, $json] = pricedCall($db, pricedQuote());
        assertSame([409, 'order_deleted'], [$code, $json['code'] ?? null], 'placed: deleted in the store');
        assertSame([$shopper(...$theirs), 0], [$db->orders[100], $db->edits], 'and theirs is left alone');
        // Ours was started only.
        $db = new PricedDb();
        $db->orders[100] = $shopper(...$theirs);
        $db->ledger = ['tqo_0123456789abcdef01234567' => ['order_id' => 100, 'placed' => 0, 'date_added' => 1000000]];
        [$code, $json] = pricedCall($db, pricedQuote());
        assertSame([201, 101], [$code, $json['order_id'] ?? null], 'started: an order of its own');
        assertSame([$shopper(...$theirs), 0], [$db->orders[100], $db->edits], 'and theirs is left alone');
    }
});

check('an order that stopped before its number was kept is found', function () {
    $db = new PricedDb();
    pricedCall($db, pricedQuote());
    $db->ledger['tqo_0123456789abcdef01234567'] = ['order_id' => 0, 'placed' => 0];
    [$status, $json] = pricedCall($db, pricedQuote());
    assertSame([200, 100], [$status, $json['order_id'] ?? null], 'found by the reference core wrote');
    assertSame(['order_id' => 100, 'placed' => 1, 'date_added' => 1000002], $db->ledger['tqo_0123456789abcdef01234567'], 'and kept now');
});

check('a store without the lock or the table does not offer agreed prices', function () {
    $db = new PricedDb();
    $db->postgres = true;
    [$status, $json] = pricedCall($db, [], 'capabilities', 'feed-token', 'GET');
    assertSame([200, []], [$status, $json['capabilities']], 'PostgreSQL');
});

check('a repeat says when the store has cancelled the order', function () {
    $db = new PricedDb();
    assertSame(false, pricedCall($db, pricedQuote())[1]['cancelled'], 'a new order');
    foreach ([[1, false], [7, true], [16, true], [9, false]] as [$statusId, $cancelled]) {
        $db->orders[100]['order_status_id'] = $statusId;
        assertSame($cancelled, pricedCall($db, pricedQuote())[1]['cancelled'], 'status ' . $statusId);
    }
});

check('the quote\'s addresses make the order ready to ship', function () {
    $db = new PricedDb();
    $to = ['firstName' => 'Dock', 'lastName' => 'Two', 'company' => 'Acme', 'street' => '1 Main St', 'city' => 'Fresno',
        'region' => 'CA', 'postcode' => '93650', 'country' => 'US', 'phone' => '555 0100'];
    pricedCall($db, pricedQuote(['shippingAddress' => $to, 'billingAddress' => ['street' => '9 Rue A', 'city' => 'Lyon', 'country' => 'FR']]));
    $order = $db->orders[100];
    assertSame(
        ['Dock', '1 Main St', 'California', 3624, 'United States', 223, '{firstname} {city}'],
        array_map(static fn ($key) => $order['shipping_' . $key], ['firstname', 'address_1', 'zone', 'zone_id', 'country', 'country_id', 'address_format']),
        'this store\'s own state and country'
    );
    assertSame(['Ana', 'FR', 0], [$order['payment_firstname'], $order['payment_country'], $order['payment_country_id']], 'a country this store does not have');
    assertSame('555 0100', $order['telephone'], 'phone');
    $plain = new PricedDb();
    pricedCall($plain, pricedQuote(['billingAddress' => ['city' => 'Lyon']]));
    assertSame(['', ''], [$plain->orders[100]['payment_city'], $plain->orders[100]['shipping_address_1']], 'nothing invented');
});

check('one product agreed at two prices stays two lines', function () {
    $db = new PricedDb();
    [$status] = pricedCall($db, pricedQuote(['lines' => [
        ['productId' => 40, 'quantity' => 1, 'unitPrice' => '10', 'lineTotal' => '10.00'],
        ['productId' => 40, 'quantity' => 2, 'unitPrice' => '8', 'lineTotal' => '16.00'],
    ], 'discount' => '0', 'shipping' => '0', 'tax' => '0', 'total' => '26.00']));
    assertSame(201, $status, 'status');
    assertSame([10.0, 8.0], array_column($db->orders[100]['products'], 'price'), 'both prices');
    assertSame(['Sub-Total', 'Total'], array_keys(pricedRows($db->orders[100])), 'no empty rows');
});

/** Refused before anything is written, with this code and line. */
function pricedRefused(array $over, string $code, ?int $line, array $config = []): void
{
    $db = new PricedDb();
    [$status, $json] = pricedCall($db, pricedQuote($over), 'priced', 'feed-token', 'POST', $config);
    assertTrue($status >= 400 && $status < 500, 'a 4xx, got ' . $status);
    assertSame([$code, $line], [$json['code'], $json['line']], 'code and line');
    assertSame([], $db->orders, 'nothing written');
}

$pricedLine = ['productId' => 40, 'quantity' => 2, 'unitPrice' => '10.00', 'lineTotal' => '20.00'];
$pricedOnly = static fn (array $second): array => ['lines' => [$pricedLine, $second + $pricedLine],
    'discount' => '0', 'shipping' => '0', 'tax' => '0', 'total' => '40.00'];

check('names the line whose price does not come to its agreed total', fn () => pricedRefused($pricedOnly(['unitPrice' => '10.01']), 'line_total_mismatch', 1));
check('refuses an order that does not add up', fn () => pricedRefused(['total' => '218.45'], 'total_mismatch', null));
check('a line without its required option is placed and named', function () use ($pricedOnly) {
    [$status, $json] = pricedCall(new PricedDb(), pricedQuote($pricedOnly(['productId' => 42])));
    assertSame([201, [1]], [$status, $json['options_missing'] ?? null], json_encode($json));
});

/** An order of product 42 with this choice kept for it, and the store it is placed in. */
function pricedChoice(array $pricedOnlyLine, array $choice, ?PricedDb $db = null): array
{
    $db ??= new PricedDb();
    $db->moreOptions = [
        ['product_id' => 42, 'product_option_id' => 7, 'required' => 0, 'type' => 'checkbox', 'name' => 'Extras'],
        ['product_id' => 42, 'product_option_id' => 8, 'required' => 0, 'type' => 'text', 'name' => 'Engraving'],
        ['product_id' => 42, 'product_option_id' => 9, 'required' => 0, 'type' => 'file', 'name' => 'Logo &amp; art'],
    ];
    $option = (new \Opencart\System\Library\Extension\Tack\ChosenOptions($db))->keep(42, $choice + ['values' => [], 'texts' => [], 'files' => []]);
    $pricedOnlyLine['lines'][1]['option'] = $option;
    [$status, $json] = pricedCall($db, pricedQuote($pricedOnlyLine));

    return [$status, $json, $db, $pricedOnlyLine];
}

check('ticked boxes and a text are on the order as core writes them', function () use ($pricedOnly) {
    [$status, $json, $db] = pricedChoice($pricedOnly(['productId' => 42]), [
        'values' => [5 => ['50'], 7 => ['70', '71']], 'texts' => [8 => 'For "Bea" <b>'],
    ]);
    assertSame([201, [], []], [$status, $json['options_missing'] ?? null, (array) ($json['options_missing_names'] ?? null)], json_encode($json));
    $rows = $db->orders[100]['products'][1]['option'];
    assertSame(['Large', 'Gift box', 'Ribbon', 'For &quot;Bea&quot; &lt;b&gt;'], array_column($rows, 'value'), 'every choice, and no markup for the admin');
    assertSame([50, 70, 71, 0], array_column($rows, 'product_option_value_id'), 'ids');
    assertSame(['select', 'checkbox', 'checkbox', 'text'], array_column($rows, 'type'), 'types');
});

check('a file is named for the seller, also when the request is sent again', function () use ($pricedOnly) {
    [$status, $json, $db, $over] = pricedChoice($pricedOnly(['productId' => 42]), ['values' => [5 => ['50']], 'files' => [9 => 'logo.pdf']]);
    assertSame([201, [1], ['1' => ['Logo & art']]], [$status, $json['options_missing'], $json['options_missing_names']], json_encode($json));
    [$status, $json] = pricedCall($db, pricedQuote($over));
    assertSame([200, true, [1], ['1' => ['Logo & art']]], [$status, $json['replayed'], $json['options_missing'], $json['options_missing_names']], json_encode($json));
    assertSame(1, count($db->orders), 'one order');
});

check('options left out on purpose are no warning, a line that does not say is one', function () use ($pricedOnly) {
    $line = $pricedOnly(['productId' => 42]);
    assertSame([], pricedChoice($line, ['values' => [5 => ['50']]])[1]['options_missing'], 'chosen: size only');
    $names = pricedChoice($line, [])[1]['options_missing_names'];
    assertSame(['1' => ['Size']], $names, 'nothing chosen: the required one');
    foreach (['a line without options' => '', 'a choice that is gone' => '9999999999:77777'] as $label => $option) {
        $db = new PricedDb();
        $line['lines'][1]['option'] = $option;
        $json = pricedCall($db, pricedQuote($line))[1];
        assertSame(['1' => ['Size', 'Color']], $json['options_missing_names'] ?? null, $label);
    }
    // A choice made for another product says nothing about this one.
    $option = (new \Opencart\System\Library\Extension\Tack\ChosenOptions(new PricedDb()))->keep(40, ['values' => [], 'texts' => [], 'files' => []]);
    $line['lines'][1]['option'] = $option;
    assertSame([1], pricedCall(new PricedDb(), pricedQuote($line))[1]['options_missing'], 'another product\'s choice');
});

check('a kept text whose option is gone is refused, like any other option', function () use ($pricedOnly) {
    [$status, $json, $db] = pricedChoice($pricedOnly(['productId' => 42]), ['values' => [5 => ['50']], 'texts' => [88 => 'x']]);
    assertSame([422, 'unknown_option', 1, []], [$status, $json['code'], $json['line'], $db->orders], json_encode($json));
});

check('a variant takes the options of its master product, less the ones it fixes', function () use ($pricedOnly) {
    $db = new PricedDb();
    $db->variantOf41 = '{"variant":{"5":1}}';
    [$status, $json] = pricedCall($db, pricedQuote($pricedOnly(['productId' => 42, 'option' => '6:60'])));
    assertSame([201, []], [$status, $json['options_missing'] ?? null], json_encode($json));
    assertSame(['Red'], array_column($db->orders[100]['products'][1]['option'], 'value'), 'its own choice');
});
check('refuses an option of another product', fn () => pricedRefused($pricedOnly(['option' => '5:50']), 'unknown_option', 1));
check('refuses one option with two values, except a checkbox', function () use ($pricedOnly) {
    pricedRefused($pricedOnly(['productId' => 42, 'option' => '5:50,5:51']), 'option_twice', 1);
    $db = new PricedDb();
    $db->optionType = 'checkbox';
    assertSame(201, pricedCall($db, pricedQuote($pricedOnly(['productId' => 42, 'option' => '5:50,5:51'])))[0], 'a checkbox takes both');
    assertSame(['Large', 'Small'], array_column($db->orders[100]['products'][1]['option'], 'value'), 'both values');
    pricedRefused($pricedOnly(['productId' => 42, 'option' => '5:50,5:50']), 'option_twice', 1);
});
check('refuses a product this store does not sell, or has disabled', function () use ($pricedOnly) {
    pricedRefused($pricedOnly(['productId' => 99]), 'unknown_product', 1);
    pricedRefused($pricedOnly(['productId' => 43]), 'product_disabled', 1);
});
check('refuses half a piece, a float price and a negative one', function () use ($pricedOnly) {
    pricedRefused($pricedOnly(['quantity' => 2.5]), 'invalid_line', 1);
    pricedRefused($pricedOnly(['unitPrice' => 10.1]), 'invalid_line', 1);
    pricedRefused($pricedOnly(['unitPrice' => '-10']), 'invalid_line', 1);
});
check('refuses a currency the store does not have, and a store without an order status', function () {
    pricedRefused(['currency' => 'GBP'], 'unknown_currency', null);
    pricedRefused([], 'no_order_status', null, ['config_order_status_id' => 0]);
});
check('refuses an amount finer than the store shows', fn () => pricedRefused(['currency' => 'JPY'], 'currency_decimals', null));
check('refuses a rate that cannot hold the amount', fn () => pricedRefused(['currency' => 'IDR'], 'currency_rounding', 0));

check('another currency is kept at the store\'s rate and comes back as agreed', function () {
    $db = new PricedDb();
    [$status, $json] = pricedCall($db, pricedQuote(['currency' => 'EUR']));
    assertSame([201, '218.44', 'EUR'], [$status, $json['total'], $json['currency_code']], json_encode($json));
    assertSame(242.7111, $db->orders[100]['total'], 'in the store\'s own currency');
});

check('a currency without decimals is compared without them', function () {
    $db = new PricedDb();
    [$status, $json] = pricedCall($db, pricedQuote(['currency' => 'JPY', 'lines' => [
        ['productId' => 40, 'quantity' => 7, 'unitPrice' => '1428.5714', 'lineTotal' => '10000'],
    ], 'discount' => '0', 'shipping' => '500', 'tax' => '1050', 'total' => '11550']));
    assertSame([201, '11550'], [$status, $json['total'] ?? null], json_encode($json));
});

check('a buyer\'s text cannot put markup in the store\'s admin', function () {
    $db = new PricedDb();
    pricedCall($db, pricedQuote(['note' => 'PO <script>x</script>', 'customer' => ['email' => 'b@example.com', 'firstName' => '<b>Ana', 'lastName' => '']]));
    assertSame('PO &lt;script&gt;x&lt;/script&gt;', $db->orders[100]['comment'], 'comment');
    assertSame('&lt;b&gt;Ana', $db->orders[100]['firstname'], 'name');
    assertSame('Buyer', $db->orders[100]['lastname'], 'a missing name');
});
