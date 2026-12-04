<?php
/**
 * Plugin Name:       cPanel NGINX Cache Manager
 * Plugin URI:        https://rosendolabs.com/
 * Update URI:        https://github.com/drosendo/cpanel-nginx-cache
 * Description:       Purges the cPanel NGINX cache from WordPress, WP-CLI and automatic triggers. Refuses to purge outside production so staging never flushes live pages.
 * Version:           1.0.1
 * Requires at least: 5.7
 * Requires PHP:      7.4
 * Author:            Rosendo Labs
 * Author URI:        https://rosendolabs.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       cpanel-nginx-cache
 * Domain Path:       /languages
 *
 * @package CpanelNginxCache
 */

if (!defined('ABSPATH')) {
	exit;
}

define('CPANEL_NGINX_CACHE_VERSION', '1.0.1');
define('CPANEL_NGINX_CACHE_FILE', __FILE__);
define('CPANEL_NGINX_CACHE_DIR', plugin_dir_path(__FILE__));
define('CPANEL_NGINX_CACHE_URL', plugin_dir_url(__FILE__));
define('CPANEL_NGINX_CACHE_BASENAME', plugin_basename(__FILE__));

require_once CPANEL_NGINX_CACHE_DIR . 'includes/functions.php';

/**
 * Updates come from GitHub releases, never from wordpress.org.
 *
 * Detection only: WordPress still requires an administrator to click Update.
 * The Update URI header above also stops a future wordpress.org plugin that
 * happens to use this slug from hijacking these updates.
 */
require_once CPANEL_NGINX_CACHE_DIR . 'includes/class-cpanel-cache-github-updater.php';

if (class_exists('Cpanel_Cache_GitHub_Updater')) {
	$cpanel_nginx_cache_updater = new Cpanel_Cache_GitHub_Updater(CPANEL_NGINX_CACHE_VERSION);

	add_filter('site_transient_update_plugins', array($cpanel_nginx_cache_updater, 'check_for_update'));
	add_filter('plugins_api', array($cpanel_nginx_cache_updater, 'plugin_info'), 20, 3);
	add_filter('upgrader_source_selection', array($cpanel_nginx_cache_updater, 'fix_source_dir'), 10, 3);
	add_action('upgrader_process_complete', array($cpanel_nginx_cache_updater, 'flush_after_update'), 10, 2);
	add_action('deleted_site_transient_update_plugins', array($cpanel_nginx_cache_updater, 'flush_cache'));
	add_action('admin_notices', array($cpanel_nginx_cache_updater, 'render_status_notice'));

	unset($cpanel_nginx_cache_updater);
}

/**
 * Boot the manager once, on plugins_loaded so every plugin and theme is known.
 *
 * The manager itself is safe to run in any environment: the purger checks
 * cpanel_nginx_cache_is_production_environment() before it touches the cache,
 * so staging and local sites can hold settings without flushing live pages.
 */
add_action('plugins_loaded', function () {
	if (!class_exists('Cpanel_Nginx_Cache_Manager')) {
		require_once CPANEL_NGINX_CACHE_DIR . 'includes/class-cpanel-cache-manager.php';
	}

	if (class_exists('Cpanel_Nginx_Cache_Manager')) {
		new Cpanel_Nginx_Cache_Manager();
	}
}, 5);

/**
 * Remove scheduled work when the plugin is deactivated.
 *
 * Saved settings are kept so re-activating restores the previous state.
 */
register_deactivation_hook(__FILE__, function () {
	wp_clear_scheduled_hook('cpanel_nginx_cache_background_purge');
	delete_transient('cpanel_nginx_cache_purge_lock');
	delete_transient('cpanel_nginx_cache_pending_contexts');
});
