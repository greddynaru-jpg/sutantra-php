<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Remove the obsolete shared-link approval state and keep only the approval
 * comment used by the authenticated in-app workflow.
 *
 * The column checks make this safe both on a fresh schema and on a database
 * that already ran an earlier version of this migration locally.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Cleanup from the earlier reply/link designs: no WhatsApp channel
        // state belongs on the expense record.
        Schema::dropIfExists('partner_expense_whatsapp_messages');

        Schema::table('partner_expenses', function (Blueprint $table): void {
            if (Schema::hasColumn('partner_expenses', 'approval_token_hash')) {
                $table->dropUnique(['approval_token_hash']);
                $table->dropColumn('approval_token_hash');
            }

            if (Schema::hasColumn('partner_expenses', 'approval_expires_at')) {
                $table->dropColumn('approval_expires_at');
            }

            if (! Schema::hasColumn('partner_expenses', 'approval_comment')) {
                $table->string('approval_comment', 1000)->nullable()->after('rejection_reason');
            }
        });
    }

    public function down(): void
    {
        Schema::table('partner_expenses', function (Blueprint $table): void {
            if (! Schema::hasColumn('partner_expenses', 'approval_token_hash')) {
                $table->string('approval_token_hash', 64)->nullable()->unique();
            }

            if (! Schema::hasColumn('partner_expenses', 'approval_expires_at')) {
                $table->timestamp('approval_expires_at')->nullable();
            }

            if (Schema::hasColumn('partner_expenses', 'approval_comment')) {
                $table->dropColumn('approval_comment');
            }
        });
    }
};
