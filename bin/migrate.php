<?php
declare(strict_types=1);
// Usage: php bin/migrate.php [--seed]
require __DIR__ . '/../src/bootstrap.php';
$db = app_db();
echo "Schema ready.\n";

$email = Env::get('ADMIN_EMAIL');
$pass = Env::get('ADMIN_PASSWORD');
$has = (int)$db->query("SELECT COUNT(*) FROM users WHERE role='admin'")->fetchColumn();
if (!$has) {
    if (!$email || !$pass || str_starts_with($pass, 'change-me')) {
        $email = 'admin@example.com';
        $pass = 'ChangeMe123!';
    }
    $db->prepare("INSERT INTO users (email,name,password_hash,role,created_at) VALUES (?,?,?,?,?)")
       ->execute([strtolower($email), 'Factory Owner (Admin)', password_hash($pass, PASSWORD_DEFAULT), 'admin', Loyalty::now()]);
    echo "Admin created: $email\n";
}

if (in_array('--seed', $argv, true)) {
    // 1. Products
    if (!(int)$db->query('SELECT COUNT(*) FROM products')->fetchColumn()) {
        $db->exec("INSERT INTO products (name, points, active) VALUES
            ('Standard Box (12 units)', 10, 1),
            ('Premium Box (6 units)', 25, 1),
            ('Master Collector Crate (48 units)', 75, 1),
            ('Limited Edition Holiday Box', 50, 1)");
        echo "Products seeded.\n";
    }

    // 2. Rewards
    if (!(int)$db->query('SELECT COUNT(*) FROM rewards')->fetchColumn()) {
        $db->exec("INSERT INTO rewards (name, cost, stock, active) VALUES
            ('$5 Digital Instant Voucher', 50, 150, 1),
            ('Stainless Steel Branded Tumbler', 100, 42, 1),
            ('Organic Canvas Heavy Tote Bag', 150, 28, 1),
            ('15% VIP Customer Discount Voucher', 200, 95, 1),
            ('Insulated Thermal Flask (750ml)', 300, 19, 1),
            ('Luxury Factory Gift Hamper Basket', 500, 4, 1),
            ('Gold Collector Commemorative Jacket', 850, 3, 1)");
        echo "Rewards seeded.\n";
    }

    // 3. Demo Customers (Password: Password123!)
    $custCount = (int)$db->query("SELECT COUNT(*) FROM users WHERE role='customer'")->fetchColumn();
    if ($custCount === 0) {
        $custPw = password_hash('Password123!', PASSWORD_DEFAULT);
        $demoUsers = [
            ['sarah.jenkins@example.com', 'Sarah Jenkins', 'active', -86400 * 6],
            ['marcus.vance@example.com', 'Marcus Vance', 'active', -86400 * 5],
            ['priya.sharma@example.com', 'Priya Sharma', 'active', -86400 * 5],
            ['david.kim@example.com', 'David Kim', 'active', -86400 * 4],
            ['elena.rostova@example.com', 'Elena Rostova', 'active', -86400 * 3],
            ['carlos.mendez@example.com', 'Carlos Mendez', 'active', -86400 * 2],
            ['aisha.patel@example.com', 'Aisha Patel', 'active', -86400 * 2],
            ['liam.oconnor@example.com', "Liam O'Connor", 'blocked', -86400 * 1],
        ];
        $insUser = $db->prepare("INSERT INTO users (email, name, password_hash, role, status, created_at) VALUES (?,?,?,'customer',?,?)");
        $uids = [];
        foreach ($demoUsers as $du) {
            $insUser->execute([$du[0], $du[1], $custPw, $du[2], Loyalty::now($du[3])]);
            $uids[$du[0]] = (int)$db->lastInsertId();
        }
        echo "Demo customers created (password for all demo customers: Password123!).\n";

        // Seed batches
        $db->exec("INSERT INTO batches (product_id, quantity, note, status, created_at) VALUES
            (1, 1000, 'Production Line A · Standard Run', 'active', '" . Loyalty::now(-86400 * 6) . "'),
            (2, 500, 'Production Line B · Premium Specialty', 'active', '" . Loyalty::now(-86400 * 5) . "'),
            (3, 200, 'Warehouse West · Master Crate Batch', 'active', '" . Loyalty::now(-86400 * 4) . "'),
            (4, 50, 'Pallet P-4 · Voided (Damaged in Transit)', 'voided', '" . Loyalty::now(-86400 * 3) . "')");

        // Seed realistic ledger entries
        $insL = $db->prepare("INSERT INTO ledger (user_id, delta, reason, ref, created_at) VALUES (?,?,?,?,?)");
        $sarah = $uids['sarah.jenkins@example.com'];
        $marcus = $uids['marcus.vance@example.com'];
        $priya = $uids['priya.sharma@example.com'];
        $david = $uids['david.kim@example.com'];
        $elena = $uids['elena.rostova@example.com'];
        $carlos = $uids['carlos.mendez@example.com'];
        $aisha = $uids['aisha.patel@example.com'];

        // Sarah: +10, +25, +75, +25, -100 (claimed Tumbler), +25 => 60 pts
        $insL->execute([$sarah, 10, 'purchase', 'code:demo-1', Loyalty::now(-86400 * 5)]);
        $insL->execute([$sarah, 25, 'purchase', 'code:demo-2', Loyalty::now(-86400 * 4)]);
        $insL->execute([$sarah, 75, 'purchase', 'code:demo-3', Loyalty::now(-86400 * 3)]);
        $insL->execute([$sarah, 25, 'purchase', 'code:demo-4', Loyalty::now(-86400 * 2)]);
        $insL->execute([$sarah, -100, 'reward', 'claim:1', Loyalty::now(-86400 * 2 + 3600)]);
        $insL->execute([$sarah, 25, 'purchase', 'code:demo-5', Loyalty::now(-86400 * 1)]);

        // Marcus: +25, +75, +25 => 125 pts (pending claim for 200 voucher will test pending)
        $insL->execute([$marcus, 75, 'purchase', 'code:demo-6', Loyalty::now(-86400 * 4)]);
        $insL->execute([$marcus, 75, 'purchase', 'code:demo-7', Loyalty::now(-86400 * 3)]);
        $insL->execute([$marcus, 75, 'purchase', 'code:demo-8', Loyalty::now(-86400 * 2)]);

        // Priya: +75, +75, +50, -50 (claimed $5 voucher), +25 => 175 pts
        $insL->execute([$priya, 75, 'purchase', 'code:demo-9', Loyalty::now(-86400 * 4)]);
        $insL->execute([$priya, 75, 'purchase', 'code:demo-10', Loyalty::now(-86400 * 3)]);
        $insL->execute([$priya, 50, 'purchase', 'code:demo-11', Loyalty::now(-86400 * 2)]);
        $insL->execute([$priya, -50, 'reward', 'claim:2', Loyalty::now(-86400 * 2 + 1800)]);
        $insL->execute([$priya, 25, 'purchase', 'code:demo-12', Loyalty::now(-86400 * 1)]);

        // David: +75, +75, +75, +75, +75, +75, -500 (Gift Hamper), +75, +75 => 200 pts
        for ($k = 0; $k < 6; $k++) {
            $insL->execute([$david, 75, 'purchase', 'code:demo-d' . $k, Loyalty::now(-86400 * 4 + $k * 3600)]);
        }
        $insL->execute([$david, -500, 'reward', 'claim:3', Loyalty::now(-86400 * 2)]);
        $insL->execute([$david, 75, 'purchase', 'code:demo-d6', Loyalty::now(-86400 * 1)]);
        $insL->execute([$david, 75, 'purchase', 'code:demo-d7', Loyalty::now(-3600 * 4)]);

        // Elena: +25, +25, -100, +100 (refunded rejected claim) => 50 pts
        $insL->execute([$elena, 25, 'purchase', 'code:demo-e1', Loyalty::now(-86400 * 3)]);
        $insL->execute([$elena, 25, 'purchase', 'code:demo-e2', Loyalty::now(-86400 * 2)]);
        $insL->execute([$elena, -100, 'reward', 'claim:4', Loyalty::now(-86400 * 2 + 3600)]);
        $insL->execute([$elena, 100, 'refund', 'claim:4', Loyalty::now(-86400 * 2 + 7200)]);

        // Carlos & Aisha
        $insL->execute([$carlos, 25, 'purchase', 'code:demo-c1', Loyalty::now(-86400 * 2)]);
        $insL->execute([$aisha, 75, 'purchase', 'code:demo-a1', Loyalty::now(-86400 * 2)]);
        $insL->execute([$aisha, 75, 'purchase', 'code:demo-a2', Loyalty::now(-86400 * 1)]);

        // Seed Claims
        $insC = $db->prepare("INSERT INTO reward_claims (id, user_id, reward_id, cost, status, note, updated_at, created_at) VALUES (?,?,?,?,?,?,?,?)");
        $insC->execute([1, $sarah, 2, 100, 'fulfilled', 'Dispatched via Royal Mail RM-492109', Loyalty::now(-86400 * 1), Loyalty::now(-86400 * 2 + 3600)]);
        $insC->execute([2, $priya, 1, 50, 'fulfilled', 'Digital voucher emailed directly to priya.sharma@example.com', Loyalty::now(-86400 * 2 + 3600), Loyalty::now(-86400 * 2 + 1800)]);
        $insC->execute([3, $david, 6, 500, 'fulfilled', 'Shipped via FedEx Priority Tracking #FX-99218274', Loyalty::now(-86400 * 1), Loyalty::now(-86400 * 2)]);
        $insC->execute([4, $elena, 2, 100, 'rejected', 'Shipping address outside courier zone; points refunded', Loyalty::now(-86400 * 2 + 7200), Loyalty::now(-86400 * 2 + 3600)]);
        $insC->execute([5, $marcus, 4, 200, 'pending', null, null, Loyalty::now(-7200)]);
        $insC->execute([6, $aisha, 3, 150, 'pending', null, null, Loyalty::now(-3600)]);

        // Seed Attempts
        $insAtt = $db->prepare("INSERT INTO attempts (user_id, ip, outcome, created_at) VALUES (?,?,?,?)");
        $insAtt->execute([$sarah, '192.168.1.45', 'success', Loyalty::now(-86400 * 1)]);
        $insAtt->execute([$priya, '192.168.1.102', 'success', Loyalty::now(-86400 * 1)]);
        $insAtt->execute([$david, '192.168.1.88', 'success', Loyalty::now(-12000)]);
        $insAtt->execute([null, '198.51.100.44', 'invalid', Loyalty::now(-7200)]);
        $insAtt->execute([null, '198.51.100.44', 'invalid', Loyalty::now(-7150)]);
        $insAtt->execute([null, '198.51.100.44', 'invalid', Loyalty::now(-7100)]);
        $insAtt->execute([null, '198.51.100.44', 'invalid', Loyalty::now(-7050)]);
        $insAtt->execute([null, '198.51.100.44', 'invalid', Loyalty::now(-7000)]);
        $insAtt->execute([null, '198.51.100.44', 'locked', Loyalty::now(-6950)]);
        $insAtt->execute([$uids['liam.oconnor@example.com'], '203.0.113.19', 'login_fail', Loyalty::now(-3600)]);

        echo "Demo ledger, claims, and audit events seeded successfully.\n";
    }
}
