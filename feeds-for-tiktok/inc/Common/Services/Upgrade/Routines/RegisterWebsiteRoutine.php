<?php

namespace SmashBalloon\TikTokFeeds\Common\Services\Upgrade\Routines;

use Smashballoon\Stubs\Services\ServiceProvider;
use SmashBalloon\TikTokFeeds\Common\Relay\Relay;

class RegisterWebsiteRoutine extends ServiceProvider
{
	/**
	 * The target version for this routine.
	 *
	 * @var int
	 */
	protected $target_version = 0;

	/**
	 * Registers the routine.
	 *
	 * @return void
	 */
	public function register()
	{
		if ($this->will_run()) {
			$this->run();
		}
	}

	/**
	 * Checks if the routine will run.
	 *
	 * @return bool
	 */
	protected function will_run()
	{
		// A malformed home option gives no URL to register.
		if (self::site_url() === '') {
			return false;
		}

		$global_settings = get_option('sbtt_global_settings', []);
		$url_hash        = md5(self::site_url());

		// A token or error stored for another URL (cloned, migrated or staged site)
		// is not valid for this one, so register again for this URL. A migration
		// search-replace rewrites api_site_url to the new URL but not its hash.
		if (! isset($global_settings['api_site_url']) || $global_settings['api_site_url'] !== self::site_url()) {
			$needs_register = true;
		} elseif (isset($global_settings['api_site_url_hash']) && $global_settings['api_site_url_hash'] !== $url_hash) {
			$needs_register = true;
		} elseif (isset($global_settings['api_site_error']) && $global_settings['api_site_error'] !== '') {
			// Retry a failed registration once a day instead of never again.
			$registered_at  = isset($global_settings['api_site_registered_at'])
				? (int) $global_settings['api_site_registered_at']
				: 0;
			$needs_register = time() - $registered_at >= DAY_IN_SECONDS;
		} else {
			$needs_register = empty($global_settings['api_site_access_token']);
		}

		// Registered before the hash existed: record it once, so a later move is detected.
		if (! $needs_register && ! isset($global_settings['api_site_url_hash'])) {
			$global_settings['api_site_url_hash'] = $url_hash;
			update_option('sbtt_global_settings', $global_settings);
		}

		// Read the throttle last: a transient with an expiry is not autoloaded, so reading it
		// costs a query. A registration was tried a moment ago, so do not call the relay again.
		return $needs_register && ! get_transient('sbtt_register_website_retry');
	}

	/**
	 * Runs the routine.
	 *
	 * @return void
	 */
	public function run()
	{
		$global_settings       = get_option('sbtt_global_settings', []);

		$args = [
			'url'         => self::site_url(),
			'license_key' => isset($global_settings['license_key']) && ! empty($global_settings['license_key']) ? trim($global_settings['license_key']) : '',
		];

		// Set before the call, so concurrent requests and a relay outage do not pile up.
		set_transient('sbtt_register_website_retry', 1, 5 * MINUTE_IN_SECONDS);

		$relay = new Relay();
		self::save_response($relay->call('auth/register', $args));
	}

	/**
	 * The site URL as the relay keys it: lowercase scheme://host[:port] of the home option.
	 *
	 * Read from the option, not get_home_url(), which follows the request scheme and
	 * home_url filters and would flip between values on mixed HTTP/HTTPS sites.
	 *
	 * @return string
	 */
	public static function site_url()
	{
		$parts = wp_parse_url((string) get_option('home'));
		if (empty($parts['scheme']) || empty($parts['host'])) {
			return '';
		}

		$port = isset($parts['port']) ? ':' . $parts['port'] : '';
		return strtolower($parts['scheme'] . '://' . $parts['host'] . $port);
	}

	/**
	 * Stores an auth/register response with the URL and time it was made for.
	 *
	 * It merges into the settings row the database holds after the call, not the copy this request cached before it.
	 *
	 * @param mixed $response The decoded relay response.
	 *
	 * @return string The site token, or '' when none was issued.
	 */
	public static function save_response($response)
	{
		// The auth/register call takes up to 10 seconds, or 15 inside the licence token follow-up. In that time
		// another request can deactivate the licence, save a new key or create the settings row, and this request's
		// option cache still holds the row from before the call. The write below stores the whole row, so drop the
		// cached copy and merge into the stored row. `alloptions` holds an autoloaded row, the option's own key a row
		// that is not autoloaded, and `notoptions` a row that was missing (SMASH-2575).
		foreach ([ 'alloptions', 'notoptions', 'sbtt_global_settings' ] as $cache_key) {
			wp_cache_delete($cache_key, 'options');
		}

		$global_settings = get_option('sbtt_global_settings', []);

		// A first registration answers {"token": ...}, a repeat one {"data": {"token": ...}}.
		$token = ! empty($response['data']['token']) ? $response['data']['token'] : '';
		if ($token === '' && ! empty($response['token'])) {
			$token = $response['token'];
		}

		if (! empty($response['data']['error'])) {
			$global_settings['api_site_access_token'] = '';
			$global_settings['api_site_error']        = $response['data']['error'];
		} elseif ($token !== '') {
			$global_settings['api_site_access_token'] = $token;
			$global_settings['api_site_error']        = '';
		} else {
			return '';
		}

		$global_settings['api_site_url']           = self::site_url();
		$global_settings['api_site_url_hash']      = md5($global_settings['api_site_url']);
		$global_settings['api_site_registered_at'] = time();
		update_option('sbtt_global_settings', $global_settings);

		return $global_settings['api_site_access_token'];
	}
}
