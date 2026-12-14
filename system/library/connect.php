<?php
/**
 * "Connect with TackQuote" for the OpenCart extension: connect this store by
 * signing in to TackQuote and approving, instead of copying an API key (new in
 * 1.5.0). The OpenCart twin of the Magento module's `Model/Connect/ConnectService`
 * and the WooCommerce plugin's `Tack_Connect`. The TackQuote half is tack
 * `apps/api/src/modules/integrations/opencart/connect/` on the shared
 * `storefront-connect` flow (`/v1/storefront-connect/opencart/*`).
 *
 *   1. start    (admin POST `…tackquotes.connect`, user_token + `modify` permission)
 *               The store must be https (http only on a development host). A PKCE
 *               verifier and a random `state` are made; TackQuote is asked, server
 *               to server, to open a connect request naming this store, its admin,
 *               the return page and the verifier's S256 challenge. The verifier and
 *               the state's SHA-256 are kept in THIS ADMIN'S SESSION for 15 minutes
 *               (never in the browser); the browser is sent to the consent URL
 *               TackQuote answered with, after consentHost() accepted it.
 *   2. consent  On TackQuote the admin signs in (or creates a workspace) and approves
 *               or cancels. TackQuote sends the browser to the extension's static
 *               return page (`catalog/view/connect/return.html`) with a one-time
 *               `code` (or `error=access_denied`) and the `state` unchanged.
 *   3. bounce   That page forwards, from this store's own origin, to the admin
 *               callback. WHY: OpenCart 4.1 ships its session cookie as
 *               SameSite=Strict and shares it between admin and storefront
 *               (`OCSESSID`, path `/`; system/config/default.php and
 *               install/opencart-en-gb.sql of 4.1.0.4), so a navigation that starts
 *               on tackquote.com arrives with no session: the admin would answer the
 *               login page and a new cookie would log the merchant out. A static
 *               file starts no PHP session; its forward is same-site, so the admin
 *               cookie goes with it.
 *   4. finish   (admin GET `…tackquotes.callback`, user_token + `modify` permission)
 *               The pending connect of this session is TAKEN once and the state
 *               compared in constant time; only then is the code exchanged, server
 *               to server, with the verifier, for an API key, which is stored where
 *               a pasted key is and tested.
 *
 * Disconnect revokes the key in TackQuote when Connect issued it (TackQuote says so
 * in `ping`'s `connectedVia`), then removes it from this store. A pasted key keeps
 * working exactly as before; this only adds a second way in. Never reports a
 * success it did not get, and never logs or prints a key, a code or a verifier.
 *
 * Pure: no OpenCart object is touched here. The controller passes the session
 * array by reference and maps each result code to a language string, so the whole
 * flow runs in tests/connect-test.php with a scripted transport.
 */

namespace Opencart\System\Library\Extension\Tack;

class Connect
{
    public const PATH_REQUESTS = '/storefront-connect/opencart/requests';
    public const PATH_EXCHANGE = '/storefront-connect/opencart/exchange';
    public const PATH_PING = '/integrations/opencart/ping';
    public const PATH_REVOKE = '/integrations/opencart/plugin-key/revoke';

    /** The default API base URL (the settings form's default). */
    public const DEFAULT_API_BASE_URL = 'https://api.tackquote.com/v1';

    /** Consent-page host for the default API base URL. */
    public const DEFAULT_CONNECT_HOST = 'app.tackquote.com';

    /** The consent page path TackQuote answers with (tack `OPENCART_CONNECT_PLATFORM.consentPath`). */
    public const CONSENT_PATH_SUFFIX = '/auth/connect/opencart';

    /** An OpenCart connect request id (tack `OPENCART_CONNECT_STORE`, prefix `ocr_`). */
    public const REQUEST_ID = '/^ocr_[A-Za-z0-9_-]{22}$/D';

    /** A verifier, a code, and the state this extension sends: 32 random bytes, base64url. */
    public const B64URL_43 = '/^[A-Za-z0-9_-]{43}$/D';

    /** The static return page, relative to the store base URL (HTTP_CATALOG). */
    public const RETURN_PAGE = 'extension/tack/catalog/view/connect/return.html';

    /** The admin route the return page forwards to. */
    public const CALLBACK_ROUTE = 'extension/tack/module/tackquotes.callback';

    /** Session key of the pending connect. */
    public const SESSION_KEY = 'tackquote_connect_pending';

    /** Seconds a started connect stays usable (TackQuote keeps its request as long). */
    public const TTL = 900;

    /** Capability `ping` lists when the revoke route exists (tack `PLUGIN_KEY_REVOKE_CAPABILITY`). */
    public const CAPABILITY_REVOKE = 'plugin_key_revoke';

    // Result codes the controller maps to language strings.
    public const START_HTTPS_REQUIRED = 'https_required';
    public const START_ADMIN_SHAPE = 'admin_shape';
    public const START_BAD_CONSENT_URL = 'bad_consent_url';
    public const FINISH_CONNECTED = 'connected';
    public const FINISH_CONNECTED_UNTESTED = 'connected_untested';
    public const FINISH_CANCELLED = 'cancelled';
    public const FINISH_UNVERIFIED = 'unverified';
    public const FINISH_NOT_FINISHED = 'not_finished';
    public const FINISH_NO_CODE = 'no_code';
    public const FINISH_NO_KEY = 'no_key';
    public const FAIL_UNREACHABLE = 'unreachable';
    public const FAIL_UNSUPPORTED = 'unsupported';
    public const FAIL_BUSY = 'busy';
    public const FAIL_PLAN = 'plan';
    public const FAIL_REFUSED_START = 'refused_start';
    public const FAIL_REFUSED_CODE = 'refused_code';

    private const NON_PUBLIC_SUFFIXES = ['.local', '.localhost', '.test', '.internal'];

    /** @var string */
    private string $apiBaseUrl;

    /** @var callable(string): ApiClient */
    private $clientFactory;

    /**
     * @param string   $apiBaseUrl    The saved TackQuote API URL ('' = the default).
     * @param callable $clientFactory fn(string $apiKey): ApiClient; '' = no key (the connect calls).
     */
    public function __construct(string $apiBaseUrl, callable $clientFactory)
    {
        $api = rtrim(trim($apiBaseUrl), '/');
        $this->apiBaseUrl = $api !== '' ? $api : self::DEFAULT_API_BASE_URL;
        $this->clientFactory = $clientFactory;
    }

    // ── URL rules (pure) ────────────────────────────────────────────────────

    /**
     * Localhost, a single-label name, a .local/.localhost/.test/.internal name, or an IP
     * literal in private or reserved space. The rule TackQuote applies again
     * (tack `storefront-connect-site.ts` `isNonPublicStoreHost`).
     */
    public static function isNonPublicHost(string $host): bool
    {
        $host = rtrim(strtolower(trim($host, " \t\n\r\0\x0B[]")), '.');
        if ($host === '') {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
        }
        if ($host === 'localhost' || strpos($host, '.') === false) {
            return true;
        }
        foreach (self::NON_PUBLIC_SUFFIXES as $suffix) {
            if (substr($host, -strlen($suffix)) === $suffix) {
                return true;
            }
        }

        return false;
    }

    /** https, or http on a non-public host. */
    public static function isAllowedUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme === 'https') {
            return true;
        }

        return $scheme === 'http' && self::isNonPublicHost((string) $parts['host']);
    }

    /**
     * The host of the consent page TackQuote answered with, or '' when the browser must
     * not be sent there: https (http only on a dev host), app.tackquote.com when the API
     * URL is the default one, the OpenCart consent path, and the request id TackQuote
     * just issued. A tampered answer cannot turn the button into an open redirect.
     */
    public static function consentHost(string $connectUrl, string $requestId, string $apiBaseUrl): string
    {
        if (!preg_match(self::REQUEST_ID, $requestId)) {
            return '';
        }
        $parts = parse_url($connectUrl);
        if (!is_array($parts) || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return '';
        }
        if (!self::isAllowedUrl($connectUrl)) {
            return '';
        }
        $host = strtolower((string) $parts['host']);
        $api = rtrim(trim($apiBaseUrl), '/');
        if (($api === '' || $api === self::DEFAULT_API_BASE_URL) && $host !== self::DEFAULT_CONNECT_HOST) {
            return '';
        }
        $path = (string) ($parts['path'] ?? '');
        if (substr($path, -strlen(self::CONSENT_PATH_SUFFIX)) !== self::CONSENT_PATH_SUFFIX) {
            return '';
        }
        $query = [];
        parse_str((string) ($parts['query'] ?? ''), $query);
        if (($query['request'] ?? '') !== $requestId || count($query) !== 1) {
            return '';
        }

        return $host;
    }

    /**
     * The admin folder's name from the admin base URL (HTTP_SERVER in the admin
     * config), or '' when the admin is not one folder directly under the store
     * (TackQuote accepts only that shape, `admin=<one segment>`).
     */
    public static function adminFolder(string $siteUrl, string $adminUrl): string
    {
        $site = parse_url($siteUrl);
        $admin = parse_url($adminUrl);
        if (!is_array($site) || !is_array($admin) || empty($site['host']) || empty($admin['host'])) {
            return '';
        }
        if (strtolower((string) $site['host']) !== strtolower((string) $admin['host'])
            || (int) ($site['port'] ?? 0) !== (int) ($admin['port'] ?? 0)) {
            return '';
        }
        $sitePath = rtrim((string) ($site['path'] ?? ''), '/') . '/';
        $adminPath = rtrim((string) ($admin['path'] ?? ''), '/');
        if (strpos($adminPath . '/', $sitePath) !== 0) {
            return '';
        }
        $folder = substr($adminPath, strlen($sitePath));

        return preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $folder) ? $folder : '';
    }

    /** The return page URL TackQuote sends the browser to (validated again there). */
    public static function returnUrl(string $siteUrl, string $adminFolder, string $userToken): string
    {
        return rtrim($siteUrl, '/') . '/' . self::RETURN_PAGE
            . '?admin=' . rawurlencode($adminFolder) . '&user_token=' . rawurlencode($userToken);
    }

    // ── 1. Start ────────────────────────────────────────────────────────────

    /**
     * Open a connect request with TackQuote.
     *
     * @param array $session The admin session data, by reference (the pending connect goes here).
     * @param array $store   {siteUrl, adminUrl, userToken, siteName, platformVersion, locale}
     *
     * @return array{redirect: string}|array{result: string, detail?: string}
     */
    public function start(array &$session, array $store, ?int $now = null): array
    {
        $now = $now ?? time();
        $siteUrl = (string) ($store['siteUrl'] ?? '');
        $adminUrl = (string) ($store['adminUrl'] ?? '');
        if (!self::isAllowedUrl($siteUrl)) {
            return ['result' => self::START_HTTPS_REQUIRED];
        }
        $folder = self::adminFolder($siteUrl, $adminUrl);
        $userToken = (string) ($store['userToken'] ?? '');
        if ($folder === '' || !preg_match('/^[0-9a-f]{32}$/D', $userToken)) {
            return ['result' => self::START_ADMIN_SHAPE];
        }

        $verifier = self::b64url(random_bytes(32));
        $state = self::b64url(random_bytes(32));
        $body = array_filter([
            'siteUrl' => $siteUrl,
            'adminUrl' => $adminUrl,
            'redirectUri' => self::returnUrl($siteUrl, $folder, $userToken),
            'state' => $state,
            'codeChallenge' => self::challenge($verifier),
            'codeChallengeMethod' => 'S256',
            'siteName' => self::clip((string) ($store['siteName'] ?? ''), 120),
            'pluginVersion' => ApiClient::VERSION,
            'platformVersion' => self::clip((string) ($store['platformVersion'] ?? ''), 32),
            'locale' => self::clip((string) ($store['locale'] ?? ''), 20),
        ], static function ($value): bool {
            return $value !== '';
        });

        $answer = $this->client('')->connectCall('POST', self::PATH_REQUESTS, $body);
        if ($answer['status'] < 200 || $answer['status'] >= 300) {
            return $this->failure($answer, 'start');
        }
        $requestId = is_string($answer['data']['requestId'] ?? null) ? $answer['data']['requestId'] : '';
        $connectUrl = is_string($answer['data']['connectUrl'] ?? null) ? $answer['data']['connectUrl'] : '';
        if (self::consentHost($connectUrl, $requestId, $this->apiBaseUrl) === '') {
            return ['result' => self::START_BAD_CONSENT_URL];
        }

        // One pending connect per admin session: pressing the button again replaces it.
        $session[self::SESSION_KEY] = [
            'v' => 1,
            'verifier' => $verifier,
            'state' => hash('sha256', $state),
            'iat' => $now,
        ];

        return ['redirect' => $connectUrl];
    }

    // ── 4. Finish ───────────────────────────────────────────────────────────

    /**
     * Verify the return and exchange the code.
     *
     * @param array $session The admin session data, by reference.
     * @param array $query   The callback's query (only code, state and error are read).
     * @param string $siteUrl This store's base URL, as sent at start.
     *
     * @return array{result: string, apiKey?: string, workspace?: string, detail?: string}
     */
    public function finish(array &$session, array $query, string $siteUrl, ?int $now = null): array
    {
        $now = $now ?? time();
        $code = is_string($query['code'] ?? null) ? $query['code'] : '';
        $state = is_string($query['state'] ?? null) ? $query['state'] : '';
        $error = is_string($query['error'] ?? null) ? $query['error'] : '';

        // The state is checked against the pending connect BEFORE it is spent, so a
        // return carrying a wrong state (a forged link) cannot cancel the connect this
        // admin has in flight; a MATCH spends it at once, so a replay finds nothing
        // (single use). An expired or malformed one is dropped either way.
        $pending = $session[self::SESSION_KEY] ?? null;
        $verifier = self::verifierOf($pending, $state, $now);
        if ($verifier === null) {
            if (!self::isLive($pending, $now)) {
                unset($session[self::SESSION_KEY]);
            }

            return ['result' => self::FINISH_UNVERIFIED];
        }
        unset($session[self::SESSION_KEY]);
        if ($error !== '') {
            return ['result' => $error === 'access_denied' ? self::FINISH_CANCELLED : self::FINISH_NOT_FINISHED];
        }
        if (!preg_match(self::B64URL_43, $code)) {
            return ['result' => self::FINISH_NO_CODE];
        }

        $answer = $this->client('')->connectCall('POST', self::PATH_EXCHANGE, [
            'code' => $code,
            'codeVerifier' => $verifier,
            'siteUrl' => $siteUrl,
        ]);
        if ($answer['status'] < 200 || $answer['status'] >= 300) {
            return $this->failure($answer, 'exchange');
        }
        $apiKey = is_string($answer['data']['apiKey'] ?? null) ? $answer['data']['apiKey'] : '';
        if (!self::isUsableKey($apiKey)) {
            return ['result' => self::FINISH_NO_KEY];
        }
        $workspace = is_string($answer['data']['tenantName'] ?? null)
            ? self::clip(strip_tags($answer['data']['tenantName']), 120)
            : '';

        $ping = $this->client($apiKey)->connectCall('GET', self::PATH_PING, null);
        $tested = $ping['status'] >= 200 && $ping['status'] < 300 && ($ping['data']['ok'] ?? null) === true;

        return [
            'result' => $tested ? self::FINISH_CONNECTED : self::FINISH_CONNECTED_UNTESTED,
            'apiKey' => $apiKey,
            'workspace' => $workspace,
            'detail' => $tested ? '' : self::clip(strip_tags((string) $ping['message']), 300),
        ];
    }

    // ── Disconnect ──────────────────────────────────────────────────────────

    /**
     * Revoke the saved key in TackQuote when Connect issued it. The caller removes it
     * from the store whatever this answers.
     *
     * @return string 'revoked' | 'pasted' | 'unconfirmed'
     */
    public function revokeIfConnected(string $apiKey): string
    {
        $client = $this->client($apiKey);
        $ping = $client->connectCall('GET', self::PATH_PING, null);
        $ok = $ping['status'] >= 200 && $ping['status'] < 300;
        if ($ok && ($ping['data']['connectedVia'] ?? null) === 'api_key') {
            return 'pasted';
        }
        $capabilities = $ok && is_array($ping['data']['capabilities'] ?? null) ? $ping['data']['capabilities'] : [];
        if (!$ok || ($ping['data']['connectedVia'] ?? null) !== 'connect'
            || !in_array(self::CAPABILITY_REVOKE, $capabilities, true)) {
            return 'unconfirmed';
        }
        $revoke = $client->connectCall('POST', self::PATH_REVOKE, []);

        return $revoke['status'] === 204 || ($revoke['status'] >= 200 && $revoke['status'] < 300) ? 'revoked' : 'unconfirmed';
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /** A well-formed pending connect that has not expired. */
    private static function isLive($pending, int $now): bool
    {
        if (!is_array($pending) || ($pending['v'] ?? 0) !== 1) {
            return false;
        }
        $iat = (int) ($pending['iat'] ?? 0);

        return $now - $iat <= self::TTL && $iat <= $now + 60;
    }

    /** The verifier of a pending connect, or null when there is none, it expired, or the state differs. */
    private static function verifierOf($pending, string $state, int $now): ?string
    {
        if (!self::isLive($pending, $now)) {
            return null;
        }
        if ($state === '' || !hash_equals((string) ($pending['state'] ?? ''), hash('sha256', $state))) {
            return null;
        }
        $verifier = (string) ($pending['verifier'] ?? '');

        return preg_match(self::B64URL_43, $verifier) ? $verifier : null;
    }

    /** A key shape worth storing; the connection test then proves it works. */
    public static function isUsableKey(string $key): bool
    {
        return strlen($key) >= 20 && strlen($key) <= 200 && preg_match('/^[A-Za-z0-9._\-]+$/D', $key) === 1;
    }

    /** @return array{result: string, detail: string} */
    private function failure(array $answer, string $step): array
    {
        $status = (int) ($answer['status'] ?? 0);
        $detail = $status !== 0 ? self::clip(strip_tags((string) ($answer['message'] ?? '')), 300) : '';
        if ($status === 0) {
            return ['result' => self::FAIL_UNREACHABLE, 'detail' => ''];
        }
        if ($status === 404) {
            return ['result' => self::FAIL_UNSUPPORTED, 'detail' => ''];
        }
        if ($status === 429 || $status >= 500) {
            return ['result' => self::FAIL_BUSY, 'detail' => $detail];
        }
        if ($status === 403) {
            return ['result' => self::FAIL_PLAN, 'detail' => $detail];
        }

        return ['result' => $step === 'start' ? self::FAIL_REFUSED_START : self::FAIL_REFUSED_CODE, 'detail' => $detail];
    }

    private function client(string $apiKey): ApiClient
    {
        return ($this->clientFactory)($apiKey);
    }

    public static function b64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** RFC 7636 S256: BASE64URL(SHA256(ASCII(verifier))). */
    public static function challenge(string $verifier): string
    {
        return self::b64url(hash('sha256', $verifier, true));
    }

    private static function clip(string $text, int $max): string
    {
        $text = trim($text);

        return function_exists('mb_substr') ? mb_substr($text, 0, $max) : substr($text, 0, $max);
    }
}
