<?php
declare(strict_types=1);
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (PHP_SAPI === 'cli-server' && $path !== '/' && is_file(__DIR__ . $path) && !str_ends_with($path, '.php')) return false;
require __DIR__ . '/lib.php';

$db = app_db();
$svc = app_loyalty();
$path = strip_base($path);
$method = $_SERVER['REQUEST_METHOD'];

// ---------- Public / auth ----------
if ($path === '/') {
    $u = me();
    if ($u) redirect($u['role'] === 'admin' ? '/admin' : '/dashboard');
    $rw = $db->query('SELECT name, cost, stock FROM rewards WHERE active = 1 AND stock > 0 ORDER BY cost LIMIT 6')->fetchAll();
    $feed = $svc->recentActivity(6);

    $tickerHtml = '';
    if ($feed) {
        $tickerHtml = '<div class="ticker-banner"><span class="ticker-badge">' . svg_icon('fire', 14) . ' Live Activity</span><div class="ticker-content">';
        foreach ($feed as $item) {
            $tickerHtml .= '<span class="ticker-item">' . $item['icon'] . ' <strong>' . h($item['text']) . '</strong></span>';
        }
        $tickerHtml .= '</div></div>';
    }

    $extra = '';
    if ($rw) {
        $extra .= '<h2 class="sec">Rewards catalogue preview</h2><div class="showcase">';
        foreach ($rw as $r) {
            $extra .= '<div class="reward"><div class="reward-top"><strong>' . h($r['name']) . '</strong><span class="badge active">' . (int)$r['stock'] . ' left</span></div>'
                . '<span class="cost">' . (int)$r['cost'] . ' pts</span>'
                . '<span class="muted">Available to claim upon signup</span></div>';
        }
        $extra .= '</div>';
    }
    $extra .= '<h2 class="sec">Frequently asked questions</h2>'
        . '<details class="faq"><summary>Where do I find my code?</summary><p>Inside every box under the inner seal or flap. It looks like 7K2M-9QXA-B4TD. Keep it secret until you enter it, because each unique code works only once.</p></details>'
        . '<details class="faq"><summary>What are VIP tiers and how do I level up?</summary><p>As you redeem boxes, you progress from Bronze to Silver, Gold, and Platinum status. Higher tiers unlock exclusive gifts, priority fulfilment, and special multipliers.</p></details>'
        . '<details class="faq"><summary>My code says it was already used</summary><p>Each code is single-use and locked atomically in our system. If you believe there is an error, please contact our support team with a photo of the inner box code.</p></details>'
        . '<details class="faq"><summary>Do my points expire?</summary><p>No! Points remain active in your account as long as your account is in good standing.</p></details>';

    page('Welcome', $tickerHtml . '<section class="hero"><div>'
        . '<span class="eyebrow">' . svg_icon('spark', 14) . ' Official Factory Box Loyalty Program</span>'
        . '<h1>Every box you open earns real rewards.</h1>'
        . '<p class="lead">Find the 12-character code printed inside your product box, enter it online in seconds, and collect points towards free premium gifts and vouchers.</p>'
        . '<div class="cta"><a class="btn tape" href="/register">Create free account</a><a class="btn ghost" href="/login">Log in</a></div>'
        . '<div style="margin-top:1.1rem"><span class="muted" style="font-size:0.83rem">Testing the site? </span><button type="button" class="demo-code-pill" data-demo-code="7K2M-9QXA-B4TD">Try demo code: 7K2M-9QXA-B4TD</button></div>'
        . '</div>'
        . '<div class="label sample" aria-hidden="true"><h2>Your box code</h2><div class="code">7K2M-9QXA-B4TD</div>'
        . '<p class="muted" style="margin:.65rem 0 0">Printed inside each box &middot; Single-use &middot; Instant reward points</p></div></section>'
        . '<ol class="steps">'
        . '<li><div class="step-top">' . svg_icon('box', 22) . '</div><h2>1. Buy a box</h2><p class="muted">Check inside the packaging for your secret 12-character code.</p></li>'
        . '<li><div class="step-top">' . svg_icon('ticket', 22) . '</div><h2>2. Enter the code</h2><p class="muted">Paste or type your code on your dashboard to credit your points balance.</p></li>'
        . '<li><div class="step-top">' . svg_icon('trophy', 22) . '</div><h2>3. Unlock rewards</h2><p class="muted">Spend points on physical merchandise, hampers, and instant vouchers.</p></li>'
        . '</ol>' . $extra);
    exit;
}

if ($path === '/register') {
    if (me()) redirect('/dashboard');
    if ($method === 'POST') {
        require_post();
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $name = trim((string)($_POST['name'] ?? ''));
        $pw = (string)($_POST['password'] ?? '');
        $pw2 = $_POST['password_confirm'] ?? null;
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $name === '' || strlen($name) > 200 || strlen($pw) < 8 || strlen($pw) > 200) {
            flash('Enter a valid email, a name, and a password of at least 8 characters.', 'err'); redirect('/register');
        }
        if ($pw2 !== null && $pw !== (string)$pw2) {
            flash('Passwords do not match.', 'err'); redirect('/register');
        }
        try {
            $db->prepare('INSERT INTO users (email,name,password_hash,created_at) VALUES (?,?,?,?)')
               ->execute([$email, $name, password_hash($pw, PASSWORD_DEFAULT), Loyalty::now()]);
        } catch (PDOException) { flash('That email is already registered.', 'err'); redirect('/register'); }
        session_regenerate_id(true);
        $_SESSION['uid'] = (int)$db->lastInsertId();
        flash('Welcome to Box Rewards! Enter your first box code below.');
        redirect('/dashboard');
    }
    page('Sign up', '<div class="card auth"><h1>Create your account</h1><p class="muted">Takes 20 seconds. Then enter your first box code.</p><form method="post">' . csrf_field()
        . '<label for="reg-name">Name</label><input id="reg-name" name="name" required maxlength="80" autocomplete="name">'
        . '<label for="reg-email">Email</label><input id="reg-email" name="email" type="email" required autocomplete="email">'
        . '<label for="reg-pw">Password (min 8 characters)</label><div class="pw-wrap"><input id="reg-pw" name="password" type="password" required minlength="8" autocomplete="new-password"><button type="button" class="pw-toggle" data-pw-toggle>Show</button></div>'
        . '<label for="reg-pw2">Confirm password</label><div class="pw-wrap"><input id="reg-pw2" name="password_confirm" type="password" required minlength="8" autocomplete="new-password"><button type="button" class="pw-toggle" data-pw-toggle>Show</button></div>'
        . '<button class="tape">Create account</button></form><p class="muted" style="margin-top:1rem">Already have one? <a href="/login">Log in</a></p></div>');
    exit;
}

if ($path === '/login') {
    if (me()) redirect('/dashboard');
    if ($method === 'POST') {
        require_post();
        if (login_throttled()) { flash('Too many login attempts. Try again later.', 'err'); redirect('/login'); }
        $q = $db->prepare('SELECT * FROM users WHERE email = ?');
        $q->execute([strtolower(trim((string)($_POST['email'] ?? '')))]);
        $u = $q->fetch();
        $hash = $u['password_hash'] ?? '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';
        if ($u && $u['status'] === 'active' && password_verify((string)($_POST['password'] ?? ''), $hash)) {
            session_regenerate_id(true);
            $_SESSION['uid'] = (int)$u['id'];
            redirect($u['role'] === 'admin' ? '/admin' : '/dashboard');
        }
        log_login_fail();
        flash('Wrong email or password.', 'err'); redirect('/login');
    }
    page('Log in', '<div class="card auth"><h1>Welcome back</h1><p class="muted">Sign in to redeem box codes and track your rewards.</p><form method="post">' . csrf_field()
        . '<label for="login-email">Email</label><input id="login-email" name="email" type="email" required autocomplete="email">'
        . '<label for="login-pw">Password</label><div class="pw-wrap"><input id="login-pw" name="password" type="password" required autocomplete="current-password"><button type="button" class="pw-toggle" data-pw-toggle>Show</button></div>'
        . '<button class="tape">Log in</button></form><p class="muted" style="margin-top:1rem">New here? <a href="/register">Create an account</a></p>'
        . '<div style="margin-top:1rem;padding-top:.8rem;border-top:1px solid var(--line);font-size:0.83rem;color:var(--mut)">'
        . '<strong>Demo logins:</strong> Admin: <code>admin@example.com</code> / <code>ChangeMe123!</code><br>'
        . 'Demo Customer: <code>sarah.jenkins@example.com</code> / <code>Password123!</code></div></div>');
    exit;
}

if ($path === '/logout') { require_post(); session_destroy(); redirect('/'); }

// ---------- Account (Customer & Admin) ----------
if ($path === '/account') {
    $u = require_user();
    if ($method === 'POST') {
        require_post();
        $do = $_POST['do'] ?? '';
        if ($do === 'profile') {
            $name = trim((string)($_POST['name'] ?? ''));
            if ($svc->updateProfile((int)$u['id'], $name)) {
                flash('Profile updated.');
            } else {
                flash('Please enter a valid name.', 'err');
            }
            redirect('/account');
        } elseif ($do === 'password') {
            $curPw = (string)($_POST['current_password'] ?? '');
            $newPw = (string)($_POST['new_password'] ?? '');
            $cnfPw = (string)($_POST['confirm_password'] ?? '');
            if ($newPw !== $cnfPw) {
                flash('New passwords do not match.', 'err');
                redirect('/account');
            }
            $minLen = $u['role'] === 'admin' ? 10 : 8;
            $res = $svc->changePassword((int)$u['id'], $curPw, $newPw, $minLen);
            flash($res['message'], $res['ok'] ? 'ok' : 'err');
            redirect('/account');
        }
    }
    $minLen = $u['role'] === 'admin' ? 10 : 8;
    $b = '<div class="card"><div class="card-head"><div><h1>Account settings</h1><p class="muted" style="margin:0">'
       . h($u['email']) . ' &middot; ' . badge($u['role']) . ' &middot; Member since ' . h(substr((string)$u['created_at'], 0, 10)) . '</p></div></div></div>'
       . '<div class="split">'
       . '<div class="card"><h2>Profile</h2><form method="post">' . csrf_field() . '<input type="hidden" name="do" value="profile">'
       . '<label for="acc-name">Display name</label><input id="acc-name" name="name" value="' . h($u['name']) . '" required maxlength="80">'
       . '<p style="margin-top:1rem"><button class="tape">Save profile</button></p></form></div>'
       . '<div class="card"><h2>Change password</h2><form method="post">' . csrf_field() . '<input type="hidden" name="do" value="password">'
       . '<label for="acc-cur">Current password</label><div class="pw-wrap"><input id="acc-cur" name="current_password" type="password" required autocomplete="current-password"><button type="button" class="pw-toggle" data-pw-toggle>Show</button></div>'
       . '<label for="acc-new">New password (min ' . $minLen . ' characters)</label><div class="pw-wrap"><input id="acc-new" name="new_password" type="password" required minlength="' . $minLen . '" autocomplete="new-password"><button type="button" class="pw-toggle" data-pw-toggle>Show</button></div>'
       . '<label for="acc-cnf">Confirm new password</label><div class="pw-wrap"><input id="acc-cnf" name="confirm_password" type="password" required minlength="' . $minLen . '" autocomplete="new-password"><button type="button" class="pw-toggle" data-pw-toggle>Show</button></div>'
       . '<p style="margin-top:1rem"><button>Update password</button></p></form></div>'
       . '</div>';
    page('Account settings', $b, $u);
    exit;
}

// ---------- Statement Export (Customer) ----------
if ($path === '/statement') {
    $u = require_user();
    $hist = $svc->ledgerHistory((int)$u['id'], 500);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="points-statement-' . (int)$u['id'] . '.csv"');
    header('Cache-Control: no-store');
    echo "date_utc,activity,details,points\n";
    foreach ($hist as $r) {
        $cleanDetail = str_replace(['"', "\n", "\r"], ['""', ' ', ' '], (string)($r['detail'] ?? ''));
        echo '"' . $r['created_at'] . '","' . $r['reason'] . '","' . $cleanDetail . '",' . (int)$r['delta'] . "\n";
    }
    exit;
}

// ---------- Customer Dashboard ----------
if ($path === '/dashboard') {
    $u = require_user();
    $summary = $svc->customerSummary((int)$u['id']);
    $bal = $summary['balance'];
    $tier = $summary['tier'];
    $feed = $svc->recentActivity(6);
    $rewards = $db->query('SELECT * FROM rewards WHERE active = 1 ORDER BY cost')->fetchAll();
    $next = null;
    $affordableCount = 0;
    foreach ($rewards as $r) {
        if ($r['stock'] > 0 && $bal >= $r['cost']) $affordableCount++;
        if ($next === null && $r['stock'] > 0 && $r['cost'] > $bal) $next = $r;
    }
    $claims = $svc->customerClaims((int)$u['id'], 25);
    $hist = $svc->ledgerHistory((int)$u['id'], 25);

    $tickerHtml = '';
    if ($feed) {
        $tickerHtml = '<div class="ticker-banner"><span class="ticker-badge">' . svg_icon('fire', 14) . ' Live Activity</span><div class="ticker-content">';
        foreach ($feed as $item) {
            $tickerHtml .= '<span class="ticker-item">' . $item['icon'] . ' <strong>' . h($item['text']) . '</strong></span>';
        }
        $tickerHtml .= '</div></div>';
    }

    $b = $tickerHtml . '<div class="balance-hero"><div>'
       . '<div style="display:flex;align-items:center;gap:.6rem;margin-bottom:.3rem"><p class="muted" style="margin:0">Available points balance</p>'
       . tier_badge($tier) . '</div>'
       . '<div class="pts">' . $bal . ' <span style="font-size:1.15rem;font-weight:700">points</span></div>'
       . '<div class="balance-stats">'
       . '<div><span>Lifetime earned</span><b>' . $summary['earned'] . ' pts</b></div>'
       . '<div><span>Boxes redeemed</span><b>' . $summary['boxes_redeemed'] . '</b></div>'
       . '<div><span>Points spent</span><b>' . $summary['spent'] . '</b></div>'
       . '<div><span>Today\'s limit</span><b>' . $summary['redeemed_today'] . ' / ' . $summary['daily_limit'] . '</b></div>'
       . '</div></div>'
       . '<div class="tier-card">'
       . '<div class="tier-card-top"><strong>VIP Tier: ' . h($tier['tier']) . '</strong>' . h($tier['icon']) . '</div>'
       . '<div class="progress" role="progressbar" aria-valuenow="' . $tier['progress_pct'] . '" aria-valuemin="0" aria-valuemax="100"><i style="width:' . $tier['progress_pct'] . '%"></i></div>'
       . '<div style="display:flex;justify-content:space-between;font-size:0.8rem;color:var(--mut)">'
       . '<span>' . ($tier['next'] ? ($tier['pts_needed'] . ' pts to ' . h($tier['next_name'])) : 'Max tier achieved!') . '</span>'
       . '<span>' . $tier['progress_pct'] . '%</span></div>'
       . '<p class="perk">' . svg_icon('trophy', 13) . ' ' . h($tier['perk']) . '</p>'
       . '</div></div>';

    if ($next) {
        $pct = max(0, min(100, (int)floor($bal / $next['cost'] * 100)));
        $b .= '<div class="card" style="margin-bottom:1.2rem;display:flex;align-items:center;gap:1.5rem;flex-wrap:wrap">'
            . '<div style="flex:1;min-width:240px"><strong>' . max(0, $next['cost'] - $bal) . ' more points</strong> to unlock <strong>' . h($next['name']) . '</strong>'
            . '<div class="progress" role="progressbar" aria-valuenow="' . $pct . '" aria-valuemin="0" aria-valuemax="100"><i style="width:' . $pct . '%"></i></div>'
            . '<span class="muted">' . $pct . '% of goal reached' . ($affordableCount > 0 ? ' &middot; ' . $affordableCount . ' reward(s) ready to claim now!' : '') . '</span></div>'
            . '<a class="btn tape sm" href="#rewards-section">Browse rewards</a></div>';
    }

    $limitReached = $summary['redeemed_today'] >= $summary['daily_limit'];
    $b .= '<div class="label" style="margin-bottom:1.35rem"><h2>Enter the secret code from your box</h2>'
        . ($limitReached ? '<p class="muted" style="color:var(--bad);font-weight:700">Daily redemption limit reached (' . $summary['daily_limit'] . '/24h). You can redeem more codes tomorrow.</p>' : '')
        . '<form method="post" action="/redeem">' . csrf_field()
        . '<div class="code-entry"><input id="box-code" class="code" name="code" placeholder="XXXX-XXXX-XXXX" autocomplete="off" autocapitalize="characters" spellcheck="false" maxlength="20" required aria-label="Box code">'
        . '<button type="button" class="btn ghost" data-paste-target="box-code">Paste</button>'
        . '<button class="btn tape">Add points</button></div>'
        . '<div class="code-meta"><span>Dashes added automatically &middot; letters aren\'t case sensitive</span><span class="code-count" data-code-count>0 / 12 characters</span></div>'
        . '</form>'
        . '<div style="margin-top:.8rem;display:flex;gap:.5rem;align-items:center;flex-wrap:wrap"><span class="muted" style="font-size:0.8rem">Demo code:</span>'
        . '<button type="button" class="demo-code-pill" data-demo-code="7K2M-9QXA-B4TD">7K2M-9QXA-B4TD</button></div>'
        . '</div>';

    $b .= '<div id="rewards-section" class="card"><div class="card-head"><h2>Rewards catalogue</h2><span class="muted">' . count($rewards) . ' reward(s) available</span></div>';
    if (!$rewards) {
        $b .= '<p class="empty">No rewards are available yet. Check back soon.</p>';
    } else {
        $b .= '<div class="rewards">';
        foreach ($rewards as $r) {
            $can = $r['stock'] > 0 && $bal >= $r['cost'];
            $pct = $r['cost'] > 0 ? max(0, min(100, (int)floor($bal / $r['cost'] * 100))) : 0;
            $b .= '<div class="reward' . ($can ? ' ready' : '') . '">'
                . '<div class="reward-top"><strong>' . h($r['name']) . '</strong>'
                . '<span class="badge ' . ($r['stock'] > 0 ? 'active' : 'voided') . '">' . ($r['stock'] > 0 ? (int)$r['stock'] . ' left' : 'Sold out') . '</span></div>'
                . '<span class="cost">' . (int)$r['cost'] . ' pts</span>';
            if (!$can && $r['stock'] > 0) {
                $b .= '<div class="progress" style="height:6px"><i style="width:' . $pct . '%"></i></div>';
            }
            $b .= ($can
                ? '<form method="post" action="/claim" data-confirm="Spend ' . (int)$r['cost'] . ' points on ' . h($r['name']) . '?">' . csrf_field() . '<input type="hidden" name="reward_id" value="' . (int)$r['id'] . '"><button class="btn tape">Claim reward</button></form>'
                : '<form><button type="button" class="btn ghost" disabled>' . ($r['stock'] > 0 ? 'Need ' . ($r['cost'] - $bal) . ' more pts' : 'Sold out') . '</button></form>')
                . '</div>';
        }
        $b .= '</div>';
    }
    $b .= '</div>';

    $b .= '<div class="card"><div class="card-head"><h2>My reward claims</h2><span class="muted">' . count($claims) . ' claim(s)</span></div>'
        . '<div class="table-wrap"><table><thead><tr><th>Date (UTC)</th><th>Reward</th><th class="num">Cost</th><th>Status</th><th>Delivery update / Note</th></tr></thead><tbody>';
    if (!$claims) {
        $b .= empty_row(5, 'You have not claimed any rewards yet.');
    } else {
        foreach ($claims as $cl) {
            $b .= '<tr><td>' . h($cl['created_at']) . '</td><td><strong>' . h($cl['reward_name']) . '</strong></td>'
                . '<td class="num">' . (int)$cl['cost'] . ' pts</td>'
                . '<td>' . badge($cl['status']) . '</td>'
                . '<td class="wrap muted">' . ($cl['note'] ? h($cl['note']) : ($cl['status'] === 'pending' ? 'Awaiting factory dispatch' : '—')) . '</td></tr>';
        }
    }
    $b .= '</tbody></table></div></div>';

    $b .= '<div class="card"><div class="card-head"><h2>Points history</h2>'
        . '<div class="cta" style="margin:0"><a class="btn ghost sm" href="/statement">' . svg_icon('download', 14) . ' Export CSV</a>'
        . '<button type="button" class="btn ghost sm" onclick="window.print()">Print statement</button></div></div>'
        . '<div class="table-wrap"><table><thead><tr><th>Date (UTC)</th><th>Activity</th><th>Details</th><th class="num">Points</th></tr></thead><tbody>';
    $labels = ['purchase' => 'Box code redeemed', 'reward' => 'Reward claimed', 'refund' => 'Claim refunded', 'reversal' => 'Points reversed', 'adjustment' => 'Account adjustment'];
    if (!$hist) {
        $b .= empty_row(4, 'No points yet. Enter your first box code above.');
    } else {
        foreach ($hist as $r) {
            $d = (int)$r['delta'];
            $b .= '<tr><td>' . h($r['created_at']) . '</td>'
                . '<td>' . h($labels[$r['reason']] ?? ucfirst((string)$r['reason'])) . '</td>'
                . '<td class="wrap muted">' . ($r['detail'] !== '' ? h($r['detail']) : '—') . '</td>'
                . '<td class="num ' . ($d >= 0 ? 'pos' : 'neg') . '">' . ($d > 0 ? '+' : '') . $d . '</td></tr>';
        }
    }
    $b .= '</tbody></table></div></div>';
    page('My rewards', $b, $u);
    exit;
}

if ($path === '/redeem') {
    $u = require_user(); require_post();
    $r = $svc->redeem((int)$u['id'], ip(), (string)($_POST['code'] ?? ''));
    flash($r['message'], $r['ok'] ? 'ok' : 'err'); redirect('/dashboard');
}

if ($path === '/claim') {
    $u = require_user(); require_post();
    $r = $svc->claimReward((int)$u['id'], (int)($_POST['reward_id'] ?? 0));
    flash($r['message'], $r['ok'] ? 'ok' : 'err'); redirect('/dashboard');
}

// ---------- Admin ----------
if (str_starts_with($path, '/admin')) {
    require __DIR__ . '/admin.php';
    exit;
}
http_response_code(404);
page('Not found', '<div class="card"><h1>Page not found</h1><p>No page at <code>' . h($path) . '</code>.</p><p class="muted">Server saw: URL <code>' . h($_SERVER['REQUEST_URI']) . '</code> &middot; install folder <code>' . h(BASE === '' ? '(none)' : BASE) . '</code> &middot; app v' . h(APP_VERSION) . '. <a href="/">Go to the home page</a>.</p></div>', me());
