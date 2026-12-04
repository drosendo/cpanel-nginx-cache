<?php
/**
 * At-rest protection for the cPanel API token.
 *
 * WordPress runs the same PHP that would decrypt a secret, so encryption only
 * helps when the key lives somewhere the ciphertext does not. Two supported
 * modes, in order of preference:
 *
 *   1. WC_CPANEL_API_TOKEN in wp-config.php — the token never enters the
 *      database, so dumps, backups, and staging clones never contain it.
 *   2. WC_CPANEL_CACHE_KEY in wp-config.php — the token stays editable in the
 *      admin UI but is stored as an authenticated ciphertext.
 *
 * Without either constant the value is stored as plain text and the admin
 * screen says so explicitly. Encryption with a key kept in the same database
 * would be theatre and is deliberately not offered.
 *
 * @package CpanelNginxCache
 */

if (!defined('ABSPATH')) {
	exit;
}

if (!class_exists('WC_Cpanel_Cache_Crypto')) {

	final class WC_Cpanel_Cache_Crypto {

		const PREFIX  = 'wcenc';
		const VERSION = 1;

		/** Key id for the dedicated WC_CPANEL_CACHE_KEY constant. */
		const KEY_DEDICATED = 'c1';

		/** Key id for the auto-provisioned key file outside the web root. */
		const KEY_FILE = 'k1';

		/** Key id for the value derived from the WordPress salts. */
		const KEY_DERIVED = 's1';

		/**
		 * Token supplied through wp-config.php.
		 *
		 * @return string
		 */
		public function token_constant() {
			if (!defined('WC_CPANEL_API_TOKEN')) {
				return '';
			}

			return trim((string) WC_CPANEL_API_TOKEN);
		}

		/**
		 * Whether a dedicated encryption key is configured.
		 *
		 * @return bool
		 */
		public function uses_dedicated_key() {
			return defined('WC_CPANEL_CACHE_KEY') && '' !== trim((string) WC_CPANEL_CACHE_KEY);
		}

		/**
		 * Path of the auto-provisioned key file.
		 *
		 * Sits next to the document root, not inside it, so a web-root file read
		 * or a database export never includes it.
		 *
		 * @return string
		 */
		public function key_file_path() {
			$path = defined('ABSPATH') ? dirname(untrailingslashit(ABSPATH)) . '/.wc-cache-key' : '';

			return (string) apply_filters('wc_cpanel_cache_key_file', $path);
		}

		/**
		 * Read the key file, optionally creating it.
		 *
		 * @param bool $create Create the file when missing.
		 * @return string 32 raw bytes, or '' when unavailable.
		 */
		private function file_key($create = false) {
			$path = $this->key_file_path();

			if ('' === $path) {
				return '';
			}

			if (is_readable($path)) {
				$decoded = base64_decode(trim((string) file_get_contents($path)), true); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

				if (false !== $decoded && 32 === strlen($decoded)) {
					return $decoded;
				}
			}

			if (!$create) {
				return '';
			}

			$key = random_bytes(32);
			$fh  = @fopen($path, 'xb'); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

			if (false === $fh) {
				// Lost a race, or the directory is not writable.
				if (is_readable($path)) {
					$decoded = base64_decode(trim((string) file_get_contents($path)), true); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

					return (false !== $decoded && 32 === strlen($decoded)) ? $decoded : '';
				}

				return '';
			}

			fwrite($fh, base64_encode($key)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			fclose($fh); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			@chmod($path, 0600); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

			return $key;
		}

		/**
		 * Resolve key material for a key id.
		 *
		 * @param string|null $key_id Key id, or null for the best available.
		 * @param bool        $create Allow creating the key file when encrypting.
		 * @return array { id, key }
		 */
		private function key_material($key_id = null, $create = false) {
			$dedicated = $this->dedicated_key();

			if (null === $key_id) {
				if ('' !== $dedicated) {
					return array('id' => self::KEY_DEDICATED, 'key' => $dedicated);
				}

				$file = $this->file_key($create);

				if ('' !== $file) {
					return array('id' => self::KEY_FILE, 'key' => $file);
				}

				return array('id' => self::KEY_DERIVED, 'key' => $this->derived_key());
			}

			if (self::KEY_DEDICATED === $key_id) {
				return array('id' => self::KEY_DEDICATED, 'key' => $dedicated);
			}

			if (self::KEY_FILE === $key_id) {
				return array('id' => self::KEY_FILE, 'key' => $this->file_key(false));
			}

			if (self::KEY_DERIVED === $key_id) {
				return array('id' => self::KEY_DERIVED, 'key' => $this->derived_key());
			}

			return array('id' => '', 'key' => '');
		}

		/**
		 * Decode the configured key to 32 raw bytes.
		 *
		 * Accepts base64 (recommended), 64 hex characters, or any string of at
		 * least 32 characters which is then hashed to 32 bytes.
		 *
		 * @return string
		 */
		private function dedicated_key() {
			if (!defined('WC_CPANEL_CACHE_KEY')) {
				return '';
			}

			$raw = trim((string) WC_CPANEL_CACHE_KEY);

			if ('' === $raw) {
				return '';
			}

			$decoded = base64_decode($raw, true);
			if (false !== $decoded && 32 === strlen($decoded)) {
				return $decoded;
			}

			if (32 === strlen($raw) && ctype_xdigit($raw)) {
				$bin = hex2bin($raw);
				if (false !== $bin) {
					return $bin;
				}
			}

			if (strlen($raw) >= 32) {
				return hash('sha256', $raw, true);
			}

			return '';
		}

		/**
		 * Key derived from the WordPress salts.
		 *
		 * Last-resort fallback so encryption still works when the account home is
		 * not writable. Rotating the salts makes these values unreadable, which the
		 * admin screen reports as "cannot decrypt".
		 *
		 * @return string
		 */
		private function derived_key() {
			if (!defined('AUTH_KEY') || '' === (string) AUTH_KEY) {
				return '';
			}

			$material = (string) AUTH_KEY
				. '|' . (defined('SECURE_AUTH_SALT') ? (string) SECURE_AUTH_SALT : '')
				. '|' . (defined('NONCE_SALT') ? (string) NONCE_SALT : '');

			return hash_hkdf('sha256', $material, 32, 'wc-cpanel-cache-v1');
		}

		/**
		 * Key id used by a stored ciphertext.
		 *
		 * @param string $value Stored value.
		 * @return string
		 */
		public function stored_key_id($value) {
			if (!$this->is_encrypted($value)) {
				return '';
			}

			$parts = explode(':', (string) $value);

			return isset($parts[2]) ? $parts[2] : '';
		}

		/**
		 * Whether encryption is possible at all.
		 *
		 * @return bool
		 */
		public function has_key() {
			$material = $this->key_material(null, false);

			return '' !== $material['key'];
		}

		/**
		 * Whether a value is one of our ciphertexts.
		 *
		 * @param string $value Stored value.
		 * @return bool
		 */
		public function is_encrypted($value) {
			return is_string($value) && 0 === strpos($value, self::PREFIX . ':');
		}

		/**
		 * Encrypt a secret.
		 *
		 * @param string $plain Plain secret.
		 * @return string|false Ciphertext, or false when unavailable.
		 */
		public function encrypt($plain) {
			$plain = (string) $plain;

			if ('' === $plain) {
				return '';
			}

			$material = $this->key_material(null, true);

			if ('' === $material['key']) {
				return false;
			}

			if (function_exists('sodium_crypto_secretbox') && defined('SODIUM_CRYPTO_SECRETBOX_NONCEBYTES')) {
				try {
					$nonce      = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
					$ciphertext = sodium_crypto_secretbox($plain, $nonce, $material['key']);
				} catch (Throwable $e) {
					return false;
				}

				return implode(
					':',
					array(
						self::PREFIX,
						(string) self::VERSION,
						$material['id'],
						'x',
						base64_encode($nonce),
						base64_encode($ciphertext),
					)
				);
			}

			if (function_exists('openssl_encrypt')) {
				$nonce = random_bytes(12);
				$tag   = '';
				$ct    = openssl_encrypt($plain, 'aes-256-gcm', $material['key'], OPENSSL_RAW_DATA, $nonce, $tag, '', 16);

				if (false === $ct) {
					return false;
				}

				return implode(
					':',
					array(
						self::PREFIX,
						(string) self::VERSION,
						$material['id'],
						'g',
						base64_encode($nonce),
						base64_encode($tag . $ct),
					)
				);
			}

			return false;
		}

		/**
		 * Decrypt a secret.
		 *
		 * @param string $value Stored value (ciphertext or legacy plaintext).
		 * @return string|false Plaintext, legacy value, or false on failure.
		 */
		public function decrypt($value) {
			$value = (string) $value;

			if ('' === $value) {
				return '';
			}

			if (!$this->is_encrypted($value)) {
				return $value;
			}

			$parts = explode(':', $value);

			if (6 !== count($parts) || (string) self::VERSION !== $parts[1]) {
				return false;
			}

			$key_id     = $parts[2];
			$cipher     = $parts[3];
			$nonce      = base64_decode($parts[4], true);
			$ciphertext = base64_decode($parts[5], true);

			if (false === $nonce || false === $ciphertext) {
				return false;
			}

			$material = $this->key_material($key_id);

			if ('' === $material['key']) {
				return false;
			}

			try {
				if ('x' === $cipher) {
					if (!function_exists('sodium_crypto_secretbox_open')
						|| !defined('SODIUM_CRYPTO_SECRETBOX_NONCEBYTES')
						|| strlen($nonce) !== SODIUM_CRYPTO_SECRETBOX_NONCEBYTES
						|| strlen($ciphertext) <= SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
						return false;
					}

					$plain = sodium_crypto_secretbox_open($ciphertext, $nonce, $material['key']);

					return false === $plain ? false : $plain;
				}

				if ('g' === $cipher) {
					// 12-byte nonce + 16-byte tag, both mandatory for GCM.
					if (!function_exists('openssl_decrypt') || 12 !== strlen($nonce) || strlen($ciphertext) < 17) {
						return false;
					}

					$tag   = substr($ciphertext, 0, 16);
					$ct    = substr($ciphertext, 16);
					$plain = openssl_decrypt($ct, 'aes-256-gcm', $material['key'], OPENSSL_RAW_DATA, $nonce, $tag);

					return false === $plain ? false : $plain;
				}
			} catch (Throwable $e) {
				// A corrupted or foreign ciphertext must never take the screen down.
				return false;
			}

			return false;
		}

		/**
		 * Short label describing the cipher used, for the admin screen.
		 *
		 * @return string
		 */
		public function cipher_label() {
			if (function_exists('sodium_crypto_secretbox')) {
				return 'libsodium secretbox';
			}

			if (function_exists('openssl_encrypt')) {
				return 'AES-256-GCM';
			}

			return 'unavailable';
		}
	}
}
