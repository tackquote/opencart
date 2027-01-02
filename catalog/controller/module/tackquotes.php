<?php
/**
 * TackQuote for OpenCart — storefront "Request a Quote" module + AJAX
 * endpoint.
 *
 * Registered like any other OpenCart content module (Banner, HTML Content,
 * etc.): once installed, a merchant adds "TackQuote" to a layout position on
 * the Product page via Design > Layouts. `index()` then renders the button
 * for that product; `quote()` is the AJAX action the button's JS posts to.
 *
 * Mirrors TackQuotes::hookDisplayProductActions() +
 * controllers/front/quoterequest.php in the PrestaShop module
 * (integrations/prestashop/modules/tackquotes/) and Tack_Product_Button in
 * the WooCommerce plugin — same JSON contract, same TackQuote API endpoints.
 */

namespace Opencart\Catalog\Controller\Extension\Tack\Module;

use Opencart\System\Engine\Controller;
use Opencart\System\Library\Extension\Tack\ApiClient;
use Opencart\System\Library\Extension\Tack\OptionGrid;
use Opencart\System\Library\Extension\Tack\QuoteCurrency;
use Opencart\System\Library\Extension\Tack\RegistrationForm;
use Opencart\System\Library\Extension\Tack\Words;

class Tackquotes extends Controller
{
    /** A quote list is a shopper's basket, not a bulk import. */
    private const MAX_LINE_ITEMS = 50;

    /** Lines that name options (the size and color grid): every box of one full grid. */
    private const MAX_OPTION_LINES = 500;

    /** Guards against a quantity that overflows DECIMAL(14,4) downstream. */
    private const MAX_QUANTITY = 999999;

    private const THROTTLE_WINDOW_SECONDS = 600;

    private const THROTTLE_MAX_SUBMISSIONS = 5;

    /** The single product form: a buyer may ask for one product after another. */
    private const THROTTLE_MAX_SINGLE = 30;

    /**
     * Renders the "Request a Quote" button + modal for the product currently
     * being viewed. Returns '' (renders nothing) outside of a product page,
     * when disabled, or when not yet configured with an API key.
     *
     * @param array $setting Per-instance layout settings (unused beyond
     *                        status; TackQuote's connection settings are
     *                        store-wide, see admin controller).
     */
    public function index(array $setting = []): string
    {
        if (!$this->config->get('module_tackquotes_status')) {
            return '';
        }
        if (!$this->config->get('module_tackquotes_api_key')) {
            // Not configured yet — don't show a button that can't work.
            return '';
        }
        if (RegistrationForm::keyRevoked($this->registry->get('cache'), (string) $this->config->get('module_tackquotes_api_key'))) {
            // TackQuote refused this key (lane n10 G5): a button whose requests would all
            // fail is hidden until a Test connection in the admin succeeds again.
            return '';
        }

        $productId = (int) ($this->request->get['product_id'] ?? 0);
        if (!$productId) {
            return '';
        }

        return Words::during(
            $this->registry,
            'extension/tack/module/tackquotes',
            fn (): string => $this->button($productId)
        );
    }

    private function button(int $productId): string
    {
        $this->load->model('catalog/product');

        $product = $this->model_catalog_product->getProduct($productId);
        if (!$product) {
            return '';
        }

        // The module can be on one page more than once: each form's ids are its own.
        $data['tackquote_uid'] = 'tackquote-form-' . bin2hex(random_bytes(4));
        $data['tackquote_product_id'] = $productId;
        $data['tackquote_button_label'] = $this->config->get('module_tackquotes_button_label')
            ?: $this->language->get('button_default_label');
        $data['tackquote_ajax_url'] = $this->url->link('extension/tack/module/tackquotes.quote', '', true);
        $data['text_email'] = $this->language->get('text_email');
        $data['text_quantity'] = $this->language->get('text_quantity');
        $data['text_note'] = $this->language->get('text_note');
        $data['button_send'] = $this->language->get('button_send');

        return $this->load->view('extension/tack/module/tackquotes', $data);
    }

    /**
     * AJAX action the storefront modal posts to. Route:
     * extension/tack/module/tackquotes.quote
     */
    public function quote(): void
    {
        Words::load($this->load, 'extension/tack/module/tackquotes');

        $json = [];

        $email = (string) ($this->request->post['email'] ?? '');
        $note = (string) ($this->request->post['note'] ?? '');
        $productId = (int) ($this->request->post['product_id'] ?? 0);
        $quantity = max(1, (int) ($this->request->post['quantity'] ?? 1));

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $json['error'] = $this->language->get('error_email');
        }

        $lineItems = [];
        if (!$json && $productId) {
            $this->load->model('catalog/product');
            $product = $this->model_catalog_product->getProduct($productId);

            if ($product) {
                $chosen = html_entity_decode((string) ($this->request->post['option'] ?? ''), ENT_QUOTES, 'UTF-8');
                $grid = $this->optionGrid();
                $row = $grid->choose($product, $chosen);
                $error = $this->optionError($product, $row);
                if ($error !== '') {
                    $json['error'] = $error;
                } elseif (!$this->withinRateLimit('tackquote_single_submissions', self::THROTTLE_MAX_SINGLE)) {
                    $json['error'] = $this->language->get('error_throttled_form');
                } else {
                    $lineItems = $row['id'] === ''
                        ? [$this->productLine($product, $productId, $quantity, $row)]
                        : (array) $grid->quoteLines($product, [$row['id'] => $quantity]);
                }
            }
        }

        if (!$json && !$lineItems) {
            $json['error'] = $this->language->get('error_product');
        }

        if (!$json) {
            // One outbound path for both entry points: the single-product modal and the
            // quote list. They used to build the payload and read the currency separately,
            // which is how the currency fix had to be applied twice.
            $json = $this->send($email, $note, $lineItems);
        }

        $this->response->addHeader('Content-Type: application/json');
        $this->response->setOutput(json_encode($json));
    }

    /**
     * One row for the quote list, asked when a shopper presses "Add to Quote" on a product page
     * or a category tile. Route: extension/tack/module/tackquotes.row
     *
     * Answers with the chosen options' own name and price, or with what still has to be chosen
     * and the product's address. What is sent in the end is read from the catalog again.
     */
    public function row(): void
    {
        Words::load($this->load, 'extension/tack/module/tackquotes');
        $this->load->model('catalog/product');

        $productId = (int) ($this->request->post['product_id'] ?? 0);
        $quantity = max(1, min(self::MAX_QUANTITY, (int) ($this->request->post['quantity'] ?? 1)));
        $product = $productId > 0 ? $this->model_catalog_product->getProduct($productId) : [];
        $json = ['error' => $this->language->get('error_product')];

        if ($product) {
            $grid = $this->optionGrid();
            $row = $grid->choose($product, html_entity_decode((string) ($this->request->post['option'] ?? ''), ENT_QUOTES, 'UTF-8'));
            $error = $this->optionError($product, $row);
            $name = html_entity_decode((string) $product['name'], ENT_QUOTES, 'UTF-8');
            $json = $error !== ''
                ? [
                    'error' => $error,
                    'href' => html_entity_decode($this->url->link('product/product', 'language=' . $this->config->get('config_language') . '&product_id=' . $productId), ENT_QUOTES, 'UTF-8'),
                ]
                : [
                    'option' => $row['id'],
                    'name' => $row['name'] === '' ? $name : $name . ' (' . $row['name'] . ')',
                    'price' => $row['id'] === '' ? '' : $grid->priceShown($product, $row, $quantity),
                ];
        }

        $this->response->addHeader('Content-Type: application/json');
        $this->response->setOutput(json_encode($json));
    }

    /** @param array<string, mixed>|null $row OptionGrid::choose() */
    private function optionError(array $product, ?array $row): string
    {
        if ($row === null) {
            return $this->language->get('error_option_gone');
        }

        return $row['missing'] === '' ? '' : sprintf(
            $this->language->get('error_choose'),
            html_entity_decode((string) $product['name'], ENT_QUOTES, 'UTF-8'),
            $row['missing']
        );
    }

    /**
     * AJAX action for the multi-product quote list. Route:
     * extension/tack/module/tackquotes.quoteList
     *
     * Accepts `items[N][product_id]` + `items[N][quantity]`, and `option_items` for lines
     * with options, from the grid or the product page, and NOTHING ELSE about the products. Every price, name
     * and SKU is re-read from the catalog here.
     *
     * `option_items` is one JSON text, `[{product_id, option, quantity}]`: as separate fields
     * a full grid would pass PHP's max_input_vars (1000) and lose lines without a word.
     *
     * That is the whole point of the split: the browser holds the list (so quoting never
     * touches the cart), but the browser is not trusted with money. An earlier design that
     * posted the displayed price would have let anyone set their own price with devtools —
     * the same defect class the WooCommerce and Magento modules avoid by re-resolving
     * server-side, and the same one the TackQuote widget endpoint was hardened against.
     */
    public function quoteList(): void
    {
        Words::load($this->load, 'extension/tack/module/tackquotes');

        $json = [];

        $email = trim((string) ($this->request->post['email'] ?? ''));
        $note = (string) ($this->request->post['note'] ?? '');
        $firstName = trim((string) ($this->request->post['firstName'] ?? ''));
        $lastName = trim((string) ($this->request->post['lastName'] ?? ''));
        $company = trim((string) ($this->request->post['company'] ?? ''));
        $telephone = trim((string) ($this->request->post['telephone'] ?? ''));
        $items = $this->request->post['items'] ?? [];
        $optionItems = OptionGrid::parseItems($this->request->post['option_items'] ?? '');

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $json['error'] = $this->language->get('error_email');
        }

        if (!$json && (!is_array($items) || (!$items && !$optionItems))) {
            $json['error'] = $this->language->get('error_empty_list');
        }

        // A list is a shopper's basket, not a bulk import: 50 lines is far past any real
        // quote and keeps a scripted loop from turning one request into a catalog dump.
        if (!$json && count($items) + count($optionItems) > self::MAX_LINE_ITEMS) {
            $json['error'] = $this->language->get('error_too_many');
        }

        if (!$json && array_sum(array_map('count', $optionItems)) > self::MAX_OPTION_LINES) {
            $json['error'] = $this->language->get('error_too_many_options');
        }

        if (!$json && !$this->withinRateLimit()) {
            $json['error'] = $this->language->get('error_throttled');
        }

        $lineItems = [];

        if (!$json) {
            $this->load->model('catalog/product');

            foreach ($items as $item) {
                $productId = (int) ($item['product_id'] ?? 0);
                $quantity = (int) ($item['quantity'] ?? 1);

                if ($productId < 1) {
                    continue;
                }

                // getProduct() applies the store's own visibility rules (status,
                // date_available, store assignment), so a disabled or out-of-store product
                // cannot be quoted by guessing its id.
                $product = $this->model_catalog_product->getProduct($productId);

                if (!$product) {
                    continue;
                }

                // From a category page, or a list kept since before the product had options.
                $row = $this->optionGrid()->choose($product, '');
                $error = $this->optionError($product, $row);

                if ($error !== '') {
                    $json['error'] = $error;
                    break;
                }

                $lineItems[] = $this->productLine($product, $productId, max(1, min(self::MAX_QUANTITY, $quantity)), $row);
            }

            foreach ($json ? [] : $optionItems as $productId => $lines) {
                $grid = $this->optionGrid();
                $product = $grid->product($productId);
                $priced = $product === null ? null : $grid->quoteLines($product, $lines);

                if ($priced === null) {
                    // Said, not left out: the shopper chose it, and the quote would be short.
                    $json['error'] = $this->language->get('error_option');
                    break;
                }

                $lineItems = array_merge($lineItems, $priced);
            }

            if (!$json && !$lineItems) {
                $json['error'] = $this->language->get('error_product');
            }
        }

        if (!$json) {
            // Name, company and phone now have first-class fields on the plugin
            // quote-request contract, so they travel as themselves.
            //
            // They used to be concatenated into the NOTE, with the comment "Name, company
            // and phone have no first-class field on the plugin quote-request contract, so
            // they are carried in the note rather than dropped". That was true of the
            // endpoint at the time and it was still the wrong trade: the API had no name
            // to store, so it INVENTED one from the email local part, and a shopper who
            // typed "Grace Hopper" here became a buyer called "oc-probe" while their real
            // name sat in free text no report could group by. Confirmed on the live API,
            // not inferred — quote TK-2026-001084 was created with first_name='oc-probe'.
            //
            // The note is the note again. Nothing is dropped: the endpoint stores each
            // field on the buyer record, and leaves it EMPTY when the shopper typed
            // nothing rather than filling it in for them.
            // The seller's required company details and own questions (lane n10 G3),
            // read only for the keys the policy names.
            $registration = RegistrationForm::collect(
                $this->registrationPolicy(),
                $this->request->post['tq_company'] ?? [],
                $this->request->post['tq_custom'] ?? [],
                $company !== ''
            );
            $json = $this->send($email, $note, $lineItems, [
                'firstName' => $firstName,
                'lastName' => $lastName,
                'companyName' => $company,
                'phone' => $telephone,
            ], $registration);
        }

        $this->response->addHeader('Content-Type: application/json');
        $this->response->setOutput(json_encode($json));
    }

    /**
     * Shared submit path for both the single-product modal and the quote list.
     *
     * @param array<int, array<string, mixed>> $lineItems
     * @param array<string, string>            $identity firstName/lastName/companyName/phone
     *                                                   as the shopper typed them. Empty
     *                                                   values are OMITTED, never sent as
     *                                                   '' — TackQuote treats a blank as
     *                                                   "not supplied", and the
     *                                                   single-product modal has no name
     *                                                   inputs at all, so it passes none.
     * @return array<string, mixed> JSON response body
     */
    private function send(string $email, string $note, array $lineItems, array $identity = [], array $registration = []): array
    {
        $apiUrl = (string) $this->config->get('module_tackquotes_api_url');
        $apiKey = (string) $this->config->get('module_tackquotes_api_key');

        if ($apiKey === '') {
            return ['error' => $this->language->get('error_not_configured')];
        }

        $payload = [
            'buyerEmail' => $email,
            'note' => $note,
            'source' => 'opencart',
            'lineItems' => $lineItems,
        ];

        // Allow-listed rather than merged wholesale: this array is built from POST data,
        // and spreading it into the payload would let a crafted form post any field the
        // endpoint happens to accept.
        foreach (['firstName', 'lastName', 'companyName', 'phone'] as $field) {
            $value = trim((string) ($identity[$field] ?? ''));

            if ($value !== '') {
                // Passed through exactly as typed. Not truncated to fit
                // `buyers.first_name` (varchar(255)): silently storing half a surname is
                // the same "quietly wrong data" problem this change exists to remove, and
                // the endpoint refuses an over-long value and names the field, which
                // shopperError() tells the shopper.
                $payload[$field] = $value;
            }
        }

        foreach (['company', 'customFields'] as $field) {
            if (isset($registration[$field]) && is_array($registration[$field]) && $registration[$field] !== []) {
                $payload[$field] = $registration[$field];
            }
        }

        $currency = (new QuoteCurrency($this->registry))->code();
        if ($currency !== '') {
            $payload['currency'] = $currency;
        }

        $client = $this->apiClient($apiUrl, $apiKey);
        $result = $this->optionGrid()->sendQuote($client, $payload);

        if (is_string($result)) {
            // The call failed. The shopper reads the store's own words (shopperError()); what
            // TackQuote wrote is for the store's log. G5: a revoked key hides the buttons
            // until a successful Test connection.
            $this->log->write(sprintf(
                'TackQuote: a quote request was not taken (HTTP %d %s): %s',
                $client->lastFailure['status'] ?? 0,
                $client->lastFailure['code'] ?? '',
                substr((string) preg_replace('/\s+/', ' ', $result), 0, 500)
            ));
            if (RegistrationForm::isKeyRevoked($client->lastFailure)) {
                RegistrationForm::markKeyRevoked($this->registry->get('cache'), $apiKey);
            }

            return ['error' => RegistrationForm::shopperError(
                $client->lastFailure,
                $result,
                [
                    'unavailable' => $this->language->get('error_unavailable'),
                    'email' => $this->language->get('error_email'),
                    'check' => $this->language->get('error_check'),
                    'company_only' => $this->language->get('error_company_only'),
                    'work_email' => $this->language->get('error_work_email'),
                    'labels' => [
                        'firstName' => $this->language->get('text_first_name'),
                        'lastName' => $this->language->get('text_last_name'),
                        'companyName' => $this->language->get('text_company'),
                        'phone' => $this->language->get('text_telephone'),
                        'note' => $this->language->get('text_note_name'),
                        'company' => $this->language->get('text_registration'),
                        'customFields' => $this->language->get('text_registration'),
                    ],
                ]
            )];
        }

        return [
            'success' => $this->language->get('text_success'),
            'quoteId' => $result['id'] ?? null,
            'quoteNumber' => $result['quoteNumber'] ?? '',
            'portalUrl' => $result['portalUrl'] ?? '',
        ];
    }

    /**
     * The seller's registration policy through this controller's client seam (lane n10 G3).
     *
     * @return array<string, mixed>|null
     */
    private function registrationPolicy(): ?array
    {
        $apiUrl = (string) ($this->config->get('module_tackquotes_api_url') ?: 'https://api.tackquote.com/v1');
        $apiKey = (string) $this->config->get('module_tackquotes_api_key');

        return RegistrationForm::cachedPolicy(
            $this->registry->get('cache'),
            $apiUrl,
            $apiKey,
            fn (): ?array => $this->apiClient($apiUrl, $apiKey)->withTimeout(5)->getRegistrationConfig()
        );
    }

    /** The store's own options and prices for lines from the size and color grid. */
    private function optionGrid(): OptionGrid
    {
        return new OptionGrid($this->registry, $this->apiClient(
            (string) $this->config->get('module_tackquotes_api_url'),
            (string) $this->config->get('module_tackquotes_api_key')
        ));
    }

    /**
     * Seam so the outbound request is assertable without a network call.
     *
     * The payload this controller builds IS the contract — CLAUDE.md's rule for connectors
     * is to assert on the request that goes out, not on a mocked response — and
     * `new ApiClient(...)` inline made that untestable. `integrations/opencart/tests/run.php`
     * overrides this to record the call. Nothing else should.
     */
    protected function apiClient(string $apiUrl, string $apiKey): ApiClient
    {
        return new ApiClient($apiUrl, $apiKey);
    }

    /**
     * One product on a quote request, priced in the currency the request names. In another
     * currency it goes without `externalProductId` (QuoteCurrency::isStorePrice()); TackQuote
     * still knows the product by its model, and by storeIds() for the order of the quote.
     *
     * @param array<string, mixed> $product
     * @param array<string, mixed> $row     OptionGrid::choose()
     *
     * @return array<string, mixed>
     */
    private function productLine(array $product, int $productId, int $quantity, array $row): array
    {
        $currency = new QuoteCurrency($this->registry);
        $line = [
            'sku' => (string) ($product['model'] ?? ''),
            'name' => (string) ($product['name'] ?? ('Product ' . $productId)),
            'quantity' => $quantity,
            'unitPrice' => $currency->price((float) ($product['price'] ?? 0)),
        ];

        // With options, the line says that none was chosen: its order would ask otherwise.
        $synced = $currency->isStorePrice() ? ['externalProductId' => (string) $productId] : [];

        return $line + $synced + ($synced && $row['choice'] === null ? [] : $this->optionGrid()->storeIds($productId, $row));
    }

    /**
     * Per-session submission throttle, mirroring the Magento module's SubmissionThrottle.
     *
     * Session-scoped rather than IP-scoped on purpose: OpenCart sits behind proxies and CDNs
     * often enough that `REMOTE_ADDR` is a shared address, and throttling by it would lock
     * out every shopper on one office network the moment a single buyer submitted twice.
     * This is abuse dampening, not access control — the API key and TackQuote's own limits
     * are the real boundary.
     */
    private function withinRateLimit(string $key = 'tackquote_submissions', int $most = self::THROTTLE_MAX_SUBMISSIONS): bool
    {
        $now = time();
        $window = $this->session->data[$key] ?? [];

        if (!is_array($window)) {
            $window = [];
        }

        $window = array_values(array_filter($window, static function ($stamp) use ($now) {
            return is_int($stamp) && ($now - $stamp) < self::THROTTLE_WINDOW_SECONDS;
        }));

        if (count($window) >= $most) {
            $this->session->data[$key] = $window;
            return false;
        }

        $window[] = $now;
        $this->session->data[$key] = $window;

        return true;
    }

    public function install(): void
    {
        // No per-instance config table rows required; connection settings
        // live in oc_setting (see admin controller install()/uninstall()).
    }

    public function uninstall(): void
    {
        // Handled by the admin controller's uninstall(), which owns the
        // shared `module_tackquotes` setting group.
    }
}
