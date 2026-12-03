<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use RuntimeException;

/**
 * Transaction processing service.
 *
 * Handles deposits, withdrawals, transfers, fees, adjustments, and expenses.
 * All financial activity is recorded in the transactions table; reports are
 * computed on-the-fly from that single source of truth.
 */
final class TransactionService
{
    private Database $db;
    private AccountService $accounts;

    public function __construct()
    {
        $this->db       = Database::getInstance();
        $this->accounts = new AccountService();
    }

    public function ensureSchema(): void
    {
        $this->ensureIso20022Schema();
    }

    // ------------------------------------------------------------------
    // Deposit
    // ------------------------------------------------------------------

    /**
     * Deposit funds into an account.
     *
     * If the target account is a loan account, the deposit is treated as a
     * loan payment: interest is calculated daily and the balance is reduced.
     */
    public function deposit(string $accountId, float $amount, string $description = '', ?string $userId = null, array $metadata = []): array
    {
        if ($amount <= 0) {
            throw new RuntimeException('Deposit amount must be positive.', 422);
        }

        $account = $this->accounts->findById($accountId);
        if ($account === null) {
            throw new RuntimeException('Account not found.', 404);
        }
        $this->assertAccountActive($account);

        // Loan account deposits are handled as loan payments
        if ($account['account_type'] === 'loan') {
            $loan = $this->db->findScoped('loans', ['account_id' => $accountId]);
            if ($loan === null) {
                throw new RuntimeException('No loan found for this account.', 404);
            }
            $loanService = new LoanService();
            $result = $loanService->makePayment($loan['id'], $amount, null, $userId);
            return $this->findById($result['payment_id']) ?? $result;
        }

        $cashService = null;
        if (!empty($metadata['drawer_id']) && ($metadata['funding_source'] ?? '') === 'cash') {
            $cashService = new CashManagementService();
            $cashService->ensureSchema();
        }

        return $this->db->transaction(function () use ($accountId, $amount, $description, $userId, $account, $metadata, $cashService) {
            $txnId   = $this->generateUuid();
            $refNo   = $this->generateReferenceNumber();
            $now     = $this->effectiveDate($metadata);
            $balanceAfter = (float) $account['balance'] + $amount;
            $metaJson = !empty($metadata) ? json_encode($metadata) : null;

            $this->db->query(
                'INSERT INTO transactions
                    (id, tenant_id, account_id, reference_number, type, status, amount,
                     balance_after, processed_by, description, metadata, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $txnId,
                    $this->db->getTenantId(),
                    $accountId,
                    $refNo,
                    'deposit',
                    'completed',
                    $amount,
                    $balanceAfter,
                    $userId,
                    $description ?: 'Cash deposit',
                    $metaJson,
                    $now,
                ],
            );

            $this->accounts->updateBalance($accountId, $amount);

            if ($cashService) {
                try {
                    $cashService->recordDepositCash(
                        $this->db->getTenantId(), $metadata['drawer_id'], $amount,
                        $metadata['denominations'] ?? [], $txnId, $userId ?? '',
                    );
                } catch (\Throwable $e) {}
            }

            $this->applyIso20022Fields($txnId, 'deposit', $accountId, null, $metadata);

            return $this->findById($txnId);
        });
    }

    // ------------------------------------------------------------------
    // Withdrawal
    // ------------------------------------------------------------------

    /**
     * Withdraw funds from an account.
     */
    public function withdraw(string $accountId, float $amount, string $description = '', ?string $userId = null, array $metadata = []): array
    {
        if ($amount <= 0) {
            throw new RuntimeException('Withdrawal amount must be positive.', 422);
        }

        $account = $this->accounts->findById($accountId);
        if ($account === null) {
            throw new RuntimeException('Account not found.', 404);
        }
        $this->assertAccountActive($account);
        $this->assertSufficientBalance($account, $amount);

        $cashService = null;
        if (!empty($metadata['drawer_id']) && ($metadata['disbursement_method'] ?? '') === 'cash') {
            $cashService = new CashManagementService();
            $cashService->ensureSchema();
        }

        return $this->db->transaction(function () use ($accountId, $amount, $description, $userId, $account, $metadata, $cashService) {
            $txnId = $this->generateUuid();
            $refNo = $this->generateReferenceNumber();
            $now   = $this->effectiveDate($metadata);
            $balanceAfter = (float) $account['balance'] - $amount;
            $metaJson = !empty($metadata) ? json_encode($metadata) : null;

            $this->db->query(
                'INSERT INTO transactions
                    (id, tenant_id, account_id, reference_number, type, status, amount,
                     balance_after, processed_by, description, metadata, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $txnId,
                    $this->db->getTenantId(),
                    $accountId,
                    $refNo,
                    'withdrawal',
                    'completed',
                    $amount,
                    $balanceAfter,
                    $userId,
                    $description ?: 'Cash withdrawal',
                    $metaJson,
                    $now,
                ],
            );

            $this->accounts->updateBalance($accountId, -$amount);

            if ($cashService) {
                try {
                    $cashService->recordWithdrawalCash(
                        $this->db->getTenantId(), $metadata['drawer_id'], $amount,
                        $metadata['denominations'] ?? [], $txnId, $userId ?? '',
                    );
                } catch (\Throwable $e) {}
            }

            $this->applyIso20022Fields($txnId, 'withdrawal', $accountId, null, $metadata);

            return $this->findById($txnId);
        });
    }

    // ------------------------------------------------------------------
    // Transfer
    // ------------------------------------------------------------------

    /**
     * Transfer funds between two accounts.
     */
    public function transfer(
        string $fromAccountId,
        string $toAccountId,
        float  $amount,
        string $description = '',
        ?string $userId = null,
        array  $metadata = [],
    ): array {
        if ($amount <= 0) {
            throw new RuntimeException('Transfer amount must be positive.', 422);
        }

        if ($fromAccountId === $toAccountId) {
            throw new RuntimeException('Cannot transfer to the same account.', 422);
        }

        $fromAccount = $this->accounts->findById($fromAccountId);
        $toAccount   = $this->accounts->findById($toAccountId);

        if ($fromAccount === null || $toAccount === null) {
            throw new RuntimeException('One or both accounts not found.', 404);
        }

        $this->assertAccountActive($fromAccount);
        $this->assertAccountActive($toAccount);
        $this->assertSufficientBalance($fromAccount, $amount);

        if ($fromAccount['currency'] !== $toAccount['currency']) {
            throw new RuntimeException('Cross-currency transfers are not supported.', 422);
        }

        return $this->db->transaction(function () use (
            $fromAccountId, $toAccountId, $amount, $description, $userId, $fromAccount, $toAccount, $metadata,
        ) {
            $refNo = $this->generateReferenceNumber();
            $now   = $this->effectiveDate($metadata);
            $tenantId = $this->db->getTenantId();
            $fromBalanceAfter = (float) $fromAccount['balance'] - $amount;
            $toBalanceAfter   = (float) $toAccount['balance'] + $amount;
            $metaJson = !empty($metadata) ? json_encode($metadata) : null;

            // Outgoing side
            $txnId = $this->generateUuid();
            $relatedTxnId = $this->generateUuid();

            $this->db->query(
                'INSERT INTO transactions
                    (id, tenant_id, account_id, related_account_id, related_transaction_id,
                     reference_number, type, status, amount, balance_after,
                     processed_by, description, metadata, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $txnId, $tenantId, $fromAccountId, $toAccountId, $relatedTxnId,
                    $refNo, 'transfer', 'completed', $amount, $fromBalanceAfter,
                    $userId, $description ?: "Transfer to {$toAccount['account_number']}", json_encode(array_merge($metadata, ['direction' => 'out'])), $now,
                ],
            );

            // Incoming side
            $this->db->query(
                'INSERT INTO transactions
                    (id, tenant_id, account_id, related_account_id, related_transaction_id,
                     reference_number, type, status, amount, balance_after,
                     processed_by, description, metadata, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $relatedTxnId, $tenantId, $toAccountId, $fromAccountId, $txnId,
                    $refNo, 'transfer', 'completed', $amount, $toBalanceAfter,
                    $userId, $description ?: "Transfer from {$fromAccount['account_number']}", json_encode(array_merge($metadata, ['direction' => 'in'])), $now,
                ],
            );

            $this->accounts->updateBalance($fromAccountId, -$amount);
            $this->accounts->updateBalance($toAccountId, $amount);

            $this->applyIso20022Fields($txnId, 'transfer', $fromAccountId, $toAccountId, $metadata);
            $this->applyIso20022Fields($relatedTxnId, 'transfer', $toAccountId, $fromAccountId, $metadata);

            return $this->findById($txnId);
        });
    }

    // ------------------------------------------------------------------
    // Fee
    // ------------------------------------------------------------------

    /**
     * Charge a fee to an account.
     *
     * Debits the member's liability GL account and credits Fee Income.
     */
    public function chargeFee(string $accountId, float $amount, string $description = '', ?string $userId = null, array $metadata = []): array
    {
        if ($amount <= 0) {
            throw new RuntimeException('Fee amount must be positive.', 422);
        }

        $account = $this->accounts->findById($accountId);
        if ($account === null) {
            throw new RuntimeException('Account not found.', 404);
        }
        $this->assertAccountActive($account);

        return $this->db->transaction(function () use ($accountId, $amount, $description, $userId, $account, $metadata) {
            $txnId   = $this->generateUuid();
            $refNo   = $this->generateReferenceNumber();
            $now     = date('Y-m-d H:i:s');
            $balanceAfter = (float) $account['balance'] - $amount;
            $metaJson = !empty($metadata) ? json_encode($metadata) : null;

            $this->db->query(
                'INSERT INTO transactions
                    (id, tenant_id, account_id, reference_number, type, status, amount,
                     balance_after, processed_by, description, metadata, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $txnId,
                    $this->db->getTenantId(),
                    $accountId,
                    $refNo,
                    'fee',
                    'completed',
                    $amount,
                    $balanceAfter,
                    $userId,
                    $description ?: 'Service fee',
                    $metaJson,
                    $now,
                ],
            );

            $this->accounts->updateBalance($accountId, -$amount);

            $this->applyIso20022Fields($txnId, 'fee', $accountId, null, $metadata);

            return $this->findById($txnId);
        });
    }

    // ------------------------------------------------------------------
    // Adjustment
    // ------------------------------------------------------------------

    /**
     * Process a balance adjustment on an account.
     *
     * A positive amount credits the account (increase); a negative amount
     * debits it (decrease). The GL entries mirror the direction:
     *   - Credit adjustment: debit Operating Expense, credit member liability
     *   - Debit adjustment:  debit member liability, credit Operating Expense
     */
    public function processAdjustment(string $accountId, float $amount, string $description = '', ?string $userId = null, array $metadata = []): array
    {
        if ($amount == 0) {
            throw new RuntimeException('Adjustment amount must be non-zero.', 422);
        }

        $account = $this->accounts->findById($accountId);
        if ($account === null) {
            throw new RuntimeException('Account not found.', 404);
        }
        $this->assertAccountActive($account);

        $absAmount = abs($amount);

        return $this->db->transaction(function () use ($accountId, $amount, $absAmount, $description, $userId, $account, $metadata) {
            $txnId   = $this->generateUuid();
            $refNo   = $this->generateReferenceNumber();
            $now     = date('Y-m-d H:i:s');
            $balanceAfter = (float) $account['balance'] + $amount;
            $metaJson = !empty($metadata) ? json_encode($metadata) : null;

            $this->db->query(
                'INSERT INTO transactions
                    (id, tenant_id, account_id, reference_number, type, status, amount,
                     balance_after, processed_by, description, metadata, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $txnId,
                    $this->db->getTenantId(),
                    $accountId,
                    $refNo,
                    'adjustment',
                    'completed',
                    $amount,
                    $balanceAfter,
                    $userId,
                    $description ?: 'Account adjustment',
                    $metaJson,
                    $now,
                ],
            );

            $this->accounts->updateBalance($accountId, $amount);

            $this->applyIso20022Fields($txnId, 'adjustment', $accountId, null, $metadata);

            return $this->findById($txnId);
        });
    }

    // ------------------------------------------------------------------
    // Expense
    // ------------------------------------------------------------------

    /**
     * Record an operating expense transaction.
     *
     * Expense transactions are not tied to a member account. On first use
     * the method self-heals the schema by making account_id / balance_after
     * nullable and adding 'expense' to the type ENUM if needed.
     */
    public function recordExpense(
        string $category,
        float $amount,
        string $description = '',
        ?string $userId = null,
        ?string $locationId = null,
    ): array {
        if ($amount <= 0) {
            throw new RuntimeException('Expense amount must be positive.', 422);
        }

        // Paid from a cash location (vault, drawer or bank): check funds up front
        $location = null;
        if ($locationId) {
            (new CashManagementService())->ensureSchema();
            $location = $this->db->fetchOne('SELECT id, name, balance FROM fund_locations WHERE id = ? AND tenant_id = ?', [$locationId, $this->db->getTenantId()]);
            if (!$location) {
                throw new RuntimeException('Fund location not found.', 404);
            }
            if ((float) $location['balance'] < $amount) {
                throw new RuntimeException('Insufficient funds in ' . $location['name'] . '.', 422);
            }
        }

        $validCategories = [
            'rent', 'payroll', 'utilities', 'insurance', 'office_supplies',
            'technology', 'marketing', 'professional_services', 'maintenance',
            'travel', 'training', 'regulatory', 'depreciation', 'interest_paid', 'other',
        ];

        if (!in_array($category, $validCategories, true)) {
            throw new RuntimeException('Invalid expense category.', 422);
        }

        // Self-heal: ensure the schema supports expense transactions.
        $this->ensureExpenseSchema();

        $txnId    = $this->generateUuid();
        $refNo    = $this->generateReferenceNumber();
        $now      = date('Y-m-d H:i:s');
        $tenantId = $this->db->getTenantId();

        $metadata = json_encode(array_filter(['category' => $category, 'location_id' => $locationId]));

        if ($location) {
            $this->db->query('UPDATE fund_locations SET balance = balance - ? WHERE id = ?', [$amount, $locationId]);
            $this->db->query(
                "INSERT INTO cash_movements (id, tenant_id, type, from_location_id, amount, transaction_id, performed_by, reference_number, description)
                 VALUES (?, ?, 'expense', ?, ?, ?, ?, ?, ?)",
                [$this->generateUuid(), $tenantId, $locationId, $amount, $txnId, $userId ?? '', 'EXP-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4))),
                 mb_substr($description ?: ucfirst(str_replace('_', ' ', $category)) . ' expense', 0, 480)],
            );
        }

        $this->db->query(
            'INSERT INTO transactions
                (id, tenant_id, reference_number, type, status, amount,
                 processed_by, description, metadata, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $txnId,
                $tenantId,
                $refNo,
                'expense',
                'completed',
                $amount,
                $userId,
                $description ?: ucfirst(str_replace('_', ' ', $category)) . ' expense',
                $metadata,
                $now,
            ],
        );

        $this->applyIso20022Fields($txnId, 'expense', null, null, ['category' => $category]);

        return $this->findById($txnId);
    }

    /**
     * Ensure the transactions table supports expense records.
     *
     * Makes account_id and balance_after nullable and adds 'expense'
     * to the type ENUM when running against a legacy schema.
     */
    private function ensureExpenseSchema(): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }

        try {
            $this->db->query(
                "ALTER TABLE transactions
                     MODIFY COLUMN `account_id` CHAR(36) DEFAULT NULL,
                     MODIFY COLUMN `balance_after` DECIMAL(15,2) DEFAULT NULL,
                     MODIFY COLUMN `type` ENUM('deposit','withdrawal','transfer','payment','fee','interest','adjustment','loan_disbursement','loan_payment','expense') NOT NULL"
            );
        } catch (\Throwable $e) {
            // Schema already up-to-date or migration ran – safe to ignore.
            error_log('Expense schema migration note: ' . $e->getMessage());
        }

        $checked = true;
    }

    // ------------------------------------------------------------------
    // External Transfer
    // ------------------------------------------------------------------

    /**
     * Record an external / inter-institution transfer.
     *
     * Debits the source account and records all external recipient details
     * in metadata. Status is set to 'pending' until the network confirms.
     *
     * fee_handling: 'deduct' = fee comes out of the transfer amount (recipient gets less)
     *               'add'    = fee is charged on top (sender pays more)
     */
    public function recordExternalTransfer(
        string $accountId,
        float  $amount,
        float  $fee,
        string $feeHandling,
        string $recipientName,
        string $recipientAccount,
        string $institutionName,
        string $location = '',
        string $description = '',
        ?string $userId = null,
        string $priority = 'normal',
    ): array {
        if ($amount <= 0) {
            throw new RuntimeException('Transfer amount must be positive.', 422);
        }

        $account = $this->accounts->findById($accountId);
        if ($account === null) {
            throw new RuntimeException('Account not found.', 404);
        }
        $this->assertAccountActive($account);

        $totalDebit       = $feeHandling === 'add' ? $amount + $fee : $amount;
        $recipientReceives = $feeHandling === 'deduct' ? $amount - $fee : $amount;

        $this->assertSufficientBalance($account, $totalDebit);
        $this->ensureExternalTransferSchema();

        return $this->db->transaction(function () use (
            $accountId, $amount, $fee, $feeHandling, $recipientName, $recipientAccount,
            $institutionName, $location, $description, $userId, $account, $totalDebit, $recipientReceives,
        ) {
            $txnId = $this->generateUuid();
            $refNo = 'EXT-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
            $now   = date('Y-m-d H:i:s');
            $balanceAfter = (float) $account['balance'] - $totalDebit;

            $metadata = json_encode([
                'recipient_name'    => $recipientName,
                'recipient_account' => $recipientAccount,
                'institution_name'  => $institutionName,
                'location'          => $location,
                'transfer_amount'   => $amount,
                'transfer_fee'      => $fee,
                'fee_handling'      => $feeHandling,
                'recipient_receives'=> $recipientReceives,
                'total_debit'       => $totalDebit,
                'priority'          => $priority,
            ]);

            $this->db->query(
                'INSERT INTO transactions
                    (id, tenant_id, account_id, reference_number, type, status, amount,
                     balance_after, processed_by, description, metadata, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $txnId,
                    $this->db->getTenantId(),
                    $accountId,
                    $refNo,
                    'external_transfer',
                    'pending',
                    $totalDebit,
                    $balanceAfter,
                    $userId,
                    $description ?: "External transfer to {$recipientName} at {$institutionName}",
                    $metadata,
                    $now,
                ],
            );

            $this->accounts->updateBalance($accountId, -$totalDebit);

            $this->applyIso20022Fields($txnId, 'external_transfer', $accountId, null, [
                'recipient_name'    => $recipientName,
                'recipient_account' => $recipientAccount,
                'charge_bearer'     => $feeHandling === 'add' ? 'DEBT' : 'SHAR',
                'remittance_info'   => $description,
            ]);

            return $this->findById($txnId);
        });
    }

    /**
     * Ensure the transactions table supports external_transfer type.
     */
    private function ensureExternalTransferSchema(): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        try {
            $this->db->query(
                "ALTER TABLE transactions
                 MODIFY COLUMN `type` ENUM('deposit','withdrawal','transfer','payment','fee','late_fee','interest','adjustment','loan_disbursement','loan_payment','expense','external_transfer') NOT NULL"
            );
        } catch (\Throwable $e) {
            error_log('External transfer schema migration note: ' . $e->getMessage());
        }
        $checked = true;
    }

    // ------------------------------------------------------------------
    // Read
    // ------------------------------------------------------------------

    /**
     * Find a transaction by ID.
     */
    public function findById(string $transactionId): ?array
    {
        return $this->db->findScoped('transactions', ['id' => $transactionId]);
    }

    /**
     * Get transactions for a specific account.
     */
    public function getByAccount(string $accountId, int $page = 1, int $perPage = 20): array
    {
        $tenantId = $this->db->getTenantId();
        $offset   = ($page - 1) * $perPage;

        $items = $this->db->fetchAll(
            "SELECT * FROM transactions
             WHERE tenant_id = ? AND account_id = ?
             ORDER BY created_at DESC
             LIMIT {$perPage} OFFSET {$offset}",
            [$tenantId, $accountId],
        );

        $total = (int) $this->db->fetchColumn(
            'SELECT COUNT(*) FROM transactions
             WHERE tenant_id = ? AND account_id = ?',
            [$tenantId, $accountId],
        );

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Get transactions processed by a user.
     */
    public function getByUser(string $userId, int $page = 1, int $perPage = 20): array
    {
        $offset = ($page - 1) * $perPage;

        $items = $this->db->selectScoped(
            'transactions',
            ['processed_by' => $userId],
            'created_at DESC',
            $perPage,
            $offset,
        );

        $total = $this->db->countScoped('transactions', ['processed_by' => $userId]);

        return ['items' => $items, 'total' => $total];
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function assertAccountActive(array $account): void
    {
        if ($account['status'] !== 'active') {
            throw new RuntimeException("Account {$account['account_number']} is not active.", 422);
        }
    }

    /**
     * The posting datetime for a transaction: a supervisor-authorized
     * backdate (metadata.transaction_date) when present, otherwise now.
     */
    private function effectiveDate(array $metadata): string
    {
        $d = $metadata['transaction_date'] ?? null;
        if (is_string($d) && $d !== '') {
            return strlen($d) === 10 ? $d . ' ' . date('H:i:s') : $d;
        }
        return date('Y-m-d H:i:s');
    }

    private function assertSufficientBalance(array $account, float $amount): void
    {
        if ((float) $account['available_balance'] < $amount) {
            throw new RuntimeException('Insufficient funds.', 422);
        }
    }

    /**
     * Generate a unique transaction reference number.
     *
     * Format: TXN-YYYYMMDD-XXXXXXXXXXXX (12 hex = 6 bytes = 281 trillion combos/day)
     */
    private function generateReferenceNumber(): string
    {
        return 'TXN-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(6)));
    }

    /**
     * Generate an ISO 20022 EndToEndId.
     *
     * Max 35 chars. Format: {tenantPrefix}-{YYYYMMDD}-{UUID-suffix}
     * Globally unique across systems for traceability.
     */
    private function generateEndToEndId(): string
    {
        $tenantId = $this->db->getTenantId();
        $prefix = strtoupper(substr(md5($tenantId), 0, 6));
        return $prefix . '-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(8)));
    }

    /**
     * Map a transaction type to an ISO 20022 purpose code.
     *
     * @see ISO 20022 External Purpose Code Set
     */
    public static function mapPurposeCode(string $type, array $metadata = []): string
    {
        if (!empty($metadata['purpose_code'])) {
            return strtoupper($metadata['purpose_code']);
        }

        return match ($type) {
            'deposit'           => 'CASH',  // Cash Management Transfer
            'withdrawal'        => 'CASH',
            'transfer'          => 'INTC',  // Intra Company Transfer
            'payment'           => 'SUPP',  // Supplier Payment
            'fee'               => 'FEES',  // Fees
            'late_fee'          => 'FEES',
            'interest'          => 'INTR',  // Interest
            'adjustment'        => 'ADJT',  // Adjustment
            'loan_disbursement' => 'LOAN',  // Loan
            'loan_payment'      => 'LOAN',
            'expense'           => 'SUPP',  // Supplier Payment (operating expenses)
            'external_transfer' => 'TRFD',  // Fund Transfer
            'network_transfer'  => 'TRFD',
            default             => 'OTHR',  // Other
        };
    }

    /**
     * Resolve debtor/creditor names from an account.
     */
    private function resolvePartyName(string $accountId): string
    {
        $row = $this->db->fetchOne(
            "SELECT CONCAT(u.first_name, ' ', u.last_name) AS name
             FROM accounts a JOIN users u ON u.id = a.user_id
             WHERE a.id = ?",
            [$accountId],
        );
        return $row['name'] ?? '';
    }

    /**
     * Add ISO 20022 fields to a transaction after insert.
     * Uses UPDATE to keep the INSERT statements backward-compatible.
     */
    private function applyIso20022Fields(
        string $txnId,
        string $type,
        ?string $accountId,
        ?string $relatedAccountId = null,
        array $metadata = [],
    ): void {
        $this->ensureIso20022Schema();

        $e2eId = $this->generateEndToEndId();
        $purposeCode = self::mapPurposeCode($type, $metadata);
        // Backdated postings settle on their effective date
        $settlementDate = substr($this->effectiveDate($metadata), 0, 10);

        $debtorName = null;
        $debtorAccount = null;
        $creditorName = null;
        $creditorAccount = null;
        $remittance = $metadata['remittance_info'] ?? $metadata['description'] ?? null;
        $chargeBearer = $metadata['charge_bearer'] ?? null;

        if ($accountId) {
            $account = $this->db->fetchOne(
                'SELECT account_number FROM accounts WHERE id = ?', [$accountId]
            );
            $partyName = $this->resolvePartyName($accountId);
            $acctNum = $account['account_number'] ?? null;

            $isDebit = in_array($type, ['withdrawal', 'fee', 'late_fee', 'expense', 'external_transfer', 'network_transfer']);
            if ($isDebit || $type === 'transfer') {
                $debtorName = $partyName;
                $debtorAccount = $acctNum;
            }
            if (!$isDebit && $type !== 'transfer') {
                $creditorName = $partyName;
                $creditorAccount = $acctNum;
            }
        }

        if ($relatedAccountId) {
            $relAcct = $this->db->fetchOne(
                'SELECT account_number FROM accounts WHERE id = ?', [$relatedAccountId]
            );
            $relName = $this->resolvePartyName($relatedAccountId);
            if ($type === 'transfer') {
                $creditorName = $relName;
                $creditorAccount = $relAcct['account_number'] ?? null;
            }
        }

        if (!empty($metadata['recipient_name'])) {
            $creditorName = $metadata['recipient_name'];
            $creditorAccount = $metadata['recipient_account'] ?? null;
        }

        $this->db->execute(
            "UPDATE transactions SET
                end_to_end_id = ?, purpose_code = ?, settlement_date = ?,
                debtor_name = ?, debtor_account = ?,
                creditor_name = ?, creditor_account = ?,
                remittance_info = ?, charge_bearer = ?
             WHERE id = ?",
            [
                $e2eId, $purposeCode, $settlementDate,
                $debtorName, $debtorAccount,
                $creditorName, $creditorAccount,
                $remittance ? substr($remittance, 0, 140) : null,
                $chargeBearer,
                $txnId,
            ],
        );
    }

    /**
     * Ensure ISO 20022 columns exist on the transactions table.
     */
    private function ensureIso20022Schema(): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }

        try {
            $cols = $this->db->fetchAll("SHOW COLUMNS FROM transactions LIKE 'end_to_end_id'");
            if (empty($cols)) {
                $this->db->query(
                    "ALTER TABLE transactions
                        ADD COLUMN `end_to_end_id` VARCHAR(35) DEFAULT NULL AFTER `reference_number`,
                        ADD COLUMN `instruction_id` VARCHAR(35) DEFAULT NULL AFTER `end_to_end_id`,
                        ADD COLUMN `purpose_code` VARCHAR(10) DEFAULT NULL AFTER `instruction_id`,
                        ADD COLUMN `debtor_name` VARCHAR(140) DEFAULT NULL AFTER `purpose_code`,
                        ADD COLUMN `debtor_account` VARCHAR(34) DEFAULT NULL AFTER `debtor_name`,
                        ADD COLUMN `debtor_agent_bic` VARCHAR(11) DEFAULT NULL AFTER `debtor_account`,
                        ADD COLUMN `creditor_name` VARCHAR(140) DEFAULT NULL AFTER `debtor_agent_bic`,
                        ADD COLUMN `creditor_account` VARCHAR(34) DEFAULT NULL AFTER `creditor_name`,
                        ADD COLUMN `creditor_agent_bic` VARCHAR(11) DEFAULT NULL AFTER `creditor_account`,
                        ADD COLUMN `remittance_info` VARCHAR(140) DEFAULT NULL AFTER `creditor_agent_bic`,
                        ADD COLUMN `charge_bearer` ENUM('DEBT','CRED','SHAR','SLEV') DEFAULT NULL AFTER `remittance_info`,
                        ADD COLUMN `settlement_date` DATE DEFAULT NULL AFTER `charge_bearer`,
                        ADD COLUMN `iso_status_code` VARCHAR(10) DEFAULT NULL AFTER `settlement_date`,
                        ADD INDEX `idx_transactions_e2e` (`end_to_end_id`)"
                );
            }
        } catch (\Throwable $e) {
            error_log('ISO 20022 schema migration note: ' . $e->getMessage());
        }

        $checked = true;
    }

    private function generateUuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
