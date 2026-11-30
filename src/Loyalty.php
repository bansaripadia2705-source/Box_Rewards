<?php
declare(strict_types=1);

/**
 * All business rules live here so they can be tested without HTTP.
 */
final class Loyalty
{
    // Crockford-style alphabet: no I, L, O, U so printed codes are hard to misread.
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
    public const CODE_LEN = 12; // 32^12 = 2^60 possible codes

    public function __construct(
        private PDO $db,
        private string $pepper,
        private int $maxFailed = 5,
        private int $lockoutMinutes = 15,
        private int $dailyLimit = 20,
    ) {
        if (strlen($pepper) < 16) {
            throw new InvalidArgumentException('CODE_PEPPER must be set to a long random value');
        }
    }

    private function isMysql(): bool
    {
        return $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    /** SQLite: take the write lock up front. MySQL/MariaDB: normal InnoDB transaction (row locks). */
    private function begin(): void
    {
        $this->db->exec($this->isMysql() ? 'START TRANSACTION' : 'BEGIN IMMEDIATE');
    }

    public static function now(int $offsetSeconds = 0): string
    {
        return gmdate('Y-m-d H:i:s', time() + $offsetSeconds);
    }

    // ---------- Codes ----------

    /** Accepts messy input ("abcd 1234 o0o0") and returns canonical 12 chars, or null if malformed. */
    public static function normalize(string $raw): ?string
    {
        $c = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $raw));
        $c = strtr($c, ['O' => '0', 'I' => '1', 'L' => '1']);
        return preg_match('/^[0-9A-HJKMNP-TV-Z]{' . self::CODE_LEN . '}$/', $c) ? $c : null;
    }

    public static function format(string $canonical): string
    {
        return implode('-', str_split($canonical, 4));
    }

    public function hashCode(string $canonical): string
    {
        return hash_hmac('sha256', $canonical, $this->pepper);
    }

    private function randomCode(): string
    {
        $s = '';
        for ($i = 0; $i < self::CODE_LEN; $i++) {
            $s .= self::ALPHABET[random_int(0, 31)];
        }
        return $s;
    }

    /** @return array{batch_id:int, codes:string[]} plain codes are returned ONCE and never stored. */
    public function generateBatch(int $productId, int $quantity, string $note = ''): array
    {
        if ($quantity < 1 || $quantity > 100000) {
            throw new InvalidArgumentException('Quantity must be between 1 and 100000');
        }
        $p = $this->db->prepare('SELECT id FROM products WHERE id = ? AND active = 1');
        $p->execute([$productId]);
        if (!$p->fetch()) throw new InvalidArgumentException('Unknown or inactive product');

        $this->db->beginTransaction();
        try {
            $this->db->prepare('INSERT INTO batches (product_id, quantity, note, created_at) VALUES (?,?,?,?)')
                ->execute([$productId, $quantity, $note, self::now()]);
            $batchId = (int)$this->db->lastInsertId();
            $ins = $this->db->prepare('' . ($this->isMysql() ? 'INSERT IGNORE' : 'INSERT OR IGNORE') . ' INTO codes (batch_id, code_hash) VALUES (?, ?)');
            $codes = [];
            while (count($codes) < $quantity) {
                $c = $this->randomCode();
                $ins->execute([$batchId, $this->hashCode($c)]);
                if ($ins->rowCount() === 1) $codes[] = self::format($c); // rowCount 0 => hash collision, retry
            }
            $this->db->commit();
            return ['batch_id' => $batchId, 'codes' => $codes];
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    // ---------- Redemption ----------

    private function log(?int $userId, string $ip, string $outcome): void
    {
        $this->db->prepare('INSERT INTO attempts (user_id, ip, outcome, created_at) VALUES (?,?,?,?)')
            ->execute([$userId, $ip, $outcome, self::now()]);
    }

    private function isLockedOut(int $userId, string $ip): bool
    {
        $since = self::now(-$this->lockoutMinutes * 60);
        $q = $this->db->prepare(
            "SELECT COUNT(*) FROM attempts
             WHERE outcome IN ('invalid','malformed','already_used','voided')
               AND created_at >= ? AND (user_id = ? OR ip = ?)"
        );
        $q->execute([$since, $userId, $ip]);
        return (int)$q->fetchColumn() >= $this->maxFailed;
    }

    /** @return array{ok:bool, message:string, points?:int} */
    public function redeem(int $userId, string $ip, string $rawCode): array
    {
        $u = $this->db->prepare("SELECT status FROM users WHERE id = ?");
        $u->execute([$userId]);
        $status = $u->fetchColumn();
        if ($status !== 'active') {
            return ['ok' => false, 'message' => 'This account cannot redeem codes.'];
        }
        if ($this->isLockedOut($userId, $ip)) {
            $this->log($userId, $ip, 'locked');
            return ['ok' => false, 'message' => "Too many failed attempts. Try again in {$this->lockoutMinutes} minutes."];
        }
        $q = $this->db->prepare("SELECT COUNT(*) FROM codes WHERE redeemed_by = ? AND redeemed_at >= ?");
        $q->execute([$userId, self::now(-86400)]);
        if ((int)$q->fetchColumn() >= $this->dailyLimit) {
            $this->log($userId, $ip, 'daily_limit');
            return ['ok' => false, 'message' => 'Daily redemption limit reached.'];
        }

        $canonical = self::normalize($rawCode);
        if ($canonical === null) {
            $this->log($userId, $ip, 'malformed');
            return ['ok' => false, 'message' => 'That code is not in the right format.'];
        }
        $hash = $this->hashCode($canonical);

        // BEGIN IMMEDIATE takes SQLite's write lock up-front, so two simultaneous
        // redemptions of the same code are serialised; the UPDATE's WHERE status='active'
        // guarantees only one can succeed.
        $this->begin();
        try {
            $upd = $this->db->prepare(
                "UPDATE codes SET status='redeemed', redeemed_by=?, redeemed_at=?
                 WHERE code_hash=? AND status='active'
                   AND batch_id IN (SELECT id FROM batches WHERE status='active')"
            );
            $upd->execute([$userId, self::now(), $hash]);
            if ($upd->rowCount() !== 1) {
                $this->db->exec('ROLLBACK');
                $s = $this->db->prepare('SELECT status FROM codes WHERE code_hash = ?');
                $s->execute([$hash]);
                $existing = $s->fetchColumn();
                $outcome = $existing === false ? 'invalid' : ($existing === 'redeemed' ? 'already_used' : 'voided');
                $this->log($userId, $ip, $outcome);
                // Same message for unknown/voided so attackers can't probe which codes exist.
                return ['ok' => false, 'message' => $existing === 'redeemed'
                    ? 'This code has already been used.'
                    : 'This code is not valid.'];
            }
            $pts = $this->db->prepare(
                'SELECT p.points, c.id AS code_id FROM codes c
                 JOIN batches b ON b.id = c.batch_id JOIN products p ON p.id = b.product_id
                 WHERE c.code_hash = ?'
            );
            $pts->execute([$hash]);
            $row = $pts->fetch();
            $this->db->prepare('INSERT INTO ledger (user_id, delta, reason, ref, created_at) VALUES (?,?,?,?,?)')
                ->execute([$userId, (int)$row['points'], 'purchase', 'code:' . $row['code_id'], self::now()]);
            $this->db->exec('COMMIT');
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->exec('ROLLBACK');
            throw $e;
        }
        $this->log($userId, $ip, 'success');
        return ['ok' => true, 'message' => "Success! You earned {$row['points']} points.", 'points' => (int)$row['points']];
    }

    // ---------- Points & rewards ----------

    public function balance(int $userId): int
    {
        $q = $this->db->prepare('SELECT COALESCE(SUM(delta),0) FROM ledger WHERE user_id = ?');
        $q->execute([$userId]);
        return (int)$q->fetchColumn();
    }

    public function dailyLimit(): int
    {
        return $this->dailyLimit;
    }

    public function redeemCountToday(int $userId): int
    {
        $q = $this->db->prepare('SELECT COUNT(*) FROM codes WHERE redeemed_by = ? AND redeemed_at >= ?');
        $q->execute([$userId, self::now(-86400)]);
        return (int)$q->fetchColumn();
    }

    public static function tierInfo(int $lifetimeEarned): array
    {
        if ($lifetimeEarned >= 600) {
            return [
                'tier' => 'Platinum',
                'badge' => 'tier-platinum',
                'icon' => '💎',
                'min' => 600,
                'next' => null,
                'next_name' => null,
                'progress_pct' => 100,
                'pts_needed' => 0,
                'perk' => 'VIP Concierge, Priority Dispatch & Exclusive Collector Gifts',
            ];
        }
        if ($lifetimeEarned >= 300) {
            $needed = 600 - $lifetimeEarned;
            $pct = (int)floor(($lifetimeEarned - 300) / 300 * 100);
            return [
                'tier' => 'Gold',
                'badge' => 'tier-gold',
                'icon' => '🥇',
                'min' => 300,
                'next' => 600,
                'next_name' => 'Platinum',
                'progress_pct' => max(0, min(100, $pct)),
                'pts_needed' => $needed,
                'perk' => 'Priority claim processing, Gold Member badge & fast fulfilment',
            ];
        }
        if ($lifetimeEarned >= 100) {
            $needed = 300 - $lifetimeEarned;
            $pct = (int)floor(($lifetimeEarned - 100) / 200 * 100);
            return [
                'tier' => 'Silver',
                'badge' => 'tier-silver',
                'icon' => '🥈',
                'min' => 100,
                'next' => 300,
                'next_name' => 'Gold',
                'progress_pct' => max(0, min(100, $pct)),
                'pts_needed' => $needed,
                'perk' => 'Exclusive early access to seasonal reward drops',
            ];
        }
        $needed = 100 - $lifetimeEarned;
        $pct = (int)floor($lifetimeEarned / 100 * 100);
        return [
            'tier' => 'Bronze',
            'badge' => 'tier-bronze',
            'icon' => '🥉',
            'min' => 0,
            'next' => 100,
            'next_name' => 'Silver',
            'progress_pct' => max(0, min(100, $pct)),
            'pts_needed' => max(0, $needed),
            'perk' => 'Standard member rewards & box redemption perks',
        ];
    }

    /** Recent live community redemptions and reward claims for ticker feed. */
    public function recentActivity(int $limit = 6): array
    {
        $q = $this->db->prepare(
            "SELECT l.id, l.delta, l.reason, l.created_at, u.name AS user_name
             FROM ledger l
             JOIN users u ON u.id = l.user_id
             WHERE l.reason IN ('purchase', 'reward')
             ORDER BY l.id DESC LIMIT " . max(1, $limit)
        );
        $q->execute();
        $rows = $q->fetchAll();
        $feed = [];
        foreach ($rows as $r) {
            $names = explode(' ', trim((string)$r['user_name']));
            $first = $names[0] ?? 'Customer';
            $lastInit = isset($names[1]) && $names[1] !== '' ? ' ' . mb_substr($names[1], 0, 1) . '.' : '';
            $displayName = $first . $lastInit;
            if ($r['reason'] === 'purchase') {
                $feed[] = [
                    'text' => "$displayName earned +{$r['delta']} pts from a box",
                    'type' => 'earn',
                    'icon' => '🎁',
                    'time' => $r['created_at'],
                ];
            } else {
                $cost = abs((int)$r['delta']);
                $feed[] = [
                    'text' => "$displayName unlocked a reward ($cost pts)",
                    'type' => 'claim',
                    'icon' => '✨',
                    'time' => $r['created_at'],
                ];
            }
        }
        return $feed;
    }

    /** Summary metrics for a customer account. */
    public function customerSummary(int $userId): array
    {
        $q = $this->db->prepare(
            "SELECT
               COALESCE(SUM(delta), 0) AS balance,
               COALESCE(SUM(CASE WHEN delta > 0 AND reason = 'purchase' THEN delta ELSE 0 END), 0) AS earned,
               COALESCE(SUM(CASE WHEN delta < 0 AND reason = 'reward' THEN -delta ELSE 0 END), 0) AS spent
             FROM ledger WHERE user_id = ?"
        );
        $q->execute([$userId]);
        $agg = $q->fetch() ?: ['balance' => 0, 'earned' => 0, 'spent' => 0];

        $c = $this->db->prepare("SELECT COUNT(*) FROM codes WHERE redeemed_by = ? AND status = 'redeemed'");
        $c->execute([$userId]);
        $boxes = (int)$c->fetchColumn();

        $rc = $this->db->prepare('SELECT COUNT(*) FROM reward_claims WHERE user_id = ?');
        $rc->execute([$userId]);
        $claims = (int)$rc->fetchColumn();

        $lifetime = (int)$agg['earned'];
        return [
            'balance' => (int)$agg['balance'],
            'earned' => $lifetime,
            'spent' => (int)$agg['spent'],
            'boxes_redeemed' => $boxes,
            'claims_count' => $claims,
            'redeemed_today' => $this->redeemCountToday($userId),
            'daily_limit' => $this->dailyLimit,
            'tier' => self::tierInfo($lifetime),
        ];
    }

    /** Recent reward claims for a customer, newest first. */
    public function customerClaims(int $userId, int $limit = 25): array
    {
        $q = $this->db->prepare(
            'SELECT rc.id, rc.reward_id, rc.cost, rc.status, rc.note, rc.updated_at, rc.created_at, r.name AS reward_name
             FROM reward_claims rc
             JOIN rewards r ON r.id = rc.reward_id
             WHERE rc.user_id = ?
             ORDER BY rc.id DESC LIMIT ' . max(1, $limit)
        );
        $q->execute([$userId]);
        return $q->fetchAll();
    }

    /** Enriched ledger rows for a customer with product/reward context. */
    public function ledgerHistory(int $userId, int $limit = 30): array
    {
        $q = $this->db->prepare('SELECT * FROM ledger WHERE user_id = ? ORDER BY id DESC LIMIT ' . max(1, $limit));
        $q->execute([$userId]);
        $rows = $q->fetchAll();
        if (!$rows) return [];

        $codeIds = [];
        $claimIds = [];
        foreach ($rows as $r) {
            $ref = (string)($r['ref'] ?? '');
            if (str_starts_with($ref, 'code:')) $codeIds[] = (int)substr($ref, 5);
            elseif (str_starts_with($ref, 'claim:')) $claimIds[] = (int)substr($ref, 6);
        }

        $codeMap = [];
        if ($codeIds) {
            $codeIds = array_values(array_unique($codeIds));
            $ph = implode(',', array_fill(0, count($codeIds), '?'));
            $cq = $this->db->prepare(
                "SELECT c.id, p.name AS product_name FROM codes c
                 JOIN batches b ON b.id = c.batch_id JOIN products p ON p.id = b.product_id
                 WHERE c.id IN ($ph)"
            );
            $cq->execute($codeIds);
            foreach ($cq as $cr) $codeMap[(int)$cr['id']] = $cr['product_name'];
        }

        $claimMap = [];
        if ($claimIds) {
            $claimIds = array_values(array_unique($claimIds));
            $ph = implode(',', array_fill(0, count($claimIds), '?'));
            $rq = $this->db->prepare(
                "SELECT rc.id, r.name AS reward_name FROM reward_claims rc
                 JOIN rewards r ON r.id = rc.reward_id
                 WHERE rc.id IN ($ph)"
            );
            $rq->execute($claimIds);
            foreach ($rq as $rr) $claimMap[(int)$rr['id']] = $rr['reward_name'];
        }

        foreach ($rows as &$r) {
            $ref = (string)($r['ref'] ?? '');
            $r['detail'] = '';
            if (str_starts_with($ref, 'code:')) {
                $r['detail'] = $codeMap[(int)substr($ref, 5)] ?? '';
            } elseif (str_starts_with($ref, 'claim:')) {
                $r['detail'] = $claimMap[(int)substr($ref, 6)] ?? '';
            } elseif (str_starts_with($ref, 'note:')) {
                $r['detail'] = substr($ref, 5);
            }
        }
        unset($r);
        return $rows;
    }

    /** @return array{ok:bool, message:string} */
    public function claimReward(int $userId, int $rewardId): array
    {
        $this->begin();
        try {
            if ($this->isMysql()) { // serialise concurrent claims by the same user (SQLite's BEGIN IMMEDIATE already does)
                $this->db->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([$userId]);
            }
            $r = $this->db->prepare('SELECT * FROM rewards WHERE id = ? AND active = 1');
            $r->execute([$rewardId]);
            $reward = $r->fetch();
            if (!$reward) { $this->db->exec('ROLLBACK'); return ['ok' => false, 'message' => 'Reward not available.']; }
            if ($this->balance($userId) < (int)$reward['cost']) {
                $this->db->exec('ROLLBACK');
                return ['ok' => false, 'message' => 'Not enough points.'];
            }
            $s = $this->db->prepare('UPDATE rewards SET stock = stock - 1 WHERE id = ? AND stock > 0');
            $s->execute([$rewardId]);
            if ($s->rowCount() !== 1) { $this->db->exec('ROLLBACK'); return ['ok' => false, 'message' => 'Out of stock.']; }
            $this->db->prepare('INSERT INTO reward_claims (user_id, reward_id, cost, created_at) VALUES (?,?,?,?)')
                ->execute([$userId, $rewardId, $reward['cost'], self::now()]);
            $claimId = (int)$this->db->lastInsertId();
            $this->db->prepare('INSERT INTO ledger (user_id, delta, reason, ref, created_at) VALUES (?,?,?,?,?)')
                ->execute([$userId, -(int)$reward['cost'], 'reward', 'claim:' . $claimId, self::now()]);
            $this->db->exec('COMMIT');
            return ['ok' => true, 'message' => "Reward claimed: {$reward['name']}. We'll contact you about delivery."];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    /** Admin: mark a pending claim fulfilled with an optional delivery note. */
    public function fulfilClaim(int $claimId, string $note = ''): bool
    {
        $cleanNote = trim(mb_substr($note, 0, 255));
        $g = $this->db->prepare("UPDATE reward_claims SET status='fulfilled', note=?, updated_at=? WHERE id = ? AND status='pending'");
        $g->execute([$cleanNote !== '' ? $cleanNote : null, self::now(), $claimId]);
        return $g->rowCount() === 1;
    }

    /** Admin: reject a pending claim -> refund points and restock. */
    public function rejectClaim(int $claimId, string $note = ''): bool
    {
        $cleanNote = trim(mb_substr($note, 0, 255));
        $this->begin();
        $c = $this->db->prepare("SELECT * FROM reward_claims WHERE id = ?");
        $c->execute([$claimId]);
        $claim = $c->fetch();
        $g = $this->db->prepare("UPDATE reward_claims SET status='rejected', note=?, updated_at=? WHERE id = ? AND status='pending'");
        $g->execute([$cleanNote !== '' ? $cleanNote : null, self::now(), $claimId]);
        if (!$claim || $g->rowCount() !== 1) { $this->db->exec('ROLLBACK'); return false; } // guard: only one rejection can win
        $this->db->prepare('UPDATE rewards SET stock = stock + 1 WHERE id = ?')->execute([$claim['reward_id']]);
        $this->db->prepare('INSERT INTO ledger (user_id, delta, reason, ref, created_at) VALUES (?,?,?,?,?)')
            ->execute([$claim['user_id'], (int)$claim['cost'], 'refund', 'claim:' . $claimId, self::now()]);
        $this->db->exec('COMMIT');
        return true;
    }

    // ---------- Admin controls ----------

    /** Admin: inspect a physical box code without exposing hashes. */
    public function lookupCode(string $rawCode): array
    {
        $canonical = self::normalize($rawCode);
        if ($canonical === null) {
            return ['ok' => false, 'status' => 'malformed', 'message' => 'Code must be 12 valid characters (e.g. XXXX-XXXX-XXXX).'];
        }
        $q = $this->db->prepare(
            'SELECT c.id AS code_id, c.status, c.redeemed_by, c.redeemed_at,
                    b.id AS batch_id, b.status AS batch_status, b.note AS batch_note, b.created_at AS batch_created_at,
                    p.name AS product_name, p.points,
                    u.email AS redeemed_email, u.name AS redeemed_name
             FROM codes c
             JOIN batches b ON b.id = c.batch_id
             JOIN products p ON p.id = b.product_id
             LEFT JOIN users u ON u.id = c.redeemed_by
             WHERE c.code_hash = ?'
        );
        $q->execute([$this->hashCode($canonical)]);
        $row = $q->fetch();
        if (!$row) {
            return ['ok' => false, 'status' => 'not_found', 'formatted' => self::format($canonical), 'message' => 'No matching code exists in this system.'];
        }
        return ['ok' => true, 'formatted' => self::format($canonical), 'data' => $row];
    }

    /** Admin: adjust a customer's points manually with an audit note. */
    public function adjustPoints(int $userId, int $delta, string $note): array
    {
        $cleanNote = trim(mb_substr($note, 0, 55));
        if ($delta === 0 || $cleanNote === '') {
            return ['ok' => false, 'message' => 'Non-zero points amount and a reason note are required.'];
        }
        $u = $this->db->prepare("SELECT id FROM users WHERE id = ? AND role = 'customer'");
        $u->execute([$userId]);
        if (!$u->fetch()) {
            return ['ok' => false, 'message' => 'Customer not found.'];
        }
        $this->db->prepare('INSERT INTO ledger (user_id, delta, reason, ref, created_at) VALUES (?,?,?,?,?)')
            ->execute([$userId, $delta, 'adjustment', 'note:' . $cleanNote, self::now()]);
        return ['ok' => true, 'message' => ($delta > 0 ? '+' : '') . $delta . ' points adjusted.'];
    }

    public function updateProduct(int $id, string $name, int $points): bool
    {
        $name = trim($name);
        if ($name === '' || $points < 1) return false;
        $q = $this->db->prepare('UPDATE products SET name = ?, points = ? WHERE id = ?');
        $q->execute([$name, $points, $id]);
        return true;
    }

    public function updateReward(int $id, string $name, int $cost, int $stock): bool
    {
        $name = trim($name);
        if ($name === '' || $cost < 1 || $stock < 0) return false;
        $q = $this->db->prepare('UPDATE rewards SET name = ?, cost = ?, stock = ? WHERE id = ?');
        $q->execute([$name, $cost, $stock, $id]);
        return true;
    }

    public function updateProfile(int $userId, string $name): bool
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 200) return false;
        $this->db->prepare('UPDATE users SET name = ? WHERE id = ?')->execute([$name, $userId]);
        return true;
    }

    /** @return array{ok:bool, message:string} */
    public function changePassword(int $userId, string $currentPassword, string $newPassword, int $minLen = 8): array
    {
        if (strlen($newPassword) < $minLen || strlen($newPassword) > 200) {
            return ['ok' => false, 'message' => "New password must be at least $minLen characters."];
        }
        $q = $this->db->prepare('SELECT password_hash FROM users WHERE id = ?');
        $q->execute([$userId]);
        $hash = (string)$q->fetchColumn();
        if (!$hash || !password_verify($currentPassword, $hash)) {
            return ['ok' => false, 'message' => 'Current password is incorrect.'];
        }
        $this->db->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
            ->execute([password_hash($newPassword, PASSWORD_DEFAULT), $userId]);
        return ['ok' => true, 'message' => 'Password updated successfully.'];
    }

    /** Void a batch (e.g. a pallet was stolen). Unredeemed codes stop working immediately. */
    public function voidBatch(int $batchId): int
    {
        $this->db->beginTransaction();
        $this->db->prepare("UPDATE batches SET status='voided' WHERE id = ?")->execute([$batchId]);
        $u = $this->db->prepare("UPDATE codes SET status='voided' WHERE batch_id = ? AND status='active'");
        $u->execute([$batchId]);
        $this->db->commit();
        return $u->rowCount();
    }

    /** Claw back points for a fraudulent redemption. Balance may go negative; that blocks further claims. */
    public function reverseRedemption(int $codeId, string $by = 'admin'): bool
    {
        $this->begin();
        $q = $this->db->prepare(
            "SELECT c.redeemed_by, p.points FROM codes c JOIN batches b ON b.id=c.batch_id
             JOIN products p ON p.id=b.product_id WHERE c.id = ? AND c.status='redeemed'"
        );
        $q->execute([$codeId]);
        $row = $q->fetch();
        if (!$row) { $this->db->exec('ROLLBACK'); return false; }
        $g = $this->db->prepare("UPDATE codes SET status='voided' WHERE id = ? AND status='redeemed'");
        $g->execute([$codeId]);
        if ($g->rowCount() !== 1) { $this->db->exec('ROLLBACK'); return false; }
        $this->db->prepare('INSERT INTO ledger (user_id, delta, reason, ref, created_at) VALUES (?,?,?,?,?)')
            ->execute([$row['redeemed_by'], -(int)$row['points'], 'reversal', 'code:' . $codeId, self::now()]);
        $this->db->exec('COMMIT');
        return true;
    }

    /** Dashboard numbers. */
    public function stats(): array
    {
        $one = fn(string $sql) => (int)$this->db->query($sql)->fetchColumn();
        $fq = $this->db->prepare("SELECT COUNT(*) FROM attempts WHERE created_at >= ? AND outcome NOT IN ('success')");
        $fq->execute([self::now(-86400)]);
        return [
            'customers'          => $one("SELECT COUNT(*) FROM users WHERE role='customer'"),
            'codes_issued'       => $one("SELECT COUNT(*) FROM codes"),
            'codes_redeemed'     => $one("SELECT COUNT(*) FROM codes WHERE status='redeemed'"),
            'points_issued'      => $one("SELECT COALESCE(SUM(delta),0) FROM ledger WHERE delta > 0 AND reason='purchase'"),
            'points_outstanding' => $one("SELECT COALESCE(SUM(delta),0) FROM ledger"),
            'pending_claims'     => $one("SELECT COUNT(*) FROM reward_claims WHERE status='pending'"),
            'failed_24h'         => (int)$fq->fetchColumn(),
        ];
    }

    /** Suspicious users/IPs: many failures in the last 24h. */
    public function suspicious(int $threshold = 5): array
    {
        $q = $this->db->prepare(
            "SELECT a.ip, a.user_id, u.email, COUNT(*) AS failures, MAX(a.created_at) AS last_at
             FROM attempts a LEFT JOIN users u ON u.id = a.user_id
             WHERE a.created_at >= ? AND a.outcome IN ('invalid','malformed','already_used','voided','locked','login_fail')
             GROUP BY a.ip, a.user_id, u.email HAVING failures >= ? ORDER BY failures DESC LIMIT 50"
        );
        $q->execute([self::now(-86400), $threshold]);
        return $q->fetchAll();
    }
}
