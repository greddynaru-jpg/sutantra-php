<?php

namespace App\Http\Controllers\Api\Admin\Finance;

use App\Http\Controllers\Controller;
use App\Models\PartnerLoan;
use App\Services\Finance\FinanceLedgerService;
use App\Services\Finance\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class FinanceLoanController extends Controller
{
    public function __construct(private readonly FinanceLedgerService $ledger)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'partner_id' => ['nullable', 'integer', 'exists:partners,id'],
            'direction' => ['nullable', Rule::in([PartnerLoan::DIRECTION_IN, PartnerLoan::DIRECTION_OUT])],
            'status' => ['nullable', Rule::in([PartnerLoan::STATUS_OPEN, PartnerLoan::STATUS_CLOSED])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = PartnerLoan::query()->with('partner:id,name');

        foreach (['partner_id', 'direction', 'status'] as $field) {
            if (isset($data[$field])) {
                $query->where($field, $data[$field]);
            }
        }

        $loans = $query->orderByDesc('started_on')->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 20))
            ->withQueryString();

        $payload = collect($loans->items())->map(fn (PartnerLoan $loan) => [
            'id' => $loan->id,
            'loanNumber' => $loan->loan_number,
            'partnerId' => $loan->partner_id,
            'partnerName' => $loan->partner?->name,
            'direction' => $loan->direction,
            'principal' => $loan->principal,
            'outstandingPrincipal' => Money::fromMinor($this->ledger->loanOutstandingMinor($loan)),
            'status' => $loan->status,
            'startedOn' => $loan->started_on?->toDateString(),
            'dueOn' => $loan->due_on?->toDateString(),
        ])->all();

        return response()->json([
            'success' => true,
            'data' => $payload,
            'meta' => [
                'currentPage' => $loans->currentPage(),
                'lastPage' => $loans->lastPage(),
                'perPage' => $loans->perPage(),
                'total' => $loans->total(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'partner_id' => ['required', 'integer', 'exists:partners,id'],
            'account_id' => ['nullable', 'integer', 'exists:finance_accounts,id'],
            'direction' => ['required', Rule::in([PartnerLoan::DIRECTION_IN, PartnerLoan::DIRECTION_OUT])],
            'principal' => ['required', 'regex:/^\d{1,12}(\.\d{1,2})?$/'],
            'interest_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'started_on' => ['required', 'date'],
            'due_on' => ['nullable', 'date', 'after_or_equal:started_on'],
            'reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $loan = $this->ledger->createLoan($data, Auth::user());
        $loan->load('partner:id,name');

        return response()->json([
            'success' => true,
            'message' => 'Partner loan created.',
            'data' => [
                'id' => $loan->id,
                'loanNumber' => $loan->loan_number,
                'partnerId' => $loan->partner_id,
                'partnerName' => $loan->partner?->name,
                'direction' => $loan->direction,
                'principal' => $loan->principal,
                'outstandingPrincipal' => Money::fromMinor($this->ledger->loanOutstandingMinor($loan)),
                'status' => $loan->status,
                'startedOn' => $loan->started_on?->toDateString(),
                'dueOn' => $loan->due_on?->toDateString(),
            ],
        ], 201);
    }

    public function show(PartnerLoan $loan): JsonResponse
    {
        $loan->load([
            'partner:id,name',
            'account:id,name,type',
            'transactions' => fn ($query) => $query->orderByDesc('transaction_date')->orderByDesc('id'),
        ]);

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $loan->id,
                'loanNumber' => $loan->loan_number,
                'partnerId' => $loan->partner_id,
                'partnerName' => $loan->partner?->name,
                'direction' => $loan->direction,
                'principal' => $loan->principal,
                'outstandingPrincipal' => Money::fromMinor($this->ledger->loanOutstandingMinor($loan)),
                'interestRate' => $loan->interest_rate,
                'status' => $loan->status,
                'startedOn' => $loan->started_on?->toDateString(),
                'dueOn' => $loan->due_on?->toDateString(),
                'reference' => $loan->reference,
                'notes' => $loan->notes,
                'transactions' => $loan->transactions,
            ],
        ]);
    }
}
