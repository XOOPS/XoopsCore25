<?php
/**
 * PHPUnit bootstrap for XOOPS 2.5.11 core tests
 *
 * Defines the constants and loads the few class files the unit tests need.
 * Does not connect to a database or start a session.
 *
 * @copyright       (c) 2000-2026 XOOPS Project (www.xoops.org)
 * @license             GNU GPL 2 (https://www.gnu.org/licenses/gpl-2.0.html)
 * @package             tests
 * @since               2.5.11.4
 */

if (defined('XOOPS_TEST_BOOTSTRAP')) {
    return;
}
define('XOOPS_TEST_BOOTSTRAP', true);

defined('XOOPS_ROOT_PATH') || define('XOOPS_ROOT_PATH', dirname(__DIR__) . '/htdocs');
defined('XOOPS_PATH') || define('XOOPS_PATH', XOOPS_ROOT_PATH . '/xoops_lib');
defined('XOOPS_VAR_PATH') || define('XOOPS_VAR_PATH', XOOPS_ROOT_PATH . '/xoops_data');
defined('XOOPS_URL') || define('XOOPS_URL', 'http://localhost');
defined('XOOPS_PROT') || define('XOOPS_PROT', 'http://');
defined('XOOPS_COOKIE_DOMAIN') || define('XOOPS_COOKIE_DOMAIN', '');
defined('XOOPS_DB_PREFIX') || define('XOOPS_DB_PREFIX', 'xoops');

// Composer autoloader for XMF and firebase/php-jwt
require_once XOOPS_ROOT_PATH . '/class/libraries/vendor/autoload.php';

// XoopsObject::getVar() fetches the sanitizer on every call; the real one pulls in
// configuration and plugins, so the tests get a stub that only escapes.
if (!class_exists('MyTextSanitizer', false)) {
    class MyTextSanitizer
    {
        private static $instance;

        public static function getInstance()
        {
            return self::$instance ?: (self::$instance = new self());
        }

        public function htmlSpecialChars($text)
        {
            return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
        }
    }
}

// The 2.5 kernel and the bundled firebase/php-jwt 6.10 declare implicitly nullable
// parameters, which PHP 8.4 and later report once, when the class is compiled. Load
// them here with only that message filtered, so every other deprecation still shows.
set_error_handler(function ($errno, $errstr) {
    return E_DEPRECATED === $errno && false !== strpos($errstr, 'Implicitly marking parameter');
});
// Minimal kernel to build XoopsUser objects in memory, plus the cookie helper
require_once XOOPS_ROOT_PATH . '/kernel/object.php';
require_once XOOPS_ROOT_PATH . '/kernel/user.php';
require_once XOOPS_ROOT_PATH . '/include/xoopssetcookie.php';
require_once XOOPS_ROOT_PATH . '/class/userutility.php';
class_exists('Firebase\JWT\JWT');
restore_error_handler();
