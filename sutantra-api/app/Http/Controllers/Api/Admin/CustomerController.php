<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CustomerRequest;
use App\Http\Resources\CustomerResource;
use App\Models\Customer;
use App\Services\BusinessProfileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Customer business profiles. Login accounts are optional and are never
 * created here; an existing user may be linked, or a customer may exist with
 * no login at all.
 */
class CustomerController extends Controller
{
    public function __construct(private readonly BusinessProfileService $profiles)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in([Customer::STATUS_ACTIVE, Customer::STATUS_INACTIVE])],
        ]);

        $query = Customer::query()->with('user:id,name,email,phone');

        if ($request->filled('search')) {
            $term = '%'.trim((string) $request->query('search')).'%';

            $query->where(function ($search) use ($term): void {
                $search->where('name', 'like', $term)
                    ->orWhere('phone', 'like', $term)
                    ->orWhere('email', 'like', $term)
                    ->orWhere('customer_code', 'like', $term);
            });
        }

        if ($request->filled('status')) {
            $query->where('status', (string) $request->query('status'));
        }

        $customers = $query->orderBy('name')->orderBy('id')->get();

        return CustomerResource::collection($customers)->response();
    }

    public function store(CustomerRequest $request): JsonResponse
    {
        $customer = $this->profiles->createCustomer($request->validated(), $request->user());

        return (new CustomerResource($customer->load('user:id,name,email,phone')))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Customer $customer): JsonResponse
    {
        return (new CustomerResource($customer->load('user:id,name,email,phone')))->response();
    }

    public function update(CustomerRequest $request, Customer $customer): JsonResponse
    {
        $updated = $this->profiles->updateCustomer($customer, $request->validated(), $request->user());

        return (new CustomerResource($updated->load('user:id,name,email,phone')))->response();
    }

    public function setStatus(Request $request, Customer $customer): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in([Customer::STATUS_ACTIVE, Customer::STATUS_INACTIVE])],
        ]);

        $updated = $this->profiles->setCustomerStatus($customer, $data['status'], $request->user());

        return (new CustomerResource($updated->load('user:id,name,email,phone')))->response();
    }
}
