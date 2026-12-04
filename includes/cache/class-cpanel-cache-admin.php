<?php
/**
 * Admin UI for the cPanel NGINX cache manager.
 *
 * @package CpanelNginxCache
 */

if (!defined('ABSPATH')) {
	exit;
}

if (!class_exists('WC_Cpanel_Cache_Admin')) {

	final class WC_Cpanel_Cache_Admin {

		const PAGE_SLUG    = 'cpanel-nginx-cache';
		const ACTION_PURGE = 'cpanel_nginx_cache_purge';
		const ACTION_TEST  = 'cpanel_nginx_cache_test';
		const ACTION_STATE = 'cpanel_nginx_cache_state';
		const FLASH_KEY    = 'cpanel_nginx_cache_flash_';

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

			add_action('admin_menu', array($this, 'add_page'));
			add_action('admin_init', array($this, 'register_settings'));
			add_action('admin_init', array($this, 'maybe_handle_form_post'), 5);
			add_action('admin_bar_menu', array($this, 'add_admin_bar_node'), 100);
			add_action('admin_enqueue_scripts', array($this, 'enqueue_assets'));
			add_action('admin_post_' . self::ACTION_PURGE, array($this, 'handle_admin_bar_purge'));
			add_action('admin_notices', array($this, 'render_flash_notice'));
			add_action('update_option_' . WC_Cpanel_Cache_Settings::OPTION_NAME, array($this, 'on_option_updated'), 10, 3);
			add_action('add_option_' . WC_Cpanel_Cache_Settings::OPTION_NAME, array($this, 'on_option_added'), 10, 2);
		}

		// ------------------------------------------------------------------
		// Registration
		// ------------------------------------------------------------------

		/**
		 * Register the settings page under Settings.
		 *
		 * @return void
		 */
		public function add_page() {
			add_options_page(
				'cPanel Nginx Cache',
				'cPanel Nginx Cache',
				'manage_options',
				self::PAGE_SLUG,
				array($this, 'render_page')
			);
		}

		/**
		 * Register the option, sections, and fields.
		 *
		 * @return void
		 */
		public function register_settings() {
			register_setting(
				WC_Cpanel_Cache_Settings::OPTION_GROUP,
				WC_Cpanel_Cache_Settings::OPTION_NAME,
				array(
					'type'              => 'array',
					'sanitize_callback' => array($this->settings, 'sanitize'),
					'default'           => array(),
				)
			);

			add_settings_section(
				'cpanel_nginx_api_section',
				'API Configuration',
				array($this, 'render_api_section_intro'),
				self::PAGE_SLUG
			);

			$api_fields = array(
				'cpanel_url'         => array('cPanel URL', 'render_url_field'),
				'cpanel_username'    => array('cPanel Username', 'render_username_field'),
				'cpanel_auth_method' => array('Authentication Method', 'render_auth_method_field'),
				'cpanel_password'    => array('Password / API Token', 'render_secret_field'),
				'cpanel_verify_ssl'  => array('SSL Verification', 'render_verify_ssl_field'),
			);

			foreach ($api_fields as $id => $field) {
				add_settings_field(
					$id,
					$field[0],
					array($this, $field[1]),
					self::PAGE_SLUG,
					'cpanel_nginx_api_section'
				);
			}

			add_settings_section(
				'cpanel_nginx_purge_section',
				'Automatic Purge Settings',
				array($this, 'render_purge_section_intro'),
				self::PAGE_SLUG
			);

			$purge_fields = array(
				'cpanel_auto_clear' => array('Enable Automatic Background Purge', 'render_auto_clear_field'),
				'purge_events'      => array('Trigger Events', 'render_triggers_field'),
				'queue_delay'       => array('Background Queue Delay', 'render_queue_delay_field'),
			);

			foreach ($purge_fields as $id => $field) {
				add_settings_field(
					$id,
					$field[0],
					array($this, $field[1]),
					self::PAGE_SLUG,
					'cpanel_nginx_purge_section'
				);
			}
		}

		/**
		 * Load the screen assets, only on this settings page.
		 *
		 * @param string $hook_suffix Current admin page hook.
		 * @return void
		 */
		public function enqueue_assets($hook_suffix) {
			if ('settings_page_' . self::PAGE_SLUG !== $hook_suffix) {
				return;
			}

			$dir = defined('CPANEL_NGINX_CACHE_DIR') ? CPANEL_NGINX_CACHE_DIR : get_stylesheet_directory();
			$uri = defined('CPANEL_NGINX_CACHE_URL') ? CPANEL_NGINX_CACHE_URL : get_stylesheet_directory_uri();

			$css = '/assets/css/cpanel-cache-admin.css';
			$js  = '/assets/js/cpanel-cache-admin.js';

			wp_enqueue_style(
				'wc-cpanel-cache-admin',
				$uri . $css,
				array(),
				file_exists($dir . $css) ? (string) filemtime($dir . $css) : '1.0.0'
			);

			wp_enqueue_script(
				'wc-cpanel-cache-admin',
				$uri . $js,
				array(),
				file_exists($dir . $js) ? (string) filemtime($dir . $js) : '1.0.0',
				true
			);
		}

		// ------------------------------------------------------------------
		// Field renderers
		// ------------------------------------------------------------------

		/**
		 * API section intro text.
		 *
		 * @return void
		 */
		public function render_api_section_intro() {
			echo '<p class="wc-cache-field__hint">Credentials for the cPanel <code>NginxCaching</code> UAPI. That module only supports enable, disable, clear, and configuration reset — there is no status endpoint and no per-URL purge, so this screen tracks the state it applied itself. An API token is preferred over a password.</p>';
		}

		/**
		 * Purge section intro text.
		 *
		 * @return void
		 */
		public function render_purge_section_intro() {
			echo '<p>Automatic purges are queued and executed in the background through WP-Cron. Multiple changes inside the queue delay window are batched into one purge request.</p>';
		}

		/**
		 * cPanel URL field.
		 *
		 * @return void
		 */
		public function render_url_field() {
			printf(
				'<input type="text" id="cpanel_url" name="%1$s[cpanel_url]" value="%2$s" class="regular-text" placeholder="https://server.hostname.com:2083" />',
				esc_attr(WC_Cpanel_Cache_Settings::OPTION_NAME),
				esc_attr((string) $this->settings->get('cpanel_url'))
			);
			echo '<p class="wc-cache-field__hint">Include the scheme, host, and cPanel port — for example <code>https://server.hostname.com:2083</code>.</p>';
		}

		/**
		 * cPanel username field.
		 *
		 * @return void
		 */
		public function render_username_field() {
			printf(
				'<input type="text" id="cpanel_username" name="%1$s[cpanel_username]" value="%2$s" class="regular-text" autocomplete="off" />',
				esc_attr(WC_Cpanel_Cache_Settings::OPTION_NAME),
				esc_attr((string) $this->settings->get('cpanel_username'))
			);
			echo '<p class="wc-cache-field__hint">The cPanel account that owns this site.</p>';
		}

		/**
		 * Authentication method radios.
		 *
		 * @return void
		 */
		public function render_auth_method_field() {
			$current    = $this->settings->auth_method();
			$name       = WC_Cpanel_Cache_Settings::OPTION_NAME . '[cpanel_auth_method]';
			$cpanel_url = (string) $this->settings->get('cpanel_url');
			$tokens_url = '' !== $cpanel_url ? untrailingslashit($cpanel_url) . '/frontend/jupiter/security/tokens.html' : '';
			?>
			<fieldset class="wc-cache-radio-group">
				<legend class="screen-reader-text">Authentication method</legend>
				<label>
					<input type="radio" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr(WC_Cpanel_Cache_Settings::AUTH_API_TOKEN); ?>" <?php checked($current, WC_Cpanel_Cache_Settings::AUTH_API_TOKEN); ?> />
					<span>
						<strong>API token</strong> — recommended
						<span class="wc-cache-field__hint">Create one in cPanel &rarr; Security &rarr; Manage API Tokens and give it the Nginx Caching feature.</span>
					</span>
				</label>
				<label>
					<input type="radio" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr(WC_Cpanel_Cache_Settings::AUTH_PASSWORD); ?>" <?php checked($current, WC_Cpanel_Cache_Settings::AUTH_PASSWORD); ?> />
					<span>
						<strong>Password</strong> — legacy fallback
						<span class="wc-cache-field__hint">Basic authentication, for cPanel accounts without API token support.</span>
					</span>
				</label>
			</fieldset>
			<?php if ('' !== $tokens_url) : ?>
				<p class="wc-cache-field__hint">
					<a href="<?php echo esc_url($tokens_url); ?>" target="_blank" rel="noopener noreferrer">Open cPanel API Tokens &nearr;</a>
				</p>
			<?php endif; ?>
			<?php
		}

		/**
		 * Secret field. The stored value is never rendered back to the browser.
		 *
		 * @return void
		 */
		public function render_secret_field() {
			$name   = WC_Cpanel_Cache_Settings::OPTION_NAME;
			$source = $this->settings->secret_source();

			if ('constant' === $source) {
				?>
				<p class="wc-cache-secret-state">
					<span class="wc-cache-pill wc-cache-pill--ok">wp-config</span>
					<span>Defined as <code>WC_CPANEL_API_TOKEN</code> — never stored in the database.</span>
				</p>
				<p class="wc-cache-field__hint">Change the constant in <code>wp-config.php</code> to rotate the token. Nothing to edit here.</p>
				<?php
				return;
			}
			?>
			<div class="wc-cache-input-row">
				<input
					type="password"
					id="cpanel_password"
					name="<?php echo esc_attr($name); ?>[cpanel_password]"
					value=""
					class="regular-text"
					autocomplete="new-password"
					placeholder="<?php echo $this->settings->has_stored_secret() ? esc_attr('Leave blank to keep the stored secret') : esc_attr('Paste the API token or password'); ?>"
				/>
				<button type="button" class="wc-cache-toggle-secret" data-wc-cache-secret-toggle aria-pressed="false" aria-label="Show secret">Show</button>
			</div>
			<?php

			$badges = array(
				'encrypted'       => array('ok', 'Encrypted'),
				'encrypted_salts' => array('ok', 'Encrypted'),
				'plaintext'       => array('warn', 'Plain text'),
				'broken'          => array('bad', 'Cannot decrypt'),
			);

			if (isset($badges[$source])) {
				?>
				<p class="wc-cache-secret-state">
					<span class="wc-cache-pill wc-cache-pill--<?php echo esc_attr($badges[$source][0]); ?>"><?php echo esc_html($badges[$source][1]); ?></span>
					<label class="wc-cache-check">
						<input type="checkbox" name="<?php echo esc_attr($name); ?>[cpanel_clear_secret]" value="1" />
						Remove the stored secret
					</label>
				</p>
				<?php

				if ('encrypted' === $source) {
					$crypto = new WC_Cpanel_Cache_Crypto();
					printf(
						'<p class="wc-cache-field__hint">Stored with %1$s. The key lives in <code>%2$s</code> (permissions 0600), outside the database and the web root, so database dumps, backups, and staging clones only ever contain the ciphertext.</p>',
						esc_html($crypto->cipher_label()),
						esc_html($crypto->key_file_path())
					);
				} elseif ('encrypted_salts' === $source) {
					?>
					<p class="wc-cache-field__hint">
						Encrypted with a key derived from the WordPress salts. That protects database dumps, but rotating the salts would make this value unreadable. Save the token again once the account home is writable to move it to a standalone key file.
					</p>
					<?php
				} elseif ('plaintext' === $source) {
					?>
					<p class="wc-cache-field__hint">
						<strong>This token is stored in plain text</strong> because the plugin could not create its key file. Saving it again will encrypt it automatically as soon as the account home directory is writable; otherwise define <code>WC_CPANEL_CACHE_KEY</code> in <code>wp-config.php</code>.
					</p>
					<?php
				} else {
					?>
					<p class="wc-cache-field__hint">
						The stored secret cannot be decrypted — the encryption key changed. Paste the token again.
					</p>
					<?php
				}
			} else {
				?>
				<p class="wc-cache-field__hint">No secret stored yet.</p>
				<?php
			}
			?>
			<?php
		}

		/**
		 * SSL verification checkbox.
		 *
		 * @return void
		 */
		public function render_verify_ssl_field() {
			printf(
				'<label class="wc-cache-check"><input type="checkbox" id="cpanel_verify_ssl" name="%1$s[cpanel_verify_ssl]" value="1" %2$s /> <span>Verify the cPanel SSL certificate during purge requests.</span></label><p class="wc-cache-field__hint">Keep this on when the cPanel URL has a valid certificate. Turn it off only for self-signed or mismatched certificates.</p>',
				esc_attr(WC_Cpanel_Cache_Settings::OPTION_NAME),
				checked(!empty($this->settings->get('cpanel_verify_ssl')), true, false)
			);
		}

		/**
		 * Automatic purge checkbox.
		 *
		 * @return void
		 */
		public function render_auto_clear_field() {
			printf(
				'<label class="wc-cache-check"><input type="checkbox" id="cpanel_auto_clear" name="%1$s[cpanel_auto_clear]" value="1" %2$s /> <span>Queue a purge automatically when the selected events occur.</span></label><p class="wc-cache-field__hint">Events are batched and run in the background through WP-Cron.</p>',
				esc_attr(WC_Cpanel_Cache_Settings::OPTION_NAME),
				checked(!empty($this->settings->get('cpanel_auto_clear')), true, false)
			);
		}

		/**
		 * Trigger checkboxes, driven by the trigger map.
		 *
		 * @return void
		 */
		public function render_triggers_field() {
			$map      = WC_Cpanel_Cache_Triggers::map();
			$selected = (array) $this->settings->get('purge_events', array());
			$count    = count(array_intersect(array_keys($map), $selected));
			?>
			<fieldset class="wc-cache-triggers">
				<legend class="screen-reader-text">Trigger events</legend>
				<div class="wc-cache-triggers__toolbar">
					<span class="wc-cache-triggers__count" data-wc-cache-trigger-count>
						<?php
						printf(
							/* translators: 1: selected trigger count, 2: total trigger count */
							esc_html__('%1$d of %2$d selected', 'cpanel-nginx-cache'),
							(int) $count,
							(int) count($map)
						);
						?>
					</span>
					<span class="wc-cache-triggers__tools">
						<button type="button" class="button-link" data-wc-cache-select="all">Select all</button>
						<span aria-hidden="true">·</span>
						<button type="button" class="button-link" data-wc-cache-select="none">Clear</button>
					</span>
				</div>

				<?php foreach (WC_Cpanel_Cache_Triggers::groups() as $group_key => $group_label) : ?>
					<?php
					$group_items = array();
					foreach ($map as $key => $trigger) {
						if (isset($trigger['group']) && $group_key === $trigger['group']) {
							$group_items[$key] = $trigger;
						}
					}
					if (empty($group_items)) {
						continue;
					}
					?>
					<div class="wc-cache-triggers__section">
						<p class="wc-cache-triggers__legend"><?php echo esc_html($group_label); ?></p>
						<div class="wc-cache-triggers__grid">
							<?php foreach ($group_items as $key => $trigger) : ?>
								<label class="wc-cache-trigger">
									<input type="checkbox" name="<?php echo esc_attr(WC_Cpanel_Cache_Settings::OPTION_NAME); ?>[purge_events][]" value="<?php echo esc_attr($key); ?>" <?php checked(in_array($key, $selected, true), true); ?> />
									<span class="wc-cache-trigger__text">
										<span class="wc-cache-trigger__label"><?php echo esc_html($trigger['label']); ?></span>
										<span class="wc-cache-trigger__desc"><?php echo esc_html($trigger['description']); ?></span>
									</span>
								</label>
							<?php endforeach; ?>
						</div>
					</div>
				<?php endforeach; ?>
			</fieldset>
			<p class="wc-cache-field__hint">Triggers only fire while <strong>Automatic background purge</strong> is switched on.</p>
			<?php
		}

		/**
		 * Queue delay field.
		 *
		 * @return void
		 */
		public function render_queue_delay_field() {
			?>
			<div class="wc-cache-input-row">
				<input type="number" id="queue_delay" min="5" max="300" step="1" name="<?php echo esc_attr(WC_Cpanel_Cache_Settings::OPTION_NAME); ?>[queue_delay]" value="<?php echo esc_attr((string) (int) $this->settings->get('queue_delay', 15)); ?>" class="small-text" />
				<span class="wc-cache-field__hint">seconds — changes inside this window are batched into a single purge request.</span>
			</div>
			<?php
		}

		// ------------------------------------------------------------------
		// Page
		// ------------------------------------------------------------------

		/**
		 * Render the settings page.
		 *
		 * @return void
		 */
		public function render_page() {
			if (!current_user_can('manage_options')) {
				return;
			}

			$status = $this->status->last();
			$test   = $this->status->last_test();
			$state  = $this->status_state($status);
			?>
			<div class="wrap wc-cache-admin">
				<header class="wc-cache-admin__header">
					<div>
						<h1 class="wc-cache-admin__title">cPanel Nginx Cache</h1>
						<p class="wc-cache-admin__subtitle">Clear the NGINX cache cPanel serves for this account — on demand, or automatically when content changes.</p>
					</div>
					<div class="wc-cache-admin__header-status">
						<span class="wc-cache-pill wc-cache-pill--<?php echo esc_attr($state['tone']); ?>"><?php echo esc_html($state['label']); ?></span>
						<?php if ($this->settings->is_configured()) : ?>
							<form method="post" data-wc-cache-busy="Purging…">
								<input type="hidden" name="cpanel_nginx_manual_clear" value="1">
								<?php wp_nonce_field('cpanel_nginx_cache_manual', 'cpanel_nginx_manual_nonce'); ?>
								<button type="submit" class="button wc-cache-btn wc-cache-btn--primary">
									<span class="wc-cache-spinner" aria-hidden="true"></span>
									<span data-wc-cache-label>Clear cache now</span>
								</button>
							</form>
						<?php endif; ?>
					</div>
				</header>

				<?php settings_errors(); ?>

				<div class="wc-cache-admin__layout">
					<div class="wc-cache-admin__main">
						<?php $this->render_setup_checklist($test); ?>

						<section class="wc-cache-card" id="wc-cache-settings">
							<div class="wc-cache-card__head">
								<h2 class="wc-cache-card__title">Settings</h2>
							</div>
							<div class="wc-cache-card__body">
								<form method="post" action="options.php">
									<?php
									settings_fields(WC_Cpanel_Cache_Settings::OPTION_GROUP);
									do_settings_sections(self::PAGE_SLUG);
									submit_button('Save settings', 'primary wc-cache-btn wc-cache-btn--primary', 'submit', true);
									?>
								</form>
							</div>
						</section>

						<section class="wc-cache-card" id="wc-cache-connection">
							<div class="wc-cache-card__head">
								<h2 class="wc-cache-card__title">Connection</h2>
								<form method="post" data-wc-cache-busy="Testing…">
									<input type="hidden" name="cpanel_nginx_test_connection" value="1">
									<?php wp_nonce_field(self::ACTION_TEST, 'cpanel_nginx_test_nonce'); ?>
									<button type="submit" class="button wc-cache-btn wc-cache-btn--secondary">
										<span class="wc-cache-spinner" aria-hidden="true"></span>
										<span data-wc-cache-label>Test connection</span>
									</button>
								</form>
							</div>
							<div class="wc-cache-card__body">
								<p class="wc-cache-field__hint" style="margin-top:0;">Checks reachability, credentials, and that the module answers — without purging anything.</p>
								<?php $this->render_test_result($test); ?>
								<div class="wc-cache-actions">
									<a class="button wc-cache-btn" href="<?php echo esc_url($this->get_purge_url()); ?>">Purge from action URL</a>
									<span class="wc-cache-field__hint" style="margin:0;">Token-protected; expires after 12–24 hours.</span>
								</div>
							</div>
						</section>

						<?php $this->render_history(); ?>
					</div>

					<aside class="wc-cache-admin__rail">
						<?php $this->render_cache_state(); ?>
						<?php $this->render_status_panel($status); ?>
						<?php $this->render_diagnostics(); ?>
					</aside>
				</div>
			</div>
			<?php
		}

		/**
		 * Diagnostics block.
		 *
		 * @return void
		 */
		private function render_diagnostics() {
			$is_production = function_exists('wc_is_production_environment') && wc_is_production_environment();
			$configured    = $this->settings->is_configured();
			$auto          = $this->settings->is_auto_clear_enabled();
			$next_run      = wp_next_scheduled(WC_Cpanel_Cache_Purger::CRON_HOOK);
			$pending       = $this->purger->pending_count();

			$cache_state = $this->status->cache_state();
			$state_label = empty($cache_state)
				? 'Not set'
				: (!empty($cache_state['enabled']) ? 'On' : 'Off');

			$cron_disabled = defined('DISABLE_WP_CRON') && DISABLE_WP_CRON;
			$stuck         = $pending > 0 && !$next_run;

			$rows = array(
				'Environment'     => $is_production ? 'Production' : 'Not production',
				'NGINX caching'   => $configured ? $state_label : '—',
				'Credentials'     => $configured ? 'Configured' : 'Incomplete',
				'Token storage'   => $this->secret_storage_label(),
				'Authentication'  => WC_Cpanel_Cache_Settings::AUTH_API_TOKEN === $this->settings->auth_method() ? 'API token' : 'Password',
				'Automatic purge' => $auto ? 'On' : 'Off',
				'Queue delay'     => (int) $this->settings->get('queue_delay', 15) . ' s',
				'Queued events'   => (string) $pending,
				'Next run'        => $next_run
					? date_i18n(get_option('date_format') . ' ' . get_option('time_format'), (int) $next_run)
					: '—',
			);

			if ($cron_disabled || $stuck) {
				$rows['Queue health'] = $cron_disabled
					? 'WP-Cron is disabled in wp-config'
					: 'Queued but unscheduled — check WP-Cron';
			}
			?>
			<section class="wc-cache-card">
				<div class="wc-cache-card__head">
					<h2 class="wc-cache-card__title">At a glance</h2>
					<?php if (!$is_production) : ?>
						<span class="wc-cache-pill wc-cache-pill--warn">Purging blocked</span>
					<?php elseif (!$configured) : ?>
						<span class="wc-cache-pill wc-cache-pill--warn">Needs setup</span>
					<?php endif; ?>
				</div>
				<div class="wc-cache-card__body">
					<dl class="wc-cache-facts">
						<?php foreach ($rows as $label => $value) : ?>
							<div class="wc-cache-facts__row">
								<dt class="wc-cache-facts__label"><?php echo esc_html($label); ?></dt>
								<dd class="wc-cache-facts__value"><?php echo esc_html($value); ?></dd>
							</div>
						<?php endforeach; ?>
					</dl>
				</div>
			</section>
			<?php
		}

		/**
		 * Last purge result panel.
		 *
		 * @param array $status Stored status.
		 * @return void
		 */
		/**
		 * Actionable guidance for a failed purge.
		 *
		 * @param string $error_class Error class from the client.
		 * @return array|null { title, hint, action, href }
		 */
		private function remediation($error_class) {
			$map = array(
				'config'              => array(
					'title'  => 'Credentials are incomplete',
					'hint'   => 'Add the cPanel URL, username, and API token, then save.',
					'action' => 'Open the settings',
					'href'   => '#wc-cache-settings',
				),
				'auth'                => array(
					'title'  => 'cPanel rejected the credentials',
					'hint'   => 'Create a fresh API token in cPanel and paste it into the secret field. Password mode needs the cPanel account password, not the WordPress one.',
					'action' => 'Update the secret',
					'href'   => '#cpanel_password',
				),
				'module_missing'      => array(
					'title'  => 'The NginxCaching module is missing',
					'hint'   => 'This cPanel server does not expose the NginxCaching UAPI module. Ask the host to enable ea-nginx caching for this account.',
					'action' => '',
					'href'   => '',
				),
				'function_missing'    => array(
					'title'  => 'This cPanel build lacks that function',
					'hint'   => 'The NginxCaching module exists but does not expose the requested function. Ask the host to update ea-nginx.',
					'action' => '',
					'href'   => '',
				),
				'not_enabled'         => array(
					'title'  => 'NGINX caching is off for this account',
					'hint'   => 'Turn on NGINX caching for the domain in cPanel, then purge again.',
					'action' => '',
					'href'   => '',
				),
				'network'             => array(
					'title'  => 'cPanel could not be reached',
					'hint'   => 'Check the URL and port (usually 2083) and confirm the server can make outbound HTTPS requests to itself.',
					'action' => 'Check the URL',
					'href'   => '#cpanel_url',
				),
				'invalid_response'    => array(
					'title'  => 'Unexpected response from cPanel',
					'hint'   => 'The endpoint answered with something that is not JSON. Make sure the URL points at the cPanel service and not at the website.',
					'action' => 'Check the URL',
					'href'   => '#cpanel_url',
				),
				'environment_blocked' => array(
					'title'  => 'Purging is blocked on this install',
					'hint'   => 'This is not the production site, so purges are refused to protect the live cache.',
					'action' => '',
					'href'   => '',
				),
				'lock_busy'           => array(
					'title'  => 'A purge is already running',
					'hint'   => 'Wait a few seconds and try again.',
					'action' => '',
					'href'   => '',
				),
			);

			return isset($map[$error_class]) ? $map[$error_class] : null;
		}

		/**
		 * Three-step setup checklist.
		 *
		 * @param array $test Last connection test.
		 * @return void
		 */
		private function render_setup_checklist(array $test) {
			$selected  = (array) $this->settings->get('purge_events', array());
			$automated = $this->settings->is_auto_clear_enabled() && !empty($selected);

			$steps = array(
				array(
					'label' => 'Save cPanel credentials',
					'hint'  => 'URL, username, and API token',
					'done'  => $this->settings->is_configured(),
					'href'  => '#wc-cache-settings',
				),
				array(
					'label' => 'Verify the connection',
					'hint'  => !empty($test['ok'])
						? sprintf(
							/* translators: %s: time ago */
							esc_html__('Checked %s ago — credentials and module confirmed', 'cpanel-nginx-cache'),
							human_time_diff((int) (isset($test['timestamp']) ? $test['timestamp'] : time()), time())
						)
						: 'Runs automatically when you save; re-check it any time',
					'done'  => !empty($test['ok']),
					'href'  => '#wc-cache-connection',
				),
				array(
					'label' => 'Enable automatic purges',
					'hint'  => 'Choose which events flush the cache',
					'done'  => $automated,
					'href'  => '#cpanel_auto_clear',
				),
			);

			$complete = 0;
			foreach ($steps as $step) {
				if ($step['done']) {
					$complete++;
				}
			}

			if (count($steps) === $complete) {
				?>
				<p class="wc-cache-setup-done">
					<span class="wc-cache-setup-done__icon" aria-hidden="true">✓</span>
					<?php
					printf(
						/* translators: %d: number of enabled triggers */
						esc_html__('Setup complete — %d events will queue a purge automatically.', 'cpanel-nginx-cache'),
						(int) count($selected)
					);
					?>
				</p>
				<?php
				return;
			}
			?>
			<section class="wc-cache-card wc-cache-card--setup" aria-labelledby="wc-cache-setup-title">
				<div class="wc-cache-card__head">
					<h2 class="wc-cache-card__title" id="wc-cache-setup-title">Finish setup</h2>
					<span class="wc-cache-card__counter"><?php echo esc_html($complete . ' of ' . count($steps)); ?></span>
				</div>
				<div class="wc-cache-card__body">
					<ol class="wc-cache-steps">
						<?php foreach ($steps as $index => $step) : ?>
							<li class="wc-cache-step<?php echo $step['done'] ? ' is-done' : ''; ?>">
								<span class="wc-cache-step__marker" aria-hidden="true"><?php echo $step['done'] ? '✓' : esc_html((string) ($index + 1)); ?></span>
								<span class="wc-cache-step__text">
									<span class="wc-cache-step__label"><?php echo esc_html($step['label']); ?></span>
									<span class="wc-cache-step__hint"><?php echo esc_html($step['hint']); ?></span>
								</span>
								<?php if (!$step['done']) : ?>
									<a class="wc-cache-step__link" href="<?php echo esc_url($step['href']); ?>">Do it</a>
								<?php endif; ?>
							</li>
						<?php endforeach; ?>
					</ol>
				</div>
			</section>
			<?php
		}

		/**
		 * Human label for how the token is stored.
		 *
		 * @return string
		 */
		private function secret_storage_label() {
			$labels = array(
				'constant'        => 'wp-config constant',
				'encrypted'       => 'Encrypted',
				'encrypted_salts' => 'Encrypted (salts)',
				'plaintext'       => 'Plain text',
				'broken'          => 'Unreadable',
				'none'            => '—',
			);

			$source = $this->settings->secret_source();

			return isset($labels[$source]) ? $labels[$source] : '—';
		}

		/**
		 * NGINX caching on/off control.
		 *
		 * The UAPI module exposes enable_cache, disable_cache, clear_cache, and
		 * reset_cache_config only. There is no read endpoint, so the pill reflects
		 * the last action applied from WordPress.
		 *
		 * @return void
		 */
		private function render_cache_state() {
			$state      = $this->status->cache_state();
			$known      = !empty($state);
			$enabled    = $known ? !empty($state['enabled']) : null;
			$configured = $this->settings->is_configured();

			if (!$known) {
				$tone = 'idle';
				$label = 'Not set';
			} elseif ($enabled) {
				$tone = 'ok';
				$label = 'On';
			} else {
				$tone = 'warn';
				$label = 'Off';
			}
			?>
			<section class="wc-cache-card">
				<div class="wc-cache-card__head">
					<h2 class="wc-cache-card__title">NGINX caching</h2>
					<span class="wc-cache-pill wc-cache-pill--<?php echo esc_attr($tone); ?>"><?php echo esc_html($label); ?></span>
				</div>
				<div class="wc-cache-card__body">
					<p class="wc-cache-field__hint" style="margin-top:0;">cPanel exposes only enable, disable, and clear for this module — there is no status endpoint, so this shows the last action applied from WordPress.</p>

					<?php if ($known) : ?>
						<p class="wc-cache-state-line">
							<?php
							printf(
								/* translators: 1: enabled|disabled, 2: time ago */
								esc_html__('Last set to %1$s %2$s ago.', 'cpanel-nginx-cache'),
								esc_html($enabled ? 'enabled' : 'disabled'),
								esc_html(human_time_diff((int) $state['timestamp'], time()))
							);
							?>
						</p>
					<?php endif; ?>

					<?php if ($configured) : ?>
						<form method="post" data-wc-cache-busy="Applying…">
							<?php wp_nonce_field(self::ACTION_STATE, 'cpanel_nginx_state_nonce'); ?>
							<div class="wc-cache-segmented" role="group" aria-label="NGINX caching state">
								<button type="submit" name="cpanel_nginx_state" value="enable" class="wc-cache-seg<?php echo $enabled ? ' is-active' : ''; ?>" aria-pressed="<?php echo $enabled ? 'true' : 'false'; ?>">Enable</button>
								<button type="submit" name="cpanel_nginx_state" value="disable" class="wc-cache-seg<?php echo (false === $enabled) ? ' is-active' : ''; ?>" aria-pressed="<?php echo (false === $enabled) ? 'true' : 'false'; ?>">Disable</button>
							</div>
						</form>
					<?php else : ?>
						<p class="wc-cache-field__hint" style="margin-bottom:0;">Save the cPanel credentials to control caching from here.</p>
					<?php endif; ?>
				</div>
			</section>
			<?php
		}

		/**
		 * Last connection test breakdown.
		 *
		 * @param array $test Stored test result.
		 * @return void
		 */
		private function render_test_result(array $test) {
			if (empty($test['timestamp'])) {
				echo '<p class="wc-cache-field__hint">No connection test has been run yet.</p>';

				return;
			}

			$authenticated = !empty($test['auth_ok']);
			$http_code     = isset($test['http_code']) ? (int) $test['http_code'] : 0;
			$duration      = isset($test['duration_ms']) ? (int) $test['duration_ms'] : 0;
			$endpoint      = isset($test['url']) ? (string) $test['url'] : '';
			$message       = isset($test['message']) ? (string) $test['message'] : '';
			$detail        = isset($test['detail']) ? (string) $test['detail'] : '';

			// A successful purge afterwards proves the module answers, even when
			// this older check failed. Never contradict the newer evidence.
			$last_purge   = $this->status->last();
			$purge_after  = !empty($last_purge['success'])
				&& (int) $last_purge['timestamp'] > (int) $test['timestamp'];
			$stale_fail   = empty($test['ok']) && $purge_after;

			$rows = array(
				'Reachable'            => $http_code > 0 ? 'ok' : 'bad',
				'Credentials accepted' => $authenticated ? 'ok' : 'bad',
				'NginxCaching module'  => $purge_after
					? 'ok'
					: ($authenticated ? (!empty($test['module_present']) ? 'ok' : 'bad') : 'unknown'),
			);
			?>
			<ul class="wc-cache-checks">
				<?php foreach ($rows as $label => $state) : ?>
					<?php
					$icons = array('ok' => '✓', 'bad' => '✕', 'unknown' => '–');
					$meta  = array('ok' => 'pass', 'bad' => 'fail', 'unknown' => 'unknown');
					?>
					<li class="wc-cache-check-row is-<?php echo esc_attr($state); ?>">
						<span class="wc-cache-check-row__icon" aria-hidden="true"><?php echo esc_html($icons[$state]); ?></span>
						<span class="wc-cache-check-row__label"><?php echo esc_html($label); ?></span>
						<span class="wc-cache-check-row__meta"><?php echo esc_html($meta[$state]); ?></span>
					</li>
				<?php endforeach; ?>
			</ul>

			<?php if ('' !== $message && empty($test['ok'])) : ?>
				<p class="wc-cache-field__hint"><strong><?php echo esc_html($message); ?></strong></p>
			<?php endif; ?>

			<?php if ($stale_fail) : ?>
				<p class="wc-cache-field__hint">
					<?php
					printf(
						/* translators: %s: time ago */
						esc_html__('This check failed, but a purge succeeded %s ago — the module is working. Re-run the check to refresh it.', 'cpanel-nginx-cache'),
						human_time_diff((int) $last_purge['timestamp'], time())
					);
					?>
				</p>
			<?php endif; ?>

			<p class="wc-cache-field__hint">
				<?php
				printf(
					/* translators: 1: time ago, 2: HTTP code, 3: duration in ms */
					esc_html__('Checked %1$s ago · HTTP %2$s · %3$s ms', 'cpanel-nginx-cache'),
					esc_html(human_time_diff((int) $test['timestamp'], time())),
					esc_html((string) $http_code),
					esc_html((string) $duration)
				);
				?>
			</p>

			<?php if ('' !== $endpoint) : ?>
				<details class="wc-cache-details">
					<summary>Endpoint and response</summary>
					<div class="wc-cache-details__body"><?php echo esc_html(trim($endpoint . "\n\n" . $message . "\n\n" . $detail)); ?></div>
				</details>
			<?php endif; ?>
			<?php
		}

		/**
		 * Overall health label for the header pill.
		 *
		 * @param array $status Last recorded status.
		 * @return array { tone, label }
		 */
		private function status_state(array $status) {
			if (!$this->settings->is_configured()) {
				return array('tone' => 'warn', 'label' => 'Not configured');
			}

			$state = $this->status->cache_state();

			if (!empty($state) && empty($state['enabled'])) {
				return array('tone' => 'warn', 'label' => 'Caching off');
			}

			$test      = $this->status->last_test();
			$last      = $this->status->last();
			$purge_ok  = !empty($last['success']) && (int) $last['timestamp'] > (int) (isset($test['timestamp']) ? $test['timestamp'] : 0);

			if (!empty($test['timestamp']) && empty($test['ok']) && !$purge_ok) {
				return array('tone' => 'bad', 'label' => 'Check failed');
			}

			if (empty($status['timestamp'])) {
				return array('tone' => 'idle', 'label' => 'Ready');
			}

			if (!empty($status['success'])) {
				return array('tone' => 'ok', 'label' => 'Healthy');
			}

			return array('tone' => 'bad', 'label' => 'Needs attention');
		}

		private function render_status_panel(array $status) {
			$has_status = !empty($status['timestamp']);
			$is_success = !empty($status['success']);
			$icon_tone  = !$has_status ? 'idle' : ($is_success ? 'ok' : 'bad');
			$title      = $has_status
				? ($is_success ? 'Succeeded' : 'Failed')
				: 'Not run yet';
			$message    = !empty($status['message'])
				? $status['message']
				: 'Run a purge to confirm the cPanel connection end to end.';
			$http_code  = isset($status['http_code']) ? (int) $status['http_code'] : 0;
			$duration   = isset($status['duration_ms']) ? (int) $status['duration_ms'] : 0;
			$error      = !empty($status['error_class']) ? $status['error_class'] : '';
			$remediation = $this->remediation($error);
			?>
			<section class="wc-cache-card wc-cache-card--status">
				<div class="wc-cache-card__head">
					<h2 class="wc-cache-card__title">Last purge</h2>
					<?php if ($has_status) : ?>
						<span class="wc-cache-pill wc-cache-pill--<?php echo $is_success ? 'ok' : 'bad'; ?>"><?php echo $is_success ? 'OK' : 'Failed'; ?></span>
					<?php endif; ?>
				</div>
				<div class="wc-cache-card__body">
					<div class="wc-cache-status__headline">
						<span class="wc-cache-status__icon wc-cache-status__icon--<?php echo esc_attr($icon_tone); ?>" aria-hidden="true"><?php echo esc_html($has_status && $is_success ? '✓' : ($has_status ? '!' : '–')); ?></span>
						<div>
							<p class="wc-cache-status__title"><?php echo esc_html($title); ?></p>
							<p class="wc-cache-status__message"><?php echo esc_html($message); ?></p>
						</div>
					</div>

					<?php if ($remediation) : ?>
						<div class="wc-cache-remediation">
							<p class="wc-cache-remediation__title"><?php echo esc_html($remediation['title']); ?></p>
							<p class="wc-cache-remediation__hint"><?php echo esc_html($remediation['hint']); ?></p>
							<?php if (!empty($remediation['href'])) : ?>
								<a class="wc-cache-remediation__link" href="<?php echo esc_url($remediation['href']); ?>"><?php echo esc_html($remediation['action']); ?> &rarr;</a>
							<?php endif; ?>
						</div>
					<?php endif; ?>

					<?php if ($has_status) : ?>
						<div class="wc-cache-tiles">
							<div class="wc-cache-tile">
								<span class="wc-cache-tile__label">When</span>
								<span class="wc-cache-tile__value" title="<?php echo esc_attr(date_i18n('Y-m-d H:i:s', (int) $status['timestamp'])); ?>"><?php echo esc_html(date_i18n('j M H:i', (int) $status['timestamp'])); ?></span>
								<span class="wc-cache-tile__meta"><?php echo esc_html(human_time_diff((int) $status['timestamp'], time())); ?> ago</span>
							</div>
							<div class="wc-cache-tile">
								<span class="wc-cache-tile__label">HTTP</span>
								<span class="wc-cache-tile__value"><?php echo esc_html((string) $http_code); ?></span>
							</div>
							<div class="wc-cache-tile">
								<span class="wc-cache-tile__label">Duration</span>
								<span class="wc-cache-tile__value"><?php echo $duration > 0 ? esc_html((string) $duration) : '—'; ?><span class="wc-cache-tile__unit"><?php echo $duration > 0 ? ' ms' : ''; ?></span></span>
							</div>
							<div class="wc-cache-tile">
								<span class="wc-cache-tile__label">Source</span>
								<span class="wc-cache-tile__value wc-cache-tile__value--small"><?php echo esc_html(!empty($status['reason']) ? $status['reason'] : 'unknown'); ?></span>
							</div>
						</div>

						<details class="wc-cache-details">
							<summary>Technical details</summary>
							<div class="wc-cache-details__body"><?php
								echo esc_html(
									trim(
										(!empty($status['context_summary']) ? $status['context_summary'] : 'No trigger context recorded.')
										. "\n\n"
										. (!empty($status['response_body']) ? $status['response_body'] : 'No response body recorded.')
									)
								);
							?></div>
						</details>
					<?php endif; ?>
				</div>
			</section>
			<?php
		}

		/**
		 * Rolling history list.
		 *
		 * @return void
		 */
		private function render_history() {
			$history = $this->status->history();
			?>
			<section class="wc-cache-card">
				<div class="wc-cache-card__head">
					<h2 class="wc-cache-card__title">Recent attempts</h2>
					<span class="wc-cache-facts__label">
						<?php
						printf(
							/* translators: %d: number of recorded attempts */
							esc_html__('%d recorded', 'cpanel-nginx-cache'),
							(int) count($history)
						);
						?>
					</span>
				</div>
				<div class="wc-cache-card__body">
					<?php if (empty($history)) : ?>
						<p class="wc-cache-field__hint" style="margin:0;">Nothing recorded yet. Manual and automatic purges will appear here.</p>
					<?php else : ?>
						<table class="wc-cache-table">
							<thead>
								<tr>
									<th scope="col">When</th>
									<th scope="col">Source</th>
									<th scope="col">HTTP</th>
									<th scope="col">Result</th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ($history as $entry) : ?>
									<tr>
										<td title="<?php echo esc_attr(date_i18n('Y-m-d H:i:s', (int) $entry['timestamp'])); ?>"><?php echo esc_html(date_i18n('j M H:i', (int) $entry['timestamp'])); ?></td>
										<td><?php echo esc_html($entry['reason']); ?></td>
										<td><span class="wc-cache-code"><?php echo esc_html((string) $entry['http_code']); ?></span></td>
										<td>
											<span class="wc-cache-table__result--<?php echo $entry['success'] ? 'ok' : 'bad'; ?>"><?php echo $entry['success'] ? 'OK' : 'Failed'; ?></span>
											— <?php echo esc_html($entry['message']); ?>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					<?php endif; ?>
				</div>
			</section>
			<?php
		}

		// ------------------------------------------------------------------
		// Actions
		// ------------------------------------------------------------------

		/**
		 * Handle the manual clear and connection test forms.
		 *
		 * Runs before output so the result can be flashed and the page
		 * redirected to, which keeps refreshes from re-submitting.
		 *
		 * @return void
		 */
		public function maybe_handle_form_post() {
			$page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

			if (self::PAGE_SLUG !== $page) {
				return;
			}

			if (!current_user_can('manage_options')) {
				return;
			}

			if (isset($_POST['cpanel_nginx_manual_clear'])) {
				check_admin_referer('cpanel_nginx_cache_manual', 'cpanel_nginx_manual_nonce');

				$result = $this->purger->purge_now('manual');

				$this->flash(
					!empty($result['ok']) ? 'success' : 'error',
					$result['message'],
					array(
						'HTTP code'   => (string) $result['http_code'],
						'Error class' => (string) $result['error_class'],
						'Duration'    => (int) $result['duration_ms'] . ' ms',
					)
				);

				$this->redirect_back();
			}

			if (isset($_POST['cpanel_nginx_state'])) {
				check_admin_referer(self::ACTION_STATE, 'cpanel_nginx_state_nonce');

				$enable = 'enable' === sanitize_key(wp_unslash($_POST['cpanel_nginx_state']));
				$result = $this->purger->set_cache_state($enable, 'admin');

				$this->flash(
					!empty($result['ok']) ? 'success' : 'error',
					$result['message'],
					array(
						'HTTP code'   => (string) $result['http_code'],
						'Error class' => (string) $result['error_class'],
					)
				);

				$this->redirect_back();
			}

			if (isset($_POST['cpanel_nginx_test_connection'])) {
				check_admin_referer(self::ACTION_TEST, 'cpanel_nginx_test_nonce');

				$check = $this->client->test_connection();
				$this->status->record_test($check);

				$this->flash(
					!empty($check['ok']) ? 'success' : 'error',
					$check['message'],
					array(
						'Endpoint'   => (string) $check['url'],
						'HTTP code'  => (string) $check['http_code'],
						'Auth'       => $check['auth_ok'] ? 'accepted' : 'rejected',
						'Module'     => $check['module_present'] ? 'available' : 'missing',
						'Duration'   => (int) $check['duration_ms'] . ' ms',
						'Response'   => (string) $check['detail'],
					)
				);

				$this->redirect_back();
			}
		}

		/**
		 * Admin bar purge link.
		 *
		 * @param WP_Admin_Bar $admin_bar Admin bar instance.
		 * @return void
		 */
		public function add_admin_bar_node($admin_bar) {
			if (!is_admin_bar_showing() || !current_user_can('manage_options')) {
				return;
			}

			$admin_bar->add_node(
				array(
					'id'    => 'cpanel-nginx-cache-purge',
					'title' => 'Purge Nginx Cache',
					'href'  => $this->get_purge_url(),
					'meta'  => array('title' => 'Purge cPanel Nginx cache now'),
				)
			);
		}

		/**
		 * Handle the nonce-protected admin bar / action URL purge.
		 *
		 * @return void
		 */
		public function handle_admin_bar_purge() {
			if (!current_user_can('manage_options')) {
				wp_die('You are not allowed to purge the cache.');
			}

			check_admin_referer(self::ACTION_PURGE);

			$result = $this->purger->purge_now('admin_bar');

			$this->flash(
				!empty($result['ok']) ? 'success' : 'error',
				$result['message'],
				array(
					'HTTP code'   => (string) $result['http_code'],
					'Error class' => (string) $result['error_class'],
					'Duration'    => (int) $result['duration_ms'] . ' ms',
				)
			);

			$redirect = wp_get_referer();

			if (!$redirect) {
				$redirect = admin_url('options-general.php?page=' . self::PAGE_SLUG);
			}

			wp_safe_redirect($redirect);
			exit;
		}

		/**
		 * Re-verify the connection when connection settings change.
		 *
		 * @param mixed  $old_value Previous option value.
		 * @param mixed  $value     New option value.
		 * @param string $option    Option name.
		 * @return void
		 */
		public function on_option_updated($old_value, $value, $option = '') {
			$this->maybe_auto_verify(is_array($old_value) ? $old_value : array(), is_array($value) ? $value : array());
		}

		/**
		 * Re-verify the connection on first save.
		 *
		 * @param string $option Option name.
		 * @param mixed  $value  New value.
		 * @return void
		 */
		public function on_option_added($option = '', $value = array()) {
			$this->maybe_auto_verify(array(), is_array($value) ? $value : array());
		}

		/**
		 * Run the connection test automatically when the credentials changed.
		 *
		 * Saves that only touch triggers or the queue delay do not trigger a
		 * network call, so saving settings stays fast.
		 *
		 * @param array $old_value Previous settings.
		 * @param array $new_value New settings.
		 * @return void
		 */
		private function maybe_auto_verify(array $old_value, array $new_value) {
			// Only the settings form should cause a network call. This keeps the
			// automatic secret migration and programmatic saves side-effect free.
			if (!isset($GLOBALS['pagenow']) || 'options.php' !== $GLOBALS['pagenow']) {
				return;
			}

			$watched = array('cpanel_url', 'cpanel_username', 'cpanel_password', 'cpanel_auth_method', 'cpanel_verify_ssl');
			$changed = false;

			foreach ($watched as $key) {
				if ((isset($old_value[$key]) ? $old_value[$key] : null) !== (isset($new_value[$key]) ? $new_value[$key] : null)) {
					$changed = true;
					break;
				}
			}

			if (!$changed) {
				return;
			}

			$this->settings->reset();

			if (!$this->settings->is_configured()) {
				return;
			}

			$check = $this->client->test_connection();
			$this->status->record_test($check);

			if (empty($check['ok'])) {
				$this->flash(
					'error',
					'Settings saved, but the connection check failed: ' . $check['message'],
					array(
						'Endpoint' => (string) $check['url'],
						'HTTP'     => (string) (int) $check['http_code'],
					)
				);
			}
		}

		/**
		 * Nonce protected admin-post URL for a manual purge.
		 *
		 * @return string
		 */
		public function get_purge_url() {
			return wp_nonce_url(
				admin_url('admin-post.php?action=' . self::ACTION_PURGE),
				self::ACTION_PURGE
			);
		}

		// ------------------------------------------------------------------
		// Flash messages
		// ------------------------------------------------------------------

		/**
		 * Store a one-shot notice for the current user.
		 *
		 * @param string $type    success|error|warning|info.
		 * @param string $message Main message.
		 * @param array  $details Label => value pairs.
		 * @return void
		 */
		private function flash($type, $message, array $details = array()) {
			set_transient(
				self::FLASH_KEY . get_current_user_id(),
				array(
					'type'    => sanitize_key((string) $type),
					'message' => (string) $message,
					'details' => $details,
				),
				5 * MINUTE_IN_SECONDS
			);
		}

		/**
		 * Print and clear the stored notice.
		 *
		 * Also understands the legacy `cpanel_nginx_purge_result` query arg.
		 *
		 * @return void
		 */
		public function render_flash_notice() {
			if (!current_user_can('manage_options')) {
				return;
			}

			$key   = self::FLASH_KEY . get_current_user_id();
			$flash = get_transient($key);

			if (is_array($flash)) {
				delete_transient($key);
			} elseif (isset($_GET['cpanel_nginx_purge_result'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$succeeded = 'success' === sanitize_key(wp_unslash($_GET['cpanel_nginx_purge_result']));
				$flash     = array(
					'type'    => $succeeded ? 'success' : 'error',
					'message' => $succeeded ? 'NGINX cache purged.' : 'NGINX purge failed.',
					'details' => array(),
				);
			} else {
				return;
			}

			$classes = array(
				'success' => 'notice notice-success',
				'error'   => 'notice notice-error',
				'warning' => 'notice notice-warning',
				'info'    => 'notice notice-info',
			);
			$class   = isset($classes[$flash['type']]) ? $classes[$flash['type']] : $classes['info'];
			?>
			<div class="<?php echo esc_attr($class); ?> is-dismissible">
				<p><strong><?php echo esc_html((string) $flash['message']); ?></strong></p>
				<?php if (!empty($flash['details'])) : ?>
					<ul style="margin:0 0 8px 18px;list-style:disc;">
						<?php foreach ($flash['details'] as $label => $value) : ?>
							<?php if ('' === (string) $value) { continue; } ?>
							<li><?php echo esc_html($label . ': ' . $value); ?></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</div>
			<?php
		}

		/**
		 * Redirect back to the settings page.
		 *
		 * @return void
		 */
		private function redirect_back() {
			wp_safe_redirect(admin_url('options-general.php?page=' . self::PAGE_SLUG));
			exit;
		}
	}
}
