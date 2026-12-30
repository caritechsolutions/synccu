#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Fill ONE test member with made-up accounts and history, so the member portal
 * can be demonstrated: shares, permanent shares, a deposit account, a loan with
 * payments, a year of transactions, bill payees and payments, messages and a
 * loan application.
 *
 * Everything it creates is marked as demo data, never posts to the general
 * ledger, and is taken out again with --remove.
 *
 * It refuses to touch a member who already has real accounts, so it cannot be
 * pointed at a genuine member by mistake. Note that the demo balances do appear
 * in member totals (dashboard, Register of Members) until they are removed.
 *
 * Usage:
 *   php seed_demo_member.php --email=test@example.com            # shows what it would do
 *   php seed_demo_member.php --email=test@example.com --commit   # creates the demo data
 *   php seed_demo_member.php --email=test@example.com --remove --commit
 * Options: --tenant=UUID  --env=/path/.env
 */

$opts = ['email' => '', 'commit' => false, 'remove' => false, 'tenant' => '00000000-0000-0000-0000-000000000001', 'env' => __DIR__ . '/../backend/.env'];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--commit' || $arg === '--remove') { $opts[substr($arg, 2)] = true; continue; }
    if (str_starts_with($arg, '--') && str_contains($arg, '=')) { [$k, $v] = explode('=', substr($arg, 2), 2); if (array_key_exists($k, $opts)) { $opts[$k] = trim($v); continue; } }
    fwrite(STDERR, "Unknown argument: {$arg}\n"); exit(1);
}
if ($opts['email'] === '') { fwrite(STDERR, "--email=the test member's login email is required\n"); exit(1); }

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
$loans = new \App\Services\LoanService();          // schema checks happen here, before the transaction
new \App\Services\AccountService();
new \App\Services\TransactionService();
$uuid = function (): string { $d = random_bytes(16); $d[6] = chr(ord($d[6]) & 0x0f | 0x40); $d[8] = chr(ord($d[8]) & 0x3f | 0x80); return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4)); };
$has = fn(string $t): bool => (bool) $db->fetchColumn('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$t]);

$member = $db->fetchOne('SELECT * FROM users WHERE tenant_id = ? AND email = ?', [$tenant, $opts['email']]);
if ($member === null) { fwrite(STDERR, "No user with the email {$opts['email']}\n"); exit(1); }
if ($member['role'] !== 'member') { fwrite(STDERR, "{$opts['email']} is a staff login ({$member['role']}). Use a member.\n"); exit(1); }
$uid = $member['id'];
$isDemo = "JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.source')) = 'demo'";
$real = (int) $db->fetchColumn("SELECT COUNT(*) FROM accounts WHERE tenant_id = ? AND user_id = ? AND (metadata IS NULL OR JSON_EXTRACT(metadata, '$.source') IS NULL OR NOT ({$isDemo}))", [$tenant, $uid]);
if ($real > 0) { fwrite(STDERR, "This member has {$real} real account(s). Demo data is only for a test member with none.\n"); exit(1); }
$existing = (int) $db->fetchColumn("SELECT COUNT(*) FROM accounts WHERE tenant_id = ? AND user_id = ? AND {$isDemo}", [$tenant, $uid]);

printf("Member: %s %s <%s>%s\n", $member['first_name'], $member['last_name'], $member['email'], $opts['commit'] ? '' : '   (preview only; add --commit to apply)');

$db->beginTransaction();
try {
    // ---------- Remove earlier demo data for this member ----------
    $demoAccounts = array_column($db->fetchAll("SELECT id FROM accounts WHERE tenant_id = ? AND user_id = ? AND {$isDemo}", [$tenant, $uid]), 'id');
    if ($has('bill_payments')) { $db->execute('DELETE FROM bill_payments WHERE tenant_id = ? AND member_id = ?', [$tenant, $uid]); }
    if ($has('payees')) { $db->execute('DELETE FROM payees WHERE tenant_id = ? AND member_id = ?', [$tenant, $uid]); }
    if ($has('member_messages')) { $db->execute('DELETE FROM member_messages WHERE tenant_id = ? AND member_id = ?', [$tenant, $uid]); }
    if ($has('applications')) { $db->execute('DELETE FROM applications WHERE tenant_id = ? AND member_id = ?', [$tenant, $uid]); }
    foreach ($demoAccounts as $aid) {
        $db->execute('DELETE FROM loan_schedules WHERE loan_id IN (SELECT id FROM (SELECT id FROM loans WHERE account_id = ?) x)', [$aid]);
        $db->execute('DELETE FROM loans WHERE account_id = ?', [$aid]);
        $db->execute('DELETE FROM transactions WHERE tenant_id = ? AND account_id = ?', [$tenant, $aid]);
        $db->execute('DELETE FROM accounts WHERE id = ?', [$aid]);
    }
    if ($existing > 0) { echo "Removed the earlier demo data ({$existing} accounts).\n"; }

    if ($opts['remove']) {
        if ($opts['commit']) { $db->commit(); echo "Done. The member has no demo data now.\n"; }
        else { $db->rollBack(); echo "Preview only. Nothing was changed.\n"; }
        exit(0);
    }

    // ---------- Accounts ----------
    $prefix = preg_match('/^\d{1,8}$/', (string) $member['member_number']) ? (string) $member['member_number'] : 'D' . strtoupper(substr(md5($uid), 0, 5));
    $currency = (string) ($db->fetchColumn('SELECT currency FROM accounts WHERE tenant_id = ? GROUP BY currency ORDER BY COUNT(*) DESC LIMIT 1', [$tenant]) ?: 'BBD');
    $today = new DateTimeImmutable('today');
    $n = 0;
    $tx = function (string $acct, string $type, float $amount, float $balance, string $desc, DateTimeImmutable $when, array $meta = []) use ($db, $uuid, $tenant, &$n): string {
        $id = $uuid(); $n++;
        $db->query("INSERT INTO transactions (id, tenant_id, reference_number, type, status, amount, account_id, balance_after, description, metadata, settlement_date, created_at)
                    VALUES (?, ?, ?, ?, 'completed', ?, ?, ?, ?, ?, ?, ?)",
            [$id, $tenant, 'DM-' . $when->format('ymd') . '-' . strtoupper(bin2hex(random_bytes(3))), $type, round($amount, 2), $acct, round($balance, 2), $desc,
             json_encode(['source' => 'demo', 'no_gl' => true, 'payment_date' => $when->format('Y-m-d')] + $meta), $when->format('Y-m-d'), $when->format('Y-m-d') . ' ' . sprintf('%02d:%02d:00', 9 + $n % 7, ($n * 7) % 60)]);
        return $id;
    };
    $account = function (string $suffix, string $type, string $name, string $opened) use ($db, $uuid, $tenant, $uid, $prefix, $currency): string {
        $id = $uuid();
        $db->query("INSERT INTO accounts (id, tenant_id, user_id, account_number, account_type, name, currency, balance, available_balance, status, earning_type, earning_rate, earning_interval, opened_at, metadata, created_at, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, 0, 0, 'active', ?, 0, 'yearly', ?, ?, NOW(), NOW())",
            [$id, $tenant, $uid, $prefix . $suffix, $type, $name, $currency, str_contains($type, 'shares') ? 'dividend' : 'interest', $opened . ' 09:00:00', json_encode(['source' => 'demo'])]);
        return $id;
    };
    $start = $today->modify('first day of this month')->modify('-13 months');
    $shares = $account('-S', 'regular_shares', 'Shares', $start->format('Y-m-d'));
    $perm = $account('-05', 'permanent_shares', 'Permanent Shares', $start->format('Y-m-d'));
    $dep = $account('-00', 'savings', 'Regular Deposits', $start->format('Y-m-d'));

    $bal = [$shares => 0.0, $perm => 0.0, $dep => 0.0];
    $post = function (string $acct, string $type, float $amount, string $desc, DateTimeImmutable $when, array $meta = []) use (&$bal, $tx): string {
        $bal[$acct] = round($bal[$acct] + (in_array($type, ['withdrawal', 'payment', 'fee'], true) ? -$amount : $amount), 2);
        return $tx($acct, $type, $amount, $bal[$acct], $desc, $when, $meta);
    };
    $post($perm, 'deposit', 100.00, 'Membership share', $start->modify('+2 days'));
    $post($shares, 'deposit', 2500.00, 'Opening deposit', $start->modify('+2 days'));
    $post($dep, 'deposit', 800.00, 'Opening deposit', $start->modify('+2 days'));

    // ---------- Bill payees ----------
    $payees = [];
    if ($has('payees')) {
        foreach ([['Light & Power', 'Utilities', '4471-208-55'], ['Water Authority', 'Utilities', 'W-0098214'], ['Island Mobile', 'Phone & Internet', '246-555-0142'], ['Coral Insurance', 'Insurance', 'POL-77120']] as [$name, $cat, $ref]) {
            $pid = $uuid(); $payees[$name] = $pid;
            $db->query('INSERT INTO payees (id, tenant_id, member_id, name, category, account_reference, is_active) VALUES (?, ?, ?, ?, ?, ?, 1)', [$pid, $tenant, $uid, $name, $cat, $ref]);
        }
    }
    $bill = function (string $payee, float $amount, DateTimeImmutable $when) use ($db, $uuid, $tenant, $uid, $dep, &$payees, $post, $has): void {
        $ref = 'BP-' . $when->format('ymd') . '-' . strtoupper(bin2hex(random_bytes(2)));
        $tid = $post($dep, 'payment', $amount, 'Bill payment - ' . $payee, $when, ['payee' => $payee]);
        if ($has('bill_payments') && isset($payees[$payee])) {
            $db->query("INSERT INTO bill_payments (id, tenant_id, member_id, payee_id, from_account_id, amount, reference_number, transaction_id, status, memo, created_at)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'completed', ?, ?)", [$uuid(), $tenant, $uid, $payees[$payee], $dep, $amount, $ref, $tid, $when->format('F') . ' bill', $when->format('Y-m-d') . ' 10:15:00']);
        }
    };

    // ---------- A year of ordinary activity ----------
    $light = [142.35, 156.80, 149.10, 171.25, 163.40, 158.95, 181.60, 176.30, 169.75, 154.20, 147.85, 152.40, 160.15];
    for ($m = 1; $m <= 13; $m++) {
        $month = $start->modify("+{$m} months");
        if ($month > $today) { break; }
        $d = fn(int $day): DateTimeImmutable => min($month->modify('+' . ($day - 1) . ' days'), $today);
        $post($shares, 'deposit', 350.00, 'Payroll deduction', $d(1));
        $post($dep, 'deposit', 450.00, 'Payroll deduction', $d(1));
        if ($d(6) <= $today) { $bill('Light & Power', $light[$m - 1], $d(6)); }
        if ($d(9) <= $today) { $bill('Island Mobile', 89.00, $d(9)); }
        if ($m % 2 === 0 && $d(12) <= $today) { $bill('Water Authority', 64.50 + $m, $d(12)); }
        if ($m % 3 === 0 && $d(15) <= $today) { $bill('Coral Insurance', 215.00, $d(15)); }
        if ($m % 4 === 2 && $d(18) <= $today) { $post($dep, 'withdrawal', 200.00, 'Cash withdrawal', $d(18)); }
        if ($m === 5 && $d(20) <= $today) { $post($shares, 'withdrawal', 600.00, 'Share withdrawal', $d(20)); }
        if ($m === 8 && $d(22) <= $today) { $post($shares, 'deposit', 1000.00, 'Deposit', $d(22)); }
        if ($m === 9) { $post($shares, 'interest', round($bal[$shares] * 0.03, 2), 'Dividend', $d(28)); $post($perm, 'interest', 3.00, 'Dividend', $d(28)); }
    }
    foreach ($bal as $aid => $b) { $db->execute('UPDATE accounts SET balance = ?, available_balance = ? WHERE id = ?', [$b, $b, $aid]); }

    // ---------- A loan with a payment history ----------
    $principal = 15000.00; $rate = 12.0; $term = 36; $r = $rate / 100 / 12;
    $instalment = round($principal * $r / (1 - pow(1 + $r, -$term)), 2);
    $loanDate = $today->modify('first day of this month')->modify('-8 months')->modify('+9 days');
    $loanNo = $prefix . 'A';
    $loanAcct = $uuid(); $loanId = $uuid();
    $db->query("INSERT INTO accounts (id, tenant_id, user_id, account_number, account_type, name, currency, balance, available_balance, interest_rate, status, opened_at, metadata, created_at, updated_at)
                VALUES (?, ?, ?, ?, 'loan', ?, ?, 0, 0, ?, 'active', ?, ?, NOW(), NOW())",
        [$loanAcct, $tenant, $uid, $loanNo, 'Home Improvement - ' . $loanNo, $currency, $rate, $loanDate->format('Y-m-d') . ' 09:00:00', json_encode(['source' => 'demo'])]);
    $owing = $principal; $last = $loanDate; $paidTotal = 0.0; $rows = [];
    $tx($loanAcct, 'loan_disbursement', $principal, $owing, 'New loan - Home Improvement', $loanDate, ['loan_id' => $loanId]);
    for ($k = 1; $k <= 8; $k++) {
        $when = $loanDate->modify("+{$k} months");
        if ($when > $today) { break; }
        $days = (int) $when->diff($last)->days;
        $interest = round($owing * $rate / 100 / 365 * $days, 2);
        $princ = round($instalment - $interest, 2);
        $owing = round($owing - $princ, 2); $paidTotal += $instalment; $last = $when;
        $tx($loanAcct, 'loan_payment', $instalment, $owing, 'Loan payment - ' . $loanNo, $when, ['loan_id' => $loanId, 'principal' => $princ, 'interest' => $interest, 'days_accrued' => $days, 'method' => 'account', 'provisional' => false]);
        $rows[] = [$when, $princ, $interest];
    }
    $db->execute('UPDATE accounts SET balance = ?, available_balance = ? WHERE id = ?', [$owing, $owing, $loanAcct]);
    $cols = 'id, tenant_id, user_id, account_id, loan_number, loan_type, principal_amount, disbursed_amount, interest_rate, term_months, monthly_payment, outstanding_balance, total_paid, status, purpose, disbursed_at, approved_at, next_payment_date, maturity_date, metadata, created_at, updated_at';
    $vals = [$loanId, $tenant, $uid, $loanAcct, $loanNo, 'personal', $principal, $principal, $rate, $term, $instalment, $owing, round($paidTotal, 2), 'active', 'Home Improvement',
             $loanDate->format('Y-m-d') . ' 09:00:00', $loanDate->format('Y-m-d') . ' 09:00:00', $last->modify('+1 month')->format('Y-m-d'), $loanDate->modify("+{$term} months")->format('Y-m-d'),
             json_encode(['source' => 'demo', 'type_code' => 'A', 'last_payment_date' => $last->format('Y-m-d'), 'history_locked_through' => $today->format('Y-m-d'), 'legacy_paid_rows' => count($rows), 'opening_interest' => 0]),
             $loanDate->format('Y-m-d') . ' 09:00:00'];
    $typeCode = (bool) $db->fetchColumn("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'loans' AND COLUMN_NAME = 'loan_type_code'");
    $db->query("INSERT INTO loans ({$cols}" . ($typeCode ? ', loan_type_code' : '') . ') VALUES (' . implode(', ', array_fill(0, 21, '?')) . ', NOW()' . ($typeCode ? ', ?' : '') . ')', $typeCode ? array_merge($vals, ['A']) : $vals);
    foreach ($rows as $i => [$when, $princ, $interest]) {
        $db->query("INSERT INTO loan_schedules (id, loan_id, payment_number, due_date, principal_amount, interest_amount, total_amount, paid_amount, status, paid_at, created_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'paid', ?, NOW())", [$uuid(), $loanId, $i + 1, $when->format('Y-m-d'), $princ, $interest, $instalment, $instalment, $when->format('Y-m-d') . ' 10:00:00']);
    }
    $loans->regenerateUpcoming($loanId, $last->format('Y-m-d'));
    $db->execute('UPDATE loans SET next_payment_date = ?, outstanding_balance = ? WHERE id = ?', [$last->modify('+1 month')->format('Y-m-d'), $owing, $loanId]);

    // ---------- Messages and an application ----------
    if ($has('member_messages')) {
        $staff = $db->fetchColumn("SELECT id FROM users WHERE tenant_id = ? AND role IN ('admin', 'manager') ORDER BY created_at LIMIT 1", [$tenant]) ?: null;
        $msg = fn(string $sender, string $subject, string $body, DateTimeImmutable $when) => $db->query(
            'INSERT INTO member_messages (id, tenant_id, member_id, sender, staff_user_id, subject, body, is_read_by_member, is_read_by_staff, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?)',
            [$uuid(), $tenant, $uid, $sender, $sender === 'staff' ? $staff : null, $subject, $body, $sender === 'staff' ? 0 : 1, $when->format('Y-m-d H:i:s')]);
        $msg('member', 'Statement for my loan', 'Good morning. Could I get a statement of my home improvement loan for this year? Thank you.', $today->modify('-6 days')->setTime(9, 42));
        $msg('staff', 'Re: Statement for my loan', 'Good morning. Your loan statement is ready and can be collected at the office, or we can email it to the address on file. Let us know which you prefer.', $today->modify('-5 days')->setTime(11, 15));
        $msg('staff', 'Office hours over the holiday', 'The office will be closed on the public holiday and reopens the following morning at 8:30. Online access is not affected.', $today->modify('-2 days')->setTime(14, 5));
    }
    if ($has('applications')) {
        $db->query("INSERT INTO applications (id, tenant_id, member_id, app_type, product, amount, term_months, details, status, created_at) VALUES (?, ?, ?, 'loan', 'Back To School', 2500, 12, 'School fees and books for the new term.', 'in_review', ?)",
            [$uuid(), $tenant, $uid, $today->modify('-3 days')->format('Y-m-d') . ' 15:20:00']);
    }

    echo "\nDemo data for this member:\n";
    printf("  %-22s %12s\n", 'Shares', number_format($bal[$shares], 2));
    printf("  %-22s %12s\n", 'Permanent Shares', number_format($bal[$perm], 2));
    printf("  %-22s %12s\n", 'Regular Deposits', number_format($bal[$dep], 2));
    printf("  %-22s %12s   (borrowed %s, %d payments made, instalment %s)\n", 'Home Improvement loan', number_format($owing, 2), number_format($principal, 2), count($rows), number_format($instalment, 2));
    printf("  %d transactions, %d bill payees, 3 messages, 1 loan application\n", $n, count($payees));

    if ($opts['commit']) { $db->commit(); echo "\nCOMMITTED. Sign in to the member portal to see it. Remove it later with --remove --commit.\n"; }
    else { $db->rollBack(); echo "\nPreview only. Nothing was changed. Re-run with --commit to apply.\n"; }
} catch (Throwable $e) {
    try { $db->rollBack(); } catch (Throwable) {}
    fwrite(STDERR, "\nFAILED and rolled back. Nothing was changed.\n  " . $e->getMessage() . "\n  at " . basename($e->getFile()) . ':' . $e->getLine() . "\n");
    exit(1);
}
