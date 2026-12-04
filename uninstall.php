<?php
/**
 * Uninstall: remove everything the plugin created.
 *
 * Runs only for an explicit "Delete" from the Plugins screen. Deactivation
 * keeps settings intact so the plugin can be re-enabled without reconfiguring.
 *
 * @package CpanelNginxCache
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
	exit;
}

$cpanel_nginx_cache_options = array(
	'cpan_nginx_settings',
	'cpanel_nginx_cache_last_status',
	'cpanel_nginx_cache_history',
	'cpanel_nginx_cache_last_test',
	'cpanel_nginx_cache_state',
);

foreach ($cpanel_nginx_cache_options as $cpanel_nginx_cache_option) {
	delete_option($cpanel_nginx_cache_option);
}

delete_transient('cpanel_nginx_cache_purge_lock');
delete_transient('cpanel_nginx_cache_pending_contexts');

wp_clear_scheduled_hook('cpanel_nginx_cache_background_purge');

// Multi-site: clear each site as well.
if (is_multisite()) {
	$cpanel_nginx_cache_sites = get_sites(array('fields' => 'ids', 'number' => 0));

	foreach ((array) $cpanel_nginx_cache_sites as $cpanel_nginx_cache_site_id) {
		switch_to_blog((int) $cpanel_nginx_cache_site_id);

		foreach ($cpanel_nginx_cache_options as $cpanel_nginx_cache_option) {
			delete_option($cpanel_nginx_cache_option);
		}

		delete_transient('cpanel_nginx_cache_purge_lock');
		delete_transient('cpanel_nginx_cache_pending_contexts');

		restore_current_blog();
	}
}

unset($cpanel_nginx_cache_options, $cpanel_nginx_cache_option);
