# LicenseActivation package

Activates a Pro plugin's licence from the one-time token in its downloaded zip (SMASH-2986). One reader for every sb-common Pro plugin, so that the L3 code is written, tested and reviewed once. The design is `technical-design-otp-licence-activation.md` and the decision is AgDR-0001 in the ops repo, under `projects/sb-common/docs/`. The store side is AgDR-0004 in awesomemotive/smashballoon-site (PR 225).

PHP 7.4 floor: no attribute, enum, readonly, `match`, union type, named argument or nullsafe operator.

## What it does

The store adds `otp.php` to the plugin root of a zip downloaded from the customer's account: the exact line `<?php exit; ?>`, one LF, then the token. The package:

- reads it as text (never includes it), at most 257 bytes, and deletes it **before** it sends anything. A file that fails a check is deleted unsent;
- sends nothing when a licence is already active, and on Multisite only for a network activation or a super admin;
- on a plugin update and on an admin page load, deletes `otp.php` and any `otp.txt` without sending them;
- exchanges the token over HTTPS (10 s, no redirect, TLS verified) and stores the key, the status and the allow-listed licence data where the plugin's own manual activation stores them;
- records a rejection as an error code only, which the shared licence card shows. Manual activation keeps working.

## Files

| File | What it is |
|---|---|
| `load.php` | Requires the classes with no Composer, each only when no copy of that class exists |
| `TokenActivation.php` | The engine, one instance per plugin |
| `TokenActivationConfig.php` | Validated, read-only config |
| `Token.php` | The raw token in an object |
| `LicenseData.php` | `allow_list()`, the licence fields a token may store |
| `TokenErrors.php` | State to card line. Used by the shared card and by sb-framework. |
| `tests/` | The self-check harness (export-ignored) |

## Adapter

Each Pro main file requires `load.php` by path, **above** its Free/Pro guard and above any first-wins file constant or autoloader, and calls `register()` with Pro's own `__FILE__` (never a `*_PLUGIN_FILE` constant). Name the class fully qualified, with a leading backslash: Social Wall's build rewrites only that form.

```php
$loader = __DIR__ . '/vendor/smashballoon/framework/Packages/LicenseActivation/load.php';
if ( is_readable( $loader ) ) {
	require_once $loader;
	\Smashballoon\Framework\Packages\LicenseActivation\TokenActivation::register( array(
		'plugin_file' => __FILE__,
		'prefix'      => 'sbtt',
		'store_url'   => SBTT_STORE_URL,
		'item_name'   => $sbtt_download_name,
		'storage'     => array(
			'key'    => array( 'option' => 'sbtt_global_settings', 'key' => 'license_key' ),
			'status' => array( 'option' => 'sbtt_global_settings', 'key' => 'license_status' ),
			'data'   => array( 'option' => 'sbtt_global_settings', 'key' => 'license_info' ),
		),
	) );
}
```

`register()` never throws. An invalid config calls `_doing_it_wrong()` and returns null. A second call with one prefix adds no hooks and returns the first instance.

| Key | Required | Meaning |
|---|---|---|
| `plugin_file` | yes | Pro's `__FILE__` |
| `prefix` | yes | Lower case letters, digits, `_`. Names `{prefix}_license_otp`, `{prefix}_license_otp_lock`, the filter `{prefix}_license_otp_url`, the constant `{PREFIX}_LICENSE_OTP_URL`, and the hooks below. |
| `store_url` | yes | HTTPS store root. Nothing is sent to a non-HTTPS URL. |
| `item_name` | yes, may be empty | The tier's EDD name (use the local download-name variable, not a constant that can hold the Free name). Empty: the hooks register, the file is deleted unsent, and `not_activated` is recorded. |
| `storage.key`, `storage.data` | yes | Field spec: `array( 'option' => name )` or `array( 'option' => name, 'key' => member )` for a settings array |
| `storage.status` | no | Field spec with optional `valid_value` (default `valid`). Omitted: the status is `license` inside the data. |
| `storage.data_shape` | no | `array` (default) or `object` (YouTube) |
| field spec `autoload` | no | Only when the package creates a missing option. An existing option keeps its flag. |
| `data_fields` | no | Extra scalar fields for `LicenseData::allow_list()` |
| `extra_options` | no | Option => scalar, written on success as the manual path writes them |
| `stamp` | no | Option set to `time()` on success, so the shared 90-day recheck waits |
| `key_filter` | no | Filter applied when the package reads the stored key |
| `on_key` | no | The relay follow-up (below) |

An adapter also: commits the marker file, excludes `otp.php`/`otp.txt` in every build filter, ignores them in `.gitignore`, and deletes `{prefix}_license_otp` and `{prefix}_license_otp_lock` in its uninstall routine.

## Public API (additive only)

`TokenActivation::register()`, `for_prefix()`, `VERSION` (1), `MARKER_FILE`, and the instance methods `get_error()` and `clear_error()`. `LicenseData::allow_list()`, `LicenseData::without_private()`, `TokenErrors::from_state()`, `relay_state()`, `text()`, `relay_text()`. A caller that needs a newer member checks `TokenActivation::VERSION` or `method_exists()` first: a newer caller can meet an older class of the same name.

### Licence data allow-list

`LicenseData::allow_list( array $answer, array $extra_fields = [] )` is public and pure. It returns an **empty array** unless the answer has `success === true` and `license === 'valid'`, so it never makes an invalid, expired, disabled or revoked answer look valid. Otherwise it keeps `success`, `license`, `item_id`, `price_id`, `site_count`, `max_sites`, `license_limit` (whole numbers), `item_name`, `expires` (`lifetime` or a real date), and each scalar `$extra_fields` name. It never keeps `license_key`, `key`, `error`, `errorMsg`, `customer_name`, `customer_email` or `payment_id`, even when named. `LicenseData::without_private( array $answer )` is the pure companion for answers that are not valid: it removes the six private fields (`customer_name`, `customer_email`, `payment_id`, `license_key`, `key`, `errorMsg`) and keeps everything else, `license`, `error` and `expires` included. Every write the package makes of a licence answer, and every relay follow-up that stores the relay's copy, passes through it.

The package controls only its own writes. Manual activation, each plugin's own licence checks and a plugin's own relay calls (Twitter's feed and cron paths) can still store a full answer.

### Relay follow-up (`on_key`)

For plugins that also register the key with their relay (Twitter, TikTok, Reviews). Signature `on_key( string $key, array $data, int $timeout ): bool`. It runs later, never in the activation request: on `shutdown` of an admin page load by a user with `manage_options` (not AJAX, cron, REST, WP-CLI or `admin-post.php`), under a lock, within the 15 s `$timeout` it must pass to its relay call. The callback:

- applies its relay's own success test (check each key with `isset()`; a failure can be a flat shape or `false`), and writes nothing unless that holds;
- writes licence data only through `LicenseData::allow_list()`, copies such as TikTok's statuses included, and never writes the status unless the relay answered `valid`. When the answer passes the relay's success test but `allow_list()` returns an empty array, it writes nothing and returns false: the package counts that as a failed try, with the same backoff and terminal state as any other failure;
- returns true only when the relay accepted the key. A thrown `Throwable` counts as false.

Six failed tries (5 min, 20 min, 80 min, 5 h, 21 h, with up to 20 % jitter, capped at 24 h) end in `relay: incomplete`. The card shows a line and a "Try again" button for `pending` after a failed try and for `incomplete`. After a network activation the state and the follow-up sit on the main site.

### Hooks (a contract between copies)

Every plugin bundles its own scoped copy of this package, and the copy that renders the shared card (the owner copy, highest `Takeover::VERSION`) is not always the plugin's own. Hook names are plain strings, so they are the contract:

| Hook | Kind | Arguments | Fired by / listened by |
|---|---|---|---|
| `sb_license_otp_retry_{prefix}` | action | none | Fired by `SettingsPage::ajax_license()` for the target `sb_settings_relay_retry`, after its nonce, the plugin's capability and `manage_options` checks. The plugin's `TokenActivation` instance listens, checks `manage_options` again, takes the lock and runs one try. The dispatcher checks `has_action()` first and answers a distinct message when nothing listens or the lock is held. Names never change without a deprecation shim. |
| `{prefix}_license_otp_activated` | action | none | Fired after a token stored a licence. An adapter listens to record the event a manual activation records (for example Facebook's `activation_completed`) under a token-specific name. |
| `{prefix}_license_otp_url` | filter | URL | Moves the exchange URL. HTTPS only. |

The lock row `{prefix}_license_otp_lock` (value: the time it was taken, abandoned after 60 s) is read by the dispatcher to say that a try is running.

## Reader marker

Each Pro zip that reads the token carries `<plugin-folder>/sb-license-token-reader.txt` (`TokenActivation::MARKER_FILE`), exactly `smashballoon-license-token-reader: 1` and one LF. The number is the contract version. It holds no secret and is not a dotfile (the bundler copies `*`). Free builds that share the tree exclude it. The store may refuse to mint a token into a zip without it. The marker exists only if the main file calls `register()`.

## Build gate (a release gate for every Pro release that bumps sb-common)

1. `php -l` under PHP 7.4 on every file in the built `vendor/smashballoon/framework/`.
2. Require the built `load.php` under PHP 7.4 with `ABSPATH` defined.
3. No attribute in any built file under `Packages/LicenseActivation/`: `token_get_all()` under PHP 8 finds no `T_ATTRIBUTE` (`tests/no-attribute.php`).
4. The built main file names the scoped `TokenActivation` class.

The package keeps `#[` out of its strings and comments, so a plain text search passes too.

## Residual exposure of the token

The package never stores, logs or prints the token, and no package frame that can throw takes it as an argument. It does send the token in the POST body, so it is not secret from everything in the process. After `Token::take()` the raw token is in the POST body handed to `wp_safe_remote_post()`, so these can see it:

- WordPress core's `http_request_args` and `pre_http_request` filters, the `http_api_debug` action, and the `requests-*` hooks of the bundled Requests library, and the HTTP frames of any stack trace thrown inside core;
- an `(array)` cast of a `Token`, `var_export()` of it, and Reflection on it. `var_dump()`, `print_r()`, `serialize()` and `json_encode()` of a `Token` show no token;
- a logging or debugging plugin that records those hooks.

The token is single-use, short-lived, and gone from disk before it is sent.

## Tests

```
php Packages/LicenseActivation/tests/check.php        # PHP 7.4, 8.2, 8.4
php Packages/LicenseActivation/tests/no-attribute.php # PHP 8 only
php Packages/Settings/tests/check.php                 # the card and dispatcher cases
```
