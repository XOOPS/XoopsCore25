<?php

namespace xoopsclass;

use Firebase\JWT\JWT;
use PHPUnit\Framework\TestCase;
use Xmf\Jwt\TokenFactory;
use Xmf\Key\ArrayStorage;
use Xmf\Key\Basic;
use Xmf\Key\FileStorage;
use XoopsUser;
use XoopsUserUtility;

/**
 * "Remember me" token validation for XOOPS 2.5.11.4.
 *
 * The token tests run the real chain: XMF signs a token with a random key, the
 * firebase/php-jwt reader verifies signature and expiry, and XoopsUserUtility
 * decides whether the claims may sign in the account as it is stored now.
 *
 * @covers \XoopsUserUtility
 */
class XoopsUserUtilityRememberTest extends TestCase
{
    /** @var \Xmf\Key\KeyAbstract */
    private $key;

    /** @var array<int, string> messages of the errors raised while a test ran */
    private $errors = array();

    /** @var string|null temporary key folder of the file storage tests */
    private $keyDir;

    /** @var array|null $GLOBALS['xoopsConfig'] before the test */
    private $savedConfig;

    protected function setUp(): void
    {
        $this->key = XoopsUserUtility::rememberKey($this->arrayKey(bin2hex(random_bytes(64))));
        $this->assertNotNull($this->key, 'fixture key must snapshot');
        $this->errors      = array();
        $this->savedConfig = isset($GLOBALS['xoopsConfig']) ? $GLOBALS['xoopsConfig'] : null;
        $GLOBALS['xoopsConfig'] = array('usercookie' => 'xoops_user');
    }

    protected function tearDown(): void
    {
        if (null === $this->savedConfig) {
            unset($GLOBALS['xoopsConfig']);
        } else {
            $GLOBALS['xoopsConfig'] = $this->savedConfig;
        }
        if (null !== $this->keyDir && is_dir($this->keyDir)) {
            @chmod($this->keyDir, 0700);
            foreach ((array) glob($this->keyDir . '/*') as $file) {
                @chmod($file, 0600);
                unlink($file);
            }
            rmdir($this->keyDir);
        }
    }

    // ------------------------------------------------------------------
    // The cases this change exists for
    // ------------------------------------------------------------------

    public function testCookieForActiveUserWithUnchangedPasswordIsAccepted()
    {
        $user   = $this->makeUser(42, 'correct horse', 1);
        $claims = $this->decode($this->issue($user));

        $this->assertTrue(XoopsUserUtility::isRememberTokenValidFor($claims, $user, $this->key->getSigning()));
    }

    public function testDeactivatedUserRejectsOldCookie()
    {
        $user  = $this->makeUser(42, 'correct horse', 1);
        $token = $this->issue($user);

        // administrator deactivates the account after the cookie was issued
        $user->setVar('level', 0);

        $claims = $this->decode($token);
        $this->assertIsObject($claims, 'signature and expiry are still valid');
        $this->assertFalse(XoopsUserUtility::isRememberTokenValidFor($claims, $user, $this->key->getSigning()));
    }

    public function testChangedPasswordRejectsOldCookie()
    {
        $user  = $this->makeUser(42, 'correct horse', 1);
        $token = $this->issue($user);

        // password changed through any path: profile, lost password, admin, auth sync
        $user->setVar('pass', password_hash('battery staple', PASSWORD_DEFAULT));

        $claims = $this->decode($token);
        $this->assertIsObject($claims, 'signature and expiry are still valid');
        $this->assertFalse(XoopsUserUtility::isRememberTokenValidFor($claims, $user, $this->key->getSigning()));
    }

    public function testCookieIssuedAfterPasswordChangeIsAccepted()
    {
        $user = $this->makeUser(42, 'correct horse', 1);
        $user->setVar('pass', password_hash('battery staple', PASSWORD_DEFAULT));
        $claims = $this->decode($this->issue($user));

        $this->assertTrue(XoopsUserUtility::isRememberTokenValidFor($claims, $user, $this->key->getSigning()));
    }

    public function testReactivatedUserWithUnchangedPasswordIsAcceptedAgain()
    {
        // documented limitation: reactivation with the same password revives an unexpired cookie
        $user  = $this->makeUser(42, 'correct horse', 1);
        $token = $this->issue($user);
        $user->setVar('level', 0);
        $user->setVar('level', 1);

        $this->assertTrue(XoopsUserUtility::isRememberTokenValidFor($this->decode($token), $user, $this->key->getSigning()));
    }

    // ------------------------------------------------------------------
    // Forgery and legacy tokens
    // ------------------------------------------------------------------

    public function testLegacyUidOnlyTokenFrom25113IsRejected()
    {
        $user   = $this->makeUser(42, 'correct horse', 1);
        $legacy = TokenFactory::build($this->key, array('uid' => 42), XoopsUserUtility::REMEMBER_LIFETIME);

        $this->assertFalse(XoopsUserUtility::isRememberTokenValidFor($this->decode($legacy), $user, $this->key->getSigning()));
    }

    public function testFingerprintCannotBeComputedFromPasswordHashAlone()
    {
        $user = $this->makeUser(1, 'admin secret', 5);

        // attacker has the password hash but not the site key, so guesses one
        $forgedPfp = hash_hmac('sha256', 'xoops-remember-pfp:' . $user->getVar('pass', 'n'), 'guessed-key');
        $token     = TokenFactory::build($this->key, array('uid' => 1, 'pfp' => $forgedPfp), 3600);

        $this->assertFalse(XoopsUserUtility::isRememberTokenValidFor($this->decode($token), $user, $this->key->getSigning()));
    }

    public function testTokenSignedWithAnotherKeyFailsVerification()
    {
        $user  = $this->makeUser(1, 'admin secret', 5);
        $other = $this->arrayKey(bin2hex(random_bytes(64)));
        $token = TokenFactory::build($other, XoopsUserUtility::rememberClaims($user, $other->getSigning()), 3600);

        $this->assertFalse($this->decode($token));
        $this->assertNotEmpty($this->errors, 'reader reports the signature failure');
    }

    public function testRotatingTheSiteKeyRevokesEveryCookie()
    {
        $user  = $this->makeUser(42, 'correct horse', 1);
        $token = $this->issue($user);

        $this->key = XoopsUserUtility::rememberKey($this->arrayKey(bin2hex(random_bytes(64))));

        $this->assertFalse($this->decode($token));
    }

    public function testExpiredTokenFailsVerification()
    {
        $user           = $this->makeUser(42, 'correct horse', 1);
        $payload        = XoopsUserUtility::rememberClaims($user, $this->key->getSigning());
        $payload['exp'] = time() - 120;
        $token          = JWT::encode($payload, $this->key->getSigning(), 'HS256');

        $this->assertFalse($this->decode($token));
    }

    public function testFingerprintDependsOnTheSigningKey()
    {
        $user = $this->makeUser(42, 'correct horse', 1);

        $this->assertNotSame(
            XoopsUserUtility::rememberFingerprint($user, bin2hex(random_bytes(64))),
            XoopsUserUtility::rememberFingerprint($user, bin2hex(random_bytes(64)))
        );
    }

    public function testTokenForAnotherAccountIsRejected()
    {
        $victim   = $this->makeUser(1, 'admin secret', 5);
        $attacker = $this->makeUser(99, 'my own password', 1);
        // same stored hash, so only the uid can tell the two accounts apart
        $attacker->setVar('pass', $victim->getVar('pass', 'n'));
        $claims   = $this->decode($this->issue($attacker));

        $this->assertFalse(XoopsUserUtility::isRememberTokenValidFor($claims, $victim, $this->key->getSigning()));
    }

    /**
     * Each case changes exactly one claim of an otherwise valid token, so the
     * rejection can only come from the claim under test.
     *
     * @dataProvider malformedClaimProvider
     *
     * @param array $override claims replaced in a valid payload
     */
    public function testMalformedClaimsAreRejected(array $override)
    {
        $user    = $this->makeUser(42, 'correct horse', 1);
        $payload = array_merge(XoopsUserUtility::rememberClaims($user, $this->key->getSigning()), $override);
        $token   = TokenFactory::build($this->key, $payload, 3600);

        $this->assertFalse(XoopsUserUtility::isRememberTokenValidFor($this->decode($token), $user, $this->key->getSigning()));
    }

    /**
     * @return array<string, array>
     */
    public static function malformedClaimProvider()
    {
        return array(
            'pfp is an integer' => array(array('pfp' => 12345)),
            'pfp is an array'   => array(array('pfp' => array('x'))),
            'pfp is empty'      => array(array('pfp' => '')),
            'uid is a string'   => array(array('uid' => '42')),
            'uid is 42.5'       => array(array('uid' => 42.5)),
            'uid is an array'   => array(array('uid' => array(42))),
            'uid is zero'       => array(array('uid' => 0)),
            'uid is negative'   => array(array('uid' => -42)),
        );
    }

    public function testValidClaimsWithoutExpiryAreRejected()
    {
        $user  = $this->makeUser(42, 'correct horse', 1);
        // offset 0: XMF adds no exp claim, so the JWT reader cannot enforce one
        $token = TokenFactory::build($this->key, XoopsUserUtility::rememberClaims($user, $this->key->getSigning()), 0);

        $claims = $this->decode($token);
        $this->assertIsObject($claims);
        $this->assertFalse(isset($claims->exp));
        $this->assertFalse(XoopsUserUtility::isRememberTokenValidFor($claims, $user, $this->key->getSigning()));
    }

    /**
     * @dataProvider malformedHeaderProvider
     *
     * @param array $header JWT header
     */
    public function testMalformedHeaderIsRejectedWithoutEndingTheRequest(array $header)
    {
        $b64   = function ($part) {
            return rtrim(strtr(base64_encode(json_encode($part)), '+/', '-_'), '=');
        };
        $token = $b64($header) . '.' . $b64(array('uid' => 42, 'exp' => time() + 60)) . '.c2ln';

        $this->assertFalse($this->decode($token, E_ALL));
    }

    /**
     * @return array<string, array>
     */
    public static function malformedHeaderProvider()
    {
        return array(
            'kid is an array' => array(array('alg' => 'HS256', 'typ' => 'JWT', 'kid' => array('x'))),
            'alg is an array' => array(array('alg' => array('HS256'), 'typ' => 'JWT')),
            'alg is none'     => array(array('alg' => 'none', 'typ' => 'JWT')),
        );
    }

    public function testReaderRejectsCleanlyUnderAnErrorHandlerThatThrows()
    {
        $other = $this->arrayKey(bin2hex(random_bytes(64)));
        $token = TokenFactory::build($other, array('uid' => 42, 'exp' => time() + 60), 60);

        set_error_handler(array($this, 'throwingHandler'));
        try {
            $claims = XoopsUserUtility::readRememberClaims($this->key, $token);
        } finally {
            restore_error_handler();
        }

        $this->assertFalse($claims);
    }

    public function testEmptyCookieValueIsNotDecoded()
    {
        $this->assertFalse(XoopsUserUtility::readRememberClaims($this->key, ''));
        $this->assertFalse(XoopsUserUtility::readRememberClaims($this->key, null));
    }

    public function testNonObjectInputsAreRejected()
    {
        $user = $this->makeUser(42, 'correct horse', 1);
        $sign = $this->key->getSigning();

        $this->assertFalse(XoopsUserUtility::isRememberTokenValidFor(false, $user, $sign));
        $this->assertFalse(XoopsUserUtility::isRememberTokenValidFor($this->decode($this->issue($user)), null, $sign));
        $this->assertFalse(XoopsUserUtility::isRememberTokenValidFor($this->decode($this->issue($user)), $user, ''));
    }

    public function testFingerprintIsStableAndHex()
    {
        $user = $this->makeUser(42, 'correct horse', 1);
        $a    = XoopsUserUtility::rememberFingerprint($user, $this->key->getSigning());

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $a);
        $this->assertSame($a, XoopsUserUtility::rememberFingerprint($user, $this->key->getSigning()));
    }

    // ------------------------------------------------------------------
    // Key snapshot: damaged contents are replaced once, an unreadable key is left alone
    // ------------------------------------------------------------------

    public function testValidKeyIsReturnedAndNeverReplaced()
    {
        $valid  = bin2hex(random_bytes(64));
        $stored = $this->createMock('Xmf\Key\KeyAbstract');
        $stored->method('getSigning')->willReturn($valid);
        $stored->expects($this->never())->method('kill');
        $stored->expects($this->never())->method('create');

        $key = $this->quietly(function () use ($stored) {
            return XoopsUserUtility::rememberKey($stored);
        });

        $this->assertNotNull($key);
        $this->assertSame($valid, $key->getSigning());
        $this->assertSame(array(), $this->errors);
    }

    /**
     * @dataProvider damagedKeyMaterialProvider
     *
     * @param mixed $material value returned by key storage
     */
    public function testDamagedKeyIsReplacedOnce($material)
    {
        $fresh  = bin2hex(random_bytes(64));
        $stored = $this->createMock('Xmf\Key\KeyAbstract');
        $stored->method('getSigning')->willReturnOnConsecutiveCalls($material, $fresh);
        $stored->expects($this->once())->method('kill');
        $stored->expects($this->once())->method('create');

        $key = $this->quietly(function () use ($stored) {
            return XoopsUserUtility::rememberKey($stored);
        });

        $this->assertNotNull($key);
        $this->assertSame($fresh, $key->getSigning());
        $this->assertCount(1, $this->errors, 'the replacement is reported');
        $this->assertStringContainsString('replaced', $this->errors[0]);
    }

    /**
     * @dataProvider damagedKeyMaterialProvider
     *
     * @param mixed $material value returned by key storage
     */
    public function testKeyThatStaysDamagedAfterReplacementYieldsNoKey($material)
    {
        $stored = $this->createMock('Xmf\Key\KeyAbstract');
        $stored->method('getSigning')->willReturn($material);
        $stored->expects($this->once())->method('kill');
        $stored->expects($this->once())->method('create');

        $this->assertNull($this->quietly(function () use ($stored) {
            return XoopsUserUtility::rememberKey($stored);
        }));
    }

    /**
     * @return array<string, array>
     */
    public static function damagedKeyMaterialProvider()
    {
        return array(
            'empty key file includes as 1' => array(1),
            'cast of that include result'  => array('1'),
            'not hex'                      => array(str_repeat('z', 128)),
            'upper-case hex'               => array(strtoupper(bin2hex(random_bytes(64)))),
            'too short'                    => array(bin2hex(random_bytes(16))),
            'trailing newline'             => array(bin2hex(random_bytes(64)) . "\n"),
            'an array'                     => array(array('x')),
        );
    }

    public function testParseErrorInKeyFileIsReplacedOnce()
    {
        $fresh  = bin2hex(random_bytes(64));
        $calls  = 0;
        $stored = $this->createMock('Xmf\Key\KeyAbstract');
        $stored->method('getSigning')->willReturnCallback(function () use (&$calls, $fresh) {
            if (0 === $calls++) {
                throw new \ParseError('syntax error');
            }

            return $fresh;
        });
        $stored->expects($this->once())->method('kill');

        $key = $this->quietly(function () use ($stored) {
            return XoopsUserUtility::rememberKey($stored);
        });

        $this->assertNotNull($key);
        $this->assertSame($fresh, $key->getSigning());
    }

    public function testUnreadableKeyYieldsNoKeyAndIsNotReplaced()
    {
        // XMF's Basic key casts a failed include (false) to ''
        $stored = $this->createMock('Xmf\Key\KeyAbstract');
        $stored->method('getSigning')->willReturn('');
        $stored->expects($this->never())->method('kill');

        $this->assertNull($this->quietly(function () use ($stored) {
            return XoopsUserUtility::rememberKey($stored);
        }));
        $this->assertCount(1, $this->errors);
    }

    public function testFailingKeyStorageYieldsNoKeyAndIsNotReplaced()
    {
        $stored = $this->createMock('Xmf\Key\KeyAbstract');
        $stored->method('getSigning')->willThrowException(new \RuntimeException('/secret/path/key.php unreadable'));
        $stored->expects($this->never())->method('kill');

        $this->assertNull($this->quietly(function () use ($stored) {
            return XoopsUserUtility::rememberKey($stored);
        }));
        $this->assertCount(1, $this->errors);
        $this->assertStringContainsString('RuntimeException', $this->errors[0]);
        $this->assertStringNotContainsString('/secret/path', $this->errors[0], 'the message is not reported');
    }

    // ------------------------------------------------------------------
    // Key snapshot against real key files
    // ------------------------------------------------------------------

    public function testValidKeyFileIsLeftUntouched()
    {
        $stored   = $this->fileKey();
        $stored->create();
        $file     = $this->keyFile();
        $contents = file_get_contents($file);

        $key = $this->quietly(function () use ($stored) {
            return XoopsUserUtility::rememberKey($stored);
        });

        $this->assertNotNull($key);
        $this->assertSame($contents, file_get_contents($file));
        $this->assertSame(array(), $this->errors);
    }

    /**
     * @dataProvider damagedKeyFileProvider
     *
     * @param string $contents damaged contents of the key file
     */
    public function testDamagedKeyFileIsReplacedWithAValidKey($contents)
    {
        $stored = $this->fileKey();
        file_put_contents($this->keyFile(), $contents);

        $key = $this->quietly(function () use ($stored) {
            return XoopsUserUtility::rememberKey($stored);
        });

        $this->assertNotNull($key);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{128}$/D', $key->getSigning());
        $this->assertSame($key->getSigning(), $stored->getSigning(), 'the new key is stored');
    }

    /**
     * @return array<string, array>
     */
    public static function damagedKeyFileProvider()
    {
        return array(
            'zero bytes'          => array(''),
            'cut after the header' => array("<?php\n//**Warning** modifying this file will break things!\n"),
            'cut inside the key'  => array("<?php\n//**Warning** modifying this file will break things!\nreturn 'ab12"),
            'short key'           => array("<?php\nreturn 'abc123';\n"),
        );
    }

    public function testDamagedKeyFileThatOpcacheHoldsIsReplacedInTheSameRequest()
    {
        $status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
        if (!is_array($status) || empty($status['opcache_enabled'])) {
            $this->markTestSkipped('needs OPcache in this process: run with -d opcache.enable_cli=1');
        }
        $stored = $this->fileKey();
        $file   = $this->keyFile();
        file_put_contents($file, "<?php\nreturn 'abc123';\n");
        // far older than opcache.file_update_protection, so OPcache keeps the compiled copy
        touch($file, time() - 86400);
        clearstatcache();
        // no timestamp check during the test: only the invalidation can drop the damaged copy
        $freq = ini_set('opcache.revalidate_freq', '3600');
        try {
            $this->assertSame('abc123', $stored->getSigning());
            $this->assertTrue(opcache_is_script_cached(realpath($file)), 'OPcache holds the damaged key');

            $key = $this->quietly(function () use ($stored) {
                return XoopsUserUtility::rememberKey($stored);
            });
        } finally {
            ini_set('opcache.revalidate_freq', (string) $freq);
        }

        $this->assertNotNull($key, 'the replacement is read back in the same request');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{128}$/D', $key->getSigning());
    }

    public function testKeySavedOverACopyThatOpcacheHoldsIsReadBack()
    {
        $status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
        if (!is_array($status) || empty($status['opcache_enabled'])) {
            $this->markTestSkipped('needs OPcache in this process: run with -d opcache.enable_cli=1');
        }
        $this->fileKey();
        $storage = XoopsUserUtility::rememberKeyStorage($this->keyDir, 'test');
        $file    = $this->keyFile();
        $storage->save('rememberme', str_repeat('a', 128));
        // far older than opcache.file_update_protection, so OPcache keeps the compiled copy
        touch($file, time() - 86400);
        clearstatcache();
        $freq = ini_set('opcache.revalidate_freq', '3600');
        try {
            $this->assertSame(str_repeat('a', 128), $storage->fetch('rememberme'));
            $this->assertTrue(opcache_is_script_cached(realpath($file)), 'OPcache holds the old key');
            // a key rotated by deleting the file outside XOOPS is written over the cached copy
            $storage->save('rememberme', str_repeat('b', 128));
            $this->assertSame(str_repeat('b', 128), $storage->fetch('rememberme'));
        } finally {
            ini_set('opcache.revalidate_freq', (string) $freq);
        }
    }

    public function testKeyFileWithoutItsOpeningTagIsReplacedWithoutPrintingTheKey()
    {
        $stored = $this->fileKey();
        $old    = bin2hex(random_bytes(64));
        file_put_contents($this->keyFile(), "return '" . $old . "';\n");

        // beStrictAboutOutputDuringTests marks this test risky if anything reaches the output
        $key = $this->quietly(function () use ($stored) {
            return XoopsUserUtility::rememberKey($stored);
        });

        $this->assertNotNull($key);
        $this->assertNotSame($old, $key->getSigning());
    }

    public function testDamagedKeyFileUnderAThrowingErrorHandlerIsReplacedWithoutThrowing()
    {
        $stored = $this->fileKey();
        file_put_contents($this->keyFile(), '');

        set_error_handler(array($this, 'throwingHandler'));
        try {
            $key = XoopsUserUtility::rememberKey($stored);
        } finally {
            restore_error_handler();
        }

        $this->assertNotNull($key);
    }

    public function testMissingKeyFolderUnderAThrowingErrorHandlerYieldsNoKeyWithoutThrowing()
    {
        // nothing can be written or read; every warning must stay contained
        $stored = new Basic(new FileStorage(sys_get_temp_dir() . '/xoops-no-such-dir-' . bin2hex(random_bytes(6)), 'test'), 'rememberme');

        set_error_handler(array($this, 'throwingHandler'));
        try {
            $key = XoopsUserUtility::rememberKey($stored);
        } finally {
            restore_error_handler();
        }

        $this->assertNull($key);
    }

    public function testKeyWarningsCarryNoFilesystemPath()
    {
        // including the missing key file raises a warning that names the full path
        $dir    = sys_get_temp_dir() . '/xoops-no-such-dir-' . bin2hex(random_bytes(6));
        $stored = new Basic(new FileStorage($dir, 'test'), 'rememberme');

        $key = $this->quietly(function () use ($stored) {
            return XoopsUserUtility::rememberKey($stored);
        });

        $this->assertNull($key);
        $this->assertCount(1, $this->errors, 'only the contained report reaches the site handler');
        $this->assertStringNotContainsString(basename($dir), $this->errors[0]);
    }

    public function testUnreadableKeyFileIsNotReplaced()
    {
        if ('\\' === DIRECTORY_SEPARATOR || (function_exists('posix_geteuid') && 0 === posix_geteuid())) {
            $this->markTestSkipped('needs POSIX file permissions and a non-root user');
        }
        $stored = $this->fileKey();
        $stored->create();
        $file     = $this->keyFile();
        $contents = file_get_contents($file);
        chmod($file, 0);

        $key = $this->quietly(function () use ($stored) {
            return XoopsUserUtility::rememberKey($stored);
        });
        chmod($file, 0600);

        $this->assertNull($key);
        $this->assertSame($contents, file_get_contents($file), 'a key that cannot be read is not deleted');
    }

    // ------------------------------------------------------------------
    // Restore: the three outcomes common.php acts on
    // ------------------------------------------------------------------

    public function testRememberedUserReturnsTheAccountForAValidCookie()
    {
        $user = $this->makeUser(42, 'correct horse', 1);

        $this->assertSame($user, XoopsUserUtility::rememberedUser($this->issue($user), $this->members(array(42 => $user)), $this->key));
    }

    public function testRememberedUserRefusesARejectedCookie()
    {
        $user  = $this->makeUser(42, 'correct horse', 1);
        $token = $this->issue($user);
        $user->setVar('pass', password_hash('battery staple', PASSWORD_DEFAULT));

        $this->assertFalse($this->quietly(function () use ($token, $user) {
            return XoopsUserUtility::rememberedUser($token, $this->members(array(42 => $user)), $this->key);
        }));
    }

    public function testRememberedUserRefusesACookieForAMissingAccount()
    {
        $user  = $this->makeUser(42, 'correct horse', 1);
        $token = $this->issue($user);

        $this->assertFalse(XoopsUserUtility::rememberedUser($token, $this->members(array()), $this->key));
    }

    public function testRememberedUserRefusesAGarbageOrEmptyCookie()
    {
        $members = $this->members(array());

        $this->assertFalse($this->quietly(function () use ($members) {
            return XoopsUserUtility::rememberedUser('not-a-token', $members, $this->key);
        }));
        $this->assertFalse(XoopsUserUtility::rememberedUser('', $members, $this->key));
        // a cookie sent as name[]=... arrives as an array
        $this->assertFalse(XoopsUserUtility::rememberedUser(array('x'), $members, $this->key));
    }

    public function testRememberedUserKeepsTheCookieWhenNoKeyIsAvailable()
    {
        $user    = $this->makeUser(42, 'correct horse', 1);
        $token   = $this->issue($user);
        $members = $this->members(array(42 => $user));
        // empty storage: Basic::getSigning() reads ''
        $missing = new Basic(new ArrayStorage(), 'rememberme');

        $this->assertNull($this->quietly(function () use ($token, $members, $missing) {
            return XoopsUserUtility::rememberedUser($token, $members, $missing);
        }));
    }

    // ------------------------------------------------------------------
    // Sign-in
    // ------------------------------------------------------------------

    public function testLoginIssuesACookieThatRestores()
    {
        $user  = $this->makeUser(42, 'correct horse', 1);
        $token = XoopsUserUtility::rememberLogin($user, true, $this->users(array(42 => $user)), $this->key);

        $this->assertNotSame('', $token);
        $this->assertSame($user, XoopsUserUtility::rememberedUser($token, $this->members(array(42 => $user)), $this->key));
    }

    public function testLoginIssuesACookieFromTheStoredAccountWhenItsHashIsTheVerifiedOne()
    {
        // sign-in rehashed the password and saved it: a fresh read returns another object with the same hash
        $signedIn = $this->makeUser(42, 'correct horse', 1);
        $saved    = clone $signedIn;

        $token = XoopsUserUtility::rememberLogin($signedIn, true, $this->users(array(42 => $saved)), $this->key);

        $this->assertSame($saved, XoopsUserUtility::rememberedUser($token, $this->members(array(42 => $saved)), $this->key));
    }

    public function testLoginIssuesNothingWhenSavingARehashFailed()
    {
        $saved    = $this->makeUser(42, 'correct horse', 1);
        // sign-in rehashed the password on the object, and saving the new hash failed
        $signedIn = clone $saved;
        $signedIn->setVar('pass', password_hash('correct horse', PASSWORD_DEFAULT));

        $this->assertSame('', XoopsUserUtility::rememberLogin($signedIn, true, $this->users(array(42 => $saved)), $this->key));
    }

    public function testLoginIssuesNothingWhenThePasswordChangedDuringSignIn()
    {
        $signedIn = $this->makeUser(42, 'old password', 1);
        // a password reset completed between authentication and the cookie
        $saved = clone $signedIn;
        $saved->setVar('pass', password_hash('new password', PASSWORD_DEFAULT));

        $this->assertSame('', XoopsUserUtility::rememberLogin($signedIn, true, $this->users(array(42 => $saved)), $this->key));
    }

    public function testLoginWithoutRememberMeIssuesNothing()
    {
        $user = $this->makeUser(42, 'correct horse', 1);

        $this->assertSame('', XoopsUserUtility::rememberLogin($user, false, $this->users(array(42 => $user)), $this->key));
    }

    public function testLoginIssuesNothingWhenTheStoredAccountCannotBeRead()
    {
        $user = $this->makeUser(42, 'correct horse', 1);

        $this->assertSame('', XoopsUserUtility::rememberLogin($user, true, $this->users(array()), $this->key));
    }

    public function testLoginIssuesNothingWhenNoKeyIsAvailable()
    {
        $user    = $this->makeUser(42, 'correct horse', 1);
        $missing = new Basic(new ArrayStorage(), 'rememberme');

        $this->assertSame('', $this->quietly(function () use ($user, $missing) {
            return XoopsUserUtility::rememberLogin($user, true, $this->users(array(42 => $user)), $missing);
        }));
    }

    public function testLoginIssuesNothingWhenTheFeatureIsDisabled()
    {
        $GLOBALS['xoopsConfig']['usercookie'] = '';
        $user = $this->makeUser(42, 'correct horse', 1);

        $this->assertSame('', XoopsUserUtility::rememberLogin($user, true, $this->users(array(42 => $user)), $this->key));
    }

    /**
     * A separate process has sent no output yet, so xoops_setcookie() really calls setcookie().
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testClearingTheCookieWithTheFeatureDisabledDoesNotThrow()
    {
        $this->assertFalse(headers_sent(), 'setcookie() must be reachable for this test to mean anything');
        // setcookie() raises a ValueError for an empty name on PHP 8 and a warning on PHP 7
        $GLOBALS['xoopsConfig']['usercookie'] = '';

        XoopsUserUtility::clearRememberCookie();

        $this->addToAssertionCount(1);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Error handler that turns every error into an exception, like some error screens do.
     *
     * @param int    $errno
     * @param string $errstr
     *
     * @return bool
     * @throws \ErrorException always
     */
    public function throwingHandler($errno, $errstr)
    {
        throw new \ErrorException($errstr, 0, $errno);
    }

    /**
     * Run a callable while recording, not displaying, the errors it raises.
     *
     * @param callable $callable
     * @param int      $levels
     *
     * @return mixed what the callable returned
     */
    private function quietly($callable, $levels = E_ALL)
    {
        $errors = &$this->errors;
        set_error_handler(function ($errno, $errstr) use (&$errors) {
            $errors[] = $errstr;

            return true;
        }, $levels);
        try {
            return $callable();
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @param int    $uid
     * @param string $password
     * @param int    $level
     *
     * @return XoopsUser
     */
    private function makeUser($uid, $password, $level)
    {
        $user = new XoopsUser();
        $user->setVar('uid', $uid);
        $user->setVar('uname', 'user' . $uid);
        $user->setVar('pass', password_hash($password, PASSWORD_DEFAULT));
        $user->setVar('level', $level);

        return $user;
    }

    /**
     * @param string $signing
     *
     * @return Basic
     */
    private function arrayKey($signing)
    {
        $storage = new ArrayStorage();
        $storage->save('rememberme', $signing);

        return new Basic($storage, 'rememberme');
    }

    /**
     * A key in a fresh temporary folder, stored the way the site stores it.
     *
     * @return Basic
     */
    private function fileKey()
    {
        $this->keyDir = sys_get_temp_dir() . '/xoops-remember-' . bin2hex(random_bytes(6));
        mkdir($this->keyDir, 0700);

        return new Basic(XoopsUserUtility::rememberKeyStorage($this->keyDir, 'test'), 'rememberme');
    }

    /**
     * @return string path of the key file of fileKey()
     */
    private function keyFile()
    {
        return $this->keyDir . '/test-key-rememberme.php';
    }

    /**
     * Member handler stand-in: getUser() as common.php calls it.
     *
     * @param array<int, XoopsUser> $users
     *
     * @return object
     */
    private function members(array $users)
    {
        return new class($users) {
            private $users;

            public function __construct(array $users)
            {
                $this->users = $users;
            }

            public function getUser($uid)
            {
                return isset($this->users[$uid]) ? $this->users[$uid] : false;
            }
        };
    }

    /**
     * User handler stand-in: get() as rememberLogin() calls it.
     *
     * @param array<int, XoopsUser> $users
     *
     * @return object
     */
    private function users(array $users)
    {
        return new class($users) {
            private $users;

            public function __construct(array $users)
            {
                $this->users = $users;
            }

            public function get($uid)
            {
                return isset($this->users[$uid]) ? $this->users[$uid] : null;
            }
        };
    }

    /**
     * Issue a token exactly as setRememberCookie() does.
     *
     * @param XoopsUser $user
     *
     * @return string
     */
    private function issue(XoopsUser $user)
    {
        return TokenFactory::build(
            $this->key,
            XoopsUserUtility::rememberClaims($user, $this->key->getSigning()),
            XoopsUserUtility::REMEMBER_LIFETIME
        );
    }

    /**
     * Decode through the production reader, recording the notice XMF raises on a failed verification.
     *
     * @param string $token
     * @param int    $levels error levels to record
     *
     * @return object|false
     */
    private function decode($token, $levels = E_USER_NOTICE)
    {
        return $this->quietly(function () use ($token) {
            return XoopsUserUtility::readRememberClaims($this->key, $token);
        }, $levels);
    }
}
