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
     */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'company' => ['nullable', 'string', 'max:150'],
            'item_description' => ['nullable', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'order_id' => ['nullable', 'integer', 'min:1'],
            'invoice_number' => ['nullable', 'string', 'max:40'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
            'invoice_status' => ['nullable', 'in:generated,not_generated'],
            'sort' => ['nullable', 'in:date,company,qty,price,item_total,grand_total,created_at'],
            'direction' => ['nullable', 'in:asc,desc'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        if (
            isset($filters['date_from'], $filters['date_to'])
            && $filters['date_from'] !== null
            && $filters['date_to'] !== null
            && $filters['date_from'] > $filters['date_to']
        ) {
            return response()->json([
                'message' => 'The start date cannot be after the end date.',
                'errors' => ['date_to' => ['The end date must be on or after the start date.']],
            ], 422);
        }

        $query = BulkOrder::query();

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);

            $query->where(function ($builder) use ($search): void {
                $like = '%'.$search.'%';
                $builder->where('company', 'like', $like)
                    ->orWhere('item_description', 'like', $like)
                    ->orWhere('address', 'like', $like)
                    ->orWhere('invoice_number', 'like', $like);

                if (ctype_digit($search)) {
                    $builder->orWhere('id', (int) $search);
                }
            });
        }

        if (! empty($filters['company'])) {
            $query->where('company', 'like', '%'.trim((string) $filters['company']).'%');
        }

        if (! empty($filters['item_description'])) {
            $query->where('item_description', 'like', '%'.trim((string) $filters['item_description']).'%');
        }

        if (! empty($filters['address'])) {
            $query->where('address', 'like', '%'.trim((string) $filters['address']).'%');
        }

        if (! empty($filters['order_id'])) {
            $query->whereKey((int) $filters['order_id']);
        }

        if (! empty($filters['invoice_number'])) {
            $query->where('invoice_number', 'like', '%'.trim((string) $filters['invoice_number']).'%');
        }

        if (! empty($filters['date_from'])) {
            $query->whereDate('date', '>=', $filters['date_from']);
        }

        if (! empty($filters['date_to'])) {
            $query->whereDate('date', '<=', $filters['date_to']);
        }

        if (($filters['invoice_status'] ?? null) === 'generated') {
            $query->whereNotNull('invoice_number')->where('invoice_number', '<>', '');
        } elseif (($filters['invoice_status'] ?? null) === 'not_generated') {
            $query->where(function ($builder): void {
                $builder->whereNull('invoice_number')->orWhere('invoice_number', '');
            });
        }

        $summaryRow = (clone $query)
            ->reorder()
            ->selectRaw(
                'COUNT(*) as total_orders, '
                .'COALESCE(SUM(qty), 0) as total_qty, '
                .'COALESCE(SUM(qty * price + delivery_charges), 0) as total_value, '
                ."COALESCE(SUM(CASE WHEN invoice_number IS NOT NULL AND invoice_number <> '' THEN 1 ELSE 0 END), 0) as total_invoices"
            )
            ->first();

        $sort = $filters['sort'] ?? 'date';
        $direction = $filters['direction'] ?? 'desc';
        $perPage = (int) ($filters['per_page'] ?? 20);

        match ($sort) {
            'item_total' => $query->orderByRaw('(qty * price) '.$direction),
            'grand_total' => $query->orderByRaw('(qty * price + delivery_charges) '.$direction),
            default => $query->orderBy($sort, $direction),
        };

        $query->orderByDesc('id');

        $paginator = $query->paginate($perPage)->appends($request->query());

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
            'summary' => [
                'totalOrders' => (int) $summaryRow->total_orders,
                'totalQty' => (float) $summaryRow->total_qty,
                'totalValue' => (float) $summaryRow->total_value,
                'totalInvoices' => (int) $summaryRow->total_invoices,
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
            'company' => $this->company($data['company'] ?? null),
            'address' => $data['address'] ?? null,
            'item_description' => $data['item_description'],
            'qty' => $data['qty'],
            'price' => $data['price'],
            'delivery_charges' => $data['delivery_charges'] ?? 0,
            'company_name' => BulkOrder::ISSUER_NAME,
            'fssai_registration' => BulkOrder::ISSUER_FSSAI,
            'udyam_registration' => BulkOrder::ISSUER_UDYAM,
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
                $bulkOrder->company = $this->company($data['company']);
            }

            // Issuer columns are intentionally preserved on update.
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

    private function company(?string $company): string
    {
        $company = trim((string) $company);

        return $company === '' ? BulkOrder::DEFAULT_COMPANY : $company;
    }
}
