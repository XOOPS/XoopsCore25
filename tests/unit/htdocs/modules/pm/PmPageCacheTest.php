<?php

namespace xoopsmodules\pm;

use PHPUnit\Framework\TestCase;

/**
 * The PM pages that list or show a member's mail are never page-cached.
 *
 * The page cache is keyed on the address and the visitor's groups, not on the
 * visitor, so a cached readpmsg.php?start=N would show one member's message to
 * every other member of the same groups. The pages cannot run without a
 * database and a session, so this checks their source.
 *
 * @coversNothing
 */
class PmPageCacheTest extends TestCase
{
    public function testReadPageDisablesTheModuleCacheBeforeTheHeader()
    {
        $source = file_get_contents(XOOPS_ROOT_PATH . '/modules/pm/readpmsg.php');
        $off    = strpos($source, "\$GLOBALS['xoopsConfig']['module_cache'][\$GLOBALS['xoopsModule']->getVar('mid')] = 0;");
        $header = strpos($source, "include \$GLOBALS['xoops']->path('header.php');");

        $this->assertNotFalse($off, 'readpmsg.php must turn the module cache off');
        $this->assertNotFalse($header);
        $this->assertLessThan($header, $off, 'the cache must be turned off before header.php reads it');
    }

    public function testListPageDisablesTheModuleCacheBeforeTheHeader()
    {
        $source = file_get_contents(XOOPS_ROOT_PATH . '/modules/pm/viewpmsg.php');
        $off    = strpos($source, "\$xoopsConfig['module_cache']  = 0;");
        $header = strpos($source, "include \$GLOBALS['xoops']->path('header.php');");

        $this->assertNotFalse($off, 'viewpmsg.php must turn the module cache off');
        $this->assertNotFalse($header);
        $this->assertLessThan($header, $off, 'the cache must be turned off before header.php reads it');
    }
}
