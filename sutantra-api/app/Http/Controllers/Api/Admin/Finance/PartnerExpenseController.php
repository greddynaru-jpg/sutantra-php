<?php

namespace App\Http\Controllers\Api\Admin\Finance;

use App\Http\Controllers\Controller;
use App\Models\ExpenseCategory;
use App\Models\FinanceAuditLog;
use App\Models\FinanceTransaction;
use App\Models\Partner;
use App\Models\PartnerExpense;
use App\Models\PartnerExpenseAction;
use App\Models\PartnerExpenseSettlement;
use App\Services\Finance\Money;
use App\Services\Finance\PartnerExpenseApprovalService;
use App\Services\Finance\PartnerExpenseImportExportService;
use App\Services\Finance\PartnerExpenseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PartnerExpenseController extends Controller
{
    public function __construct(
        private readonly PartnerExpenseService $expenses,
        private readonly PartnerExpenseApprovalService $approval,
        private readonly PartnerExpenseImportExportService $importExport
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'partner_id' => ['nullable', 'integer', 'exists:partners,id'],
            'status' => ['nullable', 'string', 'max:30'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = PartnerExpense::query()
            ->with([
                'partner:id,name,user_id,status',
                'category:id,name,expense_type',
                'account:id,name',
                'transaction:id,transaction_number',
                'reversalTransaction:id,transaction_number',
                'journalTransactions:id,transaction_number,journal_role,journal_group_id,ledger_account,counter_account,source_reference,amount,status',
                'actions.actor:id,name',
                'settlements.account:id,name',
                'settlements.transaction:id,transaction_number',
                'settlements.reversalTransaction:id,transaction_number',
                'settlements.creator:id,name',
            ]);

        if (isset($data['partner_id']) && $data['partner_id'] !== '') {
            $query->where('partner_id', $data['partner_id']);
        }

        $status = $data['status'] ?? null;
        if ($status !== null && $status !== '') {
            $persistedStatus = match ($status) {
                PartnerExpense::STATUS_DRAFT => PartnerExpense::STATUS_DRAFT,
                PartnerExpense::STATUS_SUBMITTED, PartnerExpense::STATUS_PENDING => PartnerExpense::STATUS_PENDING,
                PartnerExpense::STATUS_APPROVED, PartnerExpense::STATUS_PARTIALLY_SETTLED,
                PartnerExpense::STATUS_SETTLED, PartnerExpense::STATUS_REIMBURSED => PartnerExpense::STATUS_APPROVED,
                PartnerExpense::STATUS_REJECTED, PartnerExpense::STATUS_CANCELLED,
                PartnerExpense::STATUS_REVERSED => PartnerExpense::STATUS_REJECTED,
                default => $status,
            };
            $query->where('expenses.status', $persistedStatus);

            $settledExpression = 'coalesce((select sum(ep.amount) from expense_payments ep '
                .'where ep.expense_id = expenses.id and ep.status = \'APPROVED\' '
                .'and ep.reversal_transaction_id is null), 0)';

            if ($status === PartnerExpense::STATUS_APPROVED) {
                $query->whereRaw($settledExpression.' = 0');
            } elseif ($status === PartnerExpense::STATUS_PARTIALLY_SETTLED) {
                $query->whereRaw($settledExpression.' > 0')
                    ->whereRaw($settledExpression.' < expenses.amount');
            } elseif ($status === PartnerExpense::STATUS_SETTLED) {
                $query->whereRaw($settledExpression.' >= expenses.amount');
            } elseif ($status === PartnerExpense::STATUS_REIMBURSED) {
                $query->whereHas('transaction', static function ($transactionQuery): void {
                    $transactionQuery->where('category', FinanceTransaction::CATEGORY_PARTNER_REIMBURSEMENT);
                });
            } elseif (in_array($status, [PartnerExpense::STATUS_REVERSED, PartnerExpense::STATUS_CANCELLED], true)) {
                $query->whereExists(static function ($subQuery) use ($status): void {
                    $subQuery->select(DB::raw(1))
                        ->from('finance_audit_logs')
                        ->whereColumn('finance_audit_logs.entity_id', 'expenses.id')
                        ->where('finance_audit_logs.entity_type', 'partner_expense_action')
                        ->where('finance_audit_logs.action', strtoupper($status));
                });
            }
        }

        if (isset($data['from'])) {
            $query->whereDate('expense_date', '>=', $data['from']);
        }
        if (isset($data['to'])) {
            $query->whereDate('expense_date', '<=', $data['to']);
        }

        $expenses = $query->orderByDesc('expense_date')
            ->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 20))
            ->withQueryString();

        $actorPartner = $this->approval->linkedActivePartner(Auth::user());

        return response()->json([
            'success' => true,
            'data' => $expenses->through(fn (PartnerExpense $expense): array => $this->payload($expense, $actorPartner))->items(),
            'meta' => [
                'currentPage' => $expenses->currentPage(),
                'lastPage' => $expenses->lastPage(),
                'perPage' => $expenses->perPage(),
                'total' => $expenses->total(),
            ],
        ]);
    }

    public function show(PartnerExpense $expense): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->payload($this->expenses->load($expense)),
        ]);
    }

    /**
     * Active categories used by the expense form, read from expense_categories.
     *
     * The form must see every active category (business and partner), not just
     * partner rows. The optional expense_type filter is kept for callers that
     * need a single type, but it is not applied by default.
     */
    public function expenseCategories(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'expense_type' => ['nullable', 'string', Rule::in(['business', 'partner'])],
        ]);

        $query = ExpenseCategory::query()->where('is_active', true);

        if (! empty($filters['expense_type'])) {
            $query->where('expense_type', $filters['expense_type']);
        }

        $categories = $query
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name', 'expense_type']);

        return response()->json([
            'success' => true,
            'data' => $categories,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            // The form submits the actual category ID. The name remains
            // accepted for older clients and is validated in the service.
            'category_id' => ['nullable', 'integer', 'exists:expense_categories,id', 'required_without:expense_category'],
            'expense_category' => ['nullable', 'string', 'max:100', 'required_without:category_id'],
            'payment_mode' => ['required', 'string', Rule::in(PartnerExpenseService::PAYMENT_MODES)],
            'funded_by' => ['nullable', 'string', Rule::in(PartnerExpense::FUNDED_BY_OPTIONS)],
            'account_id' => ['nullable', 'integer', 'exists:finance_accounts,id'],
            'amount' => ['required', 'regex:/^\d{1,12}(\.\d{1,2})?$/'],
            'expense_date' => ['required', 'date'],
            'description' => ['required', 'string', 'max:255'],
            'vendor_name' => ['nullable', 'string', 'max:150'],
            'reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'bill_attachment' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,gif,webp', 'max:5120'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ]);

        if ($request->hasFile('bill_attachment')) {
            $data['bill_attachment'] = $request->file('bill_attachment');
        }

        $result = $this->expenses->create($data, Auth::user());

        if (! $result['replayed']) {
            // WhatsApp is only the delivery/navigation channel; failures never
            // change the expense status or who may approve it.
            $this->approval->sendApprovalRequest($result['expense']);
        }

        return response()->json([
            'success' => true,
            'message' => $result['replayed']
                ? 'Duplicate request ignored; returning the original expense.'
                : 'Partner expense submitted for review by the other partner.',
            'data' => $this->payload($result['expense']),
            'replayed' => $result['replayed'],
        ], $result['replayed'] ? 200 : 201);
    }

    public function approve(Request $request, PartnerExpense $expense): JsonResponse
    {
        $data = $request->validate([
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);

        $result = $this->expenses->approve($expense, Auth::user(), $data['comment'] ?? null);

        return response()->json([
            'success' => true,
            'message' => 'Partner expense approved.',
            'data' => $this->payload($result),
        ]);
    }

    public function reject(Request $request, PartnerExpense $expense): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $result = $this->expenses->reject($expense, Auth::user(), $data['reason']);

        return response()->json([
            'success' => true,
            'message' => 'Partner expense rejected.',
            'data' => $this->payload($result),
        ]);
    }

    public function settle(Request $request, PartnerExpense $expense): JsonResponse
    {
        $data = $request->validate([
            'account_id' => ['required', 'integer', 'exists:finance_accounts,id'],
            'amount' => ['required', 'regex:/^\d{1,12}(\.\d{1,2})?$/'],
            'settlement_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ]);

        $settlement = $this->expenses->settle($expense, Auth::user(), $data);
        $replayed = ! $settlement->wasRecentlyCreated;
        $fresh = $this->expenses->load($expense->fresh());

        return response()->json([
            'success' => true,
            'message' => $replayed
                ? 'Duplicate settlement request ignored; returning the original settlement.'
                : 'Settlement recorded. Cash/bank reduced without creating another business expense.',
            'data' => $this->payload($fresh),
            'settlement' => $this->settlementPayload($settlement),
            'replayed' => $replayed,
        ], $replayed ? 200 : 201);
    }

    public function reverseSettlement(Request $request, PartnerExpenseSettlement $settlement): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $result = $this->expenses->reverseSettlement($settlement, Auth::user(), $data['reason']);
        $expense = $this->expenses->load($result->expense);

        return response()->json([
            'success' => true,
            'message' => 'Settlement reversed.',
            'data' => $this->payload($expense),
        ]);
    }

    public function cancel(Request $request, PartnerExpense $expense): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $result = $this->expenses->cancel($expense, Auth::user(), $data['reason'] ?? null);

        return response()->json([
            'success' => true,
            'message' => 'Partner expense cancelled.',
            'data' => $this->payload($result),
        ]);
    }

    public function reverseLegacy(Request $request, PartnerExpense $expense): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $result = $this->expenses->reverseLegacy($expense, Auth::user(), $data['reason']);

        return response()->json([
            'success' => true,
            'message' => 'Partner expense corrected.',
            'data' => $this->payload($result),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $filters = $request->validate([
            'partner_id' => ['nullable', 'integer', 'exists:partners,id'],
            'status' => ['nullable', 'string', 'max:30'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        return $this->importExport->export($filters, $request->user());
    }

    public function importPreview(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx', 'max:5120'],
        ]);

        $result = $this->importExport->previewImport($request->file('file'), $request->user());

        return response()->json([
            'success' => true,
            'data' => $result,
        ]);
    }

    public function importConfirm(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:128'],
        ]);

        $result = $this->importExport->confirmImport($data['token'], $request->user());

        return response()->json([
            'success' => true,
            'message' => 'Expenses imported successfully.',
            'data' => $result,
        ]);
    }

    public function importErrorReport(Request $request, string $token): StreamedResponse
    {
        return $this->importExport->errorReport($token, $request->user());
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(PartnerExpense $expense, ?Partner $actorPartner = null): array
    {
        $settledMinor = $expense->settledAmountMinor();
        $outstandingMinor = $expense->outstandingAmountMinor();
        $actorPartner ??= $this->approval->linkedActivePartner(Auth::user());

        $actions = $expense->relationLoaded('actions') ? $expense->actions : collect();
        $action = static fn (string $name): ?PartnerExpenseAction => $actions->first(
            fn ($candidate): bool => $candidate->action === $name
        );
        $responseAction = $actions->first(
            fn ($candidate): bool => in_array($candidate->action, ['APPROVED', 'REJECTED'], true)
        );
        $responseMeta = $responseAction !== null && is_array($responseAction->meta) ? $responseAction->meta : [];
        $submitAction = $action('SUBMITTED');
        $approveAction = $action('APPROVED');
        $rejectAction = $action('REJECTED');
        $reimburseAction = $action('REIMBURSED');
        $reverseAction = $action('REVERSED');
        $cancelAction = $action('CANCELLED');
        $journal = $expense->relationLoaded('journalTransactions')
            ? $expense->journalTransactions->first()
            : null;

        return [
            'id' => $expense->id,
            'partnerId' => $expense->partner_id,
            'partnerName' => $expense->partner?->name,
            'partnerUserId' => $expense->partner?->user_id,
            'expenseCategory' => $expense->expense_category,
            'paymentMode' => $expense->payment_mode,
            'fundedBy' => $expense->funded_by ?: PartnerExpense::FUNDED_BY_PARTNER,
            'accountId' => $expense->account_id,
            'accountName' => $expense->account?->name,
            'amount' => Money::format($expense->amount),
            'settledAmount' => Money::fromMinor($settledMinor),
            'outstandingAmount' => Money::fromMinor($outstandingMinor),
            'expenseDate' => $expense->expense_date?->toDateString(),
            'description' => $expense->description,
            'vendorName' => $expense->vendor_name,
            'reference' => $expense->reference,
            'billAttachmentPath' => $expense->bill_attachment_path,
            'notes' => $expense->notes,
            'status' => $expense->status,
            // TEMPORARY testing identification; never changes permanent status.
            'isTest' => (bool) $expense->is_test,
            'approvalMode' => $this->approvalMode($expense, $approveAction),
            'expectedApproverName' => $this->approval->expectedApproverName($expense),
            'postingStatus' => $expense->posting_status,
            'postingError' => $expense->posting_error,
            'postingGroupId' => $journal?->journal_group_id,
            'postedAt' => $journal?->created_at?->toISOString(),
            'journalTransactions' => $expense->relationLoaded('journalTransactions')
                ? $expense->journalTransactions->map(fn ($transaction) => [
                    'id' => $transaction->id,
                    'transactionNumber' => $transaction->transaction_number,
                    'role' => $transaction->journal_role,
                    'groupId' => $transaction->journal_group_id,
                    'debitAccount' => $transaction->debit_account,
                    'creditAccount' => $transaction->credit_account,
                    'originalReference' => $transaction->source_reference,
                    'amount' => Money::format($transaction->amount),
                    'status' => $transaction->status,
                ])->all()
                : [],
            'rejectionReason' => $rejectAction?->reason ?? ($responseAction?->action === 'REJECTED' ? ($responseMeta['comment'] ?? null) : null),
            'approvalChannel' => 'APPLICATION',
            'approvalComment' => $responseMeta['comment'] ?? $approveAction?->reason ?? $rejectAction?->reason,
            'approverName' => $responseMeta['actor_name'] ?? $responseMeta['approver_name'] ?? $responseAction?->actorPartner?->name,
            'approvalResponse' => $responseMeta['response'] ?? null,
            'approvalRespondedAt' => $responseAction?->created_at?->toISOString(),
            'financeTransactionId' => $expense->finance_transaction_id,
            'financeTransactionNumber' => $expense->transaction?->transaction_number,
            'reversalTransactionId' => $expense->reversal_transaction_id,
            'reversalTransactionNumber' => $expense->reversalTransaction?->transaction_number,
            'reversalReason' => $reverseAction?->reason,
            'submittedAt' => $submitAction?->created_at?->toISOString() ?? $expense->created_at?->toISOString(),
            'approvedAt' => $approveAction?->created_at?->toISOString(),
            'rejectedAt' => $rejectAction?->created_at?->toISOString(),
            'reimbursedAt' => $reimburseAction?->created_at?->toISOString(),
            'reversedAt' => $reverseAction?->created_at?->toISOString(),
            'cancelledAt' => $cancelAction?->created_at?->toISOString(),
            'cancelledByName' => $cancelAction?->actorPartner?->name ?? $cancelAction?->actor?->name,
            'createdAt' => $expense->created_at?->toISOString(),
            'canApproveOrReject' => $this->approval->canPartnerRespond($expense, $actorPartner),
            'canCancel' => $this->approval->canPartnerCancel($expense, $actorPartner),
            'canSettle' => in_array($expense->status, [PartnerExpense::STATUS_APPROVED, PartnerExpense::STATUS_PARTIALLY_SETTLED], true) && $outstandingMinor > 0,
            'isRecognized' => $expense->isRecognized(),
            'actions' => $expense->relationLoaded('actions')
                ? $expense->actions->map(fn ($a) => [
                    'id' => $a->id,
                    'action' => $a->action,
                    'actorName' => $a->actor?->name,
                    'actorPartnerName' => $a->actorPartner?->name,
                    'fromStatus' => $a->from_status,
                    'toStatus' => $a->to_status,
                    'reason' => $a->reason,
                    'meta' => $a->meta,
                    'createdAt' => $a->created_at?->toISOString(),
                ])->all()
                : [],
            'settlements' => $expense->relationLoaded('settlements')
                ? $expense->settlements->map(fn ($s) => $this->settlementPayload($s))->all()
                : [],
        ];
    }

    private function approvalMode(PartnerExpense $expense, ?PartnerExpenseAction $approveAction): ?string
    {
        if ($approveAction === null) {
            return null;
        }

        $meta = is_array($approveAction->meta) ? $approveAction->meta : [];
        if (isset($meta['approval_mode'])) {
            return $meta['approval_mode'];
        }

        return (bool) $expense->is_test
            && (int) ($approveAction->actor_partner_id ?? 0) === (int) $expense->partner_id
            ? PartnerExpense::APPROVAL_MODE_TESTING_SELF
            : PartnerExpense::APPROVAL_MODE_PRODUCTION_DUAL;
    }

    /**
     * @return array<string, mixed>
     */
    private function settlementPayload(PartnerExpenseSettlement $settlement): array
    {
        return [
            'id' => $settlement->id,
            'partnerExpenseId' => $settlement->partner_expense_id,
            'paymentNumber' => $settlement->payment_number,
            'partnerId' => $settlement->partner_id,
            'accountId' => $settlement->account_id,
            'accountName' => $settlement->account?->name,
            'amount' => Money::format($settlement->amount),
            'settlementDate' => $settlement->settlement_date?->toDateString(),
            'notes' => $settlement->notes,
            'financeTransactionId' => $settlement->finance_transaction_id,
            'financeTransactionNumber' => $settlement->transaction?->transaction_number,
            'reversalTransactionId' => $settlement->reversal_transaction_id,
            'reversalTransactionNumber' => $settlement->reversalTransaction?->transaction_number,
            'reversalReason' => $settlement->reversal_reason,
            'reversedAt' => $settlement->reversed_at?->toISOString(),
            'createdByName' => $settlement->creator?->name,
            'createdAt' => $settlement->created_at?->toISOString(),
        ];
    }
}
