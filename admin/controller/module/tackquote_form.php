<?php
/**
 * "TackQuote form" module (1.4.0), admin side.
 *
 * Route: extension/tack/module/tackquote_form (Extensions > Modules > TackQuote form).
 * One module instance per placed form, like core's HTML Content module: each instance
 * stores a name, the chosen form (its id, name and embed link) and a status, through
 * core's setting/module model, and is placed with Design > Layouts at any position.
 *
 * The form picker lists the seller's TackQuote General forms from
 * `GET /integrations/opencart/general-forms`, kept five minutes in OpenCart's cache. A
 * save accepts only a form id that list holds and stores the link the LIST gave, never a
 * posted one. The storefront (catalog side) checks that link again on every render.
 *
 * Multi-instance contract (UNVERIFIED in a running 4.0.x/4.1.x admin; read from core's own
 * extension/opencart/module/html controller and template, tags 4.0.2.3 and 4.1.0.3): `model_setting_module->addModule(
 * 'tack.tackquote_form', $data)` returns the new module_id, `editModule($id, $data)` and
 * `getModule($id)` read and write the same array, and the storefront layout calls the
 * catalog controller with that array when its `status` is set.
 */

namespace Opencart\Admin\Controller\Extension\Tack\Module;

use Opencart\System\Engine\Controller;
use Opencart\System\Library\Extension\Tack\ApiClient;
use Opencart\System\Library\Extension\Tack\GeneralForms;
use Opencart\System\Library\Extension\Tack\Words;

class TackquoteForm extends Controller
{
    private const PERMISSION = 'extension/tack/module/tackquote_form';

    /** The module code instances are stored under (`<extension>.<module>`). */
    private const CODE = 'tack.tackquote_form';

    private const INSTANCE_OWN = 'own';
    private const INSTANCE_INCOMPLETE = 'incomplete';
    private const INSTANCE_FOREIGN = 'foreign';

    /**
     * The edit page. GET only.
     */
    public function index(): void
    {
        Words::load($this->load, 'extension/tack/module/tackquote_form');
        $this->document->setTitle($this->language->get('heading_title'));

        $token = 'user_token=' . $this->session->data['user_token'];
        $moduleId = (int) ($this->request->get['module_id'] ?? 0);

        $data['breadcrumbs'] = [
            ['text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', $token, true)],
            ['text' => $this->language->get('text_extension'), 'href' => $this->url->link('marketplace/extension', $token . '&type=module', true)],
            ['text' => $this->language->get('heading_title'), 'href' => $this->url->link('extension/tack/module/tackquote_form', $token . ($moduleId ? '&module_id=' . $moduleId : ''), true)],
        ];
        $data['save'] = $this->url->link('extension/tack/module/tackquote_form.save', $token . ($moduleId ? '&module_id=' . $moduleId : ''), true);
        $data['back'] = $this->url->link('marketplace/extension', $token . '&type=module', true);

        // Only an instance of THIS module is loaded (the same rule save() applies), so another
        // module's settings never reach this page; a foreign id shows a warning and an empty form.
        // An instance of this module that lost its form is loaded and asked to be saved again.
        $module = [];
        $data['module_error'] = '';
        if ($moduleId) {
            $state = $this->instanceState($moduleId);
            if ($state === self::INSTANCE_FOREIGN) {
                $data['module_error'] = $this->language->get('error_not_this_module');
            } else {
                $module = (array) $this->model_setting_module->getModule($moduleId);
                if ($state === self::INSTANCE_INCOMPLETE) {
                    $data['module_error'] = $this->language->get('error_resave');
                }
            }
        }
        // Stored as core stores it (Request-encoded); decoded here because the template escapes once.
        $data['name'] = html_entity_decode((string) ($module['name'] ?? ''), ENT_QUOTES, 'UTF-8');
        $data['form_id'] = (string) ($module['form_id'] ?? '');
        $data['status'] = (int) ($module['status'] ?? 1);
        // Posted back by the form, as core's HTML Content module does, so a second Save after
        // the first one created the instance edits it instead of adding another (save()).
        $data['module_id'] = $moduleId;

        $list = $this->formList((bool) ($this->request->get['refresh'] ?? false));
        $data['forms'] = $list['forms'];
        $data['forms_error'] = $list['error'];
        $data['refresh'] = $this->url->link('extension/tack/module/tackquote_form', $token . ($moduleId ? '&module_id=' . $moduleId : '') . '&refresh=1', true);

        foreach (['heading_title', 'text_edit', 'text_enabled', 'text_disabled', 'text_choose', 'text_help',
            'entry_name', 'entry_form', 'entry_status', 'button_save', 'button_cancel', 'button_refresh'] as $key) {
            $data[$key] = $this->language->get($key);
        }

        $data['header'] = $this->load->controller('common/header');
        $data['column_left'] = $this->load->controller('common/column_left');
        $data['footer'] = $this->load->controller('common/footer');

        $this->response->setOutput($this->load->view('extension/tack/module/tackquote_form', $data));
    }

    /**
     * Saves one instance and answers JSON (the core admin form contract, see tackquotes.php).
     */
    public function save(): void
    {
        Words::load($this->load, 'extension/tack/module/tackquote_form');
        $json = [];

        if (!$this->user->hasPermission('modify', self::PERMISSION)) {
            // Refused before anything else runs: no form list is read for a user who cannot save.
            $json['error']['warning'] = $this->language->get('error_permission');
            $this->response->addHeader('Content-Type: application/json');
            $this->response->setOutput(json_encode($json));

            return;
        }

        // OpenCart's Request HTML-encodes every POST value, and core stores it ENCODED: the
        // Extensions > Modules list prints {{ module.name }} raw (Twig autoescape is off), so a
        // decoded name would be stored XSS there. The length rule reads the decoded text; only
        // this module's own edit field decodes it again (index()), where |e escapes it once.
        $name = trim((string) ($this->request->post['name'] ?? ''));
        $plainName = html_entity_decode($name, ENT_QUOTES, 'UTF-8');
        if (mb_strlen($plainName) < 3 || mb_strlen($plainName) > 64) {
            $json['error']['name'] = $this->language->get('error_name');
        } elseif (mb_strlen($name) > 64) {
            // The ENCODED text is what is stored, and core's `module`.`name` is varchar(64)
            // (system/helper/db_schema.php, read in the 4.1.0.4 source): "&" becomes "&amp;", so a
            // 60-character name can be 70 stored characters and would be cut mid-entity.
            $json['error']['name'] = $this->language->get('error_name_encoded');
        }

        // Only a form the TackQuote list holds, with the link the LIST gave.
        $formId = strtolower(trim((string) ($this->request->post['form_id'] ?? '')));
        $chosen = null;
        foreach ($this->formList(false)['forms'] as $form) {
            if ($form['id'] === $formId) {
                $chosen = $form;
            }
        }
        if ($chosen === null) {
            $json['error']['form_id'] = $this->language->get('error_form');
        }

        // Editing: only an instance of THIS module (its settings hold form_id and embed_url).
        // The form posts `module_id` back, as core's HTML Content module does: 0 on a new
        // instance until the first save answers the new id, which core's admin common.js
        // writes into the field of that name. The save URL's own module_id is the fallback.
        $moduleId = (int) ($this->request->post['module_id'] ?? 0);
        if ($moduleId === 0) {
            $moduleId = (int) ($this->request->get['module_id'] ?? 0);
        }
        // An instance of this module's code may be saved again even when its form was lost
        // (that save is the repair); any other module's instance is refused.
        if ($moduleId && $this->instanceState($moduleId) === self::INSTANCE_FOREIGN) {
            $json['error']['warning'] = $this->language->get('error_not_this_module');
        }

        if (!$json) {
            $values = [
                'name' => $name,
                'form_id' => $chosen['id'],
                'form_name' => $chosen['name'],
                'embed_url' => $chosen['embedUrl'],
                'status' => (int) ($this->request->post['status'] ?? 0) === 1 ? 1 : 0,
            ];
            $this->load->model('setting/module');
            if ($moduleId) {
                $this->model_setting_module->editModule($moduleId, $values);
            } else {
                // The new id goes back in the JSON so the page's hidden module_id field holds
                // it: a second Save then edits this instance instead of adding another.
                $json['module_id'] = (int) $this->model_setting_module->addModule(self::CODE, $values);
            }
            $json['success'] = $this->language->get('text_success');
        }

        $this->response->addHeader('Content-Type: application/json');
        $this->response->setOutput(json_encode($json));
    }

    /**
     * Extensions > Modules > TackQuote form > uninstall: removes the kept form lists from
     * OpenCart's cache (GeneralForms::clearCache()).
     */
    public function uninstall(): void
    {
        GeneralForms::clearCache(
            $this->registry->get('cache'),
            (string) ($this->config->get('module_tackquotes_api_url') ?: 'https://api.tackquote.com/v1'),
            (string) $this->config->get('module_tackquotes_api_key')
        );
    }

    /**
     * What a module_id is to this module: INSTANCE_FOREIGN unless its id is among
     * getModulesByCode(CODE); INSTANCE_INCOMPLETE when it is ours but its settings lack
     * form_id or embed_url (saving it again repairs it); else INSTANCE_OWN. Used by index()
     * and save() alike.
     */
    protected function instanceState(int $moduleId): string
    {
        $this->load->model('setting/module');
        $ours = false;
        foreach ((array) $this->model_setting_module->getModulesByCode(self::CODE) as $row) {
            if ((int) ($row['module_id'] ?? 0) === $moduleId) {
                $ours = true;
            }
        }
        if (!$ours) {
            return self::INSTANCE_FOREIGN;
        }
        $existing = (array) $this->model_setting_module->getModule($moduleId);

        return isset($existing['form_id'], $existing['embed_url']) ? self::INSTANCE_OWN : self::INSTANCE_INCOMPLETE;
    }

    /**
     * The seller's General forms, kept five minutes in OpenCart's cache. A failure is not
     * cached, so Refresh really asks again.
     *
     * The cache holds a wrapper, `{forms: [...], at: <unix time>}`, and only that shape is a
     * hit. OpenCart's file cache answers a MISS with an empty array, not null
     * (system/library/cache/file.php get(), `return [];` in 4.0.2.3 and 4.1.0.3), so a bare
     * is_array() test took every miss for an empty list and never asked TackQuote. The
     * wrapper also keeps a real empty list (a seller with no forms) a valid hit. Its `at`
     * enforces the five minutes here, because 4.0.2.3's File::get() returns an expired entry
     * (only 4.1 checks the expiry in get()). A hit is cleaned again, so a tampered cache file
     * cannot add a link of another shape. The key carries a hash of the API URL and key, so
     * changing either asks again.
     *
     * @return array{forms: array<int, array{id: string, name: string, slug: string, embedUrl: string}>, error: string}
     */
    protected function formList(bool $force): array
    {
        $apiBase = (string) ($this->config->get('module_tackquotes_api_url') ?: 'https://api.tackquote.com/v1');
        $key = GeneralForms::cacheKey($apiBase, (string) $this->config->get('module_tackquotes_api_key'));
        if (!$force) {
            $cached = $this->cache->get($key);
            $now = time();
            if (is_array($cached) && isset($cached['forms'], $cached['at']) && is_array($cached['forms']) && is_int($cached['at'])
                && $cached['at'] <= $now && $now - $cached['at'] < GeneralForms::TTL) {
                return ['forms' => GeneralForms::cleanList(['forms' => $cached['forms']], $apiBase), 'error' => ''];
            }
        }

        $answer = $this->client($apiBase)->getGeneralForms();
        if ($answer['error'] !== null) {
            return ['forms' => [], 'error' => $this->failureMessage((int) $answer['status'], (string) $answer['error'])];
        }
        if (!isset($answer['data']['forms']) || !is_array($answer['data']['forms'])) {
            return ['forms' => [], 'error' => $this->language->get('error_list_shape')];
        }
        $forms = GeneralForms::cleanList($answer['data'], $apiBase);
        $this->cache->set($key, ['forms' => $forms, 'at' => time()], GeneralForms::TTL);

        return ['forms' => $forms, 'error' => ''];
    }

    /**
     * Why the list could not be read, in the wording the settings page's Test connection uses.
     */
    protected function failureMessage(int $status, string $message): string
    {
        Words::load($this->load, 'extension/tack/module/tackquote_form');
        if ($status === 401) {
            return $this->language->get('error_list_key_rejected');
        }
        if ($status === 404) {
            return $this->language->get('error_list_missing');
        }

        return sprintf($this->language->get('error_list_failed'), strip_tags($message));
    }

    /**
     * The API client. A seam for the tests.
     */
    protected function client(string $apiBase): ApiClient
    {
        return new ApiClient($apiBase, (string) $this->config->get('module_tackquotes_api_key'));
    }
}
