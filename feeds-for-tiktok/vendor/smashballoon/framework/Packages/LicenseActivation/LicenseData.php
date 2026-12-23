<?php

/**
 * The licence fields a one-time token activation may store.
 *
 * @package LicenseActivation
 */
namespace TikTokFeeds\Vendor\Smashballoon\Framework\Packages\LicenseActivation;

if (!defined('ABSPATH')) {
    exit;
}
/**
 * AgDR-0004 Decision 6, rule 3. The store's answer to an activation holds the customer's name and email,
 * and a stored errorMsg reaches the licence screen as HTML. A token activation keeps only the fields the
 * plugins read, each coerced to its type. Every write of a token-stored licence passes through
 * allow_list(): the exchange, and each relay follow-up that stores the relay's copy of the answer.
 */
final class LicenseData
{
    /**
     * The six fields of a store answer that are private: the key, and the customer's details or error text. Defined
     * once, for allow_list() and without_private().
     */
    const PRIVATE_FIELDS = array('customer_name', 'customer_email', 'payment_id', 'license_key', 'key', 'errorMsg');
    /**
     * Names no caller may add through $extra_fields: the private fields, and `error`. The key never goes into the
     * data, and the rest is customer data or error text.
     */
    const FORBIDDEN_FIELDS = array('customer_name', 'customer_email', 'payment_id', 'license_key', 'key', 'errorMsg', 'error');
    /**
     * Fields that are always kept as whole numbers. The licence tier and the upgrade check read the ids,
     * the activation-limit message the counts.
     * The store's success answer carries `license_limit`, not `max_sites`.
     */
    const INTEGER_FIELDS = array('item_id', 'price_id', 'site_count', 'max_sites', 'license_limit');
    /**
     * Whether a field name may not be stored.
     *
     * @param string $name Field name.
     * @return bool
     */
    public static function is_forbidden($name)
    {
        foreach (self::FORBIDDEN_FIELDS as $forbidden) {
            if (0 === strcasecmp($forbidden, (string) $name)) {
                return \true;
            }
        }
        return \false;
    }
    /**
     * An answer without its six private fields (customer_name, customer_email, payment_id, license_key, key, errorMsg).
     * Everything else stays, `license`, `error` and `expires` included, so a plugin can store or show why an answer was
     * not valid without keeping the customer's details. Not for a valid answer a token stores: use allow_list().
     *
     * @param array $answer A store answer, or a relay's copy of it.
     * @return array The answer minus the private fields.
     */
    public static function without_private(array $answer)
    {
        return array_diff_key($answer, array_flip(self::PRIVATE_FIELDS));
    }
    /**
     * The licence data a token activation stores, from the store's answer or a relay's copy of it.
     *
     * The answer must say `success` true and `license` valid, or the result is an empty array: the function is public,
     * so it never invents a valid licence for an invalid, expired, disabled or revoked answer. A null, non-scalar or malformed field is dropped. A JSON false is kept as 0 for the
     * ids, because the licence tier tests the price id with isset().
     *
     * @param array $answer       Decoded success answer for a valid licence.
     * @param array $extra_fields Names of further scalar fields to keep, each through sanitize_text_field().
     * @return array The allow-listed data, or an empty array when the answer is not a success for a valid licence.
     *               It never holds license_key, key, error, errorMsg, customer_name, customer_email or payment_id.
     */
    public static function allow_list(array $answer, array $extra_fields = array())
    {
        if (!isset($answer['success'], $answer['license']) || \true !== $answer['success'] || 'valid' !== $answer['license']) {
            return array();
        }
        $data = array('success' => \true, 'license' => 'valid');
        foreach (self::INTEGER_FIELDS as $field) {
            if (isset($answer[$field]) && is_scalar($answer[$field])) {
                $data[$field] = absint($answer[$field]);
            }
        }
        if (isset($answer['item_name']) && is_string($answer['item_name'])) {
            $data['item_name'] = sanitize_text_field($answer['item_name']);
        }
        $expires = isset($answer['expires']) ? self::expiry($answer['expires']) : '';
        if ('' !== $expires) {
            $data['expires'] = $expires;
        }
        foreach ($extra_fields as $field) {
            if (!is_string($field) || !preg_match('/^[A-Za-z0-9_]+$/', $field) || self::is_forbidden($field) || array_key_exists($field, $data)) {
                continue;
            }
            if (isset($answer[$field]) && is_scalar($answer[$field])) {
                $data[$field] = sanitize_text_field((string) $answer[$field]);
            }
        }
        return $data;
    }
    /**
     * A licence expiry in the form the store sends: 'lifetime' or a real 'Y-m-d H:i:s' date.
     *
     * @param mixed $expires The expires field of the answer.
     * @return string The expiry unchanged, or '' when it has neither form.
     */
    private static function expiry($expires)
    {
        if ('lifetime' === $expires) {
            return $expires;
        }
        if (!is_string($expires)) {
            return '';
        }
        $date = \DateTime::createFromFormat('Y-m-d H:i:s', $expires, new \DateTimeZone('UTC'));
        // The round trip rejects a date that PHP would roll over, such as 2027-02-30.
        return $date && $date->format('Y-m-d H:i:s') === $expires ? $expires : '';
    }
}
