<?php

namespace xoopsinclude;

use PHPUnit\Framework\TestCase;

/**
 * The pages that sign in, restore and sign out go through XoopsUserUtility.
 *
 * common.php and the logout controllers cannot run without a database and a
 * session, so this checks their source. The decisions themselves are tested
 * in XoopsUserUtilityRememberTest.
 *
 * @coversNothing
 */
class RememberMeWiringTest extends TestCase
{
    public function testNoUnboundTokenIsIssuedOrReadAnywhere()
    {
        $offenders = array();
        $iterator  = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(XOOPS_ROOT_PATH, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $path = str_replace('\\', '/', $file->getPathname());
            if ('php' !== $file->getExtension() || false !== strpos($path, '/class/libraries/')) {
                continue;
            }
            $source = file_get_contents($path);
            if (preg_match('/Token(Factory::build|Reader::fromCookie)\(\s*[\'"]rememberme[\'"]/', $source)) {
                $offenders[] = substr($path, strlen(XOOPS_ROOT_PATH));
            }
        }

        $this->assertSame(array(), $offenders, 'remember-me tokens are built and read only through XoopsUserUtility');
    }

    public function testSignInIssuesTheCookieThroughTheUtility()
    {
        $source = $this->source('include/checklogin.php');

        $this->assertStringContainsString('XoopsUserUtility::rememberLogin($user, !empty($rememberme))', $source);
    }

    public function testRestoreActsOnAllThreeOutcomes()
    {
        $source = $this->source('include/common.php');

        $this->assertStringContainsString('XoopsUserUtility::rememberedUser($rememberToken, $member_handler)', $source);
        // the raw cookie: a string filter would convert an array cookie with a notice before the type check
        $this->assertStringContainsString('$rememberToken = $_COOKIE[$GLOBALS[\'xoopsConfig\'][\'usercookie\']];', $source);
        $this->assertStringContainsString('if (null !== $rememberToken) {', $source);
        $this->assertMatchesRegularExpression('/if \(false === \$rememberUser\) \{\s*XoopsUserUtility::clearRememberCookie\(\);/', $source);
        $this->assertStringContainsString('$sess_handler->regenerate_id(true) && \'\' !== session_id() && session_id() !== $rememberOldId', $source);
        $this->assertMatchesRegularExpression('/\$_SESSION\s*= array\(\);\s*\$_SESSION\[\'xoopsUserId\'\]\s*= \(int\) \$rememberUser/', $source);
    }

    public function testEstablishedSessionOfAnInactiveAccountIsEnded()
    {
        $this->assertStringContainsString(
            'if (!is_object($xoopsUser) || !$xoopsUser->isActive()) {',
            $this->source('include/common.php')
        );
    }

    /**
     * @dataProvider logoutControllerProvider
     *
     * @param string $file
     */
    public function testLogoutClearsTheCookieThroughTheUtility($file)
    {
        $source = $this->source($file);
        $start  = strpos($source, "if (\$op === 'logout') {");
        $this->assertNotFalse($start);
        $block = substr($source, $start, strpos($source, 'redirect_header(', $start) - $start);

        $this->assertStringContainsString('XoopsUserUtility::clearRememberCookie();', $block);
        $this->assertStringNotContainsString('xoops_setcookie(', $block);
    }

    public function testSiteKeyIsBuiltOnTheStorageThatDropsTheOpcacheCopy()
    {
        $this->assertStringContainsString(
            'KeyFactory::build(self::REMEMBER_KEY_NAME, static::rememberKeyStorage())',
            $this->source('class/userutility.php')
        );
    }

    /**
     * @return array<string, array>
     */
    public static function logoutControllerProvider()
    {
        return array(
            'user.php'                 => array('user.php'),
            'modules/profile/user.php' => array('modules/profile/user.php'),
        );
    }

    /**
     * @param string $relative path below htdocs
     *
     * @return string
     */
    private function source($relative)
    {
        return str_replace("\r\n", "\n", file_get_contents(XOOPS_ROOT_PATH . '/' . $relative));
    }
}
