<?php

namespace App\Services\Finance;

use App\Models\ExpensePayment;
use App\Models\FinanceAccount;
use App\Models\FinanceAuditLog;
use App\Models\Partner;
use App\Models\PartnerExpense;
use App\Models\PartnerTransaction;
use App\Models\PartnerTransactionPayment;
use App\Models\PartnerTransactionType;
use App\Models\User;
use App\Support\IndianFormat;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * One centralized workflow for contributions, withdrawals and reimbursements.
 *
 * All identity, numbering, approval and payment rules live here; controllers
 * only validate input and present output. Writes are confined to the three
 * partner transaction tables plus the existing finance audit log. No ledger
 * entries are posted by this service.
 */
final class PartnerTransactionService
{
    public const TYPE_CONTRIBUTION = 'CONTRIBUTION';
    public const TYPE_WITHDRAWAL = 'WITHDRAWAL';
    public const TYPE_REIMBURSEMENT = 'REIMBURSEMENT';

    public const STATUS_PENDING = 'PENDING';
    public const STATUS_APPROVED = 'APPROVED';
    public const STATUS_REJECTED = 'REJECTED';
    public const STATUS_PARTIALLY_PAID = 'PARTIALLY_PAID';
    public const STATUS_COMPLETED = 'COMPLETED';

    public const PAYMENT_METHODS = ['CASH', 'BANK', 'UPI', 'CARD', 'OTHER'];

    public const AUDIT_CREATED = 'PARTNER_TRANSACTION_CREATED';
    public const AUDIT_APPROVED = 'PARTNER_WITHDRAWAL_APPROVED';
    public const AUDIT_REJECTED = 'PARTNER_WITHDRAWAL_REJECTED';
    public const AUDIT_PAYMENT = 'PARTNER_TRANSACTION_PAYMENT_RECORDED';
    public const AUDIT_REIMBURSEMENT_CANCELLED = 'PARTNER_REIMBURSEMENT_PAYMENT_CANCELLED';

    public function __construct(
        private readonly FinanceAuditService $audit,
        private readonly PartnerExpenseApprovalService $approval
    ) {
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, PartnerTransactionType> */
    public function activeTypes()
    {
        return PartnerTransactionType::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['id', 'code', 'name', 'direction']);
    }

    public function typeByCode(string $code): PartnerTransactionType
    {
        $type = PartnerTransactionType::query()
            ->where('code', $code)
            ->where('is_active', true)
            ->first();

        if ($type === null) {
            $this->fail("The partner transaction type '{$code}' is not active.", 'transaction_type');
        }

        return $type;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{transactions: LengthAwarePaginator, summary: array<string, mixed>}
     */
    public function index(array $filters, ?User $actor = null): array
    {
        $query = $this->filteredQuery($filters);

        $transactions = (clone $query)
            ->orderByDesc('transaction_date')
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 20))
            ->withQueryString();

        // Summary uses the same filters but ignores pagination. Totals are
        // derived from parent amounts only, so payments are never double counted.
        // Load complete rows so the eager-loaded transaction type (needed by
        // summarize) is not dropped by a narrow column selection.
        $summary = $this->summarize((clone $query)->get());

        return [
            'transactions' => $transactions,
            'summary' => $summary,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function partnerHistory(array $filters, ?User $actor = null): array
    {
        $partnerId = isset($filters['partner_id']) ? (int) $filters['partner_id'] : null;
        $historyFilters = $filters;

        $query = $this->filteredQuery($historyFilters);
        if ($partnerId !== null) {
            $query->where('partner_id', $partnerId);
        }

        $transactions = (clone $query)
            ->orderByDesc('transaction_date')
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 20))
            ->withQueryString();

        $partners = Partner::query()
            ->when($partnerId !== null, fn (Builder $q) => $q->whereKey($partnerId))
            ->orderBy('name')
            ->get(['id', 'name', 'phone'])
            ->map(function (Partner $partner) use ($historyFilters) {
                // Apply the same date/search filters to each partner's totals.
                $rows = $this->filteredQuery($historyFilters)
                    ->where('partner_id', $partner->id)
                    ->get();

                $totals = [
                    'contribution' => 0,
                    'withdrawal' => 0,
                    'reimbursement' => 0,
                    'received' => 0,
                    'paid' => 0,
                    'outstanding' => 0,
                ];

                foreach ($rows as $row) {
                    $amount = Money::toMinor($row->amount);
                    $paid = Money::toMinor($row->payments()->sum('amount'));
                    $code = $row->transactionType?->code;

                    if ($code === self::TYPE_CONTRIBUTION) {
                        $totals['contribution'] += $amount;
                        $totals['received'] += $paid;
                    } elseif ($code === self::TYPE_WITHDRAWAL || $code === self::TYPE_REIMBURSEMENT) {
                        $key = $code === self::TYPE_WITHDRAWAL ? 'withdrawal' : 'reimbursement';
                        $totals[$key] += $amount;
                        $totals['paid'] += $paid;
                    }

                    if ($row->status !== self::STATUS_REJECTED && $row->status !== self::STATUS_COMPLETED) {
                        $totals['outstanding'] += max(0, $amount - $paid);
                    }
                }

                return [
                    'id' => $partner->id,
                    'name' => $partner->name,
                    'phone' => $partner->phone,
                    'totals' => array_map(fn (int $minor) => Money::fromMinor($minor), $totals),
                ];
            })
            ->all();

        return [
            'partners' => $partners,
            'transactions' => $transactions,
            'summary' => $this->summarize((clone $query)->get()),
        ];
    }

    /**
     * Partner-wise reimbursement totals from original partner-paid expenses.
     *
     * Total is the sum of valid partner-paid expense_payments rows joined to
     * approved expenses. expenses.amount is never used as the partner total.
     * Settled is a separate aggregate of partner_transaction_payments, so the
     * two payment sources are never joined in a way that multiplies amounts.
     *
     * Every active partner is returned, including partners with no eligible
     * expenses, so the page always shows the complete partner-level position.
     *
     * @return array{partners: array<int, array<string, mixed>>, summary: array<string, string>}
     */
    public function reimbursementSummary(): array
    {
        $eligible = $this->eligibleReimbursementPaymentsQuery()
            ->selectRaw('expense_payments.partner_id as partner_id, SUM(expense_payments.amount) as total_amount')
            ->groupBy('expense_payments.partner_id')
            ->pluck('total_amount', 'partner_id')
            ->all();

        $settled = $this->settledReimbursementPaymentsQuery()
            ->selectRaw('partner_transactions.partner_id as partner_id, SUM(partner_transaction_payments.amount) as paid_amount')
            ->groupBy('partner_transactions.partner_id')
            ->pluck('paid_amount', 'partner_id')
            ->all();

        $totalEligibleMinor = 0;
        $totalReimbursedMinor = 0;
        $totalOutstandingMinor = 0;

        $partners = Partner::query()
            ->where('status', Partner::STATUS_ACTIVE)
            ->orderBy('name')
            ->get(['id', 'name', 'phone'])
            ->map(function (Partner $partner) use ($eligible, $settled, &$totalEligibleMinor, &$totalReimbursedMinor, &$totalOutstandingMinor): array {
                $partnerId = (int) $partner->id;
                $eligibleMinor = Money::toMinor($eligible[$partnerId] ?? 0);
                $reimbursedMinor = Money::toMinor($settled[$partnerId] ?? 0);
                $outstandingMinor = max(0, $eligibleMinor - $reimbursedMinor);

                $totalEligibleMinor += $eligibleMinor;
                $totalReimbursedMinor += $reimbursedMinor;
                $totalOutstandingMinor += $outstandingMinor;

                return [
                    'id' => $partnerId,
                    'name' => $partner->name,
                    'phone' => $partner->phone,
                    'totalEligibleAmount' => Money::fromMinor($eligibleMinor),
                    'totalReimbursedAmount' => Money::fromMinor($reimbursedMinor),
                    'outstandingReimbursement' => Money::fromMinor($outstandingMinor),
                    // Compatibility aliases for callers still using the older
                    // reimbursement-summary field names.
                    'totalReimbursements' => Money::fromMinor($eligibleMinor),
                    'settledReimbursements' => Money::fromMinor($reimbursedMinor),
                ];
            })
            ->all();

        return [
            'partners' => $partners,
            'summary' => [
                'totalEligibleAmount' => Money::fromMinor($totalEligibleMinor),
                'totalReimbursedAmount' => Money::fromMinor($totalReimbursedMinor),
                'outstandingReimbursement' => Money::fromMinor($totalOutstandingMinor),
                'totalReimbursements' => Money::fromMinor($totalEligibleMinor),
                'settledReimbursements' => Money::fromMinor($totalReimbursedMinor),
            ],
        ];
    }

    /**
     * Paginated reimbursement payment history (PTP rows), with partner and
     * payment-date filters. Cancelled parents remain visible as history.
     *
     * @param  array<string, mixed>  $filters
     */
    public function reimbursementPayments(array $filters): LengthAwarePaginator
    {
        $query = PartnerTransactionPayment::query()
            ->join('partner_transactions', 'partner_transactions.id', '=', 'partner_transaction_payments.partner_transaction_id')
            ->join('partner_transaction_types', 'partner_transaction_types.id', '=', 'partner_transactions.transaction_type_id')
            ->join('partners', 'partners.id', '=', 'partner_transactions.partner_id')
            ->leftJoin('finance_accounts', 'finance_accounts.id', '=', 'partner_transaction_payments.account_id')
            ->where('partner_transaction_types.code', self::TYPE_REIMBURSEMENT)
            ->select([
                'partner_transaction_payments.id',
                'partner_transaction_payments.payment_number',
                'partner_transaction_payments.payment_date',
                'partner_transaction_payments.amount',
                'partner_transaction_payments.payment_method',
                'partner_transaction_payments.account_id',
                'partner_transaction_payments.transaction_reference',
                'partner_transactions.id as transaction_id',
                'partner_transactions.partner_id',
                'partner_transactions.status as transaction_status',
                'partners.name as partner_name',
                'finance_accounts.name as account_name',
            ])
            ->selectRaw(
                '(SELECT COUNT(*) FROM partner_transaction_payments sibling '
                .'WHERE sibling.partner_transaction_id = partner_transactions.id) as parent_payment_count'
            );

        if (! empty($filters['partner_id'])) {
            $query->where('partner_transactions.partner_id', (int) $filters['partner_id']);
        }
        if (! empty($filters['from'])) {
            $query->whereDate('partner_transaction_payments.payment_date', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('partner_transaction_payments.payment_date', '<=', $filters['to']);
        }
        if (! empty($filters['payment_number'])) {
            $query->where(
                'partner_transaction_payments.payment_number',
                'like',
                '%'.trim((string) $filters['payment_number']).'%'
            );
        }

        $payments = $query
            ->orderByDesc('partner_transaction_payments.payment_date')
            ->orderByDesc('partner_transaction_payments.id')
            ->paginate((int) ($filters['per_page'] ?? 20))
            ->withQueryString();

        $payments->getCollection()->transform(
            fn (PartnerTransactionPayment $payment) => $this->presentReimbursementPayment($payment)
        );

        return $payments;
    }

    /**
     * Cancel one reimbursement payment. The payment row is retained; the
     * existing parent transaction status becomes REJECTED and an audit entry
     * records the reason. New reimbursements always have one payment per
     * parent, so this cancels exactly the selected PTP row.
     *
     * @return array<string, mixed>
     */
    public function cancelReimbursementPayment(
        PartnerTransactionPayment $payment,
        string $reason,
        User $actor
    ): array {
        $reason = trim($reason);
        if ($reason === '') {
            $this->fail('A cancellation reason is required.', 'reason');
        }

        return DB::transaction(function () use ($payment, $reason, $actor): array {
            $partnerId = (int) PartnerTransaction::query()
                ->whereKey($payment->partner_transaction_id)
                ->value('partner_id');

            $partner = Partner::query()->whereKey($partnerId)->lockForUpdate()->first();
            if ($partner === null) {
                $this->fail('The partner for this reimbursement could not be found.', 'payment');
            }

            $lockedPayment = PartnerTransactionPayment::query()
                ->whereKey($payment->id)
                ->lockForUpdate()
                ->first();
            if ($lockedPayment === null) {
                $this->fail('The reimbursement payment could not be found.', 'payment');
            }

            $transaction = PartnerTransaction::query()
                ->with('transactionType:id,code')
                ->whereKey($lockedPayment->partner_transaction_id)
                ->lockForUpdate()
                ->first();

            if ($transaction === null || ! $this->isType($transaction, self::TYPE_REIMBURSEMENT)) {
                $this->fail('Only reimbursement payments can be cancelled here.', 'payment');
            }
            if ($transaction->status === self::STATUS_REJECTED) {
                $this->fail('This reimbursement payment has already been cancelled.', 'payment');
            }

            $paymentCount = PartnerTransactionPayment::query()
                ->where('partner_transaction_id', $transaction->id)
                ->count();

            if ($paymentCount !== 1) {
                $this->fail(
                    'This reimbursement has multiple payment records and cannot be cancelled individually under the existing payment schema.',
                    'payment'
                );
            }

            $before = ['status' => $transaction->status];
            $transaction->update(['status' => self::STATUS_REJECTED]);

            $this->audit->record(
                self::AUDIT_REIMBURSEMENT_CANCELLED,
                'partner_transaction',
                $transaction->id,
                $actor,
                $before,
                [
                    'status' => self::STATUS_REJECTED,
                    'partner_id' => (int) $transaction->partner_id,
                    'payment_id' => (int) $lockedPayment->id,
                    'payment_number' => $lockedPayment->payment_number,
                    'amount' => Money::fromMinor(Money::toMinor($lockedPayment->amount)),
                ],
                $reason
            );

            return [
                'id' => (int) $lockedPayment->id,
                'paymentNumber' => $lockedPayment->payment_number,
                'status' => 'CANCELLED',
                'cancellationReason' => $reason,
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function presentReimbursementPayment(PartnerTransactionPayment $payment): array
    {
        $cancelled = $payment->transaction_status === self::STATUS_REJECTED;

        return [
            'id' => (int) $payment->id,
            'paymentNumber' => $payment->payment_number,
            'partnerId' => (int) $payment->partner_id,
            'partnerName' => $payment->partner_name,
            'paymentDate' => $payment->payment_date?->toDateString(),
            'amount' => Money::fromMinor(Money::toMinor($payment->amount)),
            'paymentMethod' => $payment->payment_method,
            'accountId' => $payment->account_id === null ? null : (int) $payment->account_id,
            'accountName' => $payment->account_name,
            'transactionReference' => $payment->transaction_reference,
            'status' => $cancelled ? 'CANCELLED' : $payment->transaction_status,
            'canCancel' => ! $cancelled && (int) $payment->parent_payment_count === 1,
        ];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, PartnerTransaction>  $rows
     * @return array<string, mixed>
     */
    private function summarize($rows): array
    {
        $contributions = 0;
        $withdrawals = 0;
        $reimbursements = 0;
        $pending = 0;

        foreach ($rows as $row) {
            $row->loadMissing('transactionType:id,code');
            $amount = Money::toMinor($row->amount);

            $key = match ($row->transactionType?->code) {
                self::TYPE_CONTRIBUTION => 'contributions',
                self::TYPE_WITHDRAWAL => 'withdrawals',
                self::TYPE_REIMBURSEMENT => 'reimbursements',
                default => null,
            };

            if ($key !== null) {
                $$key += $amount;
            }

            if (! in_array($row->status, [self::STATUS_COMPLETED, self::STATUS_REJECTED], true)) {
                $pending++;
            }
        }

        return [
            'totalContributions' => Money::fromMinor($contributions),
            'totalWithdrawals' => Money::fromMinor($withdrawals),
            'totalReimbursements' => Money::fromMinor($reimbursements),
            'pendingTransactions' => $pending,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function filteredQuery(array $filters): Builder
    {
        $query = PartnerTransaction::query()
            ->with([
                'partner:id,name,phone',
                'transactionType:id,code,name,direction',
                'expense:id,expense_number,description,amount',
                'creator:id,name',
            ])
            ->withSum('payments as paid_amount', 'amount')
            ->withCount('payments');

        if (! empty($filters['type'])) {
            $query->whereHas('transactionType', fn (Builder $q) => $q->where('code', $filters['type']));
        }

        if (! empty($filters['partner_id'])) {
            $query->where('partner_id', (int) $filters['partner_id']);
        }

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['from'])) {
            $query->whereDate('transaction_date', '>=', $filters['from']);
        }

        if (! empty($filters['to'])) {
            $query->whereDate('transaction_date', '<=', $filters['to']);
        }

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function (Builder $q) use ($search): void {
                $q->where('transaction_number', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhereHas('partner', fn (Builder $p) => $p->where('name', 'like', "%{$search}%"));
            });
        }

        return $query;
    }

    /**
     * @return array<string, mixed>
     */
    public function present(PartnerTransaction $transaction, ?User $actor = null): array
    {
        $transaction->loadMissing([
            'partner:id,name,phone',
            'transactionType:id,code,name,direction',
            'expense:id,expense_number,description,amount',
            'creator:id,name',
        ]);

        $amount = Money::toMinor($transaction->amount);
        $paid = Money::toMinor($transaction->paid_amount ?? $transaction->payments()->sum('amount'));

        return [
            'id' => $transaction->id,
            'transactionNumber' => $transaction->transaction_number,
            'transactionDate' => $transaction->transaction_date?->toDateString(),
            'partnerId' => (int) $transaction->partner_id,
            'partnerName' => $transaction->partner?->name,
            'partnerPhone' => $transaction->partner?->phone,
            'type' => $transaction->transactionType?->code,
            'typeName' => $transaction->transactionType?->name,
            'direction' => $transaction->transactionType?->direction,
            'expenseId' => $transaction->expense_id === null ? null : (int) $transaction->expense_id,
            'expenseNumber' => $transaction->expense?->expense_number,
            'expenseDescription' => $transaction->expense?->description,
            'amount' => Money::fromMinor($amount),
            'paidAmount' => Money::fromMinor($paid),
            'outstandingAmount' => Money::fromMinor(max(0, $amount - $paid)),
            'paymentCount' => (int) ($transaction->payments_count ?? $transaction->payments()->count()),
            'status' => $transaction->status,
            'description' => $transaction->description,
            'createdBy' => $transaction->creator?->name,
            'createdAt' => $transaction->created_at?->toIso8601String(),
            'canApprove' => $this->canApprove($transaction, $actor),
            'canRecordPayment' => $this->canRecordPayment($transaction),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(PartnerTransaction $transaction, ?User $actor = null): array
    {
        $data = $this->present($transaction, $actor);
        $data['payments'] = $transaction->payments()
            ->with('account:id,name,type')
            ->orderBy('payment_date')
            ->orderBy('id')
            ->get()
            ->map(fn (PartnerTransactionPayment $payment) => $this->presentPayment($payment))
            ->all();

        $audit = FinanceAuditLog::query()
            ->where('entity_type', 'partner_transaction')
            ->where('entity_id', $transaction->id)
            ->whereIn('action', [self::AUDIT_APPROVED, self::AUDIT_REJECTED])
            ->with('actor:id,name')
            ->orderByDesc('id')
            ->first();

        $data['approval'] = $audit === null ? null : [
            'action' => $audit->action,
            'actor' => $audit->actor?->name,
            'reason' => $audit->reason,
            'at' => $audit->created_at?->toIso8601String(),
        ];

        return $data;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function payments(PartnerTransaction $transaction): array
    {
        return $transaction->payments()
            ->with('account:id,name,type')
            ->orderBy('payment_date')
            ->orderBy('id')
            ->get()
            ->map(fn (PartnerTransactionPayment $payment) => $this->presentPayment($payment))
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function presentPayment(PartnerTransactionPayment $payment): array
    {
        return [
            'id' => $payment->id,
            'paymentNumber' => $payment->payment_number,
            'paymentDate' => $payment->payment_date?->toDateString(),
            'amount' => Money::fromMinor(Money::toMinor($payment->amount)),
            'paymentMethod' => $payment->payment_method,
            'accountId' => $payment->account_id === null ? null : (int) $payment->account_id,
            'accountName' => $payment->account?->name,
            'transactionReference' => $payment->transaction_reference,
            'createdAt' => $payment->created_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createContribution(array $data, User $actor): PartnerTransaction
    {
        $amountMinor = $this->positiveAmount($data['amount'] ?? null, 'amount');
        $partner = $this->activePartner((int) ($data['partner_id'] ?? 0));
        $type = $this->typeByCode(self::TYPE_CONTRIBUTION);
        $date = $this->date($data['transaction_date'] ?? null);

        return DB::transaction(function () use ($data, $actor, $partner, $type, $amountMinor, $date): PartnerTransaction {
            $transaction = $this->createTransaction([
                'partner_id' => $partner->id,
                'transaction_type_id' => $type->id,
                'transaction_date' => $date,
                'amount' => Money::fromMinor($amountMinor),
                'description' => $this->nullableString($data['description'] ?? null, 255),
                'status' => self::STATUS_PENDING,
                'created_by' => $actor->id,
            ]);

            if ($this->hasPaymentData($data)) {
                $paymentAmount = $data['payment_amount'] ?? null;
                $paymentMinor = $paymentAmount === null || $paymentAmount === ''
                    ? $amountMinor
                    : $this->positiveAmount($paymentAmount, 'payment_amount');

                $this->createPayment($transaction, $data, $paymentMinor, $actor, $amountMinor);
                $this->syncStatus($transaction);
            }

            $this->audit->record(
                self::AUDIT_CREATED,
                'partner_transaction',
                $transaction->id,
                $actor,
                null,
                ['type' => self::TYPE_CONTRIBUTION, 'amount' => Money::fromMinor($amountMinor)]
            );

            return $transaction->load([
                'partner:id,name,phone',
                'transactionType:id,code,name,direction',
                'payments',
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createWithdrawal(array $data, User $actor): PartnerTransaction
    {
        $amountMinor = $this->positiveAmount($data['amount'] ?? null, 'amount');
        $partner = $this->activePartner((int) ($data['partner_id'] ?? 0));
        $type = $this->typeByCode(self::TYPE_WITHDRAWAL);
        $date = $this->date($data['transaction_date'] ?? null);

        return DB::transaction(function () use ($data, $actor, $partner, $type, $amountMinor, $date): PartnerTransaction {
            $transaction = $this->createTransaction([
                'partner_id' => $partner->id,
                'transaction_type_id' => $type->id,
                'transaction_date' => $date,
                'amount' => Money::fromMinor($amountMinor),
                'description' => $this->nullableString($data['description'] ?? null, 255),
                'status' => self::STATUS_PENDING,
                'created_by' => $actor->id,
            ]);

            $this->audit->record(
                self::AUDIT_CREATED,
                'partner_transaction',
                $transaction->id,
                $actor,
                null,
                ['type' => self::TYPE_WITHDRAWAL, 'amount' => Money::fromMinor($amountMinor)]
            );

            return $transaction->load([
                'partner:id,name,phone',
                'transactionType:id,code,name,direction',
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createReimbursement(array $data, User $actor): PartnerTransaction
    {
        $amountMinor = $this->positiveAmount($data['amount'] ?? null, 'amount');
        $date = $this->date($data['transaction_date'] ?? null);
        $paymentDate = $this->date($data['payment_date'] ?? $date);
        $requestId = $this->nullableString($data['request_id'] ?? null, 100);
        $partner = $this->activePartner((int) ($data['partner_id'] ?? 0));
        $type = $this->typeByCode(self::TYPE_REIMBURSEMENT);

        return DB::transaction(function () use (
            $data,
            $actor,
            $partner,
            $type,
            $amountMinor,
            $date,
            $paymentDate,
            $requestId
        ): PartnerTransaction {
            // Serializes every reimbursement for the same partner. The lock is
            // held while the outstanding balance is recalculated and the parent
            // plus payment are inserted, preventing concurrent overpayment.
            $lockedPartner = Partner::query()
                ->whereKey($partner->id)
                ->where('status', Partner::STATUS_ACTIVE)
                ->lockForUpdate()
                ->first();

            if ($lockedPartner === null) {
                $this->fail('The selected partner does not exist or is inactive.', 'partner_id');
            }

            $eligibleMinor = $this->reimbursementEligibleMinor((int) $lockedPartner->id);
            $settledMinor = $this->reimbursementSettledMinor((int) $lockedPartner->id);
            $outstandingMinor = max(0, $eligibleMinor - $settledMinor);

            if ($outstandingMinor <= 0) {
                $this->fail('This partner has no outstanding reimbursement balance.', 'amount');
            }
            if ($amountMinor > $outstandingMinor) {
                $this->fail('Reimbursement amount cannot exceed the outstanding reimbursement balance.', 'amount');
            }

            if ($requestId !== null && FinanceAuditLog::query()
                ->where('action', self::AUDIT_CREATED)
                ->where('entity_type', 'partner_transaction')
                ->where('actor_id', $actor->id)
                ->where('after->request_id', $requestId)
                ->exists()) {
                $this->fail('This reimbursement has already been submitted.', 'request_id');
            }

            $transaction = $this->createTransaction([
                'partner_id' => $lockedPartner->id,
                'transaction_type_id' => $type->id,
                'expense_id' => null,
                'transaction_date' => $date,
                'amount' => Money::fromMinor($amountMinor),
                'description' => $this->nullableString($data['description'] ?? null, 255),
                'status' => self::STATUS_PENDING,
                'created_by' => $actor->id,
            ]);

            $payment = $this->createPayment(
                $transaction,
                array_merge($data, ['payment_date' => $paymentDate]),
                $amountMinor,
                $actor,
                $outstandingMinor
            );
            $this->syncStatus($transaction);

            $this->audit->record(
                self::AUDIT_CREATED,
                'partner_transaction',
                $transaction->id,
                $actor,
                null,
                [
                    'type' => self::TYPE_REIMBURSEMENT,
                    'partner_id' => (int) $lockedPartner->id,
                    'amount' => Money::fromMinor($amountMinor),
                    'payment_id' => (int) $payment->id,
                    'payment_number' => $payment->payment_number,
                    'outstanding_before' => Money::fromMinor($outstandingMinor),
                    'outstanding_after' => Money::fromMinor(max(0, $outstandingMinor - $amountMinor)),
                    'request_id' => $requestId,
                ]
            );

            return $transaction->load([
                'partner:id,name,phone',
                'transactionType:id,code,name,direction',
                'payments.account:id,name,type',
            ]);
        });
    }

    public function approve(PartnerTransaction $transaction, User $actor, ?string $comment = null): PartnerTransaction
    {
        return DB::transaction(function () use ($transaction, $actor, $comment): PartnerTransaction {
            $locked = $this->lockTransaction($transaction);
            $this->assertWithdrawal($locked);

            if ($locked->status !== self::STATUS_PENDING) {
                $this->fail('Only a pending withdrawal can be approved.', 'status');
            }

            $partner = $this->approval->linkedActivePartner($actor);
            if ($partner === null) {
                $this->fail(
                    'Only an active partner whose registered phone matches this login can approve withdrawals.',
                    'approval'
                );
            }
            $this->assertWithdrawalApprover($locked, $partner);

            $before = ['status' => $locked->status];
            $locked->update(['status' => self::STATUS_APPROVED]);

            $this->audit->record(
                self::AUDIT_APPROVED,
                'partner_transaction',
                $locked->id,
                $actor,
                $before,
                ['status' => self::STATUS_APPROVED, 'approver_partner_id' => $partner->id],
                $this->nullableString($comment, 1000)
            );

            return $locked->refresh()->load([
                'partner:id,name,phone',
                'transactionType:id,code,name,direction',
            ]);
        });
    }

    public function reject(PartnerTransaction $transaction, User $actor, string $reason): PartnerTransaction
    {
        return DB::transaction(function () use ($transaction, $actor, $reason): PartnerTransaction {
            $locked = $this->lockTransaction($transaction);
            $this->assertWithdrawal($locked);

            if ($locked->status !== self::STATUS_PENDING) {
                $this->fail('Only a pending withdrawal can be rejected.', 'status');
            }

            $partner = $this->approval->linkedActivePartner($actor);
            if ($partner === null) {
                $this->fail(
                    'Only an active partner whose registered phone matches this login can reject withdrawals.',
                    'approval'
                );
            }
            $this->assertWithdrawalApprover($locked, $partner);

            $before = ['status' => $locked->status];
            $locked->update(['status' => self::STATUS_REJECTED]);

            $this->audit->record(
                self::AUDIT_REJECTED,
                'partner_transaction',
                $locked->id,
                $actor,
                $before,
                ['status' => self::STATUS_REJECTED, 'approver_partner_id' => $partner->id],
                $reason
            );

            return $locked->refresh()->load([
                'partner:id,name,phone',
                'transactionType:id,code,name,direction',
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function recordPayment(PartnerTransaction $transaction, array $data, User $actor): PartnerTransactionPayment
    {
        return DB::transaction(function () use ($transaction, $data, $actor): PartnerTransactionPayment {
            $locked = $this->lockTransaction($transaction);
            $this->assertCanRecordPayment($locked);

            $amountMinor = $this->positiveAmount($data['amount'] ?? null, 'amount');
            $transactionMinor = Money::toMinor($locked->amount);
            $paidMinor = Money::toMinor($locked->payments()->sum('amount'));
            $outstanding = max(0, $transactionMinor - $paidMinor);

            if ($amountMinor > $outstanding) {
                $this->fail('Payment amount cannot exceed the outstanding amount.', 'amount');
            }

            if ($locked->expense_id !== null && $this->isType($locked, self::TYPE_REIMBURSEMENT)) {
                // Lock the original expense so concurrent reimbursement
                // payments cannot collectively exceed the approved amount.
                $expense = PartnerExpense::query()->whereKey($locked->expense_id)->lockForUpdate()->first();
                if ($expense === null) {
                    $this->fail('The original partner expense could not be found.', 'expense_id');
                }

                $eligible = Money::toMinor($expense->amount);
                $reimbursed = $this->expensePaymentsMinor((int) $locked->expense_id)
                    + $this->reimbursementPaidMinor((int) $locked->expense_id);

                if ($reimbursed + $amountMinor > $eligible) {
                    $this->fail('This expense has already been reimbursed in full.', 'amount');
                }
            }

            $payment = $this->createPayment($locked, $data, $amountMinor, $actor, $outstanding);

            $this->syncStatus($locked);

            $this->audit->record(
                self::AUDIT_PAYMENT,
                'partner_transaction',
                $locked->id,
                $actor,
                ['paidAmount' => Money::fromMinor($paidMinor)],
                ['paidAmount' => Money::fromMinor($paidMinor + $amountMinor)]
            );

            return $payment->load('account:id,name,type');
        });
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function eligibleExpenses(array $filters): LengthAwarePaginator
    {
        $query = PartnerExpense::query()
            ->with('partner:id,name,phone')
            ->whereIn('status', PartnerExpense::RECOGNIZED_STATUSES)
            ->orderByDesc('expense_date')
            ->orderByDesc('id');

        if (! empty($filters['partner_id'])) {
            $query->where('partner_id', (int) $filters['partner_id']);
        }

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function (Builder $q) use ($search): void {
                $q->where('expense_number', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        $eligible = $query->get()->filter(fn (PartnerExpense $expense) => $expense->isPartnerFunded())->values();

        $items = $eligible->map(function (PartnerExpense $expense) {
            $total = Money::toMinor($expense->amount);
            $expensePayments = $this->expensePaymentsMinor((int) $expense->id);
            $partnerPayments = $this->reimbursementPaidMinor((int) $expense->id);
            $already = $expensePayments + $partnerPayments;
            $available = max(0, $total - $expensePayments - $this->reimbursementCommittedMinor((int) $expense->id));

            return [
                'id' => $expense->id,
                'expenseNumber' => $expense->expense_number,
                'expenseDate' => $expense->expense_date?->toDateString(),
                'partnerId' => (int) $expense->partner_id,
                'partnerName' => $expense->partner?->name,
                'description' => $expense->description,
                'status' => $expense->status,
                'eligibleAmount' => Money::fromMinor($total),
                'alreadyReimbursedAmount' => Money::fromMinor($already),
                'outstandingAmount' => Money::fromMinor(max(0, $total - $already)),
                'availableAmount' => Money::fromMinor($available),
            ];
        })->all();

        $perPage = (int) ($filters['per_page'] ?? 20);
        $page = (int) ($filters['page'] ?? 1);

        return new Paginator(
            array_slice($items, ($page - 1) * $perPage, $perPage),
            count($items),
            $perPage,
            $page
        );
    }

    public function canApprove(PartnerTransaction $transaction, ?User $actor): bool
    {
        if ($actor === null || ! $this->isType($transaction, self::TYPE_WITHDRAWAL)
            || $transaction->status !== self::STATUS_PENDING) {
            return false;
        }

        try {
            $partner = $this->approval->linkedActivePartner($actor);
            if ($partner === null) {
                return false;
            }
            $this->assertWithdrawalApprover($transaction, $partner);

            return true;
        } catch (ValidationException) {
            return false;
        }
    }

    public function canRecordPayment(PartnerTransaction $transaction): bool
    {
        if ($this->isType($transaction, self::TYPE_REIMBURSEMENT)) {
            return false;
        }

        if (in_array($transaction->status, [self::STATUS_COMPLETED, self::STATUS_REJECTED], true)) {
            return false;
        }

        return ! $this->isType($transaction, self::TYPE_WITHDRAWAL)
            || in_array($transaction->status, [self::STATUS_APPROVED, self::STATUS_PARTIALLY_PAID], true);
    }

    private function assertWithdrawalApprover(PartnerTransaction $transaction, Partner $actorPartner): void
    {
        $submitter = $transaction->relationLoaded('partner')
            ? $transaction->partner
            : Partner::query()->find($transaction->partner_id);

        if ($submitter === null) {
            $this->fail('The partner for this withdrawal could not be found.', 'approval');
        }

        if ((int) $actorPartner->id === (int) $submitter->id) {
            $this->fail('The requesting partner cannot approve their own withdrawal.', 'approval');
        }

        $expected = $this->approval->otherActivePartner($submitter);
        if ($expected === null) {
            $this->fail('Withdrawals require exactly one other active partner to review them.', 'approval');
        }
        if ((int) $expected->id !== (int) $actorPartner->id) {
            $this->fail('Only the other active partner can approve or reject this withdrawal.', 'approval');
        }
    }

    private function assertWithdrawal(PartnerTransaction $transaction): void
    {
        if (! $this->isType($transaction, self::TYPE_WITHDRAWAL)) {
            $this->fail('Only withdrawal transactions use approval.', 'transaction');
        }
    }

    private function assertCanRecordPayment(PartnerTransaction $transaction): void
    {
        if ($transaction->status === self::STATUS_REJECTED) {
            $this->fail('Payments cannot be recorded against a rejected transaction.', 'status');
        }
        if ($transaction->status === self::STATUS_COMPLETED) {
            $this->fail('This transaction has already been fully paid.', 'status');
        }
        if ($this->isType($transaction, self::TYPE_REIMBURSEMENT)) {
            $this->fail('Record each reimbursement as a new reimbursement instead of adding a payment.', 'transaction');
        }
        if ($this->isType($transaction, self::TYPE_WITHDRAWAL)
            && ! in_array($transaction->status, [self::STATUS_APPROVED, self::STATUS_PARTIALLY_PAID], true)) {
            $this->fail('A withdrawal must be approved before payment can be recorded.', 'status');
        }
    }

    private function isType(PartnerTransaction $transaction, string $code): bool
    {
        if ($transaction->relationLoaded('transactionType')) {
            return $transaction->transactionType?->code === $code;
        }

        return PartnerTransactionType::query()
            ->whereKey($transaction->transaction_type_id)
            ->where('code', $code)
            ->exists();
    }

    private function lockTransaction(PartnerTransaction $transaction): PartnerTransaction
    {
        $locked = PartnerTransaction::query()->with('transactionType:id,code,name')
            ->whereKey($transaction->id)
            ->lockForUpdate()
            ->first();

        if ($locked === null) {
            $this->fail('The partner transaction could not be found.', 'transaction');
        }

        return $locked;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createTransaction(array $attributes): PartnerTransaction
    {
        return PartnerTransaction::create($attributes);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function hasPaymentData(array $data): bool
    {
        foreach (['payment_amount', 'payment_date', 'payment_method', 'account_id', 'transaction_reference'] as $key) {
            if (isset($data[$key]) && $data[$key] !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createPayment(
        PartnerTransaction $transaction,
        array $data,
        int $amountMinor,
        User $actor,
        ?int $availableMinor = null
    ): PartnerTransactionPayment {
        $method = strtoupper(trim((string) ($data['payment_method'] ?? '')));
        if ($method === '' || ! in_array($method, self::PAYMENT_METHODS, true)) {
            $this->fail('A valid payment method is required.', 'payment_method');
        }

        $accountId = (int) ($data['account_id'] ?? 0);
        if ($accountId <= 0) {
            $this->fail('A business account is required.', 'account_id');
        }
        if (FinanceAccount::query()->whereKey($accountId)->where('is_active', true)->doesntExist()) {
            $this->fail('The selected business account does not exist or is inactive.', 'account_id');
        }

        if ($availableMinor !== null && $amountMinor > $availableMinor) {
            $this->fail('Payment amount cannot exceed the outstanding amount.', 'amount');
        }

        return PartnerTransactionPayment::create([
            'partner_transaction_id' => $transaction->id,
            'payment_date' => $this->date($data['payment_date'] ?? null),
            'amount' => Money::fromMinor($amountMinor),
            'payment_method' => $method,
            'account_id' => $accountId,
            'transaction_reference' => $this->nullableString($data['transaction_reference'] ?? null, 100),
            'created_by' => $actor->id,
        ]);
    }

    private function syncStatus(PartnerTransaction $transaction): void
    {
        $amount = Money::toMinor($transaction->amount);
        $paid = Money::toMinor($transaction->payments()->sum('amount'));

        if ($paid <= 0) {
            return;
        }

        $status = $paid >= $amount ? self::STATUS_COMPLETED : self::STATUS_PARTIALLY_PAID;
        if ($transaction->status !== $status) {
            $transaction->update(['status' => $status]);
        }
    }

    private function activePartner(int $partnerId): Partner
    {
        $partner = Partner::query()
            ->whereKey($partnerId)
            ->where('status', Partner::STATUS_ACTIVE)
            ->first();

        if ($partner === null) {
            $this->fail('The selected partner does not exist or is inactive.', 'partner_id');
        }

        return $partner;
    }

    private function positiveAmount(mixed $value, string $field): int
    {
        $minor = Money::toMinor($value);
        if ($minor <= 0) {
            $this->fail('The amount must be greater than zero.', $field);
        }

        return $minor;
    }

    private function date(mixed $value): string
    {
        return blank($value) ? IndianFormat::todayIso() : (string) $value;
    }

    private function nullableString(mixed $value, int $max = 1000): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : substr($value, 0, $max);
    }

    private function eligibleReimbursementPaymentsQuery(?int $partnerId = null): Builder
    {
        $query = ExpensePayment::query()
            ->join('expenses', 'expenses.id', '=', 'expense_payments.expense_id')
            ->where('expense_payments.paid_by', ExpensePayment::PAID_BY_PARTNER)
            ->whereNotNull('expense_payments.partner_id')
            ->whereIn('expenses.status', PartnerExpense::RECOGNIZED_STATUSES)
            ->valid();

        if ($partnerId !== null) {
            $query->where('expense_payments.partner_id', $partnerId);
        }

        return $query;
    }

    private function settledReimbursementPaymentsQuery(?int $partnerId = null): Builder
    {
        $query = PartnerTransactionPayment::query()
            ->join('partner_transactions', 'partner_transactions.id', '=', 'partner_transaction_payments.partner_transaction_id')
            ->join('partner_transaction_types', 'partner_transaction_types.id', '=', 'partner_transactions.transaction_type_id')
            ->where('partner_transaction_types.code', self::TYPE_REIMBURSEMENT)
            ->where('partner_transactions.status', '!=', self::STATUS_REJECTED);

        if ($partnerId !== null) {
            $query->where('partner_transactions.partner_id', $partnerId);
        }

        return $query;
    }

    private function reimbursementEligibleMinor(int $partnerId): int
    {
        return Money::toMinor(
            $this->eligibleReimbursementPaymentsQuery($partnerId)->sum('expense_payments.amount')
        );
    }

    private function reimbursementSettledMinor(int $partnerId): int
    {
        return Money::toMinor(
            $this->settledReimbursementPaymentsQuery($partnerId)->sum('partner_transaction_payments.amount')
        );
    }

    private function expensePaymentsMinor(int $expenseId): int
    {
        return Money::toMinor(
            ExpensePayment::valid()->where('expense_id', $expenseId)->sum('amount')
        );
    }

    private function reimbursementPaidMinor(int $expenseId): int
    {
        return Money::toMinor(
            PartnerTransactionPayment::query()
                ->join('partner_transactions', 'partner_transactions.id', '=', 'partner_transaction_payments.partner_transaction_id')
                ->join('partner_transaction_types', 'partner_transaction_types.id', '=', 'partner_transactions.transaction_type_id')
                ->where('partner_transaction_types.code', self::TYPE_REIMBURSEMENT)
                ->where('partner_transactions.expense_id', $expenseId)
                ->sum('partner_transaction_payments.amount')
        );
    }

    private function reimbursementCommittedMinor(int $expenseId): int
    {
        return Money::toMinor(
            PartnerTransaction::query()
                ->join('partner_transaction_types', 'partner_transaction_types.id', '=', 'partner_transactions.transaction_type_id')
                ->where('partner_transaction_types.code', self::TYPE_REIMBURSEMENT)
                ->where('partner_transactions.expense_id', $expenseId)
                ->where('partner_transactions.status', '!=', self::STATUS_REJECTED)
                ->sum('partner_transactions.amount')
        );
    }

    private function reimbursementAvailableMinor(int $expenseId): int
    {
        $total = Money::toMinor(PartnerExpense::query()->whereKey($expenseId)->value('amount') ?: 0);
        $committed = $this->reimbursementCommittedMinor($expenseId);

        return max(0, $total - $this->expensePaymentsMinor($expenseId) - $committed);
    }

    private function fail(string $message, string $field): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
