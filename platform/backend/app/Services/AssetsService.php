<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use RuntimeException;

/**
 * Registers that post to the general ledger: investments, fixed assets and
 * depreciation, supplier bills (payables), loan loss provisioning and the
 * month-end loan interest accrual.
 */
final class AssetsService
{
    private Database $db;
    private GlService $gl;

    public const DEFAULT_PROVISION_RATES = [
        ['label' => 'Current', 'min' => null, 'max' => 0, 'rate' => 0],
        ['label' => '1-30 days', 'min' => 1, 'max' => 30, 'rate' => 0],
        ['label' => '31-90 days', 'min' => 31, 'max' => 90, 'rate' => 10],
        ['label' => '91-180 days', 'min' => 91, 'max' => 180, 'rate' => 35],
        ['label' => '181-365 days', 'min' => 181, 'max' => 365, 'rate' => 50],
        ['label' => 'Over 365 days', 'min' => 366, 'max' => null, 'rate' => 100],
    ];

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->gl = new GlService();
    }

    private function tenant(): string
    {
        return (string) $this->db->getTenantId();
    }

    private function requireLive(): void
    {
        if ($this->gl->goLiveDate() === null) {
            throw new RuntimeException('Enter opening balances (Accounting > Setup) before posting to the ledger.', 422);
        }
    }

    private function d(?string $date): string
    {
        $date = substr((string) ($date ?: date('Y-m-d')), 0, 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new RuntimeException('Invalid date.', 422);
        }
        return $date;
    }

    /**
     * Move cash in or out of a fund location for a non-member event and return
     * the ledger account behind that location.
     */
    private function moveCash(string $locationId, float $signed, string $type, string $description, string $userId, string $date): string
    {
        $loc = $this->db->fetchOne('SELECT * FROM fund_locations WHERE id = ? AND tenant_id = ?', [$locationId, $this->tenant()]);
        if (!$loc) {
            throw new RuntimeException('Fund location not found.', 404);
        }
        if ($signed < 0 && (float) $loc['balance'] < -$signed) {
            throw new RuntimeException('Insufficient funds in ' . $loc['name'] . '.', 422);
        }
        $acct = $this->gl->locationAccount($locationId);
        if (!$acct) {
            throw new RuntimeException('No ledger account is mapped for ' . $loc['name'] . '.', 422);
        }
        $this->db->query('UPDATE fund_locations SET balance = balance + ?, updated_at = NOW() WHERE id = ?', [$signed, $locationId]);
        $this->db->query(
            'INSERT INTO cash_movements (id, tenant_id, type, from_location_id, to_location_id, amount, performed_by, reference_number, description, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$this->gl->uuid(), $this->tenant(), $type, $signed < 0 ? $locationId : null, $signed >= 0 ? $locationId : null, abs($signed),
             $userId, 'ACC-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4))), mb_substr($description, 0, 480), $date . ' ' . date('H:i:s')],
        );
        return $acct;
    }

    private function entry(string $date, string $description, string $source, array $lines, string $userId, array $meta = []): array
    {
        return $this->gl->createEntry([
            'entry_date' => $date, 'description' => $description, 'source' => $source,
            'created_by' => $userId, 'approved_by' => $userId, 'metadata' => $meta,
        ], $lines);
    }

    // ==================================================================
    // Investments
    // ==================================================================

    public function listInvestments(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT i.*, a.code AS asset_code, a.name AS asset_name FROM investments i
             LEFT JOIN gl_accounts a ON a.id = i.asset_account_id
             WHERE i.tenant_id = ? ORDER BY i.status, i.name',
            [$this->tenant()],
        );
        $tot = ['cost' => 0.0, 'fair_value' => 0.0, 'accrued_income' => 0.0];
        foreach ($rows as $r) {
            if ($r['status'] === 'active') {
                $tot['cost'] += (float) $r['cost']; $tot['fair_value'] += (float) $r['fair_value']; $tot['accrued_income'] += (float) $r['accrued_income'];
            }
        }
        return ['items' => $rows, 'totals' => array_map(fn($v) => round($v, 2), $tot)];
    }

    public function saveInvestment(?string $id, array $d, string $userId): array
    {
        $name = trim((string) ($d['name'] ?? ''));
        if ($name === '') {
            throw new RuntimeException('Investment name is required.', 422);
        }
        $type = in_array($d['type'] ?? '', ['shares', 'fund', 'treasury', 'deposit', 'bond', 'other'], true) ? $d['type'] : 'other';
        $cost = round((float) ($d['cost'] ?? 0), 2);
        $fv = isset($d['fair_value']) && $d['fair_value'] !== '' ? round((float) $d['fair_value'], 2) : $cost;
        $f = [
            'name' => $name, 'institution' => $d['institution'] ?? null, 'type' => $type, 'reference' => $d['reference'] ?? null,
            'annual_rate' => round((float) ($d['annual_rate'] ?? 0), 4),
            'acquired_date' => !empty($d['acquired_date']) ? $this->d($d['acquired_date']) : null,
            'maturity_date' => !empty($d['maturity_date']) ? $this->d($d['maturity_date']) : null,
            'asset_account_id' => ($d['asset_account_id'] ?? '') ?: null,
            'income_account_id' => ($d['income_account_id'] ?? '') ?: null,
            'receivable_account_id' => ($d['receivable_account_id'] ?? '') ?: null,
            'notes' => $d['notes'] ?? null,
        ];
        return $this->db->transaction(function () use ($id, $d, $f, $cost, $fv, $userId) {
            if ($id) {
                $cur = $this->db->fetchOne('SELECT * FROM investments WHERE id = ? AND tenant_id = ?', [$id, $this->tenant()]);
                if (!$cur) { throw new RuntimeException('Investment not found.', 404); }
                $f['last_accrued_through'] = !empty($d['last_accrued_through']) ? $this->d($d['last_accrued_through']) : $cur['last_accrued_through'];
                $sets = implode(', ', array_map(fn($k) => "`{$k}` = ?", array_keys($f)));
                $this->db->query("UPDATE investments SET {$sets} WHERE id = ?", array_merge(array_values($f), [$id]));
            } else {
                $id = $this->gl->uuid();
                $f = array_merge($f, ['cost' => $cost, 'fair_value' => $fv,
                    'last_accrued_through' => !empty($d['last_accrued_through']) ? $this->d($d['last_accrued_through']) : null]);
                $cols = implode(', ', array_map(fn($k) => "`{$k}`", array_keys($f)));
                $q = implode(', ', array_fill(0, count($f), '?'));
                $this->db->query("INSERT INTO investments (id, tenant_id, {$cols}) VALUES (?, ?, {$q})", array_merge([$id, $this->tenant()], array_values($f)));
                // Optionally post the purchase: Dr investment, Cr cash
                if (!empty($d['post_purchase']) && !empty($d['location_id']) && $cost > 0) {
                    $this->requireLive();
                    if (!$f['asset_account_id']) { throw new RuntimeException('Choose the investment ledger account to post the purchase.', 422); }
                    $date = $f['acquired_date'] ?? date('Y-m-d');
                    $cash = $this->moveCash((string) $d['location_id'], -$cost, 'investment_purchase', 'Investment purchase: ' . $f['name'], $userId, $date);
                    $this->entry($date, 'Investment purchase: ' . $f['name'], 'investment', [
                        ['account_id' => $f['asset_account_id'], 'debit' => $cost, 'credit' => 0],
                        ['account_id' => $cash, 'debit' => 0, 'credit' => $cost],
                    ], $userId, ['investment_id' => $id]);
                }
            }
            return ['id' => $id];
        });
    }

    /** Accrue income on every active interest-bearing investment through a date. */
    public function accrueInvestments(string $through, string $userId, bool $post = true): array
    {
        $through = $this->d($through);
        $go = $this->gl->goLiveDate();
        $rows = []; $lines = []; $total = 0.0;
        foreach ($this->listInvestments()['items'] as $i) {
            if ($i['status'] !== 'active' || (float) $i['annual_rate'] <= 0) { continue; }
            // Start where the last accrual ended; otherwise at go-live or the purchase date, whichever is later
            $from = $i['last_accrued_through'] ?: max((string) $go, (string) $i['acquired_date']);
            if (!$from || $from >= $through) { continue; }
            $days = (int) (new \DateTimeImmutable($through))->diff(new \DateTimeImmutable($from))->days;
            $amt = round((float) $i['cost'] * (float) $i['annual_rate'] / 100 / 365 * $days, 2);
            if ($amt <= 0) { continue; }
            $recv = $i['receivable_account_id'] ?: $this->gl->rule('asset.investment_receivable');
            $inc = $i['income_account_id'] ?: $this->gl->rule('income.investment');
            $rows[] = ['id' => $i['id'], 'name' => $i['name'], 'from' => $from, 'days' => $days, 'amount' => $amt, 'ok' => (bool) ($recv && $inc)];
            if ($recv && $inc) {
                $lines[] = ['account_id' => $recv, 'debit' => $amt, 'credit' => 0, 'memo' => $i['name']];
                $lines[] = ['account_id' => $inc, 'debit' => 0, 'credit' => $amt, 'memo' => $i['name']];
                $total += $amt;
            }
        }
        $entry = null;
        if ($post && $lines) {
            $this->requireLive();
            $entry = $this->db->transaction(function () use ($through, $lines, $rows, $userId) {
                $e = $this->entry($through, 'Investment income accrual through ' . $through, 'investment', $lines, $userId);
                foreach ($rows as $r) {
                    if ($r['ok']) {
                        $this->db->query('UPDATE investments SET accrued_income = accrued_income + ?, last_accrued_through = ? WHERE id = ?', [$r['amount'], $through, $r['id']]);
                    }
                }
                return $e;
            });
        }
        return ['through' => $through, 'rows' => $rows, 'total' => round($total, 2), 'entry' => $entry];
    }

    /** Income received in cash: clears accrued income first, the rest is income. */
    public function receiveInvestmentIncome(string $id, float $amount, string $date, string $locationId, string $userId): array
    {
        $this->requireLive();
        $date = $this->d($date);
        $i = $this->db->fetchOne('SELECT * FROM investments WHERE id = ? AND tenant_id = ?', [$id, $this->tenant()]);
        if (!$i) { throw new RuntimeException('Investment not found.', 404); }
        $amount = round($amount, 2);
        if ($amount <= 0) { throw new RuntimeException('Amount must be positive.', 422); }
        $recv = $i['receivable_account_id'] ?: $this->gl->requireRule('asset.investment_receivable');
        $inc = $i['income_account_id'] ?: $this->gl->requireRule('income.investment');
        $clear = round(min($amount, (float) $i['accrued_income']), 2);
        return $this->db->transaction(function () use ($i, $amount, $date, $locationId, $userId, $recv, $inc, $clear) {
            $cash = $this->moveCash($locationId, $amount, 'investment_income', 'Investment income: ' . $i['name'], $userId, $date);
            $lines = [['account_id' => $cash, 'debit' => $amount, 'credit' => 0]];
            if ($clear > 0) { $lines[] = ['account_id' => $recv, 'debit' => 0, 'credit' => $clear, 'memo' => 'Accrued income received']; }
            if ($amount - $clear > 0.004) { $lines[] = ['account_id' => $inc, 'debit' => 0, 'credit' => round($amount - $clear, 2)]; }
            $e = $this->entry($date, 'Investment income received: ' . $i['name'], 'investment', $lines, $userId, ['investment_id' => $i['id']]);
            $this->db->query('UPDATE investments SET accrued_income = accrued_income - ? WHERE id = ?', [$clear, $i['id']]);
            return $e;
        });
    }

    /** Mark to fair value; the change goes to the fair value reserve in equity. */
    public function revalueInvestment(string $id, float $fairValue, string $date, string $userId): array
    {
        $this->requireLive();
        $date = $this->d($date);
        $i = $this->db->fetchOne('SELECT * FROM investments WHERE id = ? AND tenant_id = ?', [$id, $this->tenant()]);
        if (!$i) { throw new RuntimeException('Investment not found.', 404); }
        if (!$i['asset_account_id']) { throw new RuntimeException('Set the investment ledger account first.', 422); }
        $diff = round($fairValue - (float) $i['fair_value'], 2);
        if (abs($diff) < 0.005) { throw new RuntimeException('Fair value is unchanged.', 422); }
        $reserve = $this->gl->requireRule('equity.fair_value_reserve');
        return $this->db->transaction(function () use ($i, $diff, $fairValue, $date, $userId, $reserve) {
            $lines = $diff > 0
                ? [['account_id' => $i['asset_account_id'], 'debit' => $diff, 'credit' => 0], ['account_id' => $reserve, 'debit' => 0, 'credit' => $diff]]
                : [['account_id' => $reserve, 'debit' => -$diff, 'credit' => 0], ['account_id' => $i['asset_account_id'], 'debit' => 0, 'credit' => -$diff]];
            $e = $this->entry($date, 'Fair value adjustment: ' . $i['name'], 'investment', $lines, $userId, ['investment_id' => $i['id']]);
            $this->db->query('UPDATE investments SET fair_value = ? WHERE id = ?', [round($fairValue, 2), $i['id']]);
            return $e;
        });
    }

    /** Sale or redemption: cash in, carrying value out, difference to gain/loss. */
    public function disposeInvestment(string $id, float $proceeds, string $date, string $locationId, string $userId): array
    {
        $this->requireLive();
        $date = $this->d($date);
        $i = $this->db->fetchOne('SELECT * FROM investments WHERE id = ? AND tenant_id = ?', [$id, $this->tenant()]);
        if (!$i || $i['status'] !== 'active') { throw new RuntimeException('Active investment not found.', 404); }
        if (!$i['asset_account_id']) { throw new RuntimeException('Set the investment ledger account first.', 422); }
        $proceeds = round($proceeds, 2); $carrying = round((float) $i['fair_value'], 2);
        $gl = $this->gl->requireRule('income.gain_loss_disposal');
        return $this->db->transaction(function () use ($i, $proceeds, $carrying, $date, $locationId, $userId, $gl) {
            $lines = [];
            if ($proceeds > 0) {
                $cash = $this->moveCash($locationId, $proceeds, 'investment_disposal', 'Investment disposal: ' . $i['name'], $userId, $date);
                $lines[] = ['account_id' => $cash, 'debit' => $proceeds, 'credit' => 0];
            }
            if ($carrying > 0) { $lines[] = ['account_id' => $i['asset_account_id'], 'debit' => 0, 'credit' => $carrying]; }
            $gain = round($proceeds - $carrying, 2);
            if ($gain > 0) { $lines[] = ['account_id' => $gl, 'debit' => 0, 'credit' => $gain, 'memo' => 'Gain on disposal']; }
            if ($gain < 0) { $lines[] = ['account_id' => $gl, 'debit' => -$gain, 'credit' => 0, 'memo' => 'Loss on disposal']; }
            $e = $this->entry($date, 'Investment disposal: ' . $i['name'], 'investment', $lines, $userId, ['investment_id' => $i['id']]);
            $this->db->query("UPDATE investments SET status = 'disposed', disposed_date = ?, fair_value = 0 WHERE id = ?", [$date, $i['id']]);
            return array_merge($e, ['gain' => $gain]);
        });
    }

    // ==================================================================
    // Fixed assets
    // ==================================================================

    public function listCategories(): array
    {
        return $this->db->fetchAll(
            'SELECT c.*, (SELECT COUNT(*) FROM fixed_assets f WHERE f.category_id = c.id) AS asset_count FROM fixed_asset_categories c WHERE c.tenant_id = ? ORDER BY c.name',
            [$this->tenant()],
        );
    }

    public function saveCategory(?string $id, array $d): array
    {
        $name = trim((string) ($d['name'] ?? ''));
        if ($name === '') { throw new RuntimeException('Category name is required.', 422); }
        $f = [
            'name' => $name,
            'method' => ($d['method'] ?? '') === 'reducing_balance' ? 'reducing_balance' : 'straight_line',
            'useful_life_months' => max(1, (int) ($d['useful_life_months'] ?? 60)),
            'annual_rate' => round((float) ($d['annual_rate'] ?? 20), 2),
            'asset_account_id' => ($d['asset_account_id'] ?? '') ?: null,
            'accum_account_id' => ($d['accum_account_id'] ?? '') ?: null,
            'expense_account_id' => ($d['expense_account_id'] ?? '') ?: null,
        ];
        if ($id) {
            $sets = implode(', ', array_map(fn($k) => "`{$k}` = ?", array_keys($f)));
            $this->db->query("UPDATE fixed_asset_categories SET {$sets} WHERE id = ? AND tenant_id = ?", array_merge(array_values($f), [$id, $this->tenant()]));
        } else {
            $id = $this->gl->uuid();
            $cols = implode(', ', array_map(fn($k) => "`{$k}`", array_keys($f)));
            $q = implode(', ', array_fill(0, count($f), '?'));
            $this->db->query("INSERT INTO fixed_asset_categories (id, tenant_id, {$cols}) VALUES (?, ?, {$q})", array_merge([$id, $this->tenant()], array_values($f)));
        }
        return ['id' => $id];
    }

    public function deleteCategory(string $id): void
    {
        if ((int) $this->db->fetchColumn('SELECT COUNT(*) FROM fixed_assets WHERE category_id = ?', [$id]) > 0) {
            throw new RuntimeException('This category has assets.', 422);
        }
        $this->db->query('DELETE FROM fixed_asset_categories WHERE id = ? AND tenant_id = ?', [$id, $this->tenant()]);
    }

    public function listAssets(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT f.*, c.name AS category_name FROM fixed_assets f LEFT JOIN fixed_asset_categories c ON c.id = f.category_id
             WHERE f.tenant_id = ? ORDER BY f.status, f.asset_number',
            [$this->tenant()],
        );
        $tot = ['cost' => 0.0, 'accumulated' => 0.0, 'nbv' => 0.0];
        foreach ($rows as &$r) {
            $r['net_book_value'] = round((float) $r['cost'] - (float) $r['accumulated_depreciation'], 2);
            if ($r['status'] !== 'disposed') {
                $tot['cost'] += (float) $r['cost']; $tot['accumulated'] += (float) $r['accumulated_depreciation']; $tot['nbv'] += $r['net_book_value'];
            }
        }
        unset($r);
        return ['items' => $rows, 'totals' => array_map(fn($v) => round($v, 2), $tot)];
    }

    public function saveAsset(?string $id, array $d, string $userId): array
    {
        $name = trim((string) ($d['name'] ?? ''));
        if ($name === '') { throw new RuntimeException('Asset name is required.', 422); }
        $cat = $this->db->fetchOne('SELECT * FROM fixed_asset_categories WHERE id = ? AND tenant_id = ?', [(string) ($d['category_id'] ?? ''), $this->tenant()]);
        if (!$cat) { throw new RuntimeException('Choose an asset category.', 422); }
        $cost = round((float) ($d['cost'] ?? 0), 2);
        if ($cost <= 0) { throw new RuntimeException('Cost must be greater than zero.', 422); }
        $f = [
            'name' => $name, 'category_id' => $cat['id'], 'serial_number' => $d['serial_number'] ?? null, 'location' => $d['location'] ?? null,
            'supplier' => $d['supplier'] ?? null, 'cost' => $cost, 'salvage_value' => round((float) ($d['salvage_value'] ?? 0), 2),
            'acquired_date' => $this->d($d['acquired_date'] ?? null),
            'method' => in_array($d['method'] ?? '', ['straight_line', 'reducing_balance'], true) ? $d['method'] : $cat['method'],
            'useful_life_months' => max(1, (int) (($d['useful_life_months'] ?? '') !== '' ? $d['useful_life_months'] : $cat['useful_life_months'])),
            'annual_rate' => round((float) (($d['annual_rate'] ?? '') !== '' ? $d['annual_rate'] : $cat['annual_rate']), 2),
            'notes' => $d['notes'] ?? null,
        ];
        return $this->db->transaction(function () use ($id, $d, $f, $cat, $cost, $userId) {
            if ($id) {
                $cur = $this->db->fetchOne('SELECT * FROM fixed_assets WHERE id = ? AND tenant_id = ?', [$id, $this->tenant()]);
                if (!$cur) { throw new RuntimeException('Asset not found.', 404); }
                if ((float) $cur['accumulated_depreciation'] > 0 && abs((float) $cur['cost'] - $cost) > 0.004 && empty($d['allow_cost_change'])) {
                    throw new RuntimeException('Cost cannot be changed after depreciation has been charged.', 422);
                }
                $sets = implode(', ', array_map(fn($k) => "`{$k}` = ?", array_keys($f)));
                $this->db->query("UPDATE fixed_assets SET {$sets} WHERE id = ?", array_merge(array_values($f), [$id]));
            } else {
                $id = $this->gl->uuid();
                $n = (int) $this->db->fetchColumn('SELECT COUNT(*) FROM fixed_assets WHERE tenant_id = ?', [$this->tenant()]) + 1;
                $number = trim((string) ($d['asset_number'] ?? '')) ?: sprintf('FA-%04d', $n);
                while ($this->db->fetchOne('SELECT id FROM fixed_assets WHERE tenant_id = ? AND asset_number = ?', [$this->tenant(), $number])) {
                    $number = sprintf('FA-%04d', ++$n);
                }
                // Opening position for assets owned before go-live
                $f['accumulated_depreciation'] = round(min($cost, max(0.0, (float) ($d['accumulated_depreciation'] ?? 0))), 2);
                $f['last_depreciated_through'] = !empty($d['last_depreciated_through']) ? $this->d($d['last_depreciated_through']) : null;
                $f['status'] = ($cost - $f['salvage_value'] - $f['accumulated_depreciation']) <= 0.005 ? 'fully_depreciated' : 'active';
                $cols = implode(', ', array_map(fn($k) => "`{$k}`", array_keys($f)));
                $q = implode(', ', array_fill(0, count($f), '?'));
                $this->db->query("INSERT INTO fixed_assets (id, tenant_id, asset_number, {$cols}) VALUES (?, ?, ?, {$q})", array_merge([$id, $this->tenant(), $number], array_values($f)));
                if (!empty($d['post_purchase']) && !empty($d['location_id'])) {
                    $this->requireLive();
                    if (!$cat['asset_account_id']) { throw new RuntimeException('The category has no asset ledger account.', 422); }
                    $cash = $this->moveCash((string) $d['location_id'], -$cost, 'asset_purchase', 'Asset purchase: ' . $f['name'], $userId, $f['acquired_date']);
                    $this->entry($f['acquired_date'], 'Asset purchase: ' . $f['name'] . ' (' . $number . ')', 'fixed_asset', [
                        ['account_id' => $cat['asset_account_id'], 'debit' => $cost, 'credit' => 0],
                        ['account_id' => $cash, 'debit' => 0, 'credit' => $cost],
                    ], $userId, ['asset_id' => $id]);
                }
            }
            return ['id' => $id];
        });
    }

    /** Depreciation for one asset over a number of whole months, capped at the depreciable amount. */
    public static function depreciationFor(array $a, int $months): float
    {
        $cost = (float) $a['cost']; $salvage = (float) $a['salvage_value']; $accum = (float) $a['accumulated_depreciation'];
        $remaining = round($cost - $salvage - $accum, 2);
        if ($remaining <= 0 || $months <= 0) { return 0.0; }
        if ($a['method'] === 'reducing_balance') {
            $nbv = $cost - $accum; $charge = 0.0; $rate = (float) $a['annual_rate'] / 100 / 12;
            for ($i = 0; $i < $months; $i++) {
                $c = min($nbv * $rate, max(0.0, $nbv - $salvage));
                $charge += $c; $nbv -= $c;
            }
            return round(min($charge, $remaining), 2);
        }
        $monthly = ($cost - $salvage) / max(1, (int) $a['useful_life_months']);
        return round(min($monthly * $months, $remaining), 2);
    }

    /** Whole months to charge: from the month after the last charge (or after acquisition) through the month of $through. */
    private function monthsToCharge(array $a, string $throughMonthEnd): int
    {
        $last = $a['last_depreciated_through'] ?: date('Y-m-t', strtotime($a['acquired_date']));
        $l = new \DateTimeImmutable(date('Y-m-01', strtotime($last)));
        $t = new \DateTimeImmutable(date('Y-m-01', strtotime($throughMonthEnd)));
        if ($t <= $l) { return 0; }
        $diff = $l->diff($t);
        return $diff->y * 12 + $diff->m;
    }

    public function depreciationRun(string $through, string $userId, bool $post): array
    {
        $through = date('Y-m-t', strtotime($this->d($through)));
        $cats = [];
        foreach ($this->listCategories() as $c) { $cats[$c['id']] = $c; }
        $rows = []; $byCat = []; $total = 0.0; $problems = [];
        foreach ($this->listAssets()['items'] as $a) {
            if ($a['status'] !== 'active') { continue; }
            $months = $this->monthsToCharge($a, $through);
            $amt = self::depreciationFor($a, $months);
            if ($amt <= 0) { continue; }
            $c = $cats[$a['category_id']] ?? null;
            $ok = $c && $c['accum_account_id'] && $c['expense_account_id'];
            if (!$ok) { $problems[] = $a['asset_number'] . ': category has no depreciation accounts'; }
            $rows[] = ['id' => $a['id'], 'asset_number' => $a['asset_number'], 'name' => $a['name'], 'category' => $a['category_name'], 'months' => $months, 'amount' => $amt, 'ok' => (bool) $ok];
            if ($ok) { $byCat[$a['category_id']] = ($byCat[$a['category_id']] ?? 0.0) + $amt; $total += $amt; }
        }
        $entry = null;
        if ($post && $byCat) {
            $this->requireLive();
            $entry = $this->db->transaction(function () use ($through, $byCat, $cats, $rows, $userId) {
                $lines = [];
                foreach ($byCat as $cid => $amt) {
                    $lines[] = ['account_id' => $cats[$cid]['expense_account_id'], 'debit' => round($amt, 2), 'credit' => 0, 'memo' => $cats[$cid]['name']];
                    $lines[] = ['account_id' => $cats[$cid]['accum_account_id'], 'debit' => 0, 'credit' => round($amt, 2), 'memo' => $cats[$cid]['name']];
                }
                $e = $this->entry($through, 'Depreciation through ' . $through, 'depreciation', $lines, $userId);
                foreach ($rows as $r) {
                    if (!$r['ok']) { continue; }
                    $this->db->query(
                        "UPDATE fixed_assets SET accumulated_depreciation = accumulated_depreciation + ?, last_depreciated_through = ?,
                                status = IF(cost - salvage_value - (accumulated_depreciation + ?) <= 0.005, 'fully_depreciated', status) WHERE id = ?",
                        [$r['amount'], $through, $r['amount'], $r['id']],
                    );
                }
                return $e;
            });
        }
        return ['through' => $through, 'rows' => $rows, 'total' => round($total, 2), 'problems' => $problems, 'entry' => $entry];
    }

    public function disposeAsset(string $id, string $date, float $proceeds, ?string $locationId, string $userId): array
    {
        $this->requireLive();
        $date = $this->d($date);
        $a = $this->db->fetchOne('SELECT * FROM fixed_assets WHERE id = ? AND tenant_id = ?', [$id, $this->tenant()]);
        if (!$a || $a['status'] === 'disposed') { throw new RuntimeException('Asset not found or already disposed.', 404); }
        $c = $this->db->fetchOne('SELECT * FROM fixed_asset_categories WHERE id = ?', [$a['category_id']]);
        if (!$c || !$c['asset_account_id'] || !$c['accum_account_id']) { throw new RuntimeException('The asset category is missing its ledger accounts.', 422); }
        $gl = $this->gl->requireRule('income.gain_loss_disposal');
        $proceeds = round($proceeds, 2); $cost = (float) $a['cost']; $accum = (float) $a['accumulated_depreciation'];
        return $this->db->transaction(function () use ($a, $c, $date, $proceeds, $locationId, $userId, $gl, $cost, $accum) {
            $lines = [];
            if ($accum > 0) { $lines[] = ['account_id' => $c['accum_account_id'], 'debit' => $accum, 'credit' => 0]; }
            if ($proceeds > 0) {
                if (!$locationId) { throw new RuntimeException('Choose where the proceeds were received.', 422); }
                $cash = $this->moveCash($locationId, $proceeds, 'asset_disposal', 'Asset disposal: ' . $a['name'], $userId, $date);
                $lines[] = ['account_id' => $cash, 'debit' => $proceeds, 'credit' => 0];
            }
            $lines[] = ['account_id' => $c['asset_account_id'], 'debit' => 0, 'credit' => $cost];
            $gain = round($proceeds - ($cost - $accum), 2);
            if ($gain > 0) { $lines[] = ['account_id' => $gl, 'debit' => 0, 'credit' => $gain, 'memo' => 'Gain on disposal']; }
            if ($gain < 0) { $lines[] = ['account_id' => $gl, 'debit' => -$gain, 'credit' => 0, 'memo' => 'Loss on disposal']; }
            $e = $this->entry($date, 'Asset disposal: ' . $a['name'] . ' (' . $a['asset_number'] . ')', 'fixed_asset', $lines, $userId, ['asset_id' => $a['id']]);
            $this->db->query("UPDATE fixed_assets SET status = 'disposed', disposed_date = ?, disposal_proceeds = ? WHERE id = ?", [$date, $proceeds, $a['id']]);
            return array_merge($e, ['gain' => $gain]);
        });
    }

    // ==================================================================
    // Payables
    // ==================================================================

    public function listSuppliers(): array
    {
        return $this->db->fetchAll(
            "SELECT s.*, COALESCE((SELECT SUM(b.amount) FROM supplier_bills b WHERE b.supplier_id = s.id AND b.status = 'open'), 0) AS open_balance
             FROM suppliers s WHERE s.tenant_id = ? ORDER BY s.name",
            [$this->tenant()],
        );
    }

    public function saveSupplier(?string $id, array $d): array
    {
        $name = trim((string) ($d['name'] ?? ''));
        if ($name === '') { throw new RuntimeException('Supplier name is required.', 422); }
        if ($id) {
            $this->db->query('UPDATE suppliers SET name = ?, contact = ?, phone = ?, email = ? WHERE id = ? AND tenant_id = ?',
                [$name, $d['contact'] ?? null, $d['phone'] ?? null, $d['email'] ?? null, $id, $this->tenant()]);
        } else {
            if ($this->db->fetchOne('SELECT id FROM suppliers WHERE tenant_id = ? AND name = ?', [$this->tenant(), $name])) {
                throw new RuntimeException('A supplier with that name already exists.', 422);
            }
            $id = $this->gl->uuid();
            $this->db->query('INSERT INTO suppliers (id, tenant_id, name, contact, phone, email) VALUES (?, ?, ?, ?, ?, ?)',
                [$id, $this->tenant(), $name, $d['contact'] ?? null, $d['phone'] ?? null, $d['email'] ?? null]);
        }
        return ['id' => $id];
    }

    public function listBills(?string $status = null): array
    {
        $where = 'b.tenant_id = ?'; $p = [$this->tenant()];
        if ($status) { $where .= ' AND b.status = ?'; $p[] = $status; }
        $rows = $this->db->fetchAll(
            "SELECT b.*, s.name AS supplier_name, a.code AS expense_code, a.name AS expense_name
             FROM supplier_bills b JOIN suppliers s ON s.id = b.supplier_id LEFT JOIN gl_accounts a ON a.id = b.expense_account_id
             WHERE {$where} ORDER BY b.status = 'open' DESC, b.bill_date DESC LIMIT 500",
            $p,
        );
        $open = 0.0;
        foreach ($rows as $r) { if ($r['status'] === 'open') { $open += (float) $r['amount']; } }
        return ['items' => $rows, 'open_total' => round($open, 2)];
    }

    /** Record a bill: Dr expense (or asset), Cr accounts payable. */
    public function createBill(array $d, string $userId): array
    {
        $this->requireLive();
        $supplier = $this->db->fetchOne('SELECT * FROM suppliers WHERE id = ? AND tenant_id = ?', [(string) ($d['supplier_id'] ?? ''), $this->tenant()]);
        if (!$supplier) { throw new RuntimeException('Choose a supplier.', 422); }
        $amount = round((float) ($d['amount'] ?? 0), 2);
        if ($amount <= 0) { throw new RuntimeException('Amount must be greater than zero.', 422); }
        $exp = $this->gl->getAccount((string) ($d['expense_account_id'] ?? ''));
        if (!$exp) { throw new RuntimeException('Choose the ledger account to charge.', 422); }
        $ap = $this->gl->requireRule('liability.accounts_payable');
        $date = $this->d($d['bill_date'] ?? null);
        return $this->db->transaction(function () use ($d, $supplier, $amount, $exp, $ap, $date, $userId) {
            $id = $this->gl->uuid();
            $desc = trim((string) ($d['description'] ?? '')) ?: ('Bill from ' . $supplier['name']);
            $e = $this->entry($date, 'Bill: ' . $supplier['name'] . ($d['bill_number'] ?? '' ? ' #' . $d['bill_number'] : '') . ' - ' . $desc, 'payable', [
                ['account_id' => $exp['id'], 'debit' => $amount, 'credit' => 0],
                ['account_id' => $ap, 'debit' => 0, 'credit' => $amount, 'memo' => $supplier['name']],
            ], $userId, ['bill_id' => $id]);
            $this->db->query(
                'INSERT INTO supplier_bills (id, tenant_id, supplier_id, bill_number, bill_date, due_date, amount, expense_account_id, description, journal_entry_id, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$id, $this->tenant(), $supplier['id'], ($d['bill_number'] ?? '') ?: null, $date, !empty($d['due_date']) ? $this->d($d['due_date']) : null,
                 $amount, $exp['id'], $desc, $e['id'], $userId],
            );
            return ['id' => $id, 'entry' => $e];
        });
    }

    /** Pay a bill: Dr accounts payable, Cr cash from the chosen location. */
    public function payBill(string $id, string $date, string $locationId, string $userId): array
    {
        $this->requireLive();
        $date = $this->d($date);
        $b = $this->db->fetchOne('SELECT b.*, s.name AS supplier_name FROM supplier_bills b JOIN suppliers s ON s.id = b.supplier_id WHERE b.id = ? AND b.tenant_id = ?', [$id, $this->tenant()]);
        if (!$b || $b['status'] !== 'open') { throw new RuntimeException('Open bill not found.', 404); }
        $ap = $this->gl->requireRule('liability.accounts_payable');
        return $this->db->transaction(function () use ($b, $date, $locationId, $userId, $ap) {
            $amount = (float) $b['amount'];
            $cash = $this->moveCash($locationId, -$amount, 'bill_payment', 'Bill payment: ' . $b['supplier_name'], $userId, $date);
            $e = $this->entry($date, 'Bill payment: ' . $b['supplier_name'] . ($b['bill_number'] ? ' #' . $b['bill_number'] : ''), 'payable', [
                ['account_id' => $ap, 'debit' => $amount, 'credit' => 0, 'memo' => $b['supplier_name']],
                ['account_id' => $cash, 'debit' => 0, 'credit' => $amount],
            ], $userId, ['bill_id' => $b['id']]);
            $this->db->query("UPDATE supplier_bills SET status = 'paid', paid_date = ?, paid_from_location_id = ?, payment_entry_id = ? WHERE id = ?", [$date, $locationId, $e['id'], $b['id']]);
            return $e;
        });
    }

    public function voidBill(string $id, string $userId): array
    {
        $b = $this->db->fetchOne('SELECT * FROM supplier_bills WHERE id = ? AND tenant_id = ?', [$id, $this->tenant()]);
        if (!$b || $b['status'] !== 'open') { throw new RuntimeException('Only open bills can be voided.', 422); }
        return $this->db->transaction(function () use ($b, $userId) {
            $rev = $b['journal_entry_id'] ? $this->gl->reverse($b['journal_entry_id'], $userId, date('Y-m-d'), 'Void bill') : null;
            $this->db->query("UPDATE supplier_bills SET status = 'void' WHERE id = ?", [$b['id']]);
            return ['reversal' => $rev];
        });
    }

    // ==================================================================
    // Loan loss provisioning and loan interest accrual
    // ==================================================================

    public function provisionRates(): array
    {
        $raw = $this->gl->getSetting('provision_rates');
        $rates = $raw ? json_decode($raw, true) : null;
        return is_array($rates) && $rates ? $rates : self::DEFAULT_PROVISION_RATES;
    }

    public function saveProvisionRates(array $rates): array
    {
        $out = [];
        foreach ($rates as $r) {
            $out[] = ['label' => (string) ($r['label'] ?? ''), 'min' => ($r['min'] ?? '') === '' || $r['min'] === null ? null : (int) $r['min'],
                      'max' => ($r['max'] ?? '') === '' || $r['max'] === null ? null : (int) $r['max'], 'rate' => max(0.0, min(100.0, (float) ($r['rate'] ?? 0)))];
        }
        if (!$out) { throw new RuntimeException('At least one ageing band is required.', 422); }
        $this->gl->setSetting('provision_rates', json_encode($out));
        return $out;
    }

    public function provisionReview(string $asOf): array
    {
        $asOf = $this->d($asOf);
        $rates = $this->provisionRates();
        $bands = [];
        foreach ($rates as $i => $r) { $bands[$i] = array_merge($r, ['count' => 0, 'balance' => 0.0, 'required' => 0.0]); }
        $loans = $this->db->fetchAll(
            "SELECT outstanding_balance, next_payment_date FROM loans WHERE tenant_id = ? AND status IN ('active','delinquent','default') AND outstanding_balance > 0",
            [$this->tenant()],
        );
        $required = 0.0; $book = 0.0;
        foreach ($loans as $l) {
            $days = $l['next_payment_date'] && $l['next_payment_date'] < $asOf
                ? (int) (new \DateTimeImmutable($asOf))->diff(new \DateTimeImmutable($l['next_payment_date']))->days : 0;
            foreach ($bands as $i => $b) {
                if (($b['min'] === null || $days >= $b['min']) && ($b['max'] === null || $days <= $b['max'])) {
                    $bal = (float) $l['outstanding_balance'];
                    $bands[$i]['count']++; $bands[$i]['balance'] += $bal; $bands[$i]['required'] += $bal * $b['rate'] / 100;
                    $required += $bal * $b['rate'] / 100; $book += $bal;
                    break;
                }
            }
        }
        foreach ($bands as &$b) { $b['balance'] = round($b['balance'], 2); $b['required'] = round($b['required'], 2); }
        unset($b);
        $allowanceAcct = $this->gl->rule('loan.provision');
        $current = $allowanceAcct ? -$this->gl->accountBalance($allowanceAcct, $asOf) : 0.0;   // contra asset: credit balance
        $required = round($required, 2);
        return ['as_of' => $asOf, 'bands' => array_values($bands), 'loan_book' => round($book, 2), 'required' => $required,
                'current_allowance' => round($current, 2), 'adjustment' => round($required - $current, 2), 'mapped' => (bool) $allowanceAcct];
    }

    public function postProvision(string $asOf, string $userId): array
    {
        $this->requireLive();
        $r = $this->provisionReview($asOf);
        $adj = $r['adjustment'];
        if (abs($adj) < 0.005) { throw new RuntimeException('The allowance already equals the required amount.', 422); }
        $allow = $this->gl->requireRule('loan.provision');
        $exp = $this->gl->requireRule('loan.provision_expense');
        $lines = $adj > 0
            ? [['account_id' => $exp, 'debit' => $adj, 'credit' => 0], ['account_id' => $allow, 'debit' => 0, 'credit' => $adj]]
            : [['account_id' => $allow, 'debit' => -$adj, 'credit' => 0], ['account_id' => $exp, 'debit' => 0, 'credit' => -$adj]];
        $e = $this->db->transaction(fn() => $this->entry($r['as_of'], 'Loan loss provision adjustment at ' . $r['as_of'], 'provision', $lines, $userId, ['required' => $r['required']]));
        return ['entry' => $e, 'adjustment' => $adj];
    }

    /**
     * Month-end accrual of loan interest earned but not yet paid. Posts
     * Dr interest receivable / Cr interest income at the date, and reverses it
     * the next day, so interest is still recognised when payments arrive.
     */
    public function accrueLoanInterest(string $asOf, string $userId, bool $post): array
    {
        $asOf = $this->d($asOf);
        $loans = $this->db->fetchAll(
            "SELECT l.id, l.loan_number, l.outstanding_balance, l.interest_rate, l.account_id, l.disbursed_at, l.created_at, l.metadata,
                    (SELECT MAX(t.created_at) FROM transactions t WHERE t.account_id = l.account_id AND t.type IN ('loan_payment','loan_disbursement') AND DATE(t.created_at) <= ?) AS last_txn
             FROM loans l WHERE l.tenant_id = ? AND l.status IN ('active','delinquent') AND l.outstanding_balance > 0",
            [$asOf, $this->tenant()],
        );
        $total = 0.0; $rows = [];
        foreach ($loans as $l) {
            $meta = json_decode((string) ($l['metadata'] ?? ''), true) ?: [];
            $last = $l['last_txn'] ?? ($meta['last_payment_date'] ?? ($l['disbursed_at'] ?? $l['created_at']));
            $last = substr((string) $last, 0, 10);
            if ($last >= $asOf) { continue; }
            $days = (int) (new \DateTimeImmutable($asOf))->diff(new \DateTimeImmutable($last))->days;
            $amt = round((float) $l['outstanding_balance'] * (float) $l['interest_rate'] / 100 / 365 * $days, 2);
            if ($amt <= 0) { continue; }
            $rows[] = ['loan_number' => $l['loan_number'], 'since' => $last, 'days' => $days, 'amount' => $amt];
            $total += $amt;
        }
        $total = round($total, 2);
        $entry = null; $reversal = null;
        if ($post && $total > 0) {
            $this->requireLive();
            $recv = $this->gl->requireRule('loan.interest_receivable');
            $inc = $this->gl->requireRule('loan.interest_income');
            [$entry, $reversal] = $this->db->transaction(function () use ($asOf, $total, $recv, $inc, $userId, $rows) {
                $e = $this->entry($asOf, 'Loan interest accrued at ' . $asOf . ' (' . count($rows) . ' loans)', 'accrual', [
                    ['account_id' => $recv, 'debit' => $total, 'credit' => 0],
                    ['account_id' => $inc, 'debit' => 0, 'credit' => $total],
                ], $userId);
                $r = $this->gl->reverse($e['id'], $userId, date('Y-m-d', strtotime($asOf . ' +1 day')), 'Reverse loan interest accrual of ' . $asOf);
                return [$e, $r];
            });
        }
        return ['as_of' => $asOf, 'rows' => $rows, 'total' => $total, 'entry' => $entry, 'reversal' => $reversal];
    }
}
