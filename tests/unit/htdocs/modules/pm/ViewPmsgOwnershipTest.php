<?php

namespace xoopsmodules\pm;

use PHPUnit\Framework\TestCase;

/**
 * viewpmsg.php changes a message's folder flags only for the user it belongs to.
 *
 * The page cannot run without a database and a session, so this checks its
 * source: every call that sets a recipient flag (setTosave, setTodelete) sits
 * under a condition on to_userid, every call that sets a sender flag
 * (setFromsave, setFromdelete) under one on from_userid, and every message
 * loaded by number is checked to exist before it is used.
 *
 * @coversNothing
 */
class ViewPmsgOwnershipTest extends TestCase
{
    /**
     * @dataProvider flagSetterProvider
     *
     * @param string $setter
     * @param string $ownerField
     */
    public function testEveryFlagChangeIsGuardedByTheOwnerOfThatSide($setter, $ownerField)
    {
        $lines = explode("\n", $this->source());
        $calls = 0;
        foreach ($lines as $number => $line) {
            if (false === strpos($line, '$pm_handler->' . $setter . '(')) {
                continue;
            }
            ++$calls;
            $ownerCheck = "getVar('" . $ownerField . "') == \$GLOBALS['xoopsUser']->getVar('uid')";
            $guarded    = false;
            foreach ($this->enclosingConditions($lines, $number) as $condition) {
                // the owner check must be required, not one alternative of an "or"
                $guarded = $guarded || (false !== strpos($condition, $ownerCheck) && !preg_match('/\|\||\bor\b|\bxor\b/i', $condition));
            }
            $this->assertTrue($guarded, sprintf('line %d: %s() must be guarded by %s', $number + 1, $setter, $ownerField));
        }
        $this->assertGreaterThan(0, $calls, $setter . '() is no longer called; update this test');
    }

    /**
     * @return array
     */
    public function flagSetterProvider()
    {
        return array(
            'setTosave'     => array('setTosave', 'to_userid'),
            'setTodelete'   => array('setTodelete', 'to_userid'),
            'setFromsave'   => array('setFromsave', 'from_userid'),
            'setFromdelete' => array('setFromdelete', 'from_userid'),
        );
    }

    public function testMovingToTheSavedFolderMatchesTheFolderToTheOwner()
    {
        $source = $this->source();

        $this->assertStringContainsString(
            "if (\$op === 'in' && \$pm->getVar('to_userid') == \$GLOBALS['xoopsUser']->getVar('uid')) {\n                    \$pm_handler->setTosave(\$pm);",
            $source
        );
        $this->assertStringContainsString(
            "} elseif (\$op === 'out' && \$pm->getVar('from_userid') == \$GLOBALS['xoopsUser']->getVar('uid')) {\n                    \$pm_handler->setFromsave(\$pm);",
            $source
        );
    }

    public function testEveryMessageLoadedByNumberIsCheckedBeforeUse()
    {
        $source = $this->source();
        $loads  = preg_match_all('/\$pm = \$pm_handler->get\([^)]*\);/', $source);
        $guards = preg_match_all('/\$pm = \$pm_handler->get\([^)]*\);\s*if \(!is_object\(\$pm\)\) \{\s*continue;\s*\}/', $source);

        $this->assertGreaterThan(0, $loads);
        $this->assertSame($loads, $guards, 'a message number that does not exist must be skipped, not used');
    }

    /**
     * The conditions of every if/elseif block that is open at line $number, innermost first.
     *
     * Walks the source backwards brace by brace; an opening brace met at depth 0
     * opens a block that contains the line. Blocks other than if/elseif (for,
     * foreach, else) contribute no condition.
     *
     * @param string[] $lines
     * @param int      $number
     *
     * @return string[]
     */
    private function enclosingConditions(array $lines, $number)
    {
        $conditions = array();
        $depth      = 0;
        for ($i = $number - 1; $i >= 0; --$i) {
            for ($c = strlen($lines[$i]) - 1; $c >= 0; --$c) {
                $char = $lines[$i][$c];
                if ('}' === $char) {
                    ++$depth;
                } elseif ('{' === $char && $depth > 0) {
                    --$depth;
                } elseif ('{' === $char) {
                    if (preg_match('/\b(?:else)?if \((.*)\) $/', substr($lines[$i], 0, $c), $match)) {
                        $conditions[] = $match[1];
                    }
                }
            }
        }

        return $conditions;
    }

    /**
     * @return string
     */
    private function source()
    {
        return str_replace("\r\n", "\n", file_get_contents(XOOPS_ROOT_PATH . '/modules/pm/viewpmsg.php'));
    }
}
