<?php

/**
 * Service responsible with plugin ajax functionality.
 *
 * @package tiktok-feeds
 */

namespace SmashBalloon\TikTokFeeds\Common\Services;

// phpcs:disable WordPress.Security.NonceVerification.Recommended
// phpcs:disable WordPress.Security.ValidatedSanitizedInput.MissingUnslash
// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Smashballoon\Stubs\Services\ServiceProvider;
use SmashBalloon\TikTokFeeds\Common\Feed;
use SmashBalloon\TikTokFeeds\Common\FeedCache;
use SmashBalloon\TikTokFeeds\Common\Database\FeedsTable;
use SmashBalloon\TikTokFeeds\Common\Database\SourcesTable;
use SmashBalloon\TikTokFeeds\Common\Database\FeedCacheTable;
use SmashBalloon\TikTokFeeds\Common\Database\PostsTable;
use SmashBalloon\TikTokFeeds\Common\Utils;
use SmashBalloon\TikTokFeeds\Common\Relay\Relay;
use SmashBalloon\TikTokFeeds\Common\Services\Upgrade\Routines\RegisterWebsiteRoutine;

/**
 * Class AjaxHandlerService
 */
class AjaxHandlerService extends ServiceProvider
{
	/**
	 * Ajax hooks to register.
	 */
	public function register()
	{
		add_action('wp_ajax_sbtt_builder_update', array( $this, 'builder_update' ));
		add_action('wp_ajax_sbtt_duplicate_feed', array( $this, 'duplicate_feed' ));
		add_action('wp_ajax_sbtt_delete_feeds', array( $this, 'delete_feeds' ));
		add_action('wp_ajax_sbtt_feed_customizer_fly_preview', array( $this, 'feed_customizer_fly_preview' ));

		add_action('wp_ajax_sbtt_delete_source', array( $this, 'delete_source' ));
		add_action('wp_ajax_sbtt_import_feed_settings', array( $this, 'import_feed_settings' ));
		add_action('wp_ajax_sbtt_clear_all_caches', array( $this, 'clear_all_caches' ));
		add_action('wp_ajax_sbtt_reset_posts_images', array($this, 'reset_posts_images'));
		add_action('wp_ajax_sbtt_process_oauth_tokens', array($this, 'process_oauth_tokens'));
	}

	/**
	 * Update the builder
	 */
	public function builder_update()
	{
		check_ajax_referer('sbtt-admin', 'nonce');

		if (! sbtt_current_user_can()) {
			wp_send_json_error();
		}

		$feed_id       = isset($_POST['feed_id']) ? absint($_POST['feed_id']) : false;
		$feed_name     = isset($_POST['feed_name']) ? sanitize_text_field($_POST['feed_name']) : '';
		$feed_title    = isset($_POST['feed_title']) ? sanitize_text_field($_POST['feed_title']) : '';
		$feed_type     = isset($_POST['feedType']) ? sanitize_text_field($_POST['feedType']) : 'own_timeline';
		$feed_template = isset($_POST['feedTemplate']) ? sanitize_text_field($_POST['feedTemplate']) : 'default';
		$sources       = isset($_POST['sources']) ? (array) sbtt_sanitize_data($_POST['sources']) : [];
		// is_scalar rather than is_string: sbtt_sanitize_data() coerces numeric values
		// to int, so an all-digit open_id arrives here as an int and is_string() would
		// drop it silently, creating a feed with no sources and no error. Booleans are
		// excluded because (string) true is '1', which would pass the pattern as a
		// bogus source id. Survivors are cast back to string to match the varchar
		// open_id column and how every other path stores a source.
		$sources       = array_map('strval', array_values(array_filter($sources, static function ($id) {
			return is_scalar($id) && ! is_bool($id) && (bool) preg_match('/^[A-Za-z0-9._-]{1,255}$/', (string) $id);
		})));
		$styles        = isset($_POST['feed_style']) ? sanitize_text_field(wp_unslash($_POST['feed_style'])) : '';
		$settings      = isset($_POST['settings']) ? sbtt_sanitize_data($_POST['settings']) : [];

		$defaults = sbtt_feed_settings_defaults();
		if (isset($_POST['newInsert']) && ! $feed_id) {
			$settings = array(
				'feedType'     => $feed_type,
				'sources'      => $sources,
				'feedTemplate' => $feed_template,
			);
			$settings = wp_parse_args($settings, $defaults);
			$settings = Utils::get_feed_settings_by_feed_templates($settings);
		}

		$feeds = array(
			'id'            => $feed_id,
			'feed_name'     => $feed_name,
			'feed_title'    => $feed_title,
			'settings'      => $settings,
			'feed_style'    => $styles,
			'last_modified' => gmdate('Y-m-d H:i:s'),
		);

		// Update or insert the feed.
		$feeds_table = new FeedsTable();
		$result     = $feeds_table->update_or_insert($feeds);
		$feed_id    = isset($_POST['newInsert']) ? $result : $feed_id;

		if ($feed_id) {
			$return = [	'feed_id' => $feed_id ];

			// get_posts arrives as the string 'true' or 'false', and a loose `== true`
			// treats any non-empty string as true, so every builder Save ran a full
			// render. Parse it as a real boolean.
			$get_posts = isset($_POST['get_posts'])
				&& filter_var(wp_unslash($_POST['get_posts']), FILTER_VALIDATE_BOOLEAN);

			if ($get_posts) {
				// Suffix explicitly rather than relying on FeedCache's is_admin()
				// heuristic: this is admin-ajax without previewSettings, so the
				// heuristic adds nothing and the render would write the unsuffixed
				// front-end row. Pro's unauthenticated load-more handler treats that
				// row as proof the feed has been embedded, so a builder save must
				// never create it.
				$feed = new Feed($settings, $feed_id, new FeedCache($feed_id . '_CUSTOMIZER'));
				$feed->init();
				$feed->get_set_cache();
				$posts           = $feed->get_post_set_page();
				$return['posts'] = $posts;
			}

			wp_send_json_success($return);
		} else {
			wp_send_json_error(['feed_id' => false]);
		}

		wp_die();
	}

	/**
	 * Used in an AJAX call to duplicate feeds in the Database
	 * $_POST data.
	 *
	 * @since 1.0
	 */
	public function duplicate_feed()
	{
		check_ajax_referer('sbtt-admin', 'nonce');

		if (! sbtt_current_user_can()) {
			wp_send_json_error();
		}

		$feed_id = isset($_POST['feed_id']) ? absint($_POST['feed_id']) : false;
		if ($feed_id) {
			$feeds_table = new FeedsTable();
			$feeds_table->duplicate_feed($feed_id);

			wp_send_json_success(['feeds' => Utils::get_feeds_list()]);
		}

		wp_die();
	}

	/**
	 * Used in an AJAX call to delete feeds from the Database
	 * $_POST data.
	 *
	 * @since 1.0
	 */
	public function delete_feeds()
	{
		check_ajax_referer('sbtt-admin', 'nonce');

		if (! sbtt_current_user_can()) {
			wp_send_json_error();
		}

		$feeds_id = isset($_POST['feeds_ids']) ? sbtt_sanitize_data($_POST['feeds_ids']) : false;
		if (! empty($feeds_id) && is_array($feeds_id)) {
			$feeds_id    = array_map('absint', $feeds_id);
			$feeds_table = new FeedsTable();
			$feeds_table->delete_feeds($feeds_id);

			wp_send_json_success(['feeds' => Utils::get_feeds_list()]);
		}

		wp_die();
	}

	/**
	 * Used in an AJAX call to preview the feed in the customizer
	 * Returns Feed info or false!
	 *
	 * @since 1.0
	 */
	public function feed_customizer_fly_preview()
	{
		check_ajax_referer('sbtt-admin', 'nonce');

		if (! sbtt_current_user_can()) {
			wp_send_json_error();
		}

		if (! isset($_POST['feedID']) && ! isset($_POST['previewSettings'])) {
			wp_send_json_error();
		}

		$feed_id          = isset($_POST['feedID']) ? absint($_POST['feedID']) : false;
		$feed_name        = isset($_POST['feedName']) ? sanitize_text_field(wp_unslash($_POST['feedName'])) : '';
		$preview_settings = isset($_POST['previewSettings']) ? sbtt_sanitize_data($_POST['previewSettings']) : [];

		// Get updated feed info based on settings. Suffix explicitly, like
		// builder_update(): a request with feedID but no previewSettings gets
		// nothing from FeedCache's heuristic, and would write the unsuffixed row
		// that Pro's load-more gate treats as proof of an embed.
		$feed_cache = new FeedCache($feed_id . '_CUSTOMIZER', 12 * HOUR_IN_SECONDS);
		$feed_cache->clear('posts');

		$feed = new Feed($preview_settings, $feed_id, $feed_cache);
		$feed->init();
		$feed->get_set_cache();

		$posts  = $feed->get_post_set_page();
		$errors = $feed->get_errors();

		if (isset($preview_settings['sortRandomEnabled']) && $preview_settings['sortRandomEnabled'] === true) {
			shuffle($posts);
		}

		$return = [
			'posts'  => $posts,
			'errors' => $errors,
		];

		// Update feed settings depending on feed templates.
		if (isset($_POST['isFeedTemplatesPopup'])) {
			$preview_settings   = Utils::get_feed_settings_by_feed_templates($preview_settings);
			$return['settings'] = $preview_settings;
		}

		wp_send_json_success($return);

		wp_die();
	}

	/**
	 * Ajax handler to delete a source.
	 *
	 * @return void
	 */
	public function delete_source()
	{
		check_ajax_referer('sbtt-admin', 'nonce');

		if (! sbtt_current_user_can()) {
			wp_send_json_error();
		}

		if (! isset($_POST['sourceID'])) {
			wp_send_json_error();
		}

		if (isset($_POST['sourceID'], $_POST['sourceOpenID'])) {
			$source_id    = sanitize_text_field($_POST['sourceID']);
			$open_id      = sanitize_text_field($_POST['sourceOpenID']);
			$source_table = new SourcesTable();
			$source_table->delete_source($source_id);

			// TODO:: test this
			$args = [
				'open_id' => $open_id,
			];

			$relay    = new Relay();
			$response = $relay->call('source/remove', $args);

			$sources = $source_table->get_sources();

			wp_send_json_success(['sourcesList' => $sources ? $sources : []]);
		}

		wp_die();
	}

	/**
	 * Ajax handler to import feed settings.
	 *
	 * @return void
	 */
	public function import_feed_settings()
	{
		check_ajax_referer('sbtt-admin', 'nonce');

		if (! sbtt_current_user_can()) {
			wp_send_json_error();
		}

		$filename = isset($_FILES['feedFile']['name']) ? sanitize_file_name($_FILES['feedFile']['name']) : '';
		$ext      = pathinfo($filename, PATHINFO_EXTENSION);
		if ('json' !== $ext) {
			wp_send_json_error([ 'message' => __('Supports only JSON file', 'feeds-for-tiktok') ]);
		}

		$tmp_name = isset($_FILES['feedFile']['tmp_name']) ? sanitize_text_field($_FILES['feedFile']['tmp_name']) : '';
		if (! is_uploaded_file($tmp_name)) {
			wp_send_json_error([ 'message' => __('No file was uploaded. Please choose a TikTok feed export file.', 'feeds-for-tiktok') ]);
		}

		$imported_settings = file_exists($tmp_name) ? file_get_contents($tmp_name) : '';
		if ('' === trim((string) $imported_settings)) {
			wp_send_json_error([ 'message' => __('This file is empty.', 'feeds-for-tiktok') ]);
		}

		$imported_settings = json_decode($imported_settings, true);
		if (! is_array($imported_settings)) {
			wp_send_json_error([ 'message' => __('This file is not valid JSON.', 'feeds-for-tiktok') ]);
		}

		// A TikTok export is one get_feeds_list() row: feed_name, a settings array and sourcesList rows keyed by
		// open_id. Instagram, YouTube, X and Facebook exports are flat settings; a Reviews export has settings and
		// sourcesList too, but its sources carry account_id, not open_id.
		$is_tiktok = isset($imported_settings['feed_name'], $imported_settings['settings']) && is_array($imported_settings['settings'])
			&& (! isset($imported_settings['sourcesList']) || is_array($imported_settings['sourcesList']));
		foreach ($is_tiktok && ! empty($imported_settings['sourcesList']) ? $imported_settings['sourcesList'] : [] as $source) {
			if (! is_array($source) || empty($source['open_id'])) {
				$is_tiktok = false;
			}
		}
		if (! $is_tiktok) {
			wp_send_json_error([ 'message' => __('This file is not a TikTok feed export.', 'feeds-for-tiktok') ]);
		}

		if (empty($imported_settings['sourcesList'])) {
			wp_send_json_error([ "message" => __("No feed source is included. Cannot upload feed.", "feeds-for-tiktok") ]);
		}

		$feed_id    = false;
		$feed_name  = isset($imported_settings['feed_name']) ? sanitize_text_field($imported_settings['feed_name']) : '';
		$feed_title = isset($imported_settings['feed_title']) ? sanitize_text_field($imported_settings['feed_title']) : '';
		$feed_style = isset($imported_settings['feed_style']) ? sanitize_text_field(wp_unslash($imported_settings['feed_style'])) : '';
		$settings   = isset($imported_settings['settings']) ? sbtt_sanitize_data($imported_settings['settings']) : [];

		$feeds = array(
			'id'            => false,
			'feed_name'     => $feed_name,
			'feed_title'    => $feed_title,
			'settings'      => $settings,
			'feed_style'    => $feed_style,
			'last_modified' => gmdate('Y-m-d H:i:s'),
		);

		// Update or insert the feed.
		$feeds_table = new FeedsTable();
		$feed_id     = $feeds_table->update_or_insert($feeds);

		if ($feed_id) {
			wp_send_json_success([
				"message" => __("Feed settings imported successfully", "feeds-for-tiktok"),
				"feed_id" => $feed_id
			]);
		} else {
			wp_send_json_error([ "message" => __("Could not import feed, Please try again", "feeds-for-tiktok") ]);
		}

		wp_die();
	}

	/**
	 * Ajax handler to clear all caches.
	 *
	 * @return void
	 */
	public function clear_all_caches()
	{
		check_ajax_referer('sbtt-admin', 'nonce');

		if (! sbtt_current_user_can()) {
			wp_send_json_error();
		}

		// Clear cache from cache table.
		$cache_table = new FeedCacheTable();
		$cache_table->clear_feed_cache();

		$posts_table = new PostsTable();
		$posts_table->delete_all_posts();

		// Clear transients.
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query("DELETE FROM $wpdb->options WHERE option_name LIKE '_transient_sbtt_%'");

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query("DELETE FROM $wpdb->options WHERE option_name LIKE '_transient_timeout_sbtt_%'");

		// Clear cache of major caching plugins.
		if (isset($GLOBALS['wp_fastest_cache']) && method_exists($GLOBALS['wp_fastest_cache'], 'deleteCache')) {
			$GLOBALS['wp_fastest_cache']->deleteCache();
		}

		// WP Super Cache.
		if (function_exists('wp_cache_clear_cache')) {
			wp_cache_clear_cache();
		}

		// W3 Total Cache.
		if (function_exists('w3tc_flush_all')) {
			w3tc_flush_all();
		}

		if (function_exists('sg_cachepress_purge_cache')) {
			sg_cachepress_purge_cache();
		}

		if (class_exists('W3_Plugin_TotalCacheAdmin')) {
			$plugin_totalcacheadmin = & w3_instance('W3_Plugin_TotalCacheAdmin');
			$plugin_totalcacheadmin->flush_all();
		}

		if (function_exists('rocket_clean_domain')) {
			rocket_clean_domain();
		}

		if (has_action('litespeed_purge_all')) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			do_action('litespeed_purge_all');
		}

		$global_settings = get_option('sbtt_global_settings', []);
		$global_settings['api_site_access_token'] = '';
		$global_settings['api_site_error']        = '';
		update_option('sbtt_global_settings', $global_settings);
		delete_option('sbtt_resize_images_data');

		// Register now, so a Connect clicked right after this works on a moved site.
		delete_transient('sbtt_register_website_retry');
		( new RegisterWebsiteRoutine() )->run();

		wp_send_json_success();

		wp_die();
	}

	/**
	 * Ajax handler to reset posts and images.
	 *
	 * @return void
	 */
	public function reset_posts_images()
	{
		check_ajax_referer('sbtt-admin', 'nonce');

		if (! sbtt_current_user_can()) {
			wp_send_json_error();
		}

		$feed_cache_table = new FeedCacheTable();
		$feed_cache_table->clear_feed_cache();

		$upload = wp_upload_dir();
		$upload_dir = trailingslashit($upload['basedir']) . SBTT_UPLOAD_FOLDER_NAME;

		if (file_exists($upload_dir)) {
			$files = glob($upload_dir . '/*');
			foreach ($files as $file) {
				if (is_file($file)) {
					unlink($file); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				}
			}
		}

		$posts_table = new PostsTable();
		$posts_table->reset_images_done();

		delete_transient('sbtt_heic_capability');

		wp_send_json_success();

		wp_die();
	}

	/**
	 * Ajax handler to process OAuth tokens from URL fragment.
	 *
	 * Receives tokens sent via JavaScript after being captured from URL fragment.
	 * This approach avoids URL length limits since fragments are not sent to server.
	 *
	 * @return void
	 */
	public function process_oauth_tokens()
	{
		check_ajax_referer('sbtt-admin', 'nonce');

		if (! sbtt_current_user_can()) {
			wp_send_json_error(['message' => 'Unauthorized']);
		}

		// Verify OAuth nonce from connect site.
		$oauth_nonce = isset($_POST['sbtt_con']) ? sanitize_key($_POST['sbtt_con']) : '';
		if (! wp_verify_nonce($oauth_nonce, 'sbtt_con')) {
			wp_send_json_error(['message' => 'Invalid OAuth nonce']);
		}

		// Extract tokens from POST data.
		$access_token  = isset($_POST['sbtt_access_token']) ? sanitize_text_field(wp_unslash($_POST['sbtt_access_token'])) : '';
		$refresh_token = isset($_POST['sbtt_refresh_token']) ? sanitize_text_field(wp_unslash($_POST['sbtt_refresh_token'])) : '';

		if (empty($access_token) || empty($refresh_token)) {
			wp_send_json_error(['message' => 'Missing tokens']);
		}

		// Build OAuth data array to pass directly to retrieve_user_info().
		$oauth_data = array(
			'access_token'       => $access_token,
			'refresh_token'      => $refresh_token,
			'openid'             => isset($_POST['sbtt_openid']) ? sanitize_text_field(wp_unslash($_POST['sbtt_openid'])) : '',
			'expires_in'         => isset($_POST['sbtt_expires_in']) ? absint($_POST['sbtt_expires_in']) : 0,
			'refresh_expires_in' => isset($_POST['sbtt_refresh_expires_in']) ? absint($_POST['sbtt_refresh_expires_in']) : 0,
			'scope'              => isset($_POST['sbtt_scope']) ? sanitize_text_field(wp_unslash($_POST['sbtt_scope'])) : '',
		);

		// Process user info with OAuth data.
		$source = Utils::retrieve_user_info($oauth_data);

		if ($source && ! isset($source['error'])) {
			// Reconnecting can refresh tokens for an existing source, so clear the
			// cached feed data (incl. the stale errors entry that blocks refetch)
			// so the next view pulls fresh posts.
			(new FeedCacheTable())->clear_feed_cache();

			// Store source data in transient for retrieval after page reload.
			// This enables the feed creation flow to continue after OAuth redirect.
			// TTL of 5 minutes allows for slow connections and speed bump confirmation.
			set_transient('sbtt_new_source_data_' . get_current_user_id(), $source, 5 * MINUTE_IN_SECONDS);
			wp_send_json_success(['source' => $source]);
		} else {
			$error_message = isset($source['error']) ? $source['error'] : 'Failed to process connection';
			wp_send_json_error(['message' => $error_message]);
		}
	}
}
