#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Replace the member accounts, loans and transaction history with the export
 * taken from the legacy system:
 *
 *   Member Accounts - Current Balances.csv           (one line per account)
 *   Member Transactions - Savings and Loans.csv      (every member transaction)
 *
 * What it does, inside ONE database transaction:
 *   1. REMOVES for the tenant: all transactions, loans (and schedules), member
 *      accounts, and the ledger journals that were auto-posted from those
 *      transactions. KEEPS members, staff logins, settings, loan types, cash
 *      locations, the chart of accounts and opening balances.
 *   2. Matches members by member number and creates any that are missing
 *      (name only; a placeholder email; no usable password).
 *   3. Creates every account that still has a record in the legacy system:
 *      open savings/share accounts, outstanding loans and paid-off loans, with
 *      their full transaction history exactly as posted (the legacy principal
 *      and interest split is kept on every loan payment).
 *   4. Checks every running balance against the file to the cent, and every
 *      closing balance against the current-balances file.
 *
 * Accounts marked "Closed (no current record)" are not imported.
 *
 * The imported history is marked so it never posts to the general ledger and
 * is never recalculated by the loan payment replay. New activity after the
 * import date behaves normally.
 *
 * DRY RUN by default: it does all of the above and then rolls back, so the
 * report shows exactly what a real run would do. Nothing is written without
 * --commit. If any balance does not agree, --commit refuses to run.
 *
 * Usage:
 *   php import_legacy_csv.php --accounts=/root/legacy/balances.csv --transactions=/root/legacy/transactions.csv
 *   php import_legacy_csv.php --accounts=... --transactions=... --commit
 * Options:
 *   --names="05=Christmas Club,07=Junior Savers"   names for unnamed savings sub-accounts
 *   --tenant=UUID   --env=/path/.env   --email-domain=import.local
 *
 * These files hold members' names and balances. Keep them off GitHub.
 */

// ---------- Options ----------
$opts = ['accounts' => null, 'transactions' => null, 'names' => '', 'commit' => false,
         'tenant' => '00000000-0000-0000-0000-000000000001', 'env' => __DIR__ . '/../backend/.env', 'email-domain' => 'import.local'];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--commit') { $opts['commit'] = true; continue; }
    if (str_starts_with($arg, '--') && str_contains($arg, '=')) { [$k, $v] = explode('=', substr($arg, 2), 2); if (array_key_exists($k, $opts)) { $opts[$k] = trim($v); continue; } }
    fwrite(STDERR, "Unknown argument: {$arg}\n"); exit(1);
}
foreach (['accounts', 'transactions'] as $k) {
    if (empty($opts[$k]) || !is_readable($opts[$k])) { fwrite(STDERR, "--{$k}=/path/to/file.csv is required and must be readable\n"); exit(1); }
}

/** Savings sub-account suffix => [platform account type, name]. */
$SAVINGS = [
    // Confirmed by the credit union's accountant: only the unnumbered account and
    // sub-account 05 are shares (dividends). Every other sub-account is a deposit (interest).
    'S'  => ['regular_shares', 'Shares'],
    '00' => ['savings', 'Regular Deposits'],
    '01' => ['savings', 'Ordinary Deposits'],
    '02' => ['savings', 'Holding Account'],
    '03' => ['savings', 'Special Deposits'],
    '04' => ['savings', 'Y Deposits'],
    '05' => ['permanent_shares', 'Permanent Shares'],
    '06' => ['savings', 'Deposits 2'],
    '07' => ['savings', 'Special Deposit - Loan Recovery'],
];
foreach (array_filter(array_map('trim', explode(',', (string) $opts['names']))) as $pair) {
    if (!str_contains($pair, '=')) { fwrite(STDERR, "--names expects pairs like 05=Christmas Club\n"); exit(1); }
    [$sfx, $nm] = array_map('trim', explode('=', $pair, 2));
    $SAVINGS[$sfx] = [$SAVINGS[$sfx][0] ?? 'savings', $nm];
}
$TYPE_CODES = [
    'home improvement' => 'A', 'car purchase' => 'B', 'debt consolidation' => 'C', 'small business' => 'D',
    'car repairs' => 'E', 'travel' => 'F', 'home furnishing' => 'G', 'miscellaneous' => 'H', 'insurance' => 'I',
    'land purchase' => 'J', 'educational' => 'K', 'medical' => 'L', 'xmas loan' => 'M', 'back to school' => 'N', 'other' => 'O',
];
$CATEGORY = ['A' => 'personal', 'B' => 'auto', 'C' => 'personal', 'D' => 'business', 'E' => 'personal', 'F' => 'personal', 'G' => 'personal',
             'H' => 'personal', 'I' => 'personal', 'J' => 'mortgage', 'K' => 'education', 'L' => 'personal', 'M' => 'personal', 'N' => 'education', 'O' => 'personal'];

// ---------- Read the files ----------
function readCsv(string $path): array
{
    $fh = fopen($path, 'r');
    $head = fgetcsv($fh, 0, ',', '"', '');
    if (!$head) { fwrite(STDERR, "{$path}: empty file\n"); exit(1); }
    $head[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $head[0]);
    $rows = [];
    while (($r = fgetcsv($fh, 0, ',', '"', '')) !== false) {
        if (count($r) !== count($head)) { continue; }   // damaged line
        $rows[] = array_combine($head, $r);
    }
    fclose($fh);
    return $rows;
}
function num(?string $v): float { return ($v === null || $v === '') ? 0.0 : (float) $v; }
function isDate(?string $v): bool { return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1; }
/** Old enough dates do not fit a TIMESTAMP column; keep the real date in the description instead. */
function ts(string $date, int $seq): string
{
    $d = $date < '1971-01-01' ? '1971-01-01' : $date;
    return $d . ' ' . gmdate('H:i:s', 12 * 3600 + min($seq, 43000));
}

$IN = 'Money In (Deposit / Repayment)'; $OUT = 'Money Out (Withdrawal / Advance)';
$acctRows = readCsv($opts['accounts']);
$txRows = readCsv($opts['transactions']);
foreach (['Member No', 'Member Name', 'Account Type', 'Account', 'Account Description', 'Current Balance', 'Status'] as $col) {
    if (!array_key_exists($col, $acctRows[0] ?? [])) { fwrite(STDERR, "Accounts file is missing the column '{$col}'\n"); exit(1); }
}
foreach (['Date', 'Trans No', 'Account', 'Code', 'Description', $IN, $OUT, 'Loan Principal', 'Loan Interest', 'Balance After'] as $col) {
    if (!array_key_exists($col, $txRows[0] ?? [])) { fwrite(STDERR, "Transactions file is missing the column '{$col}'\n"); exit(1); }
}

$txByAccount = []; $position = '';
foreach ($txRows as $r) {
    if (!isDate($r['Date'])) { continue; }
    $txByAccount[$r['Account']][] = $r;
    if ($r['Date'] > $position) { $position = $r['Date']; }
}

// Accounts to import: a real member number, a clean account code, and a current record
$accounts = []; $skipped = ['closed' => 0, 'junk' => 0];
foreach ($acctRows as $a) {
    if (!preg_match('/^[1-9]\d*$/', $a['Member No']) || !preg_match('/^\d+-[0-9A-Z]{1,2}$/', $a['Account'])) { $skipped['junk']++; continue; }
    if (!in_array($a['Status'], ['Open', 'Outstanding', 'Paid off'], true)) { $skipped['closed']++; continue; }
    $accounts[] = $a;
}
$members = [];
foreach ($accounts as $a) { $members[$a['Member No']] = $a['Member Name']; }

printf("Legacy export read: %d account lines, %d transaction lines, position %s\n", count($acctRows), count($txRows), $position);
printf("To import: %d members, %d accounts. Not imported: %d closed accounts with no current record, %d damaged lines.\n",
    count($members), count($accounts), $skipped['closed'], $skipped['junk']);

// ---------- Bootstrap backend ----------
define('BASE_PATH', realpath(__DIR__ . '/../backend'));
spl_autoload_register(function (string $class): void {
    if (strncmp($class, 'App\\', 4) !== 0) return;
    $file = BASE_PATH . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (file_exists($file)) require_once $file;
});
if (!function_exists('env')) {
    function env(string $key, mixed $default = null): mixed {
        $v = $_ENV[$key] ?? getenv($key); if ($v === false || $v === '') return $default;
        return match (strtolower((string) $v)) { 'true' => true, 'false' => false, 'null' => null, default => $v };
    }
}
if (is_readable($opts['env'])) {
    foreach (file($opts['env'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line); if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) continue;
        [$k, $v] = explode('=', $line, 2); $k = trim($k); $v = trim($v, " \t\"'"); $_ENV[$k] = $v; putenv("{$k}={$v}");
    }
}
$db = \App\Core\Database::getInstance();
$tenant = $opts['tenant'];
$db->setTenantId($tenant);
// Schema checks (DDL commits implicitly) must all happen before the transaction starts
$loans = new \App\Services\LoanService();
new \App\Services\AccountService();
new \App\Services\TransactionService();
try { new \App\Services\AccountProductService(); } catch (Throwable) {}
if ($db->fetchOne('SELECT id FROM tenants WHERE id = ?', [$tenant]) === null) { fwrite(STDERR, "Tenant {$tenant} not found\n"); exit(1); }
$hasTable = fn(string $t): bool => (bool) $db->fetchColumn('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$t]);
$hasCol = fn(string $t, string $c): bool => (bool) $db->fetchColumn('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$t, $c]);
$institutional = $hasCol('accounts', 'is_institutional');
$hasLoanTypeCode = $hasCol('loans', 'loan_type_code');
$hasProducts = $hasTable('account_products');
$hasGl = $hasTable('gl_journal_entries');
$uuid = function (): string { $d = random_bytes(16); $d[6] = chr(ord($d[6]) & 0x0f | 0x40); $d[8] = chr(ord($d[8]) & 0x3f | 0x80); return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4)); };
$currency = 'BBD';
try { $c = $db->fetchColumn("SELECT currency FROM accounts WHERE tenant_id = ? GROUP BY currency ORDER BY COUNT(*) DESC LIMIT 1", [$tenant]); if ($c) { $currency = (string) $c; } } catch (Throwable) {}

echo $opts['commit'] ? "\nMODE: COMMIT\n" : "\nMODE: DRY RUN (everything below is rolled back at the end)\n";

$problems = []; $notes = [];
$stats = ['adjustments' => 0, 'unbalanced_rows' => 0, 'paid_off_open_history' => 0, 'members_existing' => 0, 'members_created' => 0, 'savings' => 0, 'loans_out' => 0, 'loans_paid' => 0, 'tx' => 0, 'no_effect' => 0, 'schedule_rows' => 0];
$totals = ['savings' => 0.0, 'loans' => 0.0];
$byProduct = [];

$db->beginTransaction();
try {
    // ---------- 1. Remove what is there ----------
    $acctScope = 'tenant_id = ?' . ($institutional ? ' AND is_institutional = 0' : '');
    $before = [
        'transactions' => (int) $db->fetchColumn('SELECT COUNT(*) FROM transactions WHERE tenant_id = ?', [$tenant]),
        'loans' => (int) $db->fetchColumn('SELECT COUNT(*) FROM loans WHERE tenant_id = ?', [$tenant]),
        'loan schedule rows' => (int) $db->fetchColumn('SELECT COUNT(*) FROM loan_schedules WHERE loan_id IN (SELECT id FROM loans WHERE tenant_id = ?)', [$tenant]),
        'member accounts' => (int) $db->fetchColumn("SELECT COUNT(*) FROM accounts WHERE {$acctScope}", [$tenant]),
    ];
    if ($hasGl) {
        $before['auto-posted ledger journals'] = (int) $db->fetchColumn("SELECT COUNT(*) FROM gl_journal_entries WHERE tenant_id = ? AND source_type = 'transaction'", [$tenant]);
        $db->execute("DELETE FROM gl_journal_lines WHERE entry_id IN (SELECT id FROM (SELECT id FROM gl_journal_entries WHERE tenant_id = ? AND source_type = 'transaction') x)", [$tenant]);
        $db->execute("DELETE FROM gl_journal_entries WHERE tenant_id = ? AND source_type = 'transaction'", [$tenant]);
    }
    $db->execute('DELETE FROM loan_schedules WHERE loan_id IN (SELECT id FROM (SELECT id FROM loans WHERE tenant_id = ?) x)', [$tenant]);
    $db->execute('DELETE FROM loans WHERE tenant_id = ?', [$tenant]);
    $db->execute('DELETE FROM transactions WHERE tenant_id = ?', [$tenant]);
    $db->execute("DELETE FROM accounts WHERE {$acctScope}", [$tenant]);
    echo "\nRemoved:\n";
    foreach ($before as $k => $v) { printf("  %-28s %d\n", $k, $v); }

    // ---------- 2. Members ----------
    $userId = [];
    foreach ($db->fetchAll('SELECT id, member_number FROM users WHERE tenant_id = ? AND member_number IS NOT NULL', [$tenant]) as $u) { $userId[(string) $u['member_number']] = $u['id']; }
    $systemMembers = count($userId);
    $unusable = password_hash(bin2hex(random_bytes(24)), PASSWORD_BCRYPT);
    $createdList = [];
    foreach ($members as $no => $name) {
        if (isset($userId[$no])) { $stats['members_existing']++; continue; }
        $parts = array_map('trim', explode(',', $name, 2));
        $last = $parts[0] !== '' ? $parts[0] : 'Member'; $first = ($parts[1] ?? '') !== '' ? $parts[1] : '-';
        $id = $uuid();
        $db->query("INSERT INTO users (id, member_number, tenant_id, email, password_hash, first_name, last_name, role, status, force_password_change, created_at, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, 'member', 'active', 1, NOW(), NOW())",
            [$id, $no, $tenant, 'm' . $no . '@' . $opts['email-domain'], $unusable, mb_substr($first, 0, 100), mb_substr($last, 0, 100)]);
        $userId[$no] = $id; $stats['members_created']++; $createdList[] = $no;
    }
    $notInFile = $systemMembers - $stats['members_existing'];

    // ---------- 3. Savings products ----------
    $productId = [];
    if ($hasProducts) {
        foreach ($SAVINGS as $sfx => [$type, $name]) {
            $code = 'LEG' . $sfx;
            $p = $db->fetchOne('SELECT id FROM account_products WHERE tenant_id = ? AND code = ?', [$tenant, $code]);
            if ($p === null) {
                $pid = $uuid();
                $db->query("INSERT INTO account_products (id, tenant_id, name, code, category, earning_type, earning_rate, earning_interval, description, status)
                            VALUES (?, ?, ?, ?, ?, ?, 0, 'yearly', ?, 'active')",
                    [$pid, $tenant, $name, $code, $type, str_contains($type, 'shares') ? 'dividend' : 'interest', 'Legacy sub-account ' . $sfx]);
                $productId[$sfx] = $pid;
            } else {
                $db->execute('UPDATE account_products SET name = ?, category = ?, earning_type = ? WHERE id = ?', [$name, $type, str_contains($type, 'shares') ? 'dividend' : 'interest', $p['id']]);
                $productId[$sfx] = $p['id'];
            }
        }
    }

    $insTx = function (string $acctId, string $type, float $amount, ?float $balanceAfter, string $desc, string $date, int $seq, string $ref, array $meta) use ($db, $uuid, $tenant, &$stats): void {
        $realDate = $date;
        $meta = array_merge(['source' => 'legacy_import', 'no_gl' => true, 'payment_date' => $realDate], $meta);
        if ($date < '1971-01-01') { $desc .= ' [dated ' . $date . ']'; }
        $db->query("INSERT INTO transactions (id, tenant_id, reference_number, type, status, amount, account_id, balance_after, description, metadata, settlement_date, created_at)
                    VALUES (?, ?, ?, ?, 'completed', ?, ?, ?, ?, ?, ?, ?)",
            [$uuid(), $tenant, $ref, $type, round($amount, 2), $acctId, $balanceAfter === null ? null : round($balanceAfter, 2), mb_substr($desc, 0, 500), json_encode($meta), $realDate, ts($date, $seq)]);
        $stats['tx']++;
    };

    // ---------- 4. Accounts and history ----------
    foreach ($accounts as $a) {
        $acct = $a['Account']; [$memberNo, $sfx] = explode('-', $acct, 2);
        $uid = $userId[$memberNo];
        $rows = $txByAccount[$acct] ?? [];
        $current = num($a['Current Balance']);
        $opened = isDate($a['First Transaction']) ? $a['First Transaction'] : (isDate($a['Loan Date'] ?? null) ? $a['Loan Date'] : $position);
        $openedTs = ts($opened, 0);

        if ($a['Account Type'] === 'Savings') {
            if (!isset($SAVINGS[$sfx])) { $problems[] = "{$acct}: unknown savings sub-account '{$sfx}', not imported"; continue; }
            [$type, $name] = $SAVINGS[$sfx];
            $acctId = $uuid();
            $shares = str_contains($type, 'shares');
            $db->query("INSERT INTO accounts (id, tenant_id, user_id, account_number, account_type, account_product_id, name, currency, balance, available_balance, status, earning_type, earning_rate, earning_interval, opened_at, metadata, created_at, updated_at)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, 0, 'yearly', ?, ?, NOW(), NOW())",
                [$acctId, $tenant, $uid, $acct, $type, $productId[$sfx] ?? null, $name, $currency, $current, $current, $shares ? 'dividend' : 'interest', $openedTs,
                 json_encode(['source' => 'legacy_import', 'legacy_account' => $acct, 'legacy_position' => $position])]);
            $bal = 0.0; $seqByDate = []; $n = 0; $gap = false;
            foreach ($rows as $r) {
                $n++;
                $seq = ($seqByDate[$r['Date']] = ($seqByDate[$r['Date']] ?? -2) + 2);
                $hasBal = $r['Balance After'] !== '';
                $delta = round(num($r[$IN]) - num($r[$OUT]), 2);
                $meta = ['legacy_code' => $r['Code'], 'trans_no' => $r['Trans No'] ?: null];
                if ($r[$IN] === '' && $r[$OUT] === '' && $hasBal) {
                    // Brought-forward line: it only states the balance
                    $delta = round(num($r['Balance After']) - $bal, 2); $meta['opening'] = true;
                } elseif ($hasBal) {
                    $prior = round(num($r['Balance After']) - $delta, 2);
                    if (abs($prior - $bal) > 0.005) {
                        if (!$gap && $n > 1) {
                            // The file's own balance jumps with nothing itemised: keep the chain whole and say so
                            $notes[] = sprintf('%s: balance moves from %.2f to %.2f before %s with nothing itemised; an adjustment line was added', $acct, $bal, $prior, $r['Date']);
                            $insTx($acctId, 'adjustment', round($prior - $bal, 2), $prior, 'Balance adjustment (not itemised in the legacy backup)', $r['Date'], $seq, 'LG-' . $acct . '-' . $n . 'J', ['legacy_gap' => true]);
                            $stats['adjustments']++;
                        }
                        $bal = $prior;
                    }
                }
                $bal = round($bal + $delta, 2);
                if (!$hasBal) { $gap = true; $stats['unbalanced_rows']++; } else { $gap = false; }
                if (abs($delta) < 0.005) { $stats['no_effect']++; continue; }
                $ttype = $delta < 0 ? 'withdrawal' : ($r['Code'] === 'B' ? 'interest' : 'deposit');
                $insTx($acctId, $ttype, abs($delta), $hasBal ? $bal : null, $r['Description'], $r['Date'], $seq + 1, 'LG-' . $acct . '-' . $n, $meta);
            }
            if (!$rows && abs($current) > 0.005) {
                // A balance with no transactions behind it in the backup
                $notes[] = sprintf('%s: balance of %.2f has no transactions in the backup; one opening line was added', $acct, $current);
                $insTx($acctId, 'adjustment', $current, $current, 'Balance per legacy system (no transactions in the backup)', $position, 0, 'LG-' . $acct . '-0', ['opening' => true, 'legacy_gap' => true]);
                $stats['adjustments']++; $bal = $current;
            }
            if (abs($bal - $current) > 0.005) { $problems[] = sprintf('%s: history ends at %.2f but the current balance is %.2f', $acct, $bal, $current); }
            $stats['savings']++; $totals['savings'] += $current;
            $byProduct[$name] = ['n' => ($byProduct[$name]['n'] ?? 0) + 1, 'total' => ($byProduct[$name]['total'] ?? 0) + $current];
            continue;
        }

        // ----- Loan -----
        $loanNo = str_replace('-', '', $acct);
        $desc = $a['Account Description'];
        $code = $TYPE_CODES[strtolower($desc)] ?? 'O';
        $category = $CATEGORY[$code];
        try { $lt = $db->fetchOne('SELECT category FROM loan_types WHERE tenant_id = ? AND code = ?', [$tenant, $code]); if ($lt) { $category = $lt['category']; } } catch (Throwable) {}
        $paidOff = $a['Status'] === 'Paid off' || $current <= 0.005;
        $rate = num($a['Rate %']); $term = max(1, (int) num($a['Term (months)'])); $principal = num($a['Principal']); $instalment = num($a['Instalment']);
        $loanDate = isDate($a['Loan Date']) ? $a['Loan Date'] : $opened;

        $acctId = $uuid(); $loanId = $uuid();
        $db->query("INSERT INTO accounts (id, tenant_id, user_id, account_number, account_type, name, currency, balance, available_balance, interest_rate, status, opened_at, metadata, created_at, updated_at)
                    VALUES (?, ?, ?, ?, 'loan', ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())",
            [$acctId, $tenant, $uid, $loanNo, $desc . ' - ' . $loanNo, $currency, $current, $current, min($rate, 999.99), $paidOff ? 'closed' : 'active', ts($loanDate, 0),
             json_encode(['source' => 'legacy_import', 'legacy_account' => $acct])]);

        $bal = 0.0; $seqByDate = []; $n = 0; $lastPay = null; $notePaid = 0.0; $schedule = []; $gap = false;
        foreach ($rows as $r) {
            $n++;
            $seq = ($seqByDate[$r['Date']] = ($seqByDate[$r['Date']] ?? -3) + 3);   // room for an adjustment and a two-part refinance
            $in = num($r[$IN]); $out = num($r[$OUT]); $p = num($r['Loan Principal']); $i = num($r['Loan Interest']);
            $hasBal = $r['Balance After'] !== '';
            $ref = 'LG-' . $loanNo . '-' . $n;
            $meta = ['loan_id' => $loanId, 'legacy_code' => $r['Code'], 'trans_no' => $r['Trans No'] ?: null, 'method' => 'legacy', 'provisional' => false];
            $blank = $r[$IN] === '' && $r[$OUT] === '' && $r['Loan Principal'] === '' && $r['Loan Interest'] === '';

            if ($blank) {
                // Opening / brought-forward line: it only states the balance
                $delta = $hasBal ? round(num($r['Balance After']) - $bal, 2) : 0.0;
                $bal = round($bal + $delta, 2);
                if ($hasBal) { $gap = false; }
                if (abs($delta) < 0.005) { $stats['no_effect']++; continue; }
                $insTx($acctId, $delta > 0 ? 'loan_disbursement' : 'adjustment', $delta > 0 ? $delta : -$delta, $bal, $r['Description'], $r['Date'], $seq, $ref, $meta + ['opening' => true]);
                continue;
            }

            $effect = round($out - $p, 2);
            if ($hasBal) {
                $prior = round(num($r['Balance After']) - $effect, 2);
                if (abs($prior - $bal) > 0.005) {
                    if (!$gap && $n > 1) {
                        $notes[] = sprintf('%s: balance moves from %.2f to %.2f before %s with nothing itemised; an adjustment line was added', $acct, $bal, $prior, $r['Date']);
                        // Loan adjustments are signed like payments: positive brings the balance down
                        $insTx($acctId, 'adjustment', round($bal - $prior, 2), $prior, 'Balance adjustment (not itemised in the legacy backup)', $r['Date'], $seq, $ref . 'J', $meta + ['legacy_gap' => true, 'principal' => round($bal - $prior, 2), 'interest' => 0]);
                        $stats['adjustments']++;
                    }
                    $bal = $prior;
                }
                $gap = false;
            } else {
                $gap = true; $stats['unbalanced_rows']++;
            }
            $after = round($bal + $effect, 2);
            $shown = $hasBal ? $after : null;

            if ($in > 0.004) {
                // Money received: a payment, or the settlement leg of a refinance
                $refi = $out > 0.004;
                $insTx($acctId, 'loan_payment', $in, $refi ? ($hasBal ? round($bal - $p, 2) : null) : $shown, $r['Description'] . ($refi ? ' (previous note settled)' : ''), $r['Date'], $seq + 1, $ref,
                    $meta + ['principal' => round($p, 2), 'interest' => round($i, 2)] + ($refi ? ['refinance' => true] : []));
                if ($refi) {
                    $insTx($acctId, 'loan_disbursement', $out, $shown, $r['Description'] . ' (new note)', $r['Date'], $seq + 2, $ref . 'N', $meta + ['refinance' => true]);
                } else {
                    $lastPay = $r['Date'];
                    if ($r['Date'] >= $loanDate) { $notePaid += $in; $schedule[] = [$r['Date'], $p, $i, $in, $seq + 1]; }
                }
            } elseif ($out > 0.004) {
                $insTx($acctId, 'loan_disbursement', $out, $shown, $r['Description'], $r['Date'], $seq + 1, $ref, $meta);
            } elseif (abs($in) > 0.004 || abs($p) > 0.004 || abs($i) > 0.004) {
                // Reversal, interest refund or a principal/interest re-allocation
                $insTx($acctId, 'adjustment', $in, $shown, $r['Description'], $r['Date'], $seq + 1, $ref, $meta + ['principal' => round($p, 2), 'interest' => round($i, 2), 'reversal' => $in < 0]);
            } else {
                $stats['no_effect']++;
            }
            $bal = $after;
        }
        if ($paidOff) { if (abs($bal) > 0.005) { $stats['paid_off_open_history']++; } }
        elseif (abs($bal - $current) > 0.005) { $problems[] = sprintf('%s: history ends at %.2f but the current balance is %.2f', $acct, $bal, $current); }

        $nextDue = (!$paidOff && isDate($a['Next Due'])) ? $a['Next Due'] : null;
        $lmeta = ['source' => 'legacy_import', 'as_posted' => true, 'type_code' => $code, 'legacy_loan_no' => $a['Loan No'] ?: null, 'legacy_account' => $acct,
                  'last_payment_date' => $lastPay ?? $loanDate, 'history_locked_through' => $position, 'legacy_position' => $position,
                  'imported_at' => date('Y-m-d H:i:s'), 'opening_interest' => 0, 'legacy_paid_rows' => $paidOff ? 0 : count($schedule)];
        $cols = 'id, tenant_id, user_id, account_id, loan_number, loan_type, principal_amount, disbursed_amount, interest_rate, term_months, monthly_payment, outstanding_balance, total_paid, status, purpose, disbursed_at, approved_at, next_payment_date, maturity_date, metadata, created_at, updated_at';
        $vals = [$loanId, $tenant, $uid, $acctId, $loanNo, $category, $principal, $principal, min($rate, 999.99), $term, $instalment, $paidOff ? 0 : $current, round($notePaid, 2),
                 $paidOff ? 'paid_off' : 'active', $desc, ts($loanDate, 0), ts($loanDate, 0), $nextDue,
                 date('Y-m-d', strtotime("+{$term} months", strtotime(max($loanDate, '1971-01-01')))), json_encode($lmeta), ts($loanDate, 0)];
        if ($hasLoanTypeCode) { $cols .= ', loan_type_code'; }
        $db->query("INSERT INTO loans ({$cols}) VALUES (" . implode(', ', array_fill(0, 21, '?')) . ', NOW()' . ($hasLoanTypeCode ? ', ?' : '') . ')', $hasLoanTypeCode ? array_merge($vals, [$code]) : $vals);

        if (!$paidOff) {
            // Payments on the current note become the paid rows of its schedule; the rest is projected
            foreach ($schedule as $k => [$d, $p, $i, $amt, $seq]) {
                $db->query("INSERT INTO loan_schedules (id, loan_id, payment_number, due_date, principal_amount, interest_amount, total_amount, paid_amount, status, paid_at, created_at)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'paid', ?, NOW())", [$uuid(), $loanId, $k + 1, $d, round($p, 2), round($i, 2), $amt, $amt, ts($d, $seq)]);
                $stats['schedule_rows']++;
            }
            $loans->regenerateUpcoming($loanId, $lastPay ?? $loanDate);
            // The legacy system's own next due date drives arrears, not the projection
            $db->execute('UPDATE loans SET next_payment_date = ?, outstanding_balance = ?, status = ? WHERE id = ?', [$nextDue, $current, 'active', $loanId]);
            $stats['loans_out']++; $totals['loans'] += $current;
        } else {
            $stats['loans_paid']++;
        }
    }

    // ---------- 5. Verify what is now in the database ----------
    $dbSav = (float) $db->fetchColumn("SELECT COALESCE(SUM(balance), 0) FROM accounts WHERE tenant_id = ? AND account_type <> 'loan' AND JSON_EXTRACT(metadata, '$.source') = 'legacy_import'", [$tenant]);
    $dbLoan = (float) $db->fetchColumn("SELECT COALESCE(SUM(outstanding_balance), 0) FROM loans WHERE tenant_id = ? AND status = 'active'", [$tenant]);
    $fileSav = 0.0; $fileLoan = 0.0;
    foreach ($accounts as $a) { if ($a['Status'] === 'Open') { $fileSav += num($a['Current Balance']); } elseif ($a['Status'] === 'Outstanding') { $fileLoan += num($a['Current Balance']); } }
    if (abs($dbSav - $fileSav) > 0.005) { $problems[] = sprintf('Savings total in the database %.2f does not match the file %.2f', $dbSav, $fileSav); }
    if (abs($dbLoan - $fileLoan) > 0.005) { $problems[] = sprintf('Loans total in the database %.2f does not match the file %.2f', $dbLoan, $fileLoan); }
    $lastTx = (int) $db->fetchColumn("SELECT COUNT(*) FROM accounts a WHERE a.tenant_id = ? AND JSON_EXTRACT(a.metadata, '$.source') = 'legacy_import'
        AND a.status = 'active' AND EXISTS (SELECT 1 FROM transactions t WHERE t.account_id = a.id)
        AND COALESCE(ABS(a.balance - (SELECT t.balance_after FROM transactions t WHERE t.account_id = a.id ORDER BY t.created_at DESC, t.reference_number DESC LIMIT 1)), 1) > 0.005", [$tenant]);

    echo "\nImported:\n";
    printf("  %-34s %d matched, %d created%s\n", 'Members', $stats['members_existing'], $stats['members_created'], $notInFile > 0 ? ", {$notInFile} already in the system are not in the file and were left as they are" : '');
    printf("  %-34s %d accounts   %15s\n", 'Savings and shares', $stats['savings'], number_format($dbSav, 2));
    foreach ($byProduct as $name => $v) { printf("      %-30s %4d   %15s\n", $name, $v['n'], number_format($v['total'], 2)); }
    printf("  %-34s %d loans      %15s\n", 'Loans outstanding', $stats['loans_out'], number_format($dbLoan, 2));
    printf("  %-34s %d loans\n", 'Loans paid off (history only)', $stats['loans_paid']);
    printf("  %-34s %d  (%d lines with no effect on a balance were left out)\n", 'Transactions', $stats['tx'], $stats['no_effect']);
    printf("  %-34s %d paid rows, plus projected instalments\n", 'Loan schedules', $stats['schedule_rows']);
    if ($createdList) { echo '  New member numbers: ' . implode(', ', array_slice($createdList, 0, 40)) . (count($createdList) > 40 ? ' ... and ' . (count($createdList) - 40) . ' more' : '') . "\n"; }

    echo "\nChecks:\n";
    printf("  %-58s %s\n", 'Every open account and outstanding loan ends on its balance', $problems ? 'NO' : 'yes');
    printf("  %-58s %s\n", 'Savings total equals the file (' . number_format($fileSav, 2) . ')', abs($dbSav - $fileSav) < 0.005 ? 'yes' : 'NO');
    printf("  %-58s %s\n", 'Loans total equals the file (' . number_format($fileLoan, 2) . ')', abs($dbLoan - $fileLoan) < 0.005 ? 'yes' : 'NO');
    printf("  %-58s %s\n", 'Each account balance equals its last transaction', $lastTx === 0 ? 'yes' : "NO ({$lastTx} differ)");
    if ($lastTx > 0) { $problems[] = "{$lastTx} account balance(s) differ from their last transaction"; }
    echo "\nAbout the history:\n";
    printf("  %d older line(s) carry no running balance in the backup. They are imported with the balance column blank.\n", $stats['unbalanced_rows']);
    printf("  %d paid-off loan(s) have an incomplete older history. Their balance is nil, as in the legacy system.\n", $stats['paid_off_open_history']);
    printf("  %d adjustment line(s) were added where the legacy balance moves with nothing itemised.\n", $stats['adjustments']);
    foreach (array_slice($notes, 0, 15) as $nt) { echo "    - {$nt}\n"; }
    if (count($notes) > 15) { echo '    ... and ' . (count($notes) - 15) . " more\n"; }
    if ($problems) {
        echo "\nProblems (" . count($problems) . "):\n";
        foreach (array_slice($problems, 0, 40) as $p) { echo "  - {$p}\n"; }
        if (count($problems) > 40) { echo '  ... and ' . (count($problems) - 40) . " more\n"; }
    }

    if ($opts['commit'] && $problems) {
        $db->rollBack();
        echo "\nNOT COMMITTED: the figures do not agree with the files. Nothing was changed.\n";
        exit(2);
    }
    if ($opts['commit']) { $db->commit(); echo "\nCOMMITTED. The database now holds the legacy position at {$position}.\n"; }
    else { $db->rollBack(); echo "\nDry run complete. Nothing was changed. Re-run with --commit to apply.\n"; }
} catch (Throwable $e) {
    try { $db->rollBack(); } catch (Throwable) {}
    fwrite(STDERR, "\nIMPORT FAILED and was rolled back. Nothing was changed.\n  " . $e->getMessage() . "\n  at " . basename($e->getFile()) . ':' . $e->getLine() . "\n");
    exit(1);
}
