<?php
/**
 * WP-CLI commands for the cPanel NGINX cache manager.
 *
 * @package CpanelNginxCache
 */

if (!defined('ABSPATH')) {
	exit;
}

if (!class_exists('WC_Cpanel_Cache_CLI')) {

	final class WC_Cpanel_Cache_CLI {

		/** @var WC_Cpanel_Cache_Settings */
		private $settings;

		/** @var WC_Cpanel_Cache_Purger */
		private $purger;

		/** @var WC_Cpanel_Cache_Client */
		private $client;

		/** @var WC_Cpanel_Cache_Status */
		private $status;

		public function __construct(
			WC_Cpanel_Cache_Settings $settings,
			WC_Cpanel_Cache_Purger $purger,
			WC_Cpanel_Cache_Client $client,
			WC_Cpanel_Cache_Status $status
		) {
			$this->settings = $settings;
			$this->purger   = $purger;
			$this->client   = $client;
			$this->status   = $status;
		}

		/**
		 * Register the command with WP-CLI.
		 *
		 * @param WC_Cpanel_Cache_Settings $settings Settings store.
		 * @param WC_Cpanel_Cache_Purger   $purger   Purger.
		 * @param WC_Cpanel_Cache_Client   $client   API client.
		 * @param WC_Cpanel_Cache_Status   $status   Status store.
		 * @return void
		 */
		public static function register(
			WC_Cpanel_Cache_Settings $settings,
			WC_Cpanel_Cache_Purger $purger,
			WC_Cpanel_Cache_Client $client,
			WC_Cpanel_Cache_Status $status
		) {
			if (!defined('WP_CLI') || !WP_CLI || !class_exists('WP_CLI')) {
				return;
			}

			WP_CLI::add_command('cpanel-cache', new self($settings, $purger, $client, $status));
		}

		/**
		 * Purge the cPanel NGINX cache immediately.
		 *
		 * ## EXAMPLES
		 *
		 *     wp cpanel-cache purge
		 *
		 * @return void
		 */
		public function purge() {
			$result = $this->purger->purge_now('wp_cli');

			if (!empty($result['ok'])) {
				WP_CLI::success($result['message']);

				return;
			}

			WP_CLI::error(
				sprintf('[%s] %s', $result['error_class'], $result['message'])
			);
		}

		/**
		 * Enable NGINX caching for the account.
		 *
		 * ## EXAMPLES
		 *
		 *     wp cpanel-cache enable
		 *
		 * @return void
		 */
		public function enable() {
			$this->apply_state(true);
		}

		/**
		 * Disable NGINX caching for the account.
		 *
		 * ## EXAMPLES
		 *
		 *     wp cpanel-cache disable
		 *
		 * @return void
		 */
		public function disable() {
			$this->apply_state(false);
		}

		/**
		 * Reset the account's NGINX caching configuration.
		 *
		 * ## EXAMPLES
		 *
		 *     wp cpanel-cache reset-config
		 *
		 * @return void
		 */
		public function reset_config() {
			$result = $this->client->reset_cache_config();

			if (!empty($result['ok'])) {
				WP_CLI::success($result['message']);

				return;
			}

			WP_CLI::error(sprintf('[%s] %s', $result['error_class'], $result['message']));
		}

		/**
		 * Shared enable/disable handling.
		 *
		 * @param bool $enable Whether to enable caching.
		 * @return void
		 */
		private function apply_state($enable) {
			$result = $this->purger->set_cache_state($enable, 'wp_cli');

			if (!empty($result['ok'])) {
				WP_CLI::success($result['message']);

				return;
			}

			WP_CLI::error(sprintf('[%s] %s', $result['error_class'], $result['message']));
		}

		/**
		 * Show configuration, queue, and last purge status.
		 *
		 * ## EXAMPLES
		 *
		 *     wp cpanel-cache status
		 *
		 * @return void
		 */
		public function status() {
			$last = $this->status->last();

			WP_CLI::log('cPanel URL: ' . ($this->settings->get('cpanel_url') ?: '(not set)'));
			WP_CLI::log('Username: ' . ($this->settings->get('cpanel_username') ?: '(not set)'));
			WP_CLI::log('Secret: ' . ($this->settings->has_stored_secret() ? 'stored' : '(not set)'));
			WP_CLI::log('Auth method: ' . $this->settings->auth_method());
			WP_CLI::log('Automatic purge: ' . ($this->settings->is_auto_clear_enabled() ? 'enabled' : 'disabled'));

			$cache_state = $this->status->cache_state();
			WP_CLI::log(
				'NGINX caching: ' . (empty($cache_state)
					? 'unknown (no status endpoint)'
					: (!empty($cache_state['enabled']) ? 'on' : 'off') . ' as of ' . gmdate('Y-m-d H:i:s', (int) $cache_state['timestamp']) . ' UTC')
			);
			WP_CLI::log('Queue delay: ' . (int) $this->settings->get('queue_delay', 15) . 's');
			WP_CLI::log('Queued events: ' . $this->purger->pending_count());

			$next = wp_next_scheduled(WC_Cpanel_Cache_Purger::CRON_HOOK);
			WP_CLI::log('Next run: ' . ($next ? gmdate('Y-m-d H:i:s', (int) $next) . ' UTC' : 'none'));

			if (empty($last['timestamp'])) {
				WP_CLI::log('Last purge: never');

				return;
			}

			WP_CLI::log('Last purge: ' . gmdate('Y-m-d H:i:s', (int) $last['timestamp']) . ' UTC');
			WP_CLI::log('  result: ' . (!empty($last['success']) ? 'success' : 'failed'));
			WP_CLI::log('  http: ' . (int) $last['http_code']);
			WP_CLI::log('  source: ' . $last['reason']);

			if (!empty($last['error_class'])) {
				WP_CLI::log('  error class: ' . $last['error_class']);
			}

			WP_CLI::log('  message: ' . $last['message']);
			WP_CLI::log('  context: ' . $last['context_summary']);
		}

		/**
		 * Test the cPanel connection without purging.
		 *
		 * ## EXAMPLES
		 *
		 *     wp cpanel-cache test
		 *
		 * @return void
		 */
		public function test() {
			$check = $this->client->test_connection();

			WP_CLI::log('Endpoint: ' . $check['url']);
			WP_CLI::log('HTTP: ' . (int) $check['http_code']);
			WP_CLI::log('Auth: ' . ($check['auth_ok'] ? 'accepted' : 'rejected'));
			WP_CLI::log('Module: ' . ($check['module_present'] ? 'available' : 'missing'));

			if (!empty($check['ok'])) {
				WP_CLI::success($check['message']);
			} else {
				WP_CLI::error($check['message']);
			}
		}

		/**
		 * Show queued purge events.
		 *
		 * ## EXAMPLES
		 *
		 *     wp cpanel-cache queue
		 *
		 * @return void
		 */
		public function queue() {
			$queue = $this->purger->pending();

			if (empty($queue)) {
				WP_CLI::log('Queue is empty.');

				return;
			}

			foreach ($queue as $entry) {
				WP_CLI::log(
					sprintf(
						'%s | trigger=%s | reason=%s | user=%s',
						gmdate('Y-m-d H:i:s', (int) $entry['timestamp']) . ' UTC',
						$entry['trigger'],
						$entry['reason'],
						!empty($entry['user_login']) ? $entry['user_login'] : 'guest'
					)
				);
			}
		}

		/**
		 * Remove scheduled events and clear the pending queue.
		 *
		 * ## EXAMPLES
		 *
		 *     wp cpanel-cache reset-queue
		 *
		 * @return void
		 */
		public function reset_queue() {
			$this->purger->unschedule();
			WP_CLI::success('Scheduled purges and the pending queue were cleared.');
		}
	}
}
