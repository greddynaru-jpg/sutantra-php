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
            'seller_name' => 'LMN HOME FOODS',
            'seller_address' => "12 Market Road\nHyderabad 500001",
            'seller_phone' => '+91 98765 43210',
            'fssai_registration' => '23626028000989',
            'udyam_registration' => 'UDYAM-TS-09-0258019',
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
            'company_name' => BulkOrder::SELLER_NAME,
            'seller_address' => "12 Market Road\nHyderabad 500001",
            'seller_phone' => '+91 98765 43210',
            'fssai_registration' => BulkOrder::SELLER_FSSAI,
            'udyam_registration' => BulkOrder::SELLER_UDYAM,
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

    public function test_creates_bulk_order_with_editable_seller_details_and_totals(): void
    {
        $response = $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/admin/bulk-orders', $this->payload());

        $response->assertCreated();

        $data = $response->json('data');

        $this->assertSame('ENOVIX', $data['company']);
        $this->assertSame('LMN HOME FOODS', $data['sellerName']);
        $this->assertSame("12 Market Road\nHyderabad 500001", $data['sellerAddress']);
        $this->assertSame('+91 98765 43210', $data['sellerPhone']);
        $this->assertSame('23626028000989', $data['fssaiRegistration']);
        $this->assertSame('UDYAM-TS-09-0258019', $data['udyamRegistration']);
        $this->assertSame(1500.0, (float) $data['itemTotal']);
        $this->assertSame(200.0, (float) $data['deliveryCharges']);
        $this->assertSame(1700.0, (float) $data['grandTotal']);
        $this->assertFalse($data['invoiceGenerated']);

        $this->assertDatabaseHas('bulk_orders', [
            'id' => $data['id'],
            'company' => 'ENOVIX',
            'company_name' => 'LMN HOME FOODS',
            'seller_address' => "12 Market Road\nHyderabad 500001",
            'seller_phone' => '+91 98765 43210',
            'fssai_registration' => '23626028000989',
            'udyam_registration' => 'UDYAM-TS-09-0258019',
        ]);
    }

    public function test_seller_and_company_defaults_apply_and_delivery_defaults_to_zero(): void
    {
        $payload = $this->payload([
            'company' => '',
            'seller_name' => '',
            'seller_address' => null,
            'seller_phone' => '   ',
            'fssai_registration' => '',
            'udyam_registration' => '',
        ]);
        unset($payload['delivery_charges']);

        $data = $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/admin/bulk-orders', $payload)
            ->assertCreated()
            ->json('data');

        $this->assertSame('ENOVIX', $data['company']);
        $this->assertSame(BulkOrder::SELLER_NAME, $data['sellerName']);
        $this->assertNull($data['sellerAddress']);
        $this->assertNull($data['sellerPhone']);
        $this->assertSame(BulkOrder::SELLER_FSSAI, $data['fssaiRegistration']);
        $this->assertSame(BulkOrder::SELLER_UDYAM, $data['udyamRegistration']);
        $this->assertSame(0.0, (float) $data['deliveryCharges']);
        $this->assertSame(1500.0, (float) $data['grandTotal']);
    }

    public function test_client_supplied_totals_are_ignored(): void
    {
        $payload = $this->payload([
            'item_total' => 1,
            'grand_total' => 1,
        ]);

        $data = $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/admin/bulk-orders', $payload)
            ->assertCreated()
            ->json('data');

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

    public function test_address_is_optional_and_multiline_addresses_are_preserved(): void
    {
        $admin = $this->admin();

        $withoutAddress = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/bulk-orders', $this->payload([
                'address' => null,
                'seller_address' => null,
            ]))
            ->assertCreated()
            ->json('data');

        $this->assertNull($withoutAddress['address']);
        $this->assertNull($withoutAddress['sellerAddress']);

        $billingAddress = "Plot 12, Sample Street\nHitech City\nHyderabad 500081";
        $sellerAddress = "12 Market Road\nHyderabad 500001";

        $withAddress = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/bulk-orders', $this->payload([
                'address' => $billingAddress,
                'seller_address' => $sellerAddress,
            ]))
            ->assertCreated()
            ->json('data');

        $this->assertSame($billingAddress, $withAddress['address']);
        $this->assertSame($sellerAddress, $withAddress['sellerAddress']);

        $show = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/bulk-orders/'.$withAddress['id'])
            ->assertOk()
            ->json('data');

        $this->assertSame($billingAddress, $show['address']);
        $this->assertSame($sellerAddress, $show['sellerAddress']);
    }

    public function test_update_recalculates_totals_and_saves_edited_seller_details(): void
    {
        $order = $this->makeOrder();

        $response = $this->actingAs($this->admin(), 'sanctum')->putJson(
            '/api/admin/bulk-orders/'.$order->id,
            [
                'qty' => 3,
                'price' => 100,
                'delivery_charges' => 25,
                'company' => 'ACME CORP',
                'address' => "99 Buyer Road\nPune 411001",
                'seller_name' => 'ACME SELLER',
                'seller_address' => "99 Seller Lane\nMumbai 400001",
                'seller_phone' => '+91 90000 00001',
                'fssai_registration' => '111222333',
                'udyam_registration' => 'UDYAM-MH-00-0000001',
            ]
        );

        $response->assertOk();

        $data = $response->json('data');

        $this->assertSame('ACME CORP', $data['company']);
        $this->assertSame("99 Buyer Road\nPune 411001", $data['address']);
        $this->assertSame('ACME SELLER', $data['sellerName']);
        $this->assertSame("99 Seller Lane\nMumbai 400001", $data['sellerAddress']);
        $this->assertSame('+91 90000 00001', $data['sellerPhone']);
        $this->assertSame('111222333', $data['fssaiRegistration']);
        $this->assertSame('UDYAM-MH-00-0000001', $data['udyamRegistration']);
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

    public function test_index_lists_orders_newest_first_without_filter_dashboard(): void
    {
        $old = $this->makeOrder(['date' => '2026-10-01', 'item_description' => 'Sugar']);
        $new = $this->makeOrder(['date' => '2026-12-01', 'item_description' => 'Rice']);
        $middle = $this->makeOrder(['date' => '2026-11-01', 'item_description' => 'Wheat']);

        $response = $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/admin/bulk-orders')
            ->assertOk()
            ->json();

        $this->assertSame(3, $response['meta']['total']);
        $this->assertSame(
            [$new->id, $middle->id, $old->id],
            array_column($response['data'], 'id')
        );
        $this->assertArrayNotHasKey('summary', $response);
    }

    public function test_invoice_number_is_assigned_once_and_uses_saved_seller_details(): void
    {
        $order = $this->makeOrder([
            'company_name' => 'CUSTOM SELLER PVT LTD',
            'seller_address' => "77 Seller Street\nChennai 600001",
            'seller_phone' => '+91 90000 00007',
            'fssai_registration' => '999888777',
            'udyam_registration' => 'UDYAM-TN-00-0000007',
        ]);
        $admin = $this->admin();

        $first = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/bulk-orders/'.$order->id.'/invoice')
            ->assertOk()
            ->json('data');

        $number = $first['invoiceNumber'];

        $this->assertMatchesRegularExpression('/^BULKORD-\d{12}-[A-Z0-9]{4}$/', $number);
        $this->assertNotEmpty($first['invoiceDate']);
        $this->assertSame('CUSTOM SELLER PVT LTD', $first['seller']['name']);
        $this->assertSame("77 Seller Street\nChennai 600001", $first['seller']['address']);
        $this->assertSame(['77 Seller Street', 'Chennai 600001'], $first['seller']['addressLines']);
        $this->assertSame('+91 90000 00007', $first['seller']['phone']);
        $this->assertSame('999888777', $first['seller']['fssai']);
        $this->assertSame('UDYAM-TN-00-0000007', $first['seller']['udyam']);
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

        // The generated number is visible in the list response, which feeds
        // the Invoice Number column.
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/bulk-orders')
            ->assertOk()
            ->assertJsonPath('data.0.invoiceNumber', $number)
            ->assertJsonPath('data.0.invoiceGenerated', true);

        $this->assertNotNull(BulkOrder::query()->find($order->id)->invoice_generated_at);
        $this->assertSame(1, BulkOrder::query()->count());
    }

    public function test_editing_an_order_does_not_generate_or_replace_the_invoice_number(): void
    {
        $order = $this->makeOrder();
        $admin = $this->admin();

        $number = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/bulk-orders/'.$order->id.'/invoice')
            ->assertOk()
            ->json('data.invoiceNumber');

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/admin/bulk-orders/'.$order->id, [
                'item_description' => 'Edited item',
                'qty' => 4,
                'price' => 75,
            ])
            ->assertOk()
            ->assertJsonPath('data.invoiceNumber', $number);

        $this->assertSame($number, BulkOrder::query()->find($order->id)->invoice_number);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/bulk-orders/'.$order->id.'/invoice')
            ->assertOk()
            ->assertJsonPath('data.invoiceNumber', $number);
    }

    public function test_each_bulk_order_receives_a_different_invoice_number(): void
    {
        $admin = $this->admin();
        $first = $this->makeOrder();
        $second = $this->makeOrder();

        $firstNumber = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/bulk-orders/'.$first->id.'/invoice')
            ->assertOk()
            ->json('data.invoiceNumber');

        $secondNumber = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/bulk-orders/'.$second->id.'/invoice')
            ->assertOk()
            ->json('data.invoiceNumber');

        $this->assertNotSame($firstNumber, $secondNumber);
        $this->assertSame(2, BulkOrder::query()->whereNotNull('invoice_number')->count());
    }

    public function test_invoice_pdf_keeps_the_seller_address_on_one_line_above_fssai(): void
    {
        $address = "E-703, ACCURATE WIND CHIMES, NARSINGI, HYDERABAD, TELANGANA – 500075, INDIA";
        $order = $this->makeOrder(['seller_address' => $address]);

        $content = (string) $this->actingAs($this->admin(), 'sanctum')
            ->get('/api/admin/bulk-orders/'.$order->id.'/invoice/pdf')
            ->assertOk()
            ->getContent();

        // The PDF writer converts the en dash to ASCII, but the complete
        // address must remain one uninterrupted text line.
        $normalized = 'E-703, ACCURATE WIND CHIMES, NARSINGI, HYDERABAD, TELANGANA - 500075, INDIA';
        $this->assertSame(1, substr_count($content, $normalized));
        $this->assertStringContainsString('FSSAI Registration No: '.BulkOrder::SELLER_FSSAI, $content);

        preg_match_all(
            '/BT \/F\d ([\d.]+) Tf [\d.]+ [\d.]+ [\d.]+ rg ([\d.]+) ([\d.]+) Td \((.*?)\) Tj ET/s',
            $content,
            $matches,
            PREG_SET_ORDER
        );

        $addressLine = null;
        $fssaiLine = null;
        $invoiceNumberLine = null;

        foreach ($matches as $match) {
            if (str_contains($match[4], 'E-703')) {
                $addressLine = $match;
            }

            if (str_contains($match[4], 'FSSAI Registration No:')) {
                $fssaiLine = $match;
            }

            if (str_contains($match[4], 'Invoice No:')) {
                $invoiceNumberLine = $match;
            }
        }

        $this->assertNotNull($addressLine, 'The seller address was not rendered as a single PDF text line.');
        $this->assertNotNull($fssaiLine, 'The FSSAI line was not rendered in the PDF.');
        $this->assertNotNull($invoiceNumberLine, 'The invoice metadata line was not rendered in the PDF.');

        $addressY = (float) $addressLine[3];
        $fssaiY = (float) $fssaiLine[3];
        $addressX = (float) $addressLine[2];
        $addressSize = (float) $addressLine[1];
        $invoiceNumberX = (float) $invoiceNumberLine[2];
        $addressRight = $addressX + (strlen($normalized) * $addressSize * 0.51);

        // FSSAI must sit below the address with a safe baseline gap, and the
        // one-line address must stop before the right-hand metadata column.
        $this->assertGreaterThanOrEqual(12.0, $addressY - $fssaiY);
        $this->assertLessThanOrEqual($invoiceNumberX - 6.0, $addressRight);
    }

    public function test_invoice_pdf_uses_saved_seller_details_for_preview_and_download(): void
    {
        $order = $this->makeOrder([
            'company_name' => 'CUSTOM SELLER PVT LTD',
            'seller_address' => "77 Seller Street\nChennai 600001",
            'seller_phone' => '+91 90000 00007',
        ]);
        $admin = $this->admin();

        $inline = $this->actingAs($admin, 'sanctum')
            ->get('/api/admin/bulk-orders/'.$order->id.'/invoice/pdf');

        $inline->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $inline->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF-', (string) $inline->getContent());
        $this->assertStringContainsString('inline', (string) $inline->headers->get('Content-Disposition'));

        // The generated PDF must carry the seller details saved with this order.
        $content = (string) $inline->getContent();
        $this->assertStringContainsString('CUSTOM SELLER PVT LTD', $content);
        $this->assertStringContainsString('77 Seller Street, Chennai 600001', $content);
        $this->assertStringContainsString('Phone: +91 90000 00007', $content);

        $order->refresh();
        $number = $order->invoice_number;
        $this->assertNotNull($number);

        $download = $this->actingAs($admin, 'sanctum')
            ->get('/api/admin/bulk-orders/'.$order->id.'/invoice/download');

        $download->assertOk();
        $this->assertStringStartsWith('%PDF-', (string) $download->getContent());
        $this->assertStringContainsString('attachment', (string) $download->headers->get('Content-Disposition'));

        // Preview/download reuse the same order and invoice number (no duplicates).
        $order->refresh();
        $this->assertSame($number, $order->invoice_number);
        $this->assertSame(1, BulkOrder::query()->count());
    }
}
