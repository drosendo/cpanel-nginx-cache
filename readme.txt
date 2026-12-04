=== cPanel NGINX Cache Manager ===
Contributors: rosendolabs
Tags: cache, nginx, cpanel, purge, performance
Requires at least: 5.7
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.2
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Purge the cPanel NGINX cache from WordPress, WP-CLI and automatic triggers.

== Description ==

Works on cPanel accounts where NGINX caching is served by the host. The plugin
signs in to the cPanel UAPI and asks it to flush the cache, either for the whole
account or for specific URLs, from three places:

* **Settings → cPanel NGINX Cache** — purge now, test connectivity, choose triggers.
* **WP-CLI** — `wp cpanel-cache` (see `wp cpanel-cache --help`).
* **Automatic triggers** — post/page updates, comments, menu changes, option
  updates and similar events, queued and run in the background by cron.

== Safety ==

The plugin refuses to purge outside production. A site counts as production only
when `wp_get_environment_type()` is `production`, `WP_ENV` is unset or
`production`, and the site host does not look like staging, dev, test, local or
sandbox. This matters because staging and production on cPanel often share an
account, and therefore share one NGINX cache.

Override with either:

* `add_filter('wc_is_production_environment', '__return_true');`
* `add_filter('wc_cpanel_cache_allow_non_production', '__return_true');`

== Credentials ==

Two authentication modes:

1. **API token** (recommended). Create one in cPanel → Manage API Tokens. Keep it
   out of the database by defining `WC_CPANEL_API_TOKEN` in `wp-config.php`.
2. **Password**. Stored encrypted when an encryption key is available
   (`WC_CPANEL_CACHE_KEY` in `wp-config.php`, or an auto-generated key file placed
   next to the document root). Without either, the value is stored as plain text
   and the settings screen says so.

== Installation ==

1. Upload the `cpanel-nginx-cache` folder to `wp-content/plugins/`.
2. Activate it in **Plugins**.
3. Open **Settings → cPanel NGINX Cache** and fill in the cPanel URL, username and
   credentials.

== Filters ==

* `wc_is_production_environment` — force the production check.
* `wc_cpanel_cache_allow_non_production` — allow purging outside production.
* `wc_cpanel_cache_key_file` — path of the auto-generated key file.
* `wc_cpanel_cache_spawn_cron` — return false to stop the plugin spawning cron.
* `wc_cpanel_cache_debug_log` — return true to write diagnostics to the error log when WP_DEBUG is off.

== Changelog ==

= 1.0.2 =
* Diagnostic lines are written to the PHP error log only when WP_DEBUG is on, so the plugin no longer fills `wp-content/debug.log`. Use the `wc_cpanel_cache_debug_log` filter to override.

= 1.0.1 =
* Documentation and comment wording cleanup.

= 1.0.0 =
* Initial release.
