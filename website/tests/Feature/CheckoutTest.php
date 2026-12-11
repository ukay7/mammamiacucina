<?php

namespace Tests\Feature;

use App\Models\GeneralSetting;
use App\Models\Order;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class CheckoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void { parent::setUp(); $this->actingAs(User::factory()->create(['email'=>'jane@example.test','account_type'=>'individual','phone'=>'555123','role_id'=>Role::where('name','Customer')->value('id'),'is_active'=>true])); }
    private function prepareOrder(): array
    {
        $p = Product::create(['category_id' => 1, 'slug' => 'order-cake', 'premium_marketing_name' => 'Order Cake', 'qr_code' => 'ORDER', 'is_active' => true, 'total_selling_price_cad' => '10.695']);
        $p->inventory()->create(['quantity_on_hand' => 10]);
        $this->postJson(route('cart.add', $p), ['quantity' => 2])->assertOk();
        $this->get('/checkout')->assertOk()->assertSee('Cash on delivery');

        return [$p, ['checkout_token' => session('checkout_token'), 'first_name' => 'Jane', 'last_name' => 'Doe', 'email' => 'jane@example.test', 'phone' => '555-1234', 'address' => '123 Main Street', 'city' => 'Toronto', 'province' => 'Ontario', 'postal_code' => 'M1M 1M1', 'country' => 'Canada', 'notes' => 'Ring the bell']];
    }

    public function test_order_saved_once_with_snapshots_cash_and_stock_history(): void
    {
        [$p,$d] = $this->prepareOrder();
        $d['subtotal_cents'] = 1;
        $d['payment_method'] = 'cash';
        $this->post('/checkout', $d)->assertRedirect('/order-success')->assertSessionMissing('storefront_cart');
        $order = Order::firstOrFail();
        $this->assertSame('mmc-'.$order->id, $order->number);
        $this->assertEquals(2140, $order->subtotal_cents);
        $this->assertSame('cash', $order->payment_method);
        $this->assertSame('parked_admin',$order->status);
        $this->assertEquals(0,$order->warehouse_round);
        $this->assertNull($order->warehouse_sent_at);
        $this->assertSame('unpaid', $order->payment_status);
        $this->assertEquals(0, $order->tax_cents);
        $this->assertEquals(0, $order->delivery_cents);
        $this->assertSame('8.000', $p->inventory()->first()->quantity_on_hand);
        $this->assertDatabaseHas('inventory_movements', ['product_id' => $p->id, 'quantity_change' => -2]);
        $this->assertDatabaseHas('order_items', ['order_id' => $order->id, 'name' => 'Order Cake', 'unit_cents' => 1070, 'quantity' => 2]);
        $this->post('/checkout', $d)->assertRedirect('/order-success');
        $this->assertDatabaseCount('orders', 1);
        $this->assertEquals(0,$order->fresh()->warehouse_round);
        $this->assertSame('8.000', $p->inventory()->first()->quantity_on_hand);
        $worker=User::factory()->create(['role_id'=>Role::where('name','Warehouse User')->value('id'),'is_active'=>true]);
        $this->actingAs($worker)->get('/admin/orders')->assertOk()->assertSee($order->number);
        $this->get(route('admin.orders.show', $order))->assertOk()
            ->assertSee('Wait for it to be released to packing')->assertDontSee('Save Packing Progress');
        $p->update(['premium_marketing_name' => 'Changed Cake', 'total_selling_price_cad' => 999]);
        $this->get('/order-success')->assertOk()->assertSee('Order Cake')->assertSee('$21.40')->assertDontSee('Changed Cake');
        $this->get('/order-print')->assertOk()->assertSee('Order Confirmation')->assertSee('Order Cake')->assertSee('data:image/', false);
        session()->forget(['last_order_id', 'last_order_token']);
        $this->get('/order-print')->assertNotFound();
        $this->get('/order-success')->assertRedirect('/cart');
    }

    public function test_next_order_uses_next_database_id_and_legacy_numbers_are_migrated(): void
    {
        [$p,$d] = $this->prepareOrder();
        $this->post('/checkout', $d)->assertRedirect('/order-success');
        $first = Order::firstOrFail();
        $this->postJson(route('cart.add', $p), ['quantity' => 1])->assertOk();
        $this->get('/checkout')->assertOk();
        $d['checkout_token'] = session('checkout_token');
        $this->post('/checkout', $d)->assertRedirect('/order-success');
        $second = Order::latest('id')->first();
        $this->assertSame('mmc-'.($first->id + 1), $second->number);
        $first->update(['number' => 'MMC-LEGACY-REFERENCE']);
        DB::table('inventory_movements')->where('reason', 'Order mmc-'.$first->id)->update(['reason' => 'Order MMC-LEGACY-REFERENCE']);
        $migration = require database_path('migrations/2026_09_16_010000_shorten_order_numbers.php');
        $migration->up();
        $this->assertSame('mmc-'.$first->id, $first->fresh()->number);
        $this->assertDatabaseHas('inventory_movements', ['reason' => 'Order mmc-'.$first->id]);
    }

    public function test_default_charges_are_displayed_saved_and_do_not_change_old_orders(): void
    {
        GeneralSetting::findOrFail(1)->update(['delivery_cents' => 10000, 'tax_basis_points' => 1000]);
        [$p,$d] = $this->prepareOrder();
        $this->get('/checkout')->assertOk()->assertSeeTextInOrder(['$135.00', 'Product tax (10.00%)', '$2.14', 'Delivery tax (13.00%)', '$17.55', 'Delivery incl. tax', '$152.55', '$176.09'])->assertDontSeeText('Fuel surcharge');
        $d['checkout_token'] = session('checkout_token');
        $d['delivery_cents'] = 0;
        $d['delivery_override_cents'] = 0;
        $d['tax_cents'] = 0;
        $this->post('/checkout', $d)->assertRedirect('/order-success');
        $order = Order::firstOrFail();
        $this->assertEquals(17609, $order->final_total_cents);
        $this->assertSame(1755, $order->delivery_tax_cents);
        $this->assertSame(1300, $order->delivery_tax_basis_points);
        $this->assertSame(214, $order->product_tax_cents);
        $this->get('/order-success')->assertOk()->assertSeeTextInOrder(['Product tax', '$2.14', 'Delivery tax (13%)', '$17.55', 'Delivery incl. tax', '$152.55', '$176.09'])->assertDontSeeText('Fuel surcharge');
        $confirmation = \App\Models\EmailHistory::where('event_key', 'order-created:'.$order->id)->firstOrFail();
        $this->assertSame('$152.55', $confirmation->payload['document']['doc']['totals']['Delivery incl. tax']);
        GeneralSetting::findOrFail(1)->update(['delivery_cents' => 900, 'tax_basis_points' => 400, 'delivery_tax_basis_points' => 500, 'fuel_surcharge_basis_points' => 0]);
        $this->assertEquals(13500, $order->fresh()->delivery_cents);
        $this->assertEquals(1969, $order->fresh()->tax_cents);
        $order->updateQuietly(['status' => 'ready_to_dispatch']);
        $invoice = app(\App\Services\CustomerInvoicing::class)->issue($order);
        $this->assertSame(1755, $invoice->snapshot['order']['delivery_tax_cents']);
        $this->assertSame(1300, $invoice->snapshot['order']['delivery_tax_basis_points']);
        $this->assertSame('$152.55', app(\App\Services\DocumentTheme::class)->invoice($invoice)['totals']['Delivery incl. tax']);
        $this->postJson(route('cart.add', $p), ['quantity' => 1])->assertOk();
        $this->get('/checkout')->assertOk();
        $d['checkout_token'] = session('checkout_token');
        $this->post('/checkout', $d)->assertRedirect('/order-success');
        $next = Order::latest('id')->first();
        $this->assertEquals(900, $next->delivery_cents);
        $this->assertSame(45, $next->delivery_tax_cents);
        $this->assertEquals(88, $next->tax_cents);
    }

    public function test_changed_defaults_require_customer_to_review_before_ordering(): void
    {
        GeneralSetting::findOrFail(1)->update(['delivery_cents' => 2500]);
        [$p,$d] = $this->prepareOrder();
        GeneralSetting::findOrFail(1)->update(['delivery_tax_basis_points' => 500]);
        $this->post('/checkout', $d)->assertSessionHasErrors('cart');
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_changed_fuel_charge_requires_a_new_review_and_pickup_is_free(): void
    {
        $settings = GeneralSetting::findOrFail(1);
        $settings->update(['delivery_cents' => 10000, 'pickup_address' => '42 Sample Street']);
        [, $data] = $this->prepareOrder();
        $settings->update(['fuel_surcharge_basis_points' => 1000]);
        $this->post('/checkout', $data)->assertSessionHasErrors('cart');
        $this->assertDatabaseCount('orders', 0);

        $this->get('/checkout')->assertOk()->assertSeeTextInOrder(['$110.00', 'Delivery tax (13.00%)', '$14.30']);
        $data['checkout_token'] = session('checkout_token');
        $this->post('/checkout', ['fulfillment' => 'pickup'] + $data)->assertRedirect('/order-success');
        $order = Order::firstOrFail();
        $this->assertEquals(0, $order->delivery_cents);
        $this->assertSame(0, $order->delivery_tax_cents);
        $this->assertSame($order->subtotal_cents, $order->final_total_cents);
    }

    public function test_settings_permissions_validation_and_stale_update(): void
    {
        $revision = GeneralSetting::findOrFail(1)->revision;
        auth()->logout();
        $this->get('/admin/settings/general')->assertRedirect('/admin/login');
        $role = Role::create(['name' => 'Settings Tester', 'permissions' => []]);
        $u = User::factory()->create(['role_id' => $role->id, 'is_active' => true]);
        $this->actingAs($u)->get('/admin/settings/general')->assertForbidden();
        $this->put('/admin/settings/general', ['delivery' => '1', 'tax' => '2', 'delivery_tax' => '13', 'revision' => $revision])->assertForbidden();
        $role->update(['permissions' => ['settings.manage']]);
        $u->unsetRelation('role');
        $this->actingAs($u)->get('/admin/settings/general')->assertOk()->assertSee('Default Order Charges');
        $this->put('/admin/settings/general', ['delivery' => '-1', 'tax' => '1.234', 'delivery_tax' => '13', 'revision' => $revision])->assertSessionHasErrors(['delivery', 'tax']);
        $this->put('/admin/settings/general', ['delivery' => '5.50', 'tax' => '2.25', 'delivery_tax' => '100.01', 'revision' => $revision])->assertSessionHasErrors('delivery_tax');
        $this->put('/admin/settings/general', ['delivery' => '5.50', 'tax' => '2.25', 'delivery_tax' => '13.5', 'revision' => $revision])->assertRedirect('/admin/settings/general');
        $this->assertDatabaseHas('general_settings', ['id' => 1, 'delivery_cents' => 550, 'tax_basis_points' => 225, 'delivery_tax_basis_points' => 1350, 'revision' => $revision + 1]);
        $this->put('/admin/settings/general', ['delivery' => '1', 'tax' => '2', 'delivery_tax' => '13', 'revision' => $revision])->assertSessionHasErrors('settings');
    }

    public function test_percentage_tax_rounding_and_limits(): void
    {
        $settings = GeneralSetting::findOrFail(1);
        $settings->update(['tax_basis_points' => 1300]);
        $this->assertSame(139, $settings->taxFor(1069));
        $settings->tax_basis_points = 500;
        $this->assertSame(1, $settings->taxFor(10));
        $settings->tax_basis_points = 0;
        $this->assertSame(0, $settings->taxFor(10000));
        $user = User::factory()->create(['role_id' => Role::where('is_super', true)->value('id'), 'is_active' => true]);
        $this->actingAs($user)->put('/admin/settings/general', ['revision' => 0, 'delivery' => '0', 'tax' => '100.01'])->assertSessionHasErrors('tax');
    }

    public function test_empty_invalid_details_and_stale_price_are_rejected(): void
    {
        $this->get('/checkout')->assertRedirect('/cart');
        [$p,$d] = $this->prepareOrder();
        $this->post('/checkout', array_merge($d, ['email' => 'invalid']))->assertSessionHasErrors('email');
        $p->update(['total_selling_price_cad' => 12]);
        $this->post('/checkout', $d)->assertSessionHasErrors('cart');
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame('10.000', $p->inventory()->first()->quantity_on_hand);
    }

    public function test_short_stock_is_accepted_and_wrong_token_is_rejected(): void
    {
        [$p,$d] = $this->prepareOrder();
        $this->post('/checkout', array_merge($d, ['checkout_token' => (string) Str::uuid()]))->assertSessionHasErrors('cart');
        $p->inventory()->update(['quantity_on_hand' => 1]);
        $this->post('/checkout', $d)->assertRedirect('/order-success');
        $this->assertDatabaseCount('orders', 1);
        $this->assertSame('-1.000',$p->inventory()->first()->quantity_on_hand);
        $this->assertDatabaseHas('order_items',['product_id'=>$p->id,'inventory_shortage_quantity'=>1]);
    }

    public function test_admin_orders_require_permission(): void
    {
        [$p,$d] = $this->prepareOrder();
        $this->post('/checkout', $d)->assertRedirect('/order-success');
        $order = Order::firstOrFail();
        $this->assertSame('mmc-'.$order->id, $order->number);
        auth()->logout();
        $this->get('/admin/orders')->assertRedirect('/admin/login');
        $this->get('/admin/orders/'.$order->id.'/print')->assertRedirect('/admin/login');
        $role = Role::create(['name' => 'No Orders', 'permissions' => [], 'is_super' => false]);
        $user = User::factory()->create(['role_id' => $role->id, 'is_active' => true]);
        $this->actingAs($user)->get('/admin/orders')->assertForbidden();
        $this->get('/admin/orders/'.$order->id)->assertForbidden();
        $this->get('/admin/orders/'.$order->id.'/print')->assertForbidden();
        $role->update(['permissions' => ['orders.view']]);
        $user->unsetRelation('role');
        $this->actingAs($user)->get('/admin/orders')->assertOk()->assertSee($order->number);
        $this->get('/admin/orders/'.$order->id)->assertOk()->assertSee('123 Main Street')->assertSee('Order Cake');
        $this->get('/admin/orders/'.$order->id.'/print')->assertOk()->assertSee('Order Confirmation')->assertSee('Order Cake');
    }
}
