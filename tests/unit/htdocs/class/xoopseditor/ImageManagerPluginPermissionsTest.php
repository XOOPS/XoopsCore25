<?php

namespace xoopsclass\xoopseditor;

use PHPUnit\Framework\TestCase;

/**
 * The TinyMCE image manager plugins check category rights, not only the token.
 *
 * The plugins are procedural pages that need a database, a session and a
 * signed-in user, so this checks their source: each changing operation is
 * gated before it acts, and only the form's own fields are read from POST.
 *
 * @coversNothing
 */
class ImageManagerPluginPermissionsTest extends TestCase
{
    const TINYMCE3 = 'class/xoopseditor/tinymce/tinymce/jscripts/tiny_mce/plugins/xoopsimagemanager/xoopsimagebrowser.php';
    const TINYMCE5 = 'class/xoopseditor/tinymce5/tinymce5/jscripts/tiny_mce/plugins/xoopsimagemanager/xoopsimagemanager.php';

    /** @return array<string, array{string}> */
    public function pluginCopies()
    {
        return array(
            'tinymce3' => array(self::TINYMCE3),
            'tinymce5' => array(self::TINYMCE5),
        );
    }

    /**
     * @dataProvider pluginCopies
     */
    public function testPostIsNotCopiedIntoVariablesByName($path)
    {
        $source = $this->source($path);

        $this->assertStringNotContainsString('foreach ($_POST as', $source);
        $this->assertStringNotContainsString('${$k}', $source);
        $this->assertStringContainsString("\$imgcat_name      = \$_POST['imgcat_name'] ?? null;", $source);
    }

    /**
     * @dataProvider pluginCopies
     */
    public function testCategoryOperationsRequireTheImageAdminRight($path)
    {
        $source = $this->source($path);
        $gate   = "if (!\$isadmin) {\n            redirect_header(\$current_file . '?target=' . \$target, 3, _NOPERM);";

        foreach (array("\$op === 'addcat'", "\$op === 'updatecat'", "\$op === 'delcat'", "\$op === 'delcatok'") as $operation) {
            $this->assertStringContainsString($gate, $this->branch($source, $operation, '$GLOBALS[\'xoopsSecurity\']', 'xoops_header()'), $operation);
        }
        $this->assertStringContainsString(
            "if (!\$isadmin) {\n        redirect_header(\$current_file . '?target=' . \$target, 3, _NOPERM);",
            $this->branch($source, "if (\$op === 'editcat') {", '$imgcat_handler = xoops_getHandler')
        );
    }

    /**
     * @dataProvider pluginCopies
     */
    public function testUploadRequiresWriteAccessToTheSelectedCategory($path)
    {
        $branch = $this->branch($this->source($path), "'addfile'", "include_once XOOPS_ROOT_PATH . '/class/uploader.php';");

        $this->assertStringContainsString("!\$gperm_handler->checkRight('imgcat_write', (int)\$imgcat->getVar('imgcat_id'), \$groups)", $branch);
        $this->assertStringContainsString('_NOPERM', $branch);
    }

    /**
     * @dataProvider pluginCopies
     */
    public function testDeleteAuthorizesAgainstTheImagesOwnCategory($path)
    {
        $branch = $this->branch($this->source($path), "\$op === 'delfileok'", '$image_handler->delete($image)');

        $this->assertStringContainsString("\$imageCategory = (int)\$image->getVar('imgcat_id');", $branch);
        // a right on category 0 matches any category, so an image without one is refused
        $this->assertStringContainsString("if (!\$isadmin && (\$imageCategory <= 0 || !\$gperm_handler->checkRight('imgcat_write', \$imageCategory, \$groups))) {", $branch);
        $this->assertStringContainsString('_NOPERM', $branch);
    }

    /**
     * @dataProvider pluginCopies
     */
    public function testCategoryDeletionReportsWithDefinedNames($path)
    {
        $source = $this->source($path);

        // the _MD_ delete messages are defined nowhere (a fatal error on PHP 8)
        $this->assertDoesNotMatchRegularExpression('/\b_MD_(RUDELIMGCAT|RUDELIMG|SCATDELNG|FAILDELCAT|FAILDEL|FAILUNLINK)\b/', $source);
        $branch = $this->branch($source, "\$op === 'delcatok'", 'Delete categorie - end', '_AM_SYSTEM_DBUPDATED);');
        $this->assertStringContainsString("xoops_error(implode('<br>', \$errors))", $branch);
    }

    /**
     * @dataProvider pluginCopies
     */
    public function testListingRequiresReadAccessToTheCategoryShown($path)
    {
        $source = $this->source($path);
        // The listing is the last "listimg" test in the file; an earlier one only prints a heading.
        $start = strrpos($source, "if (\$op === 'listimg') {");
        $this->assertNotFalse($start);
        $branch = substr($source, $start, strpos($source, '$imgcat_handler = xoops_getHandler', $start) - $start);

        $this->assertStringContainsString("!\$gperm_handler->checkRight('imgcat_read', \$imgcat_id, \$groups)", $branch);
    }

    public function testSavingImagesRequiresWriteAccessToTheirCategoryAndTheChosenOne()
    {
        $source = $this->source(self::TINYMCE3);
        $branch = $this->branch($source, "\$op === 'save'", '$image_handler->insert($image)');

        $this->assertStringContainsString("!\$gperm_handler->checkRight('imgcat_write', \$current, \$groups)", $branch);
        $this->assertStringContainsString("!\$gperm_handler->checkRight('imgcat_write', \$destination, \$groups)", $branch);
        $this->assertStringContainsString("\$image->setVar('imgcat_id', \$destination);", $branch);
        // both categories exist (a right on category 0 matches any category) and
        // store images the same way, for administrators too
        $this->assertStringContainsString("\$toCat       = \$destination > 0 ? \$imgcat_handler->get(\$destination) : null;", $branch);
        $this->assertStringContainsString("if (!is_object(\$fromCat) || !is_object(\$toCat)\n                    || \$fromCat->getVar('imgcat_storetype') !== \$toCat->getVar('imgcat_storetype')\n                    || (!\$isadmin && ", $branch);
        // the per-image category list survives the cast that every other operation gets
        $this->assertStringContainsString("if (isset(\$imgcat_id) && !(\$op === 'save' && is_array(\$imgcat_id))) {", $source);
    }

    public function testListingReadsTheSizeOfADatabaseImageFromItsBytes()
    {
        // a request from the server to image.php is anonymous, and gets the blank
        // image of a category Anonymous may not read
        $branch = $this->branch($this->source(self::TINYMCE3), "if (\$op === 'listimg')", 'XoopsPageNav');

        $this->assertStringNotContainsString('getimagesize($image_src)', $branch);
        // one image's data at a time, not twenty in one result
        $this->assertStringContainsString('$images = $image_handler->getObjects($criteria, true, false);', $branch);
        $this->assertStringContainsString('$withBody   = $image_handler->get($i, true);', $branch);
        $this->assertStringContainsString("\$image_size = is_object(\$withBody) ? getimagesizefromstring((string)\$withBody->getVar('image_body', 'n')) : false;", $branch);
    }

    public function testSaveFormAlwaysOffersTheCurrentCategory()
    {
        // a category missing from the list would be replaced by the first one on save
        $branch = $this->branch($this->source(self::TINYMCE3), "if (\$op === 'listimg')", 'XoopsPageNav');

        $this->assertStringContainsString("\$list = \$imgcat_handler->getList(\$isadmin ? array() : \$groups, \$isadmin ? null : 'imgcat_write', null, \$imagecategory->getVar('imgcat_storetype'));", $branch);
        $this->assertStringContainsString("\$list[\$imagecategory->getVar('imgcat_id')] = \$imagecategory->getVar('imgcat_name');", $branch);
    }

    public function testTinymce5FormsReadTheIdsTheyPost()
    {
        $source = $this->source(self::TINYMCE5);

        $this->assertStringContainsString("\$imgcat_id = Request::hasVar('imgcat_id', 'POST') ? Request::getInt('imgcat_id', 0, 'POST') : Request::getInt('imgcat_id', 0, 'GET');", $source);
        $this->assertStringContainsString("\$image_id  = Request::hasVar('image_id', 'POST') ? Request::getInt('image_id', 0, 'POST') : Request::getInt('image_id', 0, 'GET');", $source);
    }

    /**
     * @param string $path file under htdocs
     *
     * @return string
     */
    private function source($path)
    {
        $source = file_get_contents(XOOPS_ROOT_PATH . '/' . $path);
        $this->assertIsString($source, $path);

        return str_replace("\r\n", "\n", $source);
    }

    /**
     * The source from a marker to the first of the end markers after it.
     *
     * @param string $source
     * @param string $from
     * @param string ...$to
     *
     * @return string
     */
    private function branch($source, $from, ...$to)
    {
        $start = strpos($source, $from);
        $this->assertNotFalse($start, "start marker not found: $from");
        $end = false;
        foreach ($to as $marker) {
            $found = strpos($source, $marker, $start + strlen($from));
            if (false !== $found && (false === $end || $found < $end)) {
                $end = $found;
            }
        }
        $this->assertNotFalse($end, 'end marker not found after ' . $from);

        return substr($source, $start, $end - $start);
    }
}
