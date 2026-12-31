<?php
/**
 * The size and color grid's requests, all POST and all JSON.
 *
 * Routes: extension/tack/option_grid.grid (what to draw), .check (price and check what is
 * typed) and .add (into the store's cart). The page that asks is drawn by
 * catalog/controller/event/quote.php; the answers come from system/library/option_grid.php.
 *
 * `add` does not go through `checkout/cart.add`, so the quote-only guard on that route
 * (catalog/controller/quotemode.php) does not see it: the library is told the mode and
 * refuses the cart itself.
 */

namespace Opencart\Catalog\Controller\Extension\Tack;

use Opencart\System\Engine\Controller;
use Opencart\System\Library\Extension\Tack\ApiClient;
use Opencart\System\Library\Extension\Tack\OptionGrid as Grid;
use Opencart\System\Library\Extension\Tack\RegistrationForm;

class OptionGrid extends Controller
{
    /** Seconds one call to TackQuote may take while a shopper waits. */
    private const TIMEOUT = 5;

    public function grid(): void
    {
        $this->answer(function (Grid $grid, array $product): ?array {
            $answer = $grid->describe($product);

            return $answer === null ? null : $answer + ['token' => $this->token()];
        });
    }

    public function check(): void
    {
        $this->answer(fn (Grid $grid, array $product): ?array => $grid->evaluate($product, $this->lines()));
    }

    public function add(): void
    {
        $token = (string) ($this->request->post['token'] ?? '');
        if ($token === '' || !hash_equals($this->token(), $token)) {
            // Another site's page cannot read the token, so it cannot fill this cart.
            $this->send(403, ['success' => false, 'code' => 'token']);

            return;
        }
        $lines = $this->lines();
        if (!$lines || count($lines) > Grid::MAX_LINES) {
            $this->send(400, ['success' => false, 'code' => 'lines']);

            return;
        }
        $this->answer(static fn (Grid $grid, array $product): ?array => $grid->add($product, $lines));
    }

    /**
     * Is the grid on at all: the module and the grid switched on, a key TackQuote accepts,
     * and a TackQuote that has the grid. Null otherwise.
     */
    public function ready(): ?Grid
    {
        $apiKey = (string) $this->config->get('module_tackquotes_api_key');
        if (!$this->config->get('module_tackquotes_status') || $apiKey === '' || !Grid::isEnabled($this->config)
            || RegistrationForm::keyRevoked($this->registry->get('cache'), $apiKey)) {
            return null;
        }
        $apiUrl = (string) ($this->config->get('module_tackquotes_api_url') ?: 'https://api.tackquote.com/v1');
        $grid = new Grid(
            $this->registry,
            $this->apiClient($apiUrl, $apiKey)->withTimeout(self::TIMEOUT),
            (new Quotemode($this->registry))->applies()
        );

        return $grid->isSupported() ? $grid : null;
    }

    /** Seam so the outbound request is assertable without a network call. */
    protected function apiClient(string $apiUrl, string $apiKey): ApiClient
    {
        return new ApiClient($apiUrl, $apiKey);
    }

    /** @param callable(Grid, array): ?array $question */
    private function answer(callable $question): void
    {
        if (($this->request->server['REQUEST_METHOD'] ?? '') !== 'POST') {
            $this->send(405, ['success' => false, 'code' => 'method']);

            return;
        }
        $grid = $this->ready();
        $product = $grid === null ? null : $grid->product((int) ($this->request->post['product_id'] ?? 0));
        $data = $product === null ? null : $question($grid, $product);
        if ($data === null) {
            $this->send(404, ['success' => false, 'code' => 'no_grid']);

            return;
        }
        $this->send(200, ['success' => true, 'data' => $data]);
    }

    /** @return array<string, int> */
    private function lines(): array
    {
        return Grid::parseLines($this->request->post['lines'] ?? '');
    }

    /** One secret for each session. */
    private function token(): string
    {
        if (empty($this->session->data['tackquote_grid_token'])) {
            $this->session->data['tackquote_grid_token'] = bin2hex(random_bytes(16));
        }

        return (string) $this->session->data['tackquote_grid_token'];
    }

    private function send(int $status, array $body): void
    {
        $reasons = [400 => 'Bad Request', 403 => 'Forbidden', 404 => 'Not Found', 405 => 'Method Not Allowed'];
        if (isset($reasons[$status])) {
            $this->response->addHeader(($this->request->server['SERVER_PROTOCOL'] ?? 'HTTP/1.1') . ' ' . $status . ' ' . $reasons[$status]);
        }
        $this->response->addHeader('Content-Type: application/json');
        $this->response->addHeader('Cache-Control: no-store');
        $this->response->setOutput((string) json_encode($body));
    }
}
