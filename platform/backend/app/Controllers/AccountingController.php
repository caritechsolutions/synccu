<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Services\AssetsService;
use App\Services\GlService;

/**
 * Accounting REST controller: general ledger, journals, periods, reports,
 * and the registers that post to it (investments, fixed assets, payables,
 * provisioning).
 */
final class AccountingController
{
    private GlService $gl;
    private AssetsService $assets;
    private Database $db;

    public function __construct()
    {
        $this->gl = new GlService();
        $this->assets = new AssetsService();
        $this->db = Database::getInstance();
    }

    /** Run an action and turn domain errors into JSON errors. */
    private function run(callable $fn, string $message = 'OK'): Response
    {
        try {
            return Response::ok($fn(), $message);
        } catch (\RuntimeException $e) {
            $code = (int) $e->getCode();
            return Response::error($e->getMessage(), $code >= 400 && $code < 600 ? $code : 400);
        }
    }

    private function uid(Request $r): string
    {
        return (string) $r->getAttribute('user_id');
    }

    private function today(Request $r, string $key = 'as_of'): string
    {
        $v = (string) ($r->query($key) ?: $r->input($key, ''));
        return preg_match('/^\d{4}-\d{2}-\d{2}/', $v) ? substr($v, 0, 10) : date('Y-m-d');
    }

    // ---------------- Status / setup ----------------

    public function status(Request $r): Response
    {
        return $this->run(function () {
            $sync = $this->gl->ensureCurrent();
            return array_merge($this->gl->status(), ['sync' => ['posted' => $sync['posted'], 'skipped' => count($sync['skipped'])]]);
        });
    }

    public function loadTemplate(Request $r): Response
    {
        return $this->run(fn() => $this->gl->loadTemplate(), 'Standard chart of accounts loaded');
    }

    public function settings(Request $r): Response
    {
        return $this->run(function () use ($r) {
            if ($r->method() === 'PUT') {
                if ($r->has('fiscal_year_start_month')) {
                    $this->gl->setSetting('fiscal_year_start_month', (string) max(1, min(12, (int) $r->input('fiscal_year_start_month'))));
                }
                if ($r->has('require_approval')) {
                    $this->gl->setSetting('require_approval', $r->input('require_approval') ? '1' : '0');
                }
            }
            return $this->gl->status();
        });
    }

    // ---------------- Chart of accounts ----------------

    public function accounts(Request $r): Response
    {
        return $this->run(fn() => ['accounts' => $this->gl->listAccounts($r->query('as_of') ?: null)]);
    }

    public function createAccount(Request $r): Response
    {
        return $this->run(fn() => $this->gl->createAccount($r->all()), 'Account created');
    }

    public function updateAccount(Request $r): Response
    {
        return $this->run(fn() => $this->gl->updateAccount((string) $r->param('id'), $r->all()), 'Account updated');
    }

    public function deleteAccount(Request $r): Response
    {
        return $this->run(function () use ($r) { $this->gl->deleteAccount((string) $r->param('id')); return ['deleted' => true]; }, 'Account deleted');
    }

    // ---------------- Posting map ----------------

    public function rules(Request $r): Response
    {
        return $this->run(function () use ($r) {
            if ($r->method() === 'PUT') {
                foreach ((array) $r->input('rules', []) as $key => $accountId) {
                    if (isset(GlService::RULES[$key]) || str_starts_with((string) $key, 'expense.')) {
                        $this->gl->setRule((string) $key, $accountId ? (string) $accountId : null);
                    }
                }
                foreach ((array) $r->input('products', []) as $productId => $accountId) {
                    $this->db->query('UPDATE account_products SET gl_account_id = ? WHERE id = ? AND tenant_id = ?', [$accountId ?: null, $productId, $this->db->getTenantId()]);
                }
                foreach ((array) $r->input('locations', []) as $locId => $accountId) {
                    $this->db->query('UPDATE fund_locations SET gl_account_id = ? WHERE id = ? AND tenant_id = ?', [$accountId ?: null, $locId, $this->db->getTenantId()]);
                }
            }
            $defs = [];
            foreach (GlService::RULES as $k => [$label, $group]) {
                $defs[] = ['key' => $k, 'label' => $label, 'group' => $group];
            }
            foreach (['rent', 'payroll', 'utilities', 'insurance', 'office_supplies', 'technology', 'marketing', 'professional_services',
                      'maintenance', 'travel', 'training', 'regulatory', 'other'] as $cat) {
                $defs[] = ['key' => 'expense.' . $cat, 'label' => 'Expense: ' . ucwords(str_replace('_', ' ', $cat)) . ' (optional)', 'group' => 'Expense categories'];
            }
            $products = $this->db->fetchAll('SELECT id, name, code, category, gl_account_id FROM account_products WHERE tenant_id = ? ORDER BY category, name', [$this->db->getTenantId()]);
            try {
                $locations = $this->db->fetchAll("SELECT id, name, type, gl_account_id FROM fund_locations WHERE tenant_id = ? AND status = 'active' ORDER BY type, name", [$this->db->getTenantId()]);
            } catch (\Throwable) {
                $locations = [];
            }
            return ['definitions' => $defs, 'rules' => (object) $this->gl->getRules(), 'products' => $products, 'locations' => $locations];
        });
    }

    // ---------------- Opening balances ----------------

    public function opening(Request $r): Response
    {
        return $this->run(function () use ($r) {
            if ($r->method() === 'PUT') {
                $date = (string) $r->input('date', '');
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                    throw new \RuntimeException('Choose the go-live date for the opening balances.', 422);
                }
                $this->gl->saveOpening($date, (array) $r->input('lines', []), $this->uid($r));
                $this->gl->ensureCurrent();
            }
            return $this->gl->getOpening();
        });
    }

    public function sync(Request $r): Response
    {
        return $this->run(fn() => $this->gl->ensureCurrent(), 'Ledger is up to date');
    }

    // ---------------- Journals ----------------

    public function journals(Request $r): Response
    {
        return $this->run(function () use ($r) {
            $this->gl->ensureCurrent();
            return $this->gl->listEntries([
                'status' => $r->query('status'), 'source' => $r->query('source'), 'from' => $r->query('from'),
                'to' => $r->query('to'), 'search' => $r->query('search'),
            ], max(1, (int) $r->query('page', '1')), min(100, max(1, (int) $r->query('per_page', '25'))));
        });
    }

    public function journal(Request $r): Response
    {
        return $this->run(function () use ($r) {
            $e = $this->gl->getEntry((string) $r->param('id'));
            if (!$e) { throw new \RuntimeException('Journal not found.', 404); }
            return $e;
        });
    }

    public function createJournal(Request $r): Response
    {
        return $this->run(fn() => $this->gl->createManual([
            'entry_date' => (string) $r->input('entry_date', date('Y-m-d')),
            'description' => (string) $r->input('description', ''),
            'metadata' => ['reference' => $r->input('reference')],
        ], (array) $r->input('lines', []), $this->uid($r)), 'Journal saved');
    }

    public function approveJournal(Request $r): Response
    {
        return $this->run(fn() => $this->gl->approve((string) $r->param('id'), $this->uid($r)), 'Journal approved and posted');
    }

    public function rejectJournal(Request $r): Response
    {
        return $this->run(fn() => $this->gl->reject((string) $r->param('id'), $this->uid($r), (string) $r->input('reason', '')), 'Journal rejected');
    }

    public function reverseJournal(Request $r): Response
    {
        return $this->run(fn() => $this->gl->reverse((string) $r->param('id'), $this->uid($r), $r->input('date') ?: null), 'Journal reversed');
    }

    // ---------------- Recurring ----------------

    public function recurring(Request $r): Response
    {
        return $this->run(fn() => ['items' => $this->gl->listRecurring()]);
    }

    public function saveRecurring(Request $r): Response
    {
        return $this->run(fn() => $this->gl->saveRecurring($r->param('id') ?: null, $r->all(), $this->uid($r)), 'Recurring journal saved');
    }

    public function deleteRecurring(Request $r): Response
    {
        return $this->run(function () use ($r) { $this->gl->deleteRecurring((string) $r->param('id')); return ['deleted' => true]; });
    }

    public function runRecurring(Request $r): Response
    {
        return $this->run(fn() => $this->gl->runRecurring($this->today($r)), 'Recurring journals run');
    }

    // ---------------- Periods ----------------

    public function closePeriod(Request $r): Response
    {
        return $this->run(function () use ($r) { $this->gl->ensureCurrent(); return $this->gl->closeThrough((string) $r->input('date', '')); }, 'Period closed');
    }

    public function reopenPeriod(Request $r): Response
    {
        if (!in_array($r->getAttribute('role'), ['admin', 'super_admin'], true)) {
            return Response::error('Only an administrator can reopen a closed period.', 403);
        }
        return $this->run(fn() => $this->gl->reopen($r->input('date') ?: null), 'Period reopened');
    }

    public function yearEnd(Request $r): Response
    {
        return $this->run(function () use ($r) { $this->gl->ensureCurrent(); return $this->gl->yearEndClose((string) $r->input('date', ''), $this->uid($r)); }, 'Year-end close posted');
    }

    /** Appropriation of surplus to a reserve: Dr retained earnings, Cr reserve (goes through approval). */
    public function appropriate(Request $r): Response
    {
        return $this->run(function () use ($r) {
            $re = $this->gl->requireRule('equity.retained_earnings');
            $to = (string) $r->input('to_account_id', '');
            $amount = round((float) $r->input('amount', 0), 2);
            if ($amount <= 0) { throw new \RuntimeException('Enter the amount to appropriate.', 422); }
            return $this->gl->createManual([
                'entry_date' => (string) $r->input('date', date('Y-m-d')),
                'description' => (string) ($r->input('description') ?: 'Appropriation of surplus'),
            ], [
                ['account_id' => $re, 'debit' => $amount, 'credit' => 0],
                ['account_id' => $to, 'debit' => 0, 'credit' => $amount],
            ], $this->uid($r));
        }, 'Appropriation journal saved');
    }

    // ---------------- Reports ----------------

    public function trialBalance(Request $r): Response
    {
        return $this->run(function () use ($r) { $this->gl->ensureCurrent(); return $this->gl->trialBalance($this->today($r)); });
    }

    public function ledger(Request $r): Response
    {
        return $this->run(function () use ($r) {
            $this->gl->ensureCurrent();
            return $this->gl->accountLedger((string) $r->query('account_id', ''), $this->today($r, 'from'), $this->today($r, 'to'));
        });
    }

    public function incomeStatement(Request $r): Response
    {
        return $this->run(function () use ($r) { $this->gl->ensureCurrent(); return $this->gl->incomeStatement($this->today($r, 'from'), $this->today($r, 'to')); });
    }

    public function balanceSheet(Request $r): Response
    {
        return $this->run(function () use ($r) { $this->gl->ensureCurrent(); return $this->gl->balanceSheet($this->today($r)); });
    }

    public function regulatory(Request $r): Response
    {
        return $this->run(function () use ($r) { $this->gl->ensureCurrent(); return $this->gl->regulatoryReturn($this->today($r)); });
    }

    public function reconciliation(Request $r): Response
    {
        return $this->run(function () {
            $sync = $this->gl->ensureCurrent();
            return array_merge($this->gl->reconciliation(), ['unposted' => $sync['skipped']]);
        });
    }

    public function export(Request $r): Response
    {
        try {
            $this->gl->ensureCurrent();
            $type = (string) $r->query('type', 'trial-balance');
            // Stored text is HTML-escaped; decode it for the spreadsheet. A leading = + - @ is neutralised so a cell can never run as a formula.
            $q = function ($v) {
                $t = html_entity_decode((string) ($v ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if ($t !== '' && strpbrk($t[0], '=+-@') !== false && !is_numeric($t)) { $t = "'" . $t; }
                return '"' . str_replace('"', '""', $t) . '"';
            };
            $n = fn($v) => number_format((float) $v, 2, '.', '');
            switch ($type) {
                case 'trial-balance':
                    $d = $this->gl->trialBalance($this->today($r));
                    $csv = "Code,Account,Type,Return item,Debit,Credit\n";
                    foreach ($d['rows'] as $x) { $csv .= implode(',', [$q($x['code']), $q($x['name']), $x['type'], $q($x['regulatory_code']), $n($x['debit']), $n($x['credit'])]) . "\n"; }
                    $csv .= ",Totals,,," . $n($d['total_debit']) . ',' . $n($d['total_credit']) . "\n";
                    break;
                case 'ledger':
                    $d = $this->gl->accountLedger((string) $r->query('account_id', ''), $this->today($r, 'from'), $this->today($r, 'to'));
                    $csv = "Date,Journal,Description,Debit,Credit,Balance\n,," . $q('Opening balance') . ',,,' . $n($d['opening_balance']) . "\n";
                    foreach ($d['lines'] as $x) { $csv .= implode(',', [$x['entry_date'], $x['entry_number'], $q($x['description']), $n($x['debit']), $n($x['credit']), $n($x['balance'])]) . "\n"; }
                    break;
                case 'regulatory':
                    $d = $this->gl->regulatoryReturn($this->today($r));
                    $csv = "Return item,Amount,Accounts\n";
                    foreach ($d['lines'] as $x) { $csv .= implode(',', [$q($x['regulatory_code']), $n($x['amount']), $q(implode('; ', array_map(fn($a) => $a['code'] . ' ' . $a['name'], $x['accounts'])))]) . "\n"; }
                    foreach ($d['unmapped'] as $x) { $csv .= implode(',', [$q('(no return item)'), $n($x['amount']), $q($x['code'] . ' ' . $x['name'])]) . "\n"; }
                    break;
                case 'income-statement':
                    $d = $this->gl->incomeStatement($this->today($r, 'from'), $this->today($r, 'to'));
                    $csv = "Section,Code,Account,Amount\n";
                    foreach ($d['income'] as $x) { $csv .= implode(',', ['Income', $q($x['code']), $q($x['name']), $n($x['amount'])]) . "\n"; }
                    foreach ($d['expenses'] as $x) { $csv .= implode(',', ['Expense', $q($x['code']), $q($x['name']), $n($x['amount'])]) . "\n"; }
                    $csv .= ",,Net surplus," . $n($d['net_surplus']) . "\n";
                    break;
                case 'balance-sheet':
                    $d = $this->gl->balanceSheet($this->today($r));
                    $csv = "Section,Code,Account,Balance\n";
                    foreach (['assets' => 'Asset', 'liabilities' => 'Liability', 'equity' => 'Equity'] as $k => $label) {
                        foreach ($d[$k] as $x) { $csv .= implode(',', [$label, $q($x['code']), $q($x['name']), $n($x['balance'])]) . "\n"; }
                    }
                    $csv .= ",,Total assets," . $n($d['total_assets']) . "\n,,Total liabilities and equity," . $n($d['total_liabilities'] + $d['total_equity']) . "\n";
                    break;
                default:
                    return Response::error('Unknown export type', 400);
            }
            return Response::raw($csv, 200, [
                'Content-Type' => 'text/csv; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="' . $type . '-' . date('Y-m-d') . '.csv"',
            ]);
        } catch (\RuntimeException $e) {
            return Response::error($e->getMessage(), 400);
        }
    }

    // ---------------- Investments ----------------

    public function investments(Request $r): Response { return $this->run(fn() => $this->assets->listInvestments()); }
    public function saveInvestment(Request $r): Response { return $this->run(fn() => $this->assets->saveInvestment($r->param('id') ?: null, $r->all(), $this->uid($r)), 'Investment saved'); }
    public function accrueInvestments(Request $r): Response { return $this->run(fn() => $this->assets->accrueInvestments((string) $r->input('through', date('Y-m-d')), $this->uid($r), (bool) $r->input('post', false))); }
    public function investmentIncome(Request $r): Response { return $this->run(fn() => $this->assets->receiveInvestmentIncome((string) $r->param('id'), (float) $r->input('amount', 0), (string) $r->input('date', date('Y-m-d')), (string) $r->input('location_id', ''), $this->uid($r)), 'Income recorded'); }
    public function revalueInvestment(Request $r): Response { return $this->run(fn() => $this->assets->revalueInvestment((string) $r->param('id'), (float) $r->input('fair_value', 0), (string) $r->input('date', date('Y-m-d')), $this->uid($r)), 'Fair value updated'); }
    public function disposeInvestment(Request $r): Response { return $this->run(fn() => $this->assets->disposeInvestment((string) $r->param('id'), (float) $r->input('proceeds', 0), (string) $r->input('date', date('Y-m-d')), (string) $r->input('location_id', ''), $this->uid($r)), 'Investment disposed'); }

    // ---------------- Fixed assets ----------------

    public function assetCategories(Request $r): Response { return $this->run(fn() => ['items' => $this->assets->listCategories()]); }
    public function saveAssetCategory(Request $r): Response { return $this->run(fn() => $this->assets->saveCategory($r->param('id') ?: null, $r->all()), 'Category saved'); }
    public function deleteAssetCategory(Request $r): Response { return $this->run(function () use ($r) { $this->assets->deleteCategory((string) $r->param('id')); return ['deleted' => true]; }); }
    public function fixedAssets(Request $r): Response { return $this->run(fn() => $this->assets->listAssets()); }
    public function saveFixedAsset(Request $r): Response { return $this->run(fn() => $this->assets->saveAsset($r->param('id') ?: null, $r->all(), $this->uid($r)), 'Asset saved'); }
    public function depreciate(Request $r): Response { return $this->run(fn() => $this->assets->depreciationRun((string) $r->input('through', date('Y-m-d')), $this->uid($r), (bool) $r->input('post', false))); }
    public function disposeFixedAsset(Request $r): Response { return $this->run(fn() => $this->assets->disposeAsset((string) $r->param('id'), (string) $r->input('date', date('Y-m-d')), (float) $r->input('proceeds', 0), $r->input('location_id') ?: null, $this->uid($r)), 'Asset disposed'); }

    // ---------------- Payables ----------------

    public function suppliers(Request $r): Response { return $this->run(fn() => ['items' => $this->assets->listSuppliers()]); }
    public function saveSupplier(Request $r): Response { return $this->run(fn() => $this->assets->saveSupplier($r->param('id') ?: null, $r->all()), 'Supplier saved'); }
    public function bills(Request $r): Response { return $this->run(fn() => $this->assets->listBills($r->query('status') ?: null)); }
    public function createBill(Request $r): Response { return $this->run(fn() => $this->assets->createBill($r->all(), $this->uid($r)), 'Bill recorded'); }
    public function payBill(Request $r): Response { return $this->run(fn() => $this->assets->payBill((string) $r->param('id'), (string) $r->input('date', date('Y-m-d')), (string) $r->input('location_id', ''), $this->uid($r)), 'Bill paid'); }
    public function voidBill(Request $r): Response { return $this->run(fn() => $this->assets->voidBill((string) $r->param('id'), $this->uid($r)), 'Bill voided'); }

    // ---------------- Provisioning / accruals ----------------

    public function provision(Request $r): Response
    {
        return $this->run(function () use ($r) {
            if ($r->method() === 'PUT') { $this->assets->saveProvisionRates((array) $r->input('rates', [])); }
            $this->gl->ensureCurrent();
            return array_merge($this->assets->provisionReview($this->today($r)), ['rates' => $this->assets->provisionRates()]);
        });
    }

    public function postProvision(Request $r): Response { return $this->run(fn() => $this->assets->postProvision($this->today($r), $this->uid($r)), 'Provision posted'); }
    public function loanInterestAccrual(Request $r): Response { return $this->run(fn() => $this->assets->accrueLoanInterest($this->today($r), $this->uid($r), (bool) $r->input('post', false))); }

    /** Fund locations for "paid from / received into" pickers. */
    public function locations(Request $r): Response
    {
        return $this->run(function () {
            try {
                return ['items' => $this->db->fetchAll("SELECT id, name, type, balance FROM fund_locations WHERE tenant_id = ? AND status = 'active' ORDER BY FIELD(type,'bank_account','vault','drawer'), name", [$this->db->getTenantId()])];
            } catch (\Throwable) {
                return ['items' => []];
            }
        });
    }
}
