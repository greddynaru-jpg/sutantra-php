<?php

namespace Tests\Feature;

use App\Models\BulkOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BulkOrderTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
    }

    /**
     * @param  array<string,mixed>  $overrides
     * @return array<string,mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'date' => '2026-12-01',
            'company' => 'ENOVIX',
            'address' => "Plot 12, Sample Street\nHitech City\nHyderabad 500081",
            'item_description' => 'Premium Basmati Rice',
            'qty' => 10,
            'price' => 150,
            'delivery_charges' => 200,
        ], $overrides);
    }

    /**
     * @param  array<string,mixed>  $overrides
     */
    private function makeOrder(array $overrides = []): BulkOrder
    {
        return BulkOrder::create(array_merge([
            'date' => '2026-12-01',
            'company' => 'ENOVIX',
            'address' => "Line one\nLine two",
            'item_description' => 'Premium Basmati Rice',
            'qty' => 10,
            'price' => 150,
            'delivery_charges' => 200,
            'company_name' => BulkOrder::ISSUER_NAME,
            'fssai_registration' => BulkOrder::ISSUER_FSSAI,
            'udyam_registration' => BulkOrder::ISSUER_UDYAM,
        ], $overrides));
    }

    public function test_guest_cannot_access_bulk_orders(): void
    {
        $this->getJson('/api/admin/bulk-orders')->assertUnauthorized();
    }

    public function test_regular_user_cannot_access_bulk_orders(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_USER]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/admin/bulk-orders')
            ->assertForbidden();
    }

    public function test_creates_bulk_order_with_defaults_and_authoritative_totals(): void
    {
        $response = $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/admin/bulk-orders', $this->payload());

        $response->assertCreated();

        $data = $response->json('data');

        $this->assertSame('ENOVIX', $data['company']);
        $this->assertSame(BulkOrder::ISSUER_NAME, $data['companyName']);
        $this->assertSame(BulkOrder::ISSUER_FSSAI, $data['fssaiRegistration']);
        $this->assertSame(BulkOrder::ISSUER_UDYAM, $data['udyamRegistration']);
        $this->assertSame(1500.0, (float) $data['itemTotal']);
        $this->assertSame(200.0, (float) $data['deliveryCharges']);
        $this->assertSame(1700.0, (float) $data['grandTotal']);
        $this->assertFalse($data['invoiceGenerated']);

        $this->assertDatabaseHas('bulk_orders', [
            'id' => $data['id'],
            'company' => 'ENOVIX',
            'company_name' => BulkOrder::ISSUER_NAME,
            'fssai_registration' => BulkOrder::ISSUER_FSSAI,
            'udyam_registration' => BulkOrder::ISSUER_UDYAM,
        ]);
    }

    public function test_company_defaults_to_enovix_and_delivery_defaults_to_zero(): void
    {
        $payload = $this->payload(['company' => '', 'delivery_charges' => null]);
        unset($payload['delivery_charges']);

        $response = $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/admin/bulk-orders', $payload)
            ->assertCreated();

        $data = $response->json('data');

        $this->assertSame('ENOVIX', $data['company']);
        $this->assertSame(0.0, (float) $data['deliveryCharges']);
        $this->assertSame(1500.0, (float) $data['grandTotal']);
    }

    public function test_client_supplied_totals_and_issuer_are_ignored(): void
    {
        $payload = $this->payload([
            'item_total' => 1,
            'grand_total' => 1,
            'company_name' => 'HACKER INDUSTRIES',
            'fssai_registration' => '000',
            'udyam_registration' => '000',
        ]);

        $data = $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/admin/bulk-orders', $payload)
            ->assertCreated()
            ->json('data');

        $this->assertSame(BulkOrder::ISSUER_NAME, $data['companyName']);
        $this->assertSame(BulkOrder::ISSUER_FSSAI, $data['fssaiRegistration']);
        $this->assertSame(1500.0, (float) $data['itemTotal']);
        $this->assertSame(1700.0, (float) $data['grandTotal']);
    }

    public function test_validates_required_and_numeric_fields(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/bulk-orders', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['date', 'item_description', 'qty', 'price']);

        foreach ([
            ['qty' => 0],
            ['qty' => -1],
            ['price' => -1],
            ['delivery_charges' => -1],
            ['date' => '01/12/2026'],
        ] as $override) {
            $this->actingAs($admin, 'sanctum')
                ->postJson('/api/admin/bulk-orders', $this->payload($override))
                ->assertStatus(422);
        }
    }

    public function test_address_is_optional_and_multiline_is_preserved(): void
    {
        $admin = $this->admin();

        $withoutAddress = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/bulk-orders', $this->payload(['address' => null]))
            ->assertCreated()
            ->json('data');

        $this->assertNull($withoutAddress['address']);

        $address = "Plot 12, Sample Street\nHitech City\nHyderabad 500081";

        $withAddress = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/bulk-orders', $this->payload(['address' => $address]))
            ->assertCreated()
            ->json('data');

        $this->assertSame($address, $withAddress['address']);

        $show = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/bulk-orders/'.$withAddress['id'])
            ->assertOk()
            ->json('data');

        $this->assertSame($address, $show['address']);
    }

    public function test_update_recalculates_totals_and_preserves_issuer_details(): void
    {
        $order = $this->makeOrder();

        $response = $this->actingAs($this->admin(), 'sanctum')->putJson(
            '/api/admin/bulk-orders/'.$order->id,
            [
                'qty' => 3,
                'price' => 100,
                'delivery_charges' => 25,
                'company' => 'ACME CORP',
                'company_name' => 'HACKED',
                'fssai_registration' => '000',
                'udyam_registration' => '000',
            ]
        );

        $response->assertOk();

        $data = $response->json('data');

        $this->assertSame('ACME CORP', $data['company']);
        $this->assertSame(BulkOrder::ISSUER_NAME, $data['companyName']);
        $this->assertSame(BulkOrder::ISSUER_FSSAI, $data['fssaiRegistration']);
        $this->assertSame(BulkOrder::ISSUER_UDYAM, $data['udyamRegistration']);
        $this->assertSame(300.0, (float) $data['itemTotal']);
        $this->assertSame(325.0, (float) $data['grandTotal']);
    }

    public function test_delete_removes_the_bulk_order(): void
    {
        $order = $this->makeOrder();

        $this->actingAs($this->admin(), 'sanctum')
            ->deleteJson('/api/admin/bulk-orders/'.$order->id)
            ->assertOk();

        $this->assertDatabaseMissing('bulk_orders', ['id' => $order->id]);
    }

    public function test_index_supports_filters_sorting_and_summary(): void
    {
        $rice = $this->makeOrder([
            'company' => 'ENOVIX',
            'date' => '2026-12-01',
            'item_description' => 'Basmati Rice',
            'address' => 'Hyderabad',
            'qty' => 10,
            'price' => 100,
            'delivery_charges' => 0,
        ]);

        $this->makeOrder([
            'company' => 'ACME',
            'date' => '2026-11-15',
            'item_description' => 'Whole Wheat',
            'address' => 'Mumbai',
            'qty' => 5,
            'price' => 200,
            'delivery_charges' => 50,
        ]);

        $this->makeOrder([
            'company' => 'ENOVIX',
            'date' => '2026-10-01',
            'item_description' => 'Sugar',
            'address' => 'Chennai',
            'qty' => 2,
            'price' => 300,
            'delivery_charges' => 0,
        ]);

        $admin = $this->admin();

        $all = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/bulk-orders')
            ->assertOk()
            ->json();

        $this->assertSame(3, $all['meta']['total']);
        $this->assertSame(3, $all['summary']['totalOrders']);
        $this->assertSame(17.0, (float) $all['summary']['totalQty']);
        $this->assertSame(2650.0, (float) $all['summary']['totalValue']);
        $this->assertSame(0, $all['summary']['totalInvoices']);

        $byCompany = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/bulk-orders?company=ENOVIX')
            ->assertOk()
            ->json();

        $this->assertSame(2, $byCompany['meta']['total']);

        $byDate = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/bulk-orders?date_from=2026-11-01&date_to=2026-12-31')
            ->assertOk()
            ->json();

        $this->assertSame(2, $byDate['meta']['total']);

        $bySearch = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/bulk-orders?search=Rice')
            ->assertOk()
            ->json();

        $this->assertSame(1, $bySearch['meta']['total']);

        $byId = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/bulk-orders?order_id='.$rice->id)
            ->assertOk()
            ->json();

        $this->assertSame(1, $byId['meta']['total']);

        $notGenerated = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/bulk-orders?invoice_status=not_generated')
            ->assertOk()
            ->json();

        $this->assertSame(3, $notGenerated['meta']['total']);

        $sorted = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/bulk-orders?sort=grand_total&direction=desc')
            ->assertOk()
            ->json();

        $this->assertSame(1050.0, (float) $sorted['data'][0]['grandTotal']);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/bulk-orders?date_from=2026-12-31&date_to=2026-01-01')
            ->assertStatus(422);
    }

    public function test_invoice_number_is_assigned_once_and_tracked(): void
    {
        $order = $this->makeOrder();
        $admin = $this->admin();

        $first = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/bulk-orders/'.$order->id.'/invoice')
            ->assertOk()
            ->json('data');

        $number = $first['invoiceNumber'];

        $this->assertMatchesRegularExpression('/^BULKINV-\d{4,}$/', $number);
        $this->assertNotEmpty($first['invoiceDate']);
        $this->assertSame('ENOVIX', $first['billTo']['company']);
        $this->assertSame(['Line one', 'Line two'], $first['billTo']['addressLines']);

        $second = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/bulk-orders/'.$order->id.'/invoice')
            ->assertOk()
            ->json('data');

        $this->assertSame($number, $second['invoiceNumber']);

        $this->assertDatabaseHas('bulk_orders', [
            'id' => $order->id,
            'invoice_number' => $number,
        ]);

        $this->assertNotNull(BulkOrder::query()->find($order->id)->invoice_generated_at);

        $summary = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/bulk-orders')
            ->assertOk()
            ->json('summary');

        $this->assertSame(1, $summary['totalInvoices']);
    }

    public function test_invoice_pdf_preview_and_download_return_pdf(): void
    {
        $order = $this->makeOrder();
        $admin = $this->admin();

        $inline = $this->actingAs($admin, 'sanctum')
            ->get('/api/admin/bulk-orders/'.$order->id.'/invoice/pdf');

        $inline->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $inline->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF-', (string) $inline->getContent());
        $this->assertStringContainsString('inline', (string) $inline->headers->get('Content-Disposition'));

        $download = $this->actingAs($admin, 'sanctum')
            ->get('/api/admin/bulk-orders/'.$order->id.'/invoice/download');

        $download->assertOk();
        $this->assertStringStartsWith('%PDF-', (string) $download->getContent());
        $this->assertStringContainsString('attachment', (string) $download->headers->get('Content-Disposition'));

        // Both requests reuse the same invoice number (no duplicates).
        $order->refresh();
        $this->assertNotNull($order->invoice_number);
    }
}
