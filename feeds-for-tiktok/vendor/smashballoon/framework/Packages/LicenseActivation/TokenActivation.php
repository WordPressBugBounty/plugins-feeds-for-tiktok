<?php

/**
 * Activates a Pro plugin's licence from the one-time token in its downloaded zip.
 *
 * @package LicenseActivation
 */
namespace TikTokFeeds\Vendor\Smashballoon\Framework\Packages\LicenseActivation;

if (!defined('ABSPATH')) {
    exit;
}
/**
 * The store adds `otp.php` to the plugin root of a zip downloaded from the customer's smashballoon.com account:
 * the exact line `<?php exit; ?>`, one newline, then the token (AgDR-0004 Decision 4). The package reads it as text
 * and never includes it, deletes it before it sends anything, and exchanges the token for the licence key.
 *
 * The Pro main file requires load.php by path, above its Free/Pro guard, and calls register() with its own
 * `__FILE__`. The token is read inside the activation request, where Composer and the plugin's container may not
 * have loaded, and where Free may be the copy WordPress loaded. So this class uses WordPress core functions only
 * and loads no other plugin file.
 *
 * One instance per Pro plugin keeps that plugin's state. The only static is the registry of instances by prefix:
 * two plugins can share one class copy (same-prefix Free and Pro, unscoped development installs).
 *
 * The public API is additive only. A caller that needs a newer member checks VERSION or method_exists(), because a
 * newer caller can meet an older class of the same name.
 */
final class TokenActivation
{
    /**
     * Contract version. The shared card and sb-framework check it before they use a newer member.
     */
    const VERSION = 1;
    /**
     * Name of the file at the plugin root that tells the store this zip reads the token.
     */
    const MARKER_FILE = 'sb-license-token-reader.txt';
    /**
     * Token file the store adds to the plugin root, mode 0644.
     */
    const OTP_FILE = 'otp.php';
    /**
     * The first proposed token file. No release read or shipped it. A stray one is deleted unread and never sent,
     * because a web server serves it as plain text.
     */
    const LEGACY_OTP_FILE = 'otp.txt';
    /**
     * EDD action of the token exchange (smashballoon-site PR 225).
     */
    const EDD_ACTION = 'activate_license_otp';
    /**
     * Shape of a licence key the store returns before it is stored.
     */
    const LICENSE_KEY_PATTERN = '/^[A-Za-z0-9_-]{8,64}$/';
    /**
     * Seconds to wait for the store, so a slow store cannot hold plugin activation for long.
     */
    const TIMEOUT = 10;
    /**
     * Seconds one relay try may take. The callback passes it to its relay call.
     */
    const RELAY_BUDGET = 15;
    /**
     * Failed relay tries before the state becomes `incomplete`.
     */
    const RELAY_MAX_TRIES = 6;
    /**
     * First delay after a failed try, in seconds. Each later delay is four times longer, up to RELAY_MAX_DELAY.
     */
    const RELAY_BASE_DELAY = 300;
    /**
     * Longest delay between tries: 24 hours.
     */
    const RELAY_MAX_DELAY = 86400;
    /**
     * Seconds after which a relay lock row counts as abandoned.
     */
    const LOCK_SECONDS = 60;
    /**
     * Instances by prefix. The only static: see the class docblock.
     *
     * @var array
     */
    private static $registry = array();
    /**
     * This plugin's configuration.
     *
     * @var TokenActivationConfig
     */
    private $config;
    /**
     * Only register() builds an instance.
     *
     * @param TokenActivationConfig $config Validated configuration.
     */
    private function __construct(TokenActivationConfig $config)
    {
        $this->config = $config;
    }
    /**
     * Validate the config, build one instance, add its hooks and keep it by prefix. Never throws.
     *
     * @param array $config Plugin config: plugin_file, prefix, store_url, item_name, storage, and optionally
     *                      data_fields, extra_options, stamp, key_filter and on_key (see the package README).
     * @return TokenActivation|null The instance, or null when the config is invalid. A second call with the
     *                              same prefix adds no hooks and returns the first instance.
     */
    public static function register($config)
    {
        if (!is_array($config)) {
            self::doing_it_wrong('The config must be an array.');
            return null;
        }
        list($validated, $error) = TokenActivationConfig::validate($config);
        if (null === $validated) {
            self::doing_it_wrong($error);
            return null;
        }
        $prefix = $validated->prefix();
        if (isset(self::$registry[$prefix])) {
            self::doing_it_wrong(sprintf('The prefix "%s" is already registered.', $prefix));
            return self::$registry[$prefix];
        }
        $instance = new self($validated);
        self::$registry[$prefix] = $instance;
        $instance->add_hooks();
        return $instance;
    }
    /**
     * The instance registered for a prefix.
     *
     * @param string $prefix Plugin prefix.
     * @return TokenActivation|null
     */
    public static function for_prefix($prefix)
    {
        return is_string($prefix) && isset(self::$registry[$prefix]) ? self::$registry[$prefix] : null;
    }
    /**
     * Tell a developer that an adapter is wrong, without a fatal error.
     *
     * @param string $message What is wrong. Constant text and config names only.
     * @return void
     */
    private static function doing_it_wrong($message)
    {
        $fn = '_doing_it_wrong';
        // through a variable, see run_relay_try()
        if (function_exists($fn)) {
            _doing_it_wrong('TikTokFeeds\Vendor\Smashballoon\Framework\Packages\LicenseActivation\TokenActivation::register', esc_html($message), '1');
        }
    }
    /**
     * Hook the token check into activation, updates and admin loads, and watch the licence options.
     *
     * @return void
     */
    private function add_hooks()
    {
        register_activation_hook($this->config->plugin_file(), array($this, 'activate_from_token'));
        add_action('upgrader_process_complete', array($this, 'discard_after_upgrade'), 10, 2);
        add_action('admin_init', array($this, 'admin_init'));
        // Fired by the shared licence card's "Try again", after the dispatcher checked its nonce and capability.
        add_action('sb_license_otp_retry_' . $this->config->prefix(), array($this, 'retry_now'));
        foreach (array_keys($this->watched()) as $option) {
            add_action('add_option_' . $option, array($this, 'on_option_added'), 10, 2);
            add_action('update_option_' . $option, array($this, 'on_option_updated'), 10, 3);
            add_action('delete_option_' . $option, array($this, 'on_option_deleted'), 10, 1);
        }
    }
    /**
     * Activation hook: activate the licence from otp.php when the zip carries one.
     *
     * On a network activation the token is used once, for the main site. On Multisite only a super admin can
     * install a plugin, so the token in the zip belongs to the network: a per-site activation by a site admin
     * deletes otp.php unsent, and the licence can still be activated by hand (AgDR-0004 Decision 6 rule 1).
     *
     * @param bool $network_wide Whether the plugin is being network activated.
     * @return void
     */
    public function activate_from_token($network_wide = \false)
    {
        // A stray otp.txt is deleted unread. Only otp.php is ever sent.
        Token::delete($this->file_path(self::LEGACY_OTP_FILE));
        $path = $this->file_path(self::OTP_FILE);
        if (!Token::exists($path)) {
            return;
        }
        if (is_multisite() && !$network_wide && !is_super_admin()) {
            Token::delete($path);
            return;
        }
        $switched = \false;
        if ($network_wide && is_multisite() && get_current_blog_id() !== get_main_site_id()) {
            switch_to_blog(get_main_site_id());
            $switched = \true;
        }
        try {
            $this->activate_path($path);
        } finally {
            if ($switched) {
                restore_current_blog();
            }
        }
    }
    /**
     * Read otp.php and exchange its token, in the site whose options are current.
     *
     * @param string $path Path of otp.php.
     * @return void
     */
    private function activate_path($path)
    {
        if ('' === $this->config->item_name()) {
            // The store needs the tier's name, so an empty one would fail there anyway. Delete the file unread.
            Token::delete($path);
            if (!$this->is_active()) {
                $this->record_error(array('error' => 'not_activated'));
            }
            return;
        }
        list($token, $deleted) = Token::take($path);
        if (null === $token) {
            return;
        }
        if (!$deleted) {
            // The file is still on disk. Remember the token, so no later activation sends it again.
            $hash = $token->hash();
            $state = $this->get_state();
            if (isset($state['consumed']) && is_string($state['consumed']) && hash_equals($state['consumed'], $hash)) {
                return;
            }
            $state['consumed'] = $hash;
            $this->set_state($state);
        }
        $this->exchange($token);
    }
    /**
     * Delete otp.php (and a stray otp.txt) after this plugin is updated, without sending the token.
     *
     * An update never activates the plugin, so the token would stay on disk unused. This runs in the code of the
     * version being replaced.
     *
     * @param object $upgrader   WP_Upgrader instance.
     * @param array  $hook_extra Details of the upgrade.
     * @return void
     */
    public function discard_after_upgrade($upgrader, $hook_extra)
    {
        if (!is_array($hook_extra) || !isset($hook_extra['type']) || 'plugin' !== $hook_extra['type']) {
            return;
        }
        $plugins = array();
        if (isset($hook_extra['plugins']) && is_array($hook_extra['plugins'])) {
            $plugins = $hook_extra['plugins'];
        } elseif (isset($hook_extra['plugin'])) {
            $plugins = array($hook_extra['plugin']);
        } elseif (is_object($upgrader) && method_exists($upgrader, 'plugin_info')) {
            // An uploaded zip that replaced the installed copy names no plugin in $hook_extra.
            $plugins = array($upgrader->plugin_info());
        }
        if (in_array(plugin_basename($this->config->plugin_file()), $plugins, \true)) {
            $this->discard_files();
        }
    }
    /**
     * Admin load: delete a token that no activation read, and schedule a relay try that is due.
     *
     * @return void
     */
    public function admin_init()
    {
        // The activation hook consumes any token it reads, so a file still on disk arrived by an update the
        // upgrader hook did not see (FTP, or an update from a version without it).
        $this->discard_files();
        if (null === $this->config->on_key() || !$this->may_run_relay()) {
            return;
        }
        // The state option is autoloaded, so this check reads memory, not the database.
        $alloptions = wp_load_alloptions();
        if (!isset($alloptions[$this->state_option()])) {
            return;
        }
        $relay = $this->relay_of($this->get_state());
        if ('pending' === $relay['state'] && $relay['next'] <= time()) {
            // After the page's own shutdown work, so the page is not held back for the relay call.
            add_action('shutdown', array($this, 'run_relay_try'), \PHP_INT_MAX - 10);
        }
    }
    /**
     * The automatic relay try, on `shutdown` of a qualifying admin page load.
     *
     * The page is sent first where the server allows it. On other server APIs (mod_php) the admin page waits for the
     * try, up to the budget. Output after a finish call never reaches the browser, so the try prints nothing: its
     * result goes only to the state option.
     *
     * @return void
     */
    public function run_relay_try()
    {
        ignore_user_abort(\true);
        // Names go through variables: php-scoper prefixes a function_exists() literal, so the check is always false in a built copy.
        $fastcgi = 'fastcgi_finish_request';
        $litespeed = 'litespeed_finish_request';
        if (function_exists($fastcgi)) {
            fastcgi_finish_request();
        } elseif (function_exists($litespeed)) {
            litespeed_finish_request();
        }
        $this->try_relay(\false);
    }
    /**
     * One relay try on demand, from the card's "Try again". The shared page's dispatcher has checked its nonce and
     * the plugin's capability. This checks `manage_options` again, because anyone can fire the hook.
     *
     * On success the try removes `relay`. On failure the state stays as it was and no new backoff series starts.
     *
     * @return void
     */
    public function retry_now()
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $this->try_relay(\true);
    }
    /**
     * The recorded failure of the last token exchange.
     *
     * @return array Empty, or `error` (a code) plus the fields the card lines read.
     */
    public function get_error()
    {
        return TokenErrors::from_state($this->get_state());
    }
    /**
     * Forget the recorded failure and the relay state. `consumed` stays: the token it names must never be sent again.
     *
     * @return void
     */
    public function clear_error()
    {
        $state = $this->get_state();
        if (isset($state['error']) || isset($state['relay'])) {
            unset($state['error'], $state['relay']);
            $this->set_state($state);
        }
    }
    /**
     * Option listener: a watched option was added.
     *
     * @param string $option Option name.
     * @param mixed  $value  New value.
     * @return void
     */
    public function on_option_added($option, $value)
    {
        $this->storage_changed($option, null, $value);
    }
    /**
     * Option listener: a watched option changed.
     *
     * @param mixed  $old_value Old value.
     * @param mixed  $value     New value.
     * @param string $option    Option name.
     * @return void
     */
    public function on_option_updated($old_value, $value, $option)
    {
        $this->storage_changed($option, $old_value, $value);
    }
    /**
     * Option listener: a watched option was deleted. The key or the status is gone with it.
     *
     * @param string $option Option name.
     * @return void
     */
    public function on_option_deleted($option)
    {
        if (isset($this->watched()[$option])) {
            $this->clear_error();
        }
    }
    /**
     * Remove the recorded error and relay state when another writer changed the key or the status.
     *
     * A same-value write fires no hook (WordPress returns early), and a settings save that leaves both members
     * unchanged compares equal here, so neither clears anything.
     *
     * @param string $option Option name.
     * @param mixed  $old    Old value, or null for a new option.
     * @param mixed  $new    New value.
     * @return void
     */
    private function storage_changed($option, $old, $new)
    {
        $watched = $this->watched();
        if (!isset($watched[$option])) {
            return;
        }
        foreach ($watched[$option] as $watch) {
            if ($this->member($old, $watch) !== $this->member($new, $watch)) {
                $this->clear_error();
                return;
            }
        }
    }
    /**
     * The options that hold the key and the status, and what to compare in each.
     *
     * A spec with no status field watches the `license` member of the data instead.
     *
     * @return array Option name => list of watches: array( 'key' => member or null, 'license' => bool ).
     */
    private function watched()
    {
        $watched = array();
        $specs = array(array($this->config->key_spec(), \false), array($this->config->status_spec() ? $this->config->status_spec() : $this->config->data_spec(), null === $this->config->status_spec()));
        foreach ($specs as $entry) {
            list($spec, $license) = $entry;
            $watched[$spec['option']][] = array('key' => isset($spec['key']) ? $spec['key'] : null, 'license' => $license);
        }
        return $watched;
    }
    /**
     * The part of an option value that a watch compares.
     *
     * @param mixed $value Option value.
     * @param array $watch One entry of watched().
     * @return string
     */
    private function member($value, array $watch)
    {
        if (null !== $watch['key']) {
            $value = is_array($value) && isset($value[$watch['key']]) ? $value[$watch['key']] : null;
        }
        if ($watch['license']) {
            $value = is_object($value) ? (array) $value : $value;
            $value = is_array($value) && isset($value['license']) ? $value['license'] : null;
        }
        return is_scalar($value) ? (string) $value : '';
    }
    /**
     * Exchange the token for a licence, unless a licence is already active. The file is gone before this runs.
     *
     * @param Token $token The one-time token. An object, so no frame prints it.
     * @return bool Whether a licence was activated.
     */
    private function exchange(Token $token)
    {
        if ($this->is_active()) {
            return \false;
        }
        $response = $this->request($token);
        if (null === $response) {
            $this->record_error(array('error' => 'connection'));
            return \false;
        }
        $license_key = isset($response['license_key']) && is_string($response['license_key']) ? trim($response['license_key']) : '';
        // The key is stored on its own, never inside the licence data, as a manual activation does.
        unset($response['license_key']);
        if (isset($response['success']) && \true === $response['success'] && isset($response['license']) && 'valid' === $response['license'] && preg_match(self::LICENSE_KEY_PATTERN, $license_key)) {
            $this->store_license($license_key, $response);
            return \true;
        }
        $this->record_error($response);
        return \false;
    }
    /**
     * Send the token and the site's address to the store. The token travels in the POST body, so it stays out of URLs
     * and server access logs. WordPress core's HTTP frames still hold the request arguments.
     *
     * @param Token $token The one-time token.
     * @return array|null The decoded answer, or null when the store could not be reached.
     */
    private function request(Token $token)
    {
        $url = $this->endpoint();
        if ('' === $url) {
            return null;
        }
        $response = wp_safe_remote_post($url, array(
            'timeout' => self::TIMEOUT,
            // A redirect must not carry the token to another address.
            'redirection' => 0,
            'sslverify' => \true,
            'body' => array('edd_action' => self::EDD_ACTION, 'otp' => $token->reveal(), 'item_name' => $this->config->item_name(), 'url' => home_url()),
        ));
        if (is_wp_error($response)) {
            return null;
        }
        $data = json_decode(wp_remote_retrieve_body($response), \true);
        return is_array($data) ? $data : null;
    }
    /**
     * URL of the token exchange: the `{PREFIX}_LICENSE_OTP_URL` constant, else the store URL, through the
     * `{prefix}_license_otp_url` filter. HTTPS only.
     *
     * @return string The URL, or '' when it is not HTTPS.
     */
    private function endpoint()
    {
        $constant = strtoupper($this->config->prefix()) . '_LICENSE_OTP_URL';
        $url = defined($constant) ? constant($constant) : $this->config->store_url();
        $url = apply_filters($this->config->prefix() . '_license_otp_url', $url);
        return is_string($url) && 0 === strpos($url, 'https://') ? $url : '';
    }
    /**
     * Store an activated licence, in the order the design fixes: data, key, status, extra options, stamp, state.
     *
     * For a settings array the data, key and status are one read-modify-write of that option. The listeners clear a
     * recorded error when the key or the status changes, so the state write comes last: this write is not undone by them.
     *
     * @param string $license_key Licence key.
     * @param array  $response    The store's answer.
     * @return void
     */
    private function store_license($license_key, array $response)
    {
        $data = LicenseData::allow_list($response, $this->config->data_fields());
        if ('object' === $this->config->data_shape()) {
            $data = (object) $data;
        }
        $writes = array();
        $writes[] = array($this->config->data_spec(), $data);
        $writes[] = array($this->config->key_spec(), $license_key);
        if (null !== $this->config->status_spec()) {
            $status = $this->config->status_spec();
            $writes[] = array($status, $status['valid_value']);
        }
        $this->write_specs($writes);
        foreach ($this->config->extra_options() as $option => $value) {
            update_option($option, $value);
        }
        if ('' !== $this->config->stamp()) {
            update_option($this->config->stamp(), time());
        }
        $state = $this->get_state();
        unset($state['error'], $state['relay']);
        if (null !== $this->config->on_key()) {
            $state['relay'] = array('state' => 'pending', 'tries' => 0, 'next' => time());
        }
        $this->set_state($state);
        $this->announce();
    }
    /**
     * Tell the plugin that a token stored a licence, so its adapter can record the event a manual activation records.
     * The action is `{prefix}_license_otp_activated`, with no arguments. A listener that throws must not undo the licence.
     *
     * @return void
     */
    private function announce()
    {
        try {
            do_action($this->config->prefix() . '_license_otp_activated');
        } catch (\Throwable $e) {
            // phpcs:ignore Generic.CodeAnalysis.EmptyStatement -- a listener's failure is not the licence's.
            return;
        }
    }
    /**
     * Write values into field specs. A settings array is read once, changed in every member, and written once.
     *
     * @param array $writes List of array( field spec, value ), in write order.
     * @return void
     */
    private function write_specs(array $writes)
    {
        $options = array();
        foreach ($writes as $write) {
            list($spec, $value) = $write;
            $option = $spec['option'];
            if (!isset($options[$option])) {
                $options[$option] = array('members' => array(), 'whole' => null, 'keyed' => isset($spec['key']), 'autoload' => isset($spec['autoload']) ? $spec['autoload'] : null);
            }
            if (isset($spec['key'])) {
                $options[$option]['members'][$spec['key']] = $value;
            } else {
                $options[$option]['whole'] = $value;
            }
        }
        foreach ($options as $option => $plan) {
            $current = get_option($option, null);
            if ($plan['keyed']) {
                $value = is_array($current) ? $current : array();
                foreach ($plan['members'] as $member => $member_value) {
                    $value[$member] = $member_value;
                }
            } else {
                $value = $plan['whole'];
            }
            if (null === $current && null !== $plan['autoload']) {
                // A missing option is created with the plugin's own autoload choice. An existing one keeps its flag.
                add_option($option, $value, '', $plan['autoload']);
            } else {
                update_option($option, $value);
            }
        }
    }
    /**
     * Record why a token exchange failed. Only an error code and the non-secret fields the card lines read are kept,
     * never the token or a licence key.
     *
     * @param array $response The store's answer, or an internal error.
     * @return void
     */
    private function record_error(array $response)
    {
        $error = isset($response['error']) && is_string($response['error']) ? $response['error'] : '';
        $license = isset($response['license']) && is_string($response['license']) ? $response['license'] : '';
        if (in_array($error, array('connection', 'otp_used', 'otp_expired'), \true)) {
            $record = array('error' => $error);
        } elseif (in_array($error, array('otp_invalid', 'missing'), \true)) {
            $record = array('error' => 'otp_invalid');
        } elseif ('no_activations_left' === $error) {
            $max_sites = isset($response['license_limit']) && is_scalar($response['license_limit']) ? $response['license_limit'] : 0;
            if (isset($response['max_sites']) && is_scalar($response['max_sites'])) {
                $max_sites = $response['max_sites'];
            }
            $record = array('error' => 'no_activations_left', 'site_count' => isset($response['site_count']) && is_scalar($response['site_count']) ? absint($response['site_count']) : 0, 'max_sites' => absint($max_sites));
        } elseif ('expired' === $error || 'expired' === $license) {
            $expires = isset($response['expires']) && is_string($response['expires']) ? strtotime($response['expires']) : \false;
            // Without a real date ('lifetime', none) the dated line cannot be built.
            $record = array('error' => 'license_expired');
            if ($expires) {
                $record = array('error' => 'expired', 'expires' => gmdate('Y-m-d H:i:s', $expires));
            }
        } else {
            // Any other answer, including otp_rate_limited (HTTP 429) and missing_url, keeps the generic line.
            $record = array('error' => 'not_activated');
        }
        $state = $this->get_state();
        $state['error'] = $record;
        $this->set_state($state);
    }
    /**
     * Whether a licence is already active: a stored key, read through the key filter, and the status at its valid value.
     * With no status field the status is `license` inside the data.
     *
     * @return bool
     */
    private function is_active()
    {
        if ('' === $this->stored_key()) {
            return \false;
        }
        $status_spec = $this->config->status_spec();
        if (null !== $status_spec) {
            return $status_spec['valid_value'] === $this->read_spec($status_spec);
        }
        $data = $this->read_spec($this->config->data_spec(), \true);
        $data = is_object($data) ? (array) $data : $data;
        return is_array($data) && isset($data['license']) && 'valid' === $data['license'];
    }
    /**
     * The stored licence key, as the plugin reads it.
     *
     * @return string
     */
    private function stored_key()
    {
        $key = $this->read_spec($this->config->key_spec(), \true);
        if ('' !== $this->config->key_filter()) {
            $key = apply_filters($this->config->key_filter(), $key);
        }
        return is_scalar($key) ? trim((string) $key) : '';
    }
    /**
     * Read a field spec.
     *
     * @param array $spec Field spec.
     * @param bool  $as_is Keep a non-string value (the data).
     * @return mixed The value, or '' when it is missing or not a string and $raw is false.
     */
    private function read_spec(array $spec, $as_is = \false)
    {
        $value = get_option($spec['option'], null);
        if (isset($spec['key'])) {
            $value = is_array($value) && isset($value[$spec['key']]) ? $value[$spec['key']] : null;
        }
        if ($as_is) {
            return $value;
        }
        return is_string($value) ? $value : '';
    }
    /**
     * The stored licence data, as an array.
     *
     * @return array
     */
    private function stored_data()
    {
        $data = $this->read_spec($this->config->data_spec(), \true);
        $data = is_object($data) ? (array) $data : $data;
        return is_array($data) ? $data : array();
    }
    /**
     * Whether a relay try may run in this request: an admin page load by a user who can manage options.
     * Never AJAX, cron, REST, WP-CLI or admin-post.php.
     *
     * @return bool
     */
    private function may_run_relay()
    {
        $doing_cron = 'wp_doing_cron';
        // through a variable, see run_relay_try()
        if (!is_admin()) {
            return \false;
        }
        $ajax = function_exists('wp_doing_ajax') ? wp_doing_ajax() : defined('DOING_AJAX') && \DOING_AJAX;
        $cron = function_exists($doing_cron) ? wp_doing_cron() : defined('DOING_CRON') && \DOING_CRON;
        $rest = defined('REST_REQUEST') && \REST_REQUEST;
        $cli = defined('WP_CLI') && WP_CLI;
        $post = isset($GLOBALS['pagenow']) && 'admin-post.php' === $GLOBALS['pagenow'];
        return !$ajax && !$cron && !$rest && !$cli && !$post && current_user_can('manage_options');
    }
    /**
     * One relay try under the lock.
     *
     * @param bool $manual Whether the user asked for it ("Try again"), so it runs even when it is not due.
     * @return string `done`, `failed`, `locked` or `none`.
     */
    private function try_relay($manual)
    {
        if (null === $this->config->on_key()) {
            return 'none';
        }
        if (!$this->take_lock()) {
            return 'locked';
        }
        try {
            return $this->relay_locked($manual);
        } finally {
            $this->release_lock();
        }
    }
    /**
     * The body of a relay try. The caller holds the lock.
     *
     * @param bool $manual Whether the user asked for it.
     * @return string `done`, `failed` or `none`.
     */
    private function relay_locked($manual)
    {
        // Another request may have finished the try since this one started. The option cache can date from the
        // start of this request, so the state is read from the database.
        $relay = $this->relay_of($this->read_state_fresh());
        if ('' === $relay['state']) {
            return 'none';
        }
        if (!$manual && ('pending' !== $relay['state'] || $relay['next'] > time())) {
            return 'none';
        }
        $key = $this->stored_key();
        if ('' === $key) {
            // Nothing to register: the key is gone, and so is the reason for a relay line.
            $this->clear_error();
            return 'none';
        }
        $done = $this->call_on_key($key, $this->stored_data());
        // A writer may have removed `relay` while the callback ran. That outcome stands.
        $state = $this->read_state_fresh();
        $relay = $this->relay_of($state);
        if ('' === $relay['state']) {
            return $done ? 'done' : 'failed';
        }
        if ($done) {
            unset($state['relay']);
            $this->set_state($state);
            return 'done';
        }
        if ($manual) {
            return 'failed';
        }
        $tries = $relay['tries'] + 1;
        if ($tries >= self::RELAY_MAX_TRIES) {
            $state['relay'] = array('state' => 'incomplete', 'tries' => $tries, 'next' => 0);
        } else {
            $state['relay'] = array('state' => 'pending', 'tries' => $tries, 'next' => time() + $this->backoff($tries));
        }
        $this->set_state($state);
        return 'failed';
    }
    /**
     * Run the plugin's relay callback. An exception counts as a failure.
     *
     * @param string $key  Licence key.
     * @param array  $data Stored licence data.
     * @return bool True only when the relay accepted the key.
     */
    private function call_on_key($key, array $data)
    {
        $callback = $this->config->on_key();
        if (!is_callable($callback)) {
            return \false;
        }
        try {
            return \true === call_user_func($callback, $key, $data, self::RELAY_BUDGET);
        } catch (\Throwable $e) {
            return \false;
        }
    }
    /**
     * Seconds to wait after a failed try: 5 minutes, then four times longer each time, with up to 20 percent
     * random jitter, and no more than 24 hours.
     *
     * @param int $tries Failed tries so far, at least 1.
     * @return int
     */
    private function backoff($tries)
    {
        $base = self::RELAY_BASE_DELAY * pow(4, max(0, $tries - 1));
        return (int) min(self::RELAY_MAX_DELAY, $base * (1 + mt_rand(0, 20) / 100));
    }
    /**
     * The relay member of a state array, with safe types.
     *
     * @param mixed $state State option value.
     * @return array `state` (pending, incomplete or ''), `tries` and `next`.
     */
    private function relay_of($state)
    {
        $relay = is_array($state) && isset($state['relay']) && is_array($state['relay']) ? $state['relay'] : array();
        $kind = isset($relay['state']) && in_array($relay['state'], array('pending', 'incomplete'), \true) ? $relay['state'] : '';
        return array('state' => $kind, 'tries' => isset($relay['tries']) && is_scalar($relay['tries']) ? absint($relay['tries']) : 0, 'next' => isset($relay['next']) && is_scalar($relay['next']) ? absint($relay['next']) : 0);
    }
    /**
     * Take the relay lock: an options row added with INSERT IGNORE, as WP_Upgrader::create_lock() does. add_option()
     * reads before it writes, so it is not a lock. A row older than LOCK_SECONDS is abandoned and taken over by one
     * conditional UPDATE, so two requests cannot both win it.
     *
     * @return bool Whether this request now holds the lock.
     */
    private function take_lock()
    {
        global $wpdb;
        if (!is_object($wpdb)) {
            return \false;
        }
        $name = $this->lock_option();
        $now = time();
        // phpcs:disable WordPress.DB.DirectDatabaseQuery -- a lock cannot go through the options API.
        $added = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO `{$wpdb->options}` ( `option_name`, `option_value`, `autoload` ) VALUES ( %s, %s, 'no' )", $name, (string) $now));
        if ($added) {
            wp_cache_delete($name, 'options');
            return \true;
        }
        $held = (int) $wpdb->get_var($wpdb->prepare("SELECT `option_value` FROM `{$wpdb->options}` WHERE `option_name` = %s LIMIT 1", $name));
        if ($held > $now - self::LOCK_SECONDS) {
            return \false;
        }
        $took = $wpdb->query($wpdb->prepare("UPDATE `{$wpdb->options}` SET `option_value` = %s WHERE `option_name` = %s AND `option_value` = %s", (string) $now, $name, (string) $held));
        // phpcs:enable
        wp_cache_delete($name, 'options');
        return (bool) $took;
    }
    /**
     * Release the relay lock.
     *
     * @return void
     */
    private function release_lock()
    {
        global $wpdb;
        if (is_object($wpdb)) {
            $wpdb->delete($wpdb->options, array('option_name' => $this->lock_option()));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- see take_lock().
            wp_cache_delete($this->lock_option(), 'options');
        }
    }
    /**
     * The state option as the database holds it, and the option cache brought in line with it, so that update_option()
     * compares with the stored value and not with a copy from the start of the request.
     *
     * @return array
     */
    private function read_state_fresh()
    {
        global $wpdb;
        wp_cache_delete($this->state_option(), 'options');
        wp_cache_delete('alloptions', 'options');
        if (!is_object($wpdb)) {
            return $this->get_state();
        }
        $raw = $wpdb->get_var($wpdb->prepare("SELECT `option_value` FROM `{$wpdb->options}` WHERE `option_name` = %s LIMIT 1", $this->state_option()));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the point is to skip the cache.
        $state = null === $raw ? array() : maybe_unserialize($raw);
        return is_array($state) ? $state : array();
    }
    /**
     * Delete otp.php and a stray otp.txt without reading either.
     *
     * @return void
     */
    private function discard_files()
    {
        Token::delete($this->file_path(self::OTP_FILE));
        Token::delete($this->file_path(self::LEGACY_OTP_FILE));
    }
    /**
     * Path of a token file in the plugin root.
     *
     * @param string $file File name: OTP_FILE or LEGACY_OTP_FILE.
     * @return string
     */
    private function file_path($file)
    {
        return trailingslashit(dirname($this->config->plugin_file())) . $file;
    }
    /**
     * Name of the state option.
     *
     * @return string
     */
    private function state_option()
    {
        return $this->config->prefix() . '_license_otp';
    }
    /**
     * Name of the relay lock row.
     *
     * @return string
     */
    private function lock_option()
    {
        return $this->config->prefix() . '_license_otp_lock';
    }
    /**
     * Read the token state.
     *
     * @return array
     */
    private function get_state()
    {
        $state = get_option($this->state_option(), array());
        return is_array($state) ? $state : array();
    }
    /**
     * Save the token state, or delete it when nothing is left in it.
     *
     * @param array $state Token state.
     * @return void
     */
    private function set_state(array $state)
    {
        if (empty($state)) {
            delete_option($this->state_option());
            return;
        }
        // Autoloaded, so the admin_init() check costs no query on sites without the option.
        update_option($this->state_option(), $state, \true);
    }
}
