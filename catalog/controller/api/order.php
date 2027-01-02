<?php
/**
 * TackQuote for OpenCart — order history feed + quote-to-order create.
 *
 * Routes:
 *   GET  index.php?route=extension/tack/api/order.list&page=1&limit=50
 *   POST index.php?route=extension/tack/api/order.add      product and quantity, store prices
 *   GET  index.php?route=extension/tack/api/order.capabilities
 *   POST index.php?route=extension/tack/api/order.priced   an accepted quote at its agreed prices
 *
 * Store side of the contract in
 * `apps/api/src/modules/integrations/opencart/opencart.service.ts`
 * (`syncOrdersInbound()` and `createOrder()`). See api/product.php for the
 * verified route-resolution rules and the vendor-doc citations; the same apply
 * here (`order.list` => class Order, method `list`).
 *
 * DB access follows core's own idiom — `(int)` casts for integers,
 * `$this->db->escape()` for strings — because that is the only authority there
 * is: OpenCart's Coding Standard page contains no SQL guidance whatsoever
 * (<https://docs.opencart.com/developer-guide/coding-standard>, read in full)
 * and `$this->db` exposes no prepared-statement API. Order WRITES go through
 * core's `checkout/order` model, which escapes every field itself.
 */

namespace Opencart\Catalog\Controller\Extension\Tack\Api;

use Opencart\System\Engine\Action;
use Opencart\System\Engine\Controller;
use Opencart\System\Library\Extension\Tack\AgreedOrder;
use Opencart\System\Library\Extension\Tack\ApiGuard;
use Opencart\System\Library\Extension\Tack\ChosenOptions;
use Opencart\System\Library\Extension\Tack\GuardedAction;
use Opencart\System\Library\Extension\Tack\OrderLedger;
use Opencart\System\Library\Extension\Tack\QuoteOnly;
use Opencart\System\Library\Extension\Tack\Words;

class Order extends Controller
{
    /**
     * GET …&route=extension/tack/api/order.list&page=&limit=
     *
     * Response (exactly what OpenCartService.syncOrdersInbound reads):
     *   { "orders": [ { order_id, order_status, total, currency_code,
     *                   date_added, comment,
     *                   products: [ { product_id, name, model, quantity, price } ] } ],
     *     "total": n, "page": n, "limit": n }
     *
     * Ordered by `order_id` ASC. Ascending is deliberate: TackQuote walks pages
     * until one yields no order id it has not already seen, and with DESC every
     * order placed mid-walk would shift the window and hide a row. Appends
     * cannot disturb an ascending walk.
     */
    public function list(): void
    {
        if (!$this->authorize()) {
            return;
        }

        $paging = ApiGuard::paging($this->request->get, ApiGuard::DEFAULT_ORDER_LIMIT);
        $limit = $paging['limit'] > 0 ? $paging['limit'] : ApiGuard::DEFAULT_ORDER_LIMIT;

        $storeId = (int) $this->config->get('config_store_id');
        $languageId = (int) $this->config->get('config_language_id');

        // `order_status_id` = 0 is OpenCart's "missing order" state: a cart that
        // reached the confirm step and was never paid for. Those are not orders
        // and must not be imported as revenue — OpenCart's own admin order list
        // hides them behind a separate "Missing Orders" filter.
        $where = " FROM `" . DB_PREFIX . "order` `o`"
            . " WHERE `o`.`order_status_id` > 0 AND `o`.`store_id` = '" . $storeId . "'";

        $totalQuery = $this->db->query("SELECT COUNT(*) AS `total`" . $where);
        $total = (int) ($totalQuery->row['total'] ?? 0);

        $query = $this->db->query(
            "SELECT `o`.`order_id`, `o`.`total`, `o`.`currency_code`, `o`.`currency_value`, `o`.`order_status_id`,"
            . " `o`.`date_added`, `o`.`comment`, `os`.`name` AS `order_status`"
            . " FROM `" . DB_PREFIX . "order` `o`"
            . " LEFT JOIN `" . DB_PREFIX . "order_status` `os`"
            . " ON (`os`.`order_status_id` = `o`.`order_status_id` AND `os`.`language_id` = '" . $languageId . "')"
            . " WHERE `o`.`order_status_id` > 0 AND `o`.`store_id` = '" . $storeId . "'"
            . " ORDER BY `o`.`order_id` ASC"
            . " LIMIT " . (int) (($paging['page'] - 1) * $limit) . "," . (int) $limit
        );

        $paidStatuses = $this->paidStatuses();
        $orders = [];
        $orderIds = [];
        $rates = [];

        foreach ($query->rows as $row) {
            $orderId = (int) $row['order_id'];
            $orderIds[] = $orderId;

            // OpenCart stores `total` in the STORE's default currency and
            // `currency_value` as the rate into the currency the buyer actually
            // paid in; its own admin formats with
            // $this->currency->format($total, $currency_code, $currency_value),
            // which multiplies. Reporting the raw total next to `currency_code`
            // would label a EUR order with a USD amount.
            $rate = (float) $row['currency_value'];
            if ($rate <= 0) {
                $rate = 1.0;
            }
            $rates[$orderId] = $rate;

            $orders[$orderId] = [
                'order_id'      => $orderId,
                'order_status'  => (string) ($row['order_status'] ?? ''),
                'total'         => number_format((float) $row['total'] * $rate, 4, '.', ''),
                'currency_code' => (string) $row['currency_code'],
                // The rate as stored. Without a usable one the amounts above are still in the
                // store's own currency (1.0 is used), and TackQuote has to be able to see that.
                'base_currency'  => (string) $this->config->get('config_currency'),
                'currency_value' => isset($row['currency_value']) ? (string) $row['currency_value'] : null,
                // ISO-8601 with offset. The column is a MySQL DATETIME in the
                // server's local zone; handing "2026-01-02 03:04:05" to JS
                // Date() is parsed as local-to-the-reader, which shifts the
                // order date by the difference between the two machines.
                'date_added'    => $this->toIso8601((string) $row['date_added']),
                'comment'       => (string) $row['comment'],
                'products'      => [],
            ];
            // Left out while the seller has chosen no status: TackQuote then goes by the name.
            if ($paidStatuses) {
                $orders[$orderId]['paid'] = in_array((int) $row['order_status_id'], $paidStatuses, true);
            }
        }

        if ($orderIds) {
            // One query for the page's line items rather than N. Every id is an
            // (int) cast taken from the rows just read, so the IN list carries
            // no request-supplied string.
            $productQuery = $this->db->query(
                "SELECT `order_id`, `product_id`, `name`, `model`, `quantity`, `price`"
                . " FROM `" . DB_PREFIX . "order_product`"
                . " WHERE `order_id` IN (" . implode(',', array_map('intval', $orderIds)) . ")"
                . " ORDER BY `order_product_id` ASC"
            );

            foreach ($productQuery->rows as $row) {
                $orderId = (int) $row['order_id'];

                if (!isset($orders[$orderId])) {
                    continue;
                }

                $rate = $rates[$orderId] ?? 1.0;

                $orders[$orderId]['products'][] = [
                    'product_id' => (int) $row['product_id'],
                    'name'       => (string) $row['name'],
                    'model'      => (string) $row['model'],
                    'quantity'   => (int) $row['quantity'],
                    'price'      => number_format((float) $row['price'] * $rate, 4, '.', ''),
                ];
            }
        }

        ApiGuard::json($this->response, $this->request->server, 200, 'OK', [
            'orders' => array_values($orders),
            'total'  => $total,
            'page'   => $paging['page'],
            'limit'  => $limit,
        ]);
    }

    /**
     * The statuses the seller chose as "paid" that the store still has; none when nothing is chosen.
     *
     * @return int[]
     */
    private function paidStatuses(): array
    {
        $chosen = QuoteOnly::normaliseGroups($this->config->get('module_tackquotes_paid_statuses'));
        if (!$chosen) {
            return [];
        }
        $query = $this->db->query("SELECT DISTINCT `order_status_id` FROM `" . DB_PREFIX . "order_status`"
            . " WHERE `order_status_id` IN (" . implode(',', $chosen) . ")");

        return array_map('intval', array_column($query->rows, 'order_status_id'));
    }

    /**
     * POST …&route=extension/tack/api/order.add
     *
     * Body (application/x-www-form-urlencoded, exactly what
     * OpenCartService.createOrder sends):
     *   firstname, lastname, email, comment, currency_code,
     *   products[i][product_id], products[i][quantity]
     *
     * The order is written through OpenCart's OWN `checkout/order` model
     * (addOrder + addHistory), not by hand-rolled INSERTs: that model escapes
     * every field itself, writes order_product/order_total consistently, and
     * addHistory() is what performs stock subtraction and status history the
     * way the rest of OpenCart expects.
     *   https://github.com/opencart/opencart/blob/4.0.2.3/upload/catalog/model/checkout/order.php
     *
     * Prices here are ALWAYS the store's own product rows; the request carries none and
     * none would be honoured. Kept as it is for a TackQuote that does not know
     * `order.priced`, which places an accepted quote at its agreed prices.
     */
    public function add(): void
    {
        $this->quietly(
            fn () => $this->placeAtStorePrices(),
            'If it is under Sales, Orders, Missing Orders, delete it before you try again.'
        );
    }

    private function placeAtStorePrices(): void
    {
        if (!$this->authorize()) {
            return;
        }

        if (($this->request->server['REQUEST_METHOD'] ?? '') !== 'POST') {
            $this->fail(405, 'Method Not Allowed', 'method_not_allowed', 'order.add requires POST.');

            return;
        }

        $email = trim((string) ($this->request->post['email'] ?? ''));

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->fail(400, 'Bad Request', 'invalid_email', 'A valid buyer email is required.');

            return;
        }

        $posted = $this->request->post['products'] ?? [];

        if (!is_array($posted) || !$posted) {
            $this->fail(400, 'Bad Request', 'no_products', 'At least one product is required.');

            return;
        }

        $lines = [];

        foreach ($posted as $line) {
            if (!is_array($line)) {
                continue;
            }

            $productId = (int) ($line['product_id'] ?? 0);
            $quantity = (int) ($line['quantity'] ?? 0);

            if ($productId <= 0 || $quantity <= 0) {
                $this->fail(
                    400,
                    'Bad Request',
                    'invalid_line',
                    'Every line needs a positive product_id and quantity.'
                );

                return;
            }

            // Merge duplicate lines rather than writing the same product twice.
            $lines[$productId] = ($lines[$productId] ?? 0) + $quantity;
        }

        if (!$lines) {
            $this->fail(400, 'Bad Request', 'no_products', 'At least one product is required.');

            return;
        }

        $storeId = (int) $this->config->get('config_store_id');
        $languageId = (int) $this->config->get('config_language_id');

        $productQuery = $this->db->query(
            "SELECT `p`.`product_id`, `p`.`model`, `p`.`price`, `p`.`status`, `pd`.`name`"
            . " FROM `" . DB_PREFIX . "product_to_store` `p2s`"
            . " LEFT JOIN `" . DB_PREFIX . "product` `p` ON (`p`.`product_id` = `p2s`.`product_id`)"
            . " LEFT JOIN `" . DB_PREFIX . "product_description` `pd`"
            . " ON (`pd`.`product_id` = `p`.`product_id` AND `pd`.`language_id` = '" . $languageId . "')"
            . " WHERE `p2s`.`store_id` = '" . $storeId . "'"
            . " AND `p`.`product_id` IN (" . implode(',', array_map('intval', array_keys($lines))) . ")"
        );

        $catalog = [];

        foreach ($productQuery->rows as $row) {
            $catalog[(int) $row['product_id']] = $row;
        }

        $missing = array_values(array_diff(array_keys($lines), array_keys($catalog)));

        if ($missing) {
            // Refuse the whole order rather than placing a partial one. A
            // silently short order is the defect that made the nopCommerce
            // connector under-ship for every tenant (see W9-4).
            $this->fail(
                400,
                'Bad Request',
                'unknown_product',
                'Not sold in this store: product id(s) ' . implode(', ', $missing) . '.'
            );

            return;
        }

        $disabled = [];

        foreach ($catalog as $productId => $row) {
            if ((int) $row['status'] !== 1) {
                $disabled[] = $productId;
            }
        }

        if ($disabled) {
            $this->fail(
                409,
                'Conflict',
                'product_disabled',
                'Disabled in this store: product id(s) ' . implode(', ', $disabled) . '.'
            );

            return;
        }

        $currency = $this->resolveCurrency((string) ($this->request->post['currency_code'] ?? ''));

        if ($currency === null) {
            $this->fail(
                400,
                'Bad Request',
                'unknown_currency',
                'Currency "' . (string) ($this->request->post['currency_code'] ?? '') . '" is not enabled in this store.'
            );

            return;
        }

        $products = [];
        $subTotal = 0.0;

        foreach ($lines as $productId => $quantity) {
            $row = $catalog[$productId];
            $price = (float) $row['price'];
            $lineTotal = $price * $quantity;
            $subTotal += $lineTotal;

            $products[] = [
                'product_id'   => $productId,
                'master_id'    => 0,
                'name'         => (string) ($row['name'] ?? ('Product ' . $productId)),
                'model'        => (string) $row['model'],
                'quantity'     => $quantity,
                'price'        => $price,
                'total'        => $lineTotal,
                // No tax: this endpoint has no shipping/payment address to
                // resolve a tax zone from, so OpenCart's tax rules cannot be
                // applied honestly. TackQuote is the system of record for tax
                // on a quote. Recorded here rather than guessed.
                'tax'          => 0,
                'reward'       => 0,
                'option'       => [],
                'subscription' => [],
            ];
        }

        // As OpenCart's Request cleaned it (`&lt;` for `<`): the admin prints an order's
        // comment as it is stored, and this one can hold what a buyer typed.
        $comment = (string) ($this->request->post['comment'] ?? '');

        $order = $this->buildOrderData($email, $this->buyerName(), $comment, $currency, $products, $subTotal, [
            self::totalRow('sub_total', 'Sub-Total', $subTotal, 1),
            self::totalRow('total', 'Total', $subTotal, 9),
        ]);

        $this->load->model('checkout/order');

        $orderId = (int) $this->model_checkout_order->addOrder($order);

        if ($orderId <= 0) {
            $this->fail(500, 'Internal Server Error', 'order_not_created', 'OpenCart did not return an order id.');

            return;
        }

        // Move the order out of the "missing order" state (0) into the store's
        // configured default order status, so it appears in the merchant's
        // normal order list. OpenCart DOES email the buyer its order confirmation
        // here, whatever $notify says: its `mail/order` handler sends one on every
        // move from status 0 to a real one (catalog/controller/mail/order.php
        // `index()`, 4.0.2.3 and 4.1.0.4). $notify = false only keeps out the
        // separate status-change email.
        $statusId = (int) $this->config->get('config_order_status_id');
        $warnings = $statusId > 0 ? $this->confirm($orderId, $statusId, $comment) : [];

        $statusQuery = $this->db->query(
            "SELECT `name` FROM `" . DB_PREFIX . "order_status`"
            . " WHERE `order_status_id` = '" . $statusId . "' AND `language_id` = '" . $languageId . "'"
        );

        $rate = (float) $currency['value'] > 0 ? (float) $currency['value'] : 1.0;

        ApiGuard::json($this->response, $this->request->server, 201, 'Created', [
            'order_id'      => $orderId,
            'order_status'  => (string) ($statusQuery->row['name'] ?? ''),
            'total'         => number_format($subTotal * $rate, 4, '.', ''),
            'currency_code' => $currency['code'],
            'date_added'    => date('c'),
            'warnings'      => $warnings,
            'comment'       => html_entity_decode($comment, ENT_COMPAT, 'UTF-8'),
            'products'      => array_map(static function (array $product) use ($rate): array {
                return [
                    'product_id' => $product['product_id'],
                    'name'       => $product['name'],
                    'model'      => $product['model'],
                    'quantity'   => $product['quantity'],
                    'price'      => number_format((float) $product['price'] * $rate, 4, '.', ''),
                ];
            }, $products),
        ]);
    }

    /**
     * GET …&route=extension/tack/api/order.capabilities
     *
     * What this extension can do for TackQuote: `{ "capabilities": ["priced_orders"] }`.
     * An older extension has no such route and OpenCart answers 404, which TackQuote reads
     * as "not there" and keeps to `order.add`. The list is empty on a store that cannot hold
     * the lock and the table an order is placed once with (`OrderLedger::usable()`).
     */
    public function capabilities(): void
    {
        if (!$this->authorize()) {
            return;
        }

        ApiGuard::json($this->response, $this->request->server, 200, 'OK', [
            'capabilities' => (new OrderLedger($this->db))->capabilities(),
        ]);
    }

    /**
     * POST …&route=extension/tack/api/order.priced
     *
     * Places the order of an accepted quote at the prices the buyer accepted. JSON body:
     *   { reference, customer: { email, firstName, lastName }, currency, note,
     *     lines: [ { productId, option?, quantity, unitPrice, lineTotal } ],
     *     discount, charges, shipping, tax, total, billingAddress?, shippingAddress? }
     * Amounts are text in the order's currency, prices without tax. `option` names the
     * chosen options as the size and color grid does, or the choice this store keeps for the
     * line (ChosenOptions).
     *
     * Same token as every other route here, and nothing a shopper's browser can reach. The
     * agreed prices are TackQuote's; what is for sale, its options, the currency and the
     * sum are checked against this store, and an order that would not come to the agreed
     * total is refused before anything is written, naming the line.
     *
     * 201 with the order (`options_missing` lists lines that are not complete: a required
     * option or a file is not on the order, or the quote does not say what was chosen;
     * `options_missing_names` names them, by line); 200 with the order already placed for this `reference`, so a
     * request sent twice places one order (`cancelled` when the store has cancelled it since).
     * An order that was started and not finished is finished under its own number. `warnings` has
     * `confirmation_email_not_sent` when the order is placed and the store's email failed, and
     * `store_handler_failed` when something else that acts on new orders did;
     * else `{ error, code, line }`.
     */
    public function priced(): void
    {
        $this->quietly(fn () => $this->placeAgreed(), 'Sending it again finishes the same order.');
    }

    private function placeAgreed(): void
    {
        if (!$this->authorize()) {
            return;
        }

        if (($this->request->server['REQUEST_METHOD'] ?? '') !== 'POST') {
            $this->fail(405, 'Method Not Allowed', 'method_not_allowed', 'order.priced requires POST.');

            return;
        }

        $order = AgreedOrder::read(json_decode($this->rawBody(), true));

        if (isset($order['error'])) {
            $this->refuse(400, 'Bad Request', $order);

            return;
        }

        $currency = $this->resolveCurrency($order['currency']);

        if ($currency === null) {
            $this->refuse(422, 'Unprocessable Entity', AgreedOrder::refuse(
                'unknown_currency',
                'Currency ' . $order['currency'] . ' is not enabled in this store.'
            ));

            return;
        }

        // Without a status OpenCart files the order under "Missing orders".
        $statusId = (int) $this->config->get('config_order_status_id');

        if ($statusId <= 0) {
            $this->refuse(409, 'Conflict', AgreedOrder::refuse(
                'no_order_status',
                'Choose an order status for new orders under System, Settings, Option.'
            ));

            return;
        }

        // Two requests for one quote can arrive together (a retry while the first still
        // runs), so looking for the order and placing it happen under one lock.
        $ledger = new OrderLedger($this->db);
        $ledger->ensure();
        $lock = 'tackquote_' . md5(DB_PREFIX . $order['reference']);

        if (!$ledger->lock($lock, 10)) {
            $this->refuse(409, 'Conflict', AgreedOrder::refuse(
                'order_in_progress',
                'This order is being placed already. Try again in a moment.'
            ));

            return;
        }

        try {
            $this->placePriced($ledger, $order, $currency, $statusId);
        } finally {
            $ledger->unlock($lock);
        }
    }

    /**
     * @param array<string, mixed>                                               $order
     * @param array{currency_id: int, code: string, value: float, decimals: int} $currency
     */
    private function placePriced(OrderLedger $ledger, array $order, array $currency, int $statusId): void
    {
        $existing = $ledger->find($order['reference'], $order['email']);

        if ($existing !== null && $existing['status'] === null && $existing['placed']) {
            $this->refuse(409, 'Conflict', AgreedOrder::refuse(
                'order_deleted',
                'Order ' . $existing['order_id'] . ' was placed for this quote and has been deleted in this store.'
            ), $existing['order_id']);

            return;
        }
        // Started and never finished: written again below, under its own number. One that is
        // gone was cleared away in the store, and a new one is placed.
        $halfId = $existing !== null && !$existing['placed'] && $existing['status'] !== null && $existing['status'] <= 0
            ? $existing['order_id']
            : 0;
        if ($existing !== null && $existing['status'] !== null && $halfId === 0) {
            $ledger->keep($order['reference'], $existing['order_id'], true);
            // The first answer may never have arrived, and with it what the seller has to finish.
            $this->agreedProducts($order['lines'], $incomplete);
            $this->answerPriced(200, 'OK', $existing['order_id'], true, $incomplete);

            return;
        }

        $products = $this->agreedProducts($order['lines'], $incomplete);

        if (isset($products['error'])) {
            $this->refuse(422, 'Unprocessable Entity', $products);

            return;
        }

        $money = AgreedOrder::inStoreCurrency($order, $currency['value'], $currency['decimals']);

        if (isset($money['error'])) {
            $this->refuse(422, 'Unprocessable Entity', $money);

            return;
        }

        foreach ($money['lines'] as $i => $line) {
            $products[$i] += ['price' => $line['price'], 'total' => $line['total']];
        }

        $totals = [self::totalRow('sub_total', 'Sub-Total', $money['sub_total'], 1)];

        // `handling` for the two amounts OpenCart has no row of its own for: its model only
        // adds to a cart, where `coupon` and `credit` also write to the customer's account
        // when the order is confirmed.
        if ($money['discount'] > 0) {
            $totals[] = self::totalRow('handling', 'Quote discount', -$money['discount'], 2);
        }
        if ($money['charges'] > 0) {
            $totals[] = self::totalRow('handling', 'Other charges', $money['charges'], 3);
        }
        if ($money['shipping'] > 0) {
            $totals[] = self::totalRow('shipping', 'Shipping', $money['shipping'], 4);
        }
        if ($money['tax'] > 0) {
            $totals[] = self::totalRow('tax', 'Tax', $money['tax'], 5);
        }
        $totals[] = self::totalRow('total', 'Total', $money['total'], 9);

        $addresses = $this->orderAddresses($order);

        $this->load->model('checkout/order');
        $data = $addresses + $this->buildOrderData(
            $order['email'],
            [
                'firstname' => $order['firstname'] !== '' ? $order['firstname'] : 'Guest',
                'lastname'  => $order['lastname'] !== '' ? $order['lastname'] : 'Buyer',
            ],
            $order['comment'],
            $currency,
            $products,
            $money['total'],
            $totals,
            $order['reference']
        );

        if ($halfId > 0) {
            // Its lines and amounts may be missing too. Core's own edit writes them all again and
            // keeps the number (4.0.2.3 and 4.1.0.4 catalog/model/checkout/order.php).
            $orderId = $halfId;
            $this->model_checkout_order->editOrder($orderId, $data);
        } else {
            $ledger->start($order['reference']);
            $orderId = (int) $this->model_checkout_order->addOrder($data);
        }

        if ($orderId <= 0) {
            $this->fail(500, 'Internal Server Error', 'order_not_created', 'OpenCart did not return an order id.');

            return;
        }

        $ledger->keep($order['reference'], $orderId, false);
        // OpenCart emails the buyer its order confirmation here (see add()).
        $warnings = $this->confirm($orderId, $statusId, $order['comment']);
        $ledger->keep($order['reference'], $orderId, true);
        $this->answerPriced(201, 'Created', $orderId, false, $incomplete, $warnings);
    }

    /**
     * The lines as `addOrder()` takes them, without prices, or what this store cannot sell.
     * Lines are never merged: the same product can be agreed at two prices.
     *
     * A line can name a product whose options a person agreed in words, or a file. Its price is
     * right, so it is placed and what is missing is given back for the seller to finish.
     *
     * @param array<int, array<string, mixed>>   $lines
     * @param array<int, array<int, string>>|null $incomplete line => the options not on the order
     *
     * @return array<int|string, mixed>
     */
    private function agreedProducts(array $lines, ?array &$incomplete): array
    {
        $incomplete = [];
        $languageId = (int) $this->config->get('config_language_id');
        $ids = implode(',', array_unique(array_map('intval', array_column($lines, 'productId'))));

        $catalog = [];
        $query = $this->db->query(
            "SELECT `p`.`product_id`, `p`.`master_id`, `p`.`override`, `p`.`model`, `p`.`status`, `pd`.`name`"
            . " FROM `" . DB_PREFIX . "product_to_store` `p2s`"
            . " INNER JOIN `" . DB_PREFIX . "product` `p` ON (`p`.`product_id` = `p2s`.`product_id`)"
            . " LEFT JOIN `" . DB_PREFIX . "product_description` `pd`"
            . " ON (`pd`.`product_id` = `p`.`product_id` AND `pd`.`language_id` = '" . $languageId . "')"
            . " WHERE `p2s`.`store_id` = '" . (int) $this->config->get('config_store_id') . "'"
            . " AND `p`.`product_id` IN (" . $ids . ")"
        );

        foreach ($query->rows as $row) {
            $catalog[(int) $row['product_id']] = $row;
        }

        // A variant has the options of its master product, less the ones it fixes.
        $owners = [];
        foreach ($catalog as $id => $row) {
            $owners[$id] = (int) $row['master_id'] ?: $id;
        }
        $ids = implode(',', array_unique($owners + [0]));

        $options = [];
        $query = $this->db->query(
            "SELECT `po`.`product_id`, `po`.`product_option_id`, `po`.`required`, `o`.`type`, `od`.`name`"
            . " FROM `" . DB_PREFIX . "product_option` `po`"
            . " INNER JOIN `" . DB_PREFIX . "option` `o` ON (`o`.`option_id` = `po`.`option_id`)"
            . " LEFT JOIN `" . DB_PREFIX . "option_description` `od`"
            . " ON (`od`.`option_id` = `o`.`option_id` AND `od`.`language_id` = '" . $languageId . "')"
            . " WHERE `po`.`product_id` IN (" . $ids . ")"
        );

        foreach ($query->rows as $row) {
            $options[(int) $row['product_id']][(int) $row['product_option_id']] = $row + ['values' => []];
        }

        $query = $this->db->query(
            "SELECT `pov`.`product_id`, `pov`.`product_option_id`, `pov`.`product_option_value_id`, `ovd`.`name`"
            . " FROM `" . DB_PREFIX . "product_option_value` `pov`"
            . " LEFT JOIN `" . DB_PREFIX . "option_value_description` `ovd`"
            . " ON (`ovd`.`option_value_id` = `pov`.`option_value_id` AND `ovd`.`language_id` = '" . $languageId . "')"
            . " WHERE `pov`.`product_id` IN (" . $ids . ")"
        );

        foreach ($query->rows as $row) {
            $optionId = (int) $row['product_option_id'];
            if (isset($options[(int) $row['product_id']][$optionId])) {
                $options[(int) $row['product_id']][$optionId]['values'][(int) $row['product_option_value_id']]
                    = (string) $row['name'];
            }
        }

        $products = [];
        $choices = new ChosenOptions($this->db);

        foreach ($lines as $i => $line) {
            $productId = $line['productId'];
            $row = $catalog[$productId] ?? null;
            $n = 'Line ' . ($i + 1) . ': ';

            if ($row === null) {
                return AgreedOrder::refuse('unknown_product', $n . 'product ' . $productId . ' is not sold in this store.', $i);
            }
            if ((int) $row['status'] !== 1) {
                return AgreedOrder::refuse('product_disabled', $n . 'product ' . $productId . ' is disabled in this store.', $i);
            }

            $override = json_decode((string) ($row['override'] ?? ''), true);
            $own = array_diff_key($options[$owners[$productId]] ?? [], (array) ($override['variant'] ?? []));
            $chosen = [];
            $answered = [];
            $pairs = [];
            $kept = ['texts' => [], 'files' => []];
            $said = $line['option'] !== '';

            if (ChosenOptions::isKept($line['option'])) {
                $found = $choices->find($line['option'], $productId);
                $said = $found !== null;
                $kept = $found ?? $kept;
                foreach ($kept['values'] ?? [] as $optionId => $valueIds) {
                    foreach ($valueIds as $valueId) {
                        $pairs[] = [(int) $optionId, (int) $valueId];
                    }
                }
            } elseif ($said) {
                foreach (explode(',', $line['option']) as $pair) {
                    $pairs[] = array_map('intval', explode(':', $pair));
                }
            }

            foreach ($pairs as [$optionId, $valueId]) {

                if (!isset($own[$optionId]['values'][$valueId])) {
                    return AgreedOrder::refuse('unknown_option', $n . 'the chosen option is no longer in this store.', $i);
                }
                // Only a checkbox takes two values, and core keeps one row for each
                // (system/library/cart/cart.php `getProducts()`).
                if (isset($chosen[$optionId . ':' . $valueId])
                    || (isset($answered[$optionId]) && $own[$optionId]['type'] !== 'checkbox')) {
                    return AgreedOrder::refuse('option_twice', $n . 'one option has two values.', $i);
                }
                $answered[$optionId] = true;
                $chosen[$optionId . ':' . $valueId] = [
                    'product_option_id'       => $optionId,
                    'product_option_value_id' => $valueId,
                    'name'                    => (string) $own[$optionId]['name'],
                    'value'                   => $own[$optionId]['values'][$valueId],
                    'type'                    => (string) $own[$optionId]['type'],
                ];
            }

            foreach ($kept['texts'] as $optionId => $text) {
                $type = (string) ($own[$optionId]['type'] ?? '');

                if (in_array($type, ['', 'select', 'radio', 'checkbox', 'file'], true)) {
                    return AgreedOrder::refuse('unknown_option', $n . 'the chosen option is no longer in this store.', $i);
                }
                $answered[$optionId] = true;
                $chosen[$optionId . ':'] = [
                    'product_option_id'       => (int) $optionId,
                    'product_option_value_id' => 0,
                    'name'                    => (string) $own[$optionId]['name'],
                    // As core's Request::clean() hands it to the cart: the admin prints it as it is.
                    'value'                   => htmlspecialchars((string) $text, ENT_COMPAT, 'UTF-8'),
                    'type'                    => $type,
                ];
            }

            foreach ($own as $optionId => $option) {
                // Of a file the quote has the name only, and a line that does not say what was
                // chosen may lack an option that is not required too.
                if (!isset($answered[$optionId])
                    && (!$said || isset($kept['files'][$optionId]) || (int) $option['required'] === 1)) {
                    $incomplete[$i][] = html_entity_decode((string) $option['name'], ENT_QUOTES, 'UTF-8');
                }
            }

            $products[] = [
                'product_id'   => $productId,
                // Core takes the stock off the master product too when a variant is sold.
                'master_id'    => (int) $row['master_id'],
                'name'         => (string) ($row['name'] ?? ('Product ' . $productId)),
                'model'        => (string) $row['model'],
                'quantity'     => $line['quantity'],
                'tax'          => 0,
                'reward'       => 0,
                'option'       => array_values($chosen),
                'subscription' => [],
            ];
        }

        return $products;
    }

    /**
     * The order as this store now holds it, read back, so the total is the store's own.
     *
     * @param array<int, array<int, string>> $incomplete line => the options not on the order
     * @param array<int, string>             $warnings   confirm()
     */
    private function answerPriced(
        int $status,
        string $reason,
        int $orderId,
        bool $replayed,
        array $incomplete = [],
        array $warnings = []
    ): void {
        $query = $this->db->query(
            "SELECT `o`.`total`, `o`.`order_status_id`, `o`.`currency_code`, `o`.`currency_value`, `c`.`decimal_place`,"
            . " `os`.`name` AS `order_status`"
            . " FROM `" . DB_PREFIX . "order` `o`"
            . " LEFT JOIN `" . DB_PREFIX . "currency` `c` ON (`c`.`code` = `o`.`currency_code`)"
            . " LEFT JOIN `" . DB_PREFIX . "order_status` `os`"
            . " ON (`os`.`order_status_id` = `o`.`order_status_id`"
            . " AND `os`.`language_id` = '" . (int) $this->config->get('config_language_id') . "')"
            . " WHERE `o`.`order_id` = '" . $orderId . "'"
        );
        $row = $query->row;
        $rate = (float) ($row['currency_value'] ?? 0) > 0 ? (float) $row['currency_value'] : 1.0;
        $decimals = max(0, min(4, (int) ($row['decimal_place'] ?? 2)));

        ApiGuard::json($this->response, $this->request->server, $status, $reason, [
            'order_id'        => $orderId,
            'order_status'    => (string) ($row['order_status'] ?? ''),
            'total'           => number_format((float) ($row['total'] ?? 0) * $rate, $decimals, '.', ''),
            'currency_code'   => (string) ($row['currency_code'] ?? ''),
            'replayed'        => $replayed,
            'options_missing' => array_keys($incomplete),
            'options_missing_names' => (object) $incomplete,
            'cancelled'       => $this->isCancelled((int) ($row['order_status_id'] ?? 0)),
            'warnings'        => $warnings,
        ]);
    }

    /**
     * Whether the store has called an order off. OpenCart has no such mark: a store names
     * its own statuses. So: never one the store counts as processing or complete, and of the
     * others the void status of its settings, or one named as OpenCart's own install names
     * these (upload/install: Canceled, Denied, Failed, Refunded, Chargeback, Expired, Voided).
     */
    private function isCancelled(int $statusId): bool
    {
        $live = array_merge(
            (array) $this->config->get('config_processing_status'),
            (array) $this->config->get('config_complete_status')
        );
        if ($statusId <= 0 || in_array($statusId, array_map('intval', $live), true)) {
            return false;
        }
        if ($statusId === (int) $this->config->get('config_void_status_id')) {
            return true;
        }
        $query = $this->db->query(
            "SELECT `name` FROM `" . DB_PREFIX . "order_status` WHERE `order_status_id` = '" . $statusId . "'"
        );
        foreach ($query->rows as $row) {
            if (preg_match('/^(?:cancell?ed|denied|failed|refunded|chargeback|expired|void(?:ed)?)$/i', trim((string) $row['name'])) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The quote's addresses as `addOrder()` takes them, over the blank ones of
     * buildOrderData(). Country and state are this store's own rows when it has them; what
     * it does not have is kept as the text TackQuote sent. An address the quote does not
     * have stays blank: an invented one would look ready to ship.
     *
     * @param array<string, mixed> $order what AgreedOrder::read() gave
     *
     * @return array<string, mixed>
     */
    private function orderAddresses(array $order): array
    {
        $out = [];
        foreach (['payment' => 'billing', 'shipping' => 'shipping_to'] as $prefix => $key) {
            $address = $order[$key];
            if ($address === null) {
                continue;
            }
            $country = $this->countryOf($address['country']);
            $zone = $country ? $this->zoneOf((int) $country['country_id'], $address['region']) : [];
            $out += [
                $prefix . '_firstname'      => $address['firstname'] !== '' ? $address['firstname'] : ($order['firstname'] ?: 'Guest'),
                $prefix . '_lastname'       => $address['lastname'] !== '' ? $address['lastname'] : ($order['lastname'] ?: 'Buyer'),
                $prefix . '_company'        => $address['company'],
                $prefix . '_address_1'      => $address['street'],
                $prefix . '_address_2'      => $address['street2'],
                $prefix . '_city'           => $address['city'],
                $prefix . '_postcode'       => $address['postcode'],
                $prefix . '_country'        => $country ? (string) $country['name'] : $address['country'],
                $prefix . '_country_id'     => $country ? (int) $country['country_id'] : 0,
                $prefix . '_zone'           => $zone ? (string) $zone['name'] : $address['region'],
                $prefix . '_zone_id'        => $zone ? (int) $zone['zone_id'] : 0,
                $prefix . '_address_format' => $country ? $this->addressFormatOf($country) : '',
            ];
            if ($address['phone'] !== '') {
                $out += ['telephone' => $address['phone']];
            }
        }

        return $out;
    }

    /** @return array<string, mixed> this store's row for an ISO code, or [] */
    private function countryOf(string $iso2): array
    {
        $this->load->model('localisation/country');
        // The list, not getCountryByIsoCode2(): that one answers rows in 4.0.2.3 and a row in 4.1.
        foreach ($this->model_localisation_country->getCountries() as $row) {
            if (strtoupper((string) $row['iso_code_2']) === $iso2) {
                return $row;
            }
        }

        return [];
    }

    /** @return array<string, mixed> the state by its code or its name, or [] */
    private function zoneOf(int $countryId, string $region): array
    {
        if ($region === '') {
            return [];
        }
        $this->load->model('localisation/zone');
        $zones = $this->model_localisation_zone->getZonesByCountryId($countryId);
        foreach (['code', 'name'] as $key) {
            foreach ($zones as $row) {
                if (strcasecmp((string) $row[$key], $region) === 0) {
                    return $row;
                }
            }
        }

        return [];
    }

    /** @param array<string, mixed> $country */
    private function addressFormatOf(array $country): string
    {
        // 4.0.2.3 joins the text to the country; 4.1 keeps only its id there.
        if (isset($country['address_format'])) {
            return (string) $country['address_format'];
        }
        $query = $this->db->query(
            "SELECT `address_format` FROM `" . DB_PREFIX . "address_format`"
            . " WHERE `address_format_id` = '" . (int) ($country['address_format_id'] ?? 0) . "'"
        );

        return (string) ($query->row['address_format'] ?? '');
    }

    /** The body as it was sent: OpenCart's own request cleaning is for form fields. */
    protected function rawBody(): string
    {
        return (string) file_get_contents('php://input');
    }

    /** @param array{error: string, message: string, line: int|null} $refusal */
    private function refuse(int $status, string $reason, array $refusal, ?int $orderId = null): void
    {
        ApiGuard::json($this->response, $this->request->server, $status, $reason, [
            'error' => $refusal['message'],
            'code'  => $refusal['error'],
            'line'  => $refusal['line'],
        ] + ($orderId === null ? [] : ['order_id' => $orderId]));
    }

    /**
     * Every key `Order::addOrder()` reads without an isset() guard is set here,
     * so the insert cannot depend on PHP's undefined-index coercion. Address
     * fields are blank here: `order.priced` lays the quote's own over them
     * (orderAddresses()), and inventing one would produce an order that looks
     * shippable when it is not.
     *
     * 4.1.0.3 also reads `subscription_id` and `language_code`, and hands the second to
     * `escape(string)`, which stops on a missing key (catalog/model/checkout/order.php).
     *
     * @param array{firstname: string, lastname: string}          $name
     * @param array{currency_id: int, code: string, value: float} $currency
     * @param array<int, array<string, mixed>>                    $products
     * @param array<int, array<string, mixed>>                    $totals
     *
     * @return array<string, mixed>
     */
    private function buildOrderData(
        string $email,
        array $name,
        string $comment,
        array $currency,
        array $products,
        float $total,
        array $totals,
        string $reference = ''
    ): array {
        $server = $this->request->server;

        return [
            'subscription_id'         => 0,
            'invoice_prefix'          => (string) $this->config->get('config_invoice_prefix'),
            'store_id'                => (int) $this->config->get('config_store_id'),
            'store_name'              => (string) $this->config->get('config_name'),
            'store_url'               => (string) ($this->config->get('config_url') ?: (defined('HTTP_SERVER') ? HTTP_SERVER : '')),
            'customer_id'             => $this->resolveCustomerId($email),
            'customer_group_id'       => (int) $this->config->get('config_customer_group_id'),
            'firstname'               => $name['firstname'],
            'lastname'                => $name['lastname'],
            'email'                   => $email,
            'telephone'               => '',
            'custom_field'            => [],
            'payment_address_id'      => 0,
            'payment_firstname'       => $name['firstname'],
            'payment_lastname'        => $name['lastname'],
            'payment_company'         => '',
            'payment_address_1'       => '',
            'payment_address_2'       => '',
            'payment_city'            => '',
            'payment_postcode'        => '',
            'payment_country'         => '',
            'payment_country_id'      => 0,
            'payment_zone'            => '',
            'payment_zone_id'         => 0,
            'payment_address_format'  => '',
            'payment_custom_field'    => [],
            // Core's email, order pages and invoice print the name. No payment extension has
            // this code, so none is asked about the order.
            'payment_method'          => [
                'name' => Words::own($this->registry, 'extension/tack/module/tackquotes', 'text_order_payment') ?: 'TackQuote',
                'code' => 'tackquote.agreed',
            ],
            'shipping_address_id'     => 0,
            'shipping_firstname'      => $name['firstname'],
            'shipping_lastname'       => $name['lastname'],
            'shipping_company'        => '',
            'shipping_address_1'      => '',
            'shipping_address_2'      => '',
            'shipping_city'           => '',
            'shipping_postcode'       => '',
            'shipping_country'        => '',
            'shipping_country_id'     => 0,
            'shipping_zone'           => '',
            'shipping_zone_id'        => 0,
            'shipping_address_format' => '',
            'shipping_custom_field'   => [],
            'shipping_method'         => [],
            'comment'                 => $comment,
            // Store default currency, matching how OpenCart stores every total.
            'total'                   => $total,
            'affiliate_id'            => 0,
            'commission'              => 0,
            'marketing_id'            => 0,
            'tracking'                => $reference,
            'language_id'             => (int) $this->config->get('config_language_id'),
            'language_code'           => (string) ($this->config->get('config_language') ?: 'en-gb'),
            'currency_id'             => $currency['currency_id'],
            'currency_code'           => $currency['code'],
            'currency_value'          => $currency['value'],
            'ip'                      => (string) ($server['REMOTE_ADDR'] ?? ''),
            'forwarded_ip'            => (string) ($server['HTTP_X_FORWARDED_FOR'] ?? ''),
            'user_agent'              => (string) ($server['HTTP_USER_AGENT'] ?? ''),
            'accept_language'         => (string) ($server['HTTP_ACCEPT_LANGUAGE'] ?? ''),
            'products'                => $products,
            'vouchers'                => [],
            'totals'                  => $totals,
        ];
    }

    /**
     * One row of `order_total`. Only codes OpenCart ships itself: `addHistory()` loads the
     * model `extension/<extension>/total/<code>` for every row and stops when it is missing.
     *
     * @return array<string, mixed>
     */
    private static function totalRow(string $code, string $title, float $value, int $sortOrder): array
    {
        return [
            'extension'  => 'opencart',
            'code'       => $code,
            'title'      => $title,
            'value'      => $value,
            'sort_order' => $sortOrder,
        ];
    }

    /**
     * Give the order its first status, which sends OpenCart's order email (see add()), with
     * our words about the payment instead of core's (event/quote.php `orderMail()`).
     *
     * The order gets its status whatever the store's event handlers do, the email first of all.
     *
     * @return array<int, string> `confirmation_email_not_sent` when that email failed,
     *                            `store_handler_failed` when another handler did (the log names it)
     */
    private function confirm(int $orderId, int $statusId, string $comment): array
    {
        $warnings = [];
        $failed = function (string $handler, \Throwable $e) use ($orderId, &$warnings): void {
            $this->log->write('TackQuote: ' . $handler . ' failed for order ' . $orderId . ': ' . $e->getMessage());
            $warning = GuardedAction::isOrderEmail($handler) ? 'confirmation_email_not_sent' : 'store_handler_failed';
            if (!in_array($warning, $warnings, true)) {
                $warnings[] = $warning;
            }
        };
        $this->load->model('setting/event');
        foreach ($this->model_setting_event->getEvents() as $event) {
            if (strpos((string) $event['trigger'], 'catalog/') === 0 && GuardedAction::isForOrder(substr($event['trigger'], 8))) {
                $this->event->unregister(substr($event['trigger'], 8), (string) $event['action']);
                $this->event->register(substr($event['trigger'], 8), new GuardedAction((string) $event['action'], $failed), (int) $event['sort_order']);
            }
        }
        foreach (['order_add', 'order_invoice'] as $view) {
            $this->event->register('view/mail/' . $view . '/before', new Action('extension/tack/event/quote.orderMail'));
        }
        $this->model_checkout_order->addHistory($orderId, $statusId, $comment, false);

        return $warnings;
    }

    /**
     * Place an order and answer in JSON, whatever happens. OpenCart prints an error with the
     * server's paths, and a PHP warning in the middle of the answer, with HTTP 200.
     *
     * @param callable(): void $place
     * @param string           $next  what to do when it stopped
     */
    private function quietly(callable $place, string $next): void
    {
        $level = ob_get_level();
        ob_start();
        try {
            $place();
        } catch (\Throwable $e) {
            $this->log->write('TackQuote: an order was not finished: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            $this->fail(
                500,
                'Internal Server Error',
                'order_not_finished',
                'OpenCart could not finish this order. The reason is in its error log. ' . $next
            );
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }

    /** @return array{firstname: string, lastname: string} */
    private function buyerName(): array
    {
        $first = trim((string) ($this->request->post['firstname'] ?? ''));
        $last = trim((string) ($this->request->post['lastname'] ?? ''));

        return [
            'firstname' => $first !== '' ? $first : 'Guest',
            'lastname'  => $last !== '' ? $last : 'Buyer',
        ];
    }

    /**
     * Attach the order to an existing customer account when the email matches
     * one exactly, so it shows up in that customer's order history. No account
     * is created: silently registering customers from a background sync is a
     * side effect a merchant did not ask for. 0 = guest order, which is a
     * first-class state in OpenCart.
     */
    private function resolveCustomerId(string $email): int
    {
        $query = $this->db->query(
            "SELECT `customer_id` FROM `" . DB_PREFIX . "customer`"
            . " WHERE LOWER(`email`) = '" . $this->db->escape(strtolower($email)) . "'"
            . " AND `store_id` = '" . (int) $this->config->get('config_store_id') . "'"
            . " LIMIT 1"
        );

        return (int) ($query->row['customer_id'] ?? 0);
    }

    /**
     * Resolve the requested currency against the store's own enabled
     * currencies. An unknown or disabled code is refused rather than defaulted:
     * booking a EUR quote as USD at rate 1.0 misstates the order value.
     *
     * @return array{currency_id: int, code: string, value: float, decimals: int}|null
     */
    private function resolveCurrency(string $code): ?array
    {
        $code = strtoupper(trim($code));

        if ($code === '') {
            $code = strtoupper((string) $this->config->get('config_currency'));
        }

        if ($code === '') {
            return null;
        }

        $query = $this->db->query(
            "SELECT `currency_id`, `code`, `value`, `decimal_place` FROM `" . DB_PREFIX . "currency`"
            . " WHERE `code` = '" . $this->db->escape($code) . "' AND `status` = '1' LIMIT 1"
        );

        if (!$query->row) {
            return null;
        }

        return [
            'currency_id' => (int) $query->row['currency_id'],
            'code'        => (string) $query->row['code'],
            'value'       => (float) $query->row['value'],
            'decimals'    => (int) ($query->row['decimal_place'] ?? 2),
        ];
    }

    /** MySQL DATETIME -> ISO-8601 with the server's offset; '' when unparseable. */
    private function toIso8601(string $dateTime): string
    {
        if ($dateTime === '' || strpos($dateTime, '0000-00-00') === 0) {
            return '';
        }

        $timestamp = strtotime($dateTime);

        return $timestamp !== false ? date('c', $timestamp) : '';
    }

    private function authorize(): bool
    {
        $check = ApiGuard::check(
            $this->request->server,
            (string) $this->config->get('module_tackquotes_connector_token')
        );

        if ($check['ok']) {
            return true;
        }

        $this->fail($check['status'], $check['reason'], $check['code'], $check['error']);

        return false;
    }

    private function fail(int $status, string $reason, string $code, string $message): void
    {
        ApiGuard::json($this->response, $this->request->server, $status, $reason, [
            'error' => $message,
            'code'  => $code,
        ]);
    }
}
