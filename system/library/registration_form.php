<?php

namespace Opencart\System\Library\Extension\Tack;

/**
 * The seller's registration policy turned into form fields, and the shopper's answers
 * turned back into the quote request's `company` and `customFields` (lane n10).
 *
 * The policy comes from TackQuote's `GET /integrations/opencart/registration-config`
 * (ApiClient::getRegistrationConfig()), the shape the Magento and WooCommerce plugins
 * render. TackQuote validates every answer again; this class only lets the shopper see
 * and fill in what the seller requires, instead of meeting a refusal after pressing Send.
 *
 * Degrades: with no policy (an older TackQuote answers 404, or no answer) fields() is
 * empty and collect() returns nothing, so the form is exactly the built-in one.
 *
 * Pure: no OpenCart object is touched, so tests/registration-form-test.php runs it as is.
 */
class RegistrationForm
{
    /** Seconds a fetched policy is reused. A policy change shows on the storefront within this. */
    public const TTL = 300;

    /** The company detail keys TackQuote accepts in `company` (StorefrontPluginQuoteRequestDto). */
    public const COMPANY_KEYS = [
        'phone', 'website', 'taxRegistrationNumber', 'addressLine1', 'addressLine2',
        'city', 'state', 'postalCode', 'country', 'contactTitle',
    ];

    /** Custom question types TackQuote defines (registration-policy.ts `CustomFieldType`). */
    public const CUSTOM_TYPES = ['text', 'textarea', 'number', 'select', 'checkbox', 'date'];

    /** Longest answer sent for one field. */
    public const MAX_ANSWER = 1000;

    /**
     * The fields to render, in order: the company details the seller requires (for a
     * company request), then the seller's own questions.
     *
     * @param array<string, mixed>|null $config The policy, or null.
     *
     * @return list<array{group: string, key: string, name: string, label: string, type: string, required: bool, options: list<string>, appliesTo: string}>
     */
    public static function fields(?array $config): array
    {
        if (!is_array($config)) {
            return [];
        }
        $out = [];
        $labels = is_array($config['companyFieldLabels'] ?? null) ? $config['companyFieldLabels'] : [];
        $required = is_array($config['requiredCompanyFields'] ?? null) ? $config['requiredCompanyFields'] : [];
        if (($config['allowCompany'] ?? true) !== false) {
            foreach ($required as $key) {
                if (!is_string($key) || !in_array($key, self::COMPANY_KEYS, true)) {
                    continue;
                }
                $out[] = [
                    'group' => 'company',
                    'key' => $key,
                    'name' => 'tq_company[' . $key . ']',
                    'label' => is_string($labels[$key] ?? null) ? $labels[$key] : $key,
                    'type' => 'text',
                    'required' => true,
                    'options' => [],
                    'appliesTo' => 'company',
                ];
            }
        }
        $custom = is_array($config['customFields'] ?? null) ? $config['customFields'] : [];
        foreach ($custom as $field) {
            if (!is_array($field)) {
                continue;
            }
            $key = $field['key'] ?? null;
            if (!is_string($key) || preg_match('/^[A-Za-z0-9_\-]{1,64}$/D', $key) !== 1) {
                continue;
            }
            $type = in_array($field['type'] ?? 'text', self::CUSTOM_TYPES, true) ? (string) $field['type'] : 'text';
            $applies = in_array($field['appliesTo'] ?? 'both', ['company', 'buyer', 'both'], true)
                ? (string) ($field['appliesTo'] ?? 'both') : 'both';
            $options = [];
            foreach ((is_array($field['options'] ?? null) ? $field['options'] : []) as $option) {
                if (is_string($option) && $option !== '') {
                    $options[] = $option;
                }
            }
            $out[] = [
                'group' => 'custom',
                'key' => $key,
                'name' => 'tq_custom[' . $key . ']',
                'label' => is_string($field['label'] ?? null) && $field['label'] !== '' ? $field['label'] : $key,
                'type' => $type,
                'required' => ($field['required'] ?? false) === true,
                'options' => $options,
                'appliesTo' => $applies,
            ];
        }

        return $out;
    }

    /**
     * The shopper's answers for the quote request. Only keys the policy names are read
     * (the form is public, so a crafted post must not add fields), and an empty answer
     * is omitted rather than sent as "".
     *
     * @param array<string, mixed>|null $config    The policy, or null.
     * @param mixed                     $company   The posted `tq_company` array.
     * @param mixed                     $custom    The posted `tq_custom` array.
     * @param bool                      $isCompany Whether this is a company request.
     *
     * @return array{company?: array<string, string>, customFields?: array<string, string|bool>}
     */
    public static function collect(?array $config, $company, $custom, bool $isCompany): array
    {
        $companyAnswers = [];
        $customAnswers = [];
        $company = is_array($company) ? $company : [];
        $custom = is_array($custom) ? $custom : [];
        foreach (self::fields($config) as $field) {
            if (($field['appliesTo'] === 'company' && !$isCompany) || ($field['appliesTo'] === 'buyer' && $isCompany)) {
                continue;
            }
            $source = $field['group'] === 'company' ? $company : $custom;
            $raw = $source[$field['key']] ?? null;
            if ($field['type'] === 'checkbox') {
                $customAnswers[$field['key']] = in_array($raw, ['1', 'on', 'true', true, 1], true);
                continue;
            }
            if (!is_scalar($raw)) {
                continue;
            }
            $value = trim((string) $raw);
            if ($value === '') {
                continue;
            }
            $value = function_exists('mb_substr') ? mb_substr($value, 0, self::MAX_ANSWER) : substr($value, 0, self::MAX_ANSWER);
            if ($field['group'] === 'company') {
                $companyAnswers[$field['key']] = $value;
            } else {
                $customAnswers[$field['key']] = $value;
            }
        }
        $out = [];
        if ($companyAnswers !== []) {
            $out['company'] = $companyAnswers;
        }
        if ($customAnswers !== []) {
            $out['customFields'] = $customAnswers;
        }

        return $out;
    }

    /**
     * The fields as HTML for the request form. Every value is escaped. Each wrapper carries
     * `data-tq-applies` (company, buyer or both) so the form shows a field only for the
     * request it applies to; `required` is set only on fields that apply to both, so a
     * hidden field never blocks the browser's submit (TackQuote checks the rest).
     *
     * @param array<string, mixed>|null $config The policy, or null.
     */
    public static function html(?array $config, string $idPrefix = 'tackquote-reg'): string
    {
        $html = '';
        foreach (self::fields($config) as $i => $field) {
            $id = $idPrefix . '-' . $i;
            $label = self::e($field['label']) . ($field['required'] ? ' *' : '');
            $req = $field['required'] && $field['appliesTo'] === 'both' ? ' required' : '';
            $attrs = ' id="' . self::e($id) . '" name="' . self::e($field['name']) . '"' . $req;
            switch ($field['type']) {
                case 'textarea':
                    $control = '<textarea class="form-control"' . $attrs . ' maxlength="' . self::MAX_ANSWER . '"></textarea>';
                    break;
                case 'select':
                    $control = '<select class="form-select"' . $attrs . '><option value=""></option>';
                    foreach ($field['options'] as $option) {
                        $control .= '<option value="' . self::e($option) . '">' . self::e($option) . '</option>';
                    }
                    $control .= '</select>';
                    break;
                case 'checkbox':
                    $control = '<input type="checkbox" value="1"' . $attrs . '>';
                    break;
                default:
                    $type = in_array($field['type'], ['number', 'date'], true) ? $field['type'] : 'text';
                    $control = '<input type="' . $type . '" class="form-control"' . $attrs . ' maxlength="' . self::MAX_ANSWER . '">';
            }
            $html .= '<div class="mb-2 tackquote-reg-field" data-tq-applies="' . self::e($field['appliesTo']) . '">'
                . '<label for="' . self::e($id) . '" class="form-label">' . $label . '</label>' . $control . '</div>';
        }

        return $html;
    }

    /**
     * The one line a shopper sees when a quote request fails (lane n10 G4). TackQuote's text is
     * never shown as it is, except a sentence about the seller's own questions ("Industry is
     * required."). What it refuses is said in the store's words: the email, or the names of the
     * fields. Anything else, a key or plan message too, is the store's one general line. The
     * caller writes the original to the store's log.
     *
     * @param array{status: int, code: string, fields?: string[]}|null $failure ApiClient::$lastFailure.
     * @param array{unavailable: string, email: string, check: string, company_only: string,
     *              work_email: string, labels: array<string, string>}  $say     `check` has one %s;
     *        `labels` is the shopper's name of a field, by the first part of its path.
     */
    public static function shopperError(?array $failure, string $serverMessage, array $say): string
    {
        $status = is_array($failure) ? (int) ($failure['status'] ?? 0) : 0;
        if ($status !== 400 && $status !== 422) {
            return $say['unavailable'];
        }

        $fields = array_map(static fn ($path): string => explode('.', (string) $path)[0], $failure['fields'] ?? []);
        if (in_array('buyerEmail', $fields, true)) {
            return $say['email'];
        }
        $named = array_unique(array_values(array_intersect_key($say['labels'], array_flip($fields))));
        if ($named) {
            return sprintf($say['check'], implode(', ', $named));
        }
        $message = trim($serverMessage);
        if ($fields || strlen($message) > 1000) {
            return $say['unavailable'];
        }
        if (strpos($message, 'A company name is required to register') === 0) {
            return $say['company_only'];
        }
        if (strpos($message, 'Please register with your company email address.') === 0) {
            return $say['work_email'];
        }

        // One sentence for each question, each with the seller's own name for it.
        return preg_match(
            '/ (?:is required|must be (?:accepted|a number|a valid date|an email address|a phone number'
            . '|255 characters or fewer|one of: [^\r\n]+))\.$/',
            $message
        ) === 1 ? $message : $say['unavailable'];
    }

    /** Whether the failure is TackQuote refusing the key itself (revoked, expired or unknown). */
    public static function isKeyRevoked(?array $failure): bool
    {
        return is_array($failure) && (int) ($failure['status'] ?? 0) === 401
            && ($failure['code'] ?? '') === 'api_key_invalid';
    }

    /** The cache key of the revoked flag for this API key (the key itself never appears). */
    public static function revokedCacheKey(string $apiKey): string
    {
        return 'tackquotes_revoked_' . substr(hash('sha256', $apiKey), 0, 16);
    }

    /** The cache key of the fetched policy for this API URL and key. */
    public static function policyCacheKey(string $apiUrl, string $apiKey): string
    {
        return 'tackquotes_regcfg_' . substr(hash('sha256', $apiUrl . '|' . $apiKey), 0, 16);
    }

    /**
     * Whether TackQuote refused this key (lane n10 G5), from the store's cache. Cleared
     * by a successful Test connection; saving a different key starts clean, since the
     * flag is keyed by a hash of the key. No cache, no key: false.
     *
     * @param object|null $cache OpenCart's cache (get/set/delete).
     */
    public static function keyRevoked($cache, string $apiKey): bool
    {
        return is_object($cache) && $apiKey !== '' && (bool) $cache->get(self::revokedCacheKey($apiKey));
    }

    /** @param object|null $cache */
    public static function markKeyRevoked($cache, string $apiKey): void
    {
        if (is_object($cache) && $apiKey !== '') {
            // A year: the flag must outlive the default cache lifetime; the admin clears it.
            $cache->set(self::revokedCacheKey($apiKey), 1, 31536000);
        }
    }

    /** @param object|null $cache */
    public static function clearKeyRevoked($cache, string $apiKey): void
    {
        if (is_object($cache) && $apiKey !== '') {
            $cache->delete(self::revokedCacheKey($apiKey));
        }
    }

    /**
     * The policy, fetched at most every TTL seconds. A failed fetch (null) is kept for
     * the same time, so a TackQuote that is down is not asked on every page.
     *
     * @param object|null                   $cache
     * @param callable(): (array|null)      $fetch
     *
     * @return array<string, mixed>|null
     */
    public static function cachedPolicy($cache, string $apiUrl, string $apiKey, callable $fetch): ?array
    {
        if ($apiKey === '') {
            return null;
        }
        $cacheKey = self::policyCacheKey($apiUrl, $apiKey);
        if (is_object($cache)) {
            $cached = $cache->get($cacheKey);
            if (is_array($cached) && array_key_exists('policy', $cached)) {
                return is_array($cached['policy']) ? $cached['policy'] : null;
            }
        }
        $policy = $fetch();
        $policy = is_array($policy) ? $policy : null;
        if (is_object($cache)) {
            $cache->set($cacheKey, ['policy' => $policy], self::TTL);
        }

        return $policy;
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
