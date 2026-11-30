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
 * extension/opencart/module/html controller): `model_setting_module->addModule(
 * 'tack.tackquote_form', $data)` returns the new module_id, `editModule($id, $data)` and
 * `getModule($id)` read and write the same array, and the storefront layout calls the
 * catalog controller with that array when its `status` is set.
 */

namespace Opencart\Admin\Controller\Extension\Tack\Module;

use Opencart\System\Engine\Controller;
use Opencart\System\Library\Extension\Tack\ApiClient;
use Opencart\System\Library\Extension\Tack\GeneralForms;

class TackquoteForm extends Controller
{
    private const PERMISSION = 'extension/tack/module/tackquote_form';

    /** The module code instances are stored under (`<extension>.<module>`). */
    private const CODE = 'tack.tackquote_form';

    /**
     * The edit page. GET only.
     */
    public function index(): void
    {
        $this->load->language('extension/tack/module/tackquote_form');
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
        $module = [];
        $data['module_error'] = '';
        if ($moduleId) {
            if ($this->isOwnInstance($moduleId)) {
                $module = (array) $this->model_setting_module->getModule($moduleId);
            } else {
                $data['module_error'] = $this->language->get('error_not_this_module');
            }
        }
        // Stored as core stores it (Request-encoded); decoded here because the template escapes once.
        $data['name'] = html_entity_decode((string) ($module['name'] ?? ''), ENT_QUOTES, 'UTF-8');
        $data['form_id'] = (string) ($module['form_id'] ?? '');
        $data['status'] = (int) ($module['status'] ?? 1);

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
        $this->load->language('extension/tack/module/tackquote_form');
        $json = [];

        if (!$this->user->hasPermission('modify', self::PERMISSION)) {
            $json['error']['warning'] = $this->language->get('error_permission');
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
        $moduleId = (int) ($this->request->get['module_id'] ?? 0);
        if ($moduleId && !$this->isOwnInstance($moduleId)) {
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
                $this->model_setting_module->addModule(self::CODE, $values);
            }
            $json['success'] = $this->language->get('text_success');
        }

        $this->response->addHeader('Content-Type: application/json');
        $this->response->setOutput(json_encode($json));
    }

    /**
     * True only for an instance of THIS module: its id is among getModulesByCode(CODE) and its
     * settings hold form_id and embed_url. Used by index() and save() alike.
     */
    protected function isOwnInstance(int $moduleId): bool
    {
        $this->load->model('setting/module');
        $ours = false;
        foreach ((array) $this->model_setting_module->getModulesByCode(self::CODE) as $row) {
            if ((int) ($row['module_id'] ?? 0) === $moduleId) {
                $ours = true;
            }
        }
        if (!$ours) {
            return false;
        }
        $existing = (array) $this->model_setting_module->getModule($moduleId);

        return isset($existing['form_id'], $existing['embed_url']);
    }

    /**
     * The seller's General forms, kept five minutes in OpenCart's cache. A failure is not
     * cached, so Refresh really asks again.
     *
     * @return array{forms: array<int, array{id: string, name: string, slug: string, embedUrl: string}>, error: string}
     */
    protected function formList(bool $force): array
    {
        $apiBase = (string) ($this->config->get('module_tackquotes_api_url') ?: 'https://api.tackquote.com/v1');
        $key = GeneralForms::CACHE_KEY . '.' . substr(hash('sha256', $apiBase . '|' . (string) $this->config->get('module_tackquotes_api_key')), 0, 12);
        if (!$force) {
            $cached = $this->cache->get($key);
            if (is_array($cached)) {
                return ['forms' => $cached, 'error' => ''];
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
        $this->cache->set($key, $forms, GeneralForms::TTL);

        return ['forms' => $forms, 'error' => ''];
    }

    /**
     * Why the list could not be read, in the wording the settings page's Test connection uses.
     */
    protected function failureMessage(int $status, string $message): string
    {
        $this->load->language('extension/tack/module/tackquote_form');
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
