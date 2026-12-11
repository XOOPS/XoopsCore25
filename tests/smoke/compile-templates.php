<?php
/**
 * Compiles every shipped Smarty template with the site's own XoopsTpl.
 *
 * The smoke runner copies this file into the disposable site and requests it,
 * so the XOOPS plugins, delimiters and error handler are those of a real page:
 * compile errors come back in the JSON answer, deprecations reach the error log.
 * Templates under modules/<dir>/templates, themes and modules/system/themes are
 * compiled; nothing is rendered.
 */

include_once __DIR__ . '/mainfile.php';
require_once XOOPS_ROOT_PATH . '/class/template.php';

$xoopsLogger->activated = false;
$tpl                    = new XoopsTpl();
$tpl->force_compile     = true;
$tpl->setCompileDir(XOOPS_VAR_PATH . '/caches/smarty_compile');

$roots = array(XOOPS_ROOT_PATH . '/themes', XOOPS_ROOT_PATH . '/modules');
$compiled = 0;
$failed   = array();
foreach ($roots as $root) {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $path = str_replace('\\', '/', $file->getPathname());
        if (!preg_match('/\.(tpl|html)$/', $path)) {
            continue;
        }
        // Module templates live in a templates folder; theme folders hold nothing else.
        if (strpos($path, XOOPS_ROOT_PATH . '/modules/') === 0 && strpos($path, '/templates/') === false && strpos($path, '/themes/') === false) {
            continue;
        }
        try {
            $template = $tpl->createTemplate('file:' . $path);
            $template->compileTemplateSource();
            ++$compiled;
        } catch (Throwable $e) {
            $failed[] = substr($path, strlen(XOOPS_ROOT_PATH)) . ': ' . get_class($e) . ': ' . $e->getMessage();
        }
    }
}

// A template set cloned before the Smarty 4 move keeps the image manager's old
// {php} block in the database; XoopsTpl must still render it (block as in 2.5.11.4).
$legacy = <<<'TPL'
<head>
    <{php}>
        $language = $GLOBALS['xoopsConfig']['language'];
        if(file_exists(XOOPS_ROOT_PATH.'/language/'.$language.'/style.css')){
        echo "
        <link rel=\"stylesheet\" type=\"text/css\" media=\"all\" href=\"language/$language/style.css\">
        ";
        }
    <{/php}>
</head>
TPL;
try {
    $tpl->assign('language_stylesheet_url', 'smoke-language.css');
    $html = $tpl->fetch('string:' . $legacy);
    if (strpos($html, 'href="smoke-language.css"') === false || strpos($html, 'php') !== false) {
        $failed[] = 'legacy image manager {php} block rendered as: ' . trim($html);
    }
    ++$compiled;
} catch (Throwable $e) {
    $failed[] = 'legacy image manager {php} block: ' . get_class($e) . ': ' . $e->getMessage();
}

header('Content-Type: application/json');
echo json_encode(array('compiled' => $compiled, 'failed' => $failed));
