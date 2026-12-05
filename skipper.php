<?php
/**
 * Plugin Name:       Skipper
 * Description:       Loads only the plugins a given admin-ajax action needs. Reads a JSON map of action => required plugins and prunes everything else from the active-plugins list for that request. mu-plugin so it hooks in before normal plugins load.
 * Version:           1.0.0
 * Requires PHP:      8.0
 * Author:            Edmunds Priede
 * License:           GPL-2.0-or-later
 *
 * How it works
 * ------------
 * WordPress reads the `active_plugins` option during wp-settings.php and
 * include()s each plugin's main file. Skipper hooks that option read and
 * returns a SHORTER list for two kinds of request:
 *
 *   - admin-ajax actions (/wp-admin/admin-ajax.php?action=<name>) whose action
 *     is listed in skipper/actions.json;
 *   - Interactivity-router panel navigations — the front-end GET that
 *     @wordpress/interactivity-router fetch()es when swapping panels, e.g.
 *     /account/?nav=profile, matched by the "_nav" section. These are pruned
 *     only when the request is a same-origin fetch() (Sec-Fetch-Dest: empty),
 *     never a real first page load, and the keep-set includes a "_shell"
 *     baseline because the whole page template still renders server-side.
 *
 *   - Front-end pages — a normal page render matched by URL path in the
 *     "_pages" section. Each entry is { "skip": [...] } (drop the named
 *     plugins, keep everything else) or { "keep": [...] } (keep only the named
 *     plugins). Names may be folder slugs or full main files.
 *
 * The plugins we drop are simply never loaded for that request — that is the
 * whole performance win.
 *
 * Everything is fail-open: on any uncertainty (not an admin-ajax request, no
 * action, action not in the map, unreadable/invalid JSON) Skipper returns the
 * active-plugins list untouched and the full stack loads as normal. A wrong
 * skip is a silently broken AJAX endpoint, so the design never guesses.
 *
 * The JSON map (skipper/actions.json)
 * -----------------------------------
 *     {
 *       "_always": ["security-plugin/security-plugin.php"],
 *       "my_action": ["woocommerce/woocommerce.php"],
 *       "heartbeat": []
 *     }
 *
 *   - Keys are admin-ajax action names (the `action` request parameter).
 *   - Values are the plugin main files to KEEP for that action, relative to
 *     wp-content/plugins (e.g. "woocommerce/woocommerce.php", "hello.php").
 *   - `_always` (optional) lists the important plugins Skipper may never
 *     disable. They are merged into every keep-list (actions and `_nav`) and
 *     are immune to a `_pages` "skip" rule, so they load on every request
 *     Skipper touches — put globally-required plugins (security, auth, code
 *     snippets) here instead of repeating them in each entry. Names may be a
 *     folder slug or a full main file; absent plugins are ignored.
 *   - Any other key beginning with "_" is treated as a comment and ignored.
 *   - An empty array means "keep no plugins for this action" (WordPress core
 *     only) — intentional and valid, used for lightweight actions like
 *     heartbeat.
 *   - Actions not listed load the full plugin stack (safe default).
 *
 * The map is curated by hand or by an AI that decides which plugins each
 * action truly requires. Getting an entry wrong only affects that one action.
 */

namespace Skipper;

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/skipper/plugin.php';

Plugin::boot();
