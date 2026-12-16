<?php

/**
 * Service responsible with plugin global settings functionality.
 *
 * @package tiktok-feeds
 */

namespace SmashBalloon\TikTokFeeds\Common\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Smashballoon\Stubs\Services\ServiceProvider;
use SmashBalloon\TikTokFeeds\Common\Utils;

/**
 * Class SettingsManagerService
 */
class SettingsManagerService extends ServiceProvider
{
	/**
	 * Options name for the global settings.
	 *
	 * @var string
	 */
	private $settings_options = 'sbtt_global_settings';

	/**
	 * Register the service.
	 */
	public function register()
	{
		// The shared settings page saves sbtt_global_settings itself: harden every write of the option.
		add_filter('pre_update_option_' . $this->settings_options, function ($value) {
			return is_array($value) ? self::harden_html_sink_values($value) : $value;
		});
	}

	/**
	 * Update the global settings.
	 *
	 * @param array $settings The settings to update.
	 */
	public function update_global_settings($settings)
	{
		if (! is_array($settings) || empty($settings)) {
			return;
		}

		$settings = self::harden_html_sink_values($settings);

		$current_settings = $this->get_global_settings();
		$updated_settings = wp_parse_args($settings, $current_settings);

		update_option($this->settings_options, $updated_settings);

		if ( array_key_exists( 'usagetracking', $updated_settings ) ) {
			$scheduler = new \SmashBalloon\TikTokFeeds\Common\UsageTracking\Core\Scheduler();
			if ( ! empty( $updated_settings['usagetracking'] ) ) {
				$scheduler->schedule();
			} else {
				$scheduler->unschedule();
			}
		}
	}

	/**
	 * Character-class-restrict the settings values that reach an HTML sink.
	 *
	 * Runs on every write of sbtt_global_settings through the option API:
	 * update_global_settings() calls it, and register() hooks it on
	 * pre_update_option_sbtt_global_settings, so the shared settings page (sb-common
	 * saves the option itself) and the direct update_option() writers
	 * (RegisterWebsiteRoutine::save_response(), also used by Relay, and
	 * AjaxHandlerService::clear_all_caches()) are hardened too. Only a write that
	 * skips update_option() (add_option() on a site without the option, or direct
	 * SQL) is not covered: route new writes through update_option() or
	 * update_global_settings().
	 *
	 * Both keys below are printed into the Support page's system-info blob, which
	 * is shipped to the browser via wp_localize_script() -- entity-decoding every
	 * top-level scalar. The page renders it as text, but its copied text can land
	 * in tools that render HTML. Escaping at the output point is reversed in
	 * transit, and sanitize_text_field()
	 * is not enough either: core only strips tags inside
	 * `if ( str_contains( $filtered, '<' ) )`, so an entity-encoded payload such as
	 * '&#60;img src=x onerror=1&#62;' carries no literal '<', survives byte-identical,
	 * and is reassembled into a live tag downstream.
	 *
	 * sanitize_key() removes '&', '<' and '>' outright, which is the invariant this
	 * sink actually needs. It is lossless for both keys' real value sets:
	 * license_status takes EDD status tokens (valid, expired, site_inactive,
	 * item_name_mismatch, ...) and gdpr takes 'auto' | 'yes' | 'no'.
	 *
	 * license_key is deliberately NOT included: sanitize_key() lowercases, which
	 * would corrupt a real mixed-case licence key and break activation. It needs a
	 * case-preserving treatment, tracked separately.
	 *
	 * @param array $settings Incoming (possibly partial) settings.
	 *
	 * @return array
	 */
	private static function harden_html_sink_values($settings)
	{
		foreach (array( 'license_status', 'gdpr' ) as $key) {
			if (isset($settings[$key]) && is_scalar($settings[$key])) {
				$settings[$key] = sanitize_key($settings[$key]);
			}
		}

		return $settings;
	}

	/**
	 * Get the global settings.
	 *
	 * @return array
	 */
	public function get_global_settings()
	{
		$defaults = $this->get_global_settings_defaults();
		$settings = get_option($this->settings_options, []);
		$settings = wp_parse_args($settings, $defaults);

		return $settings;
	}

	/**
	 * Get the global settings defaults.
	 *
	 * @return array
	 */
	private function get_global_settings_defaults()
	{
		return [
			'optimize_images'     => true,
			'usagetracking'       => Utils::sbtt_is_pro() ? true : false,
			'admin_error_notices' => true,
			'feed_issue_reports'  => true,
			'gdpr'                => 'auto',
		];
	}
}
