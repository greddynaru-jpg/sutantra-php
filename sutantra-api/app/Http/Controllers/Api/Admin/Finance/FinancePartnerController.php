<?php

namespace App\Http\Controllers\Api\Admin\Finance;

use App\Http\Controllers\Controller;
use App\Models\Partner;
use App\Services\Finance\FinanceLedgerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * Partner master. Write operations are restricted to SUPER_ADMIN by the route
 * middleware; ADMIN may read partner records for day-to-day entry.
 */
class FinancePartnerController extends Controller
{
    public function __construct(private readonly FinanceLedgerService $ledger)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in([Partner::STATUS_ACTIVE, Partner::STATUS_INACTIVE])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Partner::query()->with('user:id,name,email,phone');

        if (isset($data['search']) && $data['search'] !== '') {
            $search = trim($data['search']);
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        if (isset($data['status'])) {
            $query->where('status', $data['status']);
        }

        $partners = $query->orderBy('name')->orderBy('id')
            ->paginate((int) ($data['per_page'] ?? 20))
            ->withQueryString();

        return response()->json([
            'success' => true,
            'data' => $partners->items(),
            'meta' => [
                'currentPage' => $partners->currentPage(),
                'lastPage' => $partners->lastPage(),
                'perPage' => $partners->perPage(),
                'total' => $partners->total(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validatePartner($request);
        $partner = $this->ledger->createPartner($data, Auth::user());

        return response()->json([
            'success' => true,
            'message' => 'Partner created.',
            'data' => $partner->load('user:id,name,email,phone'),
        ], 201);
    }

    public function show(Partner $partner): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $partner->load('user:id,name,email,phone'),
        ]);
    }

    public function update(Request $request, Partner $partner): JsonResponse
    {
        $data = $this->validatePartner($request, $partner->id);
        $partner = $this->ledger->updatePartner($partner, $data, Auth::user());

        return response()->json([
            'success' => true,
            'message' => 'Partner updated.',
            'data' => $partner->load('user:id,name,email,phone'),
        ]);
    }

    public function setStatus(Request $request, Partner $partner): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in([Partner::STATUS_ACTIVE, Partner::STATUS_INACTIVE])],
        ]);

        $partner = $this->ledger->updatePartner(
            $partner,
            ['status' => $data['status']],
            Auth::user()
        );

        return response()->json([
            'success' => true,
            'message' => 'Partner status updated.',
            'data' => $partner,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePartner(Request $request, ?int $partnerId = null): array
    {
        $userRule = Rule::unique('partners', 'user_id');

        if ($partnerId !== null) {
            $userRule->ignore($partnerId);
        }

        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'user_id' => ['nullable', 'integer', 'exists:users,id', $userRule],
            'phone' => ['nullable', 'string', 'max:20'],
            'email' => ['nullable', 'email', 'max:150'],
            'status' => ['sometimes', Rule::in([Partner::STATUS_ACTIVE, Partner::STATUS_INACTIVE])],
            'joined_on' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
    }
}
