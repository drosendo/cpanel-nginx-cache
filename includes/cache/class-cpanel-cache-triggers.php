<?php
/**
 * Trigger registry for the cPanel NGINX cache manager.
 *
 * The trigger map is the single source of truth: it drives both the settings
 * checkboxes and the WordPress hook registration, so a trigger can never be
 * listed in the UI without also being wired up (or vice versa).
 *
 * @package CpanelNginxCache
 */

if (!defined('ABSPATH')) {
	exit;
}

if (!class_exists('WC_Cpanel_Cache_Triggers')) {

	final class WC_Cpanel_Cache_Triggers {

		/** @var WC_Cpanel_Cache_Purger */
		private $purger;

		/** @var WC_Cpanel_Cache_Settings */
		private $settings;

		public function __construct(WC_Cpanel_Cache_Purger $purger, WC_Cpanel_Cache_Settings $settings) {
			$this->purger   = $purger;
			$this->settings = $settings;
		}

		/**
		 * Every trigger, its UI copy, and the hooks that fire it.
		 *
		 * Hook tuples are: hook name, handler method, priority, accepted args.
		 *
		 * @return array
		 */
		public static function map() {
			return array(
				'post_save'         => array(
					'group'       => 'content',
					'label'       => 'Post, page, product, and custom post type saves',
					'description' => 'Queues a purge when content is created or updated.',
					'hooks'       => array(
						array('save_post', 'on_save_post', 10, 3),
					),
				),
				'post_delete'       => array(
					'group'       => 'content',
					'label'       => 'Post trash, delete, and restore actions',
					'description' => 'Covers permanent deletes, trashing, and restoring content.',
					'hooks'       => array(
						array('deleted_post', 'on_post_deleted', 10, 2),
						array('trashed_post', 'on_post_trashed', 10, 1),
						array('untrashed_post', 'on_post_restored', 10, 1),
					),
				),
				'status_transition' => array(
					'group'       => 'content',
					'label'       => 'Publish, unpublish, and status transitions',
					'description' => 'Purges when content moves between draft, pending, private, and published states.',
					'hooks'       => array(
						array('transition_post_status', 'on_status_transition', 10, 3),
					),
				),
				'term_change'       => array(
					'group'       => 'taxonomy',
					'label'       => 'Categories, tags, and custom taxonomy changes',
					'description' => 'Covers term CRUD and term assignment changes.',
					'hooks'       => array(
						array('set_object_terms', 'on_term_assignment', 10, 6),
						array('created_term', 'on_term_change', 10, 3),
						array('edited_term', 'on_term_change', 10, 3),
						array('delete_term', 'on_term_change', 10, 5),
					),
				),
				'comment_change'    => array(
					'group'       => 'taxonomy',
					'label'       => 'Comment creates, edits, deletes, and moderation',
					'description' => 'Useful when comments appear in cached page output.',
					'hooks'       => array(
						array('comment_post', 'on_comment_change', 10, 3),
						array('edit_comment', 'on_comment_change', 10, 2),
						array('deleted_comment', 'on_comment_change', 10, 2),
						array('wp_set_comment_status', 'on_comment_change', 10, 2),
					),
				),
				'menu_change'       => array(
					'group'       => 'site',
					'label'       => 'Navigation menu updates',
					'description' => 'Purges when WordPress menus are edited.',
					'hooks'       => array(
						array('wp_update_nav_menu', 'on_menu_change', 10, 2),
					),
				),
				'widget_change'     => array(
					'group'       => 'site',
					'label'       => 'Widget and sidebar updates',
					'description' => 'Covers classic widgets and sidebar assignments.',
					'hooks'       => array(
						array('update_option_sidebars_widgets', 'on_widget_change', 10, 3),
					),
				),
				'settings_change'   => array(
					'group'       => 'site',
					'label'       => 'General option and settings updates',
					'description' => 'Queues a purge for most site-setting changes, excluding this cache manager and internal cron or transient updates.',
					'hooks'       => array(
						array('updated_option', 'on_option_updated', 10, 3),
						array('added_option', 'on_option_added', 10, 2),
						array('deleted_option', 'on_option_deleted', 10, 1),
					),
				),
				'plugin_change'     => array(
					'group'       => 'site',
					'label'       => 'Plugin activation and deactivation',
					'description' => 'Useful when plugins change frontend rendering.',
					'hooks'       => array(
						array('activated_plugin', 'on_plugin_change', 10, 2),
						array('deactivated_plugin', 'on_plugin_change', 10, 2),
					),
				),
				'theme_change'      => array(
					'group'       => 'site',
					'label'       => 'Theme switch and Customizer saves',
					'description' => 'Purges for active theme changes and Customizer publishes.',
					'hooks'       => array(
						array('switch_theme', 'on_theme_change', 10, 3),
						array('customize_save_after', 'on_customizer_change', 10, 1),
					),
				),
			);
		}

		/**
		 * Trigger group labels, in display order.
		 *
		 * @return array
		 */
		public static function groups() {
			return array(
				'content'  => 'Content',
				'taxonomy' => 'Taxonomy and comments',
				'site'     => 'Site, plugins, and theme',
			);
		}

		/**
		 * Whether a trigger is selected and automatic purging is on.
		 *
		 * @param string $key Trigger key.
		 * @return bool
		 */
		public function is_enabled($key) {
			if (!$this->settings->is_auto_clear_enabled()) {
				return false;
			}

			$selected = $this->settings->get('purge_events', array());

			return is_array($selected) && in_array($key, $selected, true);
		}

		/**
		 * Register the hooks of every enabled trigger.
		 *
		 * Nothing is hooked when automatic purging is off, which keeps the
		 * front end free of trigger callbacks.
		 *
		 * @return void
		 */
		public function register() {
			if (!$this->settings->is_auto_clear_enabled()) {
				return;
			}

			foreach (self::map() as $key => $trigger) {
				if (!$this->is_enabled($key)) {
					continue;
				}

				foreach ($trigger['hooks'] as $hook) {
					add_action($hook[0], array($this, $hook[1]), $hook[2], $hook[3]);
				}
			}
		}

		// ------------------------------------------------------------------
		// Post triggers
		// ------------------------------------------------------------------

		/**
		 * save_post handler.
		 *
		 * @param int     $post_id Post ID.
		 * @param WP_Post $post    Post object.
		 * @param bool    $update  Whether this is an update.
		 * @return void
		 */
		public function on_save_post($post_id, $post, $update) {
			if ($this->skip_post_change($post_id, $post)) {
				return;
			}

			if (!$update && isset($post->post_status) && 'auto-draft' === $post->post_status) {
				return;
			}

			$this->purger->queue(
				'post_save',
				'save_post',
				array(
					'post'      => $this->build_post_context($post_id, $post),
					'is_update' => (bool) $update,
				)
			);
		}

		/**
		 * deleted_post handler.
		 *
		 * @param int          $post_id Post ID.
		 * @param WP_Post|null $post    Post object.
		 * @return void
		 */
		public function on_post_deleted($post_id, $post = null) {
			if ($this->skip_post_change($post_id, $post)) {
				return;
			}

			$this->purger->queue(
				'post_delete',
				'post_deleted',
				array('post' => $this->build_post_context($post_id, $post))
			);
		}

		/**
		 * trashed_post handler.
		 *
		 * @param int $post_id Post ID.
		 * @return void
		 */
		public function on_post_trashed($post_id) {
			$this->on_post_deleted($post_id, null);
		}

		/**
		 * untrashed_post handler.
		 *
		 * @param int $post_id Post ID.
		 * @return void
		 */
		public function on_post_restored($post_id) {
			if ($this->skip_post_change($post_id, null)) {
				return;
			}

			$this->purger->queue(
				'post_delete',
				'post_restored',
				array('post' => $this->build_post_context($post_id))
			);
		}

		/**
		 * transition_post_status handler.
		 *
		 * @param string  $new_status New status.
		 * @param string  $old_status Old status.
		 * @param WP_Post $post       Post object.
		 * @return void
		 */
		public function on_status_transition($new_status, $old_status, $post) {
			if ($new_status === $old_status || empty($post) || empty($post->ID)) {
				return;
			}

			if ($this->skip_post_change($post->ID, $post)) {
				return;
			}

			$this->purger->queue(
				'status_transition',
				'post_status_transition',
				array(
					'post'       => $this->build_post_context($post->ID, $post),
					'old_status' => (string) $old_status,
					'new_status' => (string) $new_status,
				)
			);
		}

		// ------------------------------------------------------------------
		// Taxonomy, comments, menus, widgets
		// ------------------------------------------------------------------

		/**
		 * set_object_terms handler.
		 *
		 * @param int    $object_id        Object ID.
		 * @param array  $terms            Term IDs or slugs.
		 * @param array  $tt_ids           Term taxonomy IDs.
		 * @param string $taxonomy         Taxonomy.
		 * @param bool   $append           Whether terms were appended.
		 * @param array  $old_tt_ids       Previous term taxonomy IDs.
		 * @return void
		 */
		public function on_term_assignment($object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids) {
			if (!empty($object_id) && $this->skip_post_change($object_id, null)) {
				return;
			}

			$this->purger->queue(
				'term_change',
				'term_assignment',
				array(
					'object_id'   => (int) $object_id,
					'taxonomy'    => (string) $taxonomy,
					'terms_count' => is_array($terms) ? count($terms) : 0,
				)
			);
		}

		/**
		 * created_term / edited_term / delete_term handler.
		 *
		 * @param int    $term_id     Term ID.
		 * @param int    $tt_id       Term taxonomy ID.
		 * @param string $taxonomy    Taxonomy.
		 * @param mixed  $deleted     Deleted term (delete_term only).
		 * @param array  $object_ids  Affected object IDs (delete_term only).
		 * @return void
		 */
		public function on_term_change($term_id = 0, $tt_id = 0, $taxonomy = '', $deleted = null, $object_ids = array()) {
			$this->purger->queue(
				'term_change',
				'term_changed',
				array(
					'term_id'  => (int) $term_id,
					'taxonomy' => (string) $taxonomy,
				)
			);
		}

		/**
		 * Comment lifecycle handler.
		 *
		 * @param int        $comment_id       Comment ID.
		 * @param int|string $comment_approved Approval state.
		 * @return void
		 */
		public function on_comment_change($comment_id = 0, $comment_approved = null) {
			$this->purger->queue(
				'comment_change',
				'comment_changed',
				array('comment_id' => (int) $comment_id)
			);
		}

		/**
		 * wp_update_nav_menu handler.
		 *
		 * @param int   $menu_id   Menu ID.
		 * @param array $menu_data Menu data.
		 * @return void
		 */
		public function on_menu_change($menu_id = 0, $menu_data = array()) {
			$this->purger->queue(
				'menu_change',
				'menu_changed',
				array('menu_id' => (int) $menu_id)
			);
		}

		/**
		 * update_option_sidebars_widgets handler.
		 *
		 * @param mixed  $old_value   Old value.
		 * @param mixed  $value       New value.
		 * @param string $option_name Option name.
		 * @return void
		 */
		public function on_widget_change($old_value = null, $value = null, $option_name = '') {
			$this->purger->queue(
				'widget_change',
				'widget_changed',
				array('option_name' => (string) $option_name)
			);
		}

		// ------------------------------------------------------------------
		// Options, plugins, theme
		// ------------------------------------------------------------------

		/**
		 * updated_option handler.
		 *
		 * @param string $option_name Option name.
		 * @param mixed  $old_value   Old value.
		 * @param mixed  $new_value   New value.
		 * @return void
		 */
		public function on_option_updated($option_name, $old_value, $new_value) {
			if (!$this->should_purge_for_option($option_name, $old_value, $new_value)) {
				return;
			}

			$this->purger->queue(
				'settings_change',
				'option_updated',
				array('option_name' => (string) $option_name)
			);
		}

		/**
		 * added_option handler.
		 *
		 * @param string $option_name Option name.
		 * @param mixed  $value       Value.
		 * @return void
		 */
		public function on_option_added($option_name, $value) {
			if (!$this->should_purge_for_option($option_name, null, $value)) {
				return;
			}

			$this->purger->queue(
				'settings_change',
				'option_added',
				array('option_name' => (string) $option_name)
			);
		}

		/**
		 * deleted_option handler.
		 *
		 * @param string $option_name Option name.
		 * @param mixed  $value       Value.
		 * @return void
		 */
		public function on_option_deleted($option_name, $value = null) {
			if (!$this->should_purge_for_option($option_name, $value, null)) {
				return;
			}

			$this->purger->queue(
				'settings_change',
				'option_deleted',
				array('option_name' => (string) $option_name)
			);
		}

		/**
		 * activated_plugin / deactivated_plugin handler.
		 *
		 * @param string $plugin       Plugin file.
		 * @param bool   $network_wide Network wide flag.
		 * @return void
		 */
		public function on_plugin_change($plugin = '', $network_wide = false) {
			$this->purger->queue(
				'plugin_change',
				'plugin_changed',
				array(
					'plugin'       => (string) $plugin,
					'network_wide' => (bool) $network_wide,
				)
			);
		}

		/**
		 * switch_theme handler.
		 *
		 * @param string   $new_name  New theme name.
		 * @param WP_Theme $new_theme New theme object.
		 * @param WP_Theme $old_theme Old theme object.
		 * @return void
		 */
		public function on_theme_change($new_name = '', $new_theme = null, $old_theme = null) {
			$this->purger->queue(
				'theme_change',
				'theme_changed',
				array('new_theme_name' => (string) $new_name)
			);
		}

		/**
		 * customize_save_after handler.
		 *
		 * @param WP_Customize_Manager $manager Customizer manager.
		 * @return void
		 */
		public function on_customizer_change($manager = null) {
			$this->purger->queue('theme_change', 'customizer_saved');
		}

		// ------------------------------------------------------------------
		// Guards and context
		// ------------------------------------------------------------------

		/**
		 * Whether a post change must be ignored.
		 *
		 * @param int          $post_id Post ID.
		 * @param WP_Post|null $post    Post object.
		 * @return bool
		 */
		private function skip_post_change($post_id, $post = null) {
			if (empty($post_id)) {
				return true;
			}

			if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
				return true;
			}

			if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
				return true;
			}

			if ($post && isset($post->post_status) && 'auto-draft' === $post->post_status) {
				return true;
			}

			return false;
		}

		/**
		 * Whether an option change should queue a purge.
		 *
		 * @param string $option_name Option name.
		 * @param mixed  $old_value   Old value.
		 * @param mixed  $new_value   New value.
		 * @return bool
		 */
		private function should_purge_for_option($option_name, $old_value = null, $new_value = null) {
			if (!is_string($option_name) || '' === $option_name) {
				return false;
			}

			if (in_array($option_name, array('cpan_nginx_settings', 'cron'), true)) {
				return false;
			}

			// Never let the cache manager purge because of its own bookkeeping.
			if (0 === strpos($option_name, 'cpanel_nginx_cache')) {
				return false;
			}

			if (0 === strpos($option_name, '_transient_') || 0 === strpos($option_name, '_site_transient_')) {
				return false;
			}

			// High-churn plugin runtime options updated during frontend requests.
			foreach (array('_elementor_', 'elementor_') as $prefix) {
				if (0 === strpos($option_name, $prefix)) {
					return false;
				}
			}

			if ('elementor_log' === $option_name) {
				return false;
			}

			// Only treat option churn as purge-worthy from privileged admin actions.
			if (!is_admin() || !current_user_can('manage_options')) {
				return false;
			}

			if ($old_value === $new_value) {
				return false;
			}

			return true;
		}

		/**
		 * Compact post context for logs and the status panel.
		 *
		 * @param int          $post_id Post ID.
		 * @param WP_Post|null $post    Post object.
		 * @return array
		 */
		private function build_post_context($post_id, $post = null) {
			$post_obj = null;

			if ($post && is_object($post)) {
				$post_obj = $post;
			} elseif (!empty($post_id)) {
				$post_obj = get_post($post_id);
			}

			if (!$post_obj || is_wp_error($post_obj)) {
				return array('id' => (int) $post_id);
			}

			return array(
				'id'     => (int) $post_obj->ID,
				'type'   => isset($post_obj->post_type) ? sanitize_key($post_obj->post_type) : '',
				'status' => isset($post_obj->post_status) ? sanitize_key($post_obj->post_status) : '',
				'title'  => isset($post_obj->post_title) ? sanitize_text_field($post_obj->post_title) : '',
			);
		}
	}
}
