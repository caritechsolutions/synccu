<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use RuntimeException;

/**
 * General ledger: chart of accounts, posting rules, journals, automatic
 * posting of operational transactions, period control and ledger reports.
 *
 * Conventions
 *  - Journal lines carry non-negative debit / credit amounts; an entry balances.
 *  - Only entries with status = 'posted' affect balances.
 *  - An account's "balance" in reports is shown on its natural side: assets
 *    and expenses are debit-positive, liabilities, equity and income are
 *    credit-positive (contra accounts therefore show negative).
 *  - Operational transactions dated after the go-live (opening balance) date
 *    are posted automatically by syncAuto(), which is idempotent.
 */
final class GlService
{
    private Database $db;
    private static bool $schemaReady = false;
    private ?array $ruleCache = null;
    private array $locationCache = [];

    /** rule key => [label, group] — what each automatic posting needs. */
    public const RULES = [
        'cash.vault'                 => ['Cash in vault / safe', 'Cash'],
        'cash.drawer'                => ['Cash in teller drawers', 'Cash'],
        'cash.bank'                  => ['Cash at bank', 'Cash'],
        'cash.over_short'            => ['Suspense / cash over and short', 'Cash'],
        'clearing.internal'          => ['Internal clearing (loan to account, payment from account)', 'Cash'],
        'product.savings'            => ['Savings deposits', 'Member funds'],
        'product.checking'           => ['Checking deposits', 'Member funds'],
        'product.term_deposit'       => ['Term deposits', 'Member funds'],
        'product.regular_shares'     => ['Regular (non-qualifying) shares', 'Member funds'],
        'product.permanent_shares'   => ['Permanent (qualifying) shares', 'Member funds'],
        'loan.principal'             => ['Loans to members', 'Loans'],
        'loan.interest_income'       => ['Interest on loans', 'Loans'],
        'loan.interest_receivable'   => ['Loan interest receivable', 'Loans'],
        'loan.provision'             => ['Allowance for loan losses', 'Loans'],
        'loan.provision_expense'     => ['Provision for loan losses (expense)', 'Loans'],
        'income.fees'                => ['Fee income', 'Income'],
        'income.late_fees'           => ['Late fee income', 'Income'],
        'income.investment'          => ['Investment income', 'Income'],
        'income.gain_loss_disposal'  => ['Gain / loss on disposal', 'Income'],
        'asset.investment_receivable' => ['Investment income receivable', 'Investments'],
        'equity.fair_value_reserve'  => ['Unrealized gains on investments', 'Equity'],
        'equity.retained_earnings'   => ['Undivided surplus / retained earnings', 'Equity'],
        'equity.statutory_reserve'   => ['Statutory reserve', 'Equity'],
        'liability.accounts_payable' => ['Accounts payable', 'Liabilities'],
        'liability.billpay'          => ['Payable to billers (member bill pay)', 'Liabilities'],
        'expense.default'            => ['Expenses (default)', 'Expenses'],
        'expense.member_interest'    => ['Interest and dividends paid to members', 'Expenses'],
        'expense.depreciation'       => ['Depreciation', 'Expenses'],
    ];

    /** Standard credit-union template: [code, name, type, contra, regulatory code, rule keys] */
    private const TEMPLATE = [
        ['1010', 'Cash at hand (tills and vault)', 'asset', 0, '1A', ['cash.vault', 'cash.drawer']],
        ['1020', 'Cash at bank', 'asset', 0, '1B', ['cash.bank']],
        ['1100', 'Loans to members', 'asset', 0, '2A', ['loan.principal']],
        ['1190', 'Allowance for loan losses', 'asset', 1, '2B', ['loan.provision']],
        ['1210', 'Investments - treasury notes and bonds', 'asset', 0, '3C', []],
        ['1220', 'Investments - shares', 'asset', 0, '3C', []],
        ['1230', 'Investments - funds', 'asset', 0, '3C', []],
        ['1240', 'Investments - deposits', 'asset', 0, '3C', []],
        ['1310', 'Loan interest receivable', 'asset', 0, '4A', ['loan.interest_receivable']],
        ['1320', 'Other receivables', 'asset', 0, '5A', []],
        ['1330', 'Investment income receivable', 'asset', 0, '5B', ['asset.investment_receivable']],
        ['1510', 'Furniture and equipment (cost)', 'asset', 0, null, []],
        ['1520', 'Computer equipment (cost)', 'asset', 0, null, []],
        ['1590', 'Accumulated depreciation', 'asset', 1, null, []],
        ['1900', 'Internal clearing', 'asset', 0, null, ['clearing.internal']],
        ['1910', 'Suspense / cash over and short', 'asset', 0, null, ['cash.over_short']],
        ['2010', "Members' regular deposits", 'liability', 0, '8A', ['product.savings', 'product.checking']],
        ['2020', "Members' term deposits", 'liability', 0, '8B', ['product.term_deposit']],
        ['2030', 'Non-qualifying shares', 'liability', 0, '8C', ['product.regular_shares']],
        ['2100', 'Accounts payable', 'liability', 0, '10', ['liability.accounts_payable']],
        ['2110', 'Payable to billers', 'liability', 0, '10', ['liability.billpay']],
        ['3010', 'Qualifying shares', 'equity', 0, '13', ['product.permanent_shares']],
        ['3110', 'Statutory reserve', 'equity', 0, '14A', ['equity.statutory_reserve']],
        ['3120', 'Liquidity reserve', 'equity', 0, '14B', []],
        ['3130', 'Common good fund', 'equity', 0, '14C', []],
        ['3200', 'Unrealized gains on investments', 'equity', 0, '15D', ['equity.fair_value_reserve']],
        ['3300', 'Undivided surplus', 'equity', 0, '15A', ['equity.retained_earnings']],
        ['4010', 'Interest on loans', 'income', 0, '18', ['loan.interest_income']],
        ['4020', 'Investment income', 'income', 0, '19', ['income.investment']],
        ['4030', 'Fees and other income', 'income', 0, null, ['income.fees', 'income.late_fees']],
        ['4040', 'Gain / loss on disposal of assets', 'income', 0, null, ['income.gain_loss_disposal']],
        ['5010', 'Office expenses', 'expense', 0, '26', []],
        ['5020', 'Professional fees', 'expense', 0, '29', []],
        ['5030', 'Rent', 'expense', 0, '29', []],
        ['5040', 'League and regulatory fees', 'expense', 0, '29', []],
        ['5050', 'Education, promotion and advertising', 'expense', 0, '29', []],
        ['5060', 'Annual general meeting', 'expense', 0, '29', []],
        ['5070', 'Bank charges', 'expense', 0, '29', []],
        ['5080', 'Depreciation', 'expense', 0, '29', ['expense.depreciation']],
        ['5090', 'Provision for loan losses', 'expense', 0, '29', ['loan.provision_expense']],
        ['5100', 'Interest and dividends paid to members', 'expense', 0, '29', ['expense.member_interest']],
        ['5900', 'Other expenses', 'expense', 0, '29', ['expense.default']],
    ];

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->ensureSchema();
    }

    private function tenant(): string
    {
        return (string) $this->db->getTenantId();
    }

    public function uuid(): string
    {
        $d = random_bytes(16);
        $d[6] = chr(ord($d[6]) & 0x0f | 0x40);
        $d[8] = chr(ord($d[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
    }

    /** Lazy, one-off schema touches that migrations cannot do (dynamic tables). */
    private function ensureSchema(): void
    {
        if (self::$schemaReady) {
            return;
        }
        self::$schemaReady = true;
        try {
            (new CashManagementService())->ensureSchema();
        } catch (\Throwable) {
        }
        try {
            $this->db->query('ALTER TABLE `fund_locations` ADD COLUMN `gl_account_id` CHAR(36) DEFAULT NULL');
        } catch (\Throwable) {
            // already there
        }
    }

    // ------------------------------------------------------------------
    // Settings
    // ------------------------------------------------------------------

    public function getSetting(string $key, ?string $default = null): ?string
    {
        $v = $this->db->fetchColumn('SELECT setting_value FROM gl_settings WHERE tenant_id = ? AND setting_key = ?', [$this->tenant(), $key]);
        return ($v === false || $v === null) ? $default : (string) $v;
    }

    public function setSetting(string $key, ?string $value): void
    {
        $this->db->query(
            'INSERT INTO gl_settings (tenant_id, setting_key, setting_value) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)',
            [$this->tenant(), $key, $value],
        );
    }

    public function goLiveDate(): ?string
    {
        return $this->getSetting('go_live_date');
    }

    public function lockedThrough(): ?string
    {
        return $this->getSetting('locked_through');
    }

    public function fiscalYearStart(string $asOf): string
    {
        $m = (int) ($this->getSetting('fiscal_year_start_month', '1'));
        $m = max(1, min(12, $m));
        $y = (int) substr($asOf, 0, 4);
        $start = sprintf('%04d-%02d-01', $y, $m);
        if ($start > $asOf) {
            $start = sprintf('%04d-%02d-01', $y - 1, $m);
        }
        return $start;
    }

    public function status(): array
    {
        $t = $this->tenant();
        return [
            'accounts'        => (int) $this->db->fetchColumn('SELECT COUNT(*) FROM gl_accounts WHERE tenant_id = ?', [$t]),
            'go_live_date'    => $this->goLiveDate(),
            'locked_through'  => $this->lockedThrough(),
            'fiscal_year_start_month' => (int) $this->getSetting('fiscal_year_start_month', '1'),
            'require_approval' => $this->getSetting('require_approval', '1') === '1',
            'pending_journals' => (int) $this->db->fetchColumn("SELECT COUNT(*) FROM gl_journal_entries WHERE tenant_id = ? AND status = 'pending'", [$t]),
            'posted_entries'  => (int) $this->db->fetchColumn("SELECT COUNT(*) FROM gl_journal_entries WHERE tenant_id = ? AND status = 'posted'", [$t]),
            'live'            => $this->goLiveDate() !== null,
        ];
    }

    // ------------------------------------------------------------------
    // Chart of accounts
    // ------------------------------------------------------------------

    public function listAccounts(?string $asOf = null, bool $activeOnly = false): array
    {
        $t = $this->tenant();
        $rows = $this->db->fetchAll(
            'SELECT a.*,
                    COALESCE(b.debit, 0) AS total_debit, COALESCE(b.credit, 0) AS total_credit, COALESCE(b.n, 0) AS line_count
             FROM gl_accounts a
             LEFT JOIN (
                SELECT l.account_id, SUM(l.debit) AS debit, SUM(l.credit) AS credit, COUNT(*) AS n
                FROM gl_journal_lines l JOIN gl_journal_entries e ON e.id = l.entry_id
                WHERE l.tenant_id = ? AND e.status = \'posted\' AND e.entry_date <= ?
                GROUP BY l.account_id
             ) b ON b.account_id = a.id
             WHERE a.tenant_id = ?' . ($activeOnly ? ' AND a.is_active = 1' : '') . '
             ORDER BY a.code',
            [$t, $asOf ?? '9999-12-31', $t],
        );
        foreach ($rows as &$r) {
            $net = round((float) $r['total_debit'] - (float) $r['total_credit'], 2);
            $r['net_debit'] = $net;
            $r['balance'] = in_array($r['type'], ['asset', 'expense'], true) ? $net : -$net;
            $r['is_contra'] = (int) $r['is_contra'];
            $r['is_active'] = (int) $r['is_active'];
        }
        unset($r);
        return $rows;
    }

    public function getAccount(string $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM gl_accounts WHERE id = ? AND tenant_id = ?', [$id, $this->tenant()]);
    }

    public function findAccountByCode(string $code): ?array
    {
        return $this->db->fetchOne('SELECT * FROM gl_accounts WHERE code = ? AND tenant_id = ?', [$code, $this->tenant()]);
    }

    public function createAccount(array $d): array
    {
        $code = trim((string) ($d['code'] ?? ''));
        $name = trim((string) ($d['name'] ?? ''));
        $type = (string) ($d['type'] ?? '');
        if ($code === '' || $name === '') {
            throw new RuntimeException('Account code and name are required.', 422);
        }
        if (!in_array($type, ['asset', 'liability', 'equity', 'income', 'expense'], true)) {
            throw new RuntimeException('Account type must be asset, liability, equity, income or expense.', 422);
        }
        if ($this->findAccountByCode($code)) {
            throw new RuntimeException("Account code {$code} already exists.", 422);
        }
        $id = $this->uuid();
        $this->db->query(
            'INSERT INTO gl_accounts (id, tenant_id, code, name, type, is_contra, regulatory_code, description, is_active)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)',
            [$id, $this->tenant(), $code, $name, $type, !empty($d['is_contra']) ? 1 : 0,
             ($d['regulatory_code'] ?? '') !== '' ? trim((string) $d['regulatory_code']) : null,
             ($d['description'] ?? '') !== '' ? (string) $d['description'] : null],
        );
        return $this->getAccount($id);
    }

    public function updateAccount(string $id, array $d): array
    {
        $acct = $this->getAccount($id);
        if (!$acct) {
            throw new RuntimeException('Account not found.', 404);
        }
        $used = (int) $this->db->fetchColumn('SELECT COUNT(*) FROM gl_journal_lines WHERE account_id = ?', [$id]) > 0;
        $set = [];
        $p = [];
        if (isset($d['code']) && trim((string) $d['code']) !== $acct['code']) {
            $code = trim((string) $d['code']);
            if ($code === '') {
                throw new RuntimeException('Account code cannot be empty.', 422);
            }
            if ($this->findAccountByCode($code)) {
                throw new RuntimeException("Account code {$code} already exists.", 422);
            }
            $set[] = 'code = ?'; $p[] = $code;
        }
        if (isset($d['name']) && trim((string) $d['name']) !== '') { $set[] = 'name = ?'; $p[] = trim((string) $d['name']); }
        if (isset($d['type']) && $d['type'] !== $acct['type']) {
            if ($used) {
                throw new RuntimeException('The type of an account with postings cannot be changed.', 422);
            }
            if (!in_array($d['type'], ['asset', 'liability', 'equity', 'income', 'expense'], true)) {
                throw new RuntimeException('Invalid account type.', 422);
            }
            $set[] = 'type = ?'; $p[] = $d['type'];
        }
        if (array_key_exists('is_contra', $d)) { $set[] = 'is_contra = ?'; $p[] = !empty($d['is_contra']) ? 1 : 0; }
        if (array_key_exists('regulatory_code', $d)) { $set[] = 'regulatory_code = ?'; $p[] = trim((string) $d['regulatory_code']) !== '' ? trim((string) $d['regulatory_code']) : null; }
        if (array_key_exists('description', $d)) { $set[] = 'description = ?'; $p[] = trim((string) $d['description']) !== '' ? (string) $d['description'] : null; }
        if (array_key_exists('is_active', $d)) { $set[] = 'is_active = ?'; $p[] = !empty($d['is_active']) ? 1 : 0; }
        if ($set) {
            $p[] = $id;
            $this->db->query('UPDATE gl_accounts SET ' . implode(', ', $set) . ' WHERE id = ?', $p);
        }
        return $this->getAccount($id);
    }

    public function deleteAccount(string $id): void
    {
        $acct = $this->getAccount($id);
        if (!$acct) {
            throw new RuntimeException('Account not found.', 404);
        }
        if ((int) $this->db->fetchColumn('SELECT COUNT(*) FROM gl_journal_lines WHERE account_id = ?', [$id]) > 0) {
            throw new RuntimeException('This account has postings. Mark it inactive instead of deleting it.', 422);
        }
        if ((int) $this->db->fetchColumn('SELECT COUNT(*) FROM gl_posting_rules WHERE tenant_id = ? AND account_id = ?', [$this->tenant(), $id]) > 0) {
            throw new RuntimeException('This account is used by a posting rule. Re-map the rule first.', 422);
        }
        $this->db->query('DELETE FROM gl_accounts WHERE id = ?', [$id]);
    }

    /** Load the standard template chart and default posting rules (only fills gaps). */
    public function loadTemplate(): array
    {
        $created = 0; $rules = 0;
        $existingRules = $this->getRules();
        foreach (self::TEMPLATE as [$code, $name, $type, $contra, $reg, $ruleKeys]) {
            $acct = $this->findAccountByCode($code);
            if (!$acct) {
                $acct = $this->createAccount(['code' => $code, 'name' => $name, 'type' => $type, 'is_contra' => $contra, 'regulatory_code' => $reg]);
                $created++;
            }
            foreach ($ruleKeys as $k) {
                if (empty($existingRules[$k])) {
                    $this->setRule($k, $acct['id']);
                    $rules++;
                }
            }
        }
        $this->ruleCache = null;
        return ['accounts_created' => $created, 'rules_set' => $rules];
    }

    // ------------------------------------------------------------------
    // Posting rules
    // ------------------------------------------------------------------

    /** @return array<string,string> rule key => account id */
    public function getRules(): array
    {
        if ($this->ruleCache === null) {
            $this->ruleCache = [];
            foreach ($this->db->fetchAll('SELECT rule_key, account_id FROM gl_posting_rules WHERE tenant_id = ?', [$this->tenant()]) as $r) {
                $this->ruleCache[$r['rule_key']] = $r['account_id'];
            }
        }
        return $this->ruleCache;
    }

    public function setRule(string $key, ?string $accountId): void
    {
        if ($accountId === null || $accountId === '') {
            $this->db->query('DELETE FROM gl_posting_rules WHERE tenant_id = ? AND rule_key = ?', [$this->tenant(), $key]);
        } else {
            if (!$this->getAccount($accountId)) {
                throw new RuntimeException("Unknown ledger account for rule {$key}.", 422);
            }
            $this->db->query(
                'INSERT INTO gl_posting_rules (id, tenant_id, rule_key, account_id) VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE account_id = VALUES(account_id)',
                [$this->uuid(), $this->tenant(), $key, $accountId],
            );
        }
        $this->ruleCache = null;
    }

    public function rule(string $key): ?string
    {
        return $this->getRules()[$key] ?? null;
    }

    /** Rule lookup that throws a clear message naming the missing mapping. */
    public function requireRule(string $key): string
    {
        $id = $this->rule($key);
        if (!$id) {
            $label = self::RULES[$key][0] ?? $key;
            throw new RuntimeException("No ledger account is mapped for \"{$label}\". Set it under Accounting > Setup > Posting map.", 422);
        }
        return $id;
    }

    // ------------------------------------------------------------------
    // Journal entries
    // ------------------------------------------------------------------

    private function nextEntryNumber(string $date): string
    {
        $year = substr($date, 0, 4);
        $max = $this->db->fetchColumn(
            "SELECT MAX(CAST(SUBSTRING_INDEX(entry_number, '-', -1) AS UNSIGNED)) FROM gl_journal_entries WHERE tenant_id = ? AND entry_number LIKE ?",
            [$this->tenant(), "JE-{$year}-%"],
        );
        return sprintf('JE-%s-%06d', $year, ((int) $max) + 1);
    }

    /**
     * Create a journal entry.
     *
     * $h: entry_date, description, source, source_type, source_id, created_by,
     *     metadata, status (default posted), bump_if_locked (bool)
     * $lines: [account_id, debit, credit, memo]
     */
    public function createEntry(array $h, array $lines): array
    {
        $date = substr((string) ($h['entry_date'] ?? date('Y-m-d')), 0, 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new RuntimeException('Invalid journal date.', 422);
        }
        $status = $h['status'] ?? 'posted';
        $desc = trim((string) ($h['description'] ?? ''));
        if ($desc === '') {
            throw new RuntimeException('A journal description is required.', 422);
        }

        $clean = [];
        $td = 0.0; $tc = 0.0;
        foreach ($lines as $ln) {
            $debit = round((float) ($ln['debit'] ?? 0), 2);
            $credit = round((float) ($ln['credit'] ?? 0), 2);
            if ($debit < 0 || $credit < 0) {
                throw new RuntimeException('Journal amounts cannot be negative.', 422);
            }
            if ($debit == 0.0 && $credit == 0.0) {
                continue;
            }
            if ($debit > 0 && $credit > 0) {
                throw new RuntimeException('A journal line may have a debit or a credit, not both.', 422);
            }
            $accountId = (string) ($ln['account_id'] ?? '');
            $clean[] = ['account_id' => $accountId, 'debit' => $debit, 'credit' => $credit, 'memo' => isset($ln['memo']) ? mb_substr((string) $ln['memo'], 0, 255) : null];
            $td += $debit; $tc += $credit;
        }
        if (count($clean) < 2) {
            throw new RuntimeException('A journal needs at least two lines.', 422);
        }
        $td = round($td, 2); $tc = round($tc, 2);
        if (abs($td - $tc) >= 0.005) {
            throw new RuntimeException(sprintf('Journal does not balance: debits %.2f, credits %.2f.', $td, $tc), 422);
        }
        $ids = array_values(array_unique(array_column($clean, 'account_id')));
        $in = implode(',', array_fill(0, count($ids), '?'));
        $found = $this->db->fetchAll("SELECT id, is_active, code FROM gl_accounts WHERE tenant_id = ? AND id IN ({$in})", array_merge([$this->tenant()], $ids));
        if (count($found) !== count($ids)) {
            throw new RuntimeException('A journal line refers to an unknown ledger account.', 422);
        }
        if (($h['source'] ?? 'manual') === 'manual') {
            foreach ($found as $f) {
                if (!(int) $f['is_active']) {
                    throw new RuntimeException("Account {$f['code']} is inactive.", 422);
                }
            }
        }

        if ($status === 'posted') {
            $locked = $this->lockedThrough();
            if ($locked !== null && $date <= $locked) {
                if (!empty($h['bump_if_locked'])) {
                    $desc .= " (dated {$date}; period closed)";
                    $date = date('Y-m-d', strtotime($locked . ' +1 day'));
                } else {
                    throw new RuntimeException("The period through {$locked} is closed. Use a later date or reopen the period.", 422);
                }
            }
        }

        $id = $this->uuid();
        $number = $this->nextEntryNumber($date);
        $this->db->query(
            'INSERT INTO gl_journal_entries
                (id, tenant_id, entry_number, entry_date, description, source, source_type, source_id, status, total,
                 created_by, approved_by, approved_at, reversal_of, metadata)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $id, $this->tenant(), $number, $date, mb_substr($desc, 0, 255), $h['source'] ?? 'manual',
                $h['source_type'] ?? null, $h['source_id'] ?? null, $status, $td,
                $h['created_by'] ?? null, $h['approved_by'] ?? null, isset($h['approved_by']) ? date('Y-m-d H:i:s') : null,
                $h['reversal_of'] ?? null, isset($h['metadata']) ? json_encode($h['metadata']) : null,
            ],
        );
        foreach ($clean as $i => $ln) {
            $this->db->query(
                'INSERT INTO gl_journal_lines (id, tenant_id, entry_id, line_no, account_id, debit, credit, memo) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$this->uuid(), $this->tenant(), $id, $i + 1, $ln['account_id'], $ln['debit'], $ln['credit'], $ln['memo']],
            );
        }
        return ['id' => $id, 'entry_number' => $number, 'entry_date' => $date, 'total' => $td, 'status' => $status];
    }

    public function getEntry(string $id): ?array
    {
        $e = $this->db->fetchOne(
            "SELECT e.*, CONCAT(c.first_name, ' ', c.last_name) AS created_by_name, CONCAT(a.first_name, ' ', a.last_name) AS approved_by_name
             FROM gl_journal_entries e
             LEFT JOIN users c ON c.id = e.created_by
             LEFT JOIN users a ON a.id = e.approved_by
             WHERE e.id = ? AND e.tenant_id = ?",
            [$id, $this->tenant()],
        );
        if (!$e) {
            return null;
        }
        $e['lines'] = $this->db->fetchAll(
            'SELECT l.*, a.code AS account_code, a.name AS account_name FROM gl_journal_lines l
             JOIN gl_accounts a ON a.id = l.account_id WHERE l.entry_id = ? ORDER BY l.line_no',
            [$id],
        );
        return $e;
    }

    public function listEntries(array $f, int $page = 1, int $perPage = 25): array
    {
        $where = 'e.tenant_id = ?'; $p = [$this->tenant()];
        if (!empty($f['status'])) { $where .= ' AND e.status = ?'; $p[] = $f['status']; }
        if (!empty($f['source'])) {
            if ($f['source'] === 'not_auto') { $where .= " AND e.source <> 'auto'"; }
            else { $where .= ' AND e.source = ?'; $p[] = $f['source']; }
        }
        if (!empty($f['from'])) { $where .= ' AND e.entry_date >= ?'; $p[] = $f['from']; }
        if (!empty($f['to'])) { $where .= ' AND e.entry_date <= ?'; $p[] = $f['to']; }
        if (!empty($f['search'])) { $where .= ' AND (e.description LIKE ? OR e.entry_number LIKE ?)'; $p[] = '%' . $f['search'] . '%'; $p[] = '%' . $f['search'] . '%'; }
        $total = (int) $this->db->fetchColumn("SELECT COUNT(*) FROM gl_journal_entries e WHERE {$where}", $p);
        $offset = max(0, ($page - 1) * $perPage);
        $items = $this->db->fetchAll(
            "SELECT e.id, e.entry_number, e.entry_date, e.description, e.source, e.status, e.total, e.reversal_of, e.reversed_by_entry,
                    CONCAT(c.first_name, ' ', c.last_name) AS created_by_name
             FROM gl_journal_entries e LEFT JOIN users c ON c.id = e.created_by
             WHERE {$where} ORDER BY e.entry_date DESC, e.entry_number DESC LIMIT {$perPage} OFFSET {$offset}",
            $p,
        );
        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $perPage];
    }

    /** Manual journal: pending until approved by a second user, unless approval is switched off. */
    public function createManual(array $h, array $lines, string $userId): array
    {
        $needApproval = $this->getSetting('require_approval', '1') === '1';
        $h['source'] = 'manual';
        $h['created_by'] = $userId;
        $h['status'] = $needApproval ? 'pending' : 'posted';
        if (!$needApproval) {
            $h['approved_by'] = $userId;
        }
        return $this->db->transaction(fn() => $this->createEntry($h, $lines));
    }

    public function approve(string $id, string $userId): array
    {
        $e = $this->getEntry($id);
        if (!$e) {
            throw new RuntimeException('Journal not found.', 404);
        }
        if ($e['status'] !== 'pending') {
            throw new RuntimeException('Only pending journals can be approved.', 422);
        }
        if ($e['created_by'] === $userId) {
            throw new RuntimeException('A journal must be approved by someone other than the person who entered it.', 403);
        }
        $locked = $this->lockedThrough();
        if ($locked !== null && $e['entry_date'] <= $locked) {
            throw new RuntimeException("The period through {$locked} is closed.", 422);
        }
        $this->db->query("UPDATE gl_journal_entries SET status = 'posted', approved_by = ?, approved_at = NOW() WHERE id = ?", [$userId, $id]);
        return $this->getEntry($id);
    }

    public function reject(string $id, string $userId, string $reason = ''): array
    {
        $e = $this->getEntry($id);
        if (!$e) {
            throw new RuntimeException('Journal not found.', 404);
        }
        if ($e['status'] !== 'pending') {
            throw new RuntimeException('Only pending journals can be rejected.', 422);
        }
        $meta = json_decode((string) ($e['metadata'] ?? ''), true) ?: [];
        $meta['rejected_by'] = $userId; $meta['rejected_reason'] = $reason;
        $this->db->query("UPDATE gl_journal_entries SET status = 'rejected', metadata = ? WHERE id = ?", [json_encode($meta), $id]);
        return $this->getEntry($id);
    }

    /** Post an equal and opposite entry. The original stays in the ledger. */
    public function reverse(string $id, string $userId, ?string $date = null, ?string $description = null): array
    {
        $e = $this->getEntry($id);
        if (!$e) {
            throw new RuntimeException('Journal not found.', 404);
        }
        if ($e['status'] !== 'posted') {
            throw new RuntimeException('Only posted journals can be reversed.', 422);
        }
        if (!empty($e['reversed_by_entry'])) {
            throw new RuntimeException('This journal has already been reversed.', 422);
        }
        $lines = array_map(fn($l) => ['account_id' => $l['account_id'], 'debit' => (float) $l['credit'], 'credit' => (float) $l['debit'], 'memo' => $l['memo']], $e['lines']);
        return $this->db->transaction(function () use ($e, $lines, $userId, $date, $description, $id) {
            $rev = $this->createEntry([
                'entry_date' => $date ?: date('Y-m-d'),
                'description' => $description ?: ('Reversal of ' . $e['entry_number'] . ': ' . $e['description']),
                'source' => 'reversal', 'created_by' => $userId, 'approved_by' => $userId, 'reversal_of' => $id,
            ], $lines);
            $this->db->query('UPDATE gl_journal_entries SET reversed_by_entry = ? WHERE id = ?', [$rev['id'], $id]);
            return $rev;
        });
    }

    // ------------------------------------------------------------------
    // Opening balances
    // ------------------------------------------------------------------

    public function getOpening(): array
    {
        $e = $this->db->fetchOne("SELECT id FROM gl_journal_entries WHERE tenant_id = ? AND source = 'opening' AND status = 'posted' ORDER BY entry_date DESC LIMIT 1", [$this->tenant()]);
        return ['go_live_date' => $this->goLiveDate(), 'entry' => $e ? $this->getEntry($e['id']) : null];
    }

    /** Save (or replace) the opening balance journal and set the go-live date. */
    public function saveOpening(string $date, array $lines, string $userId): array
    {
        $date = substr($date, 0, 10);
        $locked = $this->lockedThrough();
        if ($locked !== null && $date <= $locked) {
            throw new RuntimeException("The period through {$locked} is closed. Reopen it before changing opening balances.", 422);
        }
        return $this->db->transaction(function () use ($date, $lines, $userId) {
            $old = $this->db->fetchAll("SELECT id FROM gl_journal_entries WHERE tenant_id = ? AND source = 'opening'", [$this->tenant()]);
            foreach ($old as $o) {
                $this->db->query('DELETE FROM gl_journal_lines WHERE entry_id = ?', [$o['id']]);
                $this->db->query('DELETE FROM gl_journal_entries WHERE id = ?', [$o['id']]);
            }
            $entry = $this->createEntry([
                'entry_date' => $date, 'description' => 'Opening balances at ' . $date, 'source' => 'opening',
                'created_by' => $userId, 'approved_by' => $userId,
            ], $lines);
            $this->setSetting('go_live_date', $date);
            return $entry;
        });
    }

    // ------------------------------------------------------------------
    // Automatic posting
    // ------------------------------------------------------------------

    private function location(?string $id): ?array
    {
        if (!$id) {
            return null;
        }
        if (!array_key_exists($id, $this->locationCache)) {
            try {
                $this->locationCache[$id] = $this->db->fetchOne('SELECT id, type, name, gl_account_id FROM fund_locations WHERE id = ? AND tenant_id = ?', [$id, $this->tenant()]);
            } catch (\Throwable) {
                $this->locationCache[$id] = null;
            }
        }
        return $this->locationCache[$id];
    }

    /** Ledger account for a physical fund location (its own mapping, else the rule for its type). */
    public function locationAccount(?string $locationId): ?string
    {
        $loc = $this->location($locationId);
        if (!$loc) {
            return null;
        }
        if (!empty($loc['gl_account_id'])) {
            return $loc['gl_account_id'];
        }
        $key = ['vault' => 'cash.vault', 'drawer' => 'cash.drawer', 'bank_account' => 'cash.bank'][$loc['type']] ?? 'cash.vault';
        return $this->rule($key);
    }

    /** Cash-side account for a receipt/payment given its method and optional location. */
    private function cashAccount(?string $method, ?string $locationId): ?string
    {
        $byLoc = $this->locationAccount($locationId);
        if ($byLoc) {
            return $byLoc;
        }
        return match ($method) {
            'cash'     => $this->rule('cash.drawer') ?? $this->rule('cash.vault'),
            'internal', 'account' => $this->rule('clearing.internal'),
            default    => $this->rule('cash.bank') ?? $this->rule('cash.vault'),   // check, wire, ach, legacy, unknown
        };
    }

    /** Ledger account behind a member account (its product's mapping, else the rule for its type). */
    public function memberAccountGl(array $t): ?string
    {
        $type = $t['account_type'] ?? null;
        if ($type === 'loan') {
            return $this->rule('loan.principal');
        }
        if (!empty($t['product_gl_account_id'])) {
            return $t['product_gl_account_id'];
        }
        return $type ? $this->rule('product.' . $type) : null;
    }

    /**
     * Journal lines for one operational transaction.
     * @return array{0: ?array, 1: ?string} [lines, reason-if-not-postable]; [[], null] means "nothing to post".
     */
    private function linesForTransaction(array $t): array
    {
        $amount = round(abs((float) $t['amount']), 2);
        if ($amount == 0.0) {
            return [[], null];
        }
        $m = json_decode((string) ($t['metadata'] ?? ''), true) ?: [];
        $member = $this->memberAccountGl($t);
        $need = function (?string $acct, string $what) {
            if (!$acct) {
                throw new RuntimeException("no ledger account mapped for {$what}");
            }
            return $acct;
        };
        $dr = fn(string $a, float $v, ?string $memo = null) => ['account_id' => $a, 'debit' => round($v, 2), 'credit' => 0, 'memo' => $memo];
        $cr = fn(string $a, float $v, ?string $memo = null) => ['account_id' => $a, 'debit' => 0, 'credit' => round($v, 2), 'memo' => $memo];

        try {
            switch ($t['type']) {
                case 'deposit':
                    $mem = $need($member, 'this account product');
                    if (($m['source'] ?? '') === 'loan_disbursement') {
                        return [[$dr($need($this->rule('clearing.internal'), 'internal clearing'), $amount), $cr($mem, $amount)], null];
                    }
                    $cash = $need($this->cashAccount($m['funding_source'] ?? 'cash', $m['drawer_id'] ?? null), 'cash received');
                    return [[$dr($cash, $amount), $cr($mem, $amount)], null];

                case 'withdrawal':
                    $mem = $need($member, 'this account product');
                    if (($m['source'] ?? '') === 'loan_payment') {
                        return [[$dr($mem, $amount), $cr($need($this->rule('clearing.internal'), 'internal clearing'), $amount)], null];
                    }
                    if (!empty($m['bill_payment']) || ($m['source'] ?? '') === 'billpay') {
                        return [[$dr($mem, $amount), $cr($need($this->rule('liability.billpay'), 'payable to billers'), $amount)], null];
                    }
                    $cash = $need($this->cashAccount($m['disbursement_method'] ?? 'cash', $m['drawer_id'] ?? null), 'cash paid out');
                    return [[$dr($mem, $amount), $cr($cash, $amount)], null];

                case 'transfer':
                    // Stored as two rows; post once, from the row whose pair is not yet posted.
                    if (!empty($t['related_transaction_id'])) {
                        $pairPosted = (int) $this->db->fetchColumn(
                            "SELECT COUNT(*) FROM gl_journal_entries WHERE tenant_id = ? AND source_type = 'transaction' AND source_id = ?",
                            [$this->tenant(), $t['related_transaction_id']],
                        );
                        if ($pairPosted) {
                            return [[], null];
                        }
                    }
                    $other = $this->db->fetchOne(
                        'SELECT a.account_type, p.gl_account_id AS product_gl_account_id FROM accounts a
                         LEFT JOIN account_products p ON p.id = a.account_product_id WHERE a.id = ?',
                        [$t['related_account_id']],
                    );
                    $mine = $need($member, 'the source account product');
                    $theirs = $need($other ? $this->memberAccountGl($other) : null, 'the destination account product');
                    // Direction: recorded in metadata for new rows; older rows are told apart by their description
                    $isOut = isset($m['direction']) ? $m['direction'] === 'out' : stripos((string) $t['description'], 'transfer from') !== 0;
                    [$from, $to] = $isOut ? [$mine, $theirs] : [$theirs, $mine];
                    if ($from === $to) {
                        return [[], null];
                    }
                    return [[$dr($from, $amount), $cr($to, $amount)], null];

                case 'loan_disbursement':
                    $loans = $need($this->rule('loan.principal'), 'loans to members');
                    $method = $m['disbursement_method'] ?? 'cash';
                    if ($method === 'account') {
                        $credit = $need($this->rule('clearing.internal'), 'internal clearing');
                    } elseif (!empty($m['source_location_id'])) {
                        $credit = $need($this->locationAccount($m['source_location_id']), 'the funding location');
                    } elseif (!empty($m['historical'])) {
                        $credit = $need($this->rule('cash.over_short'), 'suspense');
                    } else {
                        $credit = $need($this->cashAccount($method, null), 'cash paid out');
                    }
                    return [[$dr($loans, $amount), $cr($credit, $amount)], null];

                case 'loan_payment':
                    $loans = $need($this->rule('loan.principal'), 'loans to members');
                    $interest = round(min($amount, max(0.0, (float) ($m['interest'] ?? 0))), 2);
                    $principal = round($amount - $interest, 2);
                    $fromAccount = $t['related_account_id'] ?? ($m['from_account_id'] ?? null);
                    $debit = $fromAccount
                        ? $need($this->rule('clearing.internal'), 'internal clearing')
                        : $need($this->cashAccount($m['method'] ?? 'cash', $m['drawer_id'] ?? null), 'cash received');
                    $lines = [$dr($debit, $amount)];
                    if ($principal > 0) { $lines[] = $cr($loans, $principal, 'Principal'); }
                    if ($interest > 0) { $lines[] = $cr($need($this->rule('loan.interest_income'), 'interest on loans'), $interest, 'Interest'); }
                    return [$lines, null];

                case 'fee':
                    return [[$dr($need($member, 'this account product'), $amount), $cr($need($this->rule('income.fees'), 'fee income'), $amount)], null];

                case 'late_fee':
                    return [[$dr($need($this->rule('loan.principal'), 'loans to members'), $amount), $cr($need($this->rule('income.late_fees') ?? $this->rule('income.fees'), 'late fee income'), $amount)], null];

                case 'interest':
                    return [[$dr($need($this->rule('expense.member_interest'), 'interest paid to members'), $amount), $cr($need($member, 'this account product'), $amount)], null];

                case 'expense':
                    $cat = (string) ($m['category'] ?? '');
                    $exp = ($cat !== '' ? $this->rule('expense.' . $cat) : null) ?? $this->rule('expense.default');
                    $cash = $this->cashAccount($m['paid_from'] ?? 'bank', $m['location_id'] ?? null);
                    return [[$dr($need($exp, 'expenses'), $amount), $cr($need($cash, 'cash paid out'), $amount)], null];

                case 'payment':
                    return [[$dr($need($member, 'this account product'), $amount), $cr($need($this->rule('liability.billpay'), 'payable to billers'), $amount)], null];

                case 'external_transfer':
                case 'network_transfer':
                    $fee = round(max(0.0, (float) ($m['transfer_fee'] ?? 0)), 2);
                    $fee = min($fee, $amount);
                    $lines = [$dr($need($member, 'this account product'), $amount), $cr($need($this->rule('cash.bank'), 'cash at bank'), round($amount - $fee, 2))];
                    if ($fee > 0) { $lines[] = $cr($need($this->rule('income.fees'), 'fee income'), $fee, 'Transfer fee'); }
                    return [$lines, null];

                case 'adjustment':
                    $mem = $need($member, 'this account');
                    $susp = $need($this->rule('cash.over_short'), 'suspense');
                    $signed = (float) $t['amount'];
                    $isLoan = ($t['account_type'] ?? '') === 'loan';
                    // positive adjustment raises a member's funds (credit) or, for a negative loan reversal, raises the loan (debit)
                    $raisesMemberFunds = !$isLoan && $signed > 0;
                    $raisesLoan = $isLoan && $signed < 0;
                    if ($raisesMemberFunds) { return [[$dr($susp, $amount), $cr($mem, $amount)], null]; }
                    if ($raisesLoan) { return [[$dr($mem, $amount), $cr($susp, $amount)], null]; }
                    if ($isLoan) { return [[$dr($susp, $amount), $cr($mem, $amount)], null]; }
                    return [[$dr($mem, $amount), $cr($susp, $amount)], null];

                default:
                    return [null, "transaction type '{$t['type']}' has no posting rule"];
            }
        } catch (RuntimeException $e) {
            return [null, $e->getMessage()];
        }
    }

    /** Journal lines for a cash movement that is not tied to a member transaction. */
    private function linesForMovement(array $mv): array
    {
        $amount = round(abs((float) $mv['amount']), 2);
        if ($amount == 0.0) {
            return [[], null];
        }
        $from = $this->locationAccount($mv['from_location_id'] ?? null);
        $to = $this->locationAccount($mv['to_location_id'] ?? null);
        $susp = $this->rule('cash.over_short');
        switch ($mv['type']) {
            case 'vault_to_drawer':
            case 'drawer_to_vault':
            case 'bank_transfer_in':
            case 'bank_transfer_out':
                // cash moving between our own locations; a missing side is cash in transit / suspense
                $from = $from ?? $susp; $to = $to ?? $susp;
                break;
            case 'adjustment':
                $from = $from ?? $susp; $to = $to ?? $susp;
                break;
            default:
                return [[], null];   // deposits, withdrawals, loan disbursements are posted from their transactions
        }
        if (!$from || !$to) {
            return [null, 'no ledger account mapped for a cash location or suspense'];
        }
        if ($from === $to) {
            return [[], null];
        }
        return [[
            ['account_id' => $to, 'debit' => $amount, 'credit' => 0, 'memo' => null],
            ['account_id' => $from, 'debit' => 0, 'credit' => $amount, 'memo' => null],
        ], null];
    }

    /**
     * Post every completed transaction and cash movement dated after go-live
     * that has no journal yet. Safe to call as often as you like.
     */
    public function syncAuto(int $limit = 3000): array
    {
        $go = $this->goLiveDate();
        $res = ['posted' => 0, 'skipped' => [], 'live' => $go !== null];
        if ($go === null) {
            return $res;
        }
        $t = $this->tenant();
        $this->ruleCache = null;

        $rows = $this->db->fetchAll(
            "SELECT tx.*, a.account_type, p.gl_account_id AS product_gl_account_id
             FROM transactions tx
             LEFT JOIN accounts a ON a.id = tx.account_id
             LEFT JOIN account_products p ON p.id = a.account_product_id
             LEFT JOIN gl_journal_entries je ON je.tenant_id = tx.tenant_id AND je.source_type = 'transaction' AND je.source_id = tx.id
             WHERE tx.tenant_id = ? AND tx.status = 'completed' AND DATE(tx.created_at) > ? AND je.id IS NULL
               AND (tx.metadata IS NULL OR JSON_EXTRACT(tx.metadata, '$.no_gl') IS NULL)   -- imported history never posts
             ORDER BY tx.created_at ASC, tx.id ASC LIMIT {$limit}",
            [$t, $go],
        );
        foreach ($rows as $tx) {
            [$lines, $reason] = $this->linesForTransaction($tx);
            if ($lines === null) {
                $res['skipped'][] = ['kind' => 'transaction', 'id' => $tx['id'], 'reference' => $tx['reference_number'], 'type' => $tx['type'],
                                     'date' => substr((string) $tx['created_at'], 0, 10), 'amount' => (float) $tx['amount'], 'reason' => $reason];
                continue;
            }
            if (!$lines) {
                continue;
            }
            try {
                $this->db->transaction(fn() => $this->createEntry([
                    'entry_date' => substr((string) $tx['created_at'], 0, 10),
                    'description' => mb_substr(trim(($tx['description'] ?: ucwords(str_replace('_', ' ', $tx['type']))) . ' [' . $tx['reference_number'] . ']'), 0, 240),
                    'source' => 'auto', 'source_type' => 'transaction', 'source_id' => $tx['id'],
                    'created_by' => $tx['processed_by'] ?? null, 'bump_if_locked' => true,
                    'metadata' => ['transaction_type' => $tx['type']],
                ], $lines));
                $res['posted']++;
            } catch (\Throwable $e) {
                $res['skipped'][] = ['kind' => 'transaction', 'id' => $tx['id'], 'reference' => $tx['reference_number'], 'type' => $tx['type'],
                                     'date' => substr((string) $tx['created_at'], 0, 10), 'amount' => (float) $tx['amount'], 'reason' => $e->getMessage()];
            }
        }

        try {
            $moves = $this->db->fetchAll(
                "SELECT cm.* FROM cash_movements cm
                 LEFT JOIN gl_journal_entries je ON je.tenant_id = cm.tenant_id AND je.source_type = 'cash_movement' AND je.source_id = cm.id
                 WHERE cm.tenant_id = ? AND cm.status = 'completed' AND DATE(cm.created_at) > ? AND je.id IS NULL
                   AND cm.type IN ('vault_to_drawer','drawer_to_vault','bank_transfer_in','bank_transfer_out','adjustment')
                 ORDER BY cm.created_at ASC LIMIT {$limit}",
                [$t, $go],
            );
        } catch (\Throwable) {
            $moves = [];
        }
        foreach ($moves as $mv) {
            [$lines, $reason] = $this->linesForMovement($mv);
            if ($lines === null) {
                $res['skipped'][] = ['kind' => 'cash_movement', 'id' => $mv['id'], 'reference' => $mv['reference_number'], 'type' => $mv['type'],
                                     'date' => substr((string) $mv['created_at'], 0, 10), 'amount' => (float) $mv['amount'], 'reason' => $reason];
                continue;
            }
            if (!$lines) {
                continue;
            }
            try {
                $this->db->transaction(fn() => $this->createEntry([
                    'entry_date' => substr((string) $mv['created_at'], 0, 10),
                    'description' => mb_substr(trim(($mv['description'] ?: ucwords(str_replace('_', ' ', $mv['type']))) . ' [' . $mv['reference_number'] . ']'), 0, 240),
                    'source' => 'auto', 'source_type' => 'cash_movement', 'source_id' => $mv['id'],
                    'created_by' => $mv['performed_by'] ?? null, 'bump_if_locked' => true,
                    'metadata' => ['movement_type' => $mv['type']],
                ], $lines));
                $res['posted']++;
            } catch (\Throwable $e) {
                $res['skipped'][] = ['kind' => 'cash_movement', 'id' => $mv['id'], 'reference' => $mv['reference_number'], 'type' => $mv['type'],
                                     'date' => substr((string) $mv['created_at'], 0, 10), 'amount' => (float) $mv['amount'], 'reason' => $e->getMessage()];
            }
        }
        return $res;
    }

    /** Bring the ledger up to date before reading it: auto-post and run due recurring journals. */
    public function ensureCurrent(): array
    {
        if ($this->goLiveDate() === null) {
            return ['posted' => 0, 'skipped' => [], 'live' => false, 'recurring' => 0];
        }
        $res = $this->syncAuto();
        try {
            $res['recurring'] = $this->runRecurring(date('Y-m-d'))['created'];
        } catch (\Throwable) {
            $res['recurring'] = 0;
        }
        return $res;
    }

    // ------------------------------------------------------------------
    // Recurring journals
    // ------------------------------------------------------------------

    public function listRecurring(): array
    {
        $rows = $this->db->fetchAll('SELECT * FROM gl_recurring_journals WHERE tenant_id = ? ORDER BY is_active DESC, next_run_date', [$this->tenant()]);
        foreach ($rows as &$r) {
            $r['lines'] = json_decode((string) $r['lines'], true) ?: [];
            $r['is_active'] = (int) $r['is_active'];
        }
        return $rows;
    }

    private function validateTemplateLines(array $lines): array
    {
        $td = 0.0; $tc = 0.0; $out = [];
        foreach ($lines as $l) {
            $d = round((float) ($l['debit'] ?? 0), 2); $c = round((float) ($l['credit'] ?? 0), 2);
            if ($d == 0.0 && $c == 0.0) { continue; }
            if (!$this->getAccount((string) ($l['account_id'] ?? ''))) {
                throw new RuntimeException('A line refers to an unknown ledger account.', 422);
            }
            $out[] = ['account_id' => $l['account_id'], 'debit' => $d, 'credit' => $c, 'memo' => $l['memo'] ?? null];
            $td += $d; $tc += $c;
        }
        if (count($out) < 2 || abs($td - $tc) >= 0.005) {
            throw new RuntimeException('Recurring journal lines must balance and have at least two lines.', 422);
        }
        return $out;
    }

    public function saveRecurring(?string $id, array $d, string $userId): array
    {
        $name = trim((string) ($d['name'] ?? ''));
        if ($name === '') {
            throw new RuntimeException('A name is required.', 422);
        }
        $freq = in_array($d['frequency'] ?? '', ['monthly', 'quarterly', 'annually'], true) ? $d['frequency'] : 'monthly';
        $next = substr((string) ($d['next_run_date'] ?? ''), 0, 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $next)) {
            throw new RuntimeException('A next run date is required.', 422);
        }
        $lines = $this->validateTemplateLines((array) ($d['lines'] ?? []));
        $end = !empty($d['end_date']) ? substr((string) $d['end_date'], 0, 10) : null;
        $active = array_key_exists('is_active', $d) ? (!empty($d['is_active']) ? 1 : 0) : 1;
        if ($id) {
            $this->db->query(
                'UPDATE gl_recurring_journals SET name = ?, description = ?, frequency = ?, next_run_date = ?, end_date = ?, `lines` = ?, is_active = ? WHERE id = ? AND tenant_id = ?',
                [$name, $d['description'] ?? null, $freq, $next, $end, json_encode($lines), $active, $id, $this->tenant()],
            );
        } else {
            $id = $this->uuid();
            $this->db->query(
                'INSERT INTO gl_recurring_journals (id, tenant_id, name, description, frequency, next_run_date, end_date, `lines`, is_active, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$id, $this->tenant(), $name, $d['description'] ?? null, $freq, $next, $end, json_encode($lines), $active, $userId],
            );
        }
        return ['id' => $id];
    }

    public function deleteRecurring(string $id): void
    {
        $this->db->query('DELETE FROM gl_recurring_journals WHERE id = ? AND tenant_id = ?', [$id, $this->tenant()]);
    }

    public function runRecurring(string $asOf): array
    {
        $created = 0;
        $go = $this->goLiveDate();
        foreach ($this->listRecurring() as $r) {
            if (!$r['is_active']) { continue; }
            $next = $r['next_run_date']; $guard = 0;
            while ($next <= $asOf && ($r['end_date'] === null || $next <= $r['end_date']) && $guard++ < 36) {
                if ($go === null || $next > $go) {
                    $this->db->transaction(fn() => $this->createEntry([
                        'entry_date' => $next, 'description' => $r['name'] . ($r['description'] ? ' - ' . $r['description'] : ''),
                        'source' => 'recurring', 'created_by' => $r['created_by'], 'bump_if_locked' => true,
                        'metadata' => ['recurring_id' => $r['id'], 'scheduled_for' => $next],
                    ], $r['lines']));
                    $created++;
                }
                $step = ['monthly' => '+1 month', 'quarterly' => '+3 months', 'annually' => '+1 year'][$r['frequency']];
                $last = $next;
                $next = date('Y-m-d', strtotime($next . ' ' . $step));
                $this->db->query('UPDATE gl_recurring_journals SET next_run_date = ?, last_run_date = ? WHERE id = ?', [$next, $last, $r['id']]);
            }
        }
        return ['created' => $created];
    }

    // ------------------------------------------------------------------
    // Periods
    // ------------------------------------------------------------------

    public function closeThrough(string $date): array
    {
        $date = substr($date, 0, 10);
        $go = $this->goLiveDate();
        if ($go === null) {
            throw new RuntimeException('Enter opening balances before closing a period.', 422);
        }
        $pending = (int) $this->db->fetchColumn("SELECT COUNT(*) FROM gl_journal_entries WHERE tenant_id = ? AND status = 'pending' AND entry_date <= ?", [$this->tenant(), $date]);
        if ($pending > 0) {
            throw new RuntimeException("{$pending} journal(s) dated on or before {$date} are still awaiting approval.", 422);
        }
        $this->setSetting('locked_through', $date);
        return ['locked_through' => $date];
    }

    public function reopen(?string $date): array
    {
        $this->setSetting('locked_through', $date ? substr($date, 0, 10) : null);
        if (!$date) {
            $this->db->query("DELETE FROM gl_settings WHERE tenant_id = ? AND setting_key = 'locked_through'", [$this->tenant()]);
        }
        return ['locked_through' => $this->lockedThrough()];
    }

    /** Year-end: move every income and expense balance through $date into retained earnings. */
    public function yearEndClose(string $date, string $userId): array
    {
        $date = substr($date, 0, 10);
        $re = $this->requireRule('equity.retained_earnings');
        $already = $this->db->fetchOne("SELECT entry_number FROM gl_journal_entries WHERE tenant_id = ? AND source = 'closing' AND entry_date = ? AND status = 'posted' AND reversed_by_entry IS NULL", [$this->tenant(), $date]);
        if ($already) {
            throw new RuntimeException("A year-end closing entry already exists for {$date} ({$already['entry_number']}). Reverse it first to re-run.", 422);
        }
        $lines = []; $net = 0.0;
        foreach ($this->listAccounts($date) as $a) {
            if (!in_array($a['type'], ['income', 'expense'], true)) { continue; }
            $nd = (float) $a['net_debit'];
            if (abs($nd) < 0.005) { continue; }
            // zero the account: a debit balance is credited, a credit balance debited
            $lines[] = ['account_id' => $a['id'], 'debit' => $nd < 0 ? -$nd : 0, 'credit' => $nd > 0 ? $nd : 0, 'memo' => 'Year-end close'];
            $net += -$nd;   // credit balances (income) are positive surplus
        }
        if (!$lines) {
            throw new RuntimeException('There are no income or expense balances to close.', 422);
        }
        $net = round($net, 2);
        $lines[] = ['account_id' => $re, 'debit' => $net < 0 ? -$net : 0, 'credit' => $net > 0 ? $net : 0, 'memo' => 'Surplus for the year'];
        $entry = $this->db->transaction(fn() => $this->createEntry([
            'entry_date' => $date, 'description' => 'Year-end close at ' . $date, 'source' => 'closing',
            'created_by' => $userId, 'approved_by' => $userId,
        ], $lines));
        return ['entry' => $entry, 'surplus' => $net];
    }

    // ------------------------------------------------------------------
    // Reports
    // ------------------------------------------------------------------

    /** Per-account movement between two dates (inclusive), optionally excluding closing entries. */
    private function movements(?string $from, string $to, bool $excludeClosing = false): array
    {
        $where = "l.tenant_id = ? AND e.status = 'posted' AND e.entry_date <= ?"; $p = [$this->tenant(), $to];
        if ($from !== null) { $where .= ' AND e.entry_date >= ?'; $p[] = $from; }
        if ($excludeClosing) { $where .= " AND e.source <> 'closing'"; }
        $out = [];
        foreach ($this->db->fetchAll("SELECT l.account_id, SUM(l.debit) AS d, SUM(l.credit) AS c FROM gl_journal_lines l JOIN gl_journal_entries e ON e.id = l.entry_id WHERE {$where} GROUP BY l.account_id", $p) as $r) {
            $out[$r['account_id']] = round((float) $r['d'] - (float) $r['c'], 2);
        }
        return $out;
    }

    public function trialBalance(string $asOf): array
    {
        $rows = []; $td = 0.0; $tc = 0.0;
        foreach ($this->listAccounts($asOf) as $a) {
            $nd = (float) $a['net_debit'];
            if (abs($nd) < 0.005 && !(int) $a['is_active']) { continue; }
            $debit = $nd > 0 ? $nd : 0.0; $credit = $nd < 0 ? -$nd : 0.0;
            $td += $debit; $tc += $credit;
            $rows[] = ['id' => $a['id'], 'code' => $a['code'], 'name' => $a['name'], 'type' => $a['type'], 'regulatory_code' => $a['regulatory_code'], 'debit' => $debit, 'credit' => $credit];
        }
        return ['as_of' => $asOf, 'rows' => $rows, 'total_debit' => round($td, 2), 'total_credit' => round($tc, 2), 'balanced' => abs($td - $tc) < 0.005];
    }

    public function accountLedger(string $accountId, string $from, string $to): array
    {
        $acct = $this->getAccount($accountId);
        if (!$acct) {
            throw new RuntimeException('Account not found.', 404);
        }
        $sign = in_array($acct['type'], ['asset', 'expense'], true) ? 1 : -1;
        $before = $this->db->fetchOne(
            "SELECT COALESCE(SUM(l.debit), 0) AS d, COALESCE(SUM(l.credit), 0) AS c FROM gl_journal_lines l JOIN gl_journal_entries e ON e.id = l.entry_id
             WHERE l.account_id = ? AND e.status = 'posted' AND e.entry_date < ?",
            [$accountId, $from],
        );
        $opening = round(((float) $before['d'] - (float) $before['c']) * $sign, 2);
        $lines = $this->db->fetchAll(
            "SELECT e.id AS entry_id, e.entry_number, e.entry_date, e.description, e.source, l.debit, l.credit, l.memo
             FROM gl_journal_lines l JOIN gl_journal_entries e ON e.id = l.entry_id
             WHERE l.account_id = ? AND e.status = 'posted' AND e.entry_date BETWEEN ? AND ?
             ORDER BY e.entry_date, e.entry_number, l.line_no",
            [$accountId, $from, $to],
        );
        $bal = $opening; $td = 0.0; $tc = 0.0;
        foreach ($lines as &$l) {
            $l['debit'] = (float) $l['debit']; $l['credit'] = (float) $l['credit'];
            $bal = round($bal + ($l['debit'] - $l['credit']) * $sign, 2);
            $l['balance'] = $bal; $td += $l['debit']; $tc += $l['credit'];
        }
        unset($l);
        return ['account' => $acct, 'from' => $from, 'to' => $to, 'opening_balance' => $opening, 'lines' => $lines,
                'total_debit' => round($td, 2), 'total_credit' => round($tc, 2), 'closing_balance' => $bal];
    }

    public function incomeStatement(string $from, string $to): array
    {
        $mv = $this->movements($from, $to, true);
        $income = []; $expenses = []; $ti = 0.0; $te = 0.0;
        foreach ($this->listAccounts() as $a) {
            $nd = $mv[$a['id']] ?? 0.0;
            if ($a['type'] === 'income') {
                $amt = -$nd;
                if (abs($amt) >= 0.005) { $income[] = ['code' => $a['code'], 'name' => $a['name'], 'amount' => $amt]; $ti += $amt; }
            } elseif ($a['type'] === 'expense') {
                if (abs($nd) >= 0.005) { $expenses[] = ['code' => $a['code'], 'name' => $a['name'], 'amount' => $nd]; $te += $nd; }
            }
        }
        return ['from' => $from, 'to' => $to, 'income' => $income, 'expenses' => $expenses,
                'total_income' => round($ti, 2), 'total_expenses' => round($te, 2), 'net_surplus' => round($ti - $te, 2)];
    }

    public function balanceSheet(string $asOf): array
    {
        $sec = ['asset' => [], 'liability' => [], 'equity' => []];
        $tot = ['asset' => 0.0, 'liability' => 0.0, 'equity' => 0.0];
        $surplus = 0.0;
        foreach ($this->listAccounts($asOf) as $a) {
            $bal = (float) $a['balance'];
            if (in_array($a['type'], ['income', 'expense'], true)) {
                $surplus += $a['type'] === 'income' ? $bal : -$bal;
                continue;
            }
            if (abs($bal) < 0.005) { continue; }
            $sec[$a['type']][] = ['code' => $a['code'], 'name' => $a['name'], 'balance' => $bal, 'is_contra' => (int) $a['is_contra']];
            $tot[$a['type']] += $bal;
        }
        $surplus = round($surplus, 2);
        if (abs($surplus) >= 0.005) {
            $sec['equity'][] = ['code' => '', 'name' => 'Surplus for the period (not yet closed)', 'balance' => $surplus, 'is_contra' => 0, 'computed' => true];
            $tot['equity'] += $surplus;
        }
        $ta = round($tot['asset'], 2); $tl = round($tot['liability'], 2); $te = round($tot['equity'], 2);
        return ['as_of' => $asOf, 'assets' => $sec['asset'], 'liabilities' => $sec['liability'], 'equity' => $sec['equity'],
                'total_assets' => $ta, 'total_liabilities' => $tl, 'total_equity' => $te,
                'difference' => round($ta - $tl - $te, 2), 'balanced' => abs($ta - $tl - $te) < 0.005];
    }

    /** Totals by regulatory return line: balances as at the date; income and expenses for the fiscal year to date. */
    public function regulatoryReturn(string $asOf): array
    {
        $fy = $this->fiscalYearStart($asOf);
        $ytd = $this->movements($fy, $asOf, true);
        $lines = []; $unmapped = [];
        foreach ($this->listAccounts($asOf) as $a) {
            $isPl = in_array($a['type'], ['income', 'expense'], true);
            $nd = $isPl ? ($ytd[$a['id']] ?? 0.0) : (float) $a['net_debit'];
            if (abs($nd) < 0.005) { continue; }
            $amount = in_array($a['type'], ['asset', 'expense'], true) ? $nd : -$nd;
            $code = $a['regulatory_code'];
            if ($code === null || $code === '') {
                $unmapped[] = ['code' => $a['code'], 'name' => $a['name'], 'type' => $a['type'], 'amount' => $amount];
                continue;
            }
            if (!isset($lines[$code])) { $lines[$code] = ['regulatory_code' => $code, 'amount' => 0.0, 'accounts' => []]; }
            $lines[$code]['amount'] = round($lines[$code]['amount'] + $amount, 2);
            $lines[$code]['accounts'][] = ['code' => $a['code'], 'name' => $a['name'], 'type' => $a['type'], 'amount' => $amount];
        }
        uksort($lines, 'strnatcmp');
        return ['as_of' => $asOf, 'fiscal_year_start' => $fy, 'lines' => array_values($lines), 'unmapped' => $unmapped];
    }

    /** Compare each control account in the ledger with the detail it summarises. */
    public function reconciliation(): array
    {
        $t = $this->tenant();
        $accounts = [];
        foreach ($this->listAccounts() as $a) { $accounts[$a['id']] = $a; }
        $rows = [];
        $add = function (string $label, ?string $glId, float $sub, string $detail) use (&$rows, $accounts) {
            if (!$glId || !isset($accounts[$glId])) {
                $rows[] = ['label' => $label, 'account' => null, 'gl_balance' => null, 'subledger' => round($sub, 2), 'difference' => null, 'detail' => $detail, 'note' => 'No ledger account mapped'];
                return;
            }
            $a = $accounts[$glId];
            $gl = (float) $a['balance'];
            $rows[] = ['label' => $label, 'account' => $a['code'] . ' ' . $a['name'], 'gl_balance' => $gl, 'subledger' => round($sub, 2),
                       'difference' => round($gl - $sub, 2), 'detail' => $detail, 'note' => null];
        };

        // Member funds, grouped by the ledger account each member account posts to
        $byGl = []; $labels = [];
        $rowsAcct = $this->db->fetchAll(
            "SELECT a.account_type, p.gl_account_id AS product_gl_account_id, p.name AS product_name, COUNT(*) AS n, COALESCE(SUM(a.balance), 0) AS total
             FROM accounts a LEFT JOIN account_products p ON p.id = a.account_product_id
             WHERE a.tenant_id = ? AND a.account_type <> 'loan' AND a.status <> 'closed'
             GROUP BY a.account_type, p.gl_account_id, p.name",
            [$t],
        );
        foreach ($rowsAcct as $r) {
            $gl = $this->memberAccountGl($r) ?? ('unmapped:' . $r['account_type']);
            $byGl[$gl] = ($byGl[$gl] ?? 0.0) + (float) $r['total'];
            $labels[$gl][] = ucwords(str_replace('_', ' ', $r['account_type'])) . ' (' . $r['n'] . ')';
        }
        foreach ($byGl as $gl => $sum) {
            $add('Member accounts', str_starts_with($gl, 'unmapped:') ? null : $gl, $sum, implode(', ', array_unique($labels[$gl])));
        }

        // Loans
        $loans = $this->db->fetchOne("SELECT COUNT(*) AS n, COALESCE(SUM(outstanding_balance), 0) AS total FROM loans WHERE tenant_id = ? AND status IN ('active','delinquent','default')", [$t]);
        $add('Loans to members', $this->rule('loan.principal'), (float) $loans['total'], $loans['n'] . ' active loan(s)');

        // Cash locations
        try {
            $locs = $this->db->fetchAll("SELECT id, type, name, balance, gl_account_id FROM fund_locations WHERE tenant_id = ? AND status = 'active'", [$t]);
        } catch (\Throwable) {
            $locs = [];
        }
        $cash = []; $cashLabels = [];
        foreach ($locs as $l) {
            $gl = $this->locationAccount($l['id']) ?? 'unmapped:cash';
            $cash[$gl] = ($cash[$gl] ?? 0.0) + (float) $l['balance'];
            $cashLabels[$gl][] = $l['name'];
        }
        foreach ($cash as $gl => $sum) {
            $add('Cash', str_starts_with($gl, 'unmapped:') ? null : $gl, $sum, implode(', ', $cashLabels[$gl]));
        }

        // Clearing and suspense should be nil
        foreach (['clearing.internal' => 'Internal clearing (should be nil)', 'cash.over_short' => 'Suspense (should be nil)'] as $k => $label) {
            if ($this->rule($k)) { $add($label, $this->rule($k), 0.0, ''); }
        }
        return ['rows' => $rows, 'go_live_date' => $this->goLiveDate()];
    }

    /** Balance of one account on its natural side as at a date (posted entries only). */
    public function accountBalance(string $accountId, ?string $asOf = null): float
    {
        $a = $this->getAccount($accountId);
        if (!$a) { return 0.0; }
        $r = $this->db->fetchOne(
            "SELECT COALESCE(SUM(l.debit), 0) AS d, COALESCE(SUM(l.credit), 0) AS c FROM gl_journal_lines l JOIN gl_journal_entries e ON e.id = l.entry_id
             WHERE l.account_id = ? AND e.status = 'posted' AND e.entry_date <= ?",
            [$accountId, $asOf ?? '9999-12-31'],
        );
        $nd = (float) $r['d'] - (float) $r['c'];
        return round(in_array($a['type'], ['asset', 'expense'], true) ? $nd : -$nd, 2);
    }
}
