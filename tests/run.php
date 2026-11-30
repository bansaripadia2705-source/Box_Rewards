<?php
declare(strict_types=1);
// Run: php tests/run.php   (no dependencies; uses a throwaway SQLite file)
require __DIR__ . '/../src/Env.php';
require __DIR__ . '/../src/Db.php';
require __DIR__ . '/../src/Loyalty.php';

$pass = 0; $fail = 0;
function check(string $name, bool $cond): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  $name\n"; } else { $fail++; echo "  FAIL  $name\n"; }
}

// Child mode for the concurrency test: php tests/run.php --child <db> <userId> <code>
if (($argv[1] ?? '') === '--child') {
    $svc = new Loyalty(Db::connect($argv[2]), 'test-pepper-0123456789abcdef', 50, 15, 50);
    echo json_encode($svc->redeem((int)$argv[3], '9.9.9.' . $argv[3], $argv[4]));
    exit;
}

$dbFile = sys_get_temp_dir() . '/loyalty_test_' . getmypid() . '.sqlite';
@unlink($dbFile);
$db = Db::connect($dbFile);
if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') { // DB_DRIVER=mysql: wipe tables so the run starts clean
    $name = (string)Env::get('DB_NAME', 'loyalty');
    if (!str_ends_with($name, '_test') && getenv('ALLOW_DESTRUCTIVE_TESTS') !== '1') {
        fwrite(STDERR, "REFUSING to run: these tests TRUNCATE every table and DB_NAME='$name' is not a *_test database.\n"
                     . "Use a separate database (e.g. loyalty_test) or set ALLOW_DESTRUCTIVE_TESTS=1.\n");
        exit(2);
    }
    echo "(running against MySQL/MariaDB database '$name')\n";
    $db->exec('SET FOREIGN_KEY_CHECKS=0');
    foreach (['attempts','reward_claims','rewards','ledger','codes','batches','products','users'] as $t) $db->exec("TRUNCATE TABLE $t");
    $db->exec('SET FOREIGN_KEY_CHECKS=1');
}
$svc = new Loyalty($db, 'test-pepper-0123456789abcdef', 5, 15, 3);

function user(PDO $db, string $email): int {
    $db->prepare("INSERT INTO users (email,name,password_hash,created_at) VALUES (?,?,?,?)")
       ->execute([$email, $email, 'x', Loyalty::now()]);
    return (int)$db->lastInsertId();
}
$db->exec("INSERT INTO products (name, points) VALUES ('Widget box', 10)");
$alice = user($db, 'alice@x.com'); $bob = user($db, 'bob@x.com'); $carol = user($db, 'carol@x.com');

echo "Code generation\n";
$b = $svc->generateBatch(1, 50, 'test');
check('generates requested quantity', count($b['codes']) === 50);
check('all codes unique', count(array_unique($b['codes'])) === 50);
check('format XXXX-XXXX-XXXX', (bool)preg_match('/^[0-9A-Z]{4}-[0-9A-Z]{4}-[0-9A-Z]{4}$/', $b['codes'][0]));
$stored = $db->query('SELECT code_hash FROM codes')->fetchAll(PDO::FETCH_COLUMN);
check('plain code is NOT stored in DB', !in_array(str_replace('-', '', $b['codes'][0]), $stored, true));
check('stored value is 64-char hmac', strlen($stored[0]) === 64);

echo "Normalisation\n";
$c0 = str_replace('-', '', $b['codes'][0]);
check('lowercase + spaces accepted', Loyalty::normalize(strtolower(substr($c0,0,4).' '.substr($c0,4,4).' '.substr($c0,8))) === $c0);
check('O/I/L mapped to 0/1/1', Loyalty::normalize('OIL0OIL0OIL0') === '011001100110');
check('too short rejected', Loyalty::normalize('ABC') === null);
check('SQL-ish input rejected', Loyalty::normalize("' OR 1=1 --") === null);

echo "Redemption\n";
$r = $svc->redeem($alice, '1.1.1.1', $b['codes'][0]);
check('valid code succeeds', $r['ok'] && $r['points'] === 10);
check('balance credited', $svc->balance($alice) === 10);
$r = $svc->redeem($alice, '1.1.1.1', $b['codes'][0]);
check('same user cannot reuse code', !$r['ok'] && $svc->balance($alice) === 10);
$r = $svc->redeem($bob, '2.2.2.2', $b['codes'][0]);
check('other user cannot reuse code', !$r['ok'] && $svc->balance($bob) === 0);
check('unknown code rejected', !$svc->redeem($bob, '2.2.2.2', 'ZZZZ-ZZZZ-ZZZZ')['ok']);

echo "Concurrency (4 parallel processes, same code)\n";
$target = $b['codes'][1];
$procs = [];
foreach ([$alice, $bob, $carol, $alice] as $i => $uid) {
    $cmd = sprintf('%s %s --child %s %d %s', escapeshellarg(PHP_BINARY), escapeshellarg(__FILE__), escapeshellarg($dbFile), $uid, escapeshellarg($target));
    $procs[] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
}
$wins = 0;
foreach ($procs as $i => $p) {
    $out = stream_get_contents($pipes[$i][1]); proc_close($p);
    $pos = strrpos($out, '{');
    $j = $pos !== false ? json_decode(substr($out, $pos), true) : null;
    if ($j && !empty($j['ok'])) $wins++;
}
check('exactly one parallel redemption wins', $wins === 1);
$total = (int)$db->query("SELECT COUNT(*) FROM ledger WHERE reason='purchase'")->fetchColumn();
check('exactly 2 purchase ledger rows overall (no double credit)', $total === 2);

echo "Brute-force lockout\n";
$db2 = Db::connect($dbFile);
$mallory = user($db2, 'mallory@x.com');
for ($i = 0; $i < 5; $i++) $svc->redeem($mallory, '6.6.6.6', 'ZZZZ-ZZZZ-ZZ' . $i . $i);
$good = $b['codes'][2];
$r = $svc->redeem($mallory, '6.6.6.6', $good);
check('locked out after 5 failures, even with a valid code', !$r['ok'] && str_contains($r['message'], 'Too many'));
$r = $svc->redeem($carol, '6.6.6.6', $b['codes'][3]);
check('lockout also applies per IP (new account, same IP)', !$r['ok']);
$r = $svc->redeem($carol, '7.7.7.7', $b['codes'][3]);
check('other IP/user unaffected', $r['ok']);

echo "Daily limit\n";
$dave = user($db, 'dave@x.com');
$ok = 0; for ($i = 4; $i < 9; $i++) if ($svc->redeem($dave, '8.8.8.8', $b['codes'][$i])['ok']) $ok++;
check('daily limit of 3 enforced', $ok === 3);

echo "Void batch / reversal\n";
$b2 = $svc->generateBatch(1, 3, 'stolen pallet');
$svc->voidBatch($b2['batch_id']);
$r = $svc->redeem($alice, '3.3.3.3', $b2['codes'][0]);
check('voided batch code is rejected', !$r['ok']);
$before = $svc->balance($alice);
$codeId = (int)$db->query("SELECT id FROM codes WHERE redeemed_by = $alice LIMIT 1")->fetchColumn();
check('reversal claws back points', $svc->reverseRedemption($codeId) && $svc->balance($alice) === $before - 10);
check('reversal cannot be applied twice', !$svc->reverseRedemption($codeId));

echo "Blocked user\n";
$db->exec("UPDATE users SET status='blocked' WHERE id = $bob");
check('blocked user cannot redeem', !$svc->redeem($bob, '4.4.4.4', $b['codes'][20])['ok']);

echo "Rewards\n";
$db->exec("INSERT INTO rewards (name,cost,stock) VALUES ('Mug',15,1)");
$eve = user($db, 'eve@x.com');
check('cannot claim without enough points', !$svc->claimReward($eve, 1)['ok']);
$svc->redeem($eve, '5.5.5.5', $b['codes'][30]); $svc->redeem($eve, '5.5.5.5', $b['codes'][31]);
check('can claim with enough points', $svc->claimReward($eve, 1)['ok'] && $svc->balance($eve) === 5);
$svc->redeem($carol, '7.7.7.7', $b['codes'][32]);
check('out-of-stock reward refused', !$svc->claimReward($carol, 1)['ok']);
$claimId = (int)$db->query('SELECT id FROM reward_claims LIMIT 1')->fetchColumn();
check('reject refunds points and restocks', $svc->rejectClaim($claimId) && $svc->balance($eve) === 20
      && (int)$db->query('SELECT stock FROM rewards')->fetchColumn() === 1);
check('reject cannot be repeated (no double refund)', !$svc->rejectClaim($claimId) && $svc->balance($eve) === 20);

echo "Code lookup, claim fulfilment, adjustments & profile\n";
$lkActive = $svc->lookupCode($b['codes'][33]);
check('lookup finds unredeemed active code', $lkActive['ok'] && $lkActive['data']['status'] === 'active' && $lkActive['data']['redeemed_by'] === null);
$lkRedeemed = $svc->lookupCode($b['codes'][30]);
check('lookup finds redeemed code + redeemer', $lkRedeemed['ok'] && $lkRedeemed['data']['status'] === 'redeemed' && $lkRedeemed['data']['redeemed_email'] === 'eve@x.com');
check('lookup rejects malformed code', !$svc->lookupCode('BAD')['ok'] && $svc->lookupCode('BAD')['status'] === 'malformed');
check('lookup reports unknown valid-format code', !$svc->lookupCode('ZZZZ-ZZZZ-ZZZ9')['ok'] && $svc->lookupCode('ZZZZ-ZZZZ-ZZZ9')['status'] === 'not_found');

check('fulfil claim saves note and updates customerClaims',
    $svc->claimReward($eve, 1)['ok']
    && ($cid2 = (int)$db->query("SELECT id FROM reward_claims WHERE status='pending' ORDER BY id DESC LIMIT 1")->fetchColumn()) > 0
    && $svc->fulfilClaim($cid2, 'Shipped via Courier #123')
    && !$svc->fulfilClaim($cid2, 'Again')
    && $svc->customerClaims($eve)[0]['status'] === 'fulfilled'
    && $svc->customerClaims($eve)[0]['note'] === 'Shipped via Courier #123'
);

$adj = $svc->adjustPoints($eve, 15, 'Damaged box goodwill');
check('manual points adjustment works', $adj['ok'] && $svc->balance($eve) === 20);
check('zero/empty adjustment rejected', !$svc->adjustPoints($eve, 0, 'test')['ok'] && !$svc->adjustPoints($eve, 10, '')['ok']);

$sum = $svc->customerSummary($eve);
check('customerSummary returns accurate totals', $sum['balance'] === 20 && $sum['boxes_redeemed'] === 2 && $sum['claims_count'] === 2);
$hist = $svc->ledgerHistory($eve);
check('ledgerHistory enriches product/reward details', count($hist) >= 4 && $hist[0]['detail'] === 'Damaged box goodwill');

check('updateProduct & updateReward succeed', $svc->updateProduct(1, 'Widget Box Pro', 15) && $svc->updateReward(1, 'Ceramic Mug', 20, 3));
check('updateProfile updates name', $svc->updateProfile($eve, 'Eve Updated') && $db->query("SELECT name FROM users WHERE id = $eve")->fetchColumn() === 'Eve Updated');
$db->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash('oldpass123', PASSWORD_DEFAULT), $eve]);
check('changePassword rejects wrong current password', !$svc->changePassword($eve, 'wrongpass', 'newpass123')['ok']);
check('changePassword updates with valid current password', $svc->changePassword($eve, 'oldpass123', 'newpass123')['ok']);

echo "VIP Tiers & Recent Activity\n";
check('tierInfo calculates Bronze tier', Loyalty::tierInfo(50)['tier'] === 'Bronze' && Loyalty::tierInfo(50)['pts_needed'] === 50);
check('tierInfo calculates Silver tier', Loyalty::tierInfo(150)['tier'] === 'Silver' && Loyalty::tierInfo(150)['pts_needed'] === 150);
check('tierInfo calculates Gold tier', Loyalty::tierInfo(350)['tier'] === 'Gold' && Loyalty::tierInfo(350)['pts_needed'] === 250);
check('tierInfo calculates Platinum tier', Loyalty::tierInfo(650)['tier'] === 'Platinum' && Loyalty::tierInfo(650)['progress_pct'] === 100);

$act = $svc->recentActivity(5);
check('recentActivity returns populated activity feed', count($act) > 0 && isset($act[0]['text']));

echo "\n$pass passed, $fail failed\n";
@unlink($dbFile);
exit($fail ? 1 : 0);
