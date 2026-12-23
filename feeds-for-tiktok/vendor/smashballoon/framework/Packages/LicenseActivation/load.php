<?php

/**
 * Loads the token activation classes with no Composer autoloader.
 *
 * A Pro main file requires this by path, above its Free/Pro guard, because the token is read inside the activation
 * request, before Composer may have loaded. Each class is required only when no copy of that name exists: Free and
 * Pro of one plugin family share a scoped prefix, and the first copy declared wins.
 *
 * @package LicenseActivation
 */
namespace TikTokFeeds\Vendor\Smashballoon\Framework\Packages\LicenseActivation;

if (!defined('ABSPATH')) {
    exit;
}
if (!class_exists(Token::class, \false)) {
    require_once __DIR__ . '/Token.php';
}
if (!class_exists(LicenseData::class, \false)) {
    require_once __DIR__ . '/LicenseData.php';
}
if (!class_exists(TokenErrors::class, \false)) {
    require_once __DIR__ . '/TokenErrors.php';
}
if (!class_exists(TokenActivationConfig::class, \false)) {
    require_once __DIR__ . '/TokenActivationConfig.php';
}
if (!class_exists(TokenActivation::class, \false)) {
    require_once __DIR__ . '/TokenActivation.php';
}
