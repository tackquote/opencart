<?php

/**
 * Lane n10 (GAPS 2026-12-24): the registration policy form (G3), the fixed shopper error
 * line (G4), the revoked-key flag (G5) and the lifecycle notices (G2).
 *
 * Required by tests/run.php after its harness (check(), assertSame(), makeController(),
 * makeStorefront(), RecordingApiClient, ScriptedApiClient).
 *
 * Mutations, each turns a check here red:
 *   R1 RegistrationForm::shopperError(): pass the server message for every status
 *      -> "a 401/403/5xx shows the fixed line".
 *   R2 RegistrationForm::collect(): read every posted key, not only the policy's
 *      -> "a crafted post cannot add a field".
 *   R3 catalog send(): drop markKeyRevoked() -> "a 401 api_key_invalid hides the buttons".
 *   R4 admin save(): drop the status comparison -> "saving without a status change sends nothing".
 *   R5 ApiClient::notifyLifecycle(): drop the capability check -> "an older TackQuote is not asked".
 */

use Opencart\System\Library\Extension\Tack\RegistrationForm;

class RegTestCache
{
    /** @var array<string, mixed> */
    public array $data = [];

    public function get(string $key)
    {
        return $this->data[$key] ?? null;
    }

    public function set(string $key, $value, int $expire = 0): void
    {
        $this->data[$key] = $value;
    }

    public function delete(string $key): void
    {
        unset($this->data[$key]);
    }
}

const REG_POLICY = [
    'tenantName' => 'Acme',
    'mode' => 'both',
    'allowCompany' => true,
    'allowIndividual' => true,
    'requiredCompanyFields' => ['taxRegistrationNumber', 'notAField'],
    'companyFieldLabels' => ['taxRegistrationNumber' => 'Tax / VAT registration number'],
    'customFields' => [
        ['key' => 'industry', 'label' => 'Industry <b>', 'type' => 'select', 'required' => true, 'options' => ['Retail', 'Trade'], 'appliesTo' => 'both'],
        ['key' => 'terms', 'label' => 'I accept', 'type' => 'checkbox', 'required' => true, 'options' => [], 'appliesTo' => 'company'],
        ['key' => 'bad key!', 'label' => 'x', 'type' => 'text', 'required' => false, 'options' => [], 'appliesTo' => 'both'],
    ],
    'hiddenFields' => ['buyer' => [], 'company' => []],
];

check('registration form: no policy (older TackQuote) renders and sends nothing extra', function () {
    assertSame([], RegistrationForm::fields(null), 'fields');
    assertSame('', RegistrationForm::html(null), 'html');
    assertSame([], RegistrationForm::collect(null, ['taxRegistrationNumber' => 'X'], ['industry' => 'Retail'], true), 'collect');
});

check('registration form: renders the required company field and the valid questions, escaped', function () {
    $fields = RegistrationForm::fields(REG_POLICY);
    assertSame(['taxRegistrationNumber', 'industry', 'terms'], array_column($fields, 'key'), 'keys (unknown company key and bad custom key dropped)');
    $html = RegistrationForm::html(REG_POLICY);
    assertTrue(strpos($html, 'Industry &lt;b&gt;') !== false, 'label escaped');
    assertTrue(strpos($html, 'name="tq_company[taxRegistrationNumber]"') !== false, 'company field name');
    assertTrue(strpos($html, 'data-tq-applies="company"') !== false, 'company-only wrapper marked');
});

check('registration form: a crafted post cannot add a field, and empty answers are omitted', function () {
    $out = RegistrationForm::collect(
        REG_POLICY,
        ['taxRegistrationNumber' => ' GB123 ', 'website' => 'https://evil.test'],
        ['industry' => 'Trade', 'injected' => 'x', 'terms' => 'on'],
        true
    );
    assertSame(['taxRegistrationNumber' => 'GB123'], $out['company'] ?? null, 'company answers');
    assertSame(['industry' => 'Trade', 'terms' => true], $out['customFields'] ?? null, 'custom answers');
    $individual = RegistrationForm::collect(REG_POLICY, ['taxRegistrationNumber' => 'GB123'], ['industry' => ''], false);
    assertSame([], $individual, 'an individual request sends no company detail and no empty answer');
});

check('shopper error: 400/422 pass the server message; a 401/403/5xx shows the fixed line', function () {
    $fixed = 'We could not send your quote request right now.';
    assertSame('Tax number is required.', RegistrationForm::shopperError(['status' => 422, 'code' => ''], 'Tax number is required.', $fixed), '422');
    assertSame('Bad email.', RegistrationForm::shopperError(['status' => 400, 'code' => ''], 'Bad email.', $fixed), '400');
    foreach ([0, 401, 403, 404, 429, 500, 503] as $status) {
        assertSame($fixed, RegistrationForm::shopperError(['status' => $status, 'code' => ''], 'Plan limit reached for tenant', $fixed), "status $status");
    }
});

check('catalog: the policy answers reach the quote request as company and customFields', function () {
    RecordingApiClient::$policy = REG_POLICY;
    RecordingApiClient::$fail = null;
    try {
        [$controller] = makeStorefront([
            'email' => 'buyer@example.com',
            'company' => 'Acme Trading',
            'items' => [['product_id' => 42, 'quantity' => 2]],
            'tq_company' => ['taxRegistrationNumber' => 'GB123'],
            'tq_custom' => ['industry' => 'Retail', 'sneaky' => 'x'],
        ]);
        $controller->quoteList();
        $payload = sentPayload();
        assertSame(['taxRegistrationNumber' => 'GB123'], $payload['company'] ?? null, 'company');
        assertSame(['industry' => 'Retail', 'terms' => false], $payload['customFields'] ?? null, 'customFields');
    } finally {
        RecordingApiClient::$policy = null;
    }
});

check('catalog: a 401 api_key_invalid hides the buttons and shows the fixed line', function () {
    RecordingApiClient::$fail = [401, 'api_key_invalid', 'Invalid or revoked API key'];
    try {
        $cache = new RegTestCache();
        [$controller, $response] = makeStorefront([
            'email' => 'buyer@example.com',
            'items' => [['product_id' => 42, 'quantity' => 1]],
        ], $cache);
        $controller->quoteList();
        $json = json_decode($response->output, true);
        assertTrue(strpos((string) ($json['error'] ?? ''), 'revoked') === false, 'no key message to the shopper');
        assertTrue(RegistrationForm::keyRevoked($cache, 'sk_live_storefront'), 'flag cached');
        RegistrationForm::clearKeyRevoked($cache, 'sk_live_storefront');
        assertTrue(!RegistrationForm::keyRevoked($cache, 'sk_live_storefront'), 'a successful test clears it');
    } finally {
        RecordingApiClient::$fail = null;
    }
});

check('catalog: a 422 passes TackQuote\'s message through, and does not flag the key', function () {
    RecordingApiClient::$fail = [422, '', 'Tax / VAT registration number is required.'];
    try {
        $cache = new RegTestCache();
        [$controller, $response] = makeStorefront([
            'email' => 'buyer@example.com',
            'items' => [['product_id' => 42, 'quantity' => 1]],
        ], $cache);
        $controller->quoteList();
        $json = json_decode($response->output, true);
        assertSame('Tax / VAT registration number is required.', $json['error'] ?? null, 'message');
        // The cache legitimately holds the fetched registration policy (null here, kept for
        // the TTL); what must be absent is the revoked-key flag.
        assertTrue(!RegistrationForm::keyRevoked($cache, 'sk_live_storefront'), 'no flag');
        assertSame([], array_values(array_filter(
            array_keys($cache->data),
            fn (string $k): bool => strpos($k, 'tackquotes_revoked_') === 0
        )), 'no revoked-key entry of any key');
    } finally {
        RecordingApiClient::$fail = null;
    }
});

check('admin: enabling and disabling send one lifecycle notice each; saving without a status change sends nothing', function () {
    $post = ['module_tackquotes_api_url' => 'https://api.tackquote.com/v1', 'module_tackquotes_status' => 1];
    QuietTackquotes::$lifecycle = [];
    [$controller] = makeController(['modify:' . ROUTE], $post, ['module_tackquotes_api_key' => 'sk_live', 'module_tackquotes_status' => 0]);
    $controller->save();
    assertSame(['activated'], QuietTackquotes::$lifecycle, 'enable');

    QuietTackquotes::$lifecycle = [];
    [$controller] = makeController(['modify:' . ROUTE], ['module_tackquotes_status' => 0] + $post, ['module_tackquotes_api_key' => 'sk_live', 'module_tackquotes_status' => 1]);
    $controller->save();
    assertSame(['deactivated'], QuietTackquotes::$lifecycle, 'disable');

    QuietTackquotes::$lifecycle = [];
    [$controller] = makeController(['modify:' . ROUTE], $post, ['module_tackquotes_api_key' => 'sk_live', 'module_tackquotes_status' => 1]);
    $controller->save();
    assertSame([], QuietTackquotes::$lifecycle, 'no change');
});

check('client: lifecycle is POSTed with {event, pluginVersion}; an older TackQuote is not asked', function () {
    $client = scripted([200, '{"ok":true}'], null, 'https://api.tackquote.com/v1', [
        '/integrations/opencart/plugin-lifecycle' => [200, '{"ok":true,"recorded":true}'],
    ]);
    assertTrue($client->notifyLifecycle('uninstalled', ['lifecycle']), 'sent');
    assertSame(['POST /integrations/opencart/plugin-lifecycle'], $client->paths, 'one call');

    $older = scripted([200, '{"ok":true}']);
    assertTrue(!$older->notifyLifecycle('uninstalled', ['quotes']), 'capability missing');
    assertSame([], $older->paths, 'no call to a server without the route');
    assertTrue(!$older->notifyLifecycle('exploded', null), 'unknown event refused');
});

check('each time the module is on a page its form gets ids of its own', function () {
    [$controller] = makeStorefront([], new RegTestCache());
    $controller->config->set('module_tackquotes_status', 1);
    $controller->request->get['product_id'] = 42;
    $controller->index();
    $controller->index();
    $ids = array_map(static fn (array $call): string => $call['data']['tackquote_uid'] ?? '', $controller->load->viewCalls);
    assertTrue(count($ids) === 2 && $ids[0] !== $ids[1] && $ids[0] !== '' && $ids[1] !== '', json_encode($ids));
    assertTrue(strpos(implode(' ', $ids), 'tackquote-list') === false, 'not the quote list\'s');
});
