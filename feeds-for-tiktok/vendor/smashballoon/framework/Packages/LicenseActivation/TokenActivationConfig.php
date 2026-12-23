<?php

/**
 * A plugin's validated, read-only configuration for the token activation.
 *
 * @package LicenseActivation
 */
namespace TikTokFeeds\Vendor\Smashballoon\Framework\Packages\LicenseActivation;

if (!defined('ABSPATH')) {
    exit;
}
/**
 * Built once by TokenActivation::register(). validate() never throws: an invalid array gives a message
 * and no object, so a damaged adapter cannot fatal a request.
 */
final class TokenActivationConfig
{
    /**
     * Values, by name. Read through the methods below.
     *
     * @var array
     */
    private $values;
    /**
     * Only validate() builds a config.
     *
     * @param array $values Validated values.
     */
    private function __construct(array $values)
    {
        $this->values = $values;
    }
    /**
     * Validate a config array.
     *
     * @param array $raw The array a plugin passes to TokenActivation::register().
     * @return array Two members: the config, or null when the array is invalid, and the reason ('' when valid).
     */
    public static function validate(array $raw)
    {
        foreach (array('plugin_file', 'prefix', 'store_url', 'item_name') as $required) {
            if (!array_key_exists($required, $raw)) {
                return array(null, sprintf('Missing config "%s".', $required));
            }
            if (!is_string($raw[$required])) {
                return array(null, sprintf('Config "%s" must be a string.', $required));
            }
        }
        if ('' === $raw['plugin_file']) {
            return array(null, 'Config "plugin_file" is empty.');
        }
        if (!preg_match('/^[a-z0-9_]{1,40}$/', $raw['prefix'])) {
            return array(null, 'Config "prefix" must be 1 to 40 lower case letters, digits or underscores.');
        }
        if (0 !== strpos($raw['store_url'], 'https://')) {
            return array(null, 'Config "store_url" must be an HTTPS URL.');
        }
        $storage = isset($raw['storage']) && is_array($raw['storage']) ? $raw['storage'] : array();
        $specs = array();
        foreach (array('key', 'data') as $name) {
            if (empty($storage[$name])) {
                return array(null, sprintf('Config "storage.%s" is required.', $name));
            }
        }
        foreach (array('key', 'status', 'data') as $name) {
            if (empty($storage[$name])) {
                continue;
            }
            $spec = self::spec($storage[$name], 'status' === $name);
            if (null === $spec) {
                return array(null, sprintf('Config "storage.%s" is not a valid field spec.', $name));
            }
            $specs[$name] = $spec;
        }
        // An option is either one value or a settings array with members. Never both.
        $whole = array();
        $keyed = array();
        foreach ($specs as $spec) {
            if (isset($spec['key'])) {
                $keyed[$spec['option']] = \true;
            } else {
                $whole[$spec['option']] = \true;
            }
        }
        if (array_intersect_key($whole, $keyed)) {
            return array(null, 'An option cannot be both a whole value and a settings array in "storage".');
        }
        $shape = isset($storage['data_shape']) ? $storage['data_shape'] : 'array';
        if (!in_array($shape, array('array', 'object'), \true)) {
            return array(null, 'Config "storage.data_shape" must be "array" or "object".');
        }
        $fields = isset($raw['data_fields']) ? $raw['data_fields'] : array();
        if (!is_array($fields)) {
            return array(null, 'Config "data_fields" must be a list of names.');
        }
        foreach ($fields as $field) {
            if (!is_string($field) || !preg_match('/^[A-Za-z0-9_]+$/', $field)) {
                return array(null, 'Config "data_fields" must be a list of names.');
            }
            if (LicenseData::is_forbidden($field)) {
                return array(null, sprintf('Config "data_fields" names the forbidden field "%s".', $field));
            }
        }
        $extra = isset($raw['extra_options']) ? $raw['extra_options'] : array();
        if (!is_array($extra)) {
            return array(null, 'Config "extra_options" must map option names to scalars.');
        }
        foreach ($extra as $option => $value) {
            if (!self::is_option_name($option) || !is_scalar($value)) {
                return array(null, 'Config "extra_options" must map option names to scalars.');
            }
        }
        foreach (array('stamp', 'key_filter') as $optional) {
            if (isset($raw[$optional]) && (!is_string($raw[$optional]) || '' !== $raw[$optional] && !self::is_option_name($raw[$optional]))) {
                return array(null, sprintf('Config "%s" must be a name.', $optional));
            }
        }
        // Syntax only: a class that is not autoloadable yet in the activation request is still a valid callback later.
        if (isset($raw['on_key']) && !is_callable($raw['on_key'], \true)) {
            return array(null, 'Config "on_key" must be a callable.');
        }
        return array(new self(array('plugin_file' => $raw['plugin_file'], 'prefix' => $raw['prefix'], 'store_url' => $raw['store_url'], 'item_name' => $raw['item_name'], 'key' => $specs['key'], 'status' => isset($specs['status']) ? $specs['status'] : null, 'data' => $specs['data'], 'data_shape' => $shape, 'data_fields' => array_values($fields), 'extra_options' => $extra, 'stamp' => isset($raw['stamp']) ? (string) $raw['stamp'] : '', 'key_filter' => isset($raw['key_filter']) ? (string) $raw['key_filter'] : '', 'on_key' => isset($raw['on_key']) ? $raw['on_key'] : null)), '');
    }
    /**
     * Validate one field spec: `option`, and optionally `key`, `valid_value` (status only) and `autoload`.
     *
     * @param mixed $spec   Field spec.
     * @param bool  $status Whether this is the status spec.
     * @return array|null The spec with only the known members, or null.
     */
    private static function spec($spec, $status)
    {
        if (!is_array($spec) || !isset($spec['option']) || !self::is_option_name($spec['option'])) {
            return null;
        }
        $clean = array('option' => $spec['option']);
        if (isset($spec['key'])) {
            if (!is_string($spec['key']) || !preg_match('/^[A-Za-z0-9_\-]+$/', $spec['key'])) {
                return null;
            }
            $clean['key'] = $spec['key'];
        }
        if (isset($spec['autoload'])) {
            if (!is_bool($spec['autoload'])) {
                return null;
            }
            $clean['autoload'] = $spec['autoload'];
        }
        if ($status) {
            $valid = isset($spec['valid_value']) ? $spec['valid_value'] : 'valid';
            if (!is_string($valid) || '' === $valid) {
                return null;
            }
            $clean['valid_value'] = $valid;
        }
        return $clean;
    }
    /**
     * Whether a value can name an option or a filter.
     *
     * @param mixed $name Candidate.
     * @return bool
     */
    private static function is_option_name($name)
    {
        return is_string($name) && 1 === preg_match('/^[A-Za-z0-9_\-\.]{1,170}$/', $name);
    }
    /**
     * Pro's main plugin file.
     *
     * @return string
     */
    public function plugin_file()
    {
        return $this->values['plugin_file'];
    }
    /**
     * The plugin prefix.
     *
     * @return string
     */
    public function prefix()
    {
        return $this->values['prefix'];
    }
    /**
     * The store root URL.
     *
     * @return string
     */
    public function store_url()
    {
        return $this->values['store_url'];
    }
    /**
     * The EDD item name of this build's tier. Empty means nothing is sent.
     *
     * @return string
     */
    public function item_name()
    {
        return $this->values['item_name'];
    }
    /**
     * Where the key goes.
     *
     * @return array Field spec.
     */
    public function key_spec()
    {
        return $this->values['key'];
    }
    /**
     * Where the status goes, or null when the status is `license` inside the data.
     *
     * @return array|null Field spec with `valid_value`.
     */
    public function status_spec()
    {
        return $this->values['status'];
    }
    /**
     * Where the allow-listed data goes.
     *
     * @return array Field spec.
     */
    public function data_spec()
    {
        return $this->values['data'];
    }
    /**
     * `array` or `object`.
     *
     * @return string
     */
    public function data_shape()
    {
        return $this->values['data_shape'];
    }
    /**
     * Extra scalar fields for LicenseData::allow_list().
     *
     * @return array
     */
    public function data_fields()
    {
        return $this->values['data_fields'];
    }
    /**
     * Options written on success, as the manual path writes them.
     *
     * @return array Option name => scalar.
     */
    public function extra_options()
    {
        return $this->values['extra_options'];
    }
    /**
     * The last-check stamp option, or ''.
     *
     * @return string
     */
    public function stamp()
    {
        return $this->values['stamp'];
    }
    /**
     * The filter applied to the stored key, or ''.
     *
     * @return string
     */
    public function key_filter()
    {
        return $this->values['key_filter'];
    }
    /**
     * The relay follow-up, or null.
     *
     * @return callable|array|string|null
     */
    public function on_key()
    {
        return $this->values['on_key'];
    }
}
