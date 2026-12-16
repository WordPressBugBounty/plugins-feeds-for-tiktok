<?php

namespace SmashBalloon\TikTokFeeds\Common\Settings;

use Smashballoon\Stubs\Services\ServiceProvider;

/**
 * Settings menu entry. The page body is the shared sb-common Settings page,
 * which takes over this slug once the build claims it.
 */
class SettingsBuilder extends ServiceProvider
{
	/**
	 * Register the service.
	 *
	 * @return void
	 */
	public function register()
	{
		if (! is_admin()) {
			return;
		}

		// Runs on every admin load, AJAX included, before admin_init.
		if (class_exists('\TikTokFeeds\Vendor\Smashballoon\Framework\Packages\Settings\Takeover')) {
			\TikTokFeeds\Vendor\Smashballoon\Framework\Packages\Settings\Takeover::claim('tiktok');
		}

		add_action('admin_menu', [ $this, 'register_menu' ]);
	}

	/**
	 * Register the Settings submenu. Always registered: the license card lives
	 * here, so an invalid/expired license must not lock the user out of it.
	 *
	 * @return void
	 */
	public function register_menu()
	{
		add_submenu_page(
			SBTT_MENU_SLUG,
			__('Settings', 'feeds-for-tiktok'),
			__('Settings', 'feeds-for-tiktok'),
			sbtt_get_cap(), // Same filterable cap as the other TikTok pages, so the page and its save agree.
			'sbtt-settings',
			array( $this, 'render_settings_unavailable' ),
			2
		);
	}

	/**
	 * Fallback body for the Settings page when the shared sb-common page did not take it over
	 * (for example another active plugin owns the takeover with an older sb-common copy).
	 *
	 * @return void
	 */
	public function render_settings_unavailable()
	{
		echo '<div class="wrap"><h1>' . esc_html__( 'Settings', 'feeds-for-tiktok' ) . '</h1><div class="notice notice-error inline"><p>'
			. esc_html__( 'The Settings page could not be loaded. Please update TikTok Feeds and any other Smash Balloon plugins, or contact support.', 'feeds-for-tiktok' )
			. ' <a href="' . esc_url( 'https://smashballoon.com/support/?tiktok&utm_campaign=tiktok-free&utm_source=settings&utm_medium=support' ) . '" target="_blank" rel="noopener">'
			. esc_html__( 'Get support', 'feeds-for-tiktok' )
			. '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'feeds-for-tiktok' ) . '</span></a></p></div></div>';
	}
}
