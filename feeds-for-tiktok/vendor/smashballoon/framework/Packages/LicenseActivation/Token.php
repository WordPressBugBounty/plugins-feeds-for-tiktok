<?php

/**
 * The raw one-time token, held in an object so that no package frame takes it as a string argument.
 *
 * @package LicenseActivation
 */
namespace TikTokFeeds\Vendor\Smashballoon\Framework\Packages\LicenseActivation;

if (!defined('ABSPATH')) {
    exit;
}
/**
 * Why an object and not an attribute: php-scoper reprints every scoped file, and an attribute on a parameter
 * can turn into a parse error on PHP 7.4 after the reprint. A stack trace prints an object as its class name,
 * so the package never stores, logs or prints the token, and no package frame that can throw takes it as an argument, on every PHP version (AgDR-0001, sub-decision B1). It is not
 * hidden from code that reads the object on purpose, or from the request body handed to core's HTTP functions: see
 * "Residual exposure" in the package README.
 *
 * Only take() creates one. It reads, deletes and parses in one method, so the raw bytes exist only in
 * local variables. The token is never printed by var_dump(), print_r(), serialize() or json_encode().
 */
final class Token
{
    /**
     * Exact first line of otp.php and its newline. The token follows, with no trailing newline.
     * Executed, the file exits before the token, so a request for it over HTTP prints nothing.
     */
    const HEADER = "<?php exit; ?>\n";
    /**
     * Largest otp.php the package reads. The first line and a 64-character token take 79 bytes, and
     * the rest leaves room for trailing whitespace. A larger file is malformed.
     */
    const MAX_BYTES = 256;
    /**
     * Token shape: letters and digits only, 8 to 64 characters.
     */
    const PATTERN = '/^[A-Za-z0-9]{8,64}$/';
    /**
     * The raw token.
     *
     * @var string
     */
    private $value;
    /**
     * Only take() builds a token, and it sets the property itself: the raw bytes never pass through a
     * constructor or method argument, so no frame of this class can hold them.
     */
    private function __construct()
    {
    }
    /**
     * Read otp.php as text, delete it before the token is used for anything, and parse it.
     *
     * A symlink could point anywhere on the server, so it is deleted unread. The file is never
     * included. A different first line (a CRLF after it, a byte-order mark or a space before it,
     * other code), a file over MAX_BYTES, or a token that does not match PATTERN is malformed.
     *
     * @param string $path Path of otp.php.
     * @return array Two members: the Token, or null when the file is missing or malformed, and whether
     *               the file is gone from disk.
     */
    public static function take($path)
    {
        $path = (string) $path;
        $contents = '';
        if ('' !== $path && !is_link($path) && is_file($path) && is_readable($path)) {
            // A local file. WP_Filesystem can ask for FTP credentials inside the activation request.
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
            $contents = (string) file_get_contents($path, \false, null, 0, self::MAX_BYTES + 1);
        }
        $deleted = self::delete($path);
        // The parse stays in this method: a helper would take the raw bytes as an argument. Each call below takes
        // strings and ints only, so none of them can throw.
        $length = strlen(self::HEADER);
        $token = '';
        if (strlen($contents) <= self::MAX_BYTES && 0 === strncmp($contents, self::HEADER, $length)) {
            $token = trim((string) substr($contents, $length));
        }
        if (!preg_match(self::PATTERN, $token)) {
            return array(null, $deleted);
        }
        $made = new self();
        $made->value = $token;
        return array($made, $deleted);
    }
    /**
     * Delete a token file without reading it.
     *
     * @param string $path Path of the token file.
     * @return bool Whether the file is gone. A dangling symlink counts as present until it is removed.
     */
    public static function delete($path)
    {
        $path = (string) $path;
        if ('' === $path) {
            return \true;
        }
        if (self::exists($path)) {
            wp_delete_file($path);
            clearstatcache(\true, $path);
        }
        return !self::exists($path);
    }
    /**
     * Whether a token file is on disk. A dangling symlink counts, so it is deleted too.
     *
     * @param string $path Path of the token file.
     * @return bool
     */
    public static function exists($path)
    {
        return '' !== (string) $path && (file_exists($path) || is_link($path));
    }
    /**
     * SHA-256 of the token, kept as `consumed` when the file could not be deleted.
     *
     * @return string Hex digest.
     */
    public function hash()
    {
        return hash('sha256', $this->value);
    }
    /**
     * The raw token. Call it once, inline in the POST body.
     *
     * @return string
     */
    public function reveal()
    {
        return $this->value;
    }
    /**
     * What var_dump() and print_r() show.
     *
     * @return array
     */
    public function __debugInfo()
    {
        return array('value' => '[redacted]');
    }
    /**
     * What serialize() keeps. The package floor is PHP 7.4, which reads this method.
     *
     * @return array
     */
    public function __serialize()
    {
        return array('value' => '[redacted]');
    }
    /**
     * A token is never rebuilt from a serialized copy.
     *
     * @param array $data The redacted copy.
     * @return void
     */
    public function __unserialize(array $data)
    {
        $this->value = '';
    }
}
