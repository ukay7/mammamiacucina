<?php

namespace Tests\Feature;

use App\Models\{GeneralSetting, Order, OrderSettlement};
use App\Services\{CustomerInvoicing, DeliveryQuote, DocumentTheme};
use Database\Seeders\DeliveryRateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class DocumentDeliveryDetailsTest extends TestCase
{
    use RefreshDatabase;

    protected function order(array $extra = []): Order
    {
        $order = Order::create($extra + [
            'checkout_token' => Str::uuid(), 'number' => 'MMC-ROUTE-QA', 'source' => 'website',
            'first_name' => 'Delivery', 'last_name' => 'Customer', 'email' => 'delivery@example.test', 'phone' => '123',
            'address' => '10 Original Warehouse', 'city' => 'Toronto', 'province' => 'ON', 'postal_code' => 'M1P 1A1', 'country' => 'Canada',
            'fulfillment' => 'delivery', 'delivery_service' => 'bullet', 'delivery_service_name' => 'Bullet',
            'delivery_from_postal' => 'M2N', 'delivery_to_postal' => 'M1P 1A1', 'delivery_from_zone' => 8, 'delivery_to_zone' => 3,
            'delivery_rate_cents' => 5876, 'subtotal_cents' => 1000, 'delivery_cents' => 5876, 'tax_cents' => 50, 'currency' => 'CAD',
            'payment_method' => 'cash', 'payment_status' => 'unpaid', 'status' => 'completed', 'ordered_at' => now(),
        ]);
        $order->items()->create(['name' => 'Sample cake', 'product_code' => 'ROUTE-1', 'qr_code' => 'ROUTE-100', 'quantity' => 1, 'unit_cents' => 1000, 'line_cents' => 1000]);

        return $order->fresh();
    }

    public function test_customer_documents_keep_the_quoted_delivery_and_tax_after_the_fuel_rate_changes(): void
    {
        $this->seed(DeliveryRateSeeder::class);
        $baseRate = DB::table('delivery_rates')->where(['service_code' => 'bullet', 'from_zone' => 8, 'to_zone' => 3]);
        $baseRate->update(['amount_cents' => 10000]);
        $settings = GeneralSetting::findOrFail(1);
        $settings->update(['delivery_tax_basis_points' => 1300]);
        $quote = app(DeliveryQuote::class)->quote('M2N', 'M1P', 'bullet', $settings);
        $deliveryTax = $settings->deliveryTaxFor($quote['delivery_cents']);
        $order = $this->order($quote + ['tax_cents' => $deliveryTax, 'delivery_tax_cents' => $deliveryTax,
            'tax_basis_points' => 0, 'delivery_tax_basis_points' => 1300]);
        $invoice = app(CustomerInvoicing::class)->issue($order);
        $receipt = OrderSettlement::create(['order_id' => $order->id, 'method' => 'cash', 'amount_cents' => 16255, 'note' => 'Full payment', 'created_at' => now()]);

        $settings->update(['fuel_surcharge_basis_points' => 0, 'delivery_tax_basis_points' => 500]);
        $this->assertEquals(10000, $baseRate->value('amount_cents'));
        $theme = app(DocumentTheme::class);
        $documents = [
            $theme->order($order->fresh(), asConfirmation: true),
            $theme->invoice($invoice->fresh()),
            $theme->order($order->fresh(), receipt: $receipt),
        ];
        foreach ($documents as $doc) {
            $this->assertSame('$135.00', $doc['totals']['Delivery']);
            $this->assertSame('$17.55', $doc['totals']['Delivery tax (13%)']);
            $this->assertSame('$152.55', $doc['totals']['Delivery incl. tax']);
            $this->assertSame('$162.55', $doc['totals']['Total CAD']);
            $html = view('documents.financial', ['doc' => $doc, 'pdf' => true])->render();
            $this->assertStringContainsString('$152.55', $html);
            $this->assertStringNotContainsStringIgnoringCase('fuel', $html);
            $this->assertStringNotContainsString('$100.00', $html);
            $this->assertStringNotContainsString('CAD 100.00', $html);
        }
    }

    public function test_invoice_keeps_issued_delivery_details_after_order_and_settings_change(): void
    {
        $order = $this->order();
        $invoice = app(CustomerInvoicing::class)->issue($order);
        $savedInvoice = $invoice->fresh()->getRawOriginal();
        $order->updateQuietly(['address' => '20 Replacement Warehouse', 'postal_code' => 'L6R 1A1',
            'delivery_service' => 'direct', 'delivery_service_name' => 'Direct', 'delivery_from_postal' => 'M4B',
            'delivery_to_postal' => 'L6R 1A1', 'delivery_from_zone' => 2, 'delivery_to_zone' => 9,
            'delivery_rate_cents' => 4000, 'delivery_cents' => 4000]);
        GeneralSetting::findOrFail(1)->update(['warehouse_postal_code' => 'M5V']);
        $theme = app(DocumentTheme::class);
        $doc = $theme->order($order->fresh(), $invoice->fresh());
        $html = view('documents.financial', ['doc' => $doc, 'pdf' => true])->render();
        foreach (['10 Original Warehouse', 'Courier: Bullet', 'From: M2N (Zone 8)', 'To: M1P 1A1 (Zone 3)', 'Saved route rate: CAD 58.76'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        foreach (['20 Replacement Warehouse', 'Direct', 'L6R 1A1', 'M4B', '40.00'] as $text) {
            $this->assertStringNotContainsString($text, $doc['delivery']);
        }
        $this->assertSame('$69.26', $doc['totals']['Original invoice total CAD']);
        $this->assertSame('$50.50', $doc['totals']['Current order total CAD']);
        $this->assertSame($savedInvoice, $invoice->fresh()->getRawOriginal());

        $receipt = OrderSettlement::create(['order_id' => $order->id, 'method' => 'cash', 'amount_cents' => 1000, 'note' => 'Payment for amended order', 'created_at' => now()]);
        foreach ([$theme->order($order->fresh()), $theme->order($order->fresh(), receipt: $receipt)] as $current) {
            $this->assertStringContainsString('20 Replacement Warehouse', $current['delivery']);
            $this->assertStringContainsString('Courier: Direct', $current['delivery']);
            $this->assertStringContainsString('Saved route rate: CAD 40.00', $current['delivery']);
            $this->assertStringNotContainsString('M2N', $current['delivery']);
        }
    }

    public function test_pickup_invoice_keeps_its_saved_pickup_address_and_hides_courier_details(): void
    {
        $order = $this->order(['fulfillment' => 'pickup', 'pickup_address' => 'Original pickup counter', 'delivery_cents' => 0]);
        $invoice = app(CustomerInvoicing::class)->issue($order);
        $order->updateQuietly(['pickup_address' => 'Replacement pickup counter']);
        GeneralSetting::findOrFail(1)->update(['pickup_address' => 'Current company counter']);
        $theme = app(DocumentTheme::class);
        $doc = $theme->order($order->fresh(), $invoice);
        $this->assertSame('Pick up: Original pickup counter', $doc['delivery']);
        $this->assertSame('$0.00', $doc['totals']['Delivery']);
        $this->assertSame('Pick up: Replacement pickup counter', $theme->order($order->fresh())['delivery']);
    }

    public function test_older_invoice_does_not_borrow_missing_route_details_from_current_order(): void
    {
        $order = $this->order();
        $invoice = app(CustomerInvoicing::class)->issue($order);
        $snapshot = $invoice->snapshot;
        foreach (['pickup_address', 'delivery_service', 'delivery_service_name', 'delivery_from_postal', 'delivery_to_postal', 'delivery_from_zone', 'delivery_to_zone', 'delivery_rate_cents'] as $field) {
            unset($snapshot['order'][$field]);
        }
        $invoice->update(['snapshot' => $snapshot]);
        $before = $invoice->fresh()->getRawOriginal();
        $doc = app(DocumentTheme::class)->order($order, $invoice->fresh());
        $this->assertSame('Delivery: 10 Original Warehouse, Toronto, ON, M1P 1A1, Canada', $doc['delivery']);
        $this->assertSame($before, $invoice->fresh()->getRawOriginal());
    }

    public function test_delivery_charge_remains_visible_when_other_changes_offset_it(): void
    {
        $order = $this->order(['fulfillment' => 'pickup', 'delivery_cents' => 0, 'tax_cents' => 0]);
        $invoice = app(CustomerInvoicing::class)->issue($order);
        $order->updateQuietly(['fulfillment' => 'delivery', 'delivery_cents' => 500, 'subtotal_cents' => 500]);

        $theme = app(DocumentTheme::class);
        $doc = $theme->invoice($invoice->fresh());
        $this->assertSame('$5.00', $doc['totals']['Additional delivery charge']);
        $this->assertSame('-$5.00', $doc['totals']['Other order adjustments']);
        $this->assertSame('$10.00', $doc['totals']['Current order total CAD']);
        $this->assertArrayNotHasKey('Current credit notes', $doc['totals']);

        $order->updateQuietly(['refund_credit_cents' => 200]);
        $doc = $theme->invoice($invoice->fresh());
        $this->assertSame('-$2.00', $doc['totals']['Current credit notes']);
        $this->assertSame('$8.00', $doc['totals']['Current adjusted order amount']);

        $order->updateQuietly(['delivery_cents' => 0]);
        $doc = $theme->invoice($invoice->fresh());
        $this->assertStringContainsString('Delivery date & time: To be confirmed', $doc['current_delivery']);
        $this->assertArrayNotHasKey('Additional delivery charge', $doc['totals']);
    }
}
