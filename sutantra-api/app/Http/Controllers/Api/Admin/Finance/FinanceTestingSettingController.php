<?php

namespace App\Http\Controllers\Api\Admin\Finance;

use App\Http\Controllers\Controller;
use App\Models\FinanceTestingSetting;
use App\Services\Finance\FinanceTestingSettingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * TEMPORARY controller for the finance testing controls. The write route is
 * SUPER_ADMIN-only; reads are available to the existing finance administrator roles.
 */
final class FinanceTestingSettingController extends Controller
{
    public function __construct(private readonly FinanceTestingSettingService $settings)
    {
    }

    public function show(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->settings->payload($this->settings->current()),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'environment' => ['required', Rule::in(FinanceTestingSetting::ENVIRONMENTS)],
            'whatsapp_enabled' => ['required', 'boolean'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $setting = $this->settings->update($data, Auth::user());

        return response()->json([
            'success' => true,
            'message' => 'Finance testing controls updated.',
            'data' => $this->settings->payload($setting),
        ]);
    }
}
