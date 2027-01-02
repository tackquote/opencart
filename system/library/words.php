<?php
/**
 * The extension's words, for a store in any language.
 *
 * OpenCart loads one file, the store's own language, and has no fallback: where that file
 * does not exist a key comes back as the key (system/library/language.php load() and get(),
 * the same in 4.0.0.0, 4.0.2.3 and 4.1.0.4). This extension ships English, so English goes
 * first and the store's language over it. A translation that lacks some words is completed too.
 */

namespace Opencart\System\Library\Extension\Tack;

final class Words
{
    /**
     * @param \Opencart\System\Engine\Loader $load
     * @param string                          $route `extension/tack/module/<file>`
     */
    public static function load($load, string $route): void
    {
        $load->language($route, '', 'en-gb');
        $load->language($route);
    }

    /**
     * One of our words in the store's own language, or '' when this extension does not ship
     * it: for a sentence put among the store's own, where English would stand out.
     *
     * @param \Opencart\System\Engine\Registry $registry
     */
    public static function own($registry, string $route, string $key): string
    {
        $code = (string) $registry->get('config')->get('config_language');
        $code === '' || strncasecmp($code, 'en', 2) === 0
            ? self::load($registry->get('load'), $route)
            : $registry->get('load')->language($route);
        $text = (string) $registry->get('language')->get($key);

        return $text === $key ? '' : $text;
    }

    /**
     * For a piece put into someone else's page: `$draw` runs with our words, then the page
     * has its own back. Both use names like `text_telephone`, and the page's template is
     * drawn after ours.
     *
     * @param \Opencart\System\Engine\Registry $registry
     */
    public static function during($registry, string $route, callable $draw): string
    {
        $language = $registry->get('language');
        $page = array_filter($language->all(), 'is_string');
        self::load($registry->get('load'), $route);
        try {
            return (string) $draw();
        } finally {
            foreach ($page as $key => $text) {
                $language->set((string) $key, $text);
            }
        }
    }
}
