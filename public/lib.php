<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

define('APP_VERSION', '2.1');
// Folder the app is served from: '' at a domain root (vhost / php -S), '/loyalty/public' under XAMPP's htdocs.
$__base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
if ($__base === '' && ($__u = (string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH)) !== '' && ($__p = strpos($__u, '/public')) !== false
    && in_array(substr($__u, $__p + 7, 1), ['', '/'], true)) {
    $__base = substr($__u, 0, $__p + 7); // e.g. /loyalty/public
}
define('BASE', $__base);
function strip_base(string $path): string
{
    if (BASE !== '' && str_starts_with($path, BASE)) $path = substr($path, strlen(BASE));
    return '/' . trim($path, '/');
}

session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
session_start();
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; form-action 'self'");
header('Referrer-Policy: no-referrer');

function h(mixed $s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function ip(): string { return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'; } // deliberately NOT X-Forwarded-For (spoofable)
function redirect(string $to): never { header('Location: ' . (str_starts_with($to, '/') ? BASE . $to : $to)); exit; }
function flash(?string $msg = null, string $type = 'ok'): ?array
{
    if ($msg !== null) { $_SESSION['flash'] = [$msg, $type]; return null; }
    $f = $_SESSION['flash'] ?? null; unset($_SESSION['flash']); return $f;
}
function csrf(): string { return $_SESSION['csrf'] ??= bin2hex(random_bytes(16)); }
function csrf_field(): string { return '<input type="hidden" name="_csrf" value="' . h(csrf()) . '">'; }
function require_post(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST'
        || !hash_equals($_SESSION['csrf'] ?? '', (string)($_POST['_csrf'] ?? ''))) {
        http_response_code(403); exit('Invalid request (CSRF).');
    }
}
function me(): ?array
{
    static $u = false;
    if ($u === false) {
        $u = null;
        if (!empty($_SESSION['uid'])) {
            $q = app_db()->prepare('SELECT * FROM users WHERE id = ?');
            $q->execute([$_SESSION['uid']]);
            $u = $q->fetch() ?: null;
            if ($u && $u['status'] !== 'active') { $u = null; unset($_SESSION['uid']); }
        }
    }
    return $u;
}
function require_user(): array { return me() ?? redirect('/login'); }
function require_admin(): array
{
    $u = require_user();
    if ($u['role'] !== 'admin') { http_response_code(403); exit('Admins only.'); }
    return $u;
}

function login_throttled(): bool
{
    $q = app_db()->prepare("SELECT COUNT(*) FROM attempts WHERE ip = ? AND outcome = 'login_fail' AND created_at >= ?");
    $q->execute([ip(), Loyalty::now(-900)]);
    return (int)$q->fetchColumn() >= 10;
}
function log_login_fail(): void
{
    app_db()->prepare("INSERT INTO attempts (user_id, ip, outcome, created_at) VALUES (NULL,?,?,?)")
        ->execute([ip(), 'login_fail', Loyalty::now()]);
}

function badge(string $status): string
{
    $label = ucfirst(str_replace('_', ' ', $status));
    return '<span class="badge ' . h($status) . '">' . h($label) . '</span>';
}

function tier_badge(array $tier): string
{
    return '<span class="tier-pill ' . h($tier['badge'] ?? 'tier-bronze') . '" title="' . h($tier['perk'] ?? '') . '">'
         . h($tier['icon'] ?? '🥉') . ' ' . h($tier['tier'] ?? 'Bronze') . '</span>';
}

function empty_row(int $cols, string $msg): string
{
    return '<tr><td colspan="' . $cols . '" class="empty">' . h($msg) . '</td></tr>';
}

function svg_icon(string $name, int $size = 18): string
{
    $paths = [
        'box'      => '<path d="M3 7l9-4 9 4v10l-9 4-9-4z"/><path d="M3 7l9 4 9-4M12 11v10"/>',
        'gift'     => '<rect x="3" y="8" width="18" height="4" rx="1"/><path d="M12 8v13"/><path d="M5 12v7a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-7"/><path d="M7.5 8a2.5 2.5 0 0 1 0-5A4.8 4.8 0 0 1 12 8a4.8 4.8 0 0 1 4.5-5 2.5 2.5 0 0 1 0 5"/>',
        'ticket'   => '<path d="M3 9a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v1a2 2 0 0 0 0 4v1a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-1a2 2 0 0 0 0-4z"/><path d="M13 7v10"/>',
        'shield'   => '<path d="M12 2l8 4v6c0 5-3.5 9.2-8 10-4.5-.8-8-5-8-10V6z"/><path d="M9 12l2 2 4-4"/>',
        'sun'      => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2m0 16v2M4.93 4.93l1.41 1.41m11.32 11.32l1.41 1.41M2 12h2m16 0h2M4.93 19.07l1.41-1.41m11.32-11.32l1.41-1.41"/>',
        'user'     => '<circle cx="12" cy="8" r="4"/><path d="M4 20c1.5-4 4.5-6 8-6s6.5 2 8 6"/>',
        'search'   => '<circle cx="11" cy="11" r="7"/><path d="M21 21l-4.35-4.35"/>',
        'check'    => '<path d="M20 6L9 17l-5-5"/>',
        'alert'    => '<path d="M12 9v4m0 4h.01"/><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/>',
        'spark'    => '<path d="M12 3l2.2 5.8L20 11l-5.8 2.2L12 19l-2.2-5.8L4 11l5.8-2.2z"/>',
        'trophy'   => '<path d="M6 9H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h2"/><path d="M18 9h2a2 2 0 0 0 2-2V5a2 2 0 0 0-2-2h-2"/><path d="M4 22h16"/><path d="M10 14.66V17c0 .55-.45 1-1 1H8v4h8v-4h-1c-.55 0-1-.45-1-1v-2.34"/><path d="M18 2H6v7a6 6 0 0 0 12 0V2z"/>',
        'download' => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/>',
        'fire'     => '<path d="M8.5 14.5A2.5 2.5 0 0 0 11 12c0-1.38-.5-2-1-3-1.072-2.143-.224-4.054 2-6 .5 2.5 2 4.9 4 6.5 2 1.6 3 3.5 3 5.5a7 7 0 1 1-14 0c0-1.153.433-2.294 1-3a2.5 2.5 0 0 0 2.5 2.5z"/>',
    ];
    $p = $paths[$name] ?? '';
    return '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $p . '</svg>';
}

function page(string $title, string $body, ?array $user = null): void
{
    $f = flash();
    $cur = strip_base((string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
    $pendingClaims = 0;
    $custBalance = null;
    if ($user) {
        if ($user['role'] === 'admin') {
            $pendingClaims = (int)app_db()->query("SELECT COUNT(*) FROM reward_claims WHERE status='pending'")->fetchColumn();
        } else {
            $custBalance = app_loyalty()->balance((int)$user['id']);
        }
    }

    ob_start();
    $link = fn(string $href, string $label, string $extra = '') =>
        '<a href="' . $href . '"' . ($cur === $href ? ' aria-current="page"' : '') . '>' . $label . $extra . '</a>';
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<title>' . h($title) . ' · Box Rewards</title>'
       . '<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>'
       . '<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@500;600;700;800;900&display=swap" rel="stylesheet">'
       . '<link rel="stylesheet" href="/style.css"><script src="/app.js" defer></script></head><body>'
       . '<canvas id="confetti-canvas" class="confetti-canvas" aria-hidden="true"></canvas>'
       . '<div class="announcement-bar"><span>' . svg_icon('fire', 15) . ' <strong>Special Promo:</strong> Every Premium Box earns double points this month!</span><span class="pill">Active</span></div>'
       . '<header class="top"><div class="bar">'
       . '<a class="brand" href="/"><span class="brand-mark">' . svg_icon('box', 22) . '</span><span>Box Rewards</span></a>'
       . '<nav aria-label="Primary">';
    if ($user && $user['role'] === 'admin') {
        $navItems = [
            '/admin'           => 'Overview',
            '/admin/batches'   => 'Codes',
            '/admin/products'  => 'Products',
            '/admin/rewards'   => 'Rewards',
            '/admin/claims'    => 'Claims',
            '/admin/customers' => 'Customers',
            '/account'         => 'Account',
        ];
        foreach ($navItems as $h => $l) {
            $pill = ($h === '/admin/claims' && $pendingClaims > 0) ? ' <span class="nav-pill">' . $pendingClaims . '</span>' : '';
            echo $link($h, $l, $pill);
        }
    } elseif ($user) {
        echo $link('/dashboard', 'My rewards', ' <span class="nav-pill">' . (int)$custBalance . ' pts</span>');
        echo $link('/account', 'Account');
    } else {
        echo $link('/login', 'Log in') . '<a class="btn tape sm" href="/register">Sign up</a>';
    }
    echo '<button type="button" id="theme-toggle" class="theme-switch" title="Toggle theme mode" aria-label="Toggle theme mode">'
       . '<span class="theme-icon">☀️</span> <span class="theme-label">Theme</span></button>';
    if ($user) {
        echo '<form method="post" action="/logout" class="inline">' . csrf_field() . '<button class="link">Log out</button></form>';
    }
    echo '</nav></div></header><main>';
    if ($f) {
        echo '<div class="flash ' . h($f[1]) . '" role="status">'
           . '<span class="flash-msg">' . h($f[0]) . '</span>'
           . '<button type="button" class="flash-close" aria-label="Dismiss">&times;</button>'
           . '</div>';
    }
    echo $body . '</main>'
       . '<dialog id="confirm-dialog" class="modal" aria-labelledby="confirm-title">'
       . '<div class="modal-box"><h3 id="confirm-title">Please confirm</h3><p id="confirm-message" class="muted"></p>'
       . '<div class="modal-actions"><button type="button" class="ghost" id="confirm-cancel">Cancel</button>'
       . '<button type="button" class="tape" id="confirm-ok">Confirm</button></div></div></dialog>'
       . '<footer><span>Box Rewards · every box earns rewards</span> · <span class="ver">v' . APP_VERSION . '</span></footer></body></html>';
    $html = (string)ob_get_clean();
    // Prefix root-relative links (href="/login", action="/redeem", src="/app.js") with the install folder.
    echo BASE === '' ? $html : preg_replace('#\b(href|action|src)="/(?!/)#', '$1="' . BASE . '/', $html);
}
