<?php
/**
 * The size and color grid on the product page: a quantity for each combination of options,
 * then all of them into the cart, or onto the quote list, at once.
 *
 * Who answers what. OpenCart answers everything about money: its cart charges its own
 * prices, so the grid shows those and TackQuote is never asked for one (no buyer email is
 * sent, and without it the route returns no price). TackQuote
 * (`POST /storefront-pricing/option-grid`) says how the combinations lie in a grid and the
 * seller's smallest quantity, step and largest.
 *
 * The rules below follow the source of OpenCart 4.0.2.3 and 4.1.0.4: system/library/cart/
 * cart.php (price, discount, stock, minimum), catalog/controller/checkout/cart.php add()
 * and catalog/model/catalog/product.php. A quantity discount always counts every option of
 * the product together; that is the cart's own query. UNVERIFIED: 4.1.0.0 to 4.1.0.3 were
 * not read; the discount rule is told apart by the table's own columns, not by version.
 *
 * `catalog/view/javascript/tack/shared/option-grid.js` is a byte for byte copy of the grid
 * TackQuote's other storefronts use (tests/option-grid-test.php pins its hash);
 * `option-grid.js` beside that folder hands it this store's data. Nothing is asked until the
 * shopper is about to see the grid, and if anything is missing the page stays as it was.
 */

namespace Opencart\System\Library\Extension\Tack;

class OptionGrid
{
    public const CAPABILITY = 'option_grid';

    /** Listed instead of CAPABILITY when only the API key is in the way: it lacks `storefront:read`. */
    public const CAPABILITY_NEEDS_KEY = 'option_grid_needs_key';

    /** A quote line may name its product and options (`storeIds()`). */
    public const CAPABILITY_STORE_IDS = 'store_line_ids';
    public const PATH = '/storefront-pricing/option-grid';

    /** The route's own bounds. */
    public const MIN_VARIANTS = 2;
    public const MAX_VARIANTS = 500;
    public const MAX_OPTIONS = 10;
    public const MAX_LINES = 100;
    public const MAX_QUANTITY = 100000;

    /**
     * Any visitor can open the grid, so TackQuote is asked about the PRODUCT, never about what
     * a shopper types. A product changed here is asked
     * about again at once; a rule changed in TackQuote shows within TTL_LAYOUT.
     */
    private const TTL_SUPPORTED = 3600;
    private const TTL_LAYOUT = 1800;
    /** Seconds until asking again: after "no grid route here", and after no answer. */
    private const TTL_UNSUPPORTED = 1800;
    private const TTL_FAILED = 300;
    /** Layouts the whole store may ask for, whoever causes it, in so many seconds. */
    private const ASKS = 60;
    private const ASKS_SECONDS = 300;
    /** Seconds an old answer stays at hand for when TackQuote cannot be asked. */
    private const TTL_OLD = 2592000;

    /** `<product_option_id>:<product_option_value_id>`, comma joined, by option id. */
    private const ID = '/^[1-9]\d{0,9}:[1-9]\d{0,9}(?:,[1-9]\d{0,9}:[1-9]\d{0,9}){0,9}$/D';

    /** @var \Opencart\System\Engine\Registry */
    private $registry;

    private ApiClient $client;

    /** Quote-only mode for this visitor: the cart is refused, so the grid only quotes. */
    private bool $quoteOnly;

    /** Are the words loaded? */
    private bool $worded = false;

    /** @var array<int, array<string, mixed>> what priceRows() read, by product */
    private array $priceRows = [];

    public function __construct($registry, ApiClient $client, bool $quoteOnly = false)
    {
        $this->registry = $registry;
        $this->client = $client;
        $this->quoteOnly = $quoteOnly;
    }

    /** The seller's switch. Off until the seller turns it on. */
    public static function isEnabled($config): bool
    {
        return (bool) (int) $config->get('module_tackquotes_option_grid');
    }

    /**
     * Does this TackQuote have the grid route? Its ping says so. Asked once an hour,
     * and every half hour while it is not there. No answer at all changes nothing: a grid
     * that was there stays.
     */
    public function isSupported(): bool
    {
        return $this->support()['supported'];
    }

    /**
     * Is the API key all that is missing? True only when TackQuote says so, never for no
     * answer. For the settings page; the storefront shows no grid then.
     */
    public function needsKey(): bool
    {
        return $this->support()['needs_key'];
    }

    /** @param array<int, string>|null $capabilities what TackQuote's ping lists */
    public static function lacksPermission(?array $capabilities): bool
    {
        return in_array(self::CAPABILITY_NEEDS_KEY, $capabilities ?? [], true)
            && !in_array(self::CAPABILITY, $capabilities ?? [], true);
    }

    /**
     * The product and chosen options as this store's own ids, for the order of the quote.
     * Only when TackQuote lists the capability: an older one refuses a field it does not
     * know, and the quote request with it.
     *
     * Select and radio choices are named themselves; any other choice, and none, is kept here
     * and named by its row (ChosenOptions).
     *
     * @param array<string, mixed> $combination choose()
     *
     * @return array<string, string>
     */
    public function storeIds(int $productId, array $combination): array
    {
        if (!$this->support()['store_ids']) {
            return [];
        }
        $option = '';
        if (self::isId($combination['id'])) {
            $option = $combination['id'];
        } elseif ($combination['choice'] !== null) {
            $option = (new ChosenOptions($this->registry->get('db')))->keep($productId, $combination['choice']);
        }

        return ['storeProductId' => (string) $productId] + ($option !== '' ? ['storeOption' => $option] : []);
    }

    /**
     * Send a quote request. A TackQuote that no longer takes the store ids (an older release put
     * back within the hour support() is kept) answers 400 for the whole request and names them:
     * nothing was created, so it is sent once more without them, and they stay out until the next
     * ping. A 400 about anything else is the shopper's to fix, and changes nothing here.
     *
     * @param array<string, mixed> $payload
     *
     * @return array|string as ApiClient::createQuoteRequest()
     */
    public function sendQuote(ApiClient $client, array $payload)
    {
        $result = $client->createQuoteRequest($payload);
        $known = array_map(
            static fn (array $line): array => array_diff_key($line, ['storeProductId' => 1, 'storeOption' => 1]),
            $payload['lineItems']
        );
        if (!is_string($result) || ($client->lastFailure['status'] ?? 0) !== 400 || $known === $payload['lineItems']
            || preg_match('/\bstore(?:ProductId|Option)\b/', $result) !== 1) {
            return $result;
        }
        $cache = $this->registry->get('cache');
        $key = 'tackquotes.gridsupport.' . $this->account();
        $kept = is_object($cache) ? $cache->get($key) : null;
        if (is_array($kept)) {
            $cache->set($key, ['store_ids' => false] + $kept, self::TTL_OLD);
        }

        return $client->createQuoteRequest(array_replace($payload, ['lineItems' => $known]));
    }

    /** @return array{supported: bool, needs_key: bool, store_ids: bool} */
    private function support(): array
    {
        $cache = $this->registry->get('cache');
        $key = 'tackquotes.gridsupport.' . $this->account();
        $kept = is_object($cache) ? $cache->get($key) : null;
        // `store_ids` is not in what 1.7.1 kept: ask again, not an hour after the update.
        if (is_array($kept) && isset($kept['supported'], $kept['store_ids']) && (int) ($kept['until'] ?? 0) > time()) {
            return ['supported' => (bool) $kept['supported'], 'needs_key' => (bool) ($kept['needs_key'] ?? false),
                'store_ids' => (bool) $kept['store_ids']];
        }
        $capabilities = $this->client->capabilities();
        $supported = is_array($capabilities)
            ? in_array(self::CAPABILITY, $capabilities, true)
            : (bool) ($kept['supported'] ?? false);
        $support = ['supported' => $supported, 'needs_key' => self::lacksPermission($capabilities),
            'store_ids' => is_array($capabilities)
                ? in_array(self::CAPABILITY_STORE_IDS, $capabilities, true)
                : (bool) ($kept['store_ids'] ?? false)];
        if (is_object($cache)) {
            $cache->set($key, $support + [
                'until' => time() + (is_array($capabilities) && $supported ? self::TTL_SUPPORTED : self::TTL_UNSUPPORTED),
            ], self::TTL_OLD);
        }

        return $support;
    }

    /**
     * The product, when it may have a grid. getProduct() applies the store's own visibility.
     *
     * A variant of a master product keeps the theme's form (core writes the master's id and
     * fixed options into the cart for it), and so does a product sold by subscription,
     * where the shopper must also choose a plan and the plan sets the price.
     *
     * @return array<string, mixed>|null
     */
    public function product(int $productId): ?array
    {
        $product = $productId > 0 ? $this->model('catalog/product')->getProduct($productId) : [];
        if (!$product || !empty($product['master_id'])
            || $this->model('catalog/product')->getSubscriptions($productId)) {
            return null;
        }

        return $product;
    }

    /** Can this product's options be one grid? Read from the store only. */
    public function fits(array $product): bool
    {
        return $this->optionsOf($product) !== null;
    }

    // ── The questions ───────────────────────────────────────────────────────

    /**
     * Everything the script needs to draw the grid, or null for no grid.
     *
     * @return array<string, mixed>|null
     */
    public function describe(array $product): ?array
    {
        $options = $this->optionsOf($product);
        if ($options === null) {
            return null;
        }
        $answer = $this->layout((int) $product['product_id'], $options);
        if (empty($answer['grid']['cells']) || !is_array($answer['grid']['cells'])) {
            return null;
        }

        $grid = $answer['grid'];
        $shown = $this->pricesShown();
        foreach ($grid['cells'] as $i => $cell) {
            $id = (string) ($cell['id'] ?? '');
            if (!isset($options['combinations'][$id])) {
                return null;
            }
            $combination = $options['combinations'][$id];
            // TackQuote is not asked for a price; should one ever come, it is not this store's.
            unset($cell['unitPrice'], $cell['accountPrice']);
            if ($shown) {
                $cell['unitPrice'] = $this->shownPrice($product, $combination, 1);
            }
            $grid['cells'][$i] = array_merge($cell, $this->stockShown($product, $combination));
        }
        unset($grid['breaks']);
        if ($shown && $this->hasQuantityDiscounts($product)) {
            $grid['breaks'] = 'together';
        }
        $grid['currency'] = $this->currencyCode();
        $images = $this->imagesOf($grid, $options['combinations']);
        if ($images) {
            $grid['images'] = $images;
        }

        return [
            'status' => 'ok',
            'grid' => $grid,
            'name' => self::plain($product['name'] ?? '', 500),
            'model' => self::plain($product['model'] ?? '', 128),
            'prices' => $shown ? 'store' : null,
            'noPrice' => $this->isSignedIn() || $this->visitorPrices() ? 'quote' : 'sign_in',
            'cart' => !$this->quoteOnly,
            'money' => $shown ? $this->format(1234.56) : '',
            'text' => $this->text(),
        ];
    }

    /**
     * The typed boxes priced and checked. Adds nothing anywhere. The store's own prices and
     * rules still answer while TackQuote is away.
     *
     * @param array<string, int> $lines combination id => units
     *
     * @return array<string, mixed>|null null when the product no longer has a grid
     */
    public function evaluate(array $product, array $lines): ?array
    {
        $inCart = $this->cartUnits((int) $product['product_id']);
        $out = ['lines' => [], 'problems' => [], 'notes' => [], 'cart' => self::cartAnswer($inCart)];
        if (!$lines) {
            return $out;
        }
        if (count($lines) > self::MAX_LINES) {
            foreach ($lines as $id => $quantity) {
                $out['lines'][] = ['id' => $id, 'quantity' => $quantity];
            }
            $out['problems'][] = [
                'id' => null,
                'code' => 'TOO_MANY_LINES',
                'message' => strtr($this->say('grid_too_many_lines'), ['{count}' => (string) self::MAX_LINES]),
                'blocks' => 'all',
            ];

            return $out;
        }
        $options = $this->optionsOf($product);
        if ($options === null) {
            return null;
        }

        $layout = $this->layout((int) $product['product_id'], $options, false);
        if (($layout['status'] ?? '') === 'none') {
            return null;
        }
        $problems = is_array($layout['grid'] ?? null) ? $this->rulesBroken($layout['grid'], $lines) : [];

        $shown = $this->pricesShown();
        $counted = array_sum($lines) + array_sum($inCart);
        $total = 0.0;
        $unpriced = 0;
        foreach ($lines as $id => $quantity) {
            $line = ['id' => $id, 'quantity' => $quantity];
            if ($shown && isset($options['combinations'][$id])) {
                $combination = $options['combinations'][$id];
                $line['unitPrice'] = $this->shownPrice($product, $combination, $counted);
                $line['lineTotal'] = $this->shownPrice($product, $combination, $counted, $quantity);
                $total += $line['lineTotal'];
            } else {
                ++$unpriced;
            }
            $out['lines'][] = $line;
        }
        foreach ($this->storeProblems($product, $lines, $options['combinations'], $inCart) as $problem) {
            // One sentence for a box, and one of a kind for the whole grid: the seller's first.
            foreach ($problems as $theirs) {
                if (($theirs['id'] ?? null) === $problem['id']
                    && ($problem['id'] !== null || ($theirs['code'] ?? '') === $problem['code'])) {
                    continue 2;
                }
            }
            $problems[] = $problem;
        }
        $out['problems'] = $problems;
        if ($shown) {
            $out['unpriced'] = $unpriced;
            if ($unpriced === 0) {
                $out['total'] = $total;
            }
        }

        return $out;
    }

    /**
     * Put the lines in the store's cart. Core's add() takes any quantity and its checkout
     * refuses later; what checkout would refuse is said here instead, before it goes in.
     *
     * The options go in as core's product page posts them (`{"<option>":"<value>"}`, in the
     * order of the page), because the cart finds an existing row by that exact JSON.
     *
     * @param array<string, int> $lines combination id => units
     *
     * @return array<string, mixed>
     */
    public function add(array $product, array $lines): array
    {
        $options = $this->optionsOf($product);
        $combinations = $options === null ? [] : $options['combinations'];
        $productId = (int) $product['product_id'];
        $problems = [];
        $all = null;
        foreach ($this->storeProblems($product, $lines, $combinations, $this->cartUnits($productId)) as $problem) {
            if ($problem['id'] === null) {
                $all = $all ?? $problem;
            } else {
                $problems[$problem['id']] = $problem;
            }
        }
        $out = ['added' => [], 'refused' => [], 'reasons' => []];
        $cart = $this->registry->get('cart');
        foreach ($lines as $id => $quantity) {
            $problem = $problems[$id] ?? $all;
            if ($problem === null) {
                $cart->add($productId, $quantity, $combinations[$id]['option']);
                $out['added'][] = $id;
                continue;
            }
            $out['refused'][] = $id;
            $out['reasons'][$id] = $this->reason($problem);
        }
        if ($out['added']) {
            // What checkout/cart.add clears (the order id only in 4.1): the shopper chooses
            // shipping and payment again for the new cart.
            $session = $this->registry->get('session');
            unset(
                $session->data['order_id'],
                $session->data['shipping_method'],
                $session->data['shipping_methods'],
                $session->data['payment_method'],
                $session->data['payment_methods']
            );
        }
        $out['reasons'] = (object) $out['reasons'];
        $out['cart'] = self::cartAnswer($this->cartUnits($productId));

        return $out;
    }

    /**
     * Lines for one TackQuote quote request: the product's model, its name with the chosen
     * options, and the store's own price without tax at the quantity this request reaches,
     * in the currency the shopper is using.
     *
     * No `externalProductId`: TackQuote would take the line for the product itself and
     * write this line's name and price over the synced one. storeIds() names it instead.
     *
     * @param array<string, int> $lines combination id (or what choose() takes) => units
     *
     * @return array<int, array<string, mixed>>|null null when a line is not one of this
     *                                               product's combinations
     */
    public function quoteLines(array $product, array $lines): ?array
    {
        $counted = array_sum($lines);
        $currency = new QuoteCurrency($this->registry);
        $out = [];
        foreach ($lines as $id => $quantity) {
            $combination = $this->choose($product, (string) $id);
            if ($combination === null || $combination['missing'] !== '') {
                return null;
            }
            $price = $this->priceOf($product, $combination, $counted);
            $out[] = [
                'sku' => self::plain($product['model'] ?? '', 128),
                'name' => self::plain(($product['name'] ?? '') . ' (' . $combination['name'] . ')', 500),
                'quantity' => $quantity,
                'unitPrice' => $currency->price($price),
            ] + $this->storeIds((int) $product['product_id'], $combination);
        }

        return $out;
    }

    /**
     * The options a shopper chose on the product page, checked as checkout/cart.add checks
     * them. Every kind of option can be quoted, and one the seller does not require can be
     * left out. Of a file only its name is told; the store keeps the file under Uploads.
     *
     * @param string $chosen a combination id, or JSON `{option id: value id, [value ids] or text}`
     *
     * @return array{id: string, name: string, extra: float, missing: string, choice: array<string, array>|null}|null
     *         the chosen options in one way of writing them ('' for none), or in `missing` the
     *         names of the required ones without an answer; `choice` is what ChosenOptions
     *         keeps, null for a product without options; null when one is not this product's
     *         (any more)
     */
    public function choose(array $product, string $chosen): ?array
    {
        $posted = self::decodeChosen($chosen);
        if ($posted === null) {
            return null;
        }
        // A 4.x variant is a product that fixes some options of its master.
        $fixed = (array) ($product['override']['variant'] ?? []);
        $known = [];
        $words = [];
        $missing = [];
        $extra = 0.0;
        $simple = true;
        $choice = null;
        foreach ($this->model('catalog/product')->getOptions((int) ($product['master_id'] ?? 0) ?: (int) $product['product_id']) as $option) {
            $id = (int) $option['product_option_id'];
            if (isset($fixed[$id])) {
                continue;
            }
            $choice ??= ['values' => [], 'texts' => [], 'files' => []];
            $answer = $posted[$id] ?? [];
            unset($posted[$id]);
            $name = self::plain($option['name'], 255);
            if ($answer === []) {
                if (!empty($option['required'])) {
                    $missing[] = $name;
                }
                continue;
            }
            $type = $option['type'] ?? '';
            if (!in_array($type, ['select', 'radio', 'checkbox'], true)) {
                $text = $answer[0];
                if ($type !== 'file') {
                    $choice['texts'][$id] = $text;
                } else {
                    $upload = $this->model('tool/upload')->getUploadByCode($text);
                    $text = self::plain($upload['name'] ?? '', 200);
                    if ($text === '') {
                        return null;
                    }
                    $choice['files'][$id] = $text;
                }
                $simple = false;
                $known[$id] = $answer[0];
                $words[] = $name . ': ' . self::plain($text, 200);
                continue;
            }
            if ($type !== 'checkbox' && count($answer) > 1) {
                return null;
            }
            $ids = [];
            foreach ((array) ($option['product_option_value'] ?? []) as $value) {
                // The product page leaves these out too (catalog/controller/product/product.php).
                if (!in_array((string) $value['product_option_value_id'], $answer, true)
                    || (!empty($value['subtract']) && (int) $value['quantity'] <= 0)) {
                    continue;
                }
                $ids[] = (string) $value['product_option_value_id'];
                $words[] = $name . ': ' . self::plain($value['name'], 255);
                if ($value['price_prefix'] === '+') {
                    $extra += (float) $value['price'];
                } elseif ($value['price_prefix'] === '-') {
                    $extra -= (float) $value['price'];
                }
            }
            if (count($ids) !== count($answer)) {
                return null;
            }
            sort($ids);
            $simple = $simple && $type !== 'checkbox';
            $known[$id] = $type === 'checkbox' ? $ids : $ids[0];
            $choice['values'][$id] = $ids;
        }
        if ($posted) {
            return null;
        }
        ksort($known);

        return [
            'id' => !$known ? '' : ($simple ? self::idOf($known) : (string) json_encode((object) $known, JSON_UNESCAPED_UNICODE)),
            'name' => implode(', ', $words),
            'extra' => $extra,
            'missing' => implode(', ', $missing),
            'choice' => $choice,
        ];
    }

    /** One unit of these options as the store shows it, or '' where this visitor sees no price. */
    public function priceShown(array $product, array $combination, int $quantity): string
    {
        return $this->pricesShown() ? $this->format($this->shownPrice($product, $combination, $quantity)) : '';
    }

    /**
     * @return array<int, array<int, string>>|null option id => its answers; null when it is
     *                                             neither way of writing them
     */
    private static function decodeChosen(string $chosen): ?array
    {
        $out = [];
        if (self::isId($chosen)) {
            foreach (explode(',', $chosen) as $pair) {
                [$id, $value] = explode(':', $pair);
                $out[(int) $id] = [$value];
            }

            return $out;
        }
        $rows = $chosen === '' ? [] : (strlen($chosen) <= 4000 ? json_decode($chosen, true) : null);
        if (!is_array($rows)) {
            return null;
        }
        foreach ($rows as $id => $answer) {
            $answer = array_filter((array) $answer, 'is_scalar');
            $answer = array_values(array_unique(array_filter(array_map(static fn ($one): string => trim((string) $one), $answer), 'strlen')));
            if ((int) $id > 0 && $answer) {
                $out[(int) $id] = $answer;
            }
        }

        return $out;
    }

    /**
     * The posted `[{id, quantity}]` JSON as combination id => units. One line more than
     * allowed is kept, so the shopper can be told instead of losing some without a word.
     *
     * @param mixed $json
     *
     * @return array<string, int>
     */
    public static function parseLines($json): array
    {
        // OpenCart's Request HTML-encodes every posted value (system/library/request.php).
        $rows = is_string($json) && strlen($json) <= 131072
            ? json_decode(html_entity_decode($json, ENT_QUOTES, 'UTF-8'), true)
            : null;
        $lines = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $id = is_array($row) ? ($row['id'] ?? null) : null;
            $quantity = is_array($row) && is_numeric($row['quantity'] ?? null) ? (int) $row['quantity'] : 0;
            if (!self::isId($id) || $quantity < 1) {
                continue;
            }
            $lines[$id] = min(self::MAX_QUANTITY, ($lines[$id] ?? 0) + $quantity);
            if (count($lines) > self::MAX_LINES) {
                break;
            }
        }

        return $lines;
    }

    /**
     * The quote list's posted `[{product_id, option, quantity}]` JSON as product id =>
     * combination id => units. Not cut short: the caller counts and refuses.
     *
     * @param mixed $json
     *
     * @return array<int, array<string, int>>
     */
    public static function parseItems($json): array
    {
        $rows = is_string($json) && strlen($json) <= 1048576
            ? json_decode(html_entity_decode($json, ENT_QUOTES, 'UTF-8'), true)
            : null;
        $items = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $productId = is_array($row) && is_numeric($row['product_id'] ?? null) ? (int) $row['product_id'] : 0;
            $quantity = is_array($row) && is_numeric($row['quantity'] ?? null) ? (int) $row['quantity'] : 0;
            $id = is_array($row) ? ($row['option'] ?? null) : null;
            if ($productId > 0 && $quantity > 0 && is_string($id) && $id !== '' && (self::isId($id) || self::decodeChosen($id) !== null)) {
                $items[$productId][$id] = min(999999, ($items[$productId][$id] ?? 0) + $quantity);
            }
        }

        return $items;
    }

    /** @param mixed $id */
    public static function isId($id): bool
    {
        return is_string($id) && strlen($id) <= 191 && preg_match(self::ID, $id) === 1;
    }

    // ── TackQuote ───────────────────────────────────────────────────────────

    /** The TackQuote address and key, unreadable: another key has another answer. */
    private function account(): string
    {
        $config = $this->registry->get('config');

        return substr(hash('sha256', $config->get('module_tackquotes_api_url') . '|' . $config->get('module_tackquotes_api_key')), 0, 32);
    }

    /**
     * The laid out grid with the seller's quantity rules, kept in OpenCart's cache for each
     * product, language and store. It holds no price, stock or person. An old one stays in
     * use while TackQuote is away or was asked often enough just now.
     *
     * @param bool $mayAsk false: only what is kept, TackQuote is never asked
     *
     * @return array<string, mixed>|null null when there is nothing to go by
     */
    private function layout(int $productId, array $options, bool $mayAsk = true): ?array
    {
        $config = $this->registry->get('config');
        $cache = $this->registry->get('cache');
        $key = 'tackquotes.grid.' . (int) $config->get('config_store_id') . '-' . (int) $config->get('config_language_id') . '-' . $productId;
        $asked = sha1((string) json_encode([$options['options'], $options['variants'], $this->account()]));
        $kept = is_object($cache) ? $cache->get($key) : null;
        $kept = is_array($kept) && ($kept['asked'] ?? '') === $asked ? $kept : null;
        $old = is_array($kept['answer'] ?? null) ? $kept['answer'] : null;
        if (!$mayAsk || !is_object($cache) || (int) ($kept['until'] ?? 0) > time()
            || !self::countAsk(defined('DIR_CACHE') ? DIR_CACHE . 'tackquotes_asked_' . $this->account() . '.json' : '')) {
            return $old;
        }
        $answer = $this->client->request('POST', self::PATH, ['options' => $options['options'], 'variants' => $options['variants']]);
        $failed = !is_array($answer);
        if ($failed) {
            $answer = $old;
        }
        $cache->set($key, [
            'asked' => $asked,
            'until' => time() + ($failed ? self::TTL_FAILED : self::TTL_LAYOUT),
            'answer' => $answer,
        ], self::TTL_OLD);

        return $answer;
    }

    /**
     * Count one more question to TackQuote, or refuse it: a robot walking through every
     * product must not flood it. Locked, so that many requests at once
     * are still counted one by one. Nowhere to count means not asking.
     */
    private static function countAsk(string $file): bool
    {
        $handle = $file === '' ? false : @fopen($file, 'c+');
        if (!$handle) {
            return false;
        }
        flock($handle, LOCK_EX);
        $kept = json_decode((string) stream_get_contents($handle), true);
        if (!is_array($kept) || !isset($kept['until'], $kept['asked']) || (int) $kept['until'] <= time()) {
            $kept = ['until' => time() + self::ASKS_SECONDS, 'asked' => 0];
        }
        $may = (int) $kept['asked'] < self::ASKS;
        if ($may) {
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode(['until' => $kept['until'], 'asked' => $kept['asked'] + 1]));
        }
        fclose($handle);

        return $may;
    }

    /**
     * The seller's rules the typed units break, read from the kept layout. A box's `min` is
     * already a multiple of its `step`, which joins the pack size and the order multiple.
     * What the cart holds is not counted, as in TackQuote.
     *
     * @param array<string, int> $lines combination id => units
     *
     * @return list<array<string, mixed>>
     */
    private function rulesBroken(array $grid, array $lines): array
    {
        $problems = [];
        $total = 0;
        foreach (isset($grid['cells']) && is_array($grid['cells']) ? $grid['cells'] : [] as $cell) {
            $id = isset($cell['id']) ? (string) $cell['id'] : '';
            if (!isset($lines[$id])) {
                continue;
            }
            $quantity = (int) $lines[$id];
            $total += $quantity;
            $step = max(1, isset($cell['step']) ? (int) $cell['step'] : 1);
            $min = max(1, isset($cell['min']) ? (int) $cell['min'] : 1);
            $max = isset($cell['max']) && is_numeric($cell['max']) ? (int) floor($cell['max']) : null;
            if ($quantity % $step !== 0) {
                $broken = ['ORDER_MULTIPLE', $step];
            } elseif ($quantity < $min) {
                $broken = ['MIN_ORDER_QTY', $min];
            } elseif ($max !== null && $quantity > $max) {
                $broken = ['MAX_ORDER_QTY', $max];
            } else {
                continue;
            }
            $use = max($min, (int) ceil($quantity / $step) * $step);
            if ($max !== null && $use > $max) {
                $use = (int) floor($max / $step) * $step;
            }
            $problems[] = $this->problem($id, $broken[0], 'all', ['limit' => $broken[1]] + ($use >= $min ? ['use' => $use] : []));
        }
        foreach (['minTotal' => 'MIN_PARENT_QTY', 'maxTotal' => 'MAX_PARENT_QTY'] as $key => $code) {
            $limit = isset($grid[$key]) && is_numeric($grid[$key]) ? $grid[$key] + 0 : null;
            if ($total > 0 && $limit !== null && ($key === 'minTotal' ? $total < $limit : $total > $limit)) {
                $problems[] = $this->problem(null, $code, 'all', ['limit' => $limit, 'actual' => $total]);
            }
        }

        return $problems;
    }

    // ── What the store knows ────────────────────────────────────────────────

    /**
     * The product's options and every combination of them, in the order of the product page,
     * or null when they cannot be one grid.
     *
     * Only `select` and `radio` options: each is one choice from a list. A text, file, date
     * or checkbox option, required or not, keeps the theme's form, because a box in a grid
     * has nowhere to put it. An option the seller did not require is still chosen in every
     * box; a shopper who wants to leave it out uses the form.
     *
     * OpenCart has no SKU for a combination, so none is sent.
     *
     * @return array{options: array, variants: array, combinations: array<string, array<string, mixed>>}|null
     */
    private function optionsOf(array $product): ?array
    {
        $axes = [];
        foreach ($this->model('catalog/product')->getOptions((int) $product['product_id']) as $option) {
            if (!in_array($option['type'] ?? '', ['select', 'radio'], true)) {
                return null;
            }
            $values = [];
            foreach ((array) ($option['product_option_value'] ?? []) as $value) {
                // The product page leaves these out too (catalog/controller/product/product.php).
                if (!empty($value['subtract']) && (int) $value['quantity'] <= 0) {
                    continue;
                }
                $values[] = ['text' => self::plain($value['name'], 255)] + $value;
            }
            $names = array_column($values, 'text');
            // Two values that read the same would be one box for two combinations.
            if (!$values || in_array('', $names, true) || count(array_unique($names)) !== count($names)) {
                return null;
            }
            $axes[] = ['id' => (int) $option['product_option_id'], 'name' => self::plain($option['name'], 255), 'values' => $values];
        }
        $names = array_column($axes, 'name');
        $count = array_product(array_map(static fn (array $axis): int => count($axis['values']), $axes));
        if (!$axes || count($axes) > self::MAX_OPTIONS || in_array('', $names, true) || count(array_unique($names)) !== count($names)
            || $count < self::MIN_VARIANTS || $count > self::MAX_VARIANTS) {
            return null;
        }

        $chosen = [[]];
        foreach ($axes as $axis) {
            $next = [];
            foreach ($chosen as $before) {
                foreach ($axis['values'] as $value) {
                    $next[] = array_merge($before, [$value]);
                }
            }
            $chosen = $next;
        }

        $variants = [];
        $combinations = [];
        foreach ($chosen as $values) {
            $option = [];
            $words = [];
            $extra = 0.0;
            $stock = null;
            $image = '';
            foreach ($values as $i => $value) {
                $option[$axes[$i]['id']] = (string) (int) $value['product_option_value_id'];
                $words[] = $axes[$i]['name'] . ': ' . $value['text'];
                if ($value['price_prefix'] === '+') {
                    $extra += (float) $value['price'];
                } elseif ($value['price_prefix'] === '-') {
                    $extra -= (float) $value['price'];
                }
                if (!empty($value['subtract'])) {
                    $stock = $stock === null ? (int) $value['quantity'] : min($stock, (int) $value['quantity']);
                }
                if ($image === '' && !empty($value['image'])) {
                    $image = (string) $value['image'];
                }
            }
            $id = self::idOf($option);
            $name = self::plain(implode(', ', $words), 500);
            $combinations[$id] = ['option' => $option, 'name' => $name, 'extra' => $extra, 'stock' => $stock, 'image' => $image];
            $variants[] = ['id' => $id, 'name' => $name, 'values' => array_column($values, 'text')];
        }

        return [
            'options' => array_map(static fn (array $axis): array => [
                'name' => $axis['name'],
                'values' => array_column($axis['values'], 'text'),
            ], $axes),
            'variants' => $variants,
            'combinations' => $combinations,
        ];
    }

    /** @param array<int, string> $option option id => value id */
    private static function idOf(array $option): string
    {
        ksort($option);
        $pairs = [];
        foreach ($option as $optionId => $valueId) {
            $pairs[] = (int) $optionId . ':' . (int) $valueId;
        }

        return implode(',', $pairs);
    }

    /**
     * One unit without tax in the store's own currency, as system/library/cart/cart.php
     * works it out: one row of product_discount, the largest quantity reached.
     *
     * 4.1: the row's `type` says fixed (F), percent (P, off the price with its options) or
     * subtract (S), and specials are rows of the same table. 4.0: the row is a fixed price
     * and a special, from its own table, wins over it.
     *
     * @param int $counted units the discount is judged on: every option of the product
     */
    private function priceOf(array $product, array $combination, int $counted): float
    {
        $rows = $this->priceRows($product);
        $extra = (float) $combination['extra'];
        $price = $rows['price'];
        $discount = null;
        foreach ($rows['discounts'] as $row) {
            if ((int) $row['quantity'] <= $counted) {
                $discount = $row;
                break;
            }
        }
        if ($rows['typed']) {
            if ($discount === null) {
                return $price + $extra;
            }
            $amount = (float) $discount['price'];
            switch ($discount['type']) {
                case 'F':
                    return $amount + $extra;
                case 'P':
                    return ($price + $extra) * (1 - $amount / 100);
                case 'S':
                    return $price + $extra - $amount;
                default:
                    return $price + $extra;
            }
        }
        if ($rows['special'] !== null) {
            return $rows['special'] + $extra;
        }

        return ($discount === null ? $price : (float) $discount['price']) + $extra;
    }

    /**
     * What priceOf() reads. getProduct()'s own `price` already has a discount in it, so the
     * price is read again, with the cart's own conditions for the discounts.
     *
     * @return array{price: float, discounts: array, typed: bool, special: float|null}
     */
    private function priceRows(array $product): array
    {
        $productId = (int) $product['product_id'];
        if (!isset($this->priceRows[$productId])) {
            $db = $this->registry->get('db');
            $price = $db->query('SELECT `price` FROM `' . DB_PREFIX . "product` WHERE `product_id` = '" . $productId . "'");
            $discounts = $db->query('SELECT * FROM `' . DB_PREFIX . "product_discount` WHERE `product_id` = '" . $productId . "' AND `customer_group_id` = '" . (int) $this->registry->get('config')->get('config_customer_group_id') . "' AND ((`date_start` = '0000-00-00' OR `date_start` < NOW()) AND (`date_end` = '0000-00-00' OR `date_end` > NOW())) ORDER BY `quantity` DESC, `priority` ASC, `price` ASC");
            $this->priceRows[$productId] = [
                'price' => (float) ($price->row['price'] ?? 0),
                'discounts' => $discounts->rows,
                'typed' => isset($discounts->rows[0]['type']),
                'special' => is_numeric($product['special'] ?? null) ? (float) $product['special'] : null,
            ];
        }

        return $this->priceRows[$productId];
    }

    /** A price as the store shows it: with tax where it adds tax, in the shopper's currency. */
    private function shownPrice(array $product, array $combination, int $counted, int $quantity = 1): float
    {
        $taxed = (float) $this->registry->get('tax')->calculate(
            $this->priceOf($product, $combination, $counted),
            (int) ($product['tax_class_id'] ?? 0),
            (bool) $this->registry->get('config')->get('config_tax')
        );

        return (float) $this->registry->get('currency')->format($taxed * $quantity, $this->currencyCode(), 0, false);
    }

    /** An amount of the shopper's currency, written as this store writes money. */
    private function format(float $amount): string
    {
        return (string) $this->registry->get('currency')->format($amount, $this->currencyCode(), 1);
    }

    private function currencyCode(): string
    {
        return (string) ($this->registry->get('session')->data['currency']
            ?? $this->registry->get('config')->get('config_currency'));
    }

    private function hasQuantityDiscounts(array $product): bool
    {
        $rows = $this->priceRows($product);
        if (!$rows['typed'] && $rows['special'] !== null) {
            return false; // 4.0: a special wins at every quantity.
        }
        foreach ($rows['discounts'] as $row) {
            if ((int) $row['quantity'] > 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * May this visitor see prices in the grid? Never where the store's own page hides them
     * (`config_customer_price`: prices only after sign-in).
     */
    private function pricesShown(): bool
    {
        return $this->isSignedIn()
            || ($this->visitorPrices() && !$this->registry->get('config')->get('config_customer_price'));
    }

    /** The seller's switch for visitors who are not signed in. On unless turned off. */
    private function visitorPrices(): bool
    {
        $value = $this->registry->get('config')->get('module_tackquotes_grid_visitor_prices');

        return $value === null || $value === '' || (bool) (int) $value;
    }

    private function isSignedIn(): bool
    {
        return (bool) $this->registry->get('customer')->isLogged();
    }

    /** Does checkout refuse what is not in stock? (`config_stock_checkout` off.) */
    private function stockLimits(): bool
    {
        return !$this->registry->get('config')->get('config_stock_checkout');
    }

    /**
     * What the page may say about stock: a number only where the store shows quantities
     * (`config_stock_display`).
     *
     * @return array<string, mixed>
     */
    private function stockShown(array $product, array $combination): array
    {
        $stock = $this->stockOf($product, $combination);
        if ($stock <= 0) {
            return ['stock' => $this->stockLimits() ? 'sold_out' : 'backorder'];
        }

        return $this->registry->get('config')->get('config_stock_display') ? ['left' => $stock] : [];
    }

    /** Stock is kept for the product and for each option value, never for a combination. */
    private function stockOf(array $product, array $combination): int
    {
        $stock = (int) ($product['quantity'] ?? 0);

        return $combination['stock'] === null ? $stock : min($stock, $combination['stock']);
    }

    /**
     * What the store's checkout would refuse for this product (Cart::hasStock() and
     * Cart::hasMinimum()). None of it stops a quote request, except an option that is gone.
     *
     * The product's own quantity and minimum are judged on all its options together, so
     * those two are about the whole grid (`id` null).
     *
     * @param array<string, int> $lines
     * @param array<string, int> $inCart
     *
     * @return array<int, array<string, mixed>>
     */
    private function storeProblems(array $product, array $lines, array $combinations, array $inCart): array
    {
        $limited = $this->stockLimits();
        $tells = (bool) $this->registry->get('config')->get('config_stock_display');
        $problems = [];
        foreach ($lines as $id => $quantity) {
            if (!isset($combinations[$id])) {
                $problems[] = $this->problem($id, 'NOT_AVAILABLE', 'all');
                continue;
            }
            if ($this->quoteOnly) {
                $problems[] = $this->problem($id, 'CART_NOT_AVAILABLE');
                continue;
            }
            $stock = $this->stockOf($product, $combinations[$id]);
            $held = $inCart[$id] ?? 0;
            if ($limited && $stock <= 0) {
                $problems[] = $this->problem($id, 'SOLD_OUT');
            } elseif ($limited && $held + $quantity > $stock) {
                $fits = $stock - $held;
                $problems[] = $this->problem($id, 'INSUFFICIENT_STOCK', 'cart', $tells && $fits > 0 ? ['limit' => $fits, 'use' => $fits] : []);
            }
        }
        if ($this->quoteOnly || !$combinations) {
            return $problems;
        }
        $typed = array_sum($lines);
        $all = $typed + array_sum($inCart);
        if (!$problems && $limited && $all > (int) ($product['quantity'] ?? 0)) {
            $fits = (int) ($product['quantity'] ?? 0) - array_sum($inCart);
            $problems[] = $this->problem(null, 'INSUFFICIENT_STOCK', 'cart', $tells && $fits > 0 ? ['limit' => $fits] : []);
        }
        $least = (int) ($product['minimum'] ?? 1);
        if ($all < $least) {
            $problems[] = $this->problem(null, 'MIN_PARENT_QTY', 'cart', ['limit' => $least, 'actual' => $typed]);
        }

        return $problems;
    }

    /**
     * One problem in the shape the grid reads; the grid has its own sentence for each code.
     *
     * @param string               $blocks 'cart', or 'all' when it cannot be quoted either
     * @param array<string, mixed> $more   `limit`, `use`, `actual`
     *
     * @return array<string, mixed>
     */
    private function problem(?string $id, string $code, string $blocks = 'cart', array $more = []): array
    {
        return ['id' => $id, 'code' => $code, 'message' => $this->say('grid_problem_store_refused'), 'blocks' => $blocks] + $more;
    }

    /** Why a box was not added, in one sentence. */
    private function reason(array $problem): string
    {
        $keys = [
            'NOT_AVAILABLE' => 'grid_problem_gone',
            'CART_NOT_AVAILABLE' => 'grid_problem_quote_only',
            'SOLD_OUT' => 'grid_sold_out',
            'INSUFFICIENT_STOCK' => 'grid_problem_stock',
            'MIN_PARENT_QTY' => 'grid_problem_min_total',
        ];

        return strtr($this->say($keys[$problem['code']]), [
            '{limit}' => (string) ($problem['limit'] ?? ''),
            '{count}' => (string) ($problem['actual'] ?? ''),
        ]);
    }

    /**
     * One small picture beside each row, when the rows have different ones (an option
     * value's own image, at the size the product page uses).
     *
     * @return array<int, string|null> empty without pictures
     */
    private function imagesOf(array $grid, array $combinations): array
    {
        $ofRow = [];
        foreach (array_values($grid['cells']) as $i => $cell) {
            $image = $combinations[$cell['id']]['image'];
            $row = isset($cell['row']) ? (int) $cell['row'] : $i;
            if (!isset($ofRow[$row])) {
                $ofRow[$row] = $image;
            } elseif ($ofRow[$row] !== $image) {
                return []; // The picture belongs to the other option.
            }
        }
        if (count(array_unique(array_filter($ofRow))) < 2) {
            return [];
        }
        ksort($ofRow);
        $tool = $this->model('tool/image');
        $urls = [];
        foreach ($ofRow as $image) {
            $url = $image !== '' && is_file(DIR_IMAGE . html_entity_decode($image, ENT_QUOTES, 'UTF-8'))
                ? (string) $tool->resize($image, 50, 50)
                : '';
            $urls[] = $url !== '' ? html_entity_decode($url, ENT_QUOTES, 'UTF-8') : null;
        }

        return $urls;
    }

    /**
     * Units of this product in the shopper's cart, by combination.
     *
     * @return array<string, int>
     */
    private function cartUnits(int $productId): array
    {
        $units = [];
        foreach ((array) $this->registry->get('cart')->getProducts() as $row) {
            if ((int) $row['product_id'] !== $productId) {
                continue;
            }
            $option = [];
            foreach ((array) ($row['option'] ?? []) as $chosen) {
                $option[(int) $chosen['product_option_id']] = (string) $chosen['product_option_value_id'];
            }
            $id = self::idOf($option);
            $units[$id] = ($units[$id] ?? 0) + (int) $row['quantity'];
        }

        return $units;
    }

    /** @param array<string, int> $units */
    private static function cartAnswer(array $units): array
    {
        return ['units' => (object) $units, 'count' => array_sum($units)];
    }

    /** @return object the loaded model */
    private function model(string $route)
    {
        $this->registry->get('load')->model($route);

        return $this->registry->get('model_' . str_replace('/', '_', $route));
    }

    /**
     * At most `$max` characters of plain text. OpenCart keeps names HTML-encoded.
     *
     * @param mixed $text
     */
    private static function plain($text, int $max): string
    {
        $text = trim(html_entity_decode((string) $text, ENT_QUOTES, 'UTF-8'));

        return function_exists('mb_substr') ? mb_substr($text, 0, $max, 'UTF-8') : substr($text, 0, $max);
    }

    // ── Words ───────────────────────────────────────────────────────────────

    private function say(string $key): string
    {
        if (!$this->worded) {
            Words::load($this->registry->get('load'), 'extension/tack/module/option_grid');
            $this->worded = true;
        }

        return (string) $this->registry->get('language')->get($key);
    }

    /**
     * The grid's text in the shopper's language, by the shared grid's own keys
     * (catalog/language/<code>/module/option_grid.php).
     *
     * @return array<string, string>
     */
    public function text(): array
    {
        $text = [];
        foreach (self::TEXT as $key) {
            $text['tackquote.widget.' . $key] = $this->say($key);
        }

        return $text;
    }

    /** Every key the shared grid reads (tests/option-grid-test.php compares them). */
    public const TEXT = [
        'grid_add_all',
        'grid_added',
        'grid_adding',
        'grid_ask_price',
        'grid_backorder',
        'grid_box_name',
        'grid_breaks_axes',
        'grid_breaks_each',
        'grid_breaks_together',
        'grid_cart_unsure',
        'grid_clear',
        'grid_cleared',
        'grid_empty',
        'grid_estimated',
        'grid_find',
        'grid_intro_between',
        'grid_intro_max',
        'grid_intro_min',
        'grid_intro_quote_price',
        'grid_intro_store_price',
        'grid_intro_your_price',
        'grid_left',
        'grid_low_stock',
        'grid_more',
        'grid_more_to_check',
        'grid_not_accepted',
        'grid_not_made',
        'grid_nothing_added',
        'grid_options_many',
        'grid_options_one',
        'grid_paste_ignored',
        'grid_pasted',
        'grid_preorder',
        'grid_price_failed',
        'grid_problem_gone',
        'grid_problem_max',
        'grid_problem_max_total',
        'grid_problem_min',
        'grid_problem_min_total',
        'grid_problem_multiple',
        'grid_problem_only_left',
        'grid_problem_pack',
        'grid_problem_quote_only',
        'grid_problem_stock',
        'grid_problem_store_refused',
        'grid_quote',
        'grid_quote_total',
        'grid_quoted',
        'grid_refused_all',
        'grid_remove',
        'grid_row_total',
        'grid_sign_in',
        'grid_sold_out',
        'grid_still_quote',
        'grid_title',
        'grid_title_list',
        'grid_total_includes',
        'grid_type_first',
        'grid_undo',
        'grid_units',
        'grid_units_many',
        'grid_units_one',
        'grid_unpriced',
        'grid_use',
        'grid_view_cart',
        'price_on_request',
        'view_quote_cart',
    ];
}
