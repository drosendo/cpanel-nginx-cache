<?php
/**
 * Environment helpers shared by the plugin.
 *
 * @package CpanelNginxCache
 */

if (!defined('ABSPATH')) {
	exit;
}

if (!function_exists('cpanel_nginx_cache_is_production_environment')) {
	/**
	 * Whether the current install is the live production site.
	 *
	 * Guards the one destructive operation this plugin performs: purging the
	 * cPanel NGINX cache. Staging and production usually share a cPanel account,
	 * so an unguarded purge from staging would flush live pages.
	 *
	 * A site counts as production only when all of these hold:
	 *  - wp_get_environment_type() is 'production' (when available)
	 *  - WP_ENV is unset or 'production'
	 *  - the home host does not look like staging/dev/test/local
	 *
	 * @return bool
	 */
	function cpanel_nginx_cache_is_production_environment() {
		$is_production = true;

		if (function_exists('wp_get_environment_type') && 'production' !== wp_get_environment_type()) {
			$is_production = false;
		}

		if (defined('WP_ENV') && 'production' !== WP_ENV) {
			$is_production = false;
		}

		$host = strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
		if ('' === $host || preg_match('/(^|\.)(staging|stage|dev|test|local|localhost|sandbox)(\.|$)/', $host)) {
			$is_production = false;
		}

		/**
		 * Filter whether this install is treated as production.
		 *
		 * Kept under the historical name so existing overrides keep working.
		 *
		 * @param bool $is_production Detected value.
		 */
		return (bool) apply_filters('wc_is_production_environment', $is_production);
	}
}

if (!function_exists('cpanel_nginx_cache_log')) {
	/**
	 * Write a diagnostic line to the PHP error log, but only when debugging.
	 *
	 * Every attempt is already stored in the plugin's status history and shown on
	 * the settings screen, so this is a developer channel. Writing unconditionally
	 * floods wp-content/debug.log on any install that leaves WP_DEBUG_LOG enabled.
	 *
	 * @param string $message Message to log.
	 * @return void
	 */
	function cpanel_nginx_cache_log($message) {
		$enabled = defined('WP_DEBUG') && WP_DEBUG;

		/**
		 * Filter whether a diagnostic line is written to the PHP error log.
		 *
		 * @param bool   $enabled Whether to log. Defaults to WP_DEBUG being on.
		 * @param string $message Message to log.
		 */
		$enabled = (bool) apply_filters('wc_cpanel_cache_debug_log', $enabled, $message);

		if ($enabled) {
			error_log($message); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}
}

/*
 * Compatibility shim.
 *
 * Installations that already declare this helper (for example a site where it
 * was hand-written into a theme) call it guarded by function_exists(). Defining it here
 * (only when nothing else has) means the plugin works standalone, and a theme
 * that still declares it keeps its own implementation because this block is
 * skipped in that case.
 */
if (!function_exists('wc_is_production_environment')) {
	function wc_is_production_environment() {
		return cpanel_nginx_cache_is_production_environment();
	}
}
