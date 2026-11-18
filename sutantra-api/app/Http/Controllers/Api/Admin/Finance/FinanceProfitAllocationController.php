<?php

namespace App\Http\Controllers\Api\Admin\Finance;

use App\Http\Controllers\Controller;
use App\Models\ProfitAllocation;
use App\Services\Finance\FinanceProfitService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * Closed-period profit allocation and distribution. Reads are available to
 * both administrator roles; creation, finalization, reversal and draft removal
 * are restricted to Super Admin by the route group.
 */
class FinanceProfitAllocationController extends Controller
{
    public function __construct(private readonly FinanceProfitService $profit)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in([
                ProfitAllocation::STATUS_DRAFT,
                ProfitAllocation::STATUS_FINALIZED,
                ProfitAllocation::STATUS_REVERSED,
            ])],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = ProfitAllocation::query()->with([
            'creator:id,name',
            'finalizer:id,name',
            'distributionAccount:id,name',
            'partners.partner:id,name',
            'partners.distributionTransaction:id,transaction_number',
        ]);

        if (isset($data['status'])) {
            $query->where('status', $data['status']);
        }

        if (isset($data['from'])) {
            $query->whereDate('period_end', '>=', $data['from']);
        }

        if (isset($data['to'])) {
            $query->whereDate('period_start', '<=', $data['to']);
        }

        $allocations = $query->orderByDesc('period_end')
            ->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 20))
            ->withQueryString();

        return response()->json([
            'success' => true,
            'data' => collect($allocations->items())
                ->map(fn (ProfitAllocation $allocation) => $this->payload($allocation))
                ->all(),
            'meta' => [
                'currentPage' => $allocations->currentPage(),
                'lastPage' => $allocations->lastPage(),
                'perPage' => $allocations->perPage(),
                'total' => $allocations->total(),
            ],
        ]);
    }

    public function show(ProfitAllocation $allocation): JsonResponse
    {
        $allocation->load([
            'creator:id,name',
            'finalizer:id,name',
            'reverser:id,name',
            'corrects:id,allocation_number',
            'corrections:id,allocation_number,status',
            'distributionAccount:id,name',
            'partners.partner:id,name',
            'partners.distributionTransaction:id,transaction_number,amount,direction,transaction_date',
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->payload($allocation),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'reversal_of_id' => ['nullable', 'integer', 'exists:profit_allocations,id'],
        ]);

        $allocation = $this->profit->createAllocation($data, Auth::user());

        return response()->json([
            'success' => true,
            'message' => 'Profit allocation draft created.',
            'data' => $this->payload($allocation),
        ], 201);
    }

    public function finalize(Request $request, ProfitAllocation $allocation): JsonResponse
    {
        $data = $request->validate([
            'account_id' => ['required', 'integer', 'exists:finance_accounts,id'],
        ]);

        $allocation = $this->profit->finalizeAllocation($allocation, $data, Auth::user());

        return response()->json([
            'success' => true,
            'message' => 'Profit allocation finalized and distributions posted.',
            'data' => $this->payload($allocation),
        ]);
    }

    public function reverse(Request $request, ProfitAllocation $allocation): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $allocation = $this->profit->reverseAllocation($allocation, Auth::user(), $data['reason']);

        return response()->json([
            'success' => true,
            'message' => 'Profit allocation reversed; compensating entries posted.',
            'data' => $this->payload($allocation),
        ]);
    }

    public function destroy(ProfitAllocation $allocation): JsonResponse
    {
        $this->profit->deleteDraft($allocation, Auth::user());

        return response()->json([
            'success' => true,
            'message' => 'Draft allocation removed.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(ProfitAllocation $allocation): array
    {
        return [
            'id' => $allocation->id,
            'allocationNumber' => $allocation->allocation_number,
            'periodStart' => $allocation->period_start?->toDateString(),
            'periodEnd' => $allocation->period_end?->toDateString(),
            'recognizedRevenue' => $allocation->recognized_revenue,
            'recordedOperatingExpenses' => $allocation->recorded_operating_expenses,
            'operatingProfit' => $allocation->operating_profit,
            'ruleKey' => $allocation->rule_key,
            'status' => $allocation->status,
            'notes' => $allocation->notes,
            'distributionAccount' => $allocation->distributionAccount
                ? ['id' => $allocation->distributionAccount->id, 'name' => $allocation->distributionAccount->name]
                : null,
            'reversalOfId' => $allocation->reversal_of_id,
            'reversalReason' => $allocation->reversal_reason,
            'createdBy' => $allocation->creator?->name,
            'finalizedAt' => $allocation->finalized_at?->toIso8601String(),
            'reversedAt' => $allocation->reversed_at?->toIso8601String(),
            'corrections' => $allocation->relationLoaded('corrections')
                ? $allocation->corrections->map(fn (ProfitAllocation $item) => [
                    'id' => $item->id,
                    'allocationNumber' => $item->allocation_number,
                    'status' => $item->status,
                ])->all()
                : [],
            'partners' => $allocation->partners->map(fn ($row) => [
                'id' => $row->id,
                'partnerId' => $row->partner_id,
                'partnerName' => $row->partner?->name,
                'sharePercentage' => $row->share_percentage,
                'allocatedAmount' => $row->allocated_amount,
                'distributionTransaction' => $row->distributionTransaction
                    ? [
                        'id' => $row->distributionTransaction->id,
                        'transactionNumber' => $row->distributionTransaction->transaction_number,
                    ]
                    : null,
            ])->all(),
        ];
    }
}
