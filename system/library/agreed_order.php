<?php
/**
 * The money of an order TackQuote places for an accepted quote
 * (`extension/tack/api/order.priced`).
 *
 * The request states every line's agreed unit price and line total, and the quote's own
 * discount, charges, shipping, tax and total. This class reads it, adds it up again and
 * says what is wrong, naming the line. Nothing here writes, and no amount comes from a
 * browser: the route answers only the store's own TackQuote token (api_guard.php).
 *
 * All amounts are worked out in whole minor units of the order's currency, as the STORE
 * shows that currency (`currency.decimal_place`), so a currency without decimals is
 * compared without decimals. OpenCart keeps an order in the store's default currency,
 * DECIMAL(15,4), beside the rate into the buyer's currency, and shows
 * `round(amount * rate, decimal_place)` (system/library/cart/currency.php `format()` in
 * 4.0.2.3 and 4.1.0.3). An amount that would not come back as agreed is refused.
 *
 * Prices are without tax, which is how OpenCart keeps them too (`order_product.price`,
 * with the tax beside it and as its own row in `order_total`), so a store that SHOWS
 * prices with tax is no special case. The quote's tax is one amount and goes in one row.
 */

namespace Opencart\System\Library\Extension\Tack;

class AgreedOrder
{
    /** What `order.capabilities` lists when this route is here. */
    public const CAPABILITY = 'priced_orders';

    public const MAX_LINES = 250;
    public const MAX_QUANTITY = 1000000;

    /** TackQuote's own reference for one order of one quote. Never shown to a shopper. */
    private const REFERENCE = '/^tqo_[0-9a-f]{24}$/D';
    private const AMOUNT = '/^\d{1,11}(?:\.\d{1,4})?$/D';
    /** `<product_option_id>:<product_option_value_id>`, comma joined, as the option grid names one. */
    private const OPTION = '/^[1-9]\d{0,9}:[1-9]\d{0,9}(?:,[1-9]\d{0,9}:[1-9]\d{0,9}){0,9}$/D';

    /** An address's parts and the size of their columns (`order`.`payment_*`, 4.0.2.3 and 4.1.0.4). */
    private const ADDRESS = [
        'firstName' => 32, 'lastName' => 32, 'company' => 60, 'street' => 128, 'street2' => 128,
        'city' => 128, 'region' => 128, 'postcode' => 10, 'country' => 2, 'phone' => 32,
    ];

    /** The quote's own amounts, in the order they are added up. */
    private const AMOUNTS = ['discount', 'charges', 'shipping', 'tax', 'total'];

    /**
     * The request as this class uses it, or what is wrong with it.
     *
     * @param mixed $data the decoded JSON body
     *
     * @return array<string, mixed> `['error' => code, 'message' => …, 'line' => n|null]` when refused
     */
    public static function read($data): array
    {
        if (!is_array($data)) {
            return self::refuse('invalid_body', 'The body must be a JSON object.');
        }
        $reference = $data['reference'] ?? null;
        if (!is_string($reference) || preg_match(self::REFERENCE, $reference) !== 1) {
            return self::refuse('invalid_reference', 'The order reference is missing or not valid.');
        }
        $customer = is_array($data['customer'] ?? null) ? $data['customer'] : [];
        $email = self::text($customer['email'] ?? '', 96);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return self::refuse('invalid_email', 'A valid buyer email is required.');
        }
        $currency = self::text($data['currency'] ?? '', 3);
        if (preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            return self::refuse('unknown_currency', 'The order currency is missing.');
        }
        $order = [
            'reference' => $reference,
            'email' => $email,
            'firstname' => self::text($customer['firstName'] ?? '', 32),
            'lastname' => self::text($customer['lastName'] ?? '', 32),
            'currency' => $currency,
            'comment' => self::text($data['note'] ?? '', 1000),
            'billing' => self::address($data['billingAddress'] ?? null),
            'shipping_to' => self::address($data['shippingAddress'] ?? null),
            'lines' => [],
        ];
        foreach (self::AMOUNTS as $key) {
            $order[$key] = self::amount($data[$key] ?? null);
            if ($order[$key] === null) {
                return self::refuse('invalid_amount', 'The ' . $key . ' is not an amount.');
            }
        }

        $lines = $data['lines'] ?? null;
        if (!is_array($lines) || !$lines || count($lines) > self::MAX_LINES) {
            return self::refuse('invalid_lines', 'An order needs 1 to ' . self::MAX_LINES . ' lines.');
        }
        foreach (array_values($lines) as $i => $line) {
            $line = is_array($line) ? $line : [];
            $productId = $line['productId'] ?? null;
            $quantity = $line['quantity'] ?? null;
            $option = $line['option'] ?? '';
            $unitPrice = self::amount($line['unitPrice'] ?? null);
            $lineTotal = self::amount($line['lineTotal'] ?? null);
            // `order_product.quantity` is INT: 2.5 would be stored as 2.
            if (!is_int($productId) || $productId < 1
                || !is_int($quantity) || $quantity < 1 || $quantity > self::MAX_QUANTITY
                || !is_string($option) || ($option !== '' && preg_match(self::OPTION, $option) !== 1)
                || $unitPrice === null || $lineTotal === null) {
                return self::refuse('invalid_line', 'Line ' . ($i + 1) . ' is not complete.', $i);
            }
            $order['lines'][] = [
                'productId' => $productId,
                'quantity' => $quantity,
                'option' => $option,
                'unitPrice' => $unitPrice,
                'lineTotal' => $lineTotal,
            ];
        }

        return $order;
    }

    /**
     * Add the order up again in the store's own currency, or say which line or amount does
     * not come out as agreed.
     *
     * @param array<string, mixed> $order    what read() gave
     * @param float                $rate     `currency.value`
     * @param int                  $decimals `currency.decimal_place`
     *
     * @return array<string, mixed> refused as in read(); else `lines` (`price`, `total`),
     *                              `sub_total`, `discount`, `charges`, `shipping`, `tax`
     *                              and `total` in the store's currency, and `agreed_total`
     */
    public static function inStoreCurrency(array $order, float $rate, int $decimals): array
    {
        $decimals = max(0, min(4, $decimals));
        $rate = $rate > 0 ? $rate : 1.0;
        $minor = [];
        foreach (self::AMOUNTS as $key) {
            $minor[$key] = self::minor($order[$key], $decimals);
            if ($minor[$key] === null) {
                return self::decimalsRefusal($order['currency'], $decimals, null);
            }
        }

        $out = ['lines' => []];
        $sum = 0;
        foreach ($order['lines'] as $i => $line) {
            $lineTotal = self::minor($line['lineTotal'], $decimals);
            if ($lineTotal === null) {
                return self::decimalsRefusal($order['currency'], $decimals, $i);
            }
            if (self::times($line['unitPrice'], $line['quantity'], $decimals) !== $lineTotal) {
                return self::refuse(
                    'line_total_mismatch',
                    'Line ' . ($i + 1) . ': the unit price times the quantity is not the agreed line total.',
                    $i
                );
            }
            $total = self::toStore($lineTotal, $rate, $decimals);
            if ($total === null) {
                return self::rateRefusal($order['currency'], $i);
            }
            $sum += $lineTotal;
            $out['lines'][] = [
                'price' => round((float) $line['unitPrice'] / $rate, 4),
                'total' => $total,
            ];
        }

        // The whole order, not only its lines: a total the rows do not come to is a wrong order.
        if ($sum - $minor['discount'] + $minor['charges'] + $minor['shipping'] + $minor['tax'] !== $minor['total']) {
            return self::refuse(
                'total_mismatch',
                'The lines, discount, charges, shipping and tax do not add up to the agreed total.'
            );
        }
        foreach ($minor + ['sub_total' => $sum] as $key => $amount) {
            $out[$key] = self::toStore($amount, $rate, $decimals);
            if ($out[$key] === null) {
                return self::rateRefusal($order['currency'], null);
            }
        }
        $out['agreed_total'] = number_format($minor['total'] / (10 ** $decimals), $decimals, '.', '');

        return $out;
    }

    /** @return array{error: string, message: string, line: int|null} */
    public static function refuse(string $code, string $message, ?int $line = null): array
    {
        return ['error' => $code, 'message' => $message, 'line' => $line];
    }

    /**
     * An address of the quote, each part cut to its `order` column, or null without a street
     * and a country. Nothing is filled in for a part the quote does not have.
     *
     * @return array<string, string>|null
     */
    private static function address($data): ?array
    {
        if (!is_array($data)) {
            return null;
        }
        $address = [];
        foreach (self::ADDRESS as $key => $max) {
            $address[strtolower($key)] = self::text($data[$key] ?? '', $max);
        }
        $address['country'] = strtoupper($address['country']);

        return $address['street'] === '' || preg_match('/^[A-Z]{2}$/D', $address['country']) !== 1 ? null : $address;
    }

    /** A plain amount as its own text, or null. A float is not taken: it has no exact text. */
    private static function amount($value): ?string
    {
        if (is_int($value) && $value >= 0) {
            $value = (string) $value;
        }

        return is_string($value) && preg_match(self::AMOUNT, $value) === 1 ? $value : null;
    }

    /** Whole minor units, or null when the amount is finer than the store's currency. */
    private static function minor(string $amount, int $decimals): ?int
    {
        $tenThousandths = self::tenThousandths($amount);
        $unit = 10 ** (4 - $decimals);

        return $tenThousandths % $unit === 0 ? intdiv($tenThousandths, $unit) : null;
    }

    private static function tenThousandths(string $amount): int
    {
        $parts = explode('.', $amount);

        return (int) $parts[0] * 10000 + (int) str_pad($parts[1] ?? '', 4, '0');
    }

    /** Price times quantity in minor units, half up, without floating point; null when too large. */
    private static function times(string $unitPrice, int $quantity, int $decimals): ?int
    {
        // PHP turns an integer product that does not fit into a float.
        $exact = self::tenThousandths($unitPrice) * $quantity;
        $unit = 10 ** (4 - $decimals);

        return is_int($exact) ? intdiv($exact + intdiv($unit, 2), $unit) : null;
    }

    /** The amount as OpenCart keeps it, or null when it would not be shown as agreed. */
    private static function toStore(int $minor, float $rate, int $decimals): ?float
    {
        $kept = round($minor / (10 ** $decimals) / $rate, 4);
        $shown = (int) round(round($kept * $rate, $decimals) * (10 ** $decimals));

        return $shown === $minor ? $kept : null;
    }

    /**
     * Cleaned as OpenCart cleans every form field (system/library/request.php `clean()`):
     * the admin prints a name or a comment as it is stored, so a `<` must never get there.
     * At most $max characters once cleaned, the size of the column.
     */
    private static function text($value, int $max): string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';
        $chars = preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $out = '';
        $length = 0;
        foreach ($chars as $char) {
            $clean = htmlspecialchars($char, ENT_COMPAT, 'UTF-8');
            $length += strlen($clean) > strlen($char) ? strlen($clean) : 1;
            if ($length > $max) {
                break;
            }
            $out .= $clean;
        }

        return $out;
    }

    /** @return array{error: string, message: string, line: int|null} */
    private static function decimalsRefusal(string $currency, int $decimals, ?int $line): array
    {
        return self::refuse(
            'currency_decimals',
            'This store shows ' . $currency . ' with ' . $decimals . ' decimals, and an agreed amount has more.',
            $line
        );
    }

    /** @return array{error: string, message: string, line: int|null} */
    private static function rateRefusal(string $currency, ?int $line): array
    {
        return self::refuse(
            'currency_rounding',
            'The store\'s exchange rate for ' . $currency . ' cannot hold this amount exactly.',
            $line
        );
    }
}
