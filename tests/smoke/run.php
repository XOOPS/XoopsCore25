<?php
/**
 * Site smoke run: installs a disposable site with the real wizard, then
 * visits the main front-end and administration pages as a guest and as the
 * administrator, and fails on any PHP error, warning, notice or deprecation
 *
 * Usage (one PHP version per run; the server runs under the same binary):
 *
 *     XOOPS25_SMOKE_DATABASE=xoops25_smoke php tests/smoke/run.php
 *
 * Environment: XOOPS25_SMOKE_DATABASE (required, a disposable database),
 * XOOPS25_SMOKE_HOST, XOOPS25_SMOKE_PORT, XOOPS25_SMOKE_USER,
 * XOOPS25_SMOKE_PASSWORD, XOOPS25_SMOKE_KEEP (keep the temporary site),
 * XOOPS25_SMOKE_HTML (a directory: save each page's normalized HTML there).
 *
 * You may not change or alter any portion of this comment or credits
 * of supporting developers from this source code or any supporting source code
 * which is considered copyrighted (c) material of the original comment or credit authors.
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 *
 * @copyright (c) 2000-2026 XOOPS Project (https://xoops.org)
 * @license   GNU GPL 2 (https://www.gnu.org/licenses/gpl-2.0.html)
 * @package   core
 * @since     2.5.11.5
 */

if (!getenv('XOOPS25_SMOKE_DATABASE')) {
    echo "SKIP: set XOOPS25_SMOKE_DATABASE to an explicitly disposable database.\n";
    exit(0);
}
require_once __DIR__ . '/SmokeSite.php';

/** Text that means a page failed even when PHP logged nothing. */
const SMOKE_FAILURE_MARKERS = array(
    'Fatal error', 'XOOPS fatal error', 'This page cannot be displayed due to an internal error',
    'SmartyException', 'SmartyCompilerException', 'Syntax error in template', 'Unable to load template',
    '<{php}>', '{php}', 'Uncaught ',
);

/**
 * @param SmokeSite            $site
 * @param string               $label
 * @param string               $path
 * @param array<string,string> $jar
 * @param array<int,string>    $failures
 * @param string|null          $expect   text the page must contain
 *
 * @return array the response
 */
function smokeVisit(SmokeSite $site, $label, $path, array &$jar, array &$failures, $expect = null, $post = null)
{
    try {
        $page = $site->request($path, $jar, $post);
    } catch (RuntimeException $e) {
        $failures[] = "$label $path: " . $e->getMessage();

        return array('status' => 0, 'body' => '', 'location' => null, 'headers' => '');
    }
    // 5xx already throws in request(); a missing or forbidden page is a failure too.
    if ($page['status'] >= 400) {
        $failures[] = "$label $path: HTTP {$page['status']}: " . SmokeSite::excerpt($page['body']);
    }
    if ($page['location'] === null) {
        foreach (SMOKE_FAILURE_MARKERS as $marker) {
            if (strpos($page['body'], $marker) !== false) {
                $failures[] = "$label $path: page contains \"$marker\": " . SmokeSite::excerpt($page['body']);
                break;
            }
        }
        if ($expect !== null && strpos($page['body'], $expect) === false) {
            $failures[] = "$label $path: expected \"$expect\" not found: " . SmokeSite::excerpt($page['body']);
        }
        $dir = getenv('XOOPS25_SMOKE_HTML');
        if ($dir) {
            @mkdir($dir, 0777, true);
            // Normalized: tokens, session ids, timings and the random site prefix vary per run.
            $html = preg_replace(
                array('/(XOOPS_TOKEN_REQUEST"?\s+value=")[^"]*/', '/[0-9a-f]{32,}/', '/\d+(\.\d+)? (seconds|ms)/', '/' . preg_quote($site->url, '/') . '/', '/' . $site->prefix . '/', '/\s+/'),
                array('$1', 'HEX', 'TIME', 'URL', 'PREFIX', ' '),
                $page['body']
            );
            file_put_contents($dir . '/' . preg_replace('/[^a-z0-9]+/i', '_', $label . $path) . '.html', $html);
        }
    }

    return $page;
}

/**
 * Visits a page and follows its redirects on the site, as a browser would.
 *
 * @return array the last response
 */
function smokeFollow(SmokeSite $site, $label, $path, array &$jar, array &$failures)
{
    $page = smokeVisit($site, $label, $path, $jar, $failures);
    for ($i = 0; $i < 5 && $page['location'] !== null; ++$i) {
        $next = $page['location'];
        if (strpos($next, $site->url) === 0) {
            $next = substr($next, strlen($site->url));
        } elseif (strpos($next, './') === 0) {
            $next = substr($next, 1);
        }
        if ($next === '' || $next[0] !== '/') {
            break;
        }
        $page = smokeVisit($site, $label, $next, $jar, $failures);
    }

    return $page;
}

// XOOPS25_SMOKE_UPGRADE_FROM=<older htdocs>: install that core, render pages with it,
// then copy this core over it and run every check against the upgraded site.
$upgradeFrom = (string) getenv('XOOPS25_SMOKE_UPGRADE_FROM');
$site        = new SmokeSite($upgradeFrom !== '' ? $upgradeFrom : null);
$failures    = array();
$status      = 0;
echo 'PHP ' . PHP_VERSION . ' - smoke site ' . $site->url . "\n";
try {
    $site->start();
    $steps = $site->install();
    echo 'Installed through ' . count($steps) . ' wizard pages: ' . implode(' ', array_map('basename', $steps)) . "\n";
    if ($upgradeFrom !== '') {
        // The older core compiles its templates and fills its caches first.
        $old = array();
        smokeVisit($site, 'old core', '/', $old, $failures);
        smokeVisit($site, 'old core', '/user.php', $old, $failures, null, array('op' => 'login', 'uname' => $site->adminName, 'pass' => $site->adminPass));
        smokeVisit($site, 'old core', '/admin.php', $old, $failures);
        smokeVisit($site, 'old core', '/modules/system/admin.php?fct=preferences', $old, $failures);
        $site->problems(); // the older core's own problems are not under test
        $site->overlay(dirname(__DIR__, 2) . '/htdocs');
        echo "Upgraded in place from $upgradeFrom\n";
    }
    $modules = array();
    $result  = $site->db()->query("SELECT dirname FROM `{$site->prefix}_modules` ORDER BY mid");
    while ($result instanceof mysqli_result && ($row = $result->fetch_row())) {
        $modules[] = $row[0];
    }
    echo 'Installed modules: ' . implode(', ', $modules) . "\n";
    foreach (array('system', 'pm', 'profile', 'protector') as $required) {
        if (!in_array($required, $modules, true)) {
            $failures[] = "the installer did not install the $required module";
        }
    }
    $installProblems = $site->problems();

    // Debug mode on, as an administrator would turn it on to see problems.
    $site->setConfig('debug_mode', '1');

    $guest = array();
    $guestPages = array(
        '/index.php'                                    => null,
        '/user.php'                                     => 'uname',
        '/register.php'                                 => null,
        '/lostpass.php'                                 => null,
        '/search.php'                                   => 'query',
        '/search.php?action=search&query=xoops&andor=AND' => null,
        '/userinfo.php?uid=1'                           => null,
        '/misc.php?action=showpopups&type=smilies'      => null,
        '/misc.php?action=showpopups&type=friend'       => null,
        '/backend.php'                                  => '<rss',
        '/pda.php'                                      => null,
        '/viewpmsg.php'                                 => null,
        '/modules/profile/index.php'                    => null,
        '/modules/profile/user.php'                     => null,
        '/modules/profile/register.php'                 => null,
        '/modules/pm/index.php'                         => null,
        '/notifications.php'                            => null,
        '/edituser.php'                                 => null,
    );
    foreach ($guestPages as $path => $expect) {
        smokeVisit($site, 'guest', $path, $guest, $failures, $expect);
    }

    // Sign in through the real form, with its real token.
    $admin = array();
    $form  = smokeVisit($site, 'admin', '/user.php', $admin, $failures, 'uname');
    $login = smokeVisit($site, 'admin', '/user.php', $admin, $failures, null, array('op' => 'login', 'uname' => $site->adminName, 'pass' => $site->adminPass, 'xoops_redirect' => '/index.php'));
    // Only a signed-in administrator gets the control panel; a guest is redirected.
    $check = smokeVisit($site, 'admin', '/admin.php', $admin, $failures);
    if ($check['location'] !== null || strpos($check['body'], 'fct=preferences') === false) {
        $failures[] = 'admin login did not create a signed-in session: ' . SmokeSite::excerpt($login['body']);
    }

    $adminPages = array(
        '/index.php'                                                     => null,
        '/userinfo.php?uid=1'                                            => null,
        '/edituser.php'                                                  => null,
        '/edituser.php?op=avatarform'                                    => null,
        '/notifications.php'                                             => null,
        '/viewpmsg.php'                                                  => null,
        '/pmlite.php?send2=1&to_userid=1'                                => null,
        '/imagemanager.php?target=xoops_dummy'                           => null,
        '/misc.php?action=showpopups&type=smilies'                       => null,
        '/modules/pm/index.php'                                          => null,
        '/modules/pm/viewpmsg.php'                                       => null,
        '/modules/pm/pmlite.php?send2=1&to_userid=1'                     => null,
        '/modules/profile/index.php'                                     => null,
        '/modules/profile/userinfo.php?uid=1'                            => null,
        '/modules/profile/edituser.php'                                  => null,
        '/modules/profile/changepass.php'                                => null,
        '/modules/profile/search.php'                                    => null,
        '/admin.php'                                                     => null,
        '/modules/system/admin.php'                                      => null,
        '/modules/system/admin.php?fct=preferences'                      => null,
        '/modules/system/admin.php?fct=preferences&op=show&confcat_id=1' => null,
        '/modules/system/admin.php?fct=preferences&op=show&confcat_id=2' => null,
        '/modules/system/admin.php?fct=modulesadmin'                     => null,
        '/modules/system/admin.php?fct=modulesadmin&op=installlist'      => null,
        '/modules/system/admin.php?fct=blocksadmin'                      => null,
        '/modules/system/admin.php?fct=blocksadmin&op=edit&bid=1'        => null,
        '/modules/system/admin.php?fct=groups'                           => null,
        '/modules/system/admin.php?fct=groups&op=groups_edit&groups_id=1' => null,
        '/modules/system/admin.php?fct=users'                            => null,
        '/modules/system/admin.php?fct=users&op=users_edit&uid=1'        => null,
        '/modules/system/admin.php?fct=userrank'                         => null,
        '/modules/system/admin.php?fct=avatars'                          => null,
        '/modules/system/admin.php?fct=images'                           => null,
        '/modules/system/admin.php?fct=smilies'                          => null,
        '/modules/system/admin.php?fct=comments'                         => null,
        '/modules/system/admin.php?fct=banners'                          => null,
        '/modules/system/admin.php?fct=mailusers'                        => null,
        '/modules/system/admin.php?fct=tplsets'                          => null,
        '/modules/system/admin.php?fct=maintenance'                      => null,
        '/modules/system/admin.php?fct=findusers'                        => null,
        '/modules/system/admin.php?fct=filemanager'                      => null,
        '/modules/system/admin.php?fct=menus'                            => null,
        '/modules/system/help.php'                                       => null,
        '/modules/profile/admin/index.php'                               => null,
        '/modules/profile/admin/field.php'                               => null,
        '/modules/profile/admin/category.php'                            => null,
        '/modules/profile/admin/step.php'                                => null,
        '/modules/profile/admin/user.php'                                => null,
        '/modules/profile/admin/permissions.php'                         => null,
        '/modules/profile/admin/about.php'                               => null,
        '/modules/pm/admin/index.php'                                    => null,
        '/modules/pm/admin/prune.php'                                    => null,
        '/modules/pm/admin/about.php'                                    => null,
        '/modules/protector/admin/index.php'                             => null,
        '/modules/protector/admin/index.php?page=center'                 => null,
        '/modules/protector/admin/index.php?page=advisory'               => null,
        '/modules/protector/admin/index.php?page=prefix_manager'         => null,
        '/modules/system/admin.php?fct=preferences&op=showmod&mod=1'     => null,
        '/backend.php'                                                   => '<rss',
        '/search.php?action=search&query=admin&andor=AND'                => null,
    );
    foreach ($adminPages as $path => $expect) {
        $page = smokeVisit($site, 'admin', $path, $admin, $failures, $expect);
        // A page that sends the administrator to the sign-in form was not tested.
        if (preg_match('#/(user\.php|modules/profile/user\.php)(\?|$)#', (string) $page['location'])) {
            $failures[] = "admin $path: redirected to sign-in ({$page['location']})";
        }
    }

    // Sign out and in again: the session handler writes and destroys sessions.
    smokeFollow($site, 'admin', '/user.php?op=logout', $admin, $failures);
    $out = smokeVisit($site, 'admin', '/admin.php', $admin, $failures);
    if ($out['location'] === null && strpos($out['body'], 'fct=preferences') !== false) {
        $failures[] = 'sign-out left the administrator signed in';
    }
    smokeVisit($site, 'admin', '/user.php', $admin, $failures, 'uname');
    smokeVisit($site, 'admin', '/user.php', $admin, $failures, null, array('op' => 'login', 'uname' => $site->adminName, 'pass' => $site->adminPass));
    $again = smokeVisit($site, 'admin', '/admin.php', $admin, $failures);
    if ($again['location'] !== null || strpos($again['body'], 'fct=preferences') === false) {
        $failures[] = 'second admin login did not create a signed-in session';
    }

    // Compile every shipped template, including themes the pages above never use.
    copy(__DIR__ . '/compile-templates.php', $site->docroot . '/smoke-compile-templates.php');
    $guest    = array();
    $answer   = $site->request('/smoke-compile-templates.php', $guest);
    $compiled = json_decode($answer['body'], true);
    if (!is_array($compiled)) {
        $failures[] = 'template compile check: no answer: ' . SmokeSite::excerpt($answer['body']);
    } else {
        echo 'Compiled ' . $compiled['compiled'] . " templates\n";
        foreach ($compiled['failed'] as $failure) {
            $failures[] = 'template compile: ' . $failure;
        }
    }

    $problems = array_merge($installProblems, $site->problems());
} catch (Throwable $e) {
    $failures[] = 'Run aborted: ' . get_class($e) . ': ' . $e->getMessage();
    $problems   = isset($installProblems) ? array_merge($installProblems, $site->problems()) : $site->problems();
} finally {
    $site->stop();
}

// One line per distinct error, with how often and where it was first seen.
$distinct = array();
$atSign   = array();
foreach ($problems as $p) {
    // Silenced with @ by the code itself: never shown to a visitor, listed for information.
    if ($p['atSign']) {
        $atSign[$p['level'] . ': ' . $p['message'] . ' in ' . $p['file'] . ':' . $p['line']] = true;
        continue;
    }
    if ($p['silenced'] && strpos($p['level'], 'DEPRECATED') === false) {
        continue;
    }
    $key = $p['level'] . '|' . $p['message'] . '|' . $p['file'] . '|' . $p['line'];
    if (!isset($distinct[$key])) {
        $distinct[$key] = $p + array('count' => 0);
    }
    ++$distinct[$key]['count'];
}
ksort($distinct);
foreach ($distinct as $p) {
    printf("%s: %s in %s:%d (x%d, first %s)\n", $p['level'], $p['message'], $p['file'], $p['line'], $p['count'], $p['uri']);
}
foreach (array_keys($atSign) as $info) {
    echo "info (silenced with @): $info\n";
}
foreach ($failures as $failure) {
    echo "FAIL: $failure\n";
}
printf("PHP %s: %d distinct PHP problem(s), %d page failure(s)\n", PHP_VERSION, count($distinct), count($failures));
exit(($distinct === array() && $failures === array()) ? 0 : 1);
