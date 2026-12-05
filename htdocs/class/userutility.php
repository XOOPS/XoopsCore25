<?php
/**
 *  Xoops Form Class Elements
 *
 * You may not change or alter any portion of this comment or credits
 * of supporting developers from this source code or any supporting source code
 * which is considered copyrighted (c) material of the original comment or credit authors.
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 *
 * @copyright       (c) 2000-2016 XOOPS Project (www.xoops.org)
 * @license             GNU GPL 2 (https://www.gnu.org/licenses/gpl-2.0.html)
 * @package             kernel
 * @since               2.3.0
 * @author              Taiwen Jiang <phppp@users.sourceforge.net>
 */

defined('XOOPS_ROOT_PATH') || exit('Restricted access');

/**
 * XoopsUserUtility
 *
 * @package Kernel
 * @author  Taiwen Jiang <phppp@users.sourceforge.net>
 */
class XoopsUserUtility
{
    /**
     * Lifetime of a "remember me" token and cookie, in seconds (30 days)
     */
    const REMEMBER_LIFETIME = 2592000;

    /**
     * Name of the XMF key that signs "remember me" tokens
     */
    const REMEMBER_KEY_NAME = 'rememberme';

    /**
     * Take one snapshot of the "remember me" signing key.
     *
     * The same snapshot signs or verifies the token and keys the password
     * fingerprint, so the key file is read once per request. Deleting the key
     * file (xoops_data/data/*-key-rememberme.php) invalidates every outstanding
     * "remember me" cookie; a new key is created on next use.
     *
     * A key file whose contents are damaged (empty, truncated, not a hex
     * digest) is replaced once: no valid token can have been signed with it,
     * and an empty file reads as the predictable key "1". A key that cannot be
     * read at all is reported and left alone. This runs during sign-in and
     * session restore, so neither the read nor its report may throw.
     *
     * @param \Xmf\Key\KeyAbstract|null $stored key to snapshot, defaults to the stored site key
     *
     * @return \Xmf\Key\KeyAbstract|null key snapshot, or null if no usable key is available
     */
    public static function rememberKey($stored = null)
    {
        if (null === $stored) {
            set_error_handler(array(__CLASS__, 'ignoreRememberKeyError'), E_WARNING | E_NOTICE);
            try {
                // creates the key file when it does not exist yet
                $stored = \Xmf\Jwt\KeyFactory::build(self::REMEMBER_KEY_NAME, static::rememberKeyStorage());
            } catch (\Throwable $e) {
                $stored = $e;
            }
            restore_error_handler();
            if ($stored instanceof \Throwable) {
                static::warnRememberKey(static::describeRememberKeyFailure($stored));

                return null;
            }
        }

        $signing = static::readRememberSigning($stored);
        if (false === $signing) {
            // damaged contents: replace the key once, then read it again
            set_error_handler(array(__CLASS__, 'ignoreRememberKeyError'), E_WARNING | E_NOTICE);
            try {
                $stored->kill();
                $stored->create();
            } catch (\Throwable $e) {
                // the second read below reports the outcome
            }
            restore_error_handler();
            $signing = static::readRememberSigning($stored);
            if (is_string($signing)) {
                static::warnRememberKey('the stored key was invalid and has been replaced', E_USER_NOTICE);
            }
        }
        if (!is_string($signing)) {
            static::warnRememberKey(
                ($signing instanceof \Throwable) ? static::describeRememberKeyFailure($signing) : 'key storage does not hold a valid key'
            );

            return null;
        }
        $snapshot = new \Xmf\Key\ArrayStorage();
        $snapshot->save(self::REMEMBER_KEY_NAME, $signing);

        return new \Xmf\Key\Basic($snapshot, self::REMEMBER_KEY_NAME);
    }

    /**
     * Key file storage that drops a written or deleted key file from OPcache.
     *
     * The key is read by including its file. Once OPcache holds a damaged copy,
     * reading the replacement in the same request would still return the
     * damaged copy until OPcache revalidates the file, or never when timestamp
     * validation is off.
     *
     * @param string|null $storagePath  folder of the key files, XOOPS_VAR_PATH/data by default
     * @param string|null $systemSecret file name prefix unique to this site, derived by XMF by default
     *
     * @return \Xmf\Key\FileStorage
     */
    public static function rememberKeyStorage($storagePath = null, $systemSecret = null)
    {
        return new class($storagePath, $systemSecret) extends \Xmf\Key\FileStorage {
            /**
             * @param string $name key name
             * @param string $data key data, serialized to a string if required
             *
             * @return bool true if the key was saved
             */
            public function save($name, $data)
            {
                $saved = parent::save($name, $data);
                $this->dropCachedCopy($name);

                return $saved;
            }

            /**
             * With opcache.enable_file_override, exists() would still find a deleted
             * file that OPcache holds, and create() would then skip writing a new key.
             * The copy is dropped first: before PHP 8.1, OPcache cannot find the entry
             * of a file that no longer exists.
             *
             * @param string $name key name
             *
             * @return bool true if the key was deleted
             */
            public function delete($name)
            {
                $this->dropCachedCopy($name);

                return parent::delete($name);
            }

            /**
             * @param string $name key name
             *
             * @return void
             */
            private function dropCachedCopy($name)
            {
                if (function_exists('opcache_invalidate')) {
                    opcache_invalidate($this->fileName($name), true);
                }
            }
        };
    }

    /**
     * Read the signing bytes of a stored key and classify the result.
     *
     * Key storage includes a PHP file. A missing or unreadable file reads as an
     * empty string and is unavailable; a zero-byte or cut-off file reads as "1"
     * or raises a ParseError and is damaged. XMF writes a SHA-512 hex digest,
     * so anything other than 64 or more lowercase hex characters is damaged.
     *
     * @param \Xmf\Key\KeyAbstract $stored key to read
     *
     * @return string|false|\Throwable|null the signing bytes; false when the stored
     *                                      contents are damaged; the error when the
     *                                      read failed; null when nothing could be read
     */
    protected static function readRememberSigning($stored)
    {
        // the include's warnings can carry a full filesystem path, and a file that lost
        // its PHP opening tag would print the key into the page instead of returning it
        set_error_handler(array(__CLASS__, 'ignoreRememberKeyError'), E_WARNING | E_NOTICE);
        $level = ob_get_level();
        ob_start();
        try {
            $signing = $stored->getSigning();
        } catch (\ParseError $e) {
            $signing = false;
        } catch (\Throwable $e) {
            $signing = $e;
        }
        while (ob_get_level() > $level) {
            ob_end_clean();
        }
        restore_error_handler();
        if ($signing instanceof \Throwable) {
            return $signing;
        }
        if ('' === $signing || null === $signing) {
            return null;
        }

        return (is_string($signing) && preg_match('/^[0-9a-f]{64,}$/D', $signing)) ? $signing : false;
    }

    /**
     * Error handler that silences warnings raised while key storage is read or written.
     *
     * @return bool always true, the error is not passed on
     */
    public static function ignoreRememberKeyError()
    {
        return true;
    }

    /**
     * Describe a key storage failure by class and location only; the message may contain a filesystem path.
     *
     * @param \Throwable $failure what was thrown
     *
     * @return string
     */
    protected static function describeRememberKeyFailure($failure)
    {
        return sprintf('%s at %s:%d', get_class($failure), basename($failure->getFile()), $failure->getLine());
    }

    /**
     * Report a "remember me" key problem without letting the report itself fail.
     *
     * A module or an error screen may install an error handler that turns
     * warnings into exceptions. Raised here, such an exception would end the
     * sign-in or the page the report was meant to explain.
     *
     * @param string $detail what happened; must not carry a message or a full path
     * @param int    $level  E_USER_WARNING or E_USER_NOTICE
     *
     * @return void
     */
    protected static function warnRememberKey($detail, $level = E_USER_WARNING)
    {
        try {
            trigger_error('Remember me signing key: ' . $detail, $level);
        } catch (\Throwable $ignored) {
            // the caller already handles the outcome
        }
    }

    /**
     * Fingerprint of the stored password hash, carried in the "remember me" token.
     *
     * Keyed with the token signing key, so it cannot be computed from a leaked
     * password hash alone, and it changes whenever the stored hash changes, which
     * revokes every "remember me" token issued before the change.
     *
     * @param XoopsUser $user       account the token belongs to
     * @param string    $signingKey signing key of the token
     *
     * @return string 64 lowercase hex characters
     */
    public static function rememberFingerprint(XoopsUser $user, $signingKey)
    {
        // 'n' returns the stored value unchanged, the default format HTML-escapes it
        return hash_hmac('sha256', 'xoops-remember-pfp:' . (string) $user->getVar('pass', 'n'), (string) $signingKey);
    }

    /**
     * Build the claims of a "remember me" token for an account.
     *
     * @param XoopsUser $user       account to remember
     * @param string    $signingKey signing key of the token
     *
     * @return array token claims
     */
    public static function rememberClaims(XoopsUser $user, $signingKey)
    {
        return array(
            'uid' => (int) $user->getVar('uid'),
            'pfp' => static::rememberFingerprint($user, $signingKey),
        );
    }

    /**
     * Verify and decode a "remember me" token without letting a malformed one end the request.
     *
     * firebase/php-jwt reads header fields before checking the signature, and some
     * malformed headers (an array "kid", for example) raise a TypeError that the XMF
     * reader does not catch. Any such token is simply not a valid credential.
     *
     * @param \Xmf\Key\KeyAbstract $key   snapshot from rememberKey()
     * @param string               $token raw cookie value
     *
     * @return object|false verified claims, or false
     */
    public static function readRememberClaims($key, $token)
    {
        if (!is_string($token) || '' === $token) {
            return false;
        }
        try {
            $claims = \Xmf\Jwt\TokenReader::fromString($key, $token);
        } catch (\Throwable $e) {
            // rejected silently: a diagnostic here could itself throw under a strict error handler
            return false;
        }

        return is_object($claims) ? $claims : false;
    }

    /**
     * Decide whether the claims of a verified "remember me" token may sign in an account.
     *
     * The token signature and expiry are checked by the JWT reader before this
     * is called. Here the token must name this account, the account must be
     * active, and the password fingerprint must match the current password
     * hash. A token issued before a password change, a token for a deactivated
     * account, and a token issued before the fingerprint existed are all refused.
     *
     * @param object|false    $claims     decoded token claims
     * @param XoopsUser|mixed $user       account loaded for the claimed uid
     * @param string          $signingKey signing key that verified the token
     *
     * @return bool true if the token may sign the account in
     */
    public static function isRememberTokenValidFor($claims, $user, $signingKey)
    {
        if (!is_object($claims) || !($user instanceof XoopsUser) || '' === (string) $signingKey) {
            return false;
        }
        // the issuer always writes an integer uid and an integer exp; accept nothing looser
        if (!isset($claims->uid) || !is_int($claims->uid) || $claims->uid < 1
            || $claims->uid !== (int) $user->getVar('uid')
        ) {
            return false;
        }
        if (!isset($claims->exp) || !is_int($claims->exp)) {
            return false;
        }
        // a signed token can still carry a malformed claim, so type-check it rather than cast it
        if (!isset($claims->pfp) || !is_string($claims->pfp)) {
            return false;
        }
        if (!$user->isActive()) {
            return false;
        }

        return hash_equals(static::rememberFingerprint($user, $signingKey), $claims->pfp);
    }

    /**
     * Find the account a "remember me" cookie may sign in.
     *
     * @param string                    $token         raw cookie value
     * @param XoopsMemberHandler        $memberHandler loads the claimed account with getUser()
     * @param \Xmf\Key\KeyAbstract|null $stored        key to verify with, defaults to the stored site key
     *
     * @return XoopsUser|false|null the account; false when the cookie is refused and
     *                              should be removed; null when no signing key is
     *                              available, so the cookie is kept for a later request
     */
    public static function rememberedUser($token, $memberHandler, $stored = null)
    {
        if (!is_string($token) || '' === $token) {
            return false;
        }
        $key = static::rememberKey($stored);
        if (null === $key) {
            return null;
        }
        $claims = static::readRememberClaims($key, $token);
        if (!is_object($claims) || !isset($claims->uid) || !is_int($claims->uid) || $claims->uid < 1) {
            return false;
        }
        $user = $memberHandler->getUser($claims->uid);

        return static::isRememberTokenValidFor($claims, $user, $key->getSigning()) ? $user : false;
    }

    /**
     * Issue or remove the "remember me" cookie after a password sign-in.
     *
     * The account is read again and the cookie is issued only when the stored
     * password hash is the one this sign-in verified (or rehashed and saved).
     * If saving a rehash failed, a cookie fingerprinted with it would never
     * restore; if the password changed meanwhile, the cookie would outlive a
     * change made to lock this sign-in out. In both cases no cookie is issued.
     *
     * @param XoopsUser                 $user        account that signed in
     * @param bool                      $remember    whether "remember me" was ticked
     * @param XoopsUserHandler|null     $userHandler reads the stored account, defaults to the core handler
     * @param \Xmf\Key\KeyAbstract|null $stored      key to sign with, defaults to the stored site key
     *
     * @return string the issued token, or '' when no cookie was issued
     */
    public static function rememberLogin(XoopsUser $user, $remember, $userHandler = null, $stored = null)
    {
        if (empty($GLOBALS['xoopsConfig']['usercookie'])) {
            return '';
        }
        $saved = null;
        $key   = null;
        if ($remember) {
            $userHandler = (null === $userHandler) ? xoops_getHandler('user') : $userHandler;
            // a fresh read; XoopsMemberHandler::getUser() may return a cached object
            $saved = $userHandler->get((int) $user->getVar('uid'));
            if ($saved instanceof XoopsUser
                && hash_equals((string) $user->getVar('pass', 'n'), (string) $saved->getVar('pass', 'n'))
            ) {
                $key = static::rememberKey($stored);
            }
        }
        if (null === $key) {
            static::clearRememberCookie();

            return '';
        }

        return static::setRememberCookie($saved, $key);
    }

    /**
     * Issue the "remember me" cookie for an account.
     *
     * @param XoopsUser            $user account to remember
     * @param \Xmf\Key\KeyAbstract $key  snapshot from rememberKey()
     *
     * @return string the issued token, or '' when the feature is disabled
     */
    public static function setRememberCookie(XoopsUser $user, $key)
    {
        if (empty($GLOBALS['xoopsConfig']['usercookie'])) {
            return '';
        }
        $token = \Xmf\Jwt\TokenFactory::build(
            $key,
            static::rememberClaims($user, $key->getSigning()),
            self::REMEMBER_LIFETIME
        );
        xoops_setcookie(
            $GLOBALS['xoopsConfig']['usercookie'],
            $token,
            time() + self::REMEMBER_LIFETIME,
            '/',
            XOOPS_COOKIE_DOMAIN,
            (XOOPS_PROT === 'https://'),
            true
        );

        return $token;
    }

    /**
     * Remove the "remember me" cookie from the browser.
     *
     * @return void
     */
    public static function clearRememberCookie()
    {
        // the cookie name is empty when the feature is disabled, and setcookie() rejects an empty name
        if (empty($GLOBALS['xoopsConfig']['usercookie'])) {
            return;
        }
        // the cookie is always set on path '/'; remove both the domain and the host-only variant,
        // with the Secure flag it was issued with (browsers ignore a deletion of a __Secure- cookie without it)
        $secure = (XOOPS_PROT === 'https://');
        xoops_setcookie($GLOBALS['xoopsConfig']['usercookie'], null, time() - 3600, '/', XOOPS_COOKIE_DOMAIN, $secure, true);
        xoops_setcookie($GLOBALS['xoopsConfig']['usercookie'], null, time() - 3600, '/', '', $secure, true);
    }

    /**
     * XoopsUserUtility::sendWelcome
     *
     * @param mixed $user
     *
     * @return bool
     */
    public static function sendWelcome($user)
    {
        global $xoopsConfigUser, $xoopsConfig;

        if (empty($xoopsConfigUser)) {
            /** @var XoopsConfigHandler $config_handler */
            $config_handler  = xoops_getHandler('config');
            $xoopsConfigUser = $config_handler->getConfigsByCat(XOOPS_CONF_USER);
        }
        if (empty($xoopsConfigUser['welcome_type'])) {
            return true;
        }

        if (!empty($user) && !is_object($user)) {
            /** @var XoopsMemberHandler $member_handler */
            $member_handler = xoops_getHandler('member');
            $user           = $member_handler->getUser($user);
        }
        if (!is_object($user)) {
            return false;
        }

        xoops_loadLanguage('user');
        $xoopsMailer = xoops_getMailer();
        if ($xoopsConfigUser['welcome_type'] == 1 || $xoopsConfigUser['welcome_type'] == 3) {
            $xoopsMailer->useMail();
        }
        if ($xoopsConfigUser['welcome_type'] == 2 || $xoopsConfigUser['welcome_type'] == 3) {
            $xoopsMailer->usePM();
        }
        $xoopsMailer->setTemplate('welcome.tpl');
        $xoopsMailer->setSubject(sprintf(_US_WELCOME_SUBJECT, $xoopsConfig['sitename']));
        $xoopsMailer->setToUsers($user);
        if ($xoopsConfigUser['reg_dispdsclmr'] && $xoopsConfigUser['reg_disclaimer']) {
            $xoopsMailer->assign('TERMSOFUSE', $xoopsConfigUser['reg_disclaimer']);
        } else {
            $xoopsMailer->assign('TERMSOFUSE', '');
        }

        return $xoopsMailer->send();
    }
    /**
     * $uname, $email, $pass = null, $vpass = null
     */
    /**
     * XoopsUserUtility::validate
     *
     * @return bool|string
     */
    public static function validate()
    {
        global $xoopsUser;

        $args     = func_get_args();
        $args_num = func_num_args();

        $user  = null;
        $uname = null;
        $email = null;
        $pass  = null;
        $vpass = null;

        switch ($args_num) {
            case 1:
                $user = $args[0];
                break;
            case 2:
                list($uname, $email) = $args;
                break;
            case 3:
                list($user, $pass, $vpass) = $args;
                break;
            case 4:
                list($uname, $email, $pass, $vpass) = $args;
                break;
            default:
                return false;
        }
        if (is_object($user)) {
            $uname = $user->getVar('uname', 'n');
            $email = $user->getVar('email', 'n');
        }
        /** @var XoopsConfigHandler $config_handler */
        $config_handler  = xoops_getHandler('config');
        $xoopsConfigUser = $config_handler->getConfigsByCat(XOOPS_CONF_USER);

        xoops_loadLanguage('user');
        $myts = \MyTextSanitizer::getInstance();

        $xoopsUser_isAdmin = is_object($xoopsUser) && $xoopsUser->isAdmin();
        $stop              = '';
        // Invalid email address
        if (!checkEmail($email)) {
            $stop .= _US_INVALIDMAIL . '<br>';
        }
        if (strrpos($email, ' ') > 0) {
            $stop .= _US_EMAILNOSPACES . '<br>';
        }
        // Check forbidden email address if current operator is not an administrator
        if (!$xoopsUser_isAdmin) {
            foreach ($xoopsConfigUser['bad_emails'] as $be) {
                if (!empty($be) && preg_match('/' . $be . '/i', $email)) {
                    $stop .= _US_INVALIDMAIL . '<br>';
                    break;
                }
            }
        }
        $uname = xoops_trim($uname);
        switch ($xoopsConfigUser['uname_test_level']) {
            case 0:
                // strict
                $restriction = '/[^a-zA-Z0-9\_\-]/';
                break;
            case 1:
                // medium
                $restriction = '/[^a-zA-Z0-9\_\-\<\>\,\.\$\%\#\@\!\\\'\']/';
                break;
            case 2:
                // loose
                $restriction = '/[\000-\040]/';
                break;
        }
        if (empty($uname) || preg_match($restriction, $uname)) {
            $stop .= _US_INVALIDNICKNAME . '<br>';
        }
        // Check uname settings if current operator is not an administrator
        if (!$xoopsUser_isAdmin) {
            if (strlen($uname) > $xoopsConfigUser['maxuname']) {
                $stop .= sprintf(_US_NICKNAMETOOLONG, $xoopsConfigUser['maxuname']) . '<br>';
            }
            if (strlen($uname) < $xoopsConfigUser['minuname']) {
                $stop .= sprintf(_US_NICKNAMETOOSHORT, $xoopsConfigUser['minuname']) . '<br>';
            }
            foreach ($xoopsConfigUser['bad_unames'] as $bu) {
                if (!empty($bu) && preg_match('/' . $bu . '/i', $uname)) {
                    $stop .= _US_NAMERESERVED . '<br>';
                    break;
                }
            }
            /**
             * if (strrpos($uname, ' ') > 0) {
             * $stop .= _US_NICKNAMENOSPACES . '<br>';
             * }
             */
        }
        /** @var XoopsMySQLDatabase $xoopsDB */
        $xoopsDB = XoopsDatabaseFactory::getDatabaseConnection();
        // Check if uname/email already exists if the user is a new one
        $uid    = is_object($user) ? $user->getVar('uid') : 0;
        $sql    = 'SELECT COUNT(*) FROM `' . $xoopsDB->prefix('users') . '` WHERE `uname` = ' . $xoopsDB->quote(addslashes($uname)) . (($uid > 0) ? " AND `uid` <> {$uid}" : '');
        $result = $xoopsDB->query($sql);
        if (!$xoopsDB->isResultSet($result)) {
            throw new \RuntimeException(
                \sprintf(_DB_QUERY_ERROR, $sql) . $xoopsDB->error(), E_USER_ERROR
            );
        }
        list($count) = $xoopsDB->fetchRow($result);
        if ((int)$count > 0) {
            $stop .= _US_NICKNAMETAKEN . '<br>';
        }
        $sql    = 'SELECT COUNT(*) FROM `' . $xoopsDB->prefix('users') . '` WHERE `email` = ' . $xoopsDB->quote(addslashes($email)) . (($uid > 0) ? " AND `uid` <> {$uid}" : '');
        $result = $xoopsDB->query($sql);
        if (!$xoopsDB->isResultSet($result)) {
            throw new \RuntimeException(
                \sprintf(_DB_QUERY_ERROR, $sql) . $xoopsDB->error(), E_USER_ERROR
            );
        }
        list($count) = $xoopsDB->fetchRow($result);
        if ((int)$count > 0) {
            $stop .= _US_EMAILTAKEN . '<br>';
        }
        // If password is not set, skip password validation
        if ($pass === null && $vpass === null) {
            return $stop;
        }

        if (!isset($pass) || $pass == '' || !isset($vpass) || $vpass == '') {
            $stop .= _US_ENTERPWD . '<br>';
        }
        if (isset($pass) && ($pass != $vpass)) {
            $stop .= _US_PASSNOTSAME . '<br>';
        } elseif (($pass != '') && (strlen($pass) < $xoopsConfigUser['minpass'])) {
            $stop .= sprintf(_US_PWDTOOSHORT, $xoopsConfigUser['minpass']) . '<br>';
        }

        return $stop;
    }

    /**
     * Get client IP
     *
     * Adapted from PMA_getIp() [phpmyadmin project]
     *
     * @param  bool $asString requiring integer or dotted string
     * @return mixed string or integer value for the IP
     */
    public static function getIP($asString = false)
    {
        // Gets the proxy ip sent by the user
        $proxy_ip = '';
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $proxy_ip = $_SERVER['HTTP_X_FORWARDED_FOR'];
        } elseif (!empty($_SERVER['HTTP_X_FORWARDED'])) {
            $proxy_ip = $_SERVER['HTTP_X_FORWARDED'];
        } elseif (!empty($_SERVER['HTTP_FORWARDED_FOR'])) {
            $proxy_ip = $_SERVER['HTTP_FORWARDED_FOR'];
        } elseif (!empty($_SERVER['HTTP_FORWARDED'])) {
            $proxy_ip = $_SERVER['HTTP_FORWARDED'];
        } elseif (!empty($_SERVER['HTTP_VIA'])) {
            $proxy_ip = $_SERVER['HTTP_VIA'];
        } elseif (!empty($_SERVER['HTTP_X_COMING_FROM'])) {
            $proxy_ip = $_SERVER['HTTP_X_COMING_FROM'];
        } elseif (!empty($_SERVER['HTTP_COMING_FROM'])) {
            $proxy_ip = $_SERVER['HTTP_COMING_FROM'];
        }
        if (!empty($proxy_ip)) {
            $ip = new \Xmf\IPAddress($proxy_ip);
            if (false === $ip->asReadable()) {
                $ip = \Xmf\IPAddress::fromRequest();
            }
        } else {
            $ip = \Xmf\IPAddress::fromRequest();
        }

        // this really should return $ip->asBinary() instead of ip2long, but for IPv6, this will
        // return false when the ip2long() fails. Callers are not expecting binary strings.
        $the_IP = $asString ? $ip->asReadable() : ip2long($ip->asReadable());

        return $the_IP;
    }

    /**
     * XoopsUserUtility::getUnameFromIds()
     *
     * @param  mixed $uid
     * @param  mixed $usereal
     * @param  mixed $linked
     * @return array
     */
    public static function getUnameFromIds($uid, $usereal = false, $linked = false)
    {
        if (!is_array($uid)) {
            $uid = array($uid);
        }
        $userid = array_map('intval', array_filter($uid));

        $myts  = \MyTextSanitizer::getInstance();
        $users = array();
        if (count($userid) > 0) {
            /** @var XoopsMySQLDatabase $xoopsDB */
            $xoopsDB = XoopsDatabaseFactory::getDatabaseConnection();
            $sql     = 'SELECT uid, uname, name FROM ' . $xoopsDB->prefix('users') . ' WHERE level > 0 AND uid IN(' . implode(',', array_unique($userid)) . ')';
            $result = $xoopsDB->query($sql);
            if (!$xoopsDB->isResultSet($result)) {
                return $users;
            }

            while (false !== ($row = $xoopsDB->fetchArray($result))) {
                $uid = $row['uid'];
                if ($usereal && $row['name']) {
                    $users[$uid] = $myts->htmlSpecialChars($row['name']);
                } else {
                    $users[$uid] = $myts->htmlSpecialChars($row['uname']);
                }
                if ($linked) {
                    $users[$uid] = '<a href="' . XOOPS_URL . '/userinfo.php?uid=' . $uid . '" title="' . $users[$uid] . '">' . $users[$uid] . '</a>';
                }
            }
        }
        if (in_array(0, $users, true)) {
            $users[0] = $myts->htmlSpecialChars($GLOBALS['xoopsConfig']['anonymous']);
        }

        return $users;
    }

    /**
     * XoopsUserUtility::getUnameFromId()
     *
     * @param  mixed $userid
     * @param  mixed $usereal
     * @param  mixed $linked
     * @return string
     */
    public static function getUnameFromId($userid, $usereal = false, $linked = false)
    {
        $myts     = \MyTextSanitizer::getInstance();
        $userid   = (int)$userid;
        $username = '';
        if ($userid > 0) {
            /** @var XoopsMemberHandler $member_handler */
            $member_handler = xoops_getHandler('member');
            $user           = $member_handler->getUser($userid);
            if (is_object($user)) {
                if ($usereal && $user->getVar('name')) {
                    $username = $user->getVar('name');
                } else {
                    $username = $user->getVar('uname');
                }
                if (!empty($linked)) {
                    $username = '<a href="' . XOOPS_URL . '/userinfo.php?uid=' . $userid . '" title="' . $username . '">' . $username . '</a>';
                }
            }
        }
        if (empty($username)) {
            $username = $myts->htmlSpecialChars($GLOBALS['xoopsConfig']['anonymous']);
        }

        return $username;
    }
}
