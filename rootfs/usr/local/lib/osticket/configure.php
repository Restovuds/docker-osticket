<?php
/**
 * Writes include/ost-config.php from the environment and installs osTicket into an empty database.
 *
 * Run by osticket-entrypoint as root, before php-fpm and nginx start, with the web installer copied to
 * <webroot>/setup (the installer's own includes expect it there). The configuration is written on every
 * start, so a changed environment takes effect after a restart.
 */

const WEBROOT = '/var/www/osticket';
const CONFIG = WEBROOT . '/include/ost-config.php';

function env(string $name, string $default = ''): string
{
    $value = getenv($name);
    return $value === false || $value === '' ? $default : $value;
}

// Progress goes to stderr: output on stdout counts as sent headers and makes the installer's
// session setup warn.
function say(string $message): void
{
    fwrite(STDERR, $message . PHP_EOL);
}

function fail(string $message): void
{
    say($message);
    exit(1);
}

$missing = array_filter(
    ['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS', 'INSTALL_SECRET'],
    fn ($name) => env($name) === ''
);
if ($missing) {
    fail('Missing environment: ' . implode(', ', $missing) . '. INSTALL_SECRET is the SECRET_SALT of the '
        . 'installation: keep it stable, a changed value logs everyone out and breaks encrypted settings.');
}

$prefix = env('DB_PREFIX', 'ost_');
$port = (int) env('DB_PORT', '3306');
$host = env('DB_HOST');
if (strpos($host, ':') === false && $port !== 3306) {
    $host .= ':' . $port;
}
[$connectHost, $connectPort] = array_pad(explode(':', $host, 2), 2, 3306);

// Wait for the database: in a compose stack it often starts at the same time as this container.
mysqli_report(MYSQLI_REPORT_OFF);
$deadline = time() + (int) env('DB_WAIT_TIMEOUT', '120');
while (!($db = @new mysqli($connectHost, env('DB_USER'), env('DB_PASS'), '', (int) $connectPort)) || $db->connect_errno) {
    if (time() >= $deadline) {
        fail('Cannot connect to the database at ' . $host . ': ' . ($db ? $db->connect_error : 'unknown error'));
    }
    say('Waiting for the database at ' . $host . '...');
    sleep(2);
}

$installed = @$db->select_db(env('DB_NAME'))
    && @$db->query('SELECT 1 FROM `' . $db->real_escape_string($prefix) . 'config` LIMIT 1');
$db->close();

if (!$installed) {
    $missing = array_filter(['INSTALL_EMAIL', 'ADMIN_EMAIL', 'ADMIN_USER', 'ADMIN_PASS'], fn ($name) => env($name) === '');
    if ($missing) {
        fail('Database ' . env('DB_NAME') . ' has no osTicket tables (prefix ' . $prefix . '). '
            . 'Set ' . implode(', ', $missing) . ' to install automatically.');
    }
    say('Installing osTicket into database ' . env('DB_NAME') . '...');

    // setup.inc.php builds the helpdesk URL from the request, so present INSTALL_URL as one.
    $url = parse_url(env('INSTALL_URL', 'http://localhost/'));
    $_SERVER['HTTP_HOST'] = $url['host'] . (isset($url['port']) ? ':' . $url['port'] : '');
    $_SERVER['PHP_SELF'] = rtrim($url['path'] ?? '', '/') . '/setup/install.php';
    if (($url['scheme'] ?? 'http') === 'https') {
        $_SERVER['HTTPS'] = 'on';
    }

    // The installer keeps an already defined salt for anything it encrypts while installing.
    define('SECRET_SALT', env('INSTALL_SECRET'));
    chdir(WEBROOT . '/setup');
    require WEBROOT . '/setup/setup.inc.php';
    require_once INC_DIR . 'class.installer.php';

    // The installer writes its own configuration with a random salt; let it write a throwaway copy.
    $scratch = tempnam(sys_get_temp_dir(), 'ost-config');
    copy(WEBROOT . '/include/ost-sampleconfig.php', $scratch);
    $installer = new Installer($scratch);
    $ok = $installer->install([
        'name' => env('INSTALL_NAME', 'osTicket'),
        'email' => env('INSTALL_EMAIL'),
        'fname' => env('ADMIN_FIRSTNAME', 'Admin'),
        'lname' => env('ADMIN_LASTNAME', 'User'),
        'admin_email' => env('ADMIN_EMAIL'),
        'username' => env('ADMIN_USER'),
        'passwd' => env('ADMIN_PASS'),
        'passwd2' => env('ADMIN_PASS'),
        'prefix' => $prefix,
        'dbhost' => $host,
        'dbname' => env('DB_NAME'),
        'dbuser' => env('DB_USER'),
        'dbpass' => env('DB_PASS'),
        'lang_id' => 'en_US',
        'timezone' => env('TIMEZONE', 'UTC'),
    ]);
    unlink($scratch);
    if (!$ok) {
        $errors = [];
        foreach ($installer->getErrors() as $field => $error) {
            $errors[] = $field . ': ' . $error;
        }
        fail('osTicket installation failed. ' . implode('; ', $errors));
    }
    say('osTicket installed; the administrator is ' . env('ADMIN_USER') . '.');
}

$quote = fn ($value) => addcslashes($value, "\\'");
$config = strtr(file_get_contents(WEBROOT . '/include/ost-sampleconfig.php'), [
    "define('OSTINSTALLED',FALSE);" => "define('OSTINSTALLED',TRUE);",
    "define('TRUSTED_PROXIES', '');" => "define('TRUSTED_PROXIES', '" . $quote(env('TRUSTED_PROXIES')) . "');",
    '%CONFIG-SIRI' => $quote(env('INSTALL_SECRET')),
    '%ADMIN-EMAIL' => $quote(env('ADMIN_EMAIL', env('INSTALL_EMAIL'))),
    '%CONFIG-DBHOST' => $quote($host),
    '%CONFIG-DBNAME' => $quote(env('DB_NAME')),
    '%CONFIG-DBUSER' => $quote(env('DB_USER')),
    '%CONFIG-DBPASS' => $quote(env('DB_PASS')),
    '%CONFIG-PREFIX' => $quote($prefix),
]);

$temporary = CONFIG . '.tmp';
if (file_put_contents($temporary, $config) === false
    || !chown($temporary, 'root') || !chgrp($temporary, 'www-data') || !chmod($temporary, 0640)
    || !@rename($temporary, CONFIG)) {
    @unlink($temporary);
    fail('Cannot write ' . CONFIG . '. With DB_HOST set the configuration comes from the environment: '
        . 'do not mount ost-config.php as well.');
}
