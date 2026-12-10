<?php
/**
 * Site smoke fixture: a disposable copy of the core, installed by the real
 * installation wizard and served by PHP's built-in server
 *
 * You may not change or alter any portion of this comment or credits
 * of supporting developers from this source code or any supporting source code
 * which is considered copyrighted (c) material of the original comment or credit authors.
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 *
 * @category  Tests
 * @package   core
 * @author    XOOPS Development Team
 * @copyright (c) 2000-2026 XOOPS Project (https://xoops.org)
 * @license   GNU GPL 2 (https://www.gnu.org/licenses/gpl-2.0.html)
 * @link      https://xoops.org
 * @since     2.5.11.5
 */

/**
 * One disposable installed site for a smoke run.
 *
 * The whole htdocs tree is copied into a private temporary directory and
 * served by `php -S` running under the same PHP binary as the caller, so a
 * run on each PHP version tests that version. The site is installed by
 * driving the shipped installation wizard over HTTP, page by page, exactly
 * as an administrator would, into the database named by
 * XOOPS25_SMOKE_DATABASE under a random table prefix.
 *
 * Every PHP error is recorded, whatever error_reporting() says at the time:
 * the copied XoopsErrorHandler_HandleError() and XoopsLogger::handleException()
 * append each call to a JSON-lines log, and the server writes anything raised
 * before the XOOPS handler exists to its own PHP error log. The shipped tree
 * is never modified.
 *
 * Written for PHP 7.4 syntax: the harness runs under every supported version.
 */
final class SmokeSite
{
    /** PHP levels that end the request; neither error_reporting() nor @ hides them from the report */
    const FATAL = E_ERROR | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR | E_PARSE;

    /** @var string table prefix and temporary directory name */
    public $prefix;
    /** @var string private temporary root */
    public $temp;
    /** @var string docroot of the copied site */
    public $docroot;
    /** @var string base URL of the local server, without a trailing slash */
    public $url;
    /** @var string the source htdocs of this checkout */
    public $source;
    /** @var string administrator login created by the installer */
    public $adminName = 'smokeadmin';
    /** @var string administrator password created by the installer */
    public $adminPass = 'Smoke-test-password-1';

    /** @var mysqli|null */
    private $db;
    /** @var resource|null */
    private $server;
    /** @var string the resolved temporary root this run created, '' until then */
    private $ownedRoot = '';
    /** @var array<string,int> bytes of each log file problems() has read */
    private $logOffsets = array();

    /**
     * Names the run and reserves a port; nothing is created until start().
     *
     * @param string|null $source htdocs to copy; defaults to this checkout's
     *
     * @throws RuntimeException when no port is free
     */
    public function __construct($source = null)
    {
        $this->source  = str_replace('\\', '/', (string) realpath($source ?: dirname(__DIR__, 2) . '/htdocs'));
        $this->prefix  = 'smk' . bin2hex(random_bytes(5));
        $this->temp    = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/xoops25smoke_' . $this->prefix;
        $this->docroot = $this->temp . '/htdocs';
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::check(is_resource($socket), 'Cannot reserve an HTTP port');
        $this->url = 'http://' . stream_socket_get_name($socket, false); // NOSONAR: PHP's built-in server on 127.0.0.1 speaks only HTTP
        fclose($socket);
    }

    /**
     * Copies another core over the installed site, as an administrator upgrades.
     *
     * The install folder stays out, as upgrade instructions say; compiled
     * templates and caches stay, so the new code meets the old ones.
     *
     * @param string $source htdocs of the new core
     *
     * @return void
     *
     * @throws RuntimeException when a file cannot be copied
     */
    public function overlay($source)
    {
        $source = str_replace('\\', '/', (string) realpath($source));
        self::check($source !== '' && is_file($source . '/mainfile.dist.php'), 'Not an htdocs tree: ' . $source);
        self::copyTree($source, $this->docroot, array('install'));
        $this->instrument();
    }

    /**
     * Copies the core, instruments the copy's error handler and starts the server.
     *
     * @return void
     *
     * @throws RuntimeException when any step fails
     */
    public function start()
    {
        foreach (array('mysqli', 'mbstring', 'dom', 'json') as $extension) {
            self::check(extension_loaded($extension), "Missing PHP extension: $extension");
        }
        $name = (string) getenv('XOOPS25_SMOKE_DATABASE');
        self::check($name !== '', 'Set XOOPS25_SMOKE_DATABASE to an explicitly disposable database');
        self::check(!file_exists($this->temp) && mkdir($this->temp, 0700), 'Cannot create ' . $this->temp);
        $this->ownedRoot = (string) realpath($this->temp);
        mkdir($this->temp . '/sessions', 0700);
        self::copyTree($this->source, $this->docroot);
        $this->instrument();

        $this->db = new mysqli($this->dbHost(), $this->dbUser(), $this->dbPass(), $name, $this->dbPort());
        $this->db->set_charset('utf8mb4');

        $address = substr($this->url, strlen('http://'));
        $command = array(
            PHP_BINARY,
            '-d', 'opcache.enable=0', '-d', 'opcache.enable_cli=0',
            '-d', 'xdebug.mode=off',
            '-d', 'error_reporting=-1', '-d', 'display_errors=0', '-d', 'display_startup_errors=0',
            '-d', 'log_errors=1', '-d', 'error_log=' . $this->temp . '/php-error.log',
            '-d', 'session.save_path=' . $this->temp . '/sessions',
            '-d', 'max_execution_time=120', '-d', 'memory_limit=512M',
            '-d', 'disable_functions=mail', '-d', 'SMTP=127.0.0.1', '-d', 'smtp_port=1',
            '-S', $address, '-t', $this->docroot,
        );
        $this->server = proc_open(self::commandLine($command), array(array('pipe', 'r'), array('file', $this->temp . '/server.log', 'a'), array('file', $this->temp . '/server.log', 'a')), $pipes, $this->docroot, null, array('bypass_shell' => true));
        self::check(is_resource($this->server), 'Could not start the HTTP server');
        fclose($pipes[0]);
        // The port was released before the server bound it: the server is ready
        // only once it serves a marker that exists in this run's docroot alone.
        $marker = bin2hex(random_bytes(16));
        file_put_contents($this->docroot . '/smoke-ready.txt', $marker);
        $probe = stream_context_create(array('http' => array('timeout' => 1, 'ignore_errors' => true, 'header' => 'Connection: close')));
        set_error_handler(static function () { return true; });
        try {
            for ($i = 0, $ready = false; $i < 150 && !$ready; ++$i) {
                $ready = @file_get_contents($this->url . '/smoke-ready.txt', false, $probe) === $marker;
                $ready || usleep(100000);
            }
        } finally {
            restore_error_handler();
            unlink($this->docroot . '/smoke-ready.txt');
        }
        self::check($ready, 'HTTP server did not start on ' . $address . ': ' . $this->serverLog());
    }

    /**
     * Installs the site by walking the installation wizard from its first page to its last.
     *
     * Each page's form is submitted with the values the wizard itself
     * pre-fills, except the database, administrator and language fields.
     *
     * @return list<string> the wizard pages visited, in order
     *
     * @throws RuntimeException when a page fails or the wizard does not finish
     */
    public function install()
    {
        $overrides = array(
            'lang'         => 'english',
            'DB_HOST'      => $this->dbHost() . ($this->dbPort() !== 3306 ? ':' . $this->dbPort() : ''),
            'DB_USER'      => $this->dbUser(),
            'DB_PASS'      => $this->dbPass(),
            'DB_NAME'      => (string) getenv('XOOPS25_SMOKE_DATABASE'),
            'DB_PREFIX'    => $this->prefix,
            'DB_CHARSET'   => 'utf8mb4',
            'adminname'    => $this->adminName,
            'adminmail'    => 'smoke@example.invalid',
            'adminpass'    => $this->adminPass,
            'adminpass2'   => $this->adminPass,
        );
        $jar     = array();
        $visited = array();
        $path    = '/install/index.php';
        for ($step = 0; $step < 40; ++$step) {
            $page = $this->request($path, $jar);
            if ($page['location'] !== null) {
                $path = $this->localPath($page['location']);
                continue;
            }
            $visited[] = $path;
            if (strpos($path, 'page_end.php') !== false) {
                return $visited;
            }
            $form = self::firstForm($page['body']);
            self::check($form !== null, 'Installer page has no form: ' . $path . "\n" . self::excerpt($page['body']));
            $fields = array_merge($form['fields'], array_intersect_key($overrides, $form['fields'] + array('lang' => 1)));
            $target = $form['action'] === '' ? $path : $this->resolve($path, $form['action']);
            $after  = $this->request($target, $jar, $fields);
            self::check($after['location'] !== null || $after['status'] === 200, 'Installer POST failed on ' . $path);
            if ($after['location'] === null) {
                // A page that renders its result after the POST (module installer)
                // links onward through its own "next" button: follow it.
                $next = self::nextLink($after['body']);
                self::check($next !== null, 'Installer stopped on ' . $path . ":\n" . self::excerpt($after['body']));
                $path = $this->resolve($target, $next);
                continue;
            }
            $path = $this->localPath($after['location']);
        }
        throw new RuntimeException('Installer did not reach its last page; visited: ' . implode(', ', $visited));
    }

    /**
     * Sets one row of the system configuration and clears the site's caches.
     *
     * @param string $name  conf_name
     * @param string $value conf_value
     *
     * @return void
     */
    public function setConfig($name, $value)
    {
        $statement = $this->db()->prepare("UPDATE `{$this->prefix}_config` SET conf_value=? WHERE conf_name=? AND conf_modid=0");
        $statement->bind_param('ss', $value, $name);
        $statement->execute();
        self::check($statement->affected_rows >= 0, "Could not set $name");
        $this->clearCaches(false);
    }

    /**
     * Removes the site's generated cache files; with $compiled, the compiled templates too.
     *
     * @param bool $compiled also remove the compiled Smarty templates
     *
     * @return void
     */
    public function clearCaches($compiled)
    {
        $dirs = array('caches/xoops_cache', 'caches/smarty_cache');
        if ($compiled) {
            $dirs[] = 'caches/smarty_compile';
        }
        foreach ($dirs as $dir) {
            foreach ((array) glob($this->docroot . '/xoops_data/' . $dir . '/*') as $file) {
                if (is_file($file) && basename($file) !== 'index.php' && basename($file) !== 'index.html') {
                    unlink($file);
                }
            }
        }
    }

    /**
     * The connection to the disposable database.
     *
     * @return mysqli
     */
    public function db()
    {
        self::check($this->db instanceof mysqli, 'The site is not started');

        return $this->db;
    }

    /**
     * Sends one request with a cookie jar and applies the response's cookies to it.
     *
     * Redirects are not followed. A 5xx response fails the run.
     *
     * @param string               $path path and query, starting with '/'
     * @param array<string,string> $jar  the client's cookies, updated in place
     * @param array|null           $post form fields for a POST
     *
     * @return array{status:int, headers:string, body:string, location:?string}
     *
     * @throws RuntimeException when the request fails or the server answers 5xx
     */
    public function request($path, array &$jar, $post = null)
    {
        $headers = array('Connection: close', 'Referer: ' . $this->url . $path);
        if ($jar !== array()) {
            $pairs = array();
            foreach ($jar as $k => $v) {
                $pairs[] = $k . '=' . $v;
            }
            $headers[] = 'Cookie: ' . implode('; ', $pairs);
        }
        if ($post !== null) {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }
        $context = stream_context_create(array('http' => array(
            'method'          => $post === null ? 'GET' : 'POST',
            'header'          => implode("\r\n", $headers),
            'content'         => $post === null ? '' : http_build_query($post),
            'ignore_errors'   => true,
            'follow_location' => 0,
            'timeout'         => 120,
        )));
        // Stream metadata carries the response headers without the
        // $http_response_header variable that PHP 8.5 deprecates.
        $stream = @fopen($this->url . $path, 'r', false, $context);
        self::check(is_resource($stream), 'HTTP request failed: ' . $path . "\n" . $this->serverLog());
        $lines = stream_get_meta_data($stream)['wrapper_data'];
        $body  = (string) stream_get_contents($stream);
        fclose($stream);
        $status   = preg_match('/^HTTP\/\S+ (\d{3})/', (string) $lines[0], $m) === 1 ? (int) $m[1] : 0;
        $location = null;
        foreach ($lines as $line) {
            if (preg_match('/^Location:\s*(.+)$/i', $line, $m)) {
                $location = trim($m[1]);
            }
            if (preg_match('/^Set-Cookie:\s*([^=]+)=([^;]*)(.*)$/i', $line, $m)) {
                $deleted = $m[2] === 'deleted' || preg_match('/;\s*Max-Age=(0|-\d+)/i', $m[3]) === 1
                    || (preg_match('/;\s*Expires=([^;]+)/i', $m[3], $e) === 1 && ($t = strtotime(trim($e[1]))) !== false && $t <= time());
                if ($deleted) {
                    unset($jar[$m[1]]);
                } else {
                    $jar[$m[1]] = $m[2];
                }
            }
        }
        self::check($status > 0 && $status < 500, 'HTTP ' . $status . ' on ' . $path . ': ' . self::excerpt($body));

        return array('status' => $status, 'headers' => implode("\n", $lines), 'body' => $body, 'location' => $location);
    }

    /**
     * PHP errors recorded since the previous call, one entry per distinct error.
     *
     * Deprecations and fatal errors always count. Warnings and notices count
     * unless they were silenced (error_reporting() lacked their bit when they
     * fired). Warnings and notices the code silenced with @ never reach a
     * visitor and are marked atSign.
     *
     * @return list<array{level:string, message:string, file:string, line:int, uri:string, silenced:bool, atSign:bool}>
     */
    public function problems()
    {
        $found = array();
        foreach (preg_split('/\R/', $this->unread($this->temp . '/smoke-errors.log')) as $json) {
            $row = json_decode($json, true);
            if (!is_array($row)) {
                continue;
            }
            $fatal   = ((int) $row['no'] & self::FATAL) !== 0;
            $found[] = array(
                'level'    => self::levelName((int) $row['no']),
                'message'  => (string) $row['msg'],
                'file'     => $this->relative((string) $row['file']),
                'line'     => (int) $row['line'],
                'uri'      => (string) $row['uri'],
                'silenced' => !$fatal && ((int) $row['no'] & (int) $row['rep']) === 0,
                'atSign'   => !$fatal && $this->usedAtSign((string) $row['file'], (int) $row['line'], (string) $row['msg'], (int) $row['rep']),
            );
        }
        preg_match_all('/^\[[^\]]*\] PHP ([A-Za-z ]+):\s+(.*) in (\S.*) on line (\d+)$/m', $this->unread($this->temp . '/php-error.log'), $php, PREG_SET_ORDER);
        foreach ($php as $m) {
            $found[] = array('level' => strtoupper(trim($m[1])), 'message' => $m[2], 'file' => $this->relative($m[3]), 'line' => (int) $m[4], 'uri' => '(outside the XOOPS handler)', 'silenced' => false, 'atSign' => false);
        }

        return $found;
    }

    /**
     * Whether an error came from an expression the code silenced with @.
     *
     * Such an error never reaches a visitor, whatever the debug setting. PHP 8
     * runs an @ expression with only the fatal levels enabled; PHP 7 with none,
     * which error_reporting(0) also gives, so there the call site must show
     * "@function(" for the function the message names.
     *
     * @param string $file      file the error was raised in
     * @param int    $line      line the error was raised on
     * @param string $message   the error message
     * @param int    $reporting error_reporting() when it was raised
     *
     * @return bool
     */
    private function usedAtSign($file, $line, $message, $reporting)
    {
        if (PHP_VERSION_ID >= 80000) {
            return $reporting === self::FATAL;
        }
        if ($reporting !== 0 || !preg_match('/\b([A-Za-z_]\w*)\(\)/', $message, $m) || !is_file($file)) {
            return false;
        }
        $source = file($file);

        return isset($source[$line - 1]) && preg_match('/@\s*' . preg_quote($m[1], '/') . '\s*\(/i', $source[$line - 1]) === 1;
    }

    /**
     * What the server logged so far, for a failure report.
     *
     * @return string
     */
    public function serverLog()
    {
        $log = is_file($this->temp . '/server.log') ? (string) file_get_contents($this->temp . '/server.log') : '';
        $err = is_file($this->temp . '/php-error.log') ? (string) file_get_contents($this->temp . '/php-error.log') : '';

        return substr($log, -3000) . "\n--- PHP error log ---\n" . substr($err, -3000);
    }

    /**
     * Stops the server, drops this run's tables and removes the temporary root.
     *
     * Safe to call from a finally block whether or not start() completed.
     *
     * @return void
     */
    public function stop()
    {
        if (is_resource($this->server)) {
            $status = proc_get_status($this->server);
            if (PHP_OS_FAMILY === 'Windows' && !empty($status['pid'])) {
                // proc_terminate() stops only the direct child on Windows.
                exec('taskkill /F /T /PID ' . (int) $status['pid'] . ' 2>NUL');
            }
            proc_terminate($this->server);
            proc_close($this->server);
        }
        $this->server = null;
        try {
            if ($this->db instanceof mysqli) {
                $result = $this->db->query("SHOW TABLES LIKE '" . $this->prefix . "\\_%'");
                if ($result instanceof mysqli_result) {
                    while ($row = $result->fetch_row()) {
                        // Only tables carrying this run's random prefix.
                        if (strpos($row[0], $this->prefix . '_') === 0) {
                            $this->db->query('DROP TABLE IF EXISTS `' . $row[0] . '`');
                        }
                    }
                }
                $this->db->close();
            }
        } finally {
            $this->db = null;
            if (getenv('XOOPS25_SMOKE_KEEP') === false && $this->ownedRoot !== '' && is_dir($this->temp) && !is_link($this->temp)) {
                self::removeTree($this->temp, $this->ownedRoot);
            }
        }
    }

    /**
     * Records every call of the copy's error and exception handlers.
     *
     * @return void
     */
    private function instrument()
    {
        $file   = $this->docroot . '/class/logger/xoopslogger.php';
        $code   = (string) file_get_contents($file);
        $log    = var_export($this->temp . '/smoke-errors.log', true);
        // error_reporting() is read before the @ write: inside an @ expression it
        // returns 0 (PHP 7) or the fatal levels only (PHP 8), whatever the error.
        $record = '$smokeReporting = error_reporting(); @file_put_contents(' . $log . ', json_encode(array("no" => %s, "msg" => (string) %s, "file" => (string) %s, "line" => (int) %s, "rep" => $smokeReporting,"uri" => isset($_SERVER["REQUEST_URI"]) ? $_SERVER["REQUEST_URI"] : "cli")) . "\n", FILE_APPEND);';
        $count  = 0;
        $code   = preg_replace(
            '/(function XoopsErrorHandler_HandleError\([^)]*\)\s*\{)/',
            '$1 ' . sprintf($record, '$errNo', '$errStr', '$errFile', '$errLine'),
            $code,
            1,
            $count
        );
        self::check($count === 1, 'XoopsErrorHandler_HandleError() not found in the copied logger');
        $code = preg_replace(
            '/(public function handleException\(\$e\)\s*\{)/',
            '$1 if ($e instanceof \Throwable) { ' . sprintf($record, 'E_ERROR', '"Uncaught " . get_class($e) . ": " . $e->getMessage()', '$e->getFile()', '$e->getLine()') . ' }',
            $code,
            1,
            $count
        );
        self::check($count === 1, 'XoopsLogger::handleException() not found in the copied logger');
        file_put_contents($file, $code);
    }

    /**
     * The first form of a page: its action and the values a browser would submit.
     *
     * @param string $html
     *
     * @return array{action:string, fields:array<string,string>}|null
     */
    private static function firstForm($html)
    {
        $dom = self::parse($html);
        $form = $dom->getElementsByTagName('form')->item(0);
        if (!$form instanceof DOMElement) {
            return null;
        }
        $fields = array();
        foreach ($form->getElementsByTagName('input') as $input) {
            $name = $input->getAttribute('name');
            $type = strtolower($input->getAttribute('type'));
            if ($name === '' || in_array($type, array('button', 'reset', 'image', 'file'), true)) {
                continue;
            }
            // Every module the installer offers is installed, as on a full install.
            if ($type === 'checkbox' && strpos($name, 'modules[') === 0) {
                $fields[$name] = $input->hasAttribute('value') ? $input->getAttribute('value') : '1';
                continue;
            }
            if (in_array($type, array('checkbox', 'radio'), true) && !$input->hasAttribute('checked')) {
                continue;
            }
            $fields[$name] = $input->hasAttribute('value') ? $input->getAttribute('value') : ($type === 'checkbox' ? 'on' : '');
        }
        foreach ($form->getElementsByTagName('select') as $select) {
            $chosen = null;
            foreach ($select->getElementsByTagName('option') as $option) {
                if ($chosen === null || $option->hasAttribute('selected')) {
                    $chosen = $option->hasAttribute('value') ? $option->getAttribute('value') : $option->textContent;
                    if ($option->hasAttribute('selected')) {
                        break;
                    }
                }
            }
            if ($select->getAttribute('name') !== '' && $chosen !== null) {
                $fields[$select->getAttribute('name')] = $chosen;
            }
        }
        foreach ($form->getElementsByTagName('textarea') as $area) {
            if ($area->getAttribute('name') !== '') {
                $fields[$area->getAttribute('name')] = $area->textContent;
            }
        }

        return array('action' => $form->getAttribute('action'), 'fields' => $fields);
    }

    /**
     * The installer's "next" link on a page that has no form to submit.
     *
     * @param string $html
     *
     * @return string|null
     */
    private static function nextLink($html)
    {
        $dom = self::parse($html);
        foreach ($dom->getElementsByTagName('a') as $a) {
            $href = $a->getAttribute('href');
            if (strpos($href, 'page_') !== false && strpos(strtolower($a->getAttribute('class') . ' ' . $a->textContent), 'next') !== false) {
                return $href;
            }
        }
        if (preg_match('/location\.href\s*=\s*[\'"]([^\'"]*page_[^\'"]+)[\'"]/', $html, $m)) {
            return $m[1];
        }

        return null;
    }

    /**
     * @param string $html
     *
     * @return DOMDocument
     */
    public static function parse($html)
    {
        $dom = new DOMDocument();
        if ($html === '') {
            return $dom;
        }
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML($html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $dom;
    }

    /**
     * A redirect target as a path on this site.
     *
     * @param string $location
     *
     * @return string
     */
    private function localPath($location)
    {
        if (strpos($location, $this->url) === 0) {
            return substr($location, strlen($this->url)) ?: '/';
        }
        self::check(preg_match('#^https?://#i', $location) !== 1, 'Redirect left the site: ' . $location);

        return $location[0] === '/' ? $location : '/' . $location;
    }

    /**
     * A link found on $from, as a path on this site.
     *
     * @param string $from
     * @param string $href
     *
     * @return string
     */
    private function resolve($from, $href)
    {
        if (preg_match('#^https?://#i', $href)) {
            return $this->localPath($href);
        }
        if ($href !== '' && $href[0] === '/') {
            return $href;
        }
        $dir = rtrim(str_replace('\\', '/', dirname((string) parse_url($from, PHP_URL_PATH))), '/');

        return $dir . '/' . $href;
    }

    /**
     * @param string $file
     *
     * @return string the path inside the site, for reporting
     */
    private function relative($file)
    {
        $file = str_replace('\\', '/', $file);
        $pos  = strpos($file, '/htdocs/');

        return $pos === false ? $file : substr($file, $pos + strlen('/htdocs'));
    }

    /**
     * @param string $file
     *
     * @return string the part of $file not returned before
     */
    private function unread($file)
    {
        $log = is_file($file) ? (string) file_get_contents($file) : '';
        $new = (string) substr($log, isset($this->logOffsets[$file]) ? $this->logOffsets[$file] : 0);
        $this->logOffsets[$file] = strlen($log);

        return $new;
    }

    /**
     * @param int $no
     *
     * @return string
     */
    private static function levelName($no)
    {
        $names = array(
            E_ERROR => 'ERROR', E_WARNING => 'WARNING', E_NOTICE => 'NOTICE', E_DEPRECATED => 'DEPRECATED',
            E_USER_ERROR => 'USER_ERROR', E_USER_WARNING => 'USER_WARNING', E_USER_NOTICE => 'USER_NOTICE',
            E_USER_DEPRECATED => 'USER_DEPRECATED', E_RECOVERABLE_ERROR => 'RECOVERABLE_ERROR',
            E_CORE_WARNING => 'CORE_WARNING', E_COMPILE_WARNING => 'COMPILE_WARNING',
        );
        // E_STRICT is deprecated as a constant on PHP 8.4: compare by value.
        if ($no === 2048) {
            return 'STRICT';
        }

        return isset($names[$no]) ? $names[$no] : 'E_' . $no;
    }

    /**
     * @param string $html
     *
     * @return string the visible text of a page, shortened, for a failure report
     */
    public static function excerpt($html)
    {
        return substr(trim((string) preg_replace('/\s+/', ' ', strip_tags($html))), 0, 1200);
    }

    private function dbHost()
    {
        return getenv('XOOPS25_SMOKE_HOST') ?: '127.0.0.1';
    }

    private function dbPort()
    {
        return (int) (getenv('XOOPS25_SMOKE_PORT') ?: 3306);
    }

    private function dbUser()
    {
        return getenv('XOOPS25_SMOKE_USER') ?: 'root';
    }

    private function dbPass()
    {
        return (string) getenv('XOOPS25_SMOKE_PASSWORD');
    }

    /**
     * @param list<string> $parts
     *
     * @return string|list<string> an argument list on PHP 7.4+, which proc_open() accepts as is
     */
    private static function commandLine(array $parts)
    {
        return $parts;
    }

    /**
     * @param bool   $condition
     * @param string $message
     *
     * @return void
     *
     * @throws RuntimeException when the condition is false
     */
    private static function check($condition, $message)
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    /**
     * Copies a directory tree over the target, skipping VCS metadata and mainfile.php.
     *
     * @param string   $source  directory to copy
     * @param string   $target  directory to copy into, created when missing
     * @param string[] $skipTop names left out at the top level only
     *
     * @return void
     */
    private static function copyTree($source, $target, array $skipTop = array())
    {
        if (!is_dir($target)) {
            mkdir($target, 0700, true);
        }
        foreach (new DirectoryIterator($source) as $file) {
            if ($file->isDot() || $file->isLink()) {
                continue;
            }
            $name = $file->getFilename();
            if (in_array($name, array('.git', 'node_modules', 'mainfile.php'), true) || in_array($name, $skipTop, true)) {
                continue;
            }
            if ($file->isDir()) {
                self::copyTree($file->getPathname(), $target . '/' . $name);
            } else {
                self::check(copy($file->getPathname(), $target . '/' . $name), 'Cannot copy ' . $file->getPathname());
            }
        }
    }

    /**
     * Removes a directory tree that must lie inside $root.
     *
     * @param string $path
     * @param string $root
     *
     * @return void
     */
    private static function removeTree($path, $root)
    {
        $real = realpath($path);
        self::check($real !== false && ($real === $root || strpos($real, $root . DIRECTORY_SEPARATOR) === 0), 'Cleanup escaped the temporary root');
        foreach (new DirectoryIterator($path) as $file) {
            if ($file->isDot()) {
                continue;
            }
            if ($file->isLink()) {
                (PHP_OS_FAMILY === 'Windows' && is_dir($file->getPathname())) ? rmdir($file->getPathname()) : unlink($file->getPathname());
            } elseif ($file->isDir()) {
                self::removeTree($file->getPathname(), $root);
            } else {
                @chmod($file->getPathname(), 0600);
                unlink($file->getPathname());
            }
        }
        rmdir($path);
    }
}
