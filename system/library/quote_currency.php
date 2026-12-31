<?php
/**
 * The one currency of a quote request, and the store's prices in it.
 *
 * OpenCart keeps every price in the store's default currency and shows it multiplied by the
 * shopper's currency's value (system/library/cart/currency.php format(), the same in 4.0.0.0,
 * 4.0.2.3 and 4.1.0.4). A quote request names one currency, so the code and the converted
 * prices come from here together. A currency the store does not have is not guessed: the
 * prices then stay in the default currency and the request says so.
 */

namespace Opencart\System\Library\Extension\Tack;

final class QuoteCurrency
{
    private string $code = '';

    private float $rate = 1.0;

    /** @param \Opencart\System\Engine\Registry $registry */
    public function __construct($registry)
    {
        $default = (string) $registry->get('config')->get('config_currency');
        foreach ([(string) ($registry->get('session')->data['currency'] ?? ''), $default] as $code) {
            $rate = (float) $registry->get('currency')->getValue($code);
            if ($rate > 0 && preg_match('/^[A-Z]{3}$/iD', $code)) {
                $this->code = strtoupper($code);
                $this->rate = $rate;

                return;
            }
        }
        $this->code = preg_match('/^[A-Z]{3}$/iD', $default) ? strtoupper($default) : '';
    }

    /** ISO 4217, or '' when the store has none: TackQuote then uses the seller's own. */
    public function code(): string
    {
        return $this->code;
    }

    /** One of the store's own prices, in this currency. */
    public function price(float $price): float
    {
        return round($price * $this->rate, 4);
    }

    /**
     * Is a price here the store's own number? TackQuote writes the price of a line that names
     * its product (`externalProductId`) over the synced product, so a line in another
     * currency must not name it.
     */
    public function isStorePrice(): bool
    {
        return $this->rate === 1.0;
    }
}
