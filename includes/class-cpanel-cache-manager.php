<?php
/**
 * cPanel Nginx Cache Manager — bootstrap and compatibility facade.
 *
 * The implementation lives in inc/cache/: settings, status store, API client,
 * purger (queue + locking), trigger registry, admin UI, and WP-CLI commands.
 *
 * This facade deliberately keeps the original class name and the option names
 * so functions.php, saved settings, and existing bookmarks keep working.
 *
 * @package CpanelNginxCache
 */

if (!defined('ABSPATH')) {
	exit;
}

if (!class_exists('Cpanel_Nginx_Cache_Manager')) {

	final class Cpanel_Nginx_Cache_Manager {

		/** @var bool */
		private static $booted = false;

		/** @var WC_Cpanel_Cache_Settings */
		private $settings;

		/** @var WC_Cpanel_Cache_Status */
		private $status;

		/** @var WC_Cpanel_Cache_Client */
		private $client;

		/** @var WC_Cpanel_Cache_Purger */
		private $purger;

		/** @var WC_Cpanel_Cache_Triggers */
		private $triggers;

		/** @var WC_Cpanel_Cache_Admin */
		private $admin;

		public function __construct() {
			if (self::$booted) {
				return;
			}

			self::$booted = true;

			$this->load_dependencies();

			$this->settings = new WC_Cpanel_Cache_Settings();
			$this->status   = new WC_Cpanel_Cache_Status();
			$this->client   = new WC_Cpanel_Cache_Client($this->settings);
			$this->purger   = new WC_Cpanel_Cache_Purger($this->settings, $this->client, $this->status);
			$this->triggers = new WC_Cpanel_Cache_Triggers($this->purger, $this->settings);
			$this->admin    = new WC_Cpanel_Cache_Admin(
				$this->settings,
				$this->purger,
				$this->client,
				$this->status
			);

			add_action(WC_Cpanel_Cache_Purger::CRON_HOOK, array($this->purger, 'run'), 10, 2);

			// Upgrade a legacy plain-text secret to a ciphertext once a key exists.
			add_action('admin_init', array($this->settings, 'maybe_migrate_stored_secret'), 20);

			$this->triggers->register();

			WC_Cpanel_Cache_CLI::register($this->settings, $this->purger, $this->client, $this->status);
		}

		/**
		 * Load the module files.
		 *
		 * @return void
		 */
		private function load_dependencies() {
			$path = __DIR__ . '/cache/';

			require_once $path . 'class-cpanel-cache-crypto.php';
			require_once $path . 'class-cpanel-cache-status.php';
			require_once $path . 'class-cpanel-cache-triggers.php';
			require_once $path . 'class-cpanel-cache-settings.php';
			require_once $path . 'class-cpanel-cache-client.php';
			require_once $path . 'class-cpanel-cache-purger.php';
			require_once $path . 'class-cpanel-cache-admin.php';
			require_once $path . 'class-cpanel-cache-cli.php';
		}

		/**
		 * Purge now. Kept for backwards compatibility.
		 *
		 * @param bool   $manual   Unused, retained for signature compatibility.
		 * @param string $reason   Reason slug.
		 * @param array  $contexts Unused, retained for signature compatibility.
		 * @return bool Whether the purge succeeded.
		 */
		public function clear_cache($manual = false, $reason = 'manual', $contexts = array()) {
			$result = $this->purger->purge_now($reason);

			return !empty($result['ok']);
		}

		/**
		 * Sanitise settings. Kept for backwards compatibility.
		 *
		 * @param mixed $input Raw input.
		 * @return array
		 */
		public function sanitize($input) {
			return $this->settings->sanitize($input);
		}

		/**
		 * Remove scheduled purges and transient state.
		 *
		 * @return void
		 */
		public function unschedule() {
			$this->purger->unschedule();
		}
	}
}
