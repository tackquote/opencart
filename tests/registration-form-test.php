<?php

/**
 * Lane n10 (GAPS 2026-12-24): the registration policy form (G3), the fixed shopper error
 * line (G4), the revoked-key flag (G5) and the lifecycle notices (G2).
 *
 * Required by tests/run.php after its harness (check(), assertSame(), makeController(),
 * makeStorefront(), RecordingApiClient, ScriptedApiClient).
 *
 * Mutations, each turns a check here red:
 *   R1 RegistrationForm::shopperError(): drop the status check, return $message at the end, or
 *      drop `$fields ||` -> "raw server text is never shown".
 *   R6 ApiClient::refusedFields(): return [] -> "which fields it refuses".
 *   R7 catalog send(): drop the log line -> "the log has the original".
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

check('shopper error: raw server text is never shown, and a question of the seller is', function () {
    $say = [
        'unavailable' => 'Later.', 'email' => 'Email?', 'check' => 'Check: %s.', 'company_only' => 'Company?', 'work_email' => 'Work email?',
        'labels' => ['firstName' => 'First name', 'phone' => 'Phone', 'company' => 'Details', 'customFields' => 'Details'],
    ];
    $shown = static fn (int $status, string $text, array $fields = []): string => RegistrationForm::shopperError(['status' => $status, 'code' => '', 'fields' => $fields], $text, $say);
    foreach ([400, 422] as $status) {
        assertSame('Email?', $shown($status, 'buyerEmail must be an email', ['buyerEmail']), 'email');
        assertSame('Check: First name, Phone.', $shown($status, 'x', ['phone', 'lineItems.0.name', 'firstName']), 'the fields by name');
        assertSame('Check: Details.', $shown($status, 'x', ['company.city', 'customFields']), 'once');
        assertSame('Later.', $shown($status, 'lineItems.0.name must be shorter than or equal to 500 characters', ['lineItems.0.name']), 'a line');
        assertSame('Later.', $shown($status, 'The widget is required.', ['lineItems']), 'a named field is never a sentence');
        foreach (['buyerEmail is required', 'Invalid tenant', 'Plan limit reached', '', str_repeat('Industry is required. ', 60)] as $raw) {
            assertSame('Later.', $shown($status, $raw), $raw);
        }
        foreach (['Industry is required.', 'Industry is required. Terms must be accepted.', 'Size must be one of: 1, 2.5.', 'Phone must be 255 characters or fewer.'] as $own) {
            assertSame($own, $shown($status, $own), $own);
        }
        assertSame('Company?', $shown($status, 'A company name is required to register, this store sells to businesses only.'), 'company');
        assertSame('Work email?', $shown($status, 'Please register with your company email address. Personal and temporary email providers are not accepted for company accounts.'), 'work email');
    }
    foreach ([0, 401, 403, 404, 429, 500, 503] as $status) {
        assertSame('Later.', $shown($status, 'Industry is required.', ['buyerEmail']), "status $status");
    }
    assertSame('Later.', RegistrationForm::shopperError(null, 'Industry is required.', $say), 'no answer');
});

check('an answer tells which fields it refuses, an older TackQuote\'s too', function () {
    $fields = static function (array $answer): array {
        $client = scripted([400, (string) json_encode($answer)]);
        $client->testConnection();

        return $client->lastFailure['fields'];
    };
    $texts = ['buyerEmail must be an email', 'lineItems.0.name must be shorter than or equal to 500 characters'];
    assertSame(['buyerEmail', 'lineItems.0.name'], $fields(['message' => $texts]), 'from the texts');
    assertSame(['phone'], $fields(['message' => $texts, 'fields' => [['field' => 'phone', 'message' => 'x']]]), 'named');
    assertSame([], $fields(['message' => 'Industry is required.']), 'a sentence');
});

check('catalog: the shopper reads the store\'s words and the log has the original', function () {
    $raw = 'lineItems.0.name must be shorter than or equal to 500 characters';
    foreach ([[['lineItems.0.name'], 'We could not send'], [['phone'], 'not valid: Phone.']] as [$fields, $expected]) {
        RecordingApiClient::$fail = [400, '', $raw, $fields];
        try {
            [$controller, $response] = makeStorefront(['email' => 'buyer@example.com', 'items' => [['product_id' => 42, 'quantity' => 1]]]);
            $controller->quoteList();
        } finally {
            RecordingApiClient::$fail = null;
        }
        $shown = json_decode($response->output, true)['error'] ?? '';
        assertTrue(strpos($shown, $expected) !== false && strpos($shown, 'lineItems') === false, $shown);
        assertTrue(strpos(implode($controller->log->lines), $raw) !== false, 'logged');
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
