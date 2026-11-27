<?php
/**
 * "TackQuote form" module (1.4.0), storefront side.
 *
 * Called by the layout for each enabled instance, with that instance's saved settings
 * (`embed_url`, `form_name`, `status`; see the admin controller). It never asks TackQuote
 * anything: it checks the saved link again against the CURRENT API URL setting and frames
 * it, or renders nothing.
 */

namespace Opencart\Catalog\Controller\Extension\Tack\Module;

use Opencart\System\Engine\Controller;
use Opencart\System\Library\Extension\Tack\GeneralForms;

class TackquoteForm extends Controller
{
    /**
     * @param array $setting the instance's saved settings
     */
    public function index(array $setting = []): string
    {
        if (empty($setting['status'])) {
            return '';
        }
        $apiBase = (string) ($this->config->get('module_tackquotes_api_url') ?: 'https://api.tackquote.com/v1');
        $url = GeneralForms::validateEmbedUrl($setting['embed_url'] ?? null, $apiBase);
        if ($url === '') {
            return '';
        }
        $name = isset($setting['form_name']) && is_string($setting['form_name']) ? trim(strip_tags($setting['form_name'])) : '';

        $data['tq_form'] = GeneralForms::frameVariables([
            'name' => $name,
            'slug' => GeneralForms::slugOf($url),
            'embedUrl' => $url,
        ]);

        return $this->load->view('extension/tack/module/tackquote_form', $data);
    }
}
