<?php

namespace App\Http\Controllers\Api\Admin\Finance;

use App\Http\Controllers\Controller;
use App\Models\ProfitShareRule;
use App\Services\Finance\FinanceLedgerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Profit share configuration. The percentages are data, never code constants;
 * this controller only accepts and validates the effective-dated rule set.
 */
class FinanceShareRuleController extends Controller
{
    public function __construct(private readonly FinanceLedgerService $ledger)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'include_inactive' => ['nullable', 'boolean'],
        ]);

        $query = ProfitShareRule::query()->with('partner:id,name,status');

        if (! $request->boolean('include_inactive')) {
            $query->where('is_active', true);
        }

        $rules = $query->orderByDesc('effective_from')
            ->orderBy('rule_key')
            ->orderBy('partner_id')
            ->get()
            ->map(fn (ProfitShareRule $rule) => [
                'id' => $rule->id,
                'ruleKey' => $rule->rule_key,
                'partnerId' => $rule->partner_id,
                'partnerName' => $rule->partner?->name,
                'sharePercentage' => $rule->share_percentage,
                'effectiveFrom' => $rule->effective_from?->toDateString(),
                'effectiveTo' => $rule->effective_to?->toDateString(),
                'isActive' => (bool) $rule->is_active,
            ]);

        return response()->json([
            'success' => true,
            'data' => $rules,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'rule_key' => ['nullable', 'string', 'max:60', 'regex:/^[A-Za-z0-9_-]+$/'],
            'partners' => ['required', 'array', 'min:1'],
            'partners.*.partner_id' => ['required', 'integer', 'exists:partners,id'],
            'partners.*.share_percentage' => ['required', 'regex:/^\d{1,3}(\.\d{1,2})?$/'],
            'effective_from' => ['required', 'date'],
            'effective_to' => ['nullable', 'date', 'after_or_equal:effective_from'],
        ]);

        $rules = $this->ledger->createShareRules($data, Auth::user());

        return response()->json([
            'success' => true,
            'message' => 'Profit share rule saved.',
            'data' => $rules->map(fn (ProfitShareRule $rule) => [
                'id' => $rule->id,
                'ruleKey' => $rule->rule_key,
                'partnerId' => $rule->partner_id,
                'partnerName' => $rule->partner?->name,
                'sharePercentage' => $rule->share_percentage,
                'effectiveFrom' => $rule->effective_from?->toDateString(),
                'effectiveTo' => $rule->effective_to?->toDateString(),
                'isActive' => (bool) $rule->is_active,
            ]),
        ], 201);
    }

    public function retire(Request $request, string $ruleKey): JsonResponse
    {
        $data = $request->validate([
            'effective_to' => ['required', 'date'],
        ]);

        $count = $this->ledger->retireShareRuleSet(
            strtoupper($ruleKey),
            Auth::user(),
            $data['effective_to']
        );

        return response()->json([
            'success' => true,
            'message' => "{$count} profit share rule row(s) retired.",
            'data' => ['ruleKey' => strtoupper($ruleKey), 'rowsRetired' => $count],
        ]);
    }
}
