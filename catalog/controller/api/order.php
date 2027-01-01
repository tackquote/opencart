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

use Opencart\System\Engine\Controller;
use Opencart\System\Library\Extension\Tack\AgreedOrder;
use Opencart\System\Library\Extension\Tack\ApiGuard;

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
            "SELECT `o`.`order_id`, `o`.`total`, `o`.`currency_code`, `o`.`currency_value`,"
            . " `o`.`date_added`, `o`.`comment`, `os`.`name` AS `order_status`"
            . " FROM `" . DB_PREFIX . "order` `o`"
            . " LEFT JOIN `" . DB_PREFIX . "order_status` `os`"
            . " ON (`os`.`order_status_id` = `o`.`order_status_id` AND `os`.`language_id` = '" . $languageId . "')"
            . " WHERE `o`.`order_status_id` > 0 AND `o`.`store_id` = '" . $storeId . "'"
            . " ORDER BY `o`.`order_id` ASC"
            . " LIMIT " . (int) (($paging['page'] - 1) * $limit) . "," . (int) $limit
        );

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
                // ISO-8601 with offset. The column is a MySQL DATETIME in the
                // server's local zone; handing "2026-01-02 03:04:05" to JS
                // Date() is parsed as local-to-the-reader, which shifts the
                // order date by the difference between the two machines.
                'date_added'    => $this->toIso8601((string) $row['date_added']),
                'comment'       => (string) $row['comment'],
                'products'      => [],
            ];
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
        // normal order list. addHistory() with $notify = false does not email
        // the buyer — TackQuote owns that conversation.
        $statusId = (int) $this->config->get('config_order_status_id');

        if ($statusId > 0) {
            $this->model_checkout_order->addHistory($orderId, $statusId, $comment, false);
        }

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
     * as "not there" and keeps to `order.add`.
     */
    public function capabilities(): void
    {
        if (!$this->authorize()) {
            return;
        }

        ApiGuard::json($this->response, $this->request->server, 200, 'OK', [
            'capabilities' => [AgreedOrder::CAPABILITY],
        ]);
    }

    /**
     * POST …&route=extension/tack/api/order.priced
     *
     * Places the order of an accepted quote at the prices the buyer accepted. JSON body:
     *   { reference, customer: { email, firstName, lastName }, currency, note,
     *     lines: [ { productId, option?, quantity, unitPrice, lineTotal } ],
     *     discount, charges, shipping, tax, total }
     * Amounts are text in the order's currency, prices without tax. `option` names the
     * chosen options as the size and color grid does.
     *
     * Same token as every other route here, and nothing a shopper's browser can reach. The
     * agreed prices are TackQuote's; what is for sale, its options, the currency and the
     * sum are checked against this store, and an order that would not come to the agreed
     * total is refused before anything is written, naming the line.
     *
     * 201 with the order (`options_missing` lists lines whose product needs an option that
     * the quote does not name); 200 with the order already placed for this `reference`, so a
     * request sent twice places one order; else `{ error, code, line }`.
     */
    public function priced(): void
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
        $lock = 'tackquote_' . md5(DB_PREFIX . $order['reference']);
        $got = $this->db->query("SELECT GET_LOCK('" . $this->db->escape($lock) . "', 10) AS `got`");

        if ((int) ($got->row['got'] ?? 0) !== 1) {
            $this->refuse(409, 'Conflict', AgreedOrder::refuse(
                'order_in_progress',
                'This order is being placed already. Try again in a moment.'
            ));

            return;
        }

        try {
            $this->placePriced($order, $currency, $statusId);
        } finally {
            $this->db->query("SELECT RELEASE_LOCK('" . $this->db->escape($lock) . "') AS `released`");
        }
    }

    /**
     * @param array<string, mixed>                                               $order
     * @param array{currency_id: int, code: string, value: float, decimals: int} $currency
     */
    private function placePriced(array $order, array $currency, int $statusId): void
    {
        // `order`.`tracking` holds an affiliate's code on an order that came from one. Ours
        // never does, and core writes the column with the order itself, so there is no moment
        // at which an order exists without its reference.
        $existing = $this->db->query(
            "SELECT `order_id`, `order_status_id` FROM `" . DB_PREFIX . "order`"
            . " WHERE `tracking` = '" . $this->db->escape($order['reference']) . "'"
            . " ORDER BY `order_id` ASC LIMIT 1"
        );

        if ($existing->row) {
            if ((int) $existing->row['order_status_id'] <= 0) {
                $this->refuse(409, 'Conflict', AgreedOrder::refuse(
                    'order_incomplete',
                    'Order ' . (int) $existing->row['order_id'] . ' was started for this quote and not finished.'
                    . ' Delete it under Sales, Orders, Missing Orders, then try again.'
                ));

                return;
            }
            $this->answerPriced(200, 'OK', (int) $existing->row['order_id'], true);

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

        $this->load->model('checkout/order');

        $orderId = (int) $this->model_checkout_order->addOrder($this->buildOrderData(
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
        ));

        if ($orderId <= 0) {
            $this->fail(500, 'Internal Server Error', 'order_not_created', 'OpenCart did not return an order id.');

            return;
        }

        $this->model_checkout_order->addHistory($orderId, $statusId, $order['comment'], false);
        $this->answerPriced(201, 'Created', $orderId, false, array_values($incomplete));
    }

    /**
     * The lines as `addOrder()` takes them, without prices, or what this store cannot sell.
     * Lines are never merged: the same product can be agreed at two prices.
     *
     * A line can name a product whose options a person agreed in words. Its price is right,
     * so it is placed and its index is given back for the seller to finish.
     *
     * @param array<int, array<string, mixed>> $lines
     * @param array<int, int>|null             $incomplete lines without a required option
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
            "SELECT `p`.`product_id`, `p`.`master_id`, `p`.`model`, `p`.`status`, `pd`.`name`"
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

            $own = $options[$productId] ?? [];
            $chosen = [];

            foreach ($line['option'] === '' ? [] : explode(',', $line['option']) as $pair) {
                [$optionId, $valueId] = array_map('intval', explode(':', $pair));

                if (isset($chosen[$optionId]) || !isset($own[$optionId]['values'][$valueId])) {
                    return AgreedOrder::refuse('unknown_option', $n . 'the chosen option is no longer in this store.', $i);
                }
                $chosen[$optionId] = [
                    'product_option_id'       => $optionId,
                    'product_option_value_id' => $valueId,
                    'name'                    => (string) $own[$optionId]['name'],
                    'value'                   => $own[$optionId]['values'][$valueId],
                    'type'                    => (string) $own[$optionId]['type'],
                ];
            }

            foreach ($own as $optionId => $option) {
                if ((int) $option['required'] === 1 && !isset($chosen[$optionId])) {
                    $incomplete[$i] = $i;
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
     * @param array<int, int> $incomplete lines whose product still needs an option chosen
     */
    private function answerPriced(int $status, string $reason, int $orderId, bool $replayed, array $incomplete = []): void
    {
        $query = $this->db->query(
            "SELECT `o`.`total`, `o`.`currency_code`, `o`.`currency_value`, `c`.`decimal_place`,"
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
            'options_missing' => $incomplete,
        ]);
    }

    /** The body as it was sent: OpenCart's own request cleaning is for form fields. */
    protected function rawBody(): string
    {
        return (string) file_get_contents('php://input');
    }

    /** @param array{error: string, message: string, line: int|null} $refusal */
    private function refuse(int $status, string $reason, array $refusal): void
    {
        ApiGuard::json($this->response, $this->request->server, $status, $reason, [
            'error' => $refusal['message'],
            'code'  => $refusal['error'],
            'line'  => $refusal['line'],
        ]);
    }

    /**
     * Every key `Order::addOrder()` reads without an isset() guard is set here,
     * so the insert cannot depend on PHP's undefined-index coercion. Address
     * fields are intentionally blank: TackQuote sends none, and inventing one
     * would produce an order that looks shippable when it is not.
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
            'payment_method'          => [],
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
