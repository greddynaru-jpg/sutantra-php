<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Maps the existing Partner Expenses workflow onto the new generic tables:
 * partner_expenses -> expenses, expense_categories, expense_payments.
 *
 * Workflow history is retained in finance_audit_logs (short action names),
 * payment sources live on the initial expense_payments capture row, and
 * settlement rows are copied to expense_payments. No business rules change.
 */
return new class extends Migration
{
    private const CATEGORIES = [
        ['Raw Materials', 'business', 'Ingredients and raw materials'],
        ['Packaging Materials', 'business', 'Containers, covers and labels'],
        ['Inventory & Purchases', 'business', 'Stock and product purchases'],
        ['Kitchen Expenses', 'business', 'Gas and kitchen supplies'],
        ['Rent & Utilities', 'business', 'Rent, electricity and water'],
        ['Transportation', 'business', 'Delivery, fuel and logistics'],
        ['Marketing & Advertising', 'business', 'Promotions and advertising'],
        ['Website & Technology', 'business', 'Hosting, software and domain'],
        ['Employee Expenses', 'business', 'Salaries and wages'],
        ['Office Expenses', 'business', 'Stationery and internet'],
        ['Maintenance', 'business', 'Equipment repairs and maintenance'],
        ['Professional Fees', 'business', 'Accounting and legal services'],
        ['Bank Charges', 'business', 'Banking and transaction charges'],
        ['Miscellaneous', 'business', 'Other business expenses'],
        ['Business Travel', 'partner', 'Business-related partner travel'],
        ['Business Meetings', 'partner', 'Business meetings and client visits'],
        ['Business Development', 'partner', 'Business development activities'],
        ['Marketing Support', 'partner', 'Partner-funded marketing'],
        ['Procurement', 'partner', 'Business purchases personally funded'],
        ['Business Communication', 'partner', 'Business phone and communication'],
        ['Operational Support', 'partner', 'Business operational expenses'],
        ['Other Business Expenses', 'partner', 'Other approved business expenses'],
    ];

    public function up(): void
    {
        // Already mapped (for example the current live database).
        if (Schema::hasTable('expenses')) {
            return;
        }
        if (! Schema::hasTable('partner_expenses')) {
            return;
        }

        $this->createCategoriesTable();
        $this->createExpensesTable();
        $this->createPaymentsTable();

        $this->copyActionsToAuditHistory();
        $this->copyExpenses();
        $this->copySettlements();
        $this->createMethodCaptureRows();

        Schema::dropIfExists('partner_expense_actions');
        Schema::dropIfExists('partner_expense_settlements');
        Schema::dropIfExists('partner_expenses');
    }

    public function down(): void
    {
        if (! Schema::hasTable('expenses')) {
            return;
        }

        $this->createOldExpensesTable();
        $this->createOldActionsTable();
        $this->createOldSettlementsTable();

        $this->restoreOldExpenses();
        $this->restoreOldActions();
        $this->restoreOldSettlements();

        Schema::dropIfExists('expense_payments');
        Schema::dropIfExists('expenses');
        Schema::dropIfExists('expense_categories');
    }

    // ── up helpers ─────────────────────────────────────────────────────

    private function createCategoriesTable(): void
    {
        if (Schema::hasTable('expense_categories')) {
            return;
        }

        Schema::create('expense_categories', static function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100);
            $table->enum('expense_type', ['business', 'partner']);
            $table->string('description', 255)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['expense_type', 'name'], 'uq_expense_category_type_name');
            $table->index('expense_type', 'idx_expense_categories_type');
            $table->index('is_active', 'idx_expense_categories_active');
        });

        $now = now();
        foreach (self::CATEGORIES as [$name, $type, $description]) {
            DB::table('expense_categories')->insert([
                'name' => $name,
                'expense_type' => $type,
                'description' => $description,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    private function createExpensesTable(): void
    {
        Schema::create('expenses', static function (Blueprint $table): void {
            $table->id();
            $table->string('expense_number', 50)->unique('uq_expense_number');
            $table->enum('expense_type', ['business', 'partner'])->index('idx_expenses_type');
            $table->foreignId('category_id')->index('idx_expenses_category');
            $table->foreignId('partner_id')->nullable()->index('idx_expenses_partner');
            $table->date('expense_date')->index('idx_expenses_date');
            $table->string('description', 255);
            $table->decimal('amount', 14, 2);
            $table->string('vendor_name', 150)->nullable();
            $table->string('reference', 100)->nullable();
            $table->string('bill_attachment_path', 500)->nullable();
            $table->text('notes')->nullable();
            $table->enum('status', ['DRAFT', 'PENDING', 'APPROVED', 'REJECTED'])->default('DRAFT')->index('idx_expenses_status');
            $table->foreignId('created_by');
            $table->foreignId('approved_by')->nullable();
            $table->dateTime('approved_at')->nullable();
            $table->string('posting_status', 20)->default('PENDING')->index('idx_expenses_posting');
            $table->foreignId('finance_transaction_id')->nullable()->index('idx_expenses_finance_transaction');
            $table->foreignId('reversal_transaction_id')->nullable()->index('idx_expenses_reversal');
            $table->text('posting_error')->nullable();
            $table->string('idempotency_key', 150)->nullable()->unique('uq_expense_idempotency');
            $table->boolean('is_test')->default(false);
            $table->timestamps();
        });
    }

    private function createPaymentsTable(): void
    {
        Schema::create('expense_payments', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('expense_id')->index('idx_expense_payments_expense');
            $table->date('payment_date')->index('idx_expense_payments_date');
            $table->decimal('amount', 14, 2);
            $table->string('payment_method', 30)->nullable();
            $table->string('transaction_reference', 100)->nullable();
            $table->enum('paid_by', ['BUSINESS', 'PARTNER'])->index('idx_expense_payments_paid_by');
            $table->foreignId('partner_id')->nullable()->index('idx_expense_payments_partner');
            $table->foreignId('account_id')->nullable()->index('idx_expense_payments_account');
            $table->enum('status', ['PENDING', 'APPROVED', 'REJECTED'])->default('PENDING')->index('idx_expense_payments_status');
            $table->foreignId('created_by');
            $table->foreignId('approved_by')->nullable();
            $table->dateTime('approved_at')->nullable();
            $table->string('posting_status', 20)->default('PENDING')->index('idx_expense_payments_posting');
            $table->foreignId('finance_transaction_id')->nullable()->index('idx_expense_payments_finance');
            $table->foreignId('reversal_transaction_id')->nullable()->index('idx_expense_payments_reversal');
            $table->text('posting_error')->nullable();
            $table->text('notes')->nullable();
            $table->string('idempotency_key', 150)->nullable()->unique('uq_expense_payment_idempotency');
            $table->boolean('is_test')->default(false);
            $table->timestamps();

            $table->foreign('expense_id', 'fk_expense_payments_expense')
                ->references('id')->on('expenses')->restrictOnDelete()->cascadeOnUpdate();
        });
    }

    private function copyActionsToAuditHistory(): void
    {
        if (! Schema::hasTable('partner_expense_actions')) {
            return;
        }

        DB::statement(
            "insert into finance_audit_logs "
            ."(action, entity_type, entity_id, actor_id, `before`, `after`, reason, created_at) "
            ."select a.action, 'partner_expense_action', a.partner_expense_id, u.id, "
            ."json_object('status', a.from_status), "
            ."json_object('status', a.to_status, 'meta', coalesce(a.meta, json_object())), "
            ."left(a.reason, 500), a.created_at "
            ."from partner_expense_actions a left join users u on u.id = a.actor_id"
        );
    }

    private function copyExpenses(): void
    {
        DB::statement(
            "insert into expenses ("
            ."id, expense_number, expense_type, category_id, partner_id, expense_date, description, amount, "
            ."vendor_name, reference, bill_attachment_path, notes, status, created_by, approved_by, approved_at, "
            ."posting_status, finance_transaction_id, reversal_transaction_id, posting_error, idempotency_key, "
            ."is_test, created_at, updated_at"
            .") select "
            ."pe.id, concat('EXP-', lpad(pe.id, 10, '0')), 'partner', "
            ."coalesce((select ec.id from expense_categories ec where ec.expense_type = 'partner' and ec.name = pe.expense_category limit 1), "
            ."(select id from expense_categories where expense_type = 'partner' order by id desc limit 1)), "
            ."pe.partner_id, pe.expense_date, pe.description, pe.amount, pe.vendor_name, pe.reference, "
            ."pe.bill_attachment_path, pe.notes, "
            ."case pe.status "
            ."when 'DRAFT' then 'DRAFT' when 'PENDING' then 'PENDING' when 'SUBMITTED' then 'PENDING' "
            ."when 'REJECTED' then 'REJECTED' when 'CANCELLED' then 'REJECTED' when 'REVERSED' then 'REJECTED' "
            ."else 'APPROVED' end, "
            ."coalesce((select actor_id from partner_expense_actions a where a.partner_expense_id = pe.id and a.action = 'SUBMITTED' limit 1), "
            ."(select min(id) from users), 1), "
            ."(select actor_id from partner_expense_actions a where a.partner_expense_id = pe.id and a.action = 'APPROVED' limit 1), "
            ."(select created_at from partner_expense_actions a where a.partner_expense_id = pe.id and a.action = 'APPROVED' limit 1), "
            ."pe.posting_status, pe.finance_transaction_id, pe.reversal_transaction_id, pe.posting_error, "
            ."pe.idempotency_key, pe.is_test, pe.created_at, pe.updated_at "
            ."from partner_expenses pe"
        );
    }

    private function copySettlements(): void
    {
        if (! Schema::hasTable('partner_expense_settlements')) {
            return;
        }

        DB::statement(
            "insert into expense_payments ("
            ."id, expense_id, payment_date, amount, payment_method, paid_by, partner_id, account_id, status, "
            ."created_by, finance_transaction_id, reversal_transaction_id, notes, idempotency_key, is_test, "
            ."created_at, updated_at"
            .") select "
            ."ps.id, ps.partner_expense_id, ps.settlement_date, ps.amount, pe.payment_mode, 'PARTNER', "
            ."ps.partner_id, ps.account_id, "
            ."case when ps.reversal_transaction_id is not null then 'REJECTED' else 'APPROVED' end, "
            ."coalesce(ps.created_by, (select min(id) from users), 1), ps.finance_transaction_id, "
            ."ps.reversal_transaction_id, "
            ."case when ps.reversal_reason is not null and ps.reversal_reason <> '' "
            ."then concat('Reversal: ', ps.reversal_reason) else ps.notes end, "
            ."ps.idempotency_key, coalesce(pe.is_test, 0), ps.created_at, ps.updated_at "
            ."from partner_expense_settlements ps "
            ."join partner_expenses pe on pe.id = ps.partner_expense_id"
        );
    }

    private function createMethodCaptureRows(): void
    {
        DB::statement(
            "insert into expense_payments ("
            ."expense_id, payment_date, amount, payment_method, paid_by, partner_id, account_id, status, "
            ."created_by, notes, is_test, created_at, updated_at"
            .") select "
            ."pe.id, pe.expense_date, 0, coalesce(pe.payment_mode, 'CASH'), "
            ."case when pe.funded_by = 'PARTNER' then 'PARTNER' else 'BUSINESS' end, "
            ."pe.partner_id, pe.account_id, 'PENDING', "
            ."coalesce((select actor_id from partner_expense_actions a where a.partner_expense_id = pe.id and a.action = 'SUBMITTED' limit 1), "
            ."(select min(id) from users), 1), "
            ."concat('Method capture: funded_by=', pe.funded_by), pe.is_test, pe.created_at, pe.updated_at "
            ."from partner_expenses pe"
        );
    }

    // ── down helpers ───────────────────────────────────────────────────

    private function createOldExpensesTable(): void
    {
        if (Schema::hasTable('partner_expenses')) {
            return;
        }

        Schema::create('partner_expenses', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('partner_id');
            $table->string('expense_category', 100)->nullable();
            $table->string('payment_mode', 30)->nullable();
            $table->string('funded_by', 20)->default('PARTNER');
            $table->foreignId('account_id')->nullable();
            $table->decimal('amount', 14, 2);
            $table->date('expense_date');
            $table->string('description', 255);
            $table->string('vendor_name', 150)->nullable();
            $table->string('reference', 100)->nullable();
            $table->string('bill_attachment_path', 500)->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('DRAFT');
            $table->string('posting_status', 20)->default('PENDING');
            $table->boolean('is_test')->default(false);
            $table->text('posting_error')->nullable();
            $table->string('idempotency_key', 150)->nullable()->unique('partner_expenses_idempotency_key_unique');
            $table->foreignId('finance_transaction_id')->nullable();
            $table->foreignId('reversal_transaction_id')->nullable();
            $table->timestamps();

            $table->index(['partner_id', 'status'], 'partner_expenses_partner_id_status_index');
            $table->index('expense_date', 'partner_expenses_expense_date_index');
            $table->index('status', 'partner_expenses_status_index');
            $table->index(['posting_status', 'funded_by'], 'pe_posting_status_funded_idx');
            $table->index(['is_test', 'status'], 'pe_test_status_idx');
        });
    }

    private function createOldActionsTable(): void
    {
        if (Schema::hasTable('partner_expense_actions')) {
            return;
        }

        Schema::create('partner_expense_actions', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('partner_expense_id');
            $table->string('action', 30);
            $table->foreignId('actor_id')->nullable();
            $table->foreignId('actor_partner_id')->nullable();
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30)->nullable();
            $table->text('reason')->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['partner_expense_id', 'id'], 'partner_expense_actions_partner_expense_id_id_index');
        });
    }

    private function createOldSettlementsTable(): void
    {
        if (Schema::hasTable('partner_expense_settlements')) {
            return;
        }

        Schema::create('partner_expense_settlements', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('partner_expense_id');
            $table->foreignId('partner_id');
            $table->foreignId('account_id');
            $table->decimal('amount', 14, 2);
            $table->date('settlement_date');
            $table->string('idempotency_key', 150)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('finance_transaction_id')->nullable();
            $table->foreignId('reversal_transaction_id')->nullable();
            $table->text('reversal_reason')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('reversed_by')->nullable();
            $table->timestamp('reversed_at')->nullable();
            $table->timestamps();

            $table->unique(['partner_expense_id', 'idempotency_key'], 'pes_expense_idempotency_unique');
            $table->index(['partner_expense_id', 'created_at'], 'partner_expense_settlements_partner_expense_id_created_at_index');
            $table->index(['partner_id', 'settlement_date'], 'partner_expense_settlements_partner_id_settlement_date_index');
        });
    }

    private function restoreOldExpenses(): void
    {
        DB::statement(
            "insert into partner_expenses ("
            ."id, partner_id, expense_category, payment_mode, funded_by, account_id, amount, expense_date, "
            ."description, vendor_name, reference, bill_attachment_path, notes, status, posting_status, "
            ."is_test, posting_error, idempotency_key, finance_transaction_id, reversal_transaction_id, "
            ."created_at, updated_at"
            .") select "
            ."e.id, e.partner_id, (select name from expense_categories where id = e.category_id limit 1), "
            ."(select payment_method from expense_payments p where p.expense_id = e.id order by p.id limit 1), "
            ."coalesce((select case when notes like '%funded_by=%' "
            ."then substring(notes, locate('funded_by=', notes) + 10) else 'PARTNER' end "
            ."from expense_payments p where p.expense_id = e.id order by p.id limit 1), 'PARTNER'), "
            ."(select account_id from expense_payments p where p.expense_id = e.id order by p.id limit 1), "
            ."e.amount, e.expense_date, e.description, e.vendor_name, e.reference, e.bill_attachment_path, e.notes, "
            ."case e.status "
            ."when 'DRAFT' then 'DRAFT' when 'PENDING' then 'PENDING' when 'REJECTED' then 'REJECTED' "
            ."when 'APPROVED' then "
            ."case "
            ."when exists(select 1 from finance_audit_logs al where al.entity_type = 'partner_expense_action' and al.entity_id = e.id and al.action = 'REVERSED') then 'REVERSED' "
            ."when exists(select 1 from finance_audit_logs al where al.entity_type = 'partner_expense_action' and al.entity_id = e.id and al.action = 'CANCELLED') then 'CANCELLED' "
            ."when e.finance_transaction_id is not null and exists(select 1 from finance_transactions ft where ft.id = e.finance_transaction_id and ft.category = 'PARTNER_REIMBURSEMENT') then 'REIMBURSED' "
            ."when coalesce((select sum(p.amount) from expense_payments p where p.expense_id = e.id and p.status = 'APPROVED' and p.reversal_transaction_id is null), 0) >= e.amount then 'SETTLED' "
            ."when coalesce((select sum(p.amount) from expense_payments p where p.expense_id = e.id and p.status = 'APPROVED' and p.reversal_transaction_id is null), 0) > 0 then 'PARTIALLY_SETTLED' "
            ."else 'APPROVED' end "
            ."else 'APPROVED' end, "
            ."e.posting_status, e.is_test, e.posting_error, e.idempotency_key, e.finance_transaction_id, "
            ."e.reversal_transaction_id, e.created_at, e.updated_at "
            ."from expenses e"
        );
    }

    private function restoreOldActions(): void
    {
        DB::statement(
            "insert into partner_expense_actions ("
            ."id, partner_expense_id, action, actor_id, actor_partner_id, from_status, to_status, reason, meta, created_at"
            .") select "
            ."id, entity_id, action, actor_id, "
            ."nullif(json_unquote(json_extract(`after`, '$.meta.actor_partner_id')), ''), "
            ."json_unquote(json_extract(`before`, '$.status')), "
            ."json_unquote(json_extract(`after`, '$.status')), reason, "
            ."json_extract(`after`, '$.meta'), created_at "
            ."from finance_audit_logs "
            ."where entity_type = 'partner_expense_action' "
            ."and action in ('SUBMITTED','APPROVED','REJECTED','PARTIALLY_SETTLED','SETTLED','REIMBURSED','REVERSED','CANCELLED')"
        );
    }

    private function restoreOldSettlements(): void
    {
        DB::statement(
            "insert into partner_expense_settlements ("
            ."id, partner_expense_id, partner_id, account_id, amount, settlement_date, idempotency_key, "
            ."notes, finance_transaction_id, reversal_transaction_id, reversal_reason, created_by, "
            ."reversed_by, reversed_at, created_at, updated_at"
            .") select "
            ."p.id, p.expense_id, p.partner_id, p.account_id, p.amount, p.payment_date, p.idempotency_key, "
            ."case when p.notes like 'Reversal: %' then substring(p.notes, 11) else p.notes end, "
            ."p.finance_transaction_id, p.reversal_transaction_id, "
            ."case when p.notes like 'Reversal: %' then substring(p.notes, 11) else null end, "
            ."p.created_by, null, "
            ."case when p.reversal_transaction_id is not null then p.updated_at else null end, "
            ."p.created_at, p.updated_at "
            ."from expense_payments p "
            ."where p.amount > 0"
        );
    }
};
