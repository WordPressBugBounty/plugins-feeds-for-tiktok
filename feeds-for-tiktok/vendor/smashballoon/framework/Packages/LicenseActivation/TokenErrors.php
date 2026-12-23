<?php

/**
 * What the licence card says about a token activation: pure functions from a recorded state to a line.
 *
 * @package LicenseActivation
 */
namespace TikTokFeeds\Vendor\Smashballoon\Framework\Packages\LicenseActivation;

if (!defined('ABSPATH')) {
    exit;
}
/**
 * The shared Settings page renders every plugin's card from one owner copy, and sb-framework reads the same
 * lines. The code set is a contract between copies: an unknown code gets the generic line. A copy of this
 * file is part of the shared page, so changing it bumps Takeover::VERSION (the CI step watches this file).
 */
final class TokenErrors
{
    /**
     * Relay states the card shows.
     */
    const RELAY_PENDING = 'pending';
    const RELAY_INCOMPLETE = 'incomplete';
    /**
     * A valid recorded error from any state array, Instagram Feed's included (it also holds `notices`).
     *
     * @param mixed $state The `{prefix}_license_otp` option value.
     * @return array Empty, or `error` (a code) plus the fields the lines read: site_count, max_sites, expires.
     */
    public static function from_state($state)
    {
        if (!is_array($state) || !isset($state['error']) || !is_array($state['error'])) {
            return array();
        }
        $recorded = $state['error'];
        if (!isset($recorded['error']) || !is_string($recorded['error']) || '' === $recorded['error']) {
            return array();
        }
        $error = array('error' => $recorded['error']);
        foreach (array('site_count', 'max_sites') as $field) {
            if (isset($recorded[$field]) && is_scalar($recorded[$field])) {
                $error[$field] = absint($recorded[$field]);
            }
        }
        if (isset($recorded['expires']) && is_string($recorded['expires'])) {
            $error['expires'] = $recorded['expires'];
        }
        return $error;
    }
    /**
     * The relay line the card shows, from the state option.
     *
     * @param mixed $state The `{prefix}_license_otp` option value.
     * @return string `pending`, `incomplete`, or '' for no line. `pending` is returned only after at least
     *                one failed try, so a try that is simply not due yet shows nothing.
     */
    public static function relay_state($state)
    {
        if (!is_array($state) || !isset($state['relay']) || !is_array($state['relay'])) {
            return '';
        }
        $relay = $state['relay'];
        $kind = isset($relay['state']) && is_string($relay['state']) ? $relay['state'] : '';
        if (self::RELAY_INCOMPLETE === $kind) {
            return self::RELAY_INCOMPLETE;
        }
        return self::RELAY_PENDING === $kind && isset($relay['tries']) && is_scalar($relay['tries']) && (int) $relay['tries'] >= 1 ? self::RELAY_PENDING : '';
    }
    /**
     * The card line for a recorded token failure.
     *
     * @param array $error A result of from_state().
     * @return string Plain text, escaped by the caller.
     */
    public static function text(array $error)
    {
        $code = isset($error['error']) && is_string($error['error']) ? $error['error'] : '';
        switch ($code) {
            case 'otp_invalid':
                return __('The activation code in the downloaded plugin was not recognized, so your license was not activated. Enter your license key below to activate it.', 'sb-common');
            case 'otp_used':
                return __('The activation code in the downloaded plugin was already used, so your license was not activated. Enter your license key below to activate it.', 'sb-common');
            case 'otp_expired':
                return __('The activation code in the downloaded plugin has expired, so your license was not activated. Enter your license key below to activate it.', 'sb-common');
            case 'connection':
                return __('Your license could not be activated automatically because smashballoon.com could not be reached. Enter your license key below to activate it.', 'sb-common');
            case 'license_expired':
                return __('Your license has expired, so it was not activated automatically. Renew it, then enter your license key below.', 'sb-common');
            case 'expired':
                $time = isset($error['expires']) && is_string($error['expires']) ? strtotime($error['expires']) : \false;
                if ($time) {
                    /* translators: %s: licence expiry date */
                    return sprintf(__('Your license expired on %s, so it was not activated automatically. Renew it, then enter your license key below.', 'sb-common'), date_i18n((string) get_option('date_format'), $time));
                }
                return __('Your license has expired, so it was not activated automatically. Renew it, then enter your license key below.', 'sb-common');
            case 'no_activations_left':
                if (isset($error['max_sites']) && (int) $error['max_sites'] > 0) {
                    /* translators: 1: sites the license is active on, 2: sites the plan allows */
                    return sprintf(__('Your license is active on its maximum number of sites (%1$d of %2$d), so it was not activated automatically. Upgrade it, or deactivate it on another site, then enter your license key below.', 'sb-common'), isset($error['site_count']) ? (int) $error['site_count'] : 0, (int) $error['max_sites']);
                }
                return __('Your license is active on its maximum number of sites, so it was not activated automatically. Upgrade it, or deactivate it on another site, then enter your license key below.', 'sb-common');
        }
        // not_activated, an unknown code, or a code a newer copy recorded.
        return __('Your license could not be activated automatically. Enter your license key below to activate it.', 'sb-common');
    }
    /**
     * The relay line: the key is stored and the license is active, but the plugin's own relay step is not done.
     *
     * @param string $state   `pending` or `incomplete`, a result of relay_state().
     * @param string $product Product name.
     * @return string Plain text, escaped by the caller. '' for any other state.
     */
    public static function relay_text($state, $product)
    {
        if (self::RELAY_PENDING === $state) {
            /* translators: %s: product name */
            return sprintf(__('Your %s license is active, but the plugin has not finished connecting it to its feed service. It will try again automatically.', 'sb-common'), $product);
        }
        if (self::RELAY_INCOMPLETE === $state) {
            /* translators: %s: product name */
            return sprintf(__('Your %s license is active, but the plugin could not connect it to its feed service. Click Try again.', 'sb-common'), $product);
        }
        return '';
    }
    /**
     * The answer to "Try again" when no plugin copy listens: an older plugin build that has no token reader.
     *
     * @return string Plain text.
     */
    public static function retry_unavailable_text()
    {
        return __('This plugin version cannot retry the connection from here. Update the plugin, then try again.', 'sb-common');
    }
    /**
     * The answer to "Try again" while another try holds the lock.
     *
     * @return string Plain text.
     */
    public static function retry_busy_text()
    {
        return __('The connection is already being retried. Wait a minute, then try again.', 'sb-common');
    }
}
