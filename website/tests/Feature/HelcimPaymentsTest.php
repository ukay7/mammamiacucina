<?php

namespace Tests\Feature;

use App\Models\{GatewaySetting, GeneralSetting, Order, Payment, Product, Role, User};
use App\Services\{HelcimGateway, OnlinePayments};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Http};
use Tests\TestCase;

class HelcimPaymentsTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\AssertsDocumentTotals;

    private array $transactions = [];
    private bool $outage = false;
    private bool $refundTimeout = false;

    protected function setUp(): void
    {
        parent::setUp();
        GatewaySetting::forceCreate(['id' => 1, 'mode' => 'sandbox', 'helcim_enabled' => true,
            'credentials' => ['sandbox' => ['helcim' => ['api_token' => 'test-secret-token', 'webhook_secret' => base64_encode('test-verifier')]]]]);
        Http::preventStrayRequests();
        Http::fake(function ($request) {
            if ($this->outage) return Http::response([], 503);
            if (str_ends_with($request->url(), '/connection-test')) return Http::response(['message' => 'Connected Successfully']);
            if (str_ends_with($request->url(), '/helcim-pay/initialize')) {
                return Http::response(['checkoutToken' => 'checkout-test-token-12345', 'secretToken' => 'never-store-this-secret']);
            }
            if (str_ends_with($request->url(), '/payment/refund')) {
                $row = $this->row('refund', (string) $request['amount'], (string) (200 + count($this->transactions)));
                $this->transactions[] = $row;
                return Http::response($row, $this->refundTimeout ? 503 : 200);
            }
            if (preg_match('~/card-transactions/([0-9]+)$~', $request->url(), $match)) {
                return Http::response(collect($this->transactions)->firstWhere('transactionId', $match[1]) ?? [], 200);
            }
            if (str_contains($request->url(), '/card-transactions?')) return Http::response($this->transactions);
            throw new \RuntimeException('Unexpected test request: '.$request->url());
        });
    }

    private function checkout(string $fulfillment = 'pickup', string $type = 'individual', array $options = []): array
    {
        $user = User::factory()->create(['account_type' => $type, 'business_approved_at' => $type === 'business' ? now() : null, 'is_active' => true, 'role_id' => Role::where('name', 'Customer')->value('id')]);
        $this->actingAs($user);
        if (isset($options['order_discount_bps'])) {
            $user->customerRecord()->update(['order_discount_bps' => $options['order_discount_bps']]);
        }
        GeneralSetting::findOrFail(1)->update(($options['charges'] ?? []) + ['pickup_address' => '123 Test Street', 'delivery_cents' => 500, 'tax_basis_points' => 500]);
        $product = Product::create(['category_id' => 1, 'slug' => 'helcim-cake', 'premium_marketing_name' => 'Helcim Cake', 'qr_code' => 'HEL-CARD', 'is_active' => true, 'total_selling_price_cad' => $options['price'] ?? 150, 'business_selling_price_cad' => 146]);
        $product->inventory()->create(['quantity_on_hand' => 10]);
        $this->postJson(route('cart.add', $product), ['quantity' => $options['quantity'] ?? 2])->assertOk();
        $this->get('/checkout')->assertOk()->assertSee('Pay by card');
        $data = ['checkout_token' => session('checkout_token'), 'fulfillment' => $fulfillment, 'payment_method' => 'card',
            'first_name' => 'Test', 'last_name' => 'Customer', 'email' => $user->email, 'phone' => '123',
            'address' => '45 Test Street', 'city' => 'Toronto', 'province' => 'ON', 'postal_code' => 'M1P 1A1', 'country' => 'Canada'];
        $response = $this->post('/checkout', $data);
        return [$product, $data, $response];
    }

    private function row(string $type = 'purchase', string $amount = '315.00', string $id = '101'): array
    {
        return ['transactionId' => $id, 'invoiceNumber' => app(HelcimGateway::class)->invoiceNumber(Payment::firstOrFail()),
            'status' => 'APPROVED', 'type' => $type, 'currency' => 'CAD', 'amount' => $amount];
    }

    private function admin(): void
    {
        $this->actingAs(User::factory()->create(['is_active' => true, 'role_id' => Role::where('is_super', true)->value('id')]));
    }

    private function webhook(string $id = 'message_1', bool $valid = true, int $age = 0)
    {
        $body = json_encode(['id' => '101', 'type' => 'cardTransaction']);
        $timestamp = (string) (time() - $age);
        $signature = base64_encode(hash_hmac('sha256', $id.'.'.$timestamp.'.'.$body, $valid ? 'test-verifier' : 'wrong', true));
        return $this->call('POST', '/payments/card-events?mode=sandbox', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_WEBHOOK_ID' => $id, 'HTTP_WEBHOOK_TIMESTAMP' => $timestamp,
            'HTTP_WEBHOOK_SIGNATURE' => 'v1,'.$signature,
        ], $body);
    }

    public function test_checkout_retries_reuse_one_order_and_modal_without_exposing_secrets(): void
    {
        [$product, $data, $response] = $this->checkout();
        $payment = Payment::firstOrFail();
        $response->assertRedirect(route('payment.show', $payment->reference));
        $this->assertSame('helcim', $payment->provider);
        $this->assertSame('awaiting_payment', $payment->order->status);
        $this->assertSame('pending', $payment->order->payment_status);
        $this->get(route('payment.show', $payment->reference))->assertOk()->assertSee('helcim-pay-button')->assertDontSee('test-secret-token')->assertDontSee('never-store-this-secret');
        $this->post('/checkout', $data)->assertRedirect(route('payment.show', $payment->reference));
        $this->post(route('payment.start', $payment->reference))->assertRedirect();
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('inventory_movements', 1);
        $this->assertSame('8.000', $product->inventory->fresh()->quantity_on_hand);
        $this->assertStringNotContainsString('checkout-test-token', DB::table('payments')->value('checkout_token'));
        $this->assertArrayNotHasKey('checkout_token', $payment->toArray());
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['amount'] === 315 && $request['paymentMethod'] === 'cc' && $request['allowPartial'] === 0 && $request['invoiceRequest']['tax']['amount'] === 15);
    }

    public function test_checkout_rejects_a_card_total_below_the_minimum_after_discount(): void
    {
        [$product, $data, $response] = $this->checkout(options: [
            'price' => '333.32', 'quantity' => 1, 'order_discount_bps' => 1000, 'charges' => ['tax_basis_points' => 0],
        ]);
        $response->assertSessionHasErrors(['payment_method' => 'Credit card payments require a minimum of CAD $300.00. Please choose another payment method or update your cart.']);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertSame('10.000', $product->inventory->fresh()->quantity_on_hand);
        Http::assertNothingSent();

        $this->post('/checkout', array_replace($data, ['payment_method' => 'cash']))->assertRedirect('/order-success');
        $this->assertSame(29999, Order::firstOrFail()->final_total_cents);
    }

    public function test_checkout_accepts_exact_minimum_including_delivery_and_tax(): void
    {
        [, , $response] = $this->checkout('delivery', options: [
            'price' => '277.00', 'quantity' => 1, 'charges' => ['delivery_cents' => 600],
        ]);
        $payment = Payment::firstOrFail();
        $response->assertRedirect(route('payment.show', $payment->reference));
        $this->assertSame(30000, $payment->amount_cents);
        $this->assertSame(30000, $payment->order->final_total_cents);
        $this->assertSame(810, $payment->order->delivery_cents);
        $this->assertSame(105, $payment->order->delivery_tax_cents);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/helcim-pay/initialize')
            && $request['amount'] === 300 && $request['invoiceRequest']['tax']['amount'] === 14.90);
    }

    public function test_verified_payment_moves_once_to_warehouse_and_appears_in_invoice_and_ledger(): void
    {
        [$product] = $this->checkout();
        $payment = Payment::firstOrFail();
        $this->transactions = [$this->row()];
        $this->postJson(route('payment.card-confirm', $payment->reference), ['transaction_id' => '101'])->assertOk()->assertJson(['paid' => true]);
        $this->webhook()->assertOk();
        $this->webhook()->assertOk();
        $order = $payment->order->fresh();
        $this->assertSame('paid', $order->payment_status);
        $this->assertSame('warehouse_pending', $order->status);
        $this->assertSame(31500, $order->collected_cents);
        $this->assertSame(0, $order->balance_cents);
        $this->assertSame(1, $order->events()->count());
        $this->assertDatabaseCount('payment_events', 1);
        $this->get(route('payment.show', $payment->reference))->assertRedirect('/order-success');
        $this->get('/order-print')->assertOk()->assertSee('Helcim invoice reference:')->assertSee($payment->fresh()->provider_order_id)->assertSee('Transaction reference:')->assertSee('101')->assertDontSee('checkout-test-token')->assertDontSee('test-secret-token');
        $this->admin();
        $this->get(route('admin.orders.payments', $order))->assertOk()->assertSee('+$315.00')->assertSee('Original receipt')->assertSee(route('admin.orders.initial-payment-document',$order),false);
        $this->get('/admin/reports/payments?sandbox=1')->assertOk()->assertViewHas('summary', fn ($summary) => $summary['card']['gross'] === 31500);
    }

    public function test_bad_signatures_wrong_invoice_amount_and_foreign_owner_cannot_confirm(): void
    {
        $this->checkout();
        $payment = Payment::firstOrFail();
        $this->transactions = [$this->row()];
        $this->webhook('bad', false)->assertStatus(400);
        $this->webhook('old', true, 400)->assertStatus(400);
        $this->transactions[0]['invoiceNumber'] = 'OTHER';
        $this->postJson(route('payment.card-confirm', $payment->reference), ['transaction_id' => '101'])->assertStatus(422);
        $this->transactions = [$this->row('purchase', '0.01')];
        $this->postJson(route('payment.card-confirm', $payment->reference), ['transaction_id' => '101'])->assertStatus(503);
        $this->assertNull($payment->fresh()->paid_at);
        session()->forget('last_order_id');
        $this->actingAs(User::factory()->create());
        $this->postJson(route('payment.card-confirm', $payment->reference), ['transaction_id' => '101'])->assertNotFound();
        $this->get(route('payment.show', $payment->reference))->assertNotFound();
    }

    public function test_cancellation_waits_for_token_expiry_and_outage_never_releases_stock(): void
    {
        [$product] = $this->checkout();
        $payment = Payment::firstOrFail();
        $this->post(route('payment.cancel', $payment->reference))->assertRedirect();
        $this->assertNotNull($payment->fresh()->cancel_requested_at);
        $this->assertNull($payment->fresh()->released_at);
        $this->travel(71)->minutes();
        $this->outage = true;
        $this->artisan('payments:reconcile')->assertExitCode(1);
        $this->assertNull($payment->fresh()->released_at);
        $this->outage = false;
        $this->artisan('payments:reconcile')->assertExitCode(0);
        app(OnlinePayments::class)->sync($payment);
        $this->assertSame('10.000', $product->inventory->fresh()->quantity_on_hand);
        $this->assertSame('cancelled', $payment->order->fresh()->status);
        $this->transactions = [$this->row()];
        app(OnlinePayments::class)->sync($payment);
        $this->assertSame('payment_review', $payment->order->fresh()->status);
        $this->assertSame('10.000', $product->inventory->fresh()->quantity_on_hand);
    }

    public function test_partial_full_refunds_and_timeout_reconciliation_do_not_duplicate_money(): void
    {
        $this->checkout();
        $payment = Payment::firstOrFail();
        $this->transactions = [$this->row()];
        app(OnlinePayments::class)->sync($payment);
        $this->admin();
        $this->post(route('admin.payments.refund', $payment), ['confirm' => 'REFUND', 'expected_cents' => 31500, 'amount' => '5.00'])->assertSessionHasNoErrors();
        $this->assertSame(500, $payment->fresh()->refunded_cents);
        $this->assertSame('partially_refunded', $payment->order->fresh()->payment_status);
        $this->assertDatabaseCount('payment_refunds', 1);
        $this->refundTimeout = true;
        $this->post(route('admin.payments.refund', $payment), ['confirm' => 'REFUND', 'expected_cents' => 31000, 'amount' => '310.00', 'revision' => $payment->order->fresh()->revision, 'restock_inventory' => 1])->assertSessionHasErrors('payment');
        $this->refundTimeout = false;
        app(OnlinePayments::class)->sync($payment);
        $this->assertSame(31500, $payment->fresh()->refunded_cents);
        $this->assertSame('refunded', $payment->order->fresh()->payment_status);
        $this->post(route('admin.payments.refund', $payment), ['confirm' => 'REFUND', 'expected_cents' => 31000, 'amount' => '310.00', 'revision' => $payment->order->fresh()->revision, 'restock_inventory' => 1])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('payment_refunds', 2);
        $refunds = Http::recorded(fn ($request) => str_ends_with($request->url(), '/payment/refund'))->values();
        $this->assertCount(2, $refunds);
        $this->assertNotSame($refunds[0][0]->header('idempotency-key'), $refunds[1][0]->header('idempotency-key'));
    }

    public function test_disabled_gateway_rejects_card_before_deducting_stock(): void
    {
        GatewaySetting::find(1)->update(['helcim_enabled' => false]);
        [$product, , $response] = $this->checkout();
        $response->assertSessionHasErrors('payment_method');
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame('10.000', $product->inventory->fresh()->quantity_on_hand);
    }

    public function test_decline_stays_unpaid_and_closed_browser_is_reconciled_by_scheduler(): void
    {
        $this->checkout('delivery');
        $payment = Payment::firstOrFail();
        $this->transactions = [array_merge($this->row('purchase', '322.63'), ['status' => 'DECLINED'])];
        app(OnlinePayments::class)->sync($payment);
        $this->assertNull($payment->fresh()->paid_at);
        $this->transactions = [$this->row('purchase', '322.63')];
        $this->artisan('payments:reconcile')->assertExitCode(0);
        $this->assertSame('paid', $payment->order->fresh()->payment_status);
        $this->assertSame(32263, $payment->order->fresh()->collected_cents);
    }

    public function test_settings_mask_helcim_secrets_and_test_without_charging(): void
    {
        $this->admin();
        $this->get(route('admin.gateways.edit'))->assertOk()->assertSee('Helcim')->assertSee('/payments/card-events')->assertDontSee('test-secret-token');
        $this->put(route('admin.gateways.update'), ['revision' => 0, 'mode' => 'sandbox', 'stripe_enabled' => 0, 'paypal_enabled' => 0, 'helcim_enabled' => 1,
            'credentials' => ['sandbox' => ['helcim' => ['api_token' => '', 'webhook_secret' => '']]]])->assertSessionHasNoErrors();
        $this->assertSame('test-secret-token', GatewaySetting::find(1)->credentials['sandbox']['helcim']['api_token']);
        $this->post(route('admin.gateways.test', ['helcim', 'sandbox']))->assertSessionHasNoErrors();
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    public function test_business_prices_are_used_and_creation_failure_retries_the_same_order(): void
    {
        $this->outage = true;
        [$product, , $response] = $this->checkout('delivery', 'business');
        $response->assertSessionHasErrors('payment');
        $payment = Payment::firstOrFail();
        $this->assertSame(31423, $payment->amount_cents);
        $this->assertSame('creating', $payment->status);
        $this->outage = false;
        $this->post(route('payment.start', $payment->reference))->assertRedirect();
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertDatabaseCount('orders', 1);
        $this->assertSame('8.000', $product->inventory->fresh()->quantity_on_hand);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/helcim-pay/initialize') && $request['amount'] === 314.23);
    }

    public function test_duplicate_purchase_requires_review_and_customer_cannot_refund(): void
    {
        $this->checkout();
        $payment = Payment::firstOrFail();
        $this->transactions = [$this->row(), $this->row('purchase', '315.00', '102')];
        app(OnlinePayments::class)->sync($payment);
        $this->assertSame('payment_review', $payment->order->fresh()->status);
        $this->assertNull($payment->fresh()->paid_at);
        $this->post(route('admin.payments.refund', $payment), ['confirm' => 'REFUND', 'expected_cents' => 31500])->assertRedirect(route('customer.orders'));
        $role = Role::create(['name' => 'Refund restricted tester', 'permissions' => ['orders.view', 'orders.manage']]);
        $this->actingAs(User::factory()->create(['is_active' => true, 'role_id' => $role->id]));
        $this->post(route('admin.payments.refund', $payment), ['confirm' => 'REFUND', 'expected_cents' => 31500])->assertForbidden();
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/payment/refund'));
    }

    public function test_oversized_stale_refund_and_wrong_currency_are_rejected(): void
    {
        $this->checkout();
        $payment = Payment::firstOrFail();
        $this->transactions = [array_merge($this->row(), ['currency' => 'USD'])];
        $this->postJson(route('payment.card-confirm', $payment->reference), ['transaction_id' => '101'])->assertStatus(503);
        $this->assertNull($payment->fresh()->paid_at);
        $this->transactions = [$this->row()];
        app(OnlinePayments::class)->sync($payment);
        $this->admin();
        foreach ([['expected_cents' => 31500, 'amount' => '316.00'], ['expected_cents' => 31600, 'amount' => '5.00']] as $data) {
            $this->post(route('admin.payments.refund', $payment), $data + ['confirm' => 'REFUND'])->assertSessionHasErrors('payment');
        }
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/payment/refund'));
        $this->assertSame(0, $payment->fresh()->refunded_cents);
    }

    public function test_reduced_order_shows_refund_due_until_actual_gateway_refund_and_keeps_each_negative_entry(): void
    {
        $this->checkout();
        $payment = Payment::firstOrFail();
        $this->transactions = [$this->row()];
        app(OnlinePayments::class)->sync($payment);
        // Simulate the totals produced by the separately tested order amendment service.
        $payment->order->update(['subtotal_cents' => 29000, 'tax_cents' => 1450]);
        $this->admin();
        $this->assertDocumentTotals($this->get(route('admin.orders.print', $payment->order))->assertOk(), ['Refund due'=>'$10.50','Net received'=>'$315.00','Balance due'=>'$0.00']);
        $this->assertDatabaseCount('payment_refunds', 0);
        $this->post(route('admin.payments.refund', $payment), ['confirm' => 'REFUND', 'expected_cents' => 31500, 'amount' => '5.00'])->assertSessionHasNoErrors();
        $this->post(route('admin.payments.refund', $payment), ['confirm' => 'REFUND', 'expected_cents' => 31000, 'amount' => '5.50'])->assertSessionHasNoErrors();
        $this->assertSame(0, $payment->order->fresh()->balance_cents);
        $this->get(route('admin.orders.payments', $payment->order))->assertOk()->assertSee('−$5.00')->assertSee('−$5.50')->assertSee('+$315.00');
        $this->assertDocumentTotals($this->get(route('admin.orders.print', $payment->order))->assertOk(), ['Balance due'=>'$0.00','Net received'=>'$304.50']);
    }

    public function test_manual_paid_resolution_restores_released_stock_and_is_idempotent(): void
    {
        [$product] = $this->checkout();
        $p = Payment::firstOrFail();
        $this->travel(71)->minutes();
        app(OnlinePayments::class)->sync($p);
        $this->assertEquals(10,$product->inventory->fresh()->quantity_on_hand);
        $p->order->update(['status'=>'payment_review']);
        $this->admin();
        $this->get(route('admin.orders.show',$p->order))->assertOk()->assertSee('Record manual payment decision');
        $data=['revision'=>$p->order->fresh()->revision,'resolution'=>'paid','reason'=>'Bank reference 123 confirmed','confirmed'=>1];
        $this->post(route('admin.payments.resolve',$p),$data)->assertSessionHasNoErrors();
        $this->assertSame('warehouse_pending',$p->order->fresh()->status);
        $this->assertSame('paid',$p->fresh()->manual_resolution);
        $this->assertEquals(8,$product->inventory->fresh()->quantity_on_hand);
        $this->post(route('admin.payments.resolve',$p),$data)->assertSessionHasErrors('payment');
        app(OnlinePayments::class)->sync($p);
        $this->assertEquals(8,$product->inventory->fresh()->quantity_on_hand);
        $data['revision']=$p->order->fresh()->revision;
        $data['resolution']='refunded';
        $data['restock_inventory']=1;
        $data['reason']='Full refund completed at bank REF123';
        $this->post(route('admin.payments.resolve',$p),$data)->assertSessionHasNoErrors();
        $this->assertSame('refunded',$p->order->fresh()->payment_status);
        $this->assertSame('cancelled',$p->order->fresh()->status);
        $this->assertEquals(10,$product->inventory->fresh()->quantity_on_hand);
        app(OnlinePayments::class)->sync($p);
        $this->assertSame('refunded',$p->fresh()->status);
    }

    public function test_manual_unpaid_cancels_but_late_payment_still_goes_to_review(): void
    {
        [$product]=$this->checkout();
        $p=Payment::firstOrFail();
        $this->admin();
        $this->post(route('admin.payments.resolve',$p),['revision'=>$p->order->revision,'resolution'=>'unpaid','restock_inventory'=>1,'reason'=>'Merchant confirms no funds','confirmed'=>1])->assertSessionHasNoErrors();
        $this->assertSame('cancelled',$p->order->fresh()->status);
        $this->assertSame('unpaid',$p->order->fresh()->payment_status);
        $this->assertEquals(10,$product->inventory->fresh()->quantity_on_hand);
        $this->transactions=[$this->row()];
        app(OnlinePayments::class)->sync($p);
        $this->assertSame('payment_review',$p->order->fresh()->status);
        $this->assertSame('paid',$p->order->fresh()->payment_status);
    }

    public function test_admin_no_choice_is_kept_until_helcim_expiry_and_later_refund(): void
    {
        [$product] = $this->checkout();
        $p = Payment::firstOrFail();
        $this->admin();
        $this->post(route('admin.payments.cancel', $p), ['revision' => $p->order->fresh()->revision, 'restock_inventory' => 0])->assertSessionHasNoErrors();
        $this->assertSame('awaiting_payment', $p->order->fresh()->status);
        $this->assertFalse($p->order->fresh()->cancellation_restock);
        $this->assertSame('8.000', $product->inventory->fresh()->quantity_on_hand);
        $this->travel(71)->minutes();
        app(OnlinePayments::class)->sync($p);
        $this->assertSame('cancelled', $p->order->fresh()->status);
        $this->assertSame('8.000', $product->inventory->fresh()->quantity_on_hand);
        // A late payment and its eventual provider refund cannot change the saved No.
        $this->transactions = [$this->row(), $this->row('refund', '315.00', '202')];
        app(OnlinePayments::class)->sync($p);
        $this->assertSame('refunded', $p->order->fresh()->payment_status);
        $this->assertSame('8.000', $product->inventory->fresh()->quantity_on_hand);
        $this->assertDatabaseCount('inventory_movements', 1);
        $this->travelBack();
    }

    public function test_manual_unpaid_resolution_no_leaves_inventory_unchanged(): void
    {
        [$product] = $this->checkout();
        $p = Payment::firstOrFail();
        $this->admin();
        $data = ['revision' => $p->order->fresh()->revision, 'resolution' => 'unpaid', 'reason' => 'Merchant confirms no payment; goods cannot be returned', 'confirmed' => 1];
        $this->post(route('admin.payments.resolve', $p), $data)->assertSessionHasErrors('restock_inventory');
        $this->assertSame('awaiting_payment', $p->order->fresh()->status);
        $this->post(route('admin.payments.resolve', $p), $data + ['restock_inventory' => 0])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $p->order->fresh()->status);
        $this->assertFalse($p->order->fresh()->cancellation_restock);
        $this->assertSame('8.000', $product->inventory->fresh()->quantity_on_hand);
        $this->assertDatabaseCount('inventory_movements', 1);
    }

    public function test_manual_resolution_requires_permission_and_confirmation_and_records_stock_shortage(): void
    {
        [$product]=$this->checkout();
        $p=Payment::firstOrFail();
        $data=['revision'=>$p->order->revision,'resolution'=>'paid','reason'=>'Checked bank','confirmed'=>1];
        $this->post(route('admin.payments.resolve',$p),$data)->assertRedirect(route('customer.orders'));
        $this->assertNull($p->fresh()->manual_resolution);
        $this->admin();
        $this->post(route('admin.payments.resolve',$p),array_diff_key($data,['confirmed'=>true]))->assertSessionHasErrors('confirmed');
        $this->travel(71)->minutes();
        app(OnlinePayments::class)->sync($p);
        $this->assertSame('expired',$p->fresh()->status);
        $this->assertSame(0,(int)$p->order->items()->first()->stock_deducted);
        $p->order->update(['status'=>'payment_review']);
        $product->inventory->update(['quantity_on_hand'=>0]);
        $data['revision']=$p->order->fresh()->revision;
        $this->post(route('admin.payments.resolve',$p),$data)->assertSessionHasNoErrors();
        $this->assertSame('paid',$p->fresh()->manual_resolution);
        $this->assertSame('warehouse_pending',$p->order->fresh()->status);
        $this->assertSame('-2.000',$product->inventory->fresh()->quantity_on_hand);
        $item=$p->order->items()->first();
        $this->assertSame(1,(int)$item->stock_deducted);
        $this->assertEquals(2,$item->inventory_shortage_quantity);
        $this->assertDatabaseHas('inventory_movements',['product_id'=>$product->id,'quantity_change'=>-2,'quantity_before'=>0,'quantity_after'=>-2,'reason'=>'Manual payment resolution '.$p->order->number]);
        $this->assertDatabaseCount('inventory_movements',3);
        $this->post(route('admin.payments.resolve',$p),$data)->assertSessionHasErrors('payment');
        app(OnlinePayments::class)->sync($p);
        $this->assertSame('-2.000',$product->inventory->fresh()->quantity_on_hand);
        $this->assertDatabaseCount('inventory_movements',3);
        $this->travelBack();
    }
}
