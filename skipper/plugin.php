<?php

namespace Skipper;

defined('ABSPATH') || exit;

/**
 * Plugin isolation for three request shapes, resolved to a single rule per
 * request and applied to the active-plugins list:
 *
 *   1. admin-ajax actions  — /wp-admin/admin-ajax.php?action=<name>
 *      KEEP only the plugins that action needs ("<action>" keys).
 *
 *   2. Interactivity-router panel navigations — the front-end GET that
 *      @wordpress/interactivity-router fetch()es to swap a panel, e.g.
 *      /account/?nav=profile. KEEP the panel's plugins + "_shell" ("_nav").
 *      Applied only to same-origin fetch()es, never a real first page load.
 *
 *   3. Front-end pages — a normal page render matched by URL path ("_pages").
 *      Each entry is either { "skip": [...] } (drop the named plugins, keep the
 *      rest) or { "keep": [...] } (keep only the named plugins).
 *
 *   4. REST API calls — /wp-json/<route>, /lv/wp-json/<route>, ?rest_route=
 *      ("_rest"), any HTTP method. Same skip/keep entry shape as "_pages",
 *      keyed by route; unmapped routes load the full stack.
 *
 * Plugin names in "_pages" skip/keep lists, and in "_shell"/"_always", may be
 * given as a folder slug ("post-smtp") OR a full main file
 * ("post-smtp/post-smtp.php"). Slugs are the ergonomic default: they match
 * whatever main file the folder ships, and match nothing when the plugin is
 * absent. The "<action>" and "_nav" keep-lists use full main files.
 *
 * Everything is fail-open: on any uncertainty Skipper leaves active_plugins
 * untouched and the full stack loads.
 */
final class Plugin
{
    private const MAP_FILE = __DIR__ . '/actions.json';

    // Reserved JSON keys.
    private const ALWAYS_KEY    = '_always';    // never skipped, always kept
    private const NAV_KEY       = '_nav';       // { slug => [plugins] } router navigations
    private const SHELL_KEY     = '_shell';     // page-template baseline for _nav
    private const NAV_PARAM_KEY = '_nav_param'; // query var carrying the panel slug (default "nav")
    private const NAV_PATH_KEY  = '_nav_path';  // optional path substring scoping _nav
    private const PAGES_KEY     = '_pages';     // { path => { skip|keep: [plugins] } }
    private const REST_KEY      = '_rest';      // { route => { skip|keep: [plugins] } }

    /**
     * Resolved rule for this request, or null to leave everything alone.
     * @var array{mode:string, match:array<string,true>, always:array<string,true>, context:string}|null
     */
    private static ?array $rule = null;

    /** @var list<string> Plugins kept this request, for the debug header. */
    private static array $keptResult = [];

    public static function boot(): void
    {
        self::$rule = self::resolveRule();
        if (self::$rule === null) {
            return;
        }

        if (function_exists('add_filter')) {
            \add_filter('option_active_plugins', [self::class, 'apply'], 10, 1);
        }

        if (function_exists('add_action')) {
            // Detach the instant WP finishes its initial plugin-load pass, so no
            // later read-modify-write of active_plugins (admin UI, WP-CLI,
            // auto-update) can persist our shortened list to the database.
            \add_action('plugins_loaded', [self::class, 'detach'], -PHP_INT_MAX);

            if (defined('SKIPPER_DEBUG') && \SKIPPER_DEBUG) {
                \add_action('init', [self::class, 'maybeSendDebugHeader'], 9999);
            }
        }
    }

    public static function detach(): void
    {
        if (function_exists('remove_filter')) {
            \remove_filter('option_active_plugins', [self::class, 'apply'], 10);
        }
    }

    /**
     * Apply the resolved rule to active_plugins. SKIPPER_DRY_RUN computes but
     * does not prune, so the X-Skipper-* header shows what it *would* have done.
     *
     * @param mixed $activePlugins
     * @return mixed
     */
    public static function apply(mixed $activePlugins): mixed
    {
        $rule = self::$rule;
        if (!is_array($activePlugins) || $activePlugins === [] || $rule === null) {
            return $activePlugins;
        }

        $kept = [];
        foreach ($activePlugins as $plugin) {
            if (!is_string($plugin)) {
                continue;
            }
            // A plugin is identified by both its full path and its folder slug;
            // either may appear in a rule list.
            $path = $plugin;
            $slug = self::slugOf($plugin);

            $named   = isset($rule['match'][$path]) || isset($rule['match'][$slug]);
            $protect = isset($rule['always'][$path]) || isset($rule['always'][$slug]);

            if ($rule['mode'] === 'skip') {
                // Drop named plugins, but never drop an _always plugin.
                $keep = $protect || !$named;
            } else { // keep
                // Keep named or _always plugins, drop the rest.
                $keep = $named || $protect;
            }

            if ($keep) {
                $kept[] = $plugin;
            }
        }

        self::$keptResult = $kept;

        if (defined('SKIPPER_DRY_RUN') && \SKIPPER_DRY_RUN) {
            return $activePlugins; // observe only
        }

        return $kept;
    }

    public static function maybeSendDebugHeader(): void
    {
        if (function_exists('headers_sent') && \headers_sent()) {
            return;
        }
        $dry  = (defined('SKIPPER_DRY_RUN') && \SKIPPER_DRY_RUN) ? ' (dry-run)' : '';
        $ctx  = self::$rule['context'] ?? '';
        $kept = self::$keptResult === [] ? '(none: core only)' : implode(',', self::$keptResult);
        header('X-Skipper-Context: ' . $ctx . $dry);
        header('X-Skipper-Kept: ' . $kept);
    }

    // ---------------------------------------------------------------------
    // Rule resolution
    // ---------------------------------------------------------------------

    /**
     * @return array{mode:string, match:array<string,true>, always:array<string,true>, context:string}|null
     */
    private static function resolveRule(): ?array
    {
        $map = self::loadMap();
        if ($map === null) {
            return null;
        }

        $always = self::setOf($map[self::ALWAYS_KEY] ?? []);

        // ---- 1. admin-ajax action -------------------------------------
        if (self::isAdminAjaxRequest()) {
            $action = self::resolveAction();
            if ($action !== null && isset($map[$action]) && is_array($map[$action])) {
                return self::keepRule(self::setOf($map[$action]), $always, 'ajax:' . $action);
            }
            return null; // unmapped action → full stack
        }

        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $isGet  = ($method === 'GET' || $method === 'HEAD');

        // ---- 1b. REST API route (any method) ---------------------------
        $route = self::resolveRestRoute();
        if ($route !== null) {
            $rest = (isset($map[self::REST_KEY]) && is_array($map[self::REST_KEY])) ? $map[self::REST_KEY] : [];
            $entry = $rest !== [] ? self::matchPage($rest, $route) : null;
            if ($entry === null) {
                return null; // unmapped route → full stack
            }
            [$mode, $list, $key] = $entry;
            return [
                'mode'    => $mode,
                'match'   => self::setOf($list),
                'always'  => $always,
                'context' => 'rest:' . $mode . ':' . $key,
            ];
        }

        // ---- 2. interactivity-router panel navigation -----------------
        $navMap = (isset($map[self::NAV_KEY]) && is_array($map[self::NAV_KEY])) ? $map[self::NAV_KEY] : [];
        if ($navMap !== [] && $isGet && self::isRouterNavigationFetch()) {
            $param = (isset($map[self::NAV_PARAM_KEY]) && is_string($map[self::NAV_PARAM_KEY]) && $map[self::NAV_PARAM_KEY] !== '')
                ? $map[self::NAV_PARAM_KEY] : 'nav';
            $slug = self::resolveNav($param);
            if ($slug !== null && isset($navMap[$slug]) && is_array($navMap[$slug])) {
                $navPath = isset($map[self::NAV_PATH_KEY]) && is_string($map[self::NAV_PATH_KEY]) ? strtolower($map[self::NAV_PATH_KEY]) : '';
                if ($navPath === '' || str_contains(self::currentPath(), $navPath)) {
                    $keep = $map[self::SHELL_KEY] ?? [];
                    $set  = self::setOf(array_merge(self::listOf($navMap[$slug]), self::listOf($keep)));
                    return self::keepRule($set, $always, 'nav:' . $slug);
                }
            }
        }

        // ---- 3. front-end page ----------------------------------------
        $pages = (isset($map[self::PAGES_KEY]) && is_array($map[self::PAGES_KEY])) ? $map[self::PAGES_KEY] : [];
        if ($pages !== [] && $isGet && self::isFrontendPage()) {
            $entry = self::matchPage($pages, self::currentPath());
            if ($entry !== null) {
                [$mode, $list, $key] = $entry;
                return [
                    'mode'    => $mode,
                    'match'   => self::setOf($list),
                    'always'  => $always,
                    'context' => 'page:' . $mode . ':' . $key,
                ];
            }
        }

        return null;
    }

    /** Build a keep-mode rule. */
    private static function keepRule(array $matchSet, array $always, string $context): array
    {
        return ['mode' => 'keep', 'match' => $matchSet, 'always' => $always, 'context' => $context];
    }

    /**
     * Find the page entry whose key matches $path. Keys are matched exactly
     * (after trailing-slash normalisation); a key ending in "*" is a path
     * prefix. Returns [mode, list, matchedKey] or null. "keep" wins if both
     * keys are present in an entry.
     *
     * @param array<string,mixed> $pages
     * @return array{0:string,1:array,2:string}|null
     */
    private static function matchPage(array $pages, string $path): ?array
    {
        $path = self::normalizePath($path);

        foreach ($pages as $key => $entry) {
            if (!is_string($key) || !is_array($entry)) {
                continue;
            }
            $matched = false;
            if (str_ends_with($key, '*')) {
                $prefix  = self::normalizePath(rtrim(substr($key, 0, -1), '/'));
                $matched = ($prefix === '' || $prefix === '/' || $path === $prefix || str_starts_with($path, $prefix . '/') || str_starts_with($path, $prefix));
            } else {
                $matched = ($path === self::normalizePath($key));
            }
            if (!$matched) {
                continue;
            }
            if (isset($entry['keep']) && is_array($entry['keep'])) {
                return ['keep', $entry['keep'], (string) $key];
            }
            if (isset($entry['skip']) && is_array($entry['skip'])) {
                return ['skip', $entry['skip'], (string) $key];
            }
        }
        return null;
    }

    // ---------------------------------------------------------------------
    // Request classification
    // ---------------------------------------------------------------------

    private static function isAdminAjaxRequest(): bool
    {
        return str_contains(self::currentPath(), '/wp-admin/admin-ajax.php');
    }

    /**
     * The REST route for this request ("/wc/store/v1/cart/add-item"), or null
     * if it is not a REST request. Handles /wp-json/<route>, a language-prefixed
     * /lv/wp-json/<route>, and ?rest_route=<route>.
     */
    private static function resolveRestRoute(): ?string
    {
        $raw = $_GET['rest_route'] ?? null;
        if (is_string($raw) && $raw !== '') {
            return '/' . ltrim(strtolower($raw), '/');
        }
        $path = self::currentPath();
        $pos  = strpos($path, '/wp-json');
        if ($pos === false) {
            return null;
        }
        $rest = substr($path, $pos + strlen('/wp-json'));
        if ($rest !== '' && $rest[0] !== '/') {
            return null; // e.g. /wp-jsonfoo — not REST
        }
        return '/' . ltrim($rest, '/');
    }

    /** Not admin, REST, cron, or a static-like asset. */
    private static function isFrontendPage(): bool
    {
        $path = self::currentPath();
        if ($path === '') {
            return false;
        }
        if (str_contains($path, '/wp-admin') || str_contains($path, '/wp-json/') || str_contains($path, '/wp-cron.php')) {
            return false;
        }
        if (preg_match('#\.(css|js|map|png|jpe?g|gif|webp|avif|svg|ico|woff2?|ttf|otf|mp4|webm|pdf|zip)$#', $path)) {
            return false;
        }
        return true;
    }

    /**
     * True when this looks like a same-origin JS fetch() rather than a
     * top-level navigation — what @wordpress/interactivity-router issues.
     */
    private static function isRouterNavigationFetch(): bool
    {
        $dest = strtolower((string) ($_SERVER['HTTP_SEC_FETCH_DEST'] ?? ''));
        if ($dest !== 'empty') {
            return false;
        }
        $site = strtolower((string) ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? ''));
        return $site === '' || $site === 'same-origin';
    }

    private static function resolveNav(string $param): ?string
    {
        $raw = $_GET[$param] ?? null;
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $slug = preg_replace('/[^a-z0-9_-]/i', '', $raw);
        return ($slug === '' || $slug === null) ? null : $slug;
    }

    private static function resolveAction(): ?string
    {
        $raw = $_REQUEST['action'] ?? null;
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $action = preg_replace('/[^a-zA-Z0-9_-]/', '', $raw);
        return ($action === '' || $action === null) ? null : $action;
    }

    private static function currentPath(): string
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        return strtolower((string) (parse_url($uri, PHP_URL_PATH) ?? ''));
    }

    /** Lowercase, ensure leading slash, strip a trailing slash except for root. */
    private static function normalizePath(string $path): string
    {
        $path = strtolower(trim($path));
        if ($path === '') {
            return '/';
        }
        if ($path[0] !== '/') {
            $path = '/' . $path;
        }
        return $path === '/' ? '/' : rtrim($path, '/');
    }

    /** "akismet/akismet.php" → "akismet"; "hello.php" → "hello". */
    private static function slugOf(string $pluginPath): string
    {
        $dir = dirname($pluginPath);
        if ($dir === '.' || $dir === '' || $dir === DIRECTORY_SEPARATOR) {
            return basename($pluginPath, '.php');
        }
        return $dir;
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /** @return list<string> */
    private static function listOf(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $v) {
            if (is_string($v) && $v !== '') {
                $out[$v] = true;
            }
        }
        return array_keys($out);
    }

    /** @return array<string,true> set keyed by plugin path/slug */
    private static function setOf(mixed $value): array
    {
        $set = [];
        foreach (self::listOf($value) as $v) {
            $set[$v] = true;
        }
        return $set;
    }

    /** @return array<string,mixed>|null */
    private static function loadMap(): ?array
    {
        static $cache = false; // false = not loaded; null = load failed
        if ($cache !== false) {
            return $cache;
        }
        if (!is_file(self::MAP_FILE) || !is_readable(self::MAP_FILE)) {
            return $cache = null;
        }
        $json = file_get_contents(self::MAP_FILE);
        if ($json === false || $json === '') {
            return $cache = null;
        }
        $data = json_decode($json, true);
        return $cache = (is_array($data) ? $data : null);
    }
}
