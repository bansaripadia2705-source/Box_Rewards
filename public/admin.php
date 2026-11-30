<?php
declare(strict_types=1);
// Included by index.php only. $db, $svc, $path, $method are in scope.
$admin = require_admin();

function th(array $cols): string
{
    $out = '<thead><tr>';
    foreach ($cols as $c) {
        if (is_array($c)) $out .= '<th class="' . h($c[1]) . '">' . h($c[0]) . '</th>';
        else $out .= '<th>' . h($c) . '</th>';
    }
    return $out . '</tr></thead><tbody>';
}

function btn(string $action, array $fields, string $label, bool $danger = false, string $confirmMsg = ''): string
{
    $f = '';
    foreach ($fields as $k => $v) $f .= '<input type="hidden" name="' . h($k) . '" value="' . h($v) . '">';
    $confirmAttr = $danger ? ' data-confirm="' . h($confirmMsg !== '' ? $confirmMsg : 'Are you sure? This cannot be undone.') . '"' : '';
    return '<form class="inline" method="post" action="' . h($action) . '"' . $confirmAttr . '>' . csrf_field() . $f
         . '<button class="sm ' . ($danger ? 'danger' : 'ghost') . '">' . h($label) . '</button></form> ';
}

switch ($path) {
case '/admin':
    $s = $svc->stats();
    $rate = $s['codes_issued'] > 0 ? round($s['codes_redeemed'] / $s['codes_issued'] * 100, 1) : 0;
    $cards = [
        ['customers', 'Customers', $s['customers'], 'Registered accounts', ''],
        ['codes_issued', 'Codes issued', $s['codes_issued'], 'Across all batches', ''],
        ['codes_redeemed', 'Codes redeemed', $s['codes_redeemed'], $rate . '% redemption rate', 'accent'],
        ['points_issued', 'Points issued', $s['points_issued'], 'From box codes', ''],
        ['points_outstanding', 'Points outstanding', $s['points_outstanding'], 'Unspent liability', ''],
        ['pending_claims', 'Claims to fulfil', $s['pending_claims'], 'Awaiting action', $s['pending_claims'] > 0 ? 'accent' : ''],
        ['failed_24h', 'Failed attempts (24h)', $s['failed_24h'], 'Invalid codes & logins', $s['failed_24h'] > 0 ? 'warn' : ''],
    ];

    $b = '<div class="card"><div class="card-head"><div><h1>Admin overview</h1><p class="muted" style="margin:0">Live factory loyalty metrics &amp; fraud monitoring</p></div>'
       . '<div class="cta" style="margin:0"><a class="btn tape sm" href="/admin/batches">Generate codes</a><a class="btn ghost sm" href="/admin/claims">Review claims</a></div></div>'
       . ($s['pending_claims'] > 0 ? '<a class="alert" href="/admin/claims"><span>' . $s['pending_claims'] . ' reward claim(s) waiting to be fulfilled</span><span>Review claims &rarr;</span></a>' : '')
       . '<div class="grid">';
    foreach ($cards as [$k, $lbl, $val, $hint, $cls]) {
        $b .= '<div class="stat ' . $cls . '"><b>' . (int)$val . '</b><span>' . h($lbl) . '</span><small>' . h($hint) . '</small></div>';
    }
    $b .= '</div></div>';

    // 14-day chart
    $days = [];
    for ($i = 13; $i >= 0; $i--) $days[gmdate('Y-m-d', time() - $i * 86400)] = 0;
    $cq = $db->prepare('SELECT SUBSTR(redeemed_at,1,10) AS d, COUNT(*) AS c FROM codes WHERE redeemed_by IS NOT NULL AND redeemed_at >= ? GROUP BY SUBSTR(redeemed_at,1,10)');
    $cq->execute([array_key_first($days) . ' 00:00:00']);
    foreach ($cq as $r) if (isset($days[$r['d']])) $days[$r['d']] = (int)$r['c'];
    $sum14 = array_sum($days);
    $max = max(1, ...array_values($days));
    $svg = '<svg class="chart" viewBox="0 0 560 150" role="img" aria-label="Codes redeemed per day, last 14 days">'
         . '<line class="grid" x1="0" y1="25" x2="560" y2="25"/>'
         . '<line class="grid" x1="0" y1="68" x2="560" y2="68"/>'
         . '<line class="axis" x1="0" y1="115" x2="560" y2="115"/>';
    $i = 0;
    foreach ($days as $d => $c) {
        $hh = (int)round($c / $max * 88);
        $x = $i * 40 + 6;
        $svg .= '<rect class="bar" x="' . $x . '" y="' . (115 - max($hh, 2)) . '" width="28" height="' . max($hh, 2) . '" rx="4"><title>' . h($d) . ': ' . $c . ' redeemed</title></rect>'
              . ($c ? '<text class="val" x="' . ($x + 14) . '" y="' . (109 - $hh) . '" text-anchor="middle">' . $c . '</text>' : '')
              . '<text class="ax" x="' . ($x + 14) . '" y="133" text-anchor="middle">' . substr($d, 5, 5) . '</text>';
        $i++;
    }
    $svg .= '</svg>';

    $b .= '<div class="card"><div class="card-head"><h2>Codes redeemed per day <span class="muted">(last 14 days, UTC)</span></h2><span class="muted">' . $sum14 . ' total</span></div>' . $svg . '</div>';

    $batches = $db->query(
        "SELECT b.id, b.status, b.created_at, p.name, b.quantity,
                (SELECT COUNT(*) FROM codes c WHERE c.batch_id=b.id AND c.status='redeemed') AS used
         FROM batches b JOIN products p ON p.id=b.product_id ORDER BY b.id DESC LIMIT 10"
    )->fetchAll();
    $b .= '<div class="card"><div class="card-head"><h2>Redemption rate by batch</h2><a class="btn ghost sm" href="/admin/batches">Manage batches</a></div>'
        . '<div class="table-wrap"><table>' . th(['Batch', 'Product', 'Created (UTC)', 'Status', 'Redeemed']);
    if (!$batches) {
        $b .= empty_row(5, 'No code batches generated yet.');
    } else {
        foreach ($batches as $r) {
            $pct = $r['quantity'] ? min(100, (int)round($r['used'] / $r['quantity'] * 100)) : 0;
            $b .= '<tr><td>#' . (int)$r['id'] . '</td><td>' . h($r['name']) . '</td><td>' . h($r['created_at']) . '</td><td>' . badge($r['status']) . '</td>'
                . '<td><div class="mini"><div class="progress"><i style="width:' . $pct . '%"></i></div><span>' . (int)$r['used'] . ' / ' . (int)$r['quantity'] . ' (' . $pct . '%)</span></div></td></tr>';
        }
    }
    $b .= '</tbody></table></div></div>';

    $susp = $svc->suspicious();
    $b .= '<div class="card"><div class="card-head"><h2>Suspicious activity</h2><span class="muted">5+ failures in last 24h</span></div>'
        . '<div class="table-wrap"><table>' . th(['IP address', 'User', ['Failures', 'num'], 'Last seen (UTC)', 'Action']);
    if (!$susp) {
        $b .= empty_row(5, 'All clear — no suspicious activity detected in the last 24 hours.');
    } else {
        foreach ($susp as $r) {
            $b .= '<tr><td><code>' . h($r['ip']) . '</code></td><td>' . h($r['email'] ?? 'Anonymous / Login') . '</td>'
                . '<td class="num neg">' . (int)$r['failures'] . '</td><td>' . h($r['last_at']) . '</td><td>'
                . ($r['user_id'] ? '<a class="btn ghost sm" href="/admin/customer?id=' . (int)$r['user_id'] . '">Review</a>' : '—') . '</td></tr>';
        }
    }
    $b .= '</tbody></table></div></div>';
    page('Admin overview', $b, $admin);
    break;

case '/admin/products':
    if ($method === 'POST') {
        require_post();
        $do = $_POST['do'] ?? '';
        if ($do === 'add') {
            $n = trim((string)($_POST['name'] ?? ''));
            $pts = (int)($_POST['points'] ?? 0);
            if ($n === '' || $pts < 1) { flash('Product name and positive points are required.', 'err'); redirect('/admin/products'); }
            $db->prepare('INSERT INTO products (name, points) VALUES (?,?)')->execute([$n, $pts]);
            flash("Product \"$n\" added ($pts pts).");
        } elseif ($do === 'edit') {
            $id = (int)($_POST['id'] ?? 0);
            $n = trim((string)($_POST['name'] ?? ''));
            $pts = (int)($_POST['points'] ?? 0);
            if ($svc->updateProduct($id, $n, $pts)) flash('Product updated.');
            else flash('Invalid product name or points.', 'err');
        } elseif ($do === 'toggle') {
            $db->prepare('UPDATE products SET active = 1 - active WHERE id = ?')->execute([(int)($_POST['id'] ?? 0)]);
            flash('Product visibility updated.');
        }
        redirect('/admin/products');
    }

    $products = $db->query(
        'SELECT p.*, (SELECT COUNT(*) FROM batches b WHERE b.product_id = p.id) AS batch_count
         FROM products p ORDER BY p.id DESC'
    )->fetchAll();
    $b = '<div class="split-wide"><div class="card"><div class="card-head"><h1>Products</h1><span class="muted">' . count($products) . ' product(s)</span></div>'
       . '<p class="muted">Each box of a product earns the points shown below.</p>'
       . '<div class="table-wrap"><table>' . th(['ID', 'Name', ['Points', 'num'], ['Batches', 'num'], 'Status', 'Actions']);
    if (!$products) {
        $b .= empty_row(6, 'No products yet. Add your first box product.');
    } else {
        foreach ($products as $r) {
            $edit = '<details class="inline-edit"><summary>Edit</summary><form method="post" style="min-width:240px">'
                  . csrf_field() . '<input type="hidden" name="do" value="edit"><input type="hidden" name="id" value="' . (int)$r['id'] . '">'
                  . '<label>Name</label><input name="name" value="' . h($r['name']) . '" required maxlength="180">'
                  . '<label>Points</label><input name="points" type="number" min="1" value="' . (int)$r['points'] . '" required>'
                  . '<p style="margin:.6rem 0 0"><button class="sm tape">Save</button></p></form></details>';
            $b .= '<tr><td>#' . (int)$r['id'] . '</td><td class="wrap"><strong>' . h($r['name']) . '</strong></td>'
                . '<td class="num">' . (int)$r['points'] . ' pts</td>'
                . '<td class="num">' . (int)$r['batch_count'] . '</td>'
                . '<td>' . badge($r['active'] ? 'active' : 'voided') . '</td>'
                . '<td class="wrap">' . btn('/admin/products', ['do' => 'toggle', 'id' => $r['id']], $r['active'] ? 'Deactivate' : 'Activate') . ' ' . $edit . '</td></tr>';
        }
    }
    $b .= '</tbody></table></div></div>'
        . '<div class="card"><h2>Add product</h2><form method="post">' . csrf_field() . '<input type="hidden" name="do" value="add">'
        . '<label for="prod-name">Product name</label><input id="prod-name" name="name" placeholder="e.g. Family Box (24 units)" required maxlength="180">'
        . '<label for="prod-pts">Points per box</label><input id="prod-pts" name="points" type="number" min="1" value="10" required>'
        . '<p style="margin-top:1rem"><button class="tape">Add product</button></p></form></div></div>';
    page('Products', $b, $admin);
    break;

case '/admin/batches':
    if ($method === 'POST') {
        require_post();
        if (($_POST['do'] ?? '') === 'void') {
            $n = $svc->voidBatch((int)($_POST['id'] ?? 0));
            flash("Batch voided. $n unredeemed code(s) disabled.", 'ok');
            redirect('/admin/batches');
        }
        try {
            $res = $svc->generateBatch((int)($_POST['product_id'] ?? 0), (int)($_POST['quantity'] ?? 0), trim((string)($_POST['note'] ?? '')));
        } catch (InvalidArgumentException $e) {
            flash($e->getMessage(), 'err');
            redirect('/admin/batches');
        }
        // Plain codes exist only in this response: stream as CSV for the print shop, never stored.
        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="batch-' . $res['batch_id'] . '-codes.csv"');
        header('Cache-Control: no-store');
        echo "batch_id,code\n";
        foreach ($res['codes'] as $c) echo $res['batch_id'] . ',' . $c . "\n";
        exit;
    }

    $lookupRaw = trim((string)($_GET['lookup'] ?? ''));
    $lookupHtml = '';
    if ($lookupRaw !== '') {
        $lk = $svc->lookupCode($lookupRaw);
        if (!$lk['ok']) {
            $lookupHtml = '<div class="lookup-result err"><strong>' . h($lk['status'] === 'malformed' ? 'Invalid format' : 'Not found') . ':</strong> ' . h($lk['message']) . '</div>';
        } else {
            $d = $lk['data'];
            $lookupHtml = '<div class="lookup-result ok"><div class="card-head" style="margin-bottom:.4rem"><strong>Code <code>' . h($lk['formatted']) . '</code></strong>' . badge($d['status']) . '</div>'
                        . '<div class="kv">'
                        . '<div><span>Product</span><b>' . h($d['product_name']) . ' (' . (int)$d['points'] . ' pts)</b></div>'
                        . '<div><span>Batch</span><b>#' . (int)$d['batch_id'] . ' (' . h($d['batch_status']) . ')</b></div>'
                        . '<div><span>Redeemed by</span><b>' . ($d['redeemed_by'] ? '<a href="/admin/customer?id=' . (int)$d['redeemed_by'] . '">' . h($d['redeemed_name']) . ' (' . h($d['redeemed_email']) . ')</a>' : 'Not redeemed yet') . '</b></div>'
                        . '<div><span>Redeemed at (UTC)</span><b>' . h($d['redeemed_at'] ?? '—') . '</b></div>'
                        . '</div></div>';
        }
    }

    $activeProducts = $db->query('SELECT * FROM products WHERE active=1 ORDER BY id')->fetchAll();
    $opts = '';
    foreach ($activeProducts as $p) $opts .= '<option value="' . (int)$p['id'] . '">' . h($p['name']) . ' (' . (int)$p['points'] . ' pts)</option>';

    $b = '<div class="split">'
       . '<div class="card"><h1>Generate code batch</h1><p class="muted">The CSV downloads once and plain codes are <strong>never stored</strong>. Send it securely to your printer and delete it afterwards.</p>';
    if (!$activeProducts) {
        $b .= '<p class="empty">No active products available. <a href="/admin/products">Activate or add a product</a> first.</p>';
    } else {
        $b .= '<form method="post" data-csv-download>' . csrf_field()
            . '<label for="batch-prod">Product</label><select id="batch-prod" name="product_id">' . $opts . '</select>'
            . '<label for="batch-qty">Quantity (1–100,000)</label><input id="batch-qty" name="quantity" type="number" min="1" max="100000" value="1000" required>'
            . '<div class="chip-row">'
            . '<button type="button" class="chip" data-fill-target="batch-qty" data-fill-value="100">100</button>'
            . '<button type="button" class="chip" data-fill-target="batch-qty" data-fill-value="500">500</button>'
            . '<button type="button" class="chip" data-fill-target="batch-qty" data-fill-value="1000">1,000</button>'
            . '<button type="button" class="chip" data-fill-target="batch-qty" data-fill-value="5000">5,000</button>'
            . '</div>'
            . '<label for="batch-note">Note (production line / date)</label><input id="batch-note" name="note" maxlength="200" placeholder="e.g. Line A · Nov run">'
            . '<p style="margin-top:1rem"><button class="tape">Generate &amp; download CSV</button></p></form>';
    }
    $b .= '</div>'
        . '<div class="card"><h2>Code inspector</h2><p class="muted">Check any customer-submitted box code to verify its batch, status, or redeemer.</p>'
        . '<form method="get" action="/admin/batches">' . '<label for="lookup-code">Box code</label>'
        . '<div class="code-entry"><input id="lookup-code" class="code" name="lookup" value="' . h($lookupRaw) . '" placeholder="XXXX-XXXX-XXXX" maxlength="20" required>'
        . '<button class="tape">Inspect</button></div></form>' . $lookupHtml . '</div>'
        . '</div>';

    $allBatches = $db->query(
        "SELECT b.*, p.name, (SELECT COUNT(*) FROM codes c WHERE c.batch_id=b.id AND c.status='redeemed') AS used
         FROM batches b JOIN products p ON p.id=b.product_id ORDER BY b.id DESC"
    )->fetchAll();
    $b .= '<div class="card"><div class="card-head"><h2>All batches</h2><span class="muted">' . count($allBatches) . ' batch(es)</span></div>'
        . '<div class="table-wrap"><table>' . th(['#', 'Product', ['Qty', 'num'], 'Redeemed', 'Created (UTC)', 'Note', 'Status', 'Action']);
    if (!$allBatches) {
        $b .= empty_row(8, 'No batches generated yet.');
    } else {
        foreach ($allBatches as $r) {
            $pct = $r['quantity'] ? min(100, (int)round($r['used'] / $r['quantity'] * 100)) : 0;
            $b .= '<tr><td>#' . (int)$r['id'] . '</td><td>' . h($r['name']) . '</td><td class="num">' . (int)$r['quantity'] . '</td>'
                . '<td><div class="mini"><div class="progress"><i style="width:' . $pct . '%"></i></div><span>' . (int)$r['used'] . ' (' . $pct . '%)</span></div></td>'
                . '<td>' . h($r['created_at']) . '</td><td class="wrap muted">' . ($r['note'] ? h($r['note']) : '—') . '</td><td>' . badge($r['status']) . '</td><td>'
                . ($r['status'] === 'active' ? btn('/admin/batches', ['do' => 'void', 'id' => $r['id']], 'Void batch', true, 'Void batch #' . (int)$r['id'] . '? All unredeemed codes in this batch will stop working immediately.') : '—')
                . '</td></tr>';
        }
    }
    $b .= '</tbody></table></div></div>';
    page('Code batches & lookup', $b, $admin);
    break;

case '/admin/rewards':
    if ($method === 'POST') {
        require_post();
        $do = $_POST['do'] ?? '';
        if ($do === 'add') {
            $n = trim((string)($_POST['name'] ?? ''));
            $cost = (int)($_POST['cost'] ?? 0);
            $stock = (int)($_POST['stock'] ?? -1);
            if ($n === '' || $cost < 1 || $stock < 0) { flash('Invalid reward details.', 'err'); redirect('/admin/rewards'); }
            $db->prepare('INSERT INTO rewards (name,cost,stock) VALUES (?,?,?)')->execute([$n, $cost, $stock]);
            flash("Reward \"$n\" added.");
        } elseif ($do === 'edit') {
            if ($svc->updateReward((int)($_POST['id'] ?? 0), (string)($_POST['name'] ?? ''), (int)($_POST['cost'] ?? 0), (int)($_POST['stock'] ?? -1))) {
                flash('Reward updated.');
            } else {
                flash('Invalid reward details.', 'err');
            }
        } elseif ($do === 'stock') {
            $stk = (int)($_POST['stock'] ?? -1);
            if ($stk < 0) { flash('Stock cannot be negative.', 'err'); redirect('/admin/rewards'); }
            $db->prepare('UPDATE rewards SET stock = ? WHERE id = ?')->execute([$stk, (int)($_POST['id'] ?? 0)]);
            flash('Reward stock updated.');
        } elseif ($do === 'toggle') {
            $db->prepare('UPDATE rewards SET active = 1 - active WHERE id = ?')->execute([(int)($_POST['id'] ?? 0)]);
            flash('Reward visibility updated.');
        }
        redirect('/admin/rewards');
    }

    $rewards = $db->query(
        'SELECT r.*, (SELECT COUNT(*) FROM reward_claims rc WHERE rc.reward_id = r.id) AS claim_count
         FROM rewards r ORDER BY r.cost ASC, r.id DESC'
    )->fetchAll();
    $b = '<div class="split-wide"><div class="card"><div class="card-head"><h1>Rewards catalogue</h1><span class="muted">' . count($rewards) . ' reward(s)</span></div>'
       . '<div class="table-wrap"><table>' . th(['ID', 'Reward', ['Cost', 'num'], 'Stock', ['Claims', 'num'], 'Status', 'Actions']);
    if (!$rewards) {
        $b .= empty_row(7, 'No rewards created yet.');
    } else {
        foreach ($rewards as $r) {
            $edit = '<details class="inline-edit"><summary>Edit</summary><form method="post" style="min-width:230px">'
                  . csrf_field() . '<input type="hidden" name="do" value="edit"><input type="hidden" name="id" value="' . (int)$r['id'] . '">'
                  . '<label>Name</label><input name="name" value="' . h($r['name']) . '" required maxlength="180">'
                  . '<label>Cost (pts)</label><input name="cost" type="number" min="1" value="' . (int)$r['cost'] . '" required>'
                  . '<label>Stock</label><input name="stock" type="number" min="0" value="' . (int)$r['stock'] . '" required>'
                  . '<p style="margin:.6rem 0 0"><button class="sm tape">Save</button></p></form></details>';
            $b .= '<tr><td>#' . (int)$r['id'] . '</td><td class="wrap"><strong>' . h($r['name']) . '</strong></td>'
                . '<td class="num">' . (int)$r['cost'] . ' pts</td>'
                . '<td><form class="inline" method="post">' . csrf_field()
                . '<input type="hidden" name="do" value="stock"><input type="hidden" name="id" value="' . (int)$r['id'] . '">'
                . '<input name="stock" type="number" min="0" value="' . (int)$r['stock'] . '" style="width:5.5rem" aria-label="Stock for ' . h($r['name']) . '">'
                . '<button class="sm ghost">Set</button></form></td>'
                . '<td class="num">' . (int)$r['claim_count'] . '</td>'
                . '<td>' . badge($r['active'] ? 'active' : 'voided') . '</td>'
                . '<td class="wrap">' . btn('/admin/rewards', ['do' => 'toggle', 'id' => $r['id']], $r['active'] ? 'Hide' : 'Show') . ' ' . $edit . '</td></tr>';
        }
    }
    $b .= '</tbody></table></div></div>'
        . '<div class="card"><h2>Add reward</h2><form method="post">' . csrf_field() . '<input type="hidden" name="do" value="add">'
        . '<label for="rw-name">Reward name</label><input id="rw-name" name="name" placeholder="e.g. Branded Insulated Bottle" required maxlength="180">'
        . '<label for="rw-cost">Points cost</label><input id="rw-cost" name="cost" type="number" min="1" value="100" required>'
        . '<label for="rw-stock">Initial stock</label><input id="rw-stock" name="stock" type="number" min="0" value="10" required>'
        . '<p style="margin-top:1rem"><button class="tape">Add reward</button></p></form></div></div>';
    page('Rewards', $b, $admin);
    break;

case '/admin/export-customers':
    $rows = $db->query("SELECT u.id, u.name, u.email, u.status, u.created_at,
                               COALESCE((SELECT SUM(delta) FROM ledger l WHERE l.user_id=u.id), 0) AS balance,
                               COALESCE((SELECT SUM(delta) FROM ledger l WHERE l.user_id=u.id AND l.delta > 0 AND l.reason='purchase'), 0) AS lifetime_earned,
                               (SELECT COUNT(*) FROM codes c WHERE c.redeemed_by=u.id) AS boxes_redeemed
                         FROM users u WHERE u.role='customer' ORDER BY u.id DESC")->fetchAll();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="customers-export-' . gmdate('Ymd') . '.csv"');
    header('Cache-Control: no-store');
    echo "id,name,email,status,points_balance,lifetime_earned,boxes_redeemed,registered_at_utc\n";
    foreach ($rows as $r) {
        echo implode(',', array_map(fn($v) => '"' . str_replace('"', '""', (string)$v) . '"', [
            $r['id'], $r['name'], $r['email'], $r['status'], $r['balance'], $r['lifetime_earned'], $r['boxes_redeemed'], $r['created_at']
        ])) . "\n";
    }
    exit;

case '/admin/export-claims':
    $rows = $db->query("SELECT rc.id, rc.created_at, u.name AS customer_name, u.email, r.name AS reward_name, rc.cost, rc.status, rc.note, rc.updated_at
                         FROM reward_claims rc JOIN users u ON u.id=rc.user_id JOIN rewards r ON r.id=rc.reward_id ORDER BY rc.id DESC")->fetchAll();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="reward-claims-export-' . gmdate('Ymd') . '.csv"');
    header('Cache-Control: no-store');
    echo "claim_id,created_at_utc,customer_name,customer_email,reward_name,points_cost,status,note,updated_at_utc\n";
    foreach ($rows as $r) {
        echo implode(',', array_map(fn($v) => '"' . str_replace('"', '""', (string)$v) . '"', [
            $r['id'], $r['created_at'], $r['customer_name'], $r['email'], $r['reward_name'], $r['cost'], $r['status'], $r['note'] ?? '', $r['updated_at'] ?? ''
        ])) . "\n";
    }
    exit;

case '/admin/claims':
    if ($method === 'POST') {
        require_post();
        $id = (int)($_POST['id'] ?? 0);
        $note = trim((string)($_POST['note'] ?? ''));
        if (($_POST['do'] ?? '') === 'fulfil') {
            $svc->fulfilClaim($id, $note) ? flash('Claim marked as fulfilled.') : flash('Could not fulfil claim.', 'err');
        } elseif (($_POST['do'] ?? '') === 'reject') {
            $svc->rejectClaim($id, $note) ? flash('Claim rejected, points refunded and stock restored.') : flash('Could not reject claim.', 'err');
        }
        redirect('/admin/claims' . (isset($_GET['status']) ? '?status=' . urlencode((string)$_GET['status']) : ''));
    }

    $filter = (string)($_GET['status'] ?? 'all');
    if (!in_array($filter, ['all', 'pending', 'fulfilled', 'rejected'], true)) $filter = 'all';

    $counts = ['all' => 0, 'pending' => 0, 'fulfilled' => 0, 'rejected' => 0];
    foreach ($db->query('SELECT status, COUNT(*) AS c FROM reward_claims GROUP BY status') as $cr) {
        $counts[$cr['status']] = (int)$cr['c'];
        $counts['all'] += (int)$cr['c'];
    }

    $sql = "SELECT rc.*, u.email, u.name AS uname, r.name AS rname
            FROM reward_claims rc JOIN users u ON u.id=rc.user_id JOIN rewards r ON r.id=rc.reward_id ";
    $params = [];
    if ($filter !== 'all') {
        $sql .= 'WHERE rc.status = ? ';
        $params[] = $filter;
    }
    $sql .= "ORDER BY (rc.status='pending') DESC, rc.id DESC LIMIT 150";
    $st = $db->prepare($sql);
    $st->execute($params);
    $claims = $st->fetchAll();

    $tabs = '<div class="tabs" style="margin-top:.7rem">';
    foreach (['all' => 'All', 'pending' => 'Pending', 'fulfilled' => 'Fulfilled', 'rejected' => 'Rejected'] as $k => $lbl) {
        $tabs .= '<a class="tab' . ($filter === $k ? ' active' : '') . '" href="/admin/claims' . ($k === 'all' ? '' : '?status=' . $k) . '">' . $lbl . ' (' . $counts[$k] . ')</a>';
    }
    $tabs .= '</div>';

    $b = '<div class="card"><div class="card-head"><div><h1 style="margin:0">Reward claims</h1></div>'
       . '<div class="cta" style="margin:0"><a class="btn ghost sm" href="/admin/export-claims">' . svg_icon('download', 14) . ' Export CSV</a></div></div>'
       . $tabs . '</div>'
       . '<div class="card"><div class="table-wrap"><table>' . th(['#', 'When (UTC)', 'Customer', 'Reward', ['Cost', 'num'], 'Status', 'Fulfilment / Note']);
    if (!$claims) {
        $b .= empty_row(7, 'No reward claims match this filter.');
    } else {
        foreach ($claims as $r) {
            if ($r['status'] === 'pending') {
                $action = '<form class="inline" method="post">' . csrf_field()
                        . '<input type="hidden" name="id" value="' . (int)$r['id'] . '">'
                        . '<input name="note" placeholder="Optional delivery/reason note" maxlength="200" style="width:12rem">'
                        . '<button class="sm tape" name="do" value="fulfil">Fulfil</button>'
                        . '<button class="sm danger" name="do" value="reject">Reject &amp; refund</button></form>';
            } else {
                $action = '<span class="muted">' . ($r['note'] ? h($r['note']) : '—') . '</span>';
            }
            $b .= '<tr><td>#' . (int)$r['id'] . '</td><td>' . h($r['created_at']) . '</td>'
                . '<td class="wrap"><a href="/admin/customer?id=' . (int)$r['user_id'] . '">' . h($r['uname']) . '</a><br><span class="muted">' . h($r['email']) . '</span></td>'
                . '<td>' . h($r['rname']) . '</td><td class="num">' . (int)$r['cost'] . ' pts</td>'
                . '<td>' . badge($r['status']) . '</td><td class="wrap">' . $action . '</td></tr>';
        }
    }
    $b .= '</tbody></table></div></div>';
    page('Claims', $b, $admin);
    break;

case '/admin/customers':
    $qs = trim((string)($_GET['q'] ?? ''));
    $statusFilter = (string)($_GET['status'] ?? 'all');
    if (!in_array($statusFilter, ['all', 'active', 'blocked'], true)) $statusFilter = 'all';

    $sql = "SELECT u.*, COALESCE((SELECT SUM(delta) FROM ledger l WHERE l.user_id=u.id),0) AS bal
            FROM users u WHERE role='customer' AND (u.name LIKE ? OR u.email LIKE ?)";
    $params = ['%' . $qs . '%', '%' . $qs . '%'];
    if ($statusFilter !== 'all') {
        $sql .= ' AND u.status = ?';
        $params[] = $statusFilter;
    }
    $sql .= ' ORDER BY id DESC LIMIT 200';
    $st = $db->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll();

    $tabs = '<div class="tabs" style="margin-top:.7rem">';
    foreach (['all' => 'All', 'active' => 'Active', 'blocked' => 'Blocked'] as $k => $lbl) {
        $qParam = $qs !== '' ? '&q=' . urlencode($qs) : '';
        $href = '/admin/customers' . ($k === 'all' ? ($qs !== '' ? '?q=' . urlencode($qs) : '') : '?status=' . $k . $qParam);
        $tabs .= '<a class="tab' . ($statusFilter === $k ? ' active' : '') . '" href="' . $href . '">' . $lbl . '</a>';
    }
    $tabs .= '</div>';

    $b = '<div class="card"><div class="card-head"><div><h1 style="margin:0">Customers</h1></div>'
       . '<div class="cta" style="margin:0"><a class="btn ghost sm" href="/admin/export-customers">' . svg_icon('download', 14) . ' Export CSV</a></div></div>'
       . $tabs . '</div>'
       . '<div class="card">'
       . '<form class="search" method="get" action="/admin/customers">'
       . ($statusFilter !== 'all' ? '<input type="hidden" name="status" value="' . h($statusFilter) . '">' : '')
       . '<input name="q" value="' . h($qs) . '" placeholder="Search name or email" aria-label="Search customers">'
       . '<button class="tape">Search</button>'
       . ($qs !== '' ? '<a class="btn ghost" href="/admin/customers">Clear</a>' : '')
       . '</form>'
       . '<div class="table-wrap"><table>' . th(['ID', 'Name', 'Email', ['Points', 'num'], 'Status', '']);
    foreach ($rows as $r) {
        // Keep <td>ID</td><td>Name</td><td>Email</td> exact for automated E2E selectors.
        $b .= '<tr><td>' . (int)$r['id'] . '</td><td>' . h($r['name']) . '</td><td>' . h($r['email']) . '</td>'
            . '<td class="num">' . (int)$r['bal'] . '</td><td>' . badge($r['status']) . '</td>'
            . '<td><a class="btn ghost sm" href="/admin/customer?id=' . (int)$r['id'] . '">Open</a></td></tr>';
    }
    if (!$rows) $b .= empty_row(6, 'No customers found.');
    $b .= '</tbody></table></div></div>';
    page('Customers', $b, $admin);
    break;

case '/admin/customer':
    $id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
    if ($method === 'POST') {
        require_post();
        $do = $_POST['do'] ?? '';
        if ($do === 'block') {
            $db->prepare("UPDATE users SET status='blocked' WHERE id = ? AND role='customer'")->execute([$id]);
            flash('Customer account blocked.');
        } elseif ($do === 'unblock') {
            $db->prepare("UPDATE users SET status='active' WHERE id = ? AND role='customer'")->execute([$id]);
            flash('Customer account unblocked.');
        } elseif ($do === 'reverse') {
            $svc->reverseRedemption((int)($_POST['code_id'] ?? 0)) ? flash('Redemption reversed and points clawed back.') : flash('Could not reverse.', 'err');
        } elseif ($do === 'adjust') {
            $res = $svc->adjustPoints($id, (int)($_POST['delta'] ?? 0), (string)($_POST['note'] ?? ''));
            flash($res['message'], $res['ok'] ? 'ok' : 'err');
        }
        redirect('/admin/customer?id=' . $id);
    }

    $q = $db->prepare('SELECT * FROM users WHERE id = ?');
    $q->execute([$id]);
    $c = $q->fetch();
    if (!$c) { http_response_code(404); page('Not found', '<div class="card">No such customer.</div>', $admin); break; }

    $summary = $svc->customerSummary($id);
    $b = '<div class="card"><div class="card-head"><div><div style="display:flex;align-items:center;gap:.6rem"><h1>' . h($c['name']) . '</h1>' . tier_badge($summary['tier']) . '</div>'
       . '<p class="muted" style="margin:0">' . h($c['email']) . ' &middot; ' . badge($c['status']) . ' &middot; Joined ' . h(substr((string)$c['created_at'], 0, 10)) . '</p></div>'
       . '<div>' . btn('/admin/customer', ['do' => $c['status'] === 'active' ? 'block' : 'unblock', 'id' => $id], $c['status'] === 'active' ? 'Block account' : 'Unblock account', $c['status'] === 'active') . '</div></div>'
       . '<div class="grid">'
       . '<div class="stat accent"><b>' . $summary['balance'] . '</b><span>Current balance</span></div>'
       . '<div class="stat"><b>' . $summary['earned'] . '</b><span>Lifetime earned</span></div>'
       . '<div class="stat"><b>' . $summary['spent'] . '</b><span>Points spent</span></div>'
       . '<div class="stat"><b>' . $summary['boxes_redeemed'] . '</b><span>Boxes redeemed</span></div>'
       . '</div></div>';

    $b .= '<div class="card"><h2>Manual points adjustment</h2><p class="muted">Award goodwill points or correct an error. Every adjustment is permanently recorded in the ledger.</p>'
        . '<form method="post" class="form-row">' . csrf_field() . '<input type="hidden" name="do" value="adjust"><input type="hidden" name="id" value="' . $id . '">'
        . '<div><label for="adj-delta">Points (+/-)</label><input id="adj-delta" name="delta" type="number" placeholder="e.g. 25 or -10" required></div>'
        . '<div><label for="adj-note">Reason note</label><input id="adj-note" name="note" maxlength="55" placeholder="e.g. Damaged box replacement" required></div>'
        . '<div><button class="tape">Apply adjustment</button></div></form></div>';

    $codesQ = $db->prepare(
        'SELECT c.*, p.name AS product_name, p.points FROM codes c
         JOIN batches b ON b.id = c.batch_id JOIN products p ON p.id = b.product_id
         WHERE c.redeemed_by = ? ORDER BY c.redeemed_at DESC LIMIT 100'
    );
    $codesQ->execute([$id]);
    $codes = $codesQ->fetchAll();

    $b .= '<div class="card"><h2>Codes redeemed</h2><div class="table-wrap"><table>' . th(['Code ID', 'Batch', 'Product', ['Pts', 'num'], 'When (UTC)', 'Status', 'Action']);
    if (!$codes) {
        $b .= empty_row(7, 'This customer has not redeemed any codes yet.');
    } else {
        foreach ($codes as $r) {
            $b .= '<tr><td>#' . (int)$r['id'] . '</td><td>#' . (int)$r['batch_id'] . '</td><td>' . h($r['product_name']) . '</td>'
                . '<td class="num">' . (int)$r['points'] . '</td><td>' . h($r['redeemed_at']) . '</td><td>' . badge($r['status']) . '</td><td>'
                . ($r['status'] === 'redeemed' ? btn('/admin/customer', ['do' => 'reverse', 'id' => $id, 'code_id' => $r['id']], 'Reverse (claw back)', true) : '—')
                . '</td></tr>';
        }
    }
    $b .= '</tbody></table></div></div>';

    $claims = $svc->customerClaims($id, 50);
    $b .= '<div class="card"><h2>Reward claims</h2><div class="table-wrap"><table>' . th(['#', 'When (UTC)', 'Reward', ['Cost', 'num'], 'Status', 'Note']);
    if (!$claims) {
        $b .= empty_row(6, 'No reward claims yet.');
    } else {
        foreach ($claims as $cl) {
            $b .= '<tr><td>#' . (int)$cl['id'] . '</td><td>' . h($cl['created_at']) . '</td><td>' . h($cl['reward_name']) . '</td>'
                . '<td class="num">' . (int)$cl['cost'] . '</td><td>' . badge($cl['status']) . '</td>'
                . '<td class="wrap muted">' . ($cl['note'] ? h($cl['note']) : '—') . '</td></tr>';
        }
    }
    $b .= '</tbody></table></div></div>';

    $attQ = $db->prepare("SELECT ip, outcome, created_at FROM attempts WHERE user_id = ? AND outcome != 'success' ORDER BY id DESC LIMIT 30");
    $attQ->execute([$id]);
    $attempts = $attQ->fetchAll();
    $b .= '<div class="card"><h2>Failed / throttled attempts</h2><div class="table-wrap"><table>' . th(['When (UTC)', 'IP address', 'Outcome']);
    if (!$attempts) {
        $b .= empty_row(3, 'No failed attempts recorded.');
    } else {
        foreach ($attempts as $a) {
            $b .= '<tr><td>' . h($a['created_at']) . '</td><td><code>' . h($a['ip']) . '</code></td><td>' . badge($a['outcome']) . '</td></tr>';
        }
    }
    $b .= '</tbody></table></div></div>';

    $ledger = $svc->ledgerHistory($id, 100);
    $b .= '<div class="card"><h2>Ledger</h2><div class="table-wrap"><table>' . th(['When (UTC)', ['Delta', 'num'], 'Reason', 'Details', 'Ref']);
    if (!$ledger) {
        $b .= empty_row(5, 'No ledger entries yet.');
    } else {
        foreach ($ledger as $r) {
            $d = (int)$r['delta'];
            $b .= '<tr><td>' . h($r['created_at']) . '</td><td class="num ' . ($d >= 0 ? 'pos' : 'neg') . '">' . ($d > 0 ? '+' : '') . $d . '</td>'
                . '<td>' . badge($r['reason']) . '</td><td class="wrap muted">' . ($r['detail'] !== '' ? h($r['detail']) : '—') . '</td><td><code>' . h($r['ref']) . '</code></td></tr>';
        }
    }
    $b .= '</tbody></table></div></div>';
    page('Customer · ' . $c['name'], $b, $admin);
    break;

default:
    http_response_code(404);
    page('Not found', '<div class="card"><h1>404</h1><p class="muted">Admin page not found.</p></div>', $admin);
}
