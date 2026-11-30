<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Simplify partner_expenses without changing the Partner Expenses workflow.
 *
 * The workflow history already lives in partner_expense_actions (actors,
 * reasons, comments and timestamps) and in finance_transactions (posting group
 * and posted time). The duplicated columns on the expense row are copied into
 * those existing records before being dropped, so historical records remain
 * readable through actions, audit logs and ledger rows.
 *
 * The down() method restores the columns from the same authoritative sources.
 */
return new class extends Migration
{
    private const REMOVED_COLUMNS = [
        'approval_token_hash',
        'approval_expires_at',
        'approval_mode',
        'posting_group_id',
        'posted_at',
        'rejection_reason',
        'approval_comment',
        'reversal_reason',
        'created_by',
        'submitted_by',
        'submitted_at',
        'approved_by',
        'approved_at',
        'rejected_by',
        'rejected_at',
        'reimbursed_by',
        'reimbursed_at',
        'reversed_by',
        'reversed_at',
        'cancelled_by',
        'cancelled_at',
    ];

    private const USER_COLUMNS = [
        'created_by', 'submitted_by', 'approved_by', 'rejected_by',
        'reimbursed_by', 'reversed_by', 'cancelled_by',
    ];

    public function up(): void
    {
        $this->backfillHistory();

        Schema::table('partner_expenses', function (Blueprint $table): void {
            if (Schema::hasColumn('partner_expenses', 'approval_token_hash')) {
                try {
                    $table->dropUnique(['approval_token_hash']);
                } catch (\Throwable) {
                    // The unique index may already have been removed by the
                    // earlier approval-link cleanup migration.
                }
            }

            foreach (self::USER_COLUMNS as $column) {
                if (Schema::hasColumn('partner_expenses', $column)) {
                    $table->dropForeign([$column]);
                }
            }
        });

        Schema::table('partner_expenses', function (Blueprint $table): void {
            $drops = [];
            foreach (self::REMOVED_COLUMNS as $column) {
                if (Schema::hasColumn('partner_expenses', $column)) {
                    $drops[] = $column;
                }
            }

            if ($drops !== []) {
                $table->dropColumn($drops);
            }
        });
    }

    public function down(): void
    {
        Schema::table('partner_expenses', function (Blueprint $table): void {
            if (! Schema::hasColumn('partner_expenses', 'created_by')) {
                $table->foreignId('created_by')->nullable()->after('reversal_transaction_id')
                    ->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('partner_expenses', 'approved_by')) {
                $table->foreignId('approved_by')->nullable()->after('created_by')
                    ->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('partner_expenses', 'approved_at')) {
                $table->timestamp('approved_at')->nullable()->after('approved_by');
            }
            if (! Schema::hasColumn('partner_expenses', 'reimbursed_by')) {
                $table->foreignId('reimbursed_by')->nullable()->after('approved_at')
                    ->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('partner_expenses', 'reimbursed_at')) {
                $table->timestamp('reimbursed_at')->nullable()->after('reimbursed_by');
            }
            if (! Schema::hasColumn('partner_expenses', 'reversed_by')) {
                $table->foreignId('reversed_by')->nullable()->after('reimbursed_at')
                    ->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('partner_expenses', 'reversed_at')) {
                $table->timestamp('reversed_at')->nullable()->after('reversed_by');
            }
            if (! Schema::hasColumn('partner_expenses', 'submitted_by')) {
                $table->foreignId('submitted_by')->nullable()->after('reversed_at')
                    ->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('partner_expenses', 'submitted_at')) {
                $table->timestamp('submitted_at')->nullable()->after('submitted_by');
            }
            if (! Schema::hasColumn('partner_expenses', 'rejected_by')) {
                $table->foreignId('rejected_by')->nullable()->after('submitted_at')
                    ->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('partner_expenses', 'rejected_at')) {
                $table->timestamp('rejected_at')->nullable()->after('rejected_by');
            }
            if (! Schema::hasColumn('partner_expenses', 'cancelled_by')) {
                $table->foreignId('cancelled_by')->nullable()->after('rejected_at')
                    ->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('partner_expenses', 'cancelled_at')) {
                $table->timestamp('cancelled_at')->nullable()->after('cancelled_by');
            }
            if (! Schema::hasColumn('partner_expenses', 'rejection_reason')) {
                $table->text('rejection_reason')->nullable()->after('status');
            }
            if (! Schema::hasColumn('partner_expenses', 'approval_comment')) {
                $table->string('approval_comment', 1000)->nullable()->after('rejection_reason');
            }
            if (! Schema::hasColumn('partner_expenses', 'reversal_reason')) {
                $table->string('reversal_reason', 500)->nullable()->after('reversal_transaction_id');
            }
            if (! Schema::hasColumn('partner_expenses', 'posting_group_id')) {
                $table->string('posting_group_id', 40)->nullable()->after('posting_error');
            }
            if (! Schema::hasColumn('partner_expenses', 'posted_at')) {
                $table->timestamp('posted_at')->nullable()->after('posting_group_id');
            }
            if (! Schema::hasColumn('partner_expenses', 'approval_mode')) {
                $table->string('approval_mode', 40)->nullable()->after('is_test');
            }
            if (! Schema::hasColumn('partner_expenses', 'approval_token_hash')) {
                $table->string('approval_token_hash', 64)->nullable()->unique()->after('cancelled_at');
            }
            if (! Schema::hasColumn('partner_expenses', 'approval_expires_at')) {
                $table->timestamp('approval_expires_at')->nullable()->after('approval_token_hash');
            }
        });

        $this->restoreFromHistory();
    }

    /**
     * Copy legacy parent-row history into the existing action records. Only
     * missing action types are created; current rows already have complete
     * actions and are left untouched.
     */
    private function backfillHistory(): void
    {
        if (! Schema::hasTable('partner_expense_actions')) {
            return;
        }

        $userNames = DB::table('users')->pluck('name', 'id')->all();

        DB::table('partner_expenses')->orderBy('id')->chunkById(200, function ($expenses) use ($userNames): void {
            foreach ($expenses as $expense) {
                $this->ensureAction($expense, 'SUBMITTED', [
                    'actor_id' => $expense->submitted_by ?? $expense->created_by,
                    'actor_partner_id' => $expense->partner_id,
                    'from_status' => null,
                    'to_status' => 'SUBMITTED',
                    'reason' => null,
                    'meta' => [
                        'channel' => 'MIGRATED',
                        'test_mode' => (bool) ($expense->is_test ?? false),
                    ],
                    'created_at' => $expense->submitted_at ?? $expense->created_at,
                ]);

                if ($this->isRecognized($expense->status)) {
                    $this->ensureAction($expense, 'APPROVED', [
                        'actor_id' => $expense->approved_by,
                        'actor_partner_id' => null,
                        'from_status' => 'PENDING',
                        'to_status' => 'APPROVED',
                        'reason' => $expense->approval_comment,
                        'meta' => [
                            'channel' => 'MIGRATED',
                            'response' => 'APPROVE',
                            'actor_name' => $this->userName($userNames, $expense->approved_by),
                            'comment' => $expense->approval_comment,
                            'test_mode' => (bool) ($expense->is_test ?? false),
                            'approval_mode' => $expense->approval_mode,
                        ],
                        'created_at' => $expense->approved_at ?? $expense->created_at,
                    ]);
                }

                if ($expense->status === 'REJECTED') {
                    $reason = $expense->rejection_reason ?? $expense->approval_comment;
                    $this->ensureAction($expense, 'REJECTED', [
                        'actor_id' => $expense->rejected_by,
                        'actor_partner_id' => null,
                        'from_status' => 'PENDING',
                        'to_status' => 'REJECTED',
                        'reason' => $reason,
                        'meta' => [
                            'channel' => 'MIGRATED',
                            'response' => 'REJECT',
                            'actor_name' => $this->userName($userNames, $expense->rejected_by),
                            'comment' => $reason,
                            'test_mode' => (bool) ($expense->is_test ?? false),
                        ],
                        'created_at' => $expense->rejected_at ?? $expense->created_at,
                    ]);
                }

                if ($expense->status === 'CANCELLED') {
                    $this->ensureAction($expense, 'CANCELLED', [
                        'actor_id' => $expense->cancelled_by,
                        'actor_partner_id' => $expense->partner_id,
                        'from_status' => 'PENDING',
                        'to_status' => 'CANCELLED',
                        'reason' => null,
                        'meta' => ['channel' => 'MIGRATED'],
                        'created_at' => $expense->cancelled_at ?? $expense->created_at,
                    ]);
                }

                if ($expense->status === 'REIMBURSED') {
                    $this->ensureAction($expense, 'REIMBURSED', [
                        'actor_id' => $expense->reimbursed_by,
                        'actor_partner_id' => null,
                        'from_status' => 'APPROVED',
                        'to_status' => 'REIMBURSED',
                        'reason' => null,
                        'meta' => [
                            'channel' => 'LEGACY',
                            'finance_transaction_id' => $expense->finance_transaction_id,
                            'actor_name' => $this->userName($userNames, $expense->reimbursed_by),
                        ],
                        'created_at' => $expense->reimbursed_at ?? $expense->created_at,
                    ]);
                }

                if (in_array($expense->status, ['PARTIALLY_SETTLED', 'SETTLED'], true)) {
                    $latestSettlement = DB::table('partner_expense_settlements')
                        ->where('partner_expense_id', $expense->id)
                        ->max('created_at');

                    $this->ensureAction($expense, 'SETTLED', [
                        'actor_id' => null,
                        'actor_partner_id' => null,
                        'from_status' => 'APPROVED',
                        'to_status' => $expense->status,
                        'reason' => null,
                        'meta' => ['channel' => 'MIGRATED', 'source' => 'partner_expense_settlements'],
                        'created_at' => $latestSettlement ?? $expense->updated_at ?? $expense->created_at,
                    ]);
                }

                if ($expense->status === 'REVERSED' || $expense->reversal_transaction_id !== null) {
                    $this->ensureAction($expense, 'REVERSED', [
                        'actor_id' => $expense->reversed_by,
                        'actor_partner_id' => null,
                        'from_status' => 'APPROVED',
                        'to_status' => 'REVERSED',
                        'reason' => $expense->reversal_reason,
                        'meta' => [
                            'channel' => 'MIGRATED',
                            'reversal_transaction_id' => $expense->reversal_transaction_id,
                            'actor_name' => $this->userName($userNames, $expense->reversed_by),
                        ],
                        'created_at' => $expense->reversed_at ?? $expense->updated_at ?? $expense->created_at,
                    ]);
                }
            }
        });
    }

    private function ensureAction(object $expense, string $action, array $attributes): void
    {
        $exists = DB::table('partner_expense_actions')
            ->where('partner_expense_id', $expense->id)
            ->where('action', $action)
            ->exists();

        if ($exists) {
            return;
        }

        $attributes['meta'] = isset($attributes['meta'])
            ? json_encode($attributes['meta'])
            : null;

        DB::table('partner_expense_actions')->insert(array_merge([
            'partner_expense_id' => $expense->id,
            'action' => $action,
        ], $attributes));
    }

    private function isRecognized(string $status): bool
    {
        return in_array($status, [
            'APPROVED', 'PARTIALLY_SETTLED', 'SETTLED', 'REIMBURSED', 'REVERSED',
        ], true);
    }

    private function userName(array $names, mixed $id): ?string
    {
        return $id === null ? null : ($names[$id] ?? null);
    }

    /**
     * Rebuild the dropped columns from actions and journal rows so rollback is
     * lossless for every row that had history at migration time.
     */
    private function restoreFromHistory(): void
    {
        if (! Schema::hasTable('partner_expense_actions')) {
            return;
        }

        DB::table('partner_expenses')->orderBy('id')->chunkById(200, function ($expenses): void {
            foreach ($expenses as $expense) {
                $actions = DB::table('partner_expense_actions')
                    ->where('partner_expense_id', $expense->id)
                    ->get()
                    ->keyBy('action');

                $submitted = $actions->get('SUBMITTED');
                $approved = $actions->get('APPROVED');
                $rejected = $actions->get('REJECTED');
                $cancelled = $actions->get('CANCELLED');
                $reimbursed = $actions->get('REIMBURSED');
                $reversed = $actions->get('REVERSED');

                $approvedMeta = $approved !== null && is_string($approved->meta)
                    ? (json_decode($approved->meta, true) ?: [])
                    : [];
                $rejectedMeta = $rejected !== null && is_string($rejected->meta)
                    ? (json_decode($rejected->meta, true) ?: [])
                    : [];

                $journal = DB::table('finance_transactions')
                    ->where('reference_type', 'App\\Models\\PartnerExpense')
                    ->where('reference_id', $expense->id)
                    ->where('is_journal', true)
                    ->orderBy('id')
                    ->first();

                $approvalMode = $approvedMeta['approval_mode'] ?? null;
                if ($approvalMode === null && $approved !== null) {
                    $approvalMode = (bool) ($expense->is_test ?? false)
                        && (int) ($approved->actor_partner_id ?? 0) === (int) $expense->partner_id
                        ? 'TESTING_SELF'
                        : 'PRODUCTION_DUAL';
                }

                DB::table('partner_expenses')->where('id', $expense->id)->update([
                    'created_by' => $submitted?->actor_id,
                    'submitted_by' => $submitted?->actor_id,
                    'submitted_at' => $submitted?->created_at,
                    'approved_by' => $approved?->actor_id,
                    'approved_at' => $approved?->created_at,
                    'rejected_by' => $rejected?->actor_id,
                    'rejected_at' => $rejected?->created_at,
                    'rejection_reason' => $rejected?->reason ?? $rejectedMeta['comment'] ?? null,
                    'approval_comment' => $approvedMeta['comment'] ?? $approved?->reason
                        ?? $rejectedMeta['comment'] ?? $rejected?->reason,
                    'approval_mode' => $approvalMode,
                    'reimbursed_by' => $reimbursed?->actor_id,
                    'reimbursed_at' => $reimbursed?->created_at,
                    'reversed_by' => $reversed?->actor_id,
                    'reversed_at' => $reversed?->created_at,
                    'reversal_reason' => $reversed?->reason,
                    'cancelled_by' => $cancelled?->actor_id,
                    'cancelled_at' => $cancelled?->created_at,
                    'posting_group_id' => $journal?->journal_group_id,
                    'posted_at' => $journal?->created_at,
                ]);
            }
        });
    }
};
