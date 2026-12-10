<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\BulkOrderRequest;
use App\Http\Resources\BulkOrderResource;
use App\Models\BulkOrder;
use App\Services\BulkOrderInvoicePdfGenerator;
use App\Services\BulkOrderInvoiceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class BulkOrderController extends Controller
{
    public function __construct(
        private readonly BulkOrderInvoiceService $invoices,
        private readonly BulkOrderInvoicePdfGenerator $pdf
    ) {
    }

    /**
     * GET /api/admin/bulk-orders
     *
     * Deliberately simple: newest first, paginated. No filters or dashboard
     * aggregates — the Bulk Orders page is a plain list.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $perPage = (int) ($validated['per_page'] ?? 20);

        $paginator = BulkOrder::query()
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->appends($request->query());

        return response()->json([
            'data' => BulkOrderResource::collection($paginator->items())->resolve(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ]);
    }

    /**
     * GET /api/admin/bulk-orders/{bulkOrder}
     */
    public function show(BulkOrder $bulkOrder): JsonResponse
    {
        return response()->json(['data' => new BulkOrderResource($bulkOrder)]);
    }

    /**
     * POST /api/admin/bulk-orders
     */
    public function store(BulkOrderRequest $request): JsonResponse
    {
        $data = $request->validated();

        $order = DB::transaction(fn (): BulkOrder => BulkOrder::create([
            'date' => $data['date'],
            'company' => $this->valueOrDefault($data['company'] ?? null, BulkOrder::DEFAULT_COMPANY),
            'address' => $data['address'] ?? null,
            'item_description' => $data['item_description'],
            'qty' => $data['qty'],
            'price' => $data['price'],
            'delivery_charges' => $data['delivery_charges'] ?? 0,
            'company_name' => $this->valueOrDefault($data['seller_name'] ?? null, BulkOrder::SELLER_NAME),
            'seller_address' => $data['seller_address'] ?? null,
            'seller_phone' => $this->nullableValue($data['seller_phone'] ?? null),
            'fssai_registration' => $this->valueOrDefault($data['fssai_registration'] ?? null, BulkOrder::SELLER_FSSAI),
            'udyam_registration' => $this->valueOrDefault($data['udyam_registration'] ?? null, BulkOrder::SELLER_UDYAM),
        ]));

        return response()->json(['data' => new BulkOrderResource($order)], 201);
    }

    /**
     * PUT/PATCH /api/admin/bulk-orders/{bulkOrder}
     */
    public function update(BulkOrderRequest $request, BulkOrder $bulkOrder): JsonResponse
    {
        $data = $request->validated();

        DB::transaction(function () use ($bulkOrder, $data): void {
            foreach (['date', 'address', 'item_description', 'qty', 'price', 'delivery_charges'] as $field) {
                if (array_key_exists($field, $data)) {
                    $bulkOrder->{$field} = $data[$field];
                }
            }

            if (array_key_exists('company', $data)) {
                $bulkOrder->company = $this->valueOrDefault($data['company'], BulkOrder::DEFAULT_COMPANY);
            }

            // Seller details are editable and saved with the order.
            if (array_key_exists('seller_name', $data)) {
                $bulkOrder->company_name = $this->valueOrDefault($data['seller_name'], BulkOrder::SELLER_NAME);
            }

            if (array_key_exists('seller_address', $data)) {
                $bulkOrder->seller_address = $data['seller_address'];
            }

            if (array_key_exists('seller_phone', $data)) {
                $bulkOrder->seller_phone = $this->nullableValue($data['seller_phone']);
            }

            if (array_key_exists('fssai_registration', $data)) {
                $bulkOrder->fssai_registration = $this->valueOrDefault($data['fssai_registration'], BulkOrder::SELLER_FSSAI);
            }

            if (array_key_exists('udyam_registration', $data)) {
                $bulkOrder->udyam_registration = $this->valueOrDefault($data['udyam_registration'], BulkOrder::SELLER_UDYAM);
            }

            $bulkOrder->save();
        });

        return response()->json(['data' => new BulkOrderResource($bulkOrder->fresh())]);
    }

    /**
     * DELETE /api/admin/bulk-orders/{bulkOrder}
     */
    public function destroy(BulkOrder $bulkOrder): JsonResponse
    {
        $bulkOrder->delete();

        return response()->json([
            'success' => true,
            'message' => 'Bulk order deleted successfully.',
        ]);
    }

    /**
     * GET /api/admin/bulk-orders/{bulkOrder}/invoice
     *
     * Returns the canonical invoice payload for HTML preview and guarantees an
     * invoice number exists (first call assigns it; later calls reuse it).
     */
    public function invoice(BulkOrder $bulkOrder): JsonResponse
    {
        $order = $this->invoices->ensureInvoiceNumber($bulkOrder);

        return response()->json(['data' => $this->invoices->payload($order)]);
    }

    /**
     * GET /api/admin/bulk-orders/{bulkOrder}/invoice/pdf
     */
    public function invoicePdf(BulkOrder $bulkOrder): Response
    {
        $order = $this->invoices->ensureInvoiceNumber($bulkOrder);

        return $this->pdfResponse($order, 'inline');
    }

    /**
     * GET /api/admin/bulk-orders/{bulkOrder}/invoice/download
     */
    public function invoiceDownload(BulkOrder $bulkOrder): Response
    {
        $order = $this->invoices->ensureInvoiceNumber($bulkOrder);

        return $this->pdfResponse($order, 'attachment');
    }

    private function pdfResponse(BulkOrder $order, string $disposition): Response
    {
        $binary = $this->pdf->generate($this->invoices->payload($order));

        $safeNumber = preg_replace('/[^A-Za-z0-9\-_]/', '', (string) $order->invoice_number) ?: 'invoice';
        $filename = 'BulkOrder-'.$safeNumber.'.pdf';

        return response($binary, 200)->withHeaders([
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition.'; filename="'.$filename.'"',
            'Content-Length' => (string) strlen($binary),
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function valueOrDefault(?string $value, string $default): string
    {
        $value = trim((string) $value);

        return $value === '' ? $default : $value;
    }

    private function nullableValue(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
