<?php
// Setup checker. Open http://localhost/loyalty/public/check.php  (local machine only). DELETE this file before going live.
declare(strict_types=1);
ini_set('display_errors', '1'); error_reporting(E_ALL);
header('Content-Type: text/html; charset=utf-8');
if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) { http_response_code(403); exit('Local access only.'); }

$rows = [];
function row(string $name, bool $ok, string $detail = '', string $fix = ''): void { global $rows; $rows[] = [$name, $ok, $detail, $fix]; }
$root = dirname(__DIR__);

row('PHP version 8.1 or newer', PHP_VERSION_ID >= 80100, PHP_VERSION, 'Use the PHP that comes with a recent XAMPP.');
$envFile = $root . '/.env';
row('.env file exists', is_file($envFile), $envFile, 'Copy .env.example to a file named exactly ".env" (no .txt). Windows hides dot-files: View > Show > Hidden items.');

try {
    require_once $root . '/src/Env.php'; require_once $root . '/src/Db.php'; require_once $root . '/src/Loyalty.php';
    Env::load($envFile);
    $driver = Env::get('DB_DRIVER', 'sqlite');
    row('CODE_PEPPER set (16+ characters)', strlen((string)Env::get('CODE_PEPPER', '')) >= 16, 'length ' . strlen((string)Env::get('CODE_PEPPER', '')), 'Add a long random CODE_PEPPER=... line to .env.');
    row("Database driver extension (pdo_$driver)", extension_loaded("pdo_$driver"), "DB_DRIVER=$driver",
        'XAMPP: Config > PHP (php.ini), remove the ; before extension=pdo_' . $driver . ', then restart Apache.');
    try {
        $db = Db::connect();
        row('Database connection', true, $driver === 'mysql' ? Env::get('DB_USER') . '@' . Env::get('DB_HOST') . '/' . Env::get('DB_NAME') : 'SQLite file');
        $have = $driver === 'mysql' ? $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) : $db->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
        $missing = array_diff(['users', 'products', 'batches', 'codes', 'ledger', 'rewards', 'reward_claims', 'attempts'], $have);
        row('All 8 tables exist', !$missing, $missing ? 'missing: ' . implode(', ', $missing) : 'ok', 'phpMyAdmin > Import > database/database.sql');
        if (!$missing) {
            $a = (int)$db->query("SELECT COUNT(*) FROM users WHERE role='admin'")->fetchColumn();
            row('An admin account exists', $a > 0, "$a admin(s)", 'Re-import database.sql or run: php bin/set_admin.php you@example.com StrongPassword');
        }
    } catch (Throwable $e) {
        row('Database connection', false, $e->getMessage(), $driver === 'mysql'
            ? 'Start MySQL in the XAMPP Control Panel. Import database.sql in phpMyAdmin. Check DB_HOST/DB_NAME/DB_USER/DB_PASS in .env.'
            : 'Make sure the storage folder exists and is writable.');
    }
} catch (Throwable $e) { row('Loading app code', false, $e->getMessage(), 'The project files are incomplete: re-copy the whole folder.'); }

$libSrc = (string)@file_get_contents(__DIR__ . '/lib.php'); $idxSrc = (string)@file_get_contents(__DIR__ . '/index.php');
preg_match("/APP_VERSION', '([^']+)/", $libSrc, $m);
row('App files are the latest version (all of public/ copied)', isset($m[1]) && str_contains($idxSrc, 'strip_base'),
    'lib.php v' . ($m[1] ?? 'OLD') . ', index.php ' . (str_contains($idxSrc, 'strip_base') ? 'new' : 'OLD'),
    'You are running OLD files. Delete the whole loyalty folder under htdocs and copy the new zip contents in again.');
row('public/.htaccess exists (needed for /login etc.)', is_file(__DIR__ . '/.htaccess'), '', 'Copy the hidden file public/.htaccess too.');
if (function_exists('apache_get_modules')) {
    row('Apache mod_rewrite enabled', in_array('mod_rewrite', apache_get_modules(), true), '', 'httpd.conf: remove # from LoadModule rewrite_module, set AllowOverride All for htdocs, restart Apache.');
}
$base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
row('This file is served from', true, ($_SERVER['DOCUMENT_ROOT'] ?? '?') . ' → ' . __DIR__, '');
row('Install folder detected', true, $base === '' ? '(web root)' : $base, '');
echo '<!doctype html><meta charset="utf-8"><title>Setup check</title><body style="font:16px system-ui;max-width:760px;margin:2rem auto;padding:0 1rem"><h1>Setup check</h1>';
$bad = 0;
foreach ($rows as [$n, $ok, $d, $f]) {
    if (!$ok) $bad++;
    echo '<p style="margin:.5rem 0"><b style="color:' . ($ok ? '#0a7a2f' : '#b3261e') . '">' . ($ok ? '✔' : '✘') . '</b> ' . htmlspecialchars($n)
       . ($d !== '' ? ' <small style="color:#666">— ' . htmlspecialchars($d) . '</small>' : '')
       . (!$ok && $f !== '' ? '<br><span style="margin-left:1.4rem;color:#b3261e">Fix: ' . htmlspecialchars($f) . '</span>' : '') . '</p>';
}
echo $bad ? "<h2>$bad problem(s) found. Fix the ✘ items, then refresh.</h2>" : '<h2>All checks passed. <a href="' . htmlspecialchars($base) . '/">Open the site</a></h2>';
