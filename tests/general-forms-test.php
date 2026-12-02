<?php
/**
 * TackQuote General forms (1.4.0): link rules, the frame, the admin list and the module
 * instance save, the storefront render. Required from tests/run.php (uses its check()).
 *
 * Mutations (applied, red, restored):
 *   O1  isAllowedHost() returns true           -> accept/refuse table
 *   O2  `e.source!==f.contentWindow` removed    -> listener checks
 *   O3  save() stores the POSTED embed link     -> "a save stores the link the list gave"
 *   O4  catalog index() skips validateEmbedUrl  -> "a tampered saved link renders nothing"
 *   O5  save() drops the encoded-length check   -> "a name whose ENCODED text passes 64 is refused"
 *   O6  index() loads any module_id             -> "index() shows only this module's instances"
 *   O7  index() stops decoding the stored name  -> "index() decodes the stored name once"
 *   O8  save() stops answering the new module_id -> "a second Save edits the instance the first created"
 *   O9  save() reads only the URL's module_id    -> same check
 *   O10 permission checked after formList()      -> "no form list is read for a user who cannot save"
 *   O11 formList() hit test back to is_array()   -> "a plain page load with a cold cache asks TackQuote"
 *   O12 formList() drops the age check           -> "an entry older than the TTL is a miss"
 *   O13 formList() stops re-cleaning a hit        -> "a tampered cached list is cleaned on a hit"
 */

declare(strict_types=1);

require_once $root . '/system/library/general_forms.php';
require_once $root . '/admin/controller/module/tackquote_form.php';
require_once $root . '/catalog/controller/module/tackquote_form.php';

use Opencart\Admin\Controller\Extension\Tack\Module\TackquoteForm as AdminTackquoteForm;
use Opencart\Catalog\Controller\Extension\Tack\Module\TackquoteForm as CatalogTackquoteForm;
use Opencart\System\Library\Extension\Tack\ApiClient as GfApiClient;
use Opencart\System\Library\Extension\Tack\GeneralForms;

$gfApi = 'https://api.tackquote.com/v1';
$gfOk = 'https://tackquote.com/f/acme/contact-us?embed=1';

$gfCases = [
    [$gfOk, $gfApi, $gfOk],
    ['https://TackQuote.com/f/acme/contact-us?embed=1', $gfApi, $gfOk],
    ['https://tackquote.com/f/Old_Slug-2/form1?embed=1', $gfApi, 'https://tackquote.com/f/Old_Slug-2/form1?embed=1'],
    ['http://tackquote.com/f/acme/contact-us?embed=1', $gfApi, ''],
    ['https://evil.example/f/acme/contact-us?embed=1', $gfApi, ''],
    ['https://tackquote.com.evil.example/f/acme/contact-us?embed=1', $gfApi, ''],
    ['https://app.tackquote.com/f/acme/contact-us?embed=1', $gfApi, ''],
    ['https://tackquote.com:8443/f/acme/contact-us?embed=1', $gfApi, ''],
    ['https://u:p@tackquote.com/f/acme/contact-us?embed=1', $gfApi, ''],
    ['https://tackquote.com/f/acme/contact-us?embed=1#x', $gfApi, ''],
    ['https://tackquote.com/f/acme/contact-us?embed=1&x=2', $gfApi, ''],
    ['https://tackquote.com/f/acme/contact-us?embed=0', $gfApi, ''],
    ['https://tackquote.com/f/acme/contact-us', $gfApi, ''],
    ['https://tackquote.com/f/acme/contact-us/?embed=1', $gfApi, ''],
    ['https://tackquote.com/f/acme/Contact?embed=1', $gfApi, ''],
    ['https://tackquote.com/f/acme/a--b?embed=1', $gfApi, ''],
    ['https://tackquote.com/f/acme/x/y?embed=1', $gfApi, ''],
    ['https://tackquote.com/f/../admin?embed=1', $gfApi, ''],
    ['https://tackquote.com/f/acme/contact%2Dus?embed=1', $gfApi, ''],
    [$gfOk . "\n", $gfApi, ''],
    [' ' . $gfOk, $gfApi, ''],
    ['https://tackquote.com\\@evil.example/f/acme/contact-us?embed=1', $gfApi, ''],
    ['https:/tackquote.com/f/acme/contact-us?embed=1', $gfApi, ''],
    ['//tackquote.com/f/acme/contact-us?embed=1', $gfApi, ''],
    ['javascript:alert(1)//tackquote.com/f/a/b?embed=1', $gfApi, ''],
    ['https://tackquote.com/f/acme/' . str_repeat('a', 121) . '?embed=1', $gfApi, ''],
    ['', $gfApi, ''],
    [['x'], $gfApi, ''],
    [null, $gfApi, ''],
    ['https://example.org/f/acme/contact-us?embed=1', 'https://api.example.org/v1', 'https://example.org/f/acme/contact-us?embed=1'],
    [$gfOk, 'https://api.example.org/v1', ''],
    [$gfOk, 'http://localhost:3001/v1', $gfOk],
    ['https://staging.tackquote.com/f/acme/contact-us?embed=1', 'http://localhost:3001/v1', 'https://staging.tackquote.com/f/acme/contact-us?embed=1'],
    ['https://nottackquote.com/f/acme/contact-us?embed=1', 'http://localhost:3001/v1', ''],
];
foreach ($gfCases as $i => $c) {
    check('general forms: link case ' . $i . ' ' . json_encode($c[0]), function () use ($c) {
        assertSame($c[2], GeneralForms::validateEmbedUrl($c[0], $c[1]), 'validateEmbedUrl');
    });
}

check('general forms: the listener checks origin, source, type, a finite number, and clamps', function () use ($gfOk) {
    $v = GeneralForms::frameVariables(['name' => 'Trade', 'slug' => 'contact-us', 'embedUrl' => $gfOk]);
    assertTrue(preg_match('/^tackquote-form-contact-us-[0-9a-f]{8}$/', $v['frame_id']) === 1, 'frame id');
    foreach (['o="https:\/\/tackquote.com"', 'e.origin!==o', 'e.source!==f.contentWindow', 'd.type!=="tackquote:form-height"',
        'typeof h!=="number"||!isFinite(h)', 'Math.min(10000,Math.max(100,'] as $needle) {
        assertTrue(strpos($v['listener'], $needle) !== false, 'listener lacks ' . $needle);
    }
    assertTrue(strpos($v['listener'], '</') === false, 'listener can end its script element');
    // The inline min-height (640 px) is only for before the form reports its height: the
    // first valid message lifts it, so a short form or the sent state can shrink below it.
    $reset = strpos($v['listener'], 'f.style.minHeight="0";f.style.height=Math.min(10000,Math.max(100,');
    assertTrue($reset !== false && $reset > strpos($v['listener'], 'typeof h!=="number"||!isFinite(h)'), 'the first height message lifts the min-height');
});

check('general forms: the template carries the contract iframe and escapes every value', function () use ($root) {
    $tpl = (string) file_get_contents($root . '/catalog/view/template/module/tackquote_form.twig');
    assertTrue(strpos($tpl, 'sandbox="allow-scripts allow-forms allow-same-origin allow-popups"') !== false, 'sandbox');
    assertTrue(strpos($tpl, 'referrerpolicy="strict-origin-when-cross-origin"') !== false && strpos($tpl, 'loading="lazy"') !== false, 'referrer/lazy');
    foreach (['tq_form.embed_url', 'tq_form.frame_id', 'tq_form.title'] as $var) {
        assertTrue(strpos($tpl, '{{ ' . $var . "|e('html_attr') }}") !== false, $var . ' unescaped');
    }
    assertSame(1, substr_count($tpl, '|raw'), 'only the listener is raw');
    $admin = (string) file_get_contents($root . '/admin/view/template/module/tackquote_form.twig');
    preg_match_all('/\{\{\s*([a-z_.]+)\s*\}\}/', $admin, $m);
    assertSame(['header', 'column_left', 'footer'], array_values(array_unique($m[1])), 'admin outputs without |e');
    foreach (['module_error', 'forms_error', 'name'] as $var) {
        assertTrue(preg_match('/\{\{\s*' . $var . '\|e(\(\'html_attr\'\))?\s*\}\}/', $admin) === 1, $var . ' not escaped in the admin template');
        assertTrue(preg_match('/\{\{\s*' . $var . '\s*(\|raw\s*)?\}\}/', $admin) === 0, $var . ' output raw');
    }
});

// --- admin: the list and the instance save ----------------------------------
final class GfFakeClient extends GfApiClient
{
    public array $calls = [];
    public array $answer = [];

    protected function exchange(string $method, string $path, ?array $body = null, ?string $base = null): array
    {
        $this->calls[] = $method . ' ' . $path;

        return $this->answer;
    }
}

final class GfCache
{
    public array $store = [];
    public array $ttl = [];

    /** Like core's file cache (system/library/cache/file.php): a miss is [], not null. */
    public function get(string $key)
    {
        return $this->store[$key] ?? [];
    }

    /** Like core's File::delete(): removes `<key>` and every `<key>.<suffix>` entry. */
    public function delete(string $key): void
    {
        foreach (array_keys($this->store) as $k) {
            if ($k === $key || strpos($k, $key . '.') === 0) {
                unset($this->store[$k], $this->ttl[$k]);
            }
        }
    }

    /** Core stores JSON and decodes it as arrays; the fake does the same round trip. */
    public function set(string $key, $value, int $expire = 0): void
    {
        $this->store[$key] = json_decode((string) json_encode($value), true);
        $this->ttl[$key] = $expire;
    }
}

final class GfModuleModel
{
    public array $added = [];
    public array $edited = [];
    public array $modules = [];

    public function addModule(string $code, array $data): int
    {
        $this->added[] = [$code, $data];

        return 1;
    }

    public function editModule(int $id, array $data): void
    {
        $this->edited[] = [$id, $data];
    }

    public function getModule(int $id): array
    {
        return $this->modules[$id] ?? [];
    }

    /** @var array<string, list<int>> module ids per code */
    public array $codes = [];

    public function getModulesByCode(string $code): array
    {
        return array_map(static fn (int $id): array => ['module_id' => $id, 'code' => $code], $this->codes[$code] ?? []);
    }
}

final class GfAdmin extends AdminTackquoteForm
{
    public GfFakeClient $fake;

    public function listFor(bool $force): array
    {
        return $this->formList($force);
    }

    public function messageFor(int $status, string $message): string
    {
        return $this->failureMessage($status, $message);
    }

    protected function client(string $apiBase): GfApiClient
    {
        return $this->fake;
    }
}

function gfAdmin(array $granted, array $post, GfFakeClient $client, GfCache $cache, GfModuleModel $modules, int $moduleId = 0, string $apiKey = 'k'): array
{
    $registry = new \Opencart\System\Engine\Registry();
    $request = new \Tack\Test\Request();
    $request->post = $post;
    $response = new \Tack\Test\Response();
    $registry->set('request', $request);
    $registry->set('response', $response);
    $registry->set('config', new \Tack\Test\Config(['module_tackquotes_api_url' => 'https://api.tackquote.com/v1', 'module_tackquotes_api_key' => $apiKey]));
    $registry->set('user', new \Tack\Test\User($granted));
    $registry->set('language', new \Tack\Test\Language());
    $registry->set('url', new \Tack\Test\Url());
    $registry->set('session', new \Tack\Test\Session());
    $registry->set('document', new \Tack\Test\Document());
    $registry->set('cache', $cache);
    $registry->set('model_setting_module', $modules);
    if ($moduleId) {
        $request->get['module_id'] = (string) $moduleId;
    }
    $loader = new \Tack\Test\Loader($registry, dirname(__DIR__) . '/admin/language/en-gb/module/tackquote_form.php');
    $registry->set('load', $loader);
    $c = new GfAdmin($registry);
    $c->fake = $client;

    return [$c, $response, $loader];
}

$gfAnswer = ['status' => 200, 'error' => null, 'data' => ['forms' => [
    ['id' => '0F8FAD5B-D9CB-469F-A165-70867728950E', 'name' => 'Contact <b>us</b>', 'slug' => 'contact-us', 'embedUrl' => $gfOk],
    ['id' => '7c9e6679-7425-40de-944b-e07fc1f90ae7', 'name' => 'Bad', 'embedUrl' => 'https://evil.example/f/acme/x?embed=1'],
    'junk',
]]];

check('general forms: the list is asked once, cleaned, and kept five minutes', function () use ($gfAnswer, $gfOk) {
    $client = new GfFakeClient('https://api.tackquote.com/v1', 'k');
    $client->answer = $gfAnswer;
    $cache = new GfCache();
    [$c] = gfAdmin([], [], $client, $cache, new GfModuleModel());
    $list = $c->listFor(false);
    assertSame(['GET /integrations/opencart/general-forms'], $client->calls, 'route');
    assertSame([['id' => '0f8fad5b-d9cb-469f-a165-70867728950e', 'name' => 'Contact us', 'slug' => 'contact-us', 'embedUrl' => $gfOk]], $list['forms'], 'cleaned');
    $c->listFor(false);
    assertSame(1, count($client->calls), 'cached');
    assertSame([300], array_values($cache->ttl), 'five minutes');
    $c->listFor(true);
    assertSame(2, count($client->calls), 'refresh asks again');
});

check('general forms: a plain page load with a cold cache asks TackQuote and shows the list or the error', function () use ($gfAnswer, $gfOk) {
    $client = new GfFakeClient('https://api.tackquote.com/v1', 'k');
    $client->answer = $gfAnswer;
    $cache = new GfCache();
    [$c, , $loader] = gfAdmin([], [], $client, $cache, new GfModuleModel());
    $c->index();
    assertSame(['GET /integrations/opencart/general-forms'], $client->calls, 'a miss ([] from the cache) asks TackQuote');
    assertSame([['id' => '0f8fad5b-d9cb-469f-a165-70867728950e', 'name' => 'Contact us', 'slug' => 'contact-us', 'embedUrl' => $gfOk]], $loader->viewData['forms'] ?? null, 'the picker shows the list');
    assertSame('', $loader->viewData['forms_error'] ?? null, 'no error');
    [$c, , $loader] = gfAdmin([], [], $client, $cache, new GfModuleModel());
    $c->index();
    assertSame(1, count($client->calls), 'the second load is served from the cache');
    assertSame(1, count($loader->viewData['forms'] ?? []), 'cached list shown');

    $empty = new GfFakeClient('https://api.tackquote.com/v1', 'k');
    $empty->answer = ['status' => 200, 'error' => null, 'data' => ['forms' => []]];
    $emptyCache = new GfCache();
    [$c] = gfAdmin([], [], $empty, $emptyCache, new GfModuleModel());
    $c->listFor(false);
    $c->listFor(false);
    assertSame(1, count($empty->calls), 'an empty list from TackQuote is a valid cached answer');

    $failing = new GfFakeClient('https://api.tackquote.com/v1', 'k');
    $failing->answer = ['status' => 401, 'error' => 'Unauthorized', 'data' => []];
    [$c, , $loader] = gfAdmin([], [], $failing, new GfCache(), new GfModuleModel());
    $c->index();
    assertSame(1, count($failing->calls), 'a cold load with a failing key asks too');
    assertTrue(strpos((string) ($loader->viewData['forms_error'] ?? ''), 'TackQuote rejected this API key') === 0, 'and shows why: ' . ($loader->viewData['forms_error'] ?? ''));
});

check('general forms: an entry older than the TTL is a miss (4.0.2.3 File::get() returns expired entries)', function () use ($gfAnswer) {
    $client = new GfFakeClient('https://api.tackquote.com/v1', 'k');
    $client->answer = $gfAnswer;
    $cache = new GfCache();
    [$c] = gfAdmin([], [], $client, $cache, new GfModuleModel());
    $c->listFor(false);
    assertSame(1, count($client->calls), 'first read asks');
    $key = array_keys($cache->store)[0];
    $cache->store[$key]['at'] = time() - (GeneralForms::TTL + 1);
    $c->listFor(false);
    assertSame(2, count($client->calls), 'a 301-second-old entry asks again');
    $cache->store[$key]['at'] = time() - GeneralForms::TTL;
    $c->listFor(false);
    assertSame(3, count($client->calls), 'an entry exactly TTL seconds old is a miss (the boundary)');
    $cache->store[$key]['at'] = time() - (GeneralForms::TTL - 5);
    $c->listFor(false);
    assertSame(3, count($client->calls), 'an entry inside the TTL is a hit');
    $cache->store[$key]['at'] = time() + 3600;
    $c->listFor(false);
    assertSame(4, count($client->calls), 'an entry dated in the future is a miss too');
});

check('general forms: a tampered cached list is cleaned on a hit', function () use ($gfAnswer, $gfOk) {
    $client = new GfFakeClient('https://api.tackquote.com/v1', 'k');
    $client->answer = $gfAnswer;
    $cache = new GfCache();
    [$c] = gfAdmin([], [], $client, $cache, new GfModuleModel());
    $c->listFor(false);
    $key = array_keys($cache->store)[0];
    $cache->store[$key] = ['forms' => [
        ['id' => '0f8fad5b-d9cb-469f-a165-70867728950e', 'name' => '<b>Contact</b>', 'slug' => 'contact-us', 'embedUrl' => $gfOk],
        ['id' => '7c9e6679-7425-40de-944b-e07fc1f90ae7', 'name' => 'Evil', 'slug' => 'evil', 'embedUrl' => 'https://evil.example/f/acme/evil?embed=1'],
    ], 'at' => time()];
    $list = $c->listFor(false);
    assertSame(1, count($client->calls), 'served from the cache');
    assertSame([['id' => '0f8fad5b-d9cb-469f-a165-70867728950e', 'name' => 'Contact', 'slug' => 'contact-us', 'embedUrl' => $gfOk]], $list['forms'], 'evil link dropped, markup stripped');
});

check('general forms: a different API key does not read another key\'s cached list', function () use ($gfAnswer) {
    $cache = new GfCache();
    $first = new GfFakeClient('https://api.tackquote.com/v1', 'k');
    $first->answer = $gfAnswer;
    [$c] = gfAdmin([], [], $first, $cache, new GfModuleModel());
    $c->listFor(false);
    $second = new GfFakeClient('https://api.tackquote.com/v1', 'other-key');
    $second->answer = $gfAnswer;
    [$c2] = gfAdmin([], [], $second, $cache, new GfModuleModel(), 0, 'other-key');
    $c2->listFor(false);
    assertSame(1, count($second->calls), 'the second key asks TackQuote');
    assertSame(2, count($cache->store), 'one entry per key');
});

check('general forms: uninstall removes the kept form lists of every key, and nothing else', function () use ($gfAnswer) {
    $cache = new GfCache();
    $cache->set('product.7', ['x' => 1]);
    foreach (['k', 'other-key'] as $apiKey) {
        $client = new GfFakeClient('https://api.tackquote.com/v1', $apiKey);
        $client->answer = $gfAnswer;
        [$c] = gfAdmin([], [], $client, $cache, new GfModuleModel(), 0, $apiKey);
        $c->listFor(false);
    }
    assertSame(3, count($cache->store), 'two lists and an unrelated entry');
    [$c] = gfAdmin(['modify:extension/tack/module/tackquote_form'], [], new GfFakeClient('https://api.tackquote.com/v1', 'k'), $cache, new GfModuleModel());
    $c->uninstall();
    assertSame(['product.7'], array_keys($cache->store), 'only the unrelated entry is left');
    GeneralForms::clearCache(null, 'https://api.tackquote.com/v1', 'k');
});

check('general forms: a failure is worded like Test connection and not cached', function () {
    $client = new GfFakeClient('https://api.tackquote.com/v1', 'k');
    $client->answer = ['status' => 401, 'error' => 'Unauthorized', 'data' => []];
    $cache = new GfCache();
    [$c] = gfAdmin([], [], $client, $cache, new GfModuleModel());
    $r = $c->listFor(false);
    assertTrue(strpos($r['error'], 'TackQuote rejected this API key') === 0, 'wording: ' . $r['error']);
    assertSame([], $cache->store, 'not cached');
    assertTrue(strpos($c->messageFor(404, 'x'), 'does not list General forms yet') !== false, '404 wording');
    assertTrue(strpos($c->messageFor(403, '<b>Plan</b>'), '<b>') === false, 'markup stripped');
    $noKey = new GfApiClient('https://api.tackquote.com/v1', '');
    assertTrue($noKey->getGeneralForms()['error'] !== null, 'no key, no request');
});

check('general forms: a save stores the link the list gave, never a posted one', function () use ($gfAnswer, $gfOk) {
    $client = new GfFakeClient('https://api.tackquote.com/v1', 'k');
    $client->answer = $gfAnswer;
    $modules = new GfModuleModel();
    [$c, $response] = gfAdmin(['modify:extension/tack/module/tackquote_form'], [
        'name' => 'Contact &amp; quote', 'form_id' => '0f8fad5b-d9cb-469f-a165-70867728950e', 'status' => '1',
        'embed_url' => 'https://evil.example/f/acme/contact-us?embed=1',
    ], $client, new GfCache(), $modules);
    $c->save();
    $json = json_decode($response->output, true);
    assertTrue(isset($json['success']), 'success: ' . $response->output);
    assertSame('tack.tackquote_form', $modules->added[0][0], 'module code');
    assertSame(['name' => 'Contact &amp; quote', 'form_id' => '0f8fad5b-d9cb-469f-a165-70867728950e', 'form_name' => 'Contact us', 'embed_url' => $gfOk, 'status' => 1], $modules->added[0][1], 'saved values');
});

check('general forms: a save refuses a form id the list does not hold, and a user without permission', function () use ($gfAnswer) {
    $client = new GfFakeClient('https://api.tackquote.com/v1', 'k');
    $client->answer = $gfAnswer;
    $modules = new GfModuleModel();
    [$c, $response] = gfAdmin([], ['name' => 'Contact block', 'form_id' => '7c9e6679-7425-40de-944b-e07fc1f90ae7'], $client, new GfCache(), $modules);
    $c->save();
    $json = json_decode($response->output, true);
    assertTrue(isset($json['error']['warning']), 'permission refused: ' . $response->output);
    assertSame([], $client->calls, 'no form list is read for a user who cannot save');
    assertSame([], $modules->added, 'nothing written');
    [$c, $response] = gfAdmin(['modify:extension/tack/module/tackquote_form'], ['name' => 'Contact block', 'form_id' => '7c9e6679-7425-40de-944b-e07fc1f90ae7'], $client, new GfCache(), $modules);
    $c->save();
    $json = json_decode($response->output, true);
    assertTrue(isset($json['error']['form_id']) && !isset($json['error']['warning']), 'unknown form refused: ' . $response->output);
    assertSame([], $modules->added, 'nothing written for an unknown form');
});

check('general forms: a second Save edits the instance the first created (module_id round trip)', function () use ($gfAnswer, $root) {
    $client = new GfFakeClient('https://api.tackquote.com/v1', 'k');
    $client->answer = $gfAnswer;
    $modules = new GfModuleModel();
    $post = ['name' => 'Contact block', 'form_id' => '0f8fad5b-d9cb-469f-a165-70867728950e', 'status' => '1', 'module_id' => '0'];
    [$c, $response] = gfAdmin(['modify:extension/tack/module/tackquote_form'], $post, $client, new GfCache(), $modules);
    $c->save();
    $json = json_decode($response->output, true);
    assertSame(1, $json['module_id'] ?? null, 'the new id is answered: ' . $response->output);
    assertSame(1, count($modules->added), 'one instance added');
    // What core's admin common.js does with that answer: writes it into the module_id field.
    $modules->codes['tack.tackquote_form'] = [1];
    $modules->modules[1] = $modules->added[0][1];
    $post['module_id'] = (string) $json['module_id'];
    [$c, $response] = gfAdmin(['modify:extension/tack/module/tackquote_form'], $post, $client, new GfCache(), $modules);
    $c->save();
    assertSame(1, count($modules->added), 'the second Save adds nothing');
    assertSame(1, $modules->edited[0][0] ?? null, 'the second Save edits the instance the first created');
    assertTrue(!isset(json_decode($response->output, true)['module_id']), 'an edit answers no new id');
    $twig = (string) file_get_contents($root . '/admin/view/template/module/tackquote_form.twig');
    assertTrue(1 === preg_match('/<input type="hidden" name="module_id" value="\{\{ module_id\|e\(\'html_attr\'\) \}\}"/', $twig), 'the form posts module_id back');
});

// --- storefront ----------------------------------------------------------------
function gfCatalog(): array
{
    $registry = new \Opencart\System\Engine\Registry();
    $registry->set('config', new \Tack\Test\Config(['module_tackquotes_api_url' => 'https://api.tackquote.com/v1']));
    $loader = new \Tack\Test\Loader($registry, dirname(__DIR__) . '/catalog/language/en-gb/module/tackquotes.php');
    $registry->set('load', $loader);
    $registry->set('language', new \Tack\Test\Language());

    return [new CatalogTackquoteForm($registry), $loader];
}

check('general forms: the storefront frames a saved, valid link', function () use ($gfOk) {
    [$c, $loader] = gfCatalog();
    $out = $c->index(['status' => 1, 'form_name' => 'Contact <i>us</i>', 'embed_url' => $gfOk]);
    assertSame('<!-- rendered extension/tack/module/tackquote_form -->', $out, 'rendered');
    assertSame($gfOk, $loader->viewData['tq_form']['embed_url'], 'link');
    assertSame('Contact us', $loader->viewData['tq_form']['title'], 'title tag-free');
});

check('general forms: a tampered saved link renders nothing', function () {
    [$c, $loader] = gfCatalog();
    assertSame('', $c->index(['status' => 1, 'embed_url' => 'https://evil.example/f/acme/contact-us?embed=1']), 'tampered');
    assertSame('', $c->index(['status' => 0, 'embed_url' => 'https://tackquote.com/f/acme/contact-us?embed=1']), 'disabled');
    assertSame('', $c->index([]), 'empty');
    assertSame([], $loader->viewCalls, 'no view rendered');
});

check('general forms: editing refuses a module id that is not a TackQuote form instance', function () use ($gfAnswer, $gfOk) {
    $client = new GfFakeClient('https://api.tackquote.com/v1', 'k');
    $client->answer = $gfAnswer;
    $modules = new GfModuleModel();
    $modules->modules[7] = ['name' => 'Some banner', 'banner_id' => 3, 'status' => 1];
    $modules->modules[8] = ['name' => 'Old', 'form_id' => 'x', 'embed_url' => $gfOk, 'status' => 1];
    $modules->modules[9] = ['name' => 'Lookalike', 'form_id' => 'x', 'embed_url' => $gfOk, 'status' => 1];
    $modules->modules[10] = ['name' => 'Broken', 'status' => 1];
    $modules->codes['tack.tackquote_form'] = [8, 10];
    $modules->codes['opencart.html'] = [7, 9];
    $post = ['name' => 'Contact block', 'form_id' => '0f8fad5b-d9cb-469f-a165-70867728950e', 'status' => '1'];
    [$c, $response] = gfAdmin(['modify:extension/tack/module/tackquote_form'], $post, $client, new GfCache(), $modules, 7);
    $c->save();
    $json = json_decode($response->output, true);
    assertTrue(isset($json['error']['warning']), 'refused: ' . $response->output);
    assertSame([], $modules->edited, 'another module untouched');
    [$c, $response] = gfAdmin(['modify:extension/tack/module/tackquote_form'], $post, $client, new GfCache(), $modules, 9);
    $c->save();
    assertSame([], $modules->edited, 'a module of another code is refused even when its settings look like ours');
    [$c, $response] = gfAdmin(['modify:extension/tack/module/tackquote_form'], $post, $client, new GfCache(), $modules, 10);
    $c->save();
    assertSame(10, $modules->edited[0][0] ?? null, 'an instance of this code without form_id/embed_url is saved again (the repair)');
    $modules->edited = [];
    [$c, $response] = gfAdmin(['modify:extension/tack/module/tackquote_form'], $post, $client, new GfCache(), $modules, 8);
    $c->save();
    assertSame(8, $modules->edited[0][0] ?? null, 'own instance edited');
});

check('general forms: formList and failureMessage are not public routes', function () {
    foreach (['formList', 'failureMessage'] as $method) {
        assertTrue((new ReflectionMethod(AdminTackquoteForm::class, $method))->isProtected(), $method . ' is reachable as a route');
    }
});

check('general forms: a name with markup is stored Request-encoded, as core stores it', function () use ($gfAnswer) {
    $client = new GfFakeClient('https://api.tackquote.com/v1', 'k');
    $client->answer = $gfAnswer;
    $modules = new GfModuleModel();
    // What OpenCart's Request hands the controller for "<img src=x onerror=alert(1)>".
    $encoded = htmlspecialchars('<img src=x onerror=alert(1)>', ENT_COMPAT, 'UTF-8');
    [$c, $response] = gfAdmin(['modify:extension/tack/module/tackquote_form'], [
        'name' => $encoded, 'form_id' => '0f8fad5b-d9cb-469f-a165-70867728950e', 'status' => '1',
    ], $client, new GfCache(), $modules);
    $c->save();
    assertSame($encoded, $modules->added[0][1]['name'] ?? null, 'stored encoded');
    assertTrue(strpos((string) ($modules->added[0][1]['name'] ?? ''), '<') === false, 'no raw markup stored');
});

check('general forms: a name whose ENCODED text passes 64 characters is refused (varchar(64))', function () use ($gfAnswer) {
    $client = new GfFakeClient('https://api.tackquote.com/v1', 'k');
    $client->answer = $gfAnswer;
    $modules = new GfModuleModel();
    // 60 decoded characters, 80 once Request encodes each "&" as "&amp;".
    $encoded = htmlspecialchars(str_repeat('a&', 5) . str_repeat('b', 50), ENT_COMPAT, 'UTF-8');
    assertSame(80, mb_strlen($encoded), 'fixture length');
    [$c, $response] = gfAdmin(['modify:extension/tack/module/tackquote_form'], [
        'name' => $encoded, 'form_id' => '0f8fad5b-d9cb-469f-a165-70867728950e', 'status' => '1',
    ], $client, new GfCache(), $modules);
    $c->save();
    $json = json_decode($response->output, true);
    assertTrue(isset($json['error']['name']) && strpos($json['error']['name'], 'once it is stored') !== false, 'refused: ' . $response->output);
    assertSame([], $modules->added, 'nothing written');
    // Exactly 64 encoded characters is accepted.
    $ok = htmlspecialchars('a&' . str_repeat('b', 58), ENT_COMPAT, 'UTF-8');
    assertSame(64, mb_strlen($ok), 'fixture length 64');
    [$c, $response] = gfAdmin(['modify:extension/tack/module/tackquote_form'], [
        'name' => $ok, 'form_id' => '0f8fad5b-d9cb-469f-a165-70867728950e', 'status' => '1',
    ], $client, new GfCache(), $modules);
    $c->save();
    assertSame($ok, $modules->added[0][1]['name'] ?? null, '64 stored');
});

check('general forms: the edit path updates the own instance with the list link and the new name', function () use ($gfAnswer, $gfOk) {
    $client = new GfFakeClient('https://api.tackquote.com/v1', 'k');
    $client->answer = $gfAnswer;
    $modules = new GfModuleModel();
    $modules->modules[8] = ['name' => 'Old', 'form_id' => 'x', 'embed_url' => 'https://tackquote.com/f/acme/old?embed=1', 'status' => 1];
    $modules->codes['tack.tackquote_form'] = [8];
    [$c, $response] = gfAdmin(['modify:extension/tack/module/tackquote_form'], [
        'name' => 'Trade &amp; quote', 'form_id' => '0f8fad5b-d9cb-469f-a165-70867728950e', 'status' => '0',
    ], $client, new GfCache(), $modules, 8);
    $c->save();
    assertTrue(isset(json_decode($response->output, true)['success']), 'success: ' . $response->output);
    assertSame([], $modules->added, 'no new instance');
    assertSame([8, ['name' => 'Trade &amp; quote', 'form_id' => '0f8fad5b-d9cb-469f-a165-70867728950e', 'form_name' => 'Contact us', 'embed_url' => $gfOk, 'status' => 0]], $modules->edited[0] ?? null, 'edited values');
});

check('general forms: index() decodes the stored name once and selects the saved form', function () use ($gfAnswer, $gfOk) {
    $client = new GfFakeClient('https://api.tackquote.com/v1', 'k');
    $client->answer = $gfAnswer;
    $modules = new GfModuleModel();
    $modules->modules[8] = ['name' => 'Trade &amp; &lt;quote&gt;', 'form_id' => '0f8fad5b-d9cb-469f-a165-70867728950e', 'embed_url' => $gfOk, 'status' => 0];
    $modules->codes['tack.tackquote_form'] = [8];
    [$c, , $loader] = gfAdmin([], [], $client, new GfCache(), $modules, 8);
    $c->index();
    assertSame('Trade & <quote>', $loader->viewData['name'] ?? null, 'decoded once (the template escapes)');
    assertSame('0f8fad5b-d9cb-469f-a165-70867728950e', $loader->viewData['form_id'] ?? null, 'form id');
    assertSame(0, $loader->viewData['status'] ?? null, 'status');
    assertSame('', $loader->viewData['module_error'] ?? null, 'no warning');
});

check("general forms: index() shows only this module's instances", function () use ($gfAnswer, $gfOk) {
    $client = new GfFakeClient('https://api.tackquote.com/v1', 'k');
    $client->answer = $gfAnswer;
    $modules = new GfModuleModel();
    $modules->modules[7] = ['name' => 'Secret banner', 'form_id' => 'x', 'embed_url' => $gfOk, 'status' => 0];
    $modules->modules[10] = ['name' => 'Broken', 'status' => 0];
    $modules->codes['opencart.html'] = [7];
    $modules->codes['tack.tackquote_form'] = [10];
    foreach ([7] as $id) {
        [$c, , $loader] = gfAdmin([], [], $client, new GfCache(), $modules, $id);
        $c->index();
        assertSame('', $loader->viewData['name'] ?? null, $id . ': another module\'s name not shown');
        assertSame('', $loader->viewData['form_id'] ?? null, $id . ': no form id');
        assertSame(1, $loader->viewData['status'] ?? null, $id . ': defaults');
        assertTrue(strpos((string) ($loader->viewData['module_error'] ?? ''), 'not a TackQuote form') !== false, $id . ': warning shown');
    }
});

check('general forms: index() asks to re-save an own instance that lost its form, and keeps its name', function () use ($gfAnswer) {
    $client = new GfFakeClient('https://api.tackquote.com/v1', 'k');
    $client->answer = $gfAnswer;
    $modules = new GfModuleModel();
    $modules->modules[10] = ['name' => 'Broken &amp; old', 'status' => 0];
    $modules->codes['tack.tackquote_form'] = [10];
    [$c, , $loader] = gfAdmin([], [], $client, new GfCache(), $modules, 10);
    $c->index();
    assertSame('Broken & old', $loader->viewData['name'] ?? null, 'own name kept');
    $msg = (string) ($loader->viewData['module_error'] ?? '');
    assertTrue(strpos($msg, 'save it again') !== false && strpos($msg, 'not a TackQuote form') === false, 're-save message: ' . $msg);
});

check('general forms: the encoded-length message names the characters in words', function () use ($root) {
    $_ = [];
    require $root . '/admin/language/en-gb/module/tackquote_form.php';
    $m = (string) ($_['error_name_encoded'] ?? '');
    assertTrue(strpos($m, 'ampersand') !== false && strpos($m, 'angle bracket') !== false && strpos($m, 'double quote') !== false, $m);
    assertTrue(strpbrk($m, '&<>"') === false, 'raw characters in the message');
});
