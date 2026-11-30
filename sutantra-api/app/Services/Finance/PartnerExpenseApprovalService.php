<?php

namespace App\Services\Finance;

use App\Models\Partner;
use App\Models\PartnerExpense;
use App\Models\User;
use App\Services\WhatsAppOrderNotificationService;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Two-partner approval rules and the WhatsApp notification that points the
 * approver to the authenticated SUTANTRA web application.
 *
 * WhatsApp is delivery/navigation only. No link, token, reply or message can
 * approve or reject an expense; the authenticated session and this service are
 * the only authority for a decision.
 */
class PartnerExpenseApprovalService
{
    public function __construct(
        private readonly WhatsAppOrderNotificationService $whatsapp,
        private readonly FinanceTestingSettingService $settings
    ) {
    }

    /**
     * Notify the partner who must review the expense. Delivery failure is
     * logged but never changes the expense status or the approval rules.
     */
    public function sendApprovalRequest(PartnerExpense $expense): void
    {
        // TEMPORARY independent toggle. Disabled means no Spring Edge call at
        // all; the in-app approval workflow continues unchanged.
        if (! $this->settings->whatsappEnabled()) {
            return;
        }

        $submitter = $expense->relationLoaded('partner')
            ? $expense->partner
            : $expense->load('partner')->partner;

        if ($submitter === null) {
            return;
        }

        $approver = $this->otherActivePartner($submitter);
        if ($approver === null) {
            Log::warning('Partner expense approval notification skipped: no eligible second partner.', [
                'expense_id' => $expense->id,
            ]);

            return;
        }

        // The partner record is authoritative for the recipient number.
        $recipient = $this->whatsapp->normalizeRecipient($approver->phone);
        if ($recipient === null) {
            Log::warning('Partner expense approval notification skipped: approver has no usable contact number.', [
                'expense_id' => $expense->id,
                'approver_partner_id' => $approver->id,
            ]);

            return;
        }

        $result = $this->whatsapp->sendTemplateMessage(
            $recipient,
            (string) config('services.whatsapp.partner_expense.approval_template', 'sutantra_partner_expense_approval'),
            $this->templateParameters($expense, $this->expenseUrl($expense)),
            (string) config('services.whatsapp.partner_expense.approval_language', config('services.whatsapp.language', 'en'))
        );

        if (($result['success'] ?? false) !== true) {
            Log::warning('Partner expense WhatsApp approval notification failed', [
                'expense_id' => $expense->id,
                'error' => $result['error'] ?? 'Unknown Spring Edge error',
            ]);
        }
    }

    /**
     * Authorize an in-app decision. The submitting partner can never respond to
     * their own expense, and only the other active partner's authenticated
     * account passes this check.
     */
    public function assertActorCanRespond(PartnerExpense $expense, User $actor): Partner
    {
        $actorPartner = $this->linkedActivePartner($actor);
        if ($actorPartner === null) {
            $this->fail(
                'Only an active partner whose registered phone matches this login can approve or reject partner expenses.',
                'approval'
            );
        }

        $this->assertPartnerCanRespond($expense, $actorPartner);

        return $actorPartner;
    }

    /**
     * UI hint only. The service repeats the same check at write time, so this
     * can never grant authority through a manipulated frontend request.
     */
    public function canActorRespond(PartnerExpense $expense, ?User $actor): bool
    {
        if ($actor === null) {
            return false;
        }

        return $this->canPartnerRespond($expense, $this->linkedActivePartner($actor));
    }

    /**
     * Same hint for a partner already resolved for the request, avoiding a
     * repeated partner lookup for every row in a paginated response.
     */
    public function canPartnerRespond(PartnerExpense $expense, ?Partner $actorPartner): bool
    {
        if ($actorPartner === null || $expense->status !== PartnerExpense::STATUS_PENDING) {
            return false;
        }

        try {
            $this->assertPartnerCanRespond($expense, $actorPartner);

            return true;
        } catch (ValidationException) {
            return false;
        }
    }

    /**
     * Only the submitting partner may cancel their own pending expense. The
     * decision is derived from the authenticated phone identity, never from a
     * client-supplied partner id.
     */
    public function canPartnerCancel(PartnerExpense $expense, ?Partner $actorPartner): bool
    {
        return $actorPartner !== null
            && $expense->status === PartnerExpense::STATUS_PENDING
            && (int) $actorPartner->id === (int) $expense->partner_id;
    }

    /**
     * TEMPORARY display helper: the real second partner is shown in approval
     * information, but this method never grants authority or becomes an actor.
     */
    public function expectedApproverName(PartnerExpense $expense): ?string
    {
        $submitter = $expense->relationLoaded('partner')
            ? $expense->partner
            : Partner::query()->find($expense->partner_id);

        if ($submitter === null) {
            return null;
        }

        return Partner::query()
            ->where('status', Partner::STATUS_ACTIVE)
            ->whereKeyNot($submitter->id)
            ->orderBy('id')
            ->value('name');
    }

    /**
     * Shared two-partner rule used by both the write path and the UI hint.
     */
    public function assertPartnerCanRespond(PartnerExpense $expense, Partner $actorPartner): void
    {
        $submitter = $expense->relationLoaded('partner')
            ? $expense->partner
            : Partner::query()->find($expense->partner_id);

        if ($submitter === null) {
            $this->fail('The submitting partner could not be found.', 'approval');
        }

        // TEMPORARY testing bypass. It applies only to expenses that were
        // submitted while testing was enabled and only while testing is still
        // enabled. A production-defined expense can never become self-approvable
        // by changing configuration later.
        if ((bool) $expense->is_test && $this->settings->isTesting()
            && (int) $actorPartner->id === (int) $submitter->id) {
            return;
        }

        if ((int) $actorPartner->id === (int) $submitter->id) {
            $this->fail('The submitting partner cannot approve or reject their own expense.', 'approval');
        }

        $expectedApprover = $this->otherActivePartner($submitter);
        if ($expectedApprover === null) {
            $this->fail('This expense can only be reviewed when exactly one other active partner is configured.', 'approval');
        }

        if ((int) $expectedApprover->id !== (int) $actorPartner->id) {
            $this->fail('Only the other active partner can approve or reject this expense.', 'approval');
        }
    }

    /**
     * Resolve the active partner profile from the authenticated user's
     * registered login phone number. Existing partner rows are authoritative;
     * users.id and partners.user_id are deliberately not assumed to match.
     */
    public function linkedActivePartner(User $actor): ?Partner
    {
        // A newly created user may not have the DB default hydrated on the
        // in-memory model, so only an explicit false means inactive here.
        if ($actor->is_active === false) {
            return null;
        }

        $phoneKey = $this->phoneKey($actor->phone);
        if ($phoneKey === null) {
            Log::warning('Partner expense identity lookup failed', [
                'user_id' => $actor->id,
                'reason' => 'no_usable_login_phone',
            ]);

            return null;
        }

        $matches = $this->partnersMatchingPhone($phoneKey);
        $active = array_values(array_filter(
            $matches,
            static fn (Partner $partner): bool => $partner->status === Partner::STATUS_ACTIVE
        ));

        if (count($active) === 1 && count($matches) === 1) {
            return $active[0];
        }

        // Diagnostic detail stays in logs; the API response never includes a
        // phone number or any other partner contact information.
        Log::warning('Partner expense identity lookup failed', [
            'user_id' => $actor->id,
            'reason' => count($active) === 0 ? 'no_active_partner_match' : 'ambiguous_partner_match',
            'active_partner_matches' => count($active),
            'inactive_partner_matches' => count($matches) - count($active),
        ]);

        return null;
    }

    /**
     * SUTANTRA has exactly two active partners. Return the only other active
     * partner, provided it has an active login account whose phone matches the
     * partner record; otherwise the request must fail closed rather than guess.
     */
    public function otherActivePartner(Partner $submitter): ?Partner
    {
        $others = Partner::query()
            ->where('status', Partner::STATUS_ACTIVE)
            ->whereKeyNot($submitter->id)
            ->get();

        if ($others->count() !== 1) {
            return null;
        }

        $other = $others->first();

        return $this->activeUserForPartner($other) !== null ? $other : null;
    }

    /**
     * An active user account is required before a partner can be an approver.
     * The phone match keeps that account tied to the authoritative partner row
     * even where legacy user_id links were never populated.
     */
    private function activeUserForPartner(Partner $partner): ?User
    {
        $phoneKey = $this->phoneKey($partner->phone);
        if ($phoneKey === null) {
            return null;
        }

        $users = User::query()
            ->where('is_active', true)
            ->get(['id', 'phone'])
            ->filter(fn (User $user): bool => $this->phoneKey($user->phone) === $phoneKey)
            ->values();

        return $users->count() === 1 ? $users->first() : null;
    }

    /**
     * Canonical Indian mobile key shared by login-phone and partner-phone
     * matching. It follows the existing WhatsApp normalizer: a 10-digit local
     * mobile or a 12-digit 91-prefixed number becomes the same 10 digits.
     */
    private function phoneKey(mixed $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) ($phone ?? ''));

        if (! is_string($digits) || $digits === '') {
            return null;
        }

        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            $digits = substr($digits, 2);
        }

        return strlen($digits) === 10 && preg_match('/^[6-9]\d{9}$/', $digits) === 1
            ? $digits
            : null;
    }

    /**
     * @return list<Partner>
     */
    private function partnersMatchingPhone(?string $phoneKey): array
    {
        if ($phoneKey === null) {
            return [];
        }

        return Partner::query()
            ->get(['id', 'name', 'user_id', 'phone', 'status'])
            ->filter(fn (Partner $partner): bool => $this->phoneKey($partner->phone) === $phoneKey)
            ->values()
            ->all();
    }

    /**
     * The approved Spring Edge template maps body parameters by position. The
     * configured order and template name stay in config/services.php.
     *
     * @return list<string>
     */
    private function templateParameters(PartnerExpense $expense, string $url): array
    {
        $reference = $expense->reference !== null && $expense->reference !== ''
            ? ' (Ref: '.$expense->reference.')'
            : '';

        $values = [
            'expense_id' => 'Expense ID: '.$expense->id.$reference,
            'submitted_by' => 'Submitted by: '.($expense->partner?->name ?? 'Partner'),
            'date' => 'Expense date: '.$expense->expense_date?->format('d M Y'),
            'category' => 'Category: '.$expense->expense_category,
            'description' => 'Description: '.$expense->description,
            'amount' => 'Amount: '.Money::format($expense->amount),
            'expense_url' => $url,
        ];
        $order = config('services.whatsapp.partner_expense.approval_parameter_order', array_keys($values));

        return array_values(array_map(
            static fn (string $key): string => $values[$key] ?? '',
            is_array($order) ? $order : array_keys($values)
        ));
    }

    /**
     * A deep link into the existing Finance → Partner Expenses screen. It only
     * locates the expense after login; it carries no authority to decide.
     */
    private function expenseUrl(PartnerExpense $expense): string
    {
        return rtrim((string) config('app.frontend_url'), '/')
            .'/admin/finance?tab=expenses&expense_id='.$expense->id;
    }

    private function fail(string $message, string $field): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
