<?php
/**
 * Purge result storage for the cPanel NGINX cache manager.
 *
 * Keeps the legacy single-status option (read by the settings page and any
 * external tooling) and adds a short rolling history for diagnostics.
 *
 * @package CpanelNginxCache
 */

if (!defined('ABSPATH')) {
	exit;
}

if (!class_exists('WC_Cpanel_Cache_Status')) {

	final class WC_Cpanel_Cache_Status {

		const OPTION_NAME    = 'cpanel_nginx_cache_last_status';
		const HISTORY_OPTION = 'cpanel_nginx_cache_history';
		const TEST_OPTION    = 'cpanel_nginx_cache_last_test';
		const STATE_OPTION   = 'cpanel_nginx_cache_state';
		const HISTORY_LIMIT  = 10;

		/**
		 * Normalise a result entry.
		 *
		 * @param array $entry Raw entry.
		 * @return array
		 */
		private function normalize(array $entry) {
			return array(
				'success'         => !empty($entry['success']),
				'timestamp'       => !empty($entry['timestamp']) ? (int) $entry['timestamp'] : time(),
				'reason'          => !empty($entry['reason']) ? sanitize_key((string) $entry['reason']) : 'manual',
				'message'         => isset($entry['message']) ? sanitize_text_field((string) $entry['message']) : '',
				'http_code'       => isset($entry['http_code']) ? (int) $entry['http_code'] : 0,
				'response_body'   => !empty($entry['response_body']) ? wp_kses_post(wp_trim_words((string) $entry['response_body'], 60, '...')) : '',
				'context_summary' => !empty($entry['context_summary']) ? sanitize_text_field((string) $entry['context_summary']) : '',
				'error_class'     => !empty($entry['error_class']) ? sanitize_key((string) $entry['error_class']) : '',
				'trigger'         => !empty($entry['trigger']) ? sanitize_key((string) $entry['trigger']) : '',
				'duration_ms'     => isset($entry['duration_ms']) ? (int) $entry['duration_ms'] : 0,
			);
		}

		/**
		 * Record a purge attempt.
		 *
		 * @param array $entry Result entry.
		 * @return array The stored entry.
		 */
		public function record(array $entry) {
			$entry = $this->normalize($entry);

			update_option(self::OPTION_NAME, $entry, false);

			$history = $this->history();
			array_unshift($history, $entry);
			$history = array_slice($history, 0, self::HISTORY_LIMIT);

			update_option(self::HISTORY_OPTION, $history, false);

			return $entry;
		}

		/**
		 * Last recorded purge attempt.
		 *
		 * @return array
		 */
		public function last() {
			$status = get_option(self::OPTION_NAME, array());

			return is_array($status) ? $status : array();
		}

		/**
		 * Rolling history, newest first.
		 *
		 * @return array
		 */
		public function history() {
			$history = get_option(self::HISTORY_OPTION, array());

			return is_array($history) ? $history : array();
		}

		/**
		 * Store the outcome of the last connection test.
		 *
		 * @param array $check Client test result.
		 * @return array
		 */
		public function record_test(array $check) {
			$entry = array(
				'ok'             => !empty($check['ok']),
				'auth_ok'        => !empty($check['auth_ok']),
				'module_present' => !empty($check['module_present']),
				'http_code'      => isset($check['http_code']) ? (int) $check['http_code'] : 0,
				'duration_ms'    => isset($check['duration_ms']) ? (int) $check['duration_ms'] : 0,
				'url'            => isset($check['url']) ? esc_url_raw((string) $check['url']) : '',
				'message'        => isset($check['message']) ? sanitize_text_field((string) $check['message']) : '',
				'detail'         => isset($check['detail']) ? wp_kses_post((string) $check['detail']) : '',
				'timestamp'      => time(),
			);

			update_option(self::TEST_OPTION, $entry, false);

			return $entry;
		}

		/**
		 * Last connection test result.
		 *
		 * @return array
		 */
		public function last_test() {
			$test = get_option(self::TEST_OPTION, array());

			return is_array($test) ? $test : array();
		}

		/**
		 * Remember the caching state we last applied.
		 *
		 * The NginxCaching UAPI has no status endpoint, so this is a record of
		 * the last enable/disable action performed from WordPress, not a live
		 * reading of the server.
		 *
		 * @param bool   $enabled Whether caching was enabled or disabled.
		 * @param string $source  Where the change came from.
		 * @return array
		 */
		public function record_cache_state($enabled, $source = 'admin') {
			$state = array(
				'enabled'   => (bool) $enabled,
				'timestamp' => time(),
				'source'    => sanitize_key((string) $source),
				'user_id'   => (int) get_current_user_id(),
			);

			update_option(self::STATE_OPTION, $state, false);

			return $state;
		}

		/**
		 * Last applied caching state, or an empty array when unknown.
		 *
		 * @return array { enabled, timestamp, source, user_id }
		 */
		public function cache_state() {
			$state = get_option(self::STATE_OPTION, array());

			return is_array($state) ? $state : array();
		}

		/**
		 * Remove all stored results.
		 *
		 * @return void
		 */
		public function clear() {
			delete_option(self::OPTION_NAME);
			delete_option(self::HISTORY_OPTION);
			delete_option(self::TEST_OPTION);
			delete_option(self::STATE_OPTION);
		}
	}
}
