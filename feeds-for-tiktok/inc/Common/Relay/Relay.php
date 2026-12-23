<?php

namespace SmashBalloon\TikTokFeeds\Common\Relay;

use SmashBalloon\TikTokFeeds\Common\Container;
use SmashBalloon\TikTokFeeds\Common\Services\SettingsManagerService;
use SmashBalloon\TikTokFeeds\Common\Relay\RemoteRequest;
use SmashBalloon\TikTokFeeds\Common\Database\SourcesTable;
use SmashBalloon\TikTokFeeds\Common\SourceErrors;
use SmashBalloon\TikTokFeeds\Common\Services\Upgrade\Routines\RegisterWebsiteRoutine;

class Relay
{
	/**
	 * The API auth token.
	 *
	 * @var string
	 */
	private $api_auth_token = false;

	/**
	 * The endpoints.
	 *
	 * @var array
	 */
	private $endpoints = [
		// POST.
		'auth/register'       => 'POST',
		'auth/license'        => 'POST',
		'auth/encrypt-tokens' => 'POST',
		'refresh/token'       => 'POST',
		'revoke/access'       => 'POST',
		'source/remove'       => 'POST',

		// GET.
		'health'              => 'GET',
		'user/info'           => 'GET',
		'list/videos'         => 'GET',
		'query/videos'        => 'GET',
	];

	/**
	 * The slow endpoints.
	 *
	 * @var array
	 */
	private $slow_endpoints = [
		'user/info',
		'list/videos',
		'auth/license',
	];

	/**
	 * The timeout.
	 *
	 * @var int
	 */
	private $timeout = 10;

	/**
	 * The error code the relay returned on the last failed token refresh.
	 *
	 * Lets call() tell "another request is refreshing right now" apart from
	 * "the token is dead".
	 *
	 * @var string
	 */
	private $last_refresh_error = '';

	/**
	 * Stored in last_refresh_error when a refresh got no usable answer from the
	 * relay: a timeout, a body that is not JSON, or JSON with no error code.
	 *
	 * @var string
	 */
	private const REFRESH_NO_ANSWER = 'refresh_no_answer';

	/**
	 * Constructor.
	 *
	 * @return void
	 */
	public function __construct()
	{
		$global_settings = Container::get_instance()->get(SettingsManagerService::class)->get_global_settings();

		if (isset($global_settings['api_site_access_token']) && $global_settings['api_site_access_token'] !== '') {
			$this->api_auth_token = $global_settings['api_site_access_token'];
		}
	}

	/**
	 * Calls the endpoint.
	 *
	 * @param string   $endpoint The endpoint.
	 * @param array    $args    The arguments.
	 * @param int|null $budget  Optional. Seconds the whole call may take, site registration included. Null keeps
	 *                          the endpoint's own timeout. The one-time token follow-up registers the site first,
	 *                          with ensure_registered(), and passes what is left of its 15 seconds (SMASH-2575).
	 *
	 * @return array|bool
	 */
	public function call($endpoint, $args = [], $budget = null)
	{
		if (! $this->is_valid_endpoint($endpoint)) {
			return false;
		}

		$started = microtime(true);
		$budget  = is_numeric($budget) && $budget > 0 ? (int) $budget : null;

		if ($this->requires_token($endpoint) && ! $this->api_auth_token) {
			$registered = $this->register_website($budget);
			if (! $registered && ! $this->api_auth_token) {
				return false;
			}
		}

		$method = $this->get_method($endpoint);
		if (null !== $budget) {
			// What is left of the budget, never less than one second. The instance's own timeout is left as it was.
			$timeout = max(1, (int) ceil($budget - (microtime(true) - $started)));
		} else {
			$this->timeout = $this->get_endpoint_timeout($endpoint);
			$timeout       = $this->timeout;
		}

		$remote_request = new RemoteRequest($endpoint, $args, $this->api_auth_token);
		$response       = $remote_request->$method($endpoint, $args, $timeout);
		$response 	 = json_decode($response, true);

		// If the response is an error, try to refresh the token and try again.
		if (isset($response['data']['error']) && $response['data']['error'] === 'access_token_invalid') {
			$refreshed_token = $this->refresh_token($args);

			if ($refreshed_token) {
				$args['access_token'] = $refreshed_token;

				if (null !== $budget) {
					// The first request and the refresh used part of the budget, so the retry gets what is left.
					$timeout = max(1, (int) ceil($budget - (microtime(true) - $started)));
				}

				$remote_request = new RemoteRequest($endpoint, $args, $this->api_auth_token);
				$response       = $remote_request->$method($endpoint, $args, $timeout);
				$response = json_decode($response, true);
			} elseif ($this->refresh_may_work_later()) {
				// The token is not known to be dead, so leave the source's reconnect
				// flag as it is.
				return [
					'success' => false,
					'data' => [
						'error'      => __(
							'The TikTok token could not be refreshed just now. Try again shortly.',
							'feeds-for-tiktok'
						),
						'directions' => '',
					]
				];
			}
		}

		$open_id = isset($args['open_id']) ? $args['open_id'] : '';

		if (isset($response['data']['error']) && isset($response['data']['message'])) {
			// Check both the error code and message: some reconnect errors (e.g.
			// access_token_invalid) arrive as the code, others as the message.
			if (
				$open_id !== ''
				&& (SourceErrors::is_reconnect_error($response['data']['error'])
					|| SourceErrors::is_reconnect_error($response['data']['message']))
			) {
				SourceErrors::flag($open_id, $response['data']['message']);
			}

			$error_message = sbtt_get_error_message_and_directions(
				$response['data']['message'],
				$response['data']['error']
			);

			return [
				'success' => false,
				'data' => [
					'error'      => isset($error_message['message']) ? $error_message['message'] : '',
					'directions' => isset($error_message['directions']) ? $error_message['directions'] : '',
				]
			];
		}

		// Successful call — the source's token works, so drop any reconnect flag.
		if ($open_id !== '' && $this->proves_token_works($endpoint, $response)) {
			SourceErrors::clear($open_id);
		}

		return $response;
	}

	/**
	 * Checks if the endpoint is valid.
	 *
	 * @param string $endpoint The endpoint.
	 *
	 * @return bool
	 */
	private function is_valid_endpoint($endpoint)
	{
		return array_key_exists($endpoint, $this->endpoints);
	}

	/**
	 * Checks if the endpoint requires a token.
	 *
	 * @param string $endpoint The endpoint.
	 *
	 * @return bool
	 */
	private function requires_token($endpoint)
	{
		return $endpoint !== 'auth/register' && $endpoint !== 'auth/encrypt-tokens' && $endpoint !== 'health';
	}

	/**
	 * Gets the method.
	 *
	 * @param string $endpoint The endpoint.
	 *
	 * @return string
	 */
	private function get_method($endpoint)
	{
		return $this->endpoints[ $endpoint ];
	}

	/**
	 * Gets the endpoint timeout.
	 *
	 * @param string $endpoint The endpoint.
	 *
	 * @return int
	 */
	private function get_endpoint_timeout($endpoint)
	{
		return in_array($endpoint, $this->slow_endpoints) ? 120 : $this->timeout;
	}

	/**
	 * Refreshes the token.
	 *
	 * @param array $source_args The source arguments.
	 *
	 * @return string|bool
	 */
	private function refresh_token($source_args)
	{
		$this->last_refresh_error = '';

		$open_id = isset($source_args['open_id']) ? $source_args['open_id'] : '';

		if (! $open_id || ! $this->api_auth_token) {
			return false;
		}

		$source_table = new SourcesTable();
		$source = $source_table->get_source($open_id);

		if (! $source || ! isset($source['refresh_token']) || ! $source['refresh_token']) {
			return false;
		}

		$args = [
			'open_id'       => $open_id,
			'website'       => RegisterWebsiteRoutine::site_url(),
			'refresh_token' => $source['refresh_token'],
		];

		$remote_request = new RemoteRequest('refresh/token', $args, $this->api_auth_token);
		$response       = $remote_request->post('refresh/token', $args);

		if (is_wp_error($response)) {
			$this->last_refresh_error = self::REFRESH_NO_ANSWER;
			return false;
		}

		$response = json_decode($response, true);

		if (isset($response['data']) && $response['data'] && isset($response['data']['access_token'])) {
			$this->update_source($source, $response['data']);

			// New tokens prove the grant works, even if the retry that follows times out.
			SourceErrors::clear($open_id);

			return $response['data']['access_token'];
		}

		// RemoteRequest turns a timeout into its error text, which is not JSON.
		$this->last_refresh_error = isset($response['data']['error']) && is_string($response['data']['error'])
			? $response['data']['error']
			: self::REFRESH_NO_ANSWER;

		return false;
	}

	/**
	 * Whether the last failed refresh may still work on a later try: another
	 * request holds the relay's refresh lock, the relay gave no usable answer, or
	 * TikTok's answer had neither a token nor an error (the relay's `unknown`).
	 * None of these proves the token is dead.
	 *
	 * @return bool
	 */
	private function refresh_may_work_later()
	{
		return in_array(
			$this->last_refresh_error,
			[ 'refresh_in_progress', 'unknown', self::REFRESH_NO_ANSWER ],
			true
		);
	}

	/**
	 * Whether a response with no error proves the source's token works. A timeout
	 * or a body that is not JSON proves nothing, and a refresh proves it only by
	 * returning a new access token.
	 *
	 * @param string     $endpoint The endpoint.
	 * @param array|null $response The decoded response.
	 *
	 * @return bool
	 */
	private function proves_token_works($endpoint, $response)
	{
		if (! is_array($response)) {
			return false;
		}

		if ($endpoint === 'refresh/token') {
			return ! empty($response['data']['access_token']);
		}

		return true;
	}

	/**
	 * Updates the source.
	 *
	 * @param array $source The source.
	 * @param array $data   The data.
	 *
	 * @return void
	 */
	private function update_source($source, $data)
	{
		$source['access_token']    = isset($data['access_token']) ? sanitize_text_field(wp_unslash($data['access_token'])) : '';
		$source['refresh_token']   = isset($data['refresh_token']) ? sanitize_text_field(wp_unslash($data['refresh_token'])) : '';
		$source['expires']         = isset($data['expires_in']) ? gmdate('Y-m-d H:i:s', time() + $data['expires_in']) : '';
		$source['refresh_expires'] = isset($data['refresh_expires_in']) ? gmdate('Y-m-d H:i:s', time() + $data['refresh_expires_in']) : '';
		$source['open_id']         = isset($data['open_id']) ? sanitize_text_field(wp_unslash($data['open_id'])) : '';
		$source['scope']           = isset($data['scope']) ? sanitize_text_field(wp_unslash($data['scope'])) : '';

		// Update or insert the source.
		$source_table = new SourcesTable();
		$source_table->update_or_insert($source);
	}

	/**
	 * Makes sure this client holds a relay site token, and registers the site when it holds none.
	 *
	 * This is what call() does before an endpoint that needs a token. A caller that must act between the registration
	 * and its own call registers through this first. The one-time token follow-up reads the stored licence again there,
	 * because the registration can take most of its budget (SMASH-2575).
	 *
	 * @param int|null $timeout Optional. Seconds the registration request may take. Null keeps the default.
	 *
	 * @return bool True when the client holds a token, from before or from this registration.
	 */
	public function ensure_registered($timeout = null)
	{
		if ($this->api_auth_token) {
			return true;
		}

		return $this->register_website($timeout);
	}

	/**
	 * Registers the website.
	 *
	 * @param int|null $timeout Optional. Seconds the registration request may take. Null keeps the default.
	 *
	 * @return bool
	 */
	private function register_website($timeout = null)
	{
		$global_settings       = get_option('sbtt_global_settings', []);

		$args = [
			'url'         => RegisterWebsiteRoutine::site_url(),
			'license_key' => isset($global_settings['license_key']) && ! empty($global_settings['license_key']) ? trim($global_settings['license_key']) : '',
		];

		$remote_request = new RemoteRequest('auth/register', $args);
		$response       = null === $timeout
			? $remote_request->post('auth/register', $args)
			: $remote_request->post('auth/register', $args, $timeout);

		if (is_wp_error($response)) {
			return false;
		}

		$token = RegisterWebsiteRoutine::save_response(json_decode($response, true));
		if ($token === '') {
			return false;
		}

		$this->api_auth_token = $token;
		return true;
	}
}
