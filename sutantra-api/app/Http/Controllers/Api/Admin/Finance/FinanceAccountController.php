<?php

namespace App\Http\Controllers\Api\Admin\Finance;

use App\Http\Controllers\Controller;
use App\Models\FinanceAccount;
use App\Services\Finance\FinanceLedgerService;
use App\Services\Finance\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * Finance account master. Creation and editing are Super-Admin-only; both
 * administrator roles can read accounts for entry and reporting.
 */
class FinanceAccountController extends Controller
{
    private const TYPES = [
        FinanceAccount::TYPE_BANK,
        FinanceAccount::TYPE_CASH,
        FinanceAccount::TYPE_UPI,
        FinanceAccount::TYPE_WALLET,
        FinanceAccount::TYPE_OTHER,
    ];

    public function __construct(private readonly FinanceLedgerService $ledger)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'include_inactive' => ['nullable', 'boolean'],
        ]);

        $query = FinanceAccount::query();

        if (! ($data['include_inactive'] ?? false)) {
            $query->where('is_active', true);
        }

        $accounts = $query->orderBy('name')->get()->map(function (FinanceAccount $account) {
            return [
                'id' => $account->id,
                'name' => $account->name,
                'type' => $account->type,
                'accountNumberLast4' => $account->account_number_last4,
                'ifsc' => $account->ifsc,
                'openingBalance' => $account->opening_balance,
                'balance' => Money::fromMinor($this->ledger->accountBalanceMinor($account)),
                'currency' => $account->currency,
                'isActive' => (bool) $account->is_active,
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $accounts,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validateAccount($request);
        $account = $this->ledger->createAccount($data, Auth::user());

        return response()->json([
            'success' => true,
            'message' => 'Finance account created.',
            'data' => $account,
        ], 201);
    }

    public function show(FinanceAccount $account): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'id' => $account->id,
                'name' => $account->name,
                'type' => $account->type,
                'accountNumberLast4' => $account->account_number_last4,
                'ifsc' => $account->ifsc,
                'openingBalance' => $account->opening_balance,
                'balance' => Money::fromMinor($this->ledger->accountBalanceMinor($account)),
                'currency' => $account->currency,
                'isActive' => (bool) $account->is_active,
            ],
        ]);
    }

    public function update(Request $request, FinanceAccount $account): JsonResponse
    {
        $data = $this->validateAccount($request, $account->id);
        $account = $this->ledger->updateAccount($account, $data, Auth::user());

        return response()->json([
            'success' => true,
            'message' => 'Finance account updated.',
            'data' => $account,
        ]);
    }

    public function setActive(Request $request, FinanceAccount $account): JsonResponse
    {
        $data = $request->validate([
            'is_active' => ['required', 'boolean'],
        ]);

        $account = $this->ledger->updateAccount(
            $account,
            ['is_active' => $data['is_active']],
            Auth::user()
        );

        return response()->json([
            'success' => true,
            'message' => 'Finance account status updated.',
            'data' => $account,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateAccount(Request $request, ?int $accountId = null): array
    {
        $nameRule = Rule::unique('finance_accounts', 'name');

        if ($accountId !== null) {
            $nameRule->ignore($accountId);
        }

        return $request->validate([
            'name' => ['required', 'string', 'max:120', $nameRule],
            'type' => ['sometimes', Rule::in(self::TYPES)],
            'account_number_last4' => ['nullable', 'digits:4'],
            'ifsc' => ['nullable', 'string', 'max:20'],
            'opening_balance' => ['sometimes', 'regex:/^-?\d{1,12}(\.\d{1,2})?$/'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }
}
