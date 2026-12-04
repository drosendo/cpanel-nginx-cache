<?php
/**
 * cPanel UAPI transport for the NGINX cache manager.
 *
 * Responsibility: talk to cPanel and classify the outcome. No scheduling,
 * no storage, no rendering.
 *
 * @package CpanelNginxCache
 */

if (!defined('ABSPATH')) {
	exit;
}

if (!class_exists('WC_Cpanel_Cache_Client')) {

	final class WC_Cpanel_Cache_Client {

		/** Seconds allowed for a single HTTP attempt. */
		const TIMEOUT = 12;

		/** @var WC_Cpanel_Cache_Settings */
		private $settings;

		public function __construct(WC_Cpanel_Cache_Settings $settings) {
			$this->settings = $settings;
		}

		/**
		 * Build a cPanel UAPI endpoint URL.
		 *
		 * @param string $function Optional UAPI function.
		 * @return string
		 */
		public function endpoint($function = '') {
			$base = untrailingslashit((string) $this->settings->get('cpanel_url'));
			$url  = $base . '/execute/NginxCaching';

			if ('' !== $function) {
				$url .= '/' . rawurlencode($function);
			}

			return $url;
		}

		/**
		 * Build a failed result.
		 *
		 * @param string $error_class Machine readable class.
		 * @param int    $http_code   HTTP status.
		 * @param string $message     Human readable message.
		 * @param string $body        Raw response body.
		 * @param int    $duration_ms Request duration.
		 * @return array
		 */
		private function fail($error_class, $http_code, $message, $body = '', $duration_ms = 0) {
			return array(
				'ok'          => false,
				'error_class' => $error_class,
				'http_code'   => (int) $http_code,
				'message'     => (string) $message,
				'body'        => (string) $body,
				'duration_ms' => (int) $duration_ms,
			);
		}

		/**
		 * Build a successful result.
		 *
		 * @param string $message     Human readable message.
		 * @param int    $http_code   HTTP status.
		 * @param string $body        Raw response body.
		 * @param int    $duration_ms Request duration.
		 * @return array
		 */
		private function pass($message, $http_code, $body = '', $duration_ms = 0) {
			return array(
				'ok'          => true,
				'error_class' => '',
				'http_code'   => (int) $http_code,
				'message'     => (string) $message,
				'body'        => (string) $body,
				'duration_ms' => (int) $duration_ms,
			);
		}

		/**
		 * Perform a cPanel UAPI GET request.
		 *
		 * Retries once on a transport failure (timeout, DNS, TLS, reset).
		 *
		 * @param string $url     Request URL.
		 * @param int    $attempt Attempt counter.
		 * @return array { response|WP_Error, duration_ms }
		 */
		private function request($url, $attempt = 1) {
			$started = microtime(true);

			$response = wp_remote_get(
				$url,
				array(
					'timeout'   => self::TIMEOUT,
					'headers'   => array(
						'Authorization' => $this->settings->authorization_header(),
						'Accept'        => 'application/json',
					),
					'sslverify' => !empty($this->settings->get('cpanel_verify_ssl')),
					// cPanel responses must never be served from an object cache.
					'blocking'  => true,
				)
			);

			$duration = (int) round((microtime(true) - $started) * 1000);

			if (is_wp_error($response) && $attempt < 2) {
				usleep(300000);
				$retry = $this->request($url, $attempt + 1);

				return array(
					'response'    => $retry['response'],
					'duration_ms' => $duration + $retry['duration_ms'],
				);
			}

			return array(
				'response'    => $response,
				'duration_ms' => $duration,
			);
		}

		/**
		 * Whether a response body is the cPanel login page.
		 *
		 * cPanel answers unauthenticated /execute/ calls with HTTP 200 and the
		 * login document, not with a 401. Detecting that gives a real "bad
		 * credentials" message instead of "invalid JSON".
		 *
		 * @param string $body Response body.
		 * @return bool
		 */
		private function is_login_page($body) {
			if ('' === $body || '{' === substr(ltrim($body), 0, 1)) {
				return false;
			}

			$body = strtolower($body);

			return false !== strpos($body, 'cpanel login')
				|| false !== strpos($body, 'cprelogin')
				|| false !== strpos($body, 'id="login_submit"');
		}

		/**
		 * Merge errors and messages from a cPanel UAPI payload.
		 *
		 * @param array $data Decoded payload.
		 * @return array { status, errors, messages }
		 */
		private function read_payload(array $data) {
			$result = isset($data['result']) && is_array($data['result']) ? $data['result'] : $data;

			$status = 0;
			if (isset($result['status'])) {
				$status = (int) $result['status'];
			} elseif (isset($data['status'])) {
				$status = (int) $data['status'];
			}

			$errors   = array();
			$messages = array();

			foreach (array($result, $data) as $source) {
				if (!empty($source['errors']) && is_array($source['errors'])) {
					$errors = array_merge($errors, $source['errors']);
				}
				if (!empty($source['messages']) && is_array($source['messages'])) {
					$messages = array_merge($messages, $source['messages']);
				}
			}

			return array(
				'status'   => $status,
				'errors'   => array_values(array_filter(array_map('strval', $errors))),
				'messages' => array_values(array_filter(array_map('strval', $messages))),
			);
		}

		/**
		 * Map a cPanel error string onto a machine readable class.
		 *
		 * @param string $message Error text.
		 * @return string
		 */
		private function classify_message($message) {
			$message = strtolower((string) $message);

			if (false !== strpos($message, 'failed to load module')) {
				return 'module_missing';
			}

			if (false !== strpos($message, 'could not find the function')) {
				return 'function_missing';
			}

			if (false !== strpos($message, 'not enabled')
				|| false !== strpos($message, 'not available')
				|| false !== strpos($message, 'disabled')
				|| false !== strpos($message, 'is not active')) {
				return 'not_enabled';
			}

			if (false !== strpos($message, 'login') || false !== strpos($message, 'password')
				|| false !== strpos($message, 'token') || false !== strpos($message, 'auth')) {
				return 'auth';
			}

			return 'api_error';
		}

		/**
		 * Call one of the NginxCaching UAPI functions.
		 *
		 * The module only exposes clear_cache, enable_cache, disable_cache, and
		 * reset_cache_config. None of them take parameters and there is no status
		 * endpoint, so callers must track the resulting state themselves.
		 *
		 * @param string $function UAPI function name.
		 * @return array { ok, error_class, http_code, message, body, duration_ms }
		 */
		public function call($function) {
			if (!$this->settings->is_configured()) {
				return $this->fail(
					'config',
					0,
					'Missing cPanel credentials. Save the cPanel URL, username, and password or API token first.'
				);
			}

			$url    = $this->endpoint($function);
			$result = $this->request($url);
			$resp   = $result['response'];
			$ms     = $result['duration_ms'];

			if (is_wp_error($resp)) {
				return $this->fail('network', 0, $resp->get_error_message(), '', $ms);
			}

			$code = (int) wp_remote_retrieve_response_code($resp);
			$body = (string) wp_remote_retrieve_body($resp);

			if (401 === $code || 403 === $code) {
				return $this->fail(
					'auth',
					$code,
					sprintf('cPanel rejected the credentials (HTTP %d). Check the username and API token.', $code),
					$body,
					$ms
				);
			}

			if (404 === $code) {
				return $this->fail(
					'module_missing',
					$code,
					'The NginxCaching module is not available on this cPanel server (HTTP 404).',
					$body,
					$ms
				);
			}

			if ($this->is_login_page($body)) {
				return $this->fail(
					'auth',
					$code,
					'cPanel returned its login page instead of an API response. The username or API token is not accepted.',
					$body,
					$ms
				);
			}

			$data = json_decode($body, true);

			if (!is_array($data)) {
				return $this->fail(
					'invalid_response',
					$code,
					sprintf('cPanel returned an unexpected, non-JSON response (HTTP %d).', $code),
					$body,
					$ms
				);
			}

			$payload = $this->read_payload($data);

			if (1 === $payload['status'] && empty($payload['errors'])) {
				$message = !empty($payload['messages'])
					? implode(', ', $payload['messages'])
					: $this->default_message($function);

				return $this->pass($message, $code, $body, $ms);
			}

			$message = !empty($payload['errors'])
				? implode(', ', $payload['errors'])
				: 'The cPanel API did not confirm a successful cache purge.';

			return $this->fail($this->classify_message($message), $code, $message, $body, $ms);
		}

		/**
		 * Default success message for a UAPI function.
		 *
		 * @param string $function Function name.
		 * @return string
		 */
		private function default_message($function) {
			$messages = array(
				'enable_cache'        => 'NGINX caching enabled.',
				'disable_cache'       => 'NGINX caching disabled.',
				'reset_cache_config'  => 'NGINX cache configuration reset.',
			);

			return isset($messages[$function]) ? $messages[$function] : 'NGINX cache cleared successfully.';
		}

		/**
		 * Clear the account's NGINX cache.
		 *
		 * @return array
		 */
		public function clear_cache() {
			return $this->call('clear_cache');
		}

		/**
		 * Enable NGINX caching for the account.
		 *
		 * @return array
		 */
		public function enable_cache() {
			return $this->call('enable_cache');
		}

		/**
		 * Disable NGINX caching for the account.
		 *
		 * @return array
		 */
		public function disable_cache() {
			return $this->call('disable_cache');
		}

		/**
		 * Reset the account's NGINX caching configuration.
		 *
		 * @return array
		 */
		public function reset_cache_config() {
			return $this->call('reset_cache_config');
		}

		/**
		 * Non-destructive connectivity check.
		 *
		 * The module exposes no read-only function, so this probes a legal but
		 * non-existent function name. cPanel then answers with one of:
		 *   - "could not find the function ... in the module NginxCaching"  => module present
		 *   - "Failed to load module ..."                                   => module absent
		 *
		 * That distinction cannot be made from the module root, which always
		 * fails with a Perl module-name error.
		 *
		 * @return array
		 */
		public function test_connection() {
			if (!$this->settings->is_configured()) {
				return array(
					'ok'             => false,
					'auth_ok'        => false,
					'module_present' => false,
					'http_code'      => 0,
					'duration_ms'    => 0,
					'url'            => $this->endpoint(),
					'message'        => 'Missing cPanel credentials.',
					'detail'         => '',
				);
			}

			$url    = $this->endpoint('wcprobe');
			$result = $this->request($url);
			$resp   = $result['response'];
			$ms     = $result['duration_ms'];

			if (is_wp_error($resp)) {
				return array(
					'ok'             => false,
					'auth_ok'        => false,
					'module_present' => false,
					'http_code'      => 0,
					'duration_ms'    => $ms,
					'url'            => $url,
					'message'        => 'Could not reach cPanel: ' . $resp->get_error_message(),
					'detail'         => '',
				);
			}

			$code = (int) wp_remote_retrieve_response_code($resp);
			$body = (string) wp_remote_retrieve_body($resp);
			$auth = !in_array($code, array(401, 403), true) && !$this->is_login_page($body);

			if (!$auth) {
				return array(
					'ok'             => false,
					'auth_ok'        => false,
					'module_present' => false,
					'http_code'      => $code,
					'duration_ms'    => $ms,
					'url'            => $url,
					'message'        => 'cPanel did not accept the credentials.',
					'detail'         => $this->excerpt($body),
				);
			}

			$data = json_decode($body, true);

			if (!is_array($data)) {
				return array(
					'ok'             => false,
					'auth_ok'        => true,
					'module_present' => 404 !== $code,
					'http_code'      => $code,
					'duration_ms'    => $ms,
					'url'            => $url,
					'message'        => sprintf('cPanel answered with a non-JSON response (HTTP %d).', $code),
					'detail'         => $this->excerpt($body),
				);
			}

			$payload     = $this->read_payload($data);
			$errors_text = strtolower(implode(' ', $payload['errors']));

			$module_present = false;
			$message        = '';

			if (false !== strpos($errors_text, 'failed to load module')) {
				$message = 'The NginxCaching module is not available on this server. Ask the host to enable ea-nginx caching for the account.';
			} elseif (false !== strpos($errors_text, 'could not find the function')) {
				$module_present = true;
				$message        = 'cPanel reachable, credentials accepted, NginxCaching module available.';
			} elseif (1 === $payload['status']) {
				$module_present = true;
				$message        = 'cPanel reachable, credentials accepted.';
			} else {
				$message = 'cPanel accepted the credentials but returned an unexpected answer.';
			}

			return array(
				'ok'             => $module_present,
				'auth_ok'        => true,
				'module_present' => $module_present,
				'http_code'      => $code,
				'duration_ms'    => $ms,
				'url'            => $url,
				'message'        => $message,
				'detail'         => $this->excerpt($body),
			);
		}

		/**
		 * Short, single line response excerpt for display.
		 *
		 * @param string $body Response body.
		 * @return string
		 */
		private function excerpt($body) {
			return wp_trim_words(wp_strip_all_tags((string) $body), 30, '...');
		}
	}
}
