<?php

use SmashBalloon\TikTokFeeds\Common\Utils;
use SmashBalloon\TikTokFeeds\Common\AuthorizationStatusCheck;
use SmashBalloon\TikTokFeeds\Common\SourceErrors;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * Check if the current user has the required capability to manage TikTok feeds.
 *
 * @return bool
 */
function sbtt_current_user_can()
{
	$cap = current_user_can('manage_tiktok_feed_options') ? 'manage_tiktok_feed_options' : 'manage_options';
	$cap = apply_filters('sbtt_settings_pages_capability', $cap);
	return current_user_can($cap);
}

/**
 * Get the capability string for menu registration and similar usage.
 *
 * @return string
 */
function sbtt_get_cap()
{
	$cap = current_user_can('manage_tiktok_feed_options') ? 'manage_tiktok_feed_options' : 'manage_options';
	return apply_filters('sbtt_settings_pages_capability', $cap);
}


/**
 * Encodes a PHP value into a JSON string.
 *
 * This function checks if the WordPress function `wp_json_encode()` is available and uses it to encode the value into JSON.
 * If `wp_json_encode()` is not available, it falls back to the native `json_encode()` function.
 *
 * @param mixed $thing The value to be encoded.
 * @return string The JSON-encoded string.
 */
function sbtt_json_encode($thing)
{
	if (function_exists('wp_json_encode')) {
		return wp_json_encode($thing);
	} else {
		return json_encode($thing);
	}
}

/**
 * Get the settings defaults
 *
 * @return array
 */
function sbtt_feed_settings_defaults()
{
	$is_pro = defined('SBTT_PRO') && SBTT_PRO === true;

	return [
		'feedType'                    => 'own_timeline',
		'sources'                     => [],
		'feedTemplate'                => 'default',

		// Layout.
		'layout'                      => 'grid',
		'verticalSpacing'             => 20,
		'horizontalSpacing'           => 16,
		'contentLength'               => 100,
		'numPostDesktop'              => 9,
		'numPostTablet'               => 8,
		'numPostMobile'               => 6,
		// Grid.
		'gridDesktopColumns'          => 3,
		'gridTabletColumns'           => 2,
		'gridMobileColumns'           => 1,
		// Masonry.
		'masonryDesktopColumns'       => 3,
		'masonryTabletColumns'        => 2,
		'masonryMobileColumns'        => 1,
		// Carousel.
		'carouselDesktopColumns'      => 3,
		'carouselTabletColumns'       => 2,
		'carouselMobileColumns'       => 1,
		'carouselDesktopRows'         => 1,
		'carouselTabletRows'          => 1,
		'carouselMobileRows'          => 1,
		'carouselLoopType'            => 'infinity',
		'carouselIntervalTime'        => 5000,
		'carouselShowArrows'          => false,
		'carouselShowPagination'      => true,
		'carouselEnableAutoplay'      => true,
		// Gallery.
		'galleryDesktopColumns'       => 3,
		'galleryTabletColumns'        => 2,
		'galleryMobileColumns'        => 1,

		// Header.
		'showHeader'                  => true,
		'headerContent'               => ['avatar', 'name', 'username', 'description', 'stats', 'button'],
		'headerPadding'               => [],
		'headerMargin'                => ['bottom' => 50],
		// Profile Picture.
		'headerAvatar'                => $is_pro ? 'medium' : 'small',
		'headerAvatarPadding'         => [],
		'headerAvatarMargin'          => [],
		// Name.
		'headerNameFont'              => [
			'weight' => 600,
			'size'   => 16,
			'height' => 1,
		],
		'headerNameColor'             => '#141B38',
		'headerNamePadding'           => [],
		'headerNameMargin'            => [],
		// Username.
		'headerUsernameFont'          => [
			'weight' => 400,
			'size'   => 13,
			'height' => 1,
		],
		'headerUsernameColor'         => '#696D80',
		'headerUsernamePadding'       => [],
		'headerUsernameMargin'        => [],
		// Description.
		'headerDescriptionFont'       => [
			'weight' => 400,
			'size'   => 13,
			'height' => 1,
		],
		'headerDescriptionColor'      => '#696D80',
		'headerDescriptionPadding'    => [],
		'headerDescriptionMargin'     => [],
		// Stats.
		'headerStatsFont'             => [
			'weight' => 600,
			'size'   => 13,
			'height' => 1,
		],
		'headerStatsColor'            => '#141B38',
		// Stats Description.
		'headerStatsDescriptionFont'  => [
			'weight' => 400,
			'size'   => 13,
			'height' => 1,
		],
		'headerStatsDescriptionColor' => '#141B38',
		'headerStatsPadding'          => [],
		'headerStatsMargin'           => ['top' => 16],
		// Button.
		'headerButtonContent'         => __('Follow on TikTok', 'feeds-for-tiktok'),
		'headerButtonFont'            => [
			'weight' => 600,
			'size'   => 12,
			'height' => 1.5,
		],
		'headerButtonColor'           => '#ffffff',
		'headerButtonBg'              => '#FF3B5C',
		'headerButtonHoverColor'      => '#ffffff',
		'headerButtonHoverBg'         => '#FF3B5C',
		'headerButtonPadding'         => [
			'top'    => 6,
			'right'  => 8,
			'bottom' => 6,
			'left'   => 8,
		],
		'headerButtonMargin'          => [],

		// Post Style.
		'postStyle'                   => 'regular',
		'boxedBackgroundColor'        => '#ffffff',
		'boxedBoxShadow'              => [],
		'boxedBorderRadius'           => [],
		'postStroke'                  => [],
		'postPadding'                 => [
			'bottom' => 20,
		],

		'postElements'                => ['thumbnail', 'playIcon', 'views', 'likes', 'caption'],
		'captionFont'                 => [
			'weight' => 400,
			'size'   => 13,
			'height' => '1.4em',
		],
		'captionColor'                => '#2C324C',
		'captionPadding'              => [
			'top'    => 12,
			'bottom' => 12,
		],
		'captionMargin'               => [],

		// Video Player Experience.
		'videoPlayer'                 => 'lightbox',

		// Loadmore Button.
		'showLoadButton'              => true,
		'loadButtonText'              => __('Load More', 'feeds-for-tiktok'),
		'loadButtonFont'              => [
			'weight' => 600,
			'size'   => 14,
			'height' => '1em',
		],
		'loadButtonColor'             => '#141B38',
		'loadButtonHoverColor'        => '#ffffff',
		'loadButtonBg'                => '#E6E6EB',
		'loadButtonHoverBg'           => '#FE544F',

		'loadButtonPadding'           => [
			'top'    => 15,
			'bottom' => 15,
		],
		'loadButtonMargin'            => [
			'top' => 20,
			'bottom' => 20,
		],

		// Sort.
		'sortFeedsBy'                 => 'latest',
		'sortRandomEnabled'           => false,

		// Filters.
		'includeWords'                => '',
		'excludeWords'                => '',
	];
}

/**
 * Get the TikTok connection URLs
 *
 * @param bool $is_settings Whether or not the URL is for the settings page.
 * @return array
 */
function sbtt_get_tiktok_connection_urls($is_settings = false)
{
	$urls            = array();
	$nonce           = wp_create_nonce('sbtt_con');
	$admin_url_state = ($is_settings) ? admin_url('admin.php?page=sbtt-settings') : admin_url('admin.php?page=sbtt');
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$sw_flag         = ! empty($_GET['sw-feed']) ? true : false;

	// If the admin_url isn't returned correctly then use a fallback.
	if ($admin_url_state == '/wp-admin/admin.php?page=sbtt' || $admin_url_state == '/wp-admin/admin.php?page=sbtt&tab=configuration') {
		$host = filter_input(INPUT_SERVER, 'HTTP_HOST', FILTER_SANITIZE_URL);
		$request_uri = filter_input(INPUT_SERVER, 'REQUEST_URI', FILTER_SANITIZE_URL);
		$admin_url_state = esc_url('http://' . $host . $request_uri);
	}

	// The broker sends the state URL's scheme://host to the relay as `website`, and the
	// relay matches it exactly against the registered site_url(). Use the home option's
	// scheme, so an http home with an https admin still matches its registration.
	$home_scheme = wp_parse_url((string) get_option('home'), PHP_URL_SCHEME);
	if ($home_scheme === 'http' || $home_scheme === 'https') {
		$admin_url_state = set_url_scheme($admin_url_state, $home_scheme);
	}

	// Get current user email for Lindris onboarding, with admin email as fallback.
	$current_user   = wp_get_current_user();
	$wordpress_user = ! empty($current_user->user_email) ? $current_user->user_email : get_option('admin_email', '');

	// Determine license type (pro or free).
	$is_pro = defined('SBTT_PRO') && SBTT_PRO === true;

	$urls['page']           = SBTT_CONNECT_URL;
	$urls['stateURL']       = $admin_url_state;
	$urls['sbtt_con']       = $nonce;
	$urls['sw_feed']        = $sw_flag;
	// Version 3: Fragment-based token passing via JavaScript + AJAX.
	$urls['sbtt_connect_ver'] = 3;
	$urls['wordpress_user']   = $wordpress_user;
	$urls['v']                = $is_pro ? 'pro' : 'free';

	return $urls;
}

/**
 * The fields to send to the connect relay (SBTT_CONNECT_URL) to start a TikTok connect.
 *
 * The relay starts OAuth only when the request carries `state`, the admin URL to return to.
 * Without it the relay answers "Unauthorized". The return URL is called `stateURL` in
 * sbtt_get_tiktok_connection_urls() (the customizer reads that key), so a caller that copies
 * that array's keys would send the wrong field. Send these fields instead.
 *
 * @param bool $is_settings Whether the admin returns to the Settings page.
 * @return array<string, string|int> Field name => raw value. The caller encodes them for its transport.
 */
function sbtt_get_tiktok_connect_request_fields($is_settings = false)
{
	$urls   = sbtt_get_tiktok_connection_urls($is_settings);
	$fields = array(
		'sbtt_con'         => $urls['sbtt_con'],
		'state'            => $urls['stateURL'],
		'sbtt_connect_ver' => $urls['sbtt_connect_ver'],
	);

	// Same optional fields, and values, as the customizer's AddSourceModal.
	if (! empty($urls['sw_feed'])) {
		$fields['sw_feed'] = 'true';
	}
	if (! empty($urls['wordpress_user'])) {
		$fields['wordpress_user'] = $urls['wordpress_user'];
	}
	if (! empty($urls['v'])) {
		$fields['v'] = $urls['v'];
	}

	return $fields;
}

/**
 * A function to check if the site is ssl enabled.
 *
 * @return bool
 */
function sbtt_is_ssl()
{
	// cloudflare.
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
	if (! empty($_SERVER['HTTP_CF_VISITOR'])) {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		$cfo = json_decode($_SERVER['HTTP_CF_VISITOR']);
		if (isset($cfo->scheme) && 'https' === $cfo->scheme) {
			return true;
		}
	}

	// other proxy.
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
	if (! empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && 'https' === $_SERVER['HTTP_X_FORWARDED_PROTO']) {
		return true;
	}

	return function_exists('is_ssl') ? is_ssl() : false;
}

/**
 * Sanitize the data.
 *
 * @param mixed $raw_data Raw data to be sanitized.
 * @return mixed
 */
function sbtt_sanitize_data($raw_data)
{
	if (is_string($raw_data) && is_array(json_decode(wp_unslash($raw_data), true)) && (json_last_error() == JSON_ERROR_NONE)) {
		$raw_data = json_decode(wp_unslash($raw_data), true);
	}

	if (is_string($raw_data) && filter_var($raw_data, FILTER_VALIDATE_URL)) {
		$raw_data = esc_url_raw($raw_data);
	} elseif (is_bool($raw_data)) {
		$raw_data = (bool) $raw_data;
	} elseif (is_numeric($raw_data)) {
		$raw_data = absint($raw_data);
	} elseif (is_array($raw_data)) {
		foreach ($raw_data as $key => $value) {
			$raw_data[$key] = sbtt_sanitize_data($value);
		}
	} else {
		$raw_data = sanitize_text_field(wp_unslash($raw_data));
	}

	return $raw_data;
}

/**
 * Get Whitespace
 *
 * @param int $times Number of times to repeat the whitespace.
 * @return string
 */
function sbtt_get_whitespace($times)
{
	return str_repeat('&nbsp;', $times);
}

/**
 * Make a value safe for the Support-page system info.
 *
 * SMASH-2498: the system info reaches the page through wp_localize_script(),
 * which html_entity_decode()s every top-level scalar, so esc_html() is undone in
 * transit. The shared customizer now renders it as text (SMASH-2035); this helper
 * stays as a second layer, because users paste the copied text into support tools
 * that may render HTML. Decode and strip run together until the value stops changing, so no
 * tag and no entity is left for that single decode to turn into markup. Looping
 * the strip as well as the decode matters: stripping a filler tag can join two
 * halves into a new entity. The pass count is capped; a value that is still
 * changing at the cap was built to do so and returns an empty string.
 *
 * @param mixed $value Value destined for the system info.
 * @return string
 */
function sbtt_support_info_text($value)
{
	if (! is_scalar($value)) {
		return '';
	}

	$max      = 12;
	$value    = (string) $value;
	$previous = null;
	$passes   = 0;

	while ($value !== $previous && $passes < $max) {
		$previous = $value;
		$passes++;

		$decoded = null;
		$decodes = 0;
		while ($value !== $decoded && $decodes < $max) {
			$decoded = $value;
			$decodes++;
			$value   = html_entity_decode($value, ENT_QUOTES, 'UTF-8');
		}

		$value = wp_strip_all_tags($value);
	}

	return $value !== $previous ? '' : $value;
}

/**
 * Get Site and Server Info
 *
 * @return string
 */
function sbtt_get_site_n_server_info()
{
	$allow_url_fopen = ini_get('allow_url_fopen') ? "Yes" : "No";
	$php_curl = is_callable('curl_init') ? "Yes" : "No";
	$php_json_decode = function_exists("json_decode") ? "Yes" : "No";
	$php_ssl = in_array('https', stream_get_wrappers()) ? "Yes" : "No";

	$output = '## SITE/SERVER INFO: ##' . "</br>";
	$output .= 'Plugin Version:' . sbtt_get_whitespace(11) . sbtt_support_info_text(SBTT_PLUGIN_NAME . ' ' . SBTTVER) . "</br>";
	$output .= 'Site URL:' . sbtt_get_whitespace(17) . sbtt_support_info_text(site_url()) . "</br>";
	$output .= 'Home URL:' . sbtt_get_whitespace(17) . sbtt_support_info_text(home_url()) . "</br>";
	$output .= 'WordPress Version:' . sbtt_get_whitespace(8) . sbtt_support_info_text(get_bloginfo('version')) . "</br>";
	$output .= 'PHP Version:' . sbtt_get_whitespace(14) . sbtt_support_info_text(PHP_VERSION) . "</br>";
	$output .= 'Web Server Info:' . sbtt_get_whitespace(10) . sbtt_support_info_text(isset($_SERVER['SERVER_SOFTWARE']) ? $_SERVER['SERVER_SOFTWARE'] : '') . "</br>"; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
	$output .= 'PHP allow_url_fopen:' . sbtt_get_whitespace(6) . $allow_url_fopen . "</br>";
	$output .= 'PHP cURL:' . sbtt_get_whitespace(17) . $php_curl . "</br>";
	$output .= 'JSON:' . sbtt_get_whitespace(21) . $php_json_decode . "</br>";
	$output .= 'SSL Stream:' . sbtt_get_whitespace(15) . $php_ssl . "</br>";
	$output .= "</br>";

	return $output;
}

/**
 * Get Active Plugins
 *
 * @return string
 */
function sbtt_get_active_plugins_info()
{
	$plugins = get_plugins();
	$active_plugins = get_option('active_plugins');
	$output = "## ACTIVE PLUGINS: ## </br>";

	foreach ($plugins as $plugin_path => $plugin) {
		if (in_array($plugin_path, $active_plugins)) {
			$output .= sbtt_support_info_text($plugin['Name']) . ': ' . sbtt_support_info_text($plugin['Version']) . "</br>";
		}
	}

	$output .= "</br>";

	return $output;
}

/**
 * Get Global Settings
 *
 * @return string
 */
function sbtt_get_global_settings_info()
{
	$output = '## GLOBAL SETTINGS: ## </br>';
	$global_settings = get_option('sbtt_global_settings', array());

	$plugin_status = new AuthorizationStatusCheck();

	$statuses = $plugin_status->get_statuses();

	if (Utils::sbtt_is_pro()) {
		$output .= 'License key: ';
		if (isset($global_settings['license_key'])) {
			$output .= sbtt_support_info_text($global_settings['license_key']);
		} else {
			$output .= ' Not added';
		}

		$output .= '</br>';
		$output .= 'License Tier: ';
		if (isset($statuses['license_tier'])) {
			$output .= sbtt_support_info_text($statuses['license_tier']);
		} else {
			$output .= ' Not Set';
		}
		$output .= '</br>';
		$output .= 'License status: ';
		if (isset($global_settings['license_status'])) {
			// sanitize_key() on READ, not just on write. This blob is shipped through
			// wp_localize_script(), which html_entity_decode()s every top-level scalar,
			// so esc_html() alone is inert (an entity-encoded payload is reassembled in
			// transit). The page renders it as text, but the copied text can land in a
			// support tool that renders HTML. Hardening only at
			// the write boundary would leave two holes: a value poisoned before that
			// hardening shipped, and the five callers that write sbtt_global_settings
			// with a direct update_option(). sanitize_key() removes '&', '<' and '>'
			// outright, which is the invariant this sink needs, and it is lossless for
			// the real EDD status tokens (valid, expired, site_inactive, ...).
			// esc_html() is kept so the escaping is still correct if this page ever
			// stops going through the localize transport.
			$output .= esc_html(sanitize_key($global_settings['license_status']));
		} else {
			$output .= ' Inactive';
		}
		$output .= '</br>';
	}
	$output .= 'Preserve settings if plugin is removed: ';
	$output .= isset($global_settings['preserve_settings']) && ($global_settings['preserve_settings']) ? 'Yes' : 'No';
	$output .= '</br>';
	$output .= 'Caching: ';
	$output .= $statuses['license_tier'] === 'pro' ? 'Twice daily' : 'daily';

	$output .= '</br>';
	$output .= 'GDPR: ';
	// Same read-side hardening as license_status above. This line previously had no
	// escaping at all, so gdpr had zero defence at the sink; sanitize_key() is
	// lossless for its only real values ('auto', 'yes', 'no').
	$output .= isset($global_settings['gdpr']) ? esc_html(sanitize_key($global_settings['gdpr'])) : ' Not setup';
	$output .= '</br>';
	$output .= 'Optimize Images: ';
	$output .= isset($global_settings['optimize_images']) && $global_settings['optimize_images'] === true ? 'Enabled' : 'Disabled';
	$output .= '</br>';
	$output .= 'Usage Tracking: ';
	$output .= isset($global_settings['usagetracking']) && $global_settings['usagetracking'] === true ? 'Enabled' : 'Disabled';
	$output .= '</br>';
	$output .= '</br>';
	$output .= '</br>';

	return $output;
}

/**
 * Get Sources Settings
 *
 * @return string
 */
function sbtt_get_sources_settings_info()
{
	$output = '## SOURCES: ## </br>';
	$source_list = Utils::get_sources_list();

	if (!$source_list) {
		$output .= 'No sources found';
		$output .= '</br>';

		return $output;
	}

	foreach ($source_list as $source) {
		$output .= sbtt_support_info_text($source['display_name'] ?? '') . ' ( Open ID => ' . sbtt_support_info_text($source['open_id'] ?? '') . ' )';
		$output .= '</br>';
	}
	$output .= '</br>';

	return $output;
}

/**
 * Get the error message and directions to show for a relay error.
 *
 * @param string $message Error message.
 * @param string $code    Optional error code. A reconnect code gets the reconnect notice
 *                        even when the message is the provider's own text.
 * @return array
 */
function sbtt_get_error_message_and_directions($message, $code = '')
{
	if (SourceErrors::is_reconnect_error($message) || SourceErrors::is_reconnect_error($code)) {
		return SourceErrors::notice();
	}

	// Surface the original message rather than discarding it, so an
	// unrecognised error never renders as a blank notice.
	return [
		'message'    => $message,
		'directions' => '',
	];
}

/**
 * Get Upgrade Plugin link
 *
 * @return string
 */
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
function get_upgrade_pro_plugin_link($license_key = null)
{
	return empty($license_key)
		? 'https://smashballoon.com/tiktok-feeds/tiktok-lite-upgrade/?utm_campaign=tiktok-free&utm_source=settings&utm_medium=upgrade'
		:  sprintf(
			'https://smashballoon.com/pricing/tiktok-feed/?license_key=%s&upgrade=true&utm_campaign=tiktok-pro&utm_source=settings&utm_medium=license&utm_content=upgrade',
			$license_key
		);
}
