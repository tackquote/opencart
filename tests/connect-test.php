<?php
/**
 * "Connect with TackQuote" (1.5.0): the URL rules, start, the return, the exchange, the
 * admin actions and the static return page. Required from tests/run.php (uses its
 * check(), assertSame(), assertTrue(), makeController()).
 *
 * TackQuote's answers are scripted at the cURL seam (`transport()`), so JSON decoding and
 * every rule after it are the shipped code. The answer shapes are tack's
 * `/v1/storefront-connect/opencart/*` and `/v1/integrations/opencart/{ping,plugin-key/revoke}`
 * (apps/api/src/modules/integrations/opencart/connect/opencart-connect.service.ts,
 * storefront-connect/storefront-connect.flow.ts, opencart/opencart-plugin.controller.ts).
 *
 * Mutations (applied, red, restored):
 *   C1  finish() keeps the pending connect after a match            -> "a replayed return"
 *   C1b finish() spends the pending connect on a wrong state        -> "does NOT cancel"
 *   C11 return.html drops the `//` refusal or the origin prefix      -> "single-slash path" / "own origin"
 *   C2  verifierOf() compares the state with ===                    -> still green (timing only);
 *       verifierOf() skips the state compare                         -> "a wrong state"
 *   C3  consentHost() drops the app.tackquote.com rule               -> "consent URL table"
 *   C4  consentHost() drops the request-id compare                   -> "consent URL table"
 *   C5  adminFolder() accepts a nested admin path                    -> "admin folder table"
 *   C6  callback() saves with editValue-style write of the key only  -> "callback keeps every other setting"
 *   C7  disconnect() drops the quote-only refusal                    -> "disconnect is refused in quote-only mode"
 *   C8  revokeIfConnected() revokes a pasted key                     -> "a pasted key is only removed"
 *   C9  connect() drops the permission check                         -> "connect needs modify permission"
 *   C10 return.html builds the target from a `next` parameter        -> "return page builds the admin URL from its own location"
 */

declare(strict_types=1);

require_once $root . '/system/library/connect.php';

use Opencart\Admin\Controller\Extension\Tack\Module\Tackquotes as ConnectTackquotes;
use Opencart\System\Library\Extension\Tack\ApiClient as ConnectApiClient;
use Opencart\System\Library\Extension\Tack\Connect;

if (!defined('HTTP_SERVER')) {
    define('HTTP_SERVER', 'https://store.example/admin/');
}

const CT_TOKEN = '0123456789abcdef0123456789abcdef';
const CT_REQ = 'ocr_AAAAAAAAAAAAAAAAAAAAAA';
const CT_KEY = 'tack_sk_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

/** A client whose cURL call is scripted; records every call, its body and its headers. */
class ConnectScriptedClient extends ConnectApiClient
{
    /** @var array<string, array{error: string|null, status: int, body: string}> */
    public array $answers = [];

    /** @var array<int, array{call: string, body: array|null, headers: array<int, string>}> */
    public static array $log = [];

    public function key(): string
    {
        return $this->apiKey;
    }

    protected function transport(string $method, string $path, ?array $body = null, ?string $base = null): array
    {
        self::$log[] = ['call' => $method . ' ' . $path, 'body' => $body, 'headers' => $this->headers()];

        return $this->answers[$method . ' ' . $path] ?? ['error' => 'Connection error: timed out', 'status' => 0, 'body' => ''];
    }
}

/**
 * A Connect wired to scripted answers, keyed "METHOD path".
 *
 * @param array<string, array{0: int, 1: string}> $answers
 */
function ctFlow(array $answers, string $apiUrl = ''): Connect
{
    ConnectScriptedClient::$log = [];

    return new Connect($apiUrl, static function (string $key) use ($answers, $apiUrl): ConnectApiClient {
        $client = new ConnectScriptedClient($apiUrl !== '' ? $apiUrl : Connect::DEFAULT_API_BASE_URL, $key);
        foreach ($answers as $call => $a) {
            $client->answers[$call] = ['error' => null, 'status' => $a[0], 'body' => $a[1]];
        }

        return $client;
    });
}

function ctRequestAnswer(string $connectUrl = 'https://app.tackquote.com/auth/connect/opencart?request=' . CT_REQ): array
{
    return [201, (string) json_encode(['requestId' => CT_REQ, 'connectUrl' => $connectUrl, 'expiresIn' => 900])];
}

function ctStore(array $over = []): array
{
    return array_merge([
        'siteUrl' => 'https://store.example/',
        'adminUrl' => 'https://store.example/admin/',
        'userToken' => CT_TOKEN,
        'siteName' => 'Example Store',
        'platformVersion' => '4.1.0.4',
        'locale' => 'en-gb',
    ], $over);
}

/** Start a connect and return [session, state] where state is what TackQuote would send back. */
function ctStarted(): array
{
    $session = [];
    $flow = ctFlow(['POST /storefront-connect/opencart/requests' => ctRequestAnswer()]);
    $res = $flow->start($session, ctStore());
    assertTrue(isset($res['redirect']), 'start answered a redirect');
    $sent = ConnectScriptedClient::$log[0]['body'];

    return [$session, (string) $sent['state'], (string) $sent['codeChallenge']];
}

// ── URL rules ───────────────────────────────────────────────────────────────

check('connect: store URL rule is https, or http on a non-public host only', function () {
    $cases = [
        ['https://store.example/', true],
        ['http://store.example/', false],
        ['http://localhost/shop/', true],
        ['http://shop.test/', true],
        ['http://192.168.1.10/', true],
        ['http://8.8.8.8/', false],
        ['ftp://store.example/', false],
        ['not a url', false],
    ];
    foreach ($cases as [$url, $want]) {
        assertSame($want, Connect::isAllowedUrl($url), $url);
    }
});

check('connect: consent URL table (only TackQuote\'s OpenCart page for this request)', function () {
    $ok = 'https://app.tackquote.com/auth/connect/opencart?request=' . CT_REQ;
    $cases = [
        [$ok, CT_REQ, '', 'app.tackquote.com'],
        [$ok, CT_REQ, 'https://api.tackquote.com/v1', 'app.tackquote.com'],
        ['https://evil.example/auth/connect/opencart?request=' . CT_REQ, CT_REQ, '', ''],
        ['https://app.tackquote.com/auth/connect/magento?request=' . CT_REQ, CT_REQ, '', ''],
        [$ok, 'ocr_BBBBBBBBBBBBBBBBBBBBBB', '', ''],
        [$ok, 'mgr_AAAAAAAAAAAAAAAAAAAAAA', '', ''],
        ['http://app.tackquote.com/auth/connect/opencart?request=' . CT_REQ, CT_REQ, '', ''],
        [$ok . '#x', CT_REQ, '', ''],
        [$ok . '&next=https://evil.example', CT_REQ, '', ''],
        ['https://u:p@app.tackquote.com/auth/connect/opencart?request=' . CT_REQ, CT_REQ, '', ''],
        // A staging API: any https host, still the OpenCart page and this request.
        ['https://app.staging.example/auth/connect/opencart?request=' . CT_REQ, CT_REQ, 'https://api.staging.example/v1', 'app.staging.example'],
    ];
    foreach ($cases as [$url, $id, $api, $want]) {
        assertSame($want, Connect::consentHost($url, $id, $api), $url . ' / ' . $id);
    }
});

check('connect: admin folder table (one folder directly under the store)', function () {
    $cases = [
        ['https://store.example/', 'https://store.example/admin/', 'admin'],
        ['https://store.example/shop/', 'https://store.example/shop/secret_admin1/', 'secret_admin1'],
        ['https://store.example/', 'https://store.example/a/b/', ''],
        ['https://store.example/', 'https://admin.store.example/admin/', ''],
        ['https://store.example/', 'https://store.example:8443/admin/', ''],
        ['https://store.example/shop/', 'https://store.example/admin/', ''],
        ['https://store.example/', 'https://store.example/', ''],
    ];
    foreach ($cases as [$site, $admin, $want]) {
        assertSame($want, Connect::adminFolder($site, $admin), $site . ' + ' . $admin);
    }
    assertSame(
        'https://store.example/extension/tack/catalog/view/connect/return.html?admin=admin&user_token=' . CT_TOKEN,
        Connect::returnUrl('https://store.example/', 'admin', CT_TOKEN),
        'return URL'
    );
});

// ── Start ───────────────────────────────────────────────────────────────────

check('connect: start sends the store, the return page and an S256 challenge, with no key', function () {
    [$session, $state, $challenge] = ctStarted();
    $sent = ConnectScriptedClient::$log[0];
    assertSame('POST /storefront-connect/opencart/requests', $sent['call'], 'the request route');
    assertSame('https://store.example/', $sent['body']['siteUrl'], 'siteUrl');
    assertSame('https://store.example/admin/', $sent['body']['adminUrl'], 'adminUrl');
    assertSame(Connect::returnUrl('https://store.example/', 'admin', CT_TOKEN), $sent['body']['redirectUri'], 'redirectUri');
    assertSame('S256', $sent['body']['codeChallengeMethod'], 'method');
    assertSame(ConnectApiClient::VERSION, $sent['body']['pluginVersion'], 'plugin version');
    foreach ($sent['headers'] as $h) {
        assertTrue(stripos($h, 'Authorization') !== 0 && stripos($h, 'X-Api-Key') !== 0, 'no key header: ' . $h);
    }
    $pending = $session[Connect::SESSION_KEY];
    assertSame(Connect::challenge($pending['verifier']), $challenge, 'the challenge is S256 of the kept verifier');
    assertSame(hash('sha256', $state), $pending['state'], 'only the state hash is kept');
    assertTrue(preg_match(Connect::B64URL_43, $state) === 1, 'state shape');
});

check('connect: start refuses a public http store and an unusual admin, asking TackQuote nothing', function () {
    $session = [];
    $flow = ctFlow(['POST /storefront-connect/opencart/requests' => ctRequestAnswer()]);
    assertSame(['result' => Connect::START_HTTPS_REQUIRED], $flow->start($session, ctStore(['siteUrl' => 'http://store.example/'])), 'http');
    assertSame(['result' => Connect::START_ADMIN_SHAPE], $flow->start($session, ctStore(['adminUrl' => 'https://store.example/a/b/'])), 'nested admin');
    assertSame(['result' => Connect::START_ADMIN_SHAPE], $flow->start($session, ctStore(['userToken' => 'short'])), 'token shape');
    assertSame([], ConnectScriptedClient::$log, 'no call');
    assertSame([], $session, 'nothing kept');
});

check('connect: start refuses a consent URL that is not TackQuote\'s, keeping nothing', function () {
    $session = [];
    $flow = ctFlow(['POST /storefront-connect/opencart/requests' => ctRequestAnswer('https://evil.example/auth/connect/opencart?request=' . CT_REQ)]);
    assertSame(['result' => Connect::START_BAD_CONSENT_URL], $flow->start($session, ctStore()), 'refused');
    assertSame([], $session, 'nothing kept');
});

check('connect: start maps TackQuote failures (unreachable, 404, 429, 403, 400)', function () {
    $session = [];
    assertSame(Connect::FAIL_UNREACHABLE, ctFlow([])->start($session, ctStore())['result'], 'no answer');
    $map = [404 => Connect::FAIL_UNSUPPORTED, 429 => Connect::FAIL_BUSY, 503 => Connect::FAIL_BUSY, 403 => Connect::FAIL_PLAN, 400 => Connect::FAIL_REFUSED_START];
    foreach ($map as $status => $want) {
        $flow = ctFlow(['POST /storefront-connect/opencart/requests' => [$status, '{"message":"TackQuote said <b>no</b>"}']]);
        $res = $flow->start($session, ctStore());
        assertSame($want, $res['result'], 'HTTP ' . $status);
        assertTrue(strpos($res['detail'] ?? '', '<b>') === false, 'tags stripped');
    }
});

// ── Finish ──────────────────────────────────────────────────────────────────

function ctExchangeAnswers(): array
{
    return [
        'POST /storefront-connect/opencart/exchange' => [200, (string) json_encode(['apiKey' => CT_KEY, 'scopes' => ['quotes:write'], 'tenantName' => 'Acme <i>Ltd</i>'])],
        'GET /integrations/opencart/ping' => [200, '{"ok":true,"tenantId":"t","connectedVia":"connect","capabilities":["lifecycle","lifecycle_feedback","plugin_key_revoke"]}'],
    ];
}

check('connect: finish exchanges the code with the kept verifier and tests the new key', function () {
    [$session, $state] = ctStarted();
    $verifier = $session[Connect::SESSION_KEY]['verifier'];
    $code = str_repeat('c', 43);
    $res = ctFlow(ctExchangeAnswers())->finish($session, ['code' => $code, 'state' => $state], 'https://store.example/');
    assertSame(Connect::FINISH_CONNECTED, $res['result'], 'connected');
    assertSame(CT_KEY, $res['apiKey'], 'the key');
    assertSame('Acme Ltd', $res['workspace'], 'workspace name, tags stripped');
    $exchange = ConnectScriptedClient::$log[0];
    assertSame('POST /storefront-connect/opencart/exchange', $exchange['call'], 'exchange route');
    assertSame(['code' => $code, 'codeVerifier' => $verifier, 'siteUrl' => 'https://store.example/'], $exchange['body'], 'exchange body');
    assertSame('GET /integrations/opencart/ping', ConnectScriptedClient::$log[1]['call'], 'ping with the new key');
    assertTrue(in_array('X-Api-Key: ' . CT_KEY, ConnectScriptedClient::$log[1]['headers'], true), 'the ping presents the new key');
    assertTrue(!isset($session[Connect::SESSION_KEY]), 'the pending connect is spent');
});

check('connect: a replayed return finds nothing (taken once), and asks TackQuote nothing', function () {
    [$session, $state] = ctStarted();
    ctFlow(ctExchangeAnswers())->finish($session, ['code' => str_repeat('c', 43), 'state' => $state], 'https://store.example/');
    $again = ctFlow(ctExchangeAnswers())->finish($session, ['code' => str_repeat('c', 43), 'state' => $state], 'https://store.example/');
    assertSame(Connect::FINISH_UNVERIFIED, $again['result'], 'replay refused');
    assertSame([], ConnectScriptedClient::$log, 'no exchange on a replay');
});

check('connect: a wrong state is refused and does NOT cancel the connect in flight', function () {
    [$session, $state] = ctStarted();
    $res = ctFlow(ctExchangeAnswers())->finish($session, ['code' => str_repeat('c', 43), 'state' => str_repeat('s', 43)], 'https://store.example/');
    assertSame(Connect::FINISH_UNVERIFIED, $res['result'], 'refused');
    assertSame([], ConnectScriptedClient::$log, 'no exchange');
    assertTrue(isset($session[Connect::SESSION_KEY]), 'kept for the real return');
    $real = ctFlow(ctExchangeAnswers())->finish($session, ['code' => str_repeat('c', 43), 'state' => $state], 'https://store.example/');
    assertSame(Connect::FINISH_CONNECTED, $real['result'], 'the real return still finishes');
    assertTrue(!isset($session[Connect::SESSION_KEY]), 'spent by the match');
});

check('connect: an expired pending connect is refused', function () {
    [$session, $state] = ctStarted();
    $res = ctFlow(ctExchangeAnswers())->finish($session, ['code' => str_repeat('c', 43), 'state' => $state], 'https://store.example/', time() + Connect::TTL + 1);
    assertSame(Connect::FINISH_UNVERIFIED, $res['result'], 'expired');
});

check('connect: cancel, a foreign error and a malformed code exchange nothing', function () {
    foreach ([
        [['error' => 'access_denied'], Connect::FINISH_CANCELLED],
        [['error' => 'server_error'], Connect::FINISH_NOT_FINISHED],
        [['code' => 'short'], Connect::FINISH_NO_CODE],
    ] as [$extra, $want]) {
        [$session, $state] = ctStarted();
        $res = ctFlow(ctExchangeAnswers())->finish($session, $extra + ['state' => $state], 'https://store.example/');
        assertSame($want, $res['result'], json_encode($extra));
        assertSame([], ConnectScriptedClient::$log, 'no exchange');
    }
});

check('connect: a refused code and a key-less answer save nothing', function () {
    [$session, $state] = ctStarted();
    $res = ctFlow(['POST /storefront-connect/opencart/exchange' => [400, '{"error":"invalid_grant","message":"This connect code is invalid"}']])
        ->finish($session, ['code' => str_repeat('c', 43), 'state' => $state], 'https://store.example/');
    assertSame(Connect::FAIL_REFUSED_CODE, $res['result'], 'invalid_grant');
    assertTrue(!isset($res['apiKey']), 'no key');
    [$session, $state] = ctStarted();
    $res = ctFlow(['POST /storefront-connect/opencart/exchange' => [200, '{"apiKey":"<script>"}']])
        ->finish($session, ['code' => str_repeat('c', 43), 'state' => $state], 'https://store.example/');
    assertSame(Connect::FINISH_NO_KEY, $res['result'], 'unusable key');
});

check('connect: a key whose test fails is saved with a warning, never "connected"', function () {
    [$session, $state] = ctStarted();
    $answers = ctExchangeAnswers();
    $answers['GET /integrations/opencart/ping'] = [403, '{"message":"API call limit reached"}'];
    $res = ctFlow($answers)->finish($session, ['code' => str_repeat('c', 43), 'state' => $state], 'https://store.example/');
    assertSame(Connect::FINISH_CONNECTED_UNTESTED, $res['result'], 'untested');
    assertSame(CT_KEY, $res['apiKey'], 'still saved');
    assertSame('API call limit reached', $res['detail'], 'TackQuote\'s sentence');
});

// ── Disconnect (pure) ───────────────────────────────────────────────────────

check('connect: revokeIfConnected revokes a Connect key, and only that key', function () {
    $flow = ctFlow([
        'GET /integrations/opencart/ping' => [200, '{"ok":true,"connectedVia":"connect","capabilities":["plugin_key_revoke"]}'],
        'POST /integrations/opencart/plugin-key/revoke' => [204, ''],
    ]);
    assertSame('revoked', $flow->revokeIfConnected(CT_KEY), 'revoked');
    assertSame(['GET /integrations/opencart/ping', 'POST /integrations/opencart/plugin-key/revoke'], array_column(ConnectScriptedClient::$log, 'call'), 'calls');
    assertTrue(in_array('X-Api-Key: ' . CT_KEY, ConnectScriptedClient::$log[1]['headers'], true), 'the revoke presents the saved key');
});

check('connect: a pasted key is only removed (no revoke call)', function () {
    $flow = ctFlow(['GET /integrations/opencart/ping' => [200, '{"ok":true,"connectedVia":"api_key","capabilities":["plugin_key_revoke"]}']]);
    assertSame('pasted', $flow->revokeIfConnected(CT_KEY), 'pasted');
    assertSame(['GET /integrations/opencart/ping'], array_column(ConnectScriptedClient::$log, 'call'), 'no revoke');
});

check('connect: an older TackQuote (no connectedVia, no capability) or no answer is "unconfirmed"', function () {
    assertSame('unconfirmed', ctFlow(['GET /integrations/opencart/ping' => [200, '{"ok":true}']])->revokeIfConnected(CT_KEY), 'old server');
    assertSame(['GET /integrations/opencart/ping'], array_column(ConnectScriptedClient::$log, 'call'), 'no revoke without the capability');
    assertSame('unconfirmed', ctFlow([])->revokeIfConnected(CT_KEY), 'no answer');
});

// ── Admin actions ───────────────────────────────────────────────────────────

/** The admin controller with its Connect flow scripted. */
class ScriptedConnectTackquotes extends ConnectTackquotes
{
    /** @var array<string, array{0: int, 1: string}> */
    public static array $answers = [];

    protected function connectFlow(): Connect
    {
        return ctFlow(self::$answers);
    }
}

function ctController(array $granted, array $config = [], array $get = []): array
{
    ConnectScriptedClient::$log = [];
    [$controller, $response, $setting] = makeController($granted, [], $config, ScriptedConnectTackquotes::class);
    $registry = (new ReflectionProperty($controller, 'registry'))->getValue($controller);
    $registry->get('session')->data['user_token'] = CT_TOKEN;
    $registry->get('request')->get = $get;

    return [$controller, $response, $setting, $registry];
}

const CT_MODIFY = ['modify:extension/tack/module/tackquotes'];

check('connect needs modify permission and then answers the consent URL as JSON', function () {
    ScriptedConnectTackquotes::$answers = ['POST /storefront-connect/opencart/requests' => ctRequestAnswer()];
    [$controller, $response] = ctController([]);
    $controller->connect();
    $json = decodeJson($response);
    assertTrue(isset($json['error']) && !isset($json['redirect']), 'refused without permission');
    assertSame([], ConnectScriptedClient::$log, 'TackQuote not asked');

    [$controller, $response, , $registry] = ctController(CT_MODIFY);
    $controller->connect();
    $json = decodeJson($response);
    assertSame('https://app.tackquote.com/auth/connect/opencart?request=' . CT_REQ, $json['redirect'] ?? null, 'redirect');
    assertTrue(isset($registry->get('session')->data[Connect::SESSION_KEY]), 'pending kept in the admin session');
    assertTrue(in_array('Cache-Control: no-store', $response->headers, true), 'no-store');
});

check('callback saves the key, keeps every other setting, and redirects with a one-time notice', function () {
    ScriptedConnectTackquotes::$answers = ['POST /storefront-connect/opencart/requests' => ctRequestAnswer()];
    [$controller, , $setting, $registry] = ctController(CT_MODIFY);
    $setting->stored['module_tackquotes'] = ['module_tackquotes_status' => 1, 'module_tackquotes_connector_token' => 'feed', 'module_tackquotes_api_url' => 'https://api.tackquote.com/v1'];
    $controller->connect();
    $state = (string) ConnectScriptedClient::$log[0]['body']['state'];
    $session = $registry->get('session');

    ScriptedConnectTackquotes::$answers = ctExchangeAnswers();
    [$cb, $response, , $cbRegistry] = ctController(CT_MODIFY, [], ['code' => str_repeat('c', 43), 'state' => $state]);
    $cbRegistry->set('session', $session);
    $cbRegistry->set('model_setting_setting', $setting);
    $cb->callback();
    $stored = $setting->stored['module_tackquotes'];
    assertSame(CT_KEY, $stored['module_tackquotes_api_key'], 'key saved where a pasted key lives');
    assertSame('feed', $stored['module_tackquotes_connector_token'], 'feed token kept');
    assertSame(1, $stored['module_tackquotes_status'], 'status kept');
    $last = end($setting->writes);
    assertTrue(array_key_exists('module_tackquotes_connector_token', $last['values']), 'the whole group is written (editSetting replaces it)');
    assertTrue(strpos((string) $response->redirect, 'route=extension/tack/module/tackquotes&user_token=' . CT_TOKEN) !== false, 'back to the settings page');
    $notice = $session->data['tackquote_connect_notice'];
    assertSame('success', $notice['type'], 'success notice');
    assertTrue(strpos($notice['text'], 'Acme Ltd') !== false, $notice['text']);
});

check('callback without permission saves nothing and asks TackQuote nothing', function () {
    ScriptedConnectTackquotes::$answers = ctExchangeAnswers();
    [$cb, $response, $setting, $registry] = ctController([], [], ['code' => str_repeat('c', 43), 'state' => str_repeat('s', 43)]);
    $cb->callback();
    assertSame([], $setting->writes, 'nothing written');
    assertSame([], ConnectScriptedClient::$log, 'no exchange');
    assertSame('danger', $registry->get('session')->data['tackquote_connect_notice']['type'], 'error notice');
});

check('disconnect is refused in quote-only mode, and the key stays', function () {
    ScriptedConnectTackquotes::$answers = [];
    [$controller, $response, $setting] = ctController(CT_MODIFY, ['module_tackquotes_api_key' => CT_KEY, 'module_tackquotes_quote_only' => 1]);
    $controller->disconnect();
    $json = decodeJson($response);
    assertTrue(isset($json['error']), 'refused');
    assertSame([], $setting->writes, 'nothing written');
    assertSame([], ConnectScriptedClient::$log, 'nothing revoked');
});

check('disconnect revokes a Connect key and clears it from the store', function () {
    ScriptedConnectTackquotes::$answers = [
        'GET /integrations/opencart/ping' => [200, '{"ok":true,"connectedVia":"connect","capabilities":["plugin_key_revoke"]}'],
        'POST /integrations/opencart/plugin-key/revoke' => [204, ''],
    ];
    [$controller, $response, $setting] = ctController(CT_MODIFY, ['module_tackquotes_api_key' => CT_KEY]);
    $controller->disconnect();
    $json = decodeJson($response);
    assertTrue(isset($json['success']) && strpos($json['success'], 'revoked') !== false, (string) json_encode($json));
    assertSame('', $setting->stored['module_tackquotes']['module_tackquotes_api_key'], 'cleared');
});

check('the settings page shows the Connect notice once, and builds both Connect URLs', function () {
    [$controller, , , $registry] = ctController(CT_MODIFY);
    $registry->get('session')->data['tackquote_connect_notice'] = ['type' => 'success', 'text' => 'Connected'];
    $controller->index();
    $data = $registry->get('load')->viewData;
    assertSame(['type' => 'success', 'text' => 'Connected'], $data['connect_notice'], 'notice reached the view');
    assertTrue(!isset($registry->get('session')->data['tackquote_connect_notice']), 'shown once');
    assertTrue(strpos($data['connect_action'], 'tackquotes.connect') !== false, 'connect URL');
    assertTrue(strpos($data['disconnect_action'], 'tackquotes.disconnect') !== false, 'disconnect URL');
});

check('every Connect outcome has its own sentence in the language file', function () {
    $_ = [];
    require dirname(__DIR__) . '/admin/language/en-gb/module/tackquotes.php';
    $ref = new ReflectionClass(Connect::class);
    foreach ($ref->getConstants() as $name => $value) {
        if (preg_match('/^(START|FINISH|FAIL)_/', $name)) {
            assertTrue(isset($_['text_connect_' . $value]), 'text_connect_' . $value);
        }
    }
    assertTrue(isset($_['text_connect_connected_workspace']), 'workspace variant');
});

// ── The static return page ──────────────────────────────────────────────────

check('return page builds the admin URL from its own location and shape-checked values only', function () use ($root) {
    $html = (string) file_get_contents($root . '/catalog/view/connect/return.html');
    assertTrue(strpos($html, "var base = path.replace(tail, '');") !== false, 'the base is this page\'s own path');
    assertTrue(strpos($html, 'var target = window.location.origin + base') !== false, 'the target is on this page\'s own origin');
    assertTrue(strpos($html, "path.indexOf('//') === -1") !== false, 'a // path is refused');
    assertTrue(strpos($html, '/^\\/(?:[^/]+\\/)*$/.test(base)') !== false, 'the base must be a single-slash path');
    assertTrue(strpos($html, 'route=extension/tack/module/tackquotes.callback') !== false, 'the callback route');
    assertTrue(strpos($html, Connect::CALLBACK_ROUTE) !== false, 'same route as Connect::CALLBACK_ROUTE');
    assertTrue(strpos($html, 'window.location.replace(target)') !== false, 'replace, not a history entry');
    foreach (['/^[A-Za-z0-9_-]{1,64}$/', '/^[0-9a-f]{32}$/', '/^[A-Za-z0-9_-]{43}$/'] as $rule) {
        assertTrue(strpos($html, $rule) !== false, 'checks ' . $rule);
    }
    foreach (['innerHTML', 'document.write', "params.get('next')", "params.get('redirect')", 'eval('] as $banned) {
        assertTrue(strpos($html, $banned) === false, 'no ' . $banned);
    }
    assertTrue(strpos($html, '<meta name="referrer" content="no-referrer">') !== false, 'no referrer');
    assertSame(
        'extension/tack/catalog/view/connect/return.html',
        Connect::RETURN_PAGE,
        'the page sits where Connect::RETURN_PAGE says (tack OPENCART_CONNECT_RETURN_TAIL)'
    );
});
