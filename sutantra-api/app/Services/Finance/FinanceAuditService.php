<?php

namespace App\Services\Finance;

use App\Models\FinanceAuditLog;
use App\Models\User;

/**
 * Appends an immutable-style audit entry for a finance mutation.
 *
 * Callers must invoke this inside the same DB transaction as the change so an
 * audited action and its history commit together.
 */
final class FinanceAuditService
{
    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function record(
        string $action,
        string $entityType,
        int $entityId,
        ?User $actor,
        ?array $before = null,
        ?array $after = null,
        ?string $reason = null
    ): FinanceAuditLog {
        $request = request();

        return FinanceAuditLog::create([
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'actor_id' => $actor?->id,
            'before' => $before,
            'after' => $after,
            'reason' => $reason,
            'ip_address' => $request?->ip(),
            'user_agent' => $request?->userAgent() ? substr((string) $request->userAgent(), 0, 500) : null,
            'created_at' => now(),
        ]);
    }
}
