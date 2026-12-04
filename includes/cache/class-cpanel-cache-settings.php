<?php
/**
 * Settings storage and sanitisation for the cPanel NGINX cache manager.
 *
 * The option names are intentionally unchanged from the original implementation
 * so existing installations keep their saved credentials and trigger choices.
 *
 * @package CpanelNginxCache
 */

if (!defined('ABSPATH')) {
	exit;
}

if (!class_exists('WC_Cpanel_Cache_Settings')) {

	final class WC_Cpanel_Cache_Settings {

		const OPTION_GROUP = 'cpanel_nginx_cache_options';
		const OPTION_NAME  = 'cpan_nginx_settings';

		const AUTH_PASSWORD  = 'password';
		const AUTH_API_TOKEN = 'api_token';

		/** @var array|null */
		private $cache = null;

		/** @var WC_Cpanel_Cache_Crypto|null */
		private $crypto = null;

		/** @var string|null Memoised decrypted secret. */
		private $secret = null;

		/**
		 * Crypto helper.
		 *
		 * @return WC_Cpanel_Cache_Crypto
		 */
		private function crypto() {
			if (null === $this->crypto) {
				$this->crypto = new WC_Cpanel_Cache_Crypto();
			}

			return $this->crypto;
		}

		/**
		 * Whether the token comes from wp-config.php.
		 *
		 * @return bool
		 */
		public function token_from_constant() {
			return '' !== $this->crypto()->token_constant();
		}

		/**
		 * Where the secret comes from: constant, encrypted, plaintext, broken, none.
		 *
		 * @return string
		 */
		public function secret_source() {
			if ($this->token_from_constant()) {
				return 'constant';
			}

			$stored = (string) $this->get('cpanel_password');

			if ('' === $stored) {
				return 'none';
			}

			if (!$this->crypto()->is_encrypted($stored)) {
				return 'plaintext';
			}

			if (false === $this->crypto()->decrypt($stored)) {
				return 'broken';
			}

			return WC_Cpanel_Cache_Crypto::KEY_DERIVED === $this->crypto()->stored_key_id($stored)
				? 'encrypted_salts'
				: 'encrypted';
		}

		/**
		 * The usable API secret, decrypted when needed.
		 *
		 * @return string
		 */
		public function secret() {
			if (null !== $this->secret) {
				return $this->secret;
			}

			$constant = $this->crypto()->token_constant();

			if ('' !== $constant) {
				$this->secret = $constant;

				return $this->secret;
			}

			$stored = (string) $this->get('cpanel_password');

			if ('' === $stored) {
				$this->secret = '';

				return $this->secret;
			}

			if (!$this->crypto()->is_encrypted($stored)) {
				$this->secret = $stored;

				return $this->secret;
			}

			$plain        = $this->crypto()->decrypt($stored);
			$this->secret = false === $plain ? '' : $plain;

			return $this->secret;
		}

		/**
		 * Encrypt a legacy plain-text secret in place.
		 *
		 * @return void
		 */
		public function maybe_migrate_stored_secret() {
			$stored = (string) $this->get('cpanel_password');

			if ('' !== $this->crypto()->token_constant()) {
				if ('' !== $stored) {
					$options                     = $this->all();
					$options['cpanel_password'] = '';
					$this->update($options);
				}

				return;
			}

			if ('' === $stored) {
				return;
			}

			// Plain text -> ciphertext.
			if (!$this->crypto()->is_encrypted($stored)) {
				if (!$this->crypto()->has_key()) {
					return;
				}

				$encrypted = $this->crypto()->encrypt($stored);

				if (false === $encrypted) {
					return;
				}

				$options                     = $this->all();
				$options['cpanel_password'] = $encrypted;
				$this->update($options);

				return;
			}

			// Salt-derived ciphertext -> stronger key (file or constant).
			if (WC_Cpanel_Cache_Crypto::KEY_DERIVED !== $this->crypto()->stored_key_id($stored)) {
				return;
			}

			$plain = $this->crypto()->decrypt($stored);

			if (false === $plain || '' === $plain) {
				return;
			}

			$encrypted = $this->crypto()->encrypt($plain);

			if (false === $encrypted || $encrypted === $stored) {
				return;
			}

			$options                     = $this->all();
			$options['cpanel_password'] = $encrypted;
			$this->update($options);
		}

		/**
		 * Default option values.
		 *
		 * @return array
		 */
		public function defaults() {
			return array(
				'cpanel_url'         => '',
				'cpanel_username'    => '',
				'cpanel_password'    => '',
				'cpanel_auth_method' => self::AUTH_PASSWORD,
				'cpanel_verify_ssl'  => 0,
				'cpanel_auto_clear'  => 0,
				'purge_events'       => $this->default_trigger_keys(),
				'queue_delay'        => 15,
			);
		}

		/**
		 * All trigger keys, used as the default selection.
		 *
		 * Resolved from the trigger map so the two can never drift apart.
		 *
		 * @return array
		 */
		private function default_trigger_keys() {
			if (class_exists('WC_Cpanel_Cache_Triggers')) {
				return array_keys(WC_Cpanel_Cache_Triggers::map());
			}

			return array();
		}

		/**
		 * Full option set, merged over defaults.
		 *
		 * @return array
		 */
		public function all() {
			if (null === $this->cache) {
				$stored = get_option(self::OPTION_NAME, array());
				$merged = wp_parse_args(is_array($stored) ? $stored : array(), $this->defaults());

				if (!is_array($merged['purge_events'])) {
					$merged['purge_events'] = array();
				}

				$this->cache = $merged;
			}

			return $this->cache;
		}

		/**
		 * Single option value.
		 *
		 * @param string $key     Option key.
		 * @param mixed  $default Fallback.
		 * @return mixed
		 */
		public function get($key, $default = null) {
			$options = $this->all();

			return array_key_exists($key, $options) ? $options[$key] : $default;
		}

		/**
		 * Drop the in-memory cache so the next read hits the database again.
		 *
		 * @return void
		 */
		public function reset() {
			$this->cache  = null;
			$this->secret = null;
		}

		/**
		 * Persist a full option array.
		 *
		 * @param array $options Options to store.
		 * @return void
		 */
		public function update(array $options) {
			$this->cache  = null;
			$this->secret = null;
			update_option(self::OPTION_NAME, $options, false);
			$this->cache  = null;
			$this->secret = null;
		}

		/**
		 * Whether all credentials required for a purge are present.
		 *
		 * @return bool
		 */
		public function is_configured() {
			return !empty($this->get('cpanel_url'))
				&& !empty($this->get('cpanel_username'))
				&& '' !== $this->secret();
		}

		/**
		 * Whether automatic purges are switched on.
		 *
		 * @return bool
		 */
		public function is_auto_clear_enabled() {
			return !empty($this->get('cpanel_auto_clear'));
		}

		/**
		 * Configured auth method, normalised.
		 *
		 * @return string
		 */
		public function auth_method() {
			return self::AUTH_API_TOKEN === $this->get('cpanel_auth_method')
				? self::AUTH_API_TOKEN
				: self::AUTH_PASSWORD;
		}

		/**
		 * HTTP Authorization header value for the cPanel API.
		 *
		 * @return string
		 */
		public function authorization_header() {
			$username = (string) $this->get('cpanel_username');
			$secret   = $this->secret();

			if (self::AUTH_API_TOKEN === $this->auth_method()) {
				return 'cpanel ' . $username . ':' . $secret;
			}

			return 'Basic ' . base64_encode($username . ':' . $secret);
		}

		/**
		 * Any stored secret, for change detection only. Never rendered.
		 *
		 * @return bool
		 */
		public function has_stored_secret() {
			return in_array($this->secret_source(), array('constant', 'encrypted', 'plaintext'), true);
		}

		/**
		 * Normalise a cPanel URL to scheme://host[:port], or '' when invalid.
		 *
		 * @param string $raw Raw URL.
		 * @return string
		 */
		public function normalize_url($raw) {
			$raw = trim((string) $raw);

			if ('' === $raw) {
				return '';
			}

			if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $raw)) {
				$raw = 'https://' . $raw;
			}

			$url = esc_url_raw($raw);
			if ('' === $url) {
				return '';
			}

			$parts = wp_parse_url($url);
			if (empty($parts['scheme']) || empty($parts['host'])) {
				return '';
			}

			if (!in_array(strtolower($parts['scheme']), array('http', 'https'), true)) {
				return '';
			}

			$normalized = strtolower($parts['scheme']) . '://' . $parts['host'];

			if (!empty($parts['port'])) {
				$normalized .= ':' . (int) $parts['port'];
			}

			return untrailingslashit($normalized);
		}

		/**
		 * Sanitise the submitted settings form.
		 *
		 * A blank secret field keeps the stored value so saving unrelated
		 * settings can never wipe the API token.
		 *
		 * @param mixed $input Raw form input.
		 * @return array
		 */
		public function sanitize($input) {
			$input   = is_array($input) ? $input : array();
			$current = $this->all();
			$clean   = $current;

			if (isset($input['cpanel_url'])) {
				$raw = trim((string) $input['cpanel_url']);

				if ('' === $raw) {
					$clean['cpanel_url'] = '';
				} else {
					$url = $this->normalize_url($raw);

					if ('' === $url) {
						add_settings_error(
							self::OPTION_NAME,
							'cpanel_nginx_cache_invalid_url',
							'The cPanel URL must look like https://server.example.com:2083. The previous value was kept.',
							'error'
						);
					} else {
						$clean['cpanel_url'] = $url;
					}
				}
			}

			if (isset($input['cpanel_username'])) {
				$clean['cpanel_username'] = sanitize_text_field((string) $input['cpanel_username']);
			}

			if ($this->crypto()->token_constant() !== '') {
				// The constant wins; never keep a second copy in the database.
				$clean['cpanel_password'] = '';

				if (isset($input['cpanel_password']) && '' !== trim((string) $input['cpanel_password'])) {
					add_settings_error(
						self::OPTION_NAME,
						'cpanel_nginx_cache_constant_token',
						'The API token is managed by the WC_CPANEL_API_TOKEN constant in wp-config.php, so the value you typed was ignored.',
						'warning'
					);
				}
			} elseif (!empty($input['cpanel_clear_secret'])) {
				$clean['cpanel_password'] = '';
			} elseif (isset($input['cpanel_password'])) {
				$secret = trim((string) $input['cpanel_password']);

				if ('' !== $secret) {
					$encrypted = $this->crypto()->encrypt($secret);

					if (false === $encrypted) {
						$clean['cpanel_password'] = sanitize_text_field($secret);
						add_settings_error(
							self::OPTION_NAME,
							'cpanel_nginx_cache_plaintext',
							'The secret was stored in plain text because no encryption key is available. Define WC_CPANEL_CACHE_KEY in wp-config.php and save again to encrypt it.',
							'warning'
						);
					} else {
						$clean['cpanel_password'] = $encrypted;
					}
				}
			}

			$clean['cpanel_auth_method'] = (isset($input['cpanel_auth_method']) && self::AUTH_API_TOKEN === $input['cpanel_auth_method'])
				? self::AUTH_API_TOKEN
				: self::AUTH_PASSWORD;

			$clean['cpanel_verify_ssl'] = !empty($input['cpanel_verify_ssl']) ? 1 : 0;
			$clean['cpanel_auto_clear'] = !empty($input['cpanel_auto_clear']) ? 1 : 0;

			$delay               = isset($input['queue_delay']) ? absint($input['queue_delay']) : 15;
			$clean['queue_delay'] = max(5, min(300, $delay));

			$allowed             = class_exists('WC_Cpanel_Cache_Triggers') ? array_keys(WC_Cpanel_Cache_Triggers::map()) : array();
			$submitted_triggers  = isset($input['purge_events']) && is_array($input['purge_events'])
				? array_map('sanitize_key', $input['purge_events'])
				: array();
			$clean['purge_events'] = array_values(array_intersect($allowed, $submitted_triggers));

			if (!empty($clean['cpanel_auto_clear']) && empty($clean['purge_events'])) {
				add_settings_error(
					self::OPTION_NAME,
					'cpanel_nginx_cache_no_triggers',
					'Automatic purge is enabled, but no trigger events were selected. Select at least one event or turn automatic purge off.',
					'warning'
				);
			}

			if (empty($clean['cpanel_url']) && !empty($clean['cpanel_auto_clear'])) {
				add_settings_error(
					self::OPTION_NAME,
					'cpanel_nginx_cache_no_url',
					'Automatic purge is enabled, but no cPanel URL is saved. Purges will be skipped until the connection is configured.',
					'warning'
				);
			}

			$this->cache  = $clean;
			$this->secret = null;

			return $clean;
		}
	}
}
