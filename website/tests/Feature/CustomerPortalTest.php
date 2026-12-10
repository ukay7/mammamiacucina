<?php

namespace Tests\Feature;

use App\Models\CustomerInvoice;
use App\Models\EmailHistory;
use App\Models\GatewaySetting;
use App\Models\InvoicePayment;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Role;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\CustomerInvoicing;
use App\Support\BusinessTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class CustomerPortalTest extends TestCase
{
    use RefreshDatabase;

    public function test_sections_use_the_customers_orders_invoice_ages_and_credit(): void
    {
        $buyer = $this->customer();
        $buyer->customerRecord()->update(['credit_limit_cents' => 50000, 'order_discount_bps' => 750]);
        $date = BusinessTime::today()->subDays(14)->toDateString();
        $unpaid = $this->invoice($buyer, 15000, 'UNPAID-PORTAL');
        $unpaid->update(['issued_at' => BusinessTime::start($date)->addHours(12), 'due_date' => $date]);
        $paid = $this->invoice($buyer, 8500, 'PAID-PORTAL');
        $paid->order->updateQuietly(['payment_status' => 'paid', 'manual_collected_cents' => 8500]);
        $other = $this->invoice($this->customer(), 20000, 'OTHER-PORTAL');
        $open = $this->order($buyer, 1000, 'OPEN-PORTAL', 'parked_admin');

        $this->get(route('customer.dashboard'))->assertRedirect(route('customer.login'));
        $this->actingAs($buyer)->get(route('customer.dashboard'))->assertOk()->assertSee('Outstanding invoices')->assertSee('CAD $150.00');
        $this->get(route('customer.credit'))->assertOk()->assertSee('CAD $500.00')->assertSee('CAD $340.00')->assertSee('7.5%');
        $this->get(route('customer.orders', ['view' => 'open']))->assertOk()->assertSee($open->number)->assertDontSee($paid->order->number);
        $this->get(route('customer.orders', ['view' => 'closed']))->assertOk()->assertSee($unpaid->order->number)->assertDontSee($open->number);
        $this->get(route('customer.orders', ['view' => 'paid']))->assertOk()->assertSee($paid->order->number)->assertDontSee($unpaid->order->number);
        $this->get(route('customer.orders', ['to' => $date]))->assertOk()->assertDontSee($open->number);
        $this->get(route('customer.invoices'))->assertOk()->assertSee('14 days outstanding')->assertSee('14 days overdue')->assertDontSee($other->label);
        $this->get(route('customer.documents.file', ['invoice', $other->id]))->assertNotFound();
        $this->get(route('customer.receipts'))->assertRedirect(route('customer.documents'));
        $this->get(route('customer.documents.file', ['initial-payment', $paid->order_id]))->assertNotFound();
        $this->get(route('customer.documents'))->assertOk()->assertDontSee('Payment receipt');
    }

    public function test_credit_warning_uses_the_allowance_and_the_statement_is_a_private_pdf(): void
    {
        $buyer = $this->customer();
        $buyer->customerRecord()->update(['credit_limit_cents' => 25000, 'overage_cents' => 5000]);
        $invoice = $this->invoice($buyer, 23999, 'STATEMENT-TEST');
        $this->get(route('customer.statement'))->assertRedirect(route('customer.login'));
        $this->actingAs($buyer)->get(route('customer.credit'))->assertOk()->assertSee('CAD $60.01')->assertDontSee('approaching your credit limit');
        $invoice->order->update(['subtotal_cents' => 24000]);
        $this->get(route('customer.credit'))->assertOk()->assertSee('80.0% used')->assertSee('approaching your credit limit');
        $this->get(route('customer.invoices'))->assertOk()->assertSee(route('customer.documents.file', ['invoice', $invoice->id, 'download' => 1]));
        $pdf = $this->get(route('customer.statement'))->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertDownload('account-statement-'.$buyer->customerRecord()->id.'-'.BusinessTime::today()->toDateString().'.pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->actingAs($this->admin())->get(route('customer.statement'))->assertForbidden();
    }

    public function test_reorder_prefills_available_lines_and_the_timeline_hides_staff_notes(): void
    {
        $buyer = $this->customer();
        $order = $this->order($buyer, 5000, 'REORDER-TEST', 'parked_admin');
        $product = Product::create(['category_id' => 1, 'is_active' => true, 'total_selling_price_cad' => 20,
            'slug' => 'test-reorder-product', 'qr_code' => 'REORDER', 'premium_marketing_name' => 'Reorder Cake']);
        $product->inventory()->create(['quantity_on_hand' => 4]);
        $order->items()->create(['product_id' => $product->id, 'name' => 'Reorder Cake', 'quantity' => 5, 'unit_cents' => 1000, 'line_cents' => 5000]);
        $order->items()->create(['name' => 'Retired legacy item', 'quantity' => 1, 'unit_cents' => 0, 'line_cents' => 0]);
        $order->events()->create(['description' => 'Status: parked_admin → warehouse_pending; payment: unpaid → unpaid · Internal notes', 'created_at' => now()->subSecond()]);
        $order->update(['status' => 'packing']);
        $this->actingAs($buyer)->get(route('customer.order', $order))->assertOk()
            ->assertSeeInOrder(['Order status history', 'Sent to warehouse', 'Packing'])->assertDontSee('Internal notes');
        $preview = route('customer.catalogue', ['reorder' => 1]);
        $this->withSession(['storefront_cart' => [$product->id => 2]])->post(route('customer.order.reorder', $order))
            ->assertRedirect($preview)->assertSessionHas('storefront_cart', [$product->id => 2]);
        $this->get($preview)->assertOk()->assertSee('Retired legacy item')->assertSee('Quantities adjusted')
            ->assertViewHas('reorder', fn ($draft) => $draft['quantities'] === [$product->id => 4]);
        $this->actingAs($this->customer())->post(route('customer.order.reorder', $order))->assertNotFound();
    }

    public function test_staff_can_view_and_bulk_print_the_same_customer_statement(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 30)->startOfDay()->addHours(16));
        $buyer = $this->customer();
        $second = $this->customer();
        $paidBuyer = $this->customer();
        $customer = $buyer->customerRecord();
        $customer->update(['account_type' => 'business', 'business_name' => 'Statement Bakery Fixture']);
        $invoice = $this->invoice($buyer, 18000, 'OPEN-STATEMENT');
        $secondInvoice = $this->invoice($second, 15000, 'SECOND-STATEMENT');
        $paid = $this->invoice($paidBuyer, 9500, 'PAID-STATEMENT');
        $paid->order->updateQuietly(['payment_status' => 'paid', 'manual_collected_cents' => 9500]);
        $invoice->order->settlements()->create(['amount_cents' => 3000, 'method' => 'cheque', 'note' => 'Confirmed partial payment']);

        $filename = 'account-statement-'.$customer->id.'-'.BusinessTime::today()->toDateString().'.pdf';
        $portal = $this->actingAs($buyer)->get(route('customer.statement'))->assertOk()->assertDownload($filename)->getContent();
        $this->get(route('admin.customers.statement', $second->customerRecord()))->assertRedirect(route('customer.orders'));
        $this->actingAs($this->admin())->get(route('admin.customers.show', $customer))->assertOk()->assertSee('View Statement')->assertSee('Download Statement PDF');
        $admin = $this->get(route('admin.customers.statement', $customer))->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')->assertHeader('Content-Disposition', 'inline; filename='.$filename);
        // PDF metadata timestamps and file identifiers change between render requests.
        $pages = fn (string $pdf) => preg_replace('/^\/(?:CreationDate|ModDate) \([^\r\n]+\)\r?\n/m', '', Str::before($pdf, '/ID[<'));
        $this->assertSame($pages($portal), $pages($admin->getContent()));
        $this->get(route('admin.customers.statement', [$customer, 'download' => 1]))->assertOk()->assertDownload($filename);

        $accountant = User::factory()->create(['role_id' => Role::where('name', 'Accountant / Bookkeeper')->value('id'), 'is_active' => true]);
        $this->actingAs($accountant)->get(route('admin.accounting.statements.index'))->assertOk()->assertSee('Statement Bakery Fixture')
            ->assertSee('Print All with a Balance')->assertDontSee($paidBuyer->customerRecord()->name);
        $url = route('admin.accounting.statements.print');
        $selected = $this->post($url, ['selection' => 'selected', 'customers' => [$customer->id]])->assertOk()
            ->assertSee('Statement Bakery Fixture')->assertSee($invoice->label)->assertSee('CAD 150.00')->assertDontSee($secondInvoice->label);
        $this->assertCount(1, $selected->viewData('statements'));
        $all = $this->post($url, ['selection' => 'all'])->assertOk()->assertSee($invoice->label)->assertSee($secondInvoice->label)->assertDontSee($paid->label);
        $this->assertCount(2, $all->viewData('statements'));
        $this->get(route('admin.accounting.statements.show', $customer))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->post($url, ['selection' => 'selected', 'customers' => [$paidBuyer->customerRecord()->id]])->assertSessionHasErrors('customers');
        $this->actingAs($buyer)->post($url, ['selection' => 'all'])->assertRedirect(route('customer.orders'));
    }

    public function test_accounting_can_download_selected_or_all_customer_statements(): void
    {
        $first = $this->customer();
        $second = $this->customer();
        $this->invoice($first, 12349, 'EXPORT-ONE');
        $this->invoice($second, 27651, 'EXPORT-TWO');
        $accountant = User::factory()->create(['role_id' => Role::where('name', 'Accountant / Bookkeeper')->value('id'), 'is_active' => true]);
        $this->actingAs($accountant)->get(route('admin.accounting.statements.index'))->assertOk()
            ->assertSee('Export PDF')->assertSee('Export Excel')->assertDontSee('Email Statements');

        $selection = ['selection' => 'selected', 'customers' => [$first->customerRecord()->id]];
        $all = ['selection' => 'all'];
        $filename = 'customer-statements-'.BusinessTime::today()->toDateString();
        $pdfUrl = route('admin.accounting.statements.export', 'pdf');
        foreach ([[$selection, 1], [$all, 2]] as [$input, $pageCount]) {
            $pdf = $this->post($pdfUrl, $input)->assertOk()->assertDownload($filename.'.pdf')->getContent();
            $this->assertStringStartsWith('%PDF-', $pdf);
            $this->assertSame($pageCount, preg_match_all('/\/Type\s*\/Page\b/', $pdf));
        }
        $excel = $this->post(route('admin.accounting.statements.export', 'xlsx'), $selection)->assertOk()->assertDownload($filename.'.xlsx');
        $this->assertStringStartsWith('PK', $excel->streamedContent());
        $this->post(route('admin.accounting.statements.review-email'), $all)->assertForbidden();
        $this->post(route('admin.accounting.statements.email'), ['token' => (string) Str::uuid()])->assertForbidden();
        $this->actingAs($first)->post($pdfUrl, $all)->assertRedirect(route('customer.orders'));
    }

    public function test_statement_email_review_uses_each_customers_own_invoice_and_is_safe_to_retry(): void
    {
        $first = $this->customer();
        $second = $this->customer();
        $changed = $this->customer();
        $invalid = $this->customer();
        $settled = $this->customer();
        $firstInvoice = $this->invoice($first, 12349, 'FIRST-EMAIL-STATEMENT');
        $secondInvoice = $this->invoice($second, 27651, 'SECOND-EMAIL-STATEMENT');
        $this->invoice($changed, 42000, 'CHANGED-EMAIL-STATEMENT');
        $this->invoice($invalid, 1499, 'INVALID-EMAIL-STATEMENT');
        $settledInvoice = $this->invoice($settled, 10000, 'SETTLED-EMAIL-STATEMENT');
        $invalid->customerRecord()->update(['email' => 'invalid']);
        $url = route('admin.accounting.statements.index');
        $store = route('admin.accounting.statements.email');
        $this->actingAs($this->admin())->get($url)->assertOk()->assertSee('Email Statements');
        $review = $this->post(route('admin.accounting.statements.review-email'), ['selection' => 'all'])->assertOk()
            ->assertSee($first->email)->assertSee($second->email)->assertSee('No valid email address')
            ->assertSee('We appreciate your business. Please find your statement of account attached.');
        $token = $review->viewData('token');
        $this->assertSame(0, EmailHistory::where('type', 'customer_statement')->count());

        $changed->customerRecord()->update(['email' => 'changed-while-reviewing@example.test']);
        $settledInvoice->order->updateQuietly(['payment_status' => 'paid', 'manual_collected_cents' => 10000]);
        $this->post($store, ['token' => $token])->assertRedirect($url)
            ->assertSessionHas('status', '2 statement emails queued. Skipped 2 customers whose balance or email address changed.');
        $emails = EmailHistory::where('type', 'customer_statement')->get()->keyBy('recipient');
        $this->assertCount(2, $emails);
        foreach ([[$first, $firstInvoice], [$second, $secondInvoice]] as [$buyer, $invoice]) {
            $mail = $emails[$buyer->email];
            $snapshot = $mail->payload['document']['statement'];
            $this->assertSame('queued', $mail->status);
            $this->assertSame([$buyer->email], $mail->recipients());
            $this->assertSame($buyer->customerRecord()->id, $snapshot['customer']['id']);
            $this->assertSame([$invoice->label], array_column($snapshot['rows'], 'invoice'));
        }
        $this->post($store, ['token' => $token])->assertRedirect($url)->assertSessionHasErrors('customers');
        $this->assertSame(2, EmailHistory::where('type', 'customer_statement')->count());
    }

    public function test_profile_approvals_cannot_overwrite_a_later_edit_and_rejections_are_recorded(): void
    {
        $buyer = $this->customer();
        $customer = $buyer->customerRecord();
        $phone = $buyer->phone ?: '5550100';
        $this->actingAs($buyer)->put(route('customer.profile.update'), ['name' => $buyer->name, 'phone' => $phone, 'city' => 'Toronto'])
            ->assertForbidden();
        app(\App\Services\CustomerProfileChanges::class)->submit($buyer, $customer, ['name' => $buyer->name, 'phone' => $phone, 'city' => 'Toronto']);
        $change = $customer->profileRequests()->sole();
        $this->put(route('customer.profile.update'), ['name' => 'Second request', 'phone' => $phone])->assertForbidden();
        $customer->update(['city' => 'Markham']);
        $this->actingAs($this->admin())->patch(route('admin.profile-requests.review', $change), ['status' => 'approved'])->assertSessionHasErrors('decision');
        $this->assertSame('Markham', $customer->fresh()->city);
        $this->patch(route('admin.profile-requests.review', $change), ['status' => 'rejected', 'review_note' => 'Please confirm the new city.'])
            ->assertSessionHasNoErrors();
        $this->actingAs($buyer)->get(route('customer.profile'))->assertOk()->assertSee('Rejected')->assertSee('Please confirm the new city.');
        $this->actingAs($this->customer())->get(route('customer.profile'))->assertOk()->assertDontSee('Please confirm the new city.');
    }

    public function test_admin_invoice_payments_lists_legacy_and_online_collections(): void
    {
        $buyer = $this->customer();
        $legacy = $this->invoice($buyer, 12500, 'LEGACY-CASH');
        $legacy->order->updateQuietly(['payment_method' => 'cash', 'payment_status' => 'paid']);
        $partial = $this->invoice($buyer, 4000, 'PARTIAL-PAYMENT-LIST');
        $partial->order->settlements()->create(['amount_cents' => 2000, 'method' => 'etransfer', 'received_on' => '2026-12-10',
            'entry_kind' => 'payment', 'note' => 'Dated collection']);
        $unpaid = $this->invoice($buyer, 15000, 'UNPAID-PAYMENT-LIST');
        $deleted = $this->invoice($buyer, 16000, 'DELETED-PAYMENT-LIST');
        $deleted->order->updateQuietly(['payment_method' => 'cash', 'payment_status' => 'paid']);
        $deleted->order->deleteQuietly();
        $online = $this->order($buyer, 17500, 'WEB-PAID', 'warehouse_pending');
        $sandbox = $this->order($buyer, 25000, 'TEST-WEB-PAYMENT', 'warehouse_pending');
        foreach (['live' => $online, 'sandbox' => $sandbox] as $mode => $order) {
            Payment::create(['order_id' => $order->id, 'reference' => (string) Str::uuid(), 'provider' => 'helcim',
                'mode' => $mode, 'status' => 'paid', 'amount_cents' => $order->subtotal_cents, 'transaction_id' => 'gw-'.$mode,
                'currency' => 'CAD', 'paid_at' => '2026-12-10 02:30:00', 'expires_at' => '2026-12-10 03:00:00']);
        }

        $url = route('admin.invoice-payments.index');
        $this->actingAs($buyer)->get($url)->assertRedirect(route('customer.orders'));
        $this->actingAs($this->admin())->get($url)->assertOk()
            ->assertSee($legacy->label)->assertSee('CAD $125.00')->assertSee('Cash')
            ->assertSee($partial->label)->assertSee('CAD $20.00')
            ->assertSee($online->number)->assertSee('CAD $175.00')->assertSee('gw-live')->assertSee('Helcim')
            ->assertSee(route('admin.orders.payments', $legacy->order_id))
            ->assertDontSee($unpaid->label)->assertDontSee($deleted->label)->assertDontSee($sandbox->number);
        $paid = $this->get($url.'?status=paid')->assertOk()->viewData('payments');
        $this->assertSame(['settlement', 'gateway', 'manual-original'], $paid->getCollection()->pluck('source_type')->all());
        $this->get($url.'?status=pending')->assertOk()->assertSee('No invoice payments match this filter.');
        $role = Role::create(['name' => 'Invoice checkout reviewer', 'permissions' => ['payments.manage']]);
        $reviewer = User::factory()->create(['role_id' => $role->id, 'is_active' => true]);
        $this->actingAs($reviewer)->get($url)->assertOk()->assertDontSee($legacy->label)->assertDontSee($online->number);
        $this->assertDatabaseCount('invoice_payments', 0);
        $this->assertDatabaseCount('order_settlements', 1);
    }

    public function test_invoice_payment_filters_use_signed_collections_and_real_remaining_invoice_balances(): void
    {
        $buyer = $this->customer();
        $cash = $this->invoice($buyer, 10000, 'REPORT-CASH');
        $partial = $this->invoice($buyer, 25000, 'REPORT-PARTIAL');
        $cleared = $this->invoice($buyer, 12000, 'REPORT-CORRECTION');
        $online = $this->invoice($buyer, 20000, 'REPORT-GATEWAY');
        $cancelled = $this->invoice($buyer, 99999, 'REPORT-CANCELLED');
        $cancelled->order->updateQuietly(['status' => 'cancelled']);
        $partial->update(['due_date' => '2026-12-28']);

        foreach ([
            [$cash, 'cash', 10000, 'payment', 'cash-paid'],
            [$cash, 'cash', -10000, 'reversal', 'cash-reversed'],
            [$partial, 'etransfer', 5000, 'payment', 'transfer-confirmed'],
            [$cleared, 'cash', 12000, 'payment', 'cash-corrected'],
            [$cleared, 'cash', -12000, 'correction_debit', 'cash-corrected-out'],
            [$cleared, 'cheque', 12000, 'correction_credit', 'cash-corrected-to-cheque'],
        ] as [$invoice, $method, $amount, $kind, $reference]) {
            $invoice->order->settlements()->create([
                'method' => $method, 'amount_cents' => $amount, 'entry_kind' => $kind,
                'reference' => $reference, 'received_on' => '2026-12-10', 'note' => 'Report fixture',
            ]);
        }
        $gateway = Payment::create(['order_id' => $online->order_id, 'reference' => (string) Str::uuid(), 'provider' => 'stripe',
            'mode' => 'live', 'status' => 'partially_refunded', 'amount_cents' => 20000, 'refunded_cents' => 3000,
            'transaction_id' => 'report-gateway-payment', 'currency' => 'CAD', 'paid_at' => '2026-12-10 15:30:00',
            'expires_at' => '2026-12-10 16:00:00']);
        \Illuminate\Support\Facades\DB::table('payment_refunds')->insert([
            'payment_id' => $gateway->id, 'provider_refund_id' => 'report-itemized-refund', 'amount_cents' => 1000,
            'status' => 'completed', 'created_at' => '2026-12-10 15:45:00', 'updated_at' => '2026-12-10 15:45:00',
        ]);

        $url = route('admin.invoice-payments.index');
        $this->actingAs($this->admin());
        $received = $this->get($url.'?status=received')->assertOk()->assertSee('Payment Received')
            ->assertSee('cash-reversed')->assertSee('transfer-confirmed')->assertSee('report-itemized-refund')
            ->assertSee('Gateway refund (date unavailable)');
        $this->assertSame(['Net payments received' => 34000], $received->viewData('totals'));

        $cashOnly = $this->get($url.'?status=cash')->assertOk()->assertSee('Cash Received')
            ->assertSee('cash-reversed')->assertSee('cash-corrected-out')->assertDontSee('transfer-confirmed')
            ->assertDontSee('cash-corrected-to-cheque')->assertDontSee('report-gateway-payment');
        $this->assertSame(['Net cash received' => 0], $cashOnly->viewData('totals'));
        $this->assertSame(['cash'], $cashOnly->viewData('payments')->getCollection()->pluck('method')->unique()->values()->all());

        $outstanding = $this->get($url.'?status=outstanding')->assertOk()->assertSee('Outstanding Payments')
            ->assertSee($cash->label)->assertSee($partial->label)->assertSee('2026-12-28')
            ->assertDontSee($cleared->label)->assertDontSee($cancelled->label);
        $this->assertSame(['Total outstanding' => 33000], $outstanding->viewData('totals'));
        $this->assertSame(20000, $outstanding->viewData('payments')->getCollection()->firstWhere('order_id', $partial->order_id)->amount_cents);

        $role = Role::create(['name' => 'Checkout review only', 'permissions' => ['payments.manage']]);
        $reviewer = User::factory()->create(['role_id' => $role->id, 'is_active' => true]);
        $this->actingAs($reviewer)->get($url)->assertOk()->assertDontSee('Outstanding Payments');
        foreach (['received', 'outstanding', 'cash'] as $filter) {
            $this->get($url.'?status='.$filter)->assertForbidden();
            $this->get($url.'?status='.$filter.'&format=pdf')->assertForbidden();
        }
    }

    public function test_invoice_payment_print_and_pdf_include_the_entire_filtered_report(): void
    {
        $buyer = $this->customer();
        $invoice = $this->invoice($buyer, 10000, 'REPORT-EXPORT');
        for ($line = 1; $line <= 37; $line++) {
            $invoice->order->settlements()->create([
                'method' => 'cash', 'amount_cents' => 100, 'entry_kind' => 'payment',
                'reference' => 'cash-line-'.str_pad((string) $line, 2, '0', STR_PAD_LEFT),
                'received_on' => '2026-12-10', 'note' => 'Report fixture',
            ]);
        }
        $invoice->order->settlements()->create([
            'method' => 'etransfer', 'amount_cents' => 200, 'entry_kind' => 'payment',
            'reference' => 'non-cash-line', 'received_on' => '2026-12-10', 'note' => 'Report fixture',
        ]);

        $url = route('admin.invoice-payments.index', ['status' => 'cash']);
        $this->actingAs($this->admin())->get($url)->assertOk()->assertDontSee('cash-line-01')->assertDontSee('non-cash-line')
            ->assertSee('Export PDF')->assertSee('Print')->assertSee('CAD $37.00');
        $print = $this->get($url.'&format=print&page=2')->assertOk()->assertSee('Cash Received')
            ->assertSee('cash-line-01')->assertSee('cash-line-37')->assertSee('Net cash received')->assertSee('CAD $37.00')
            ->assertDontSee('non-cash-line')->assertDontSee('View payments');
        $this->assertCount(37, $print->viewData('payments'));
        $pdf = $this->get($url.'&format=pdf&page=2')->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'attachment; filename="invoice-payments-cash.pdf"');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->assertGreaterThan(1, preg_match_all('/\/Type\s*\/Page\b/', $pdf->getContent()));
        $this->actingAs($buyer)->get($url.'&format=pdf')->assertRedirect(route('customer.orders'));
    }

    public function test_selected_invoices_consolidate_in_one_verified_helcim_receipt_and_webhook_is_idempotent(): void
    {
        $buyer = $this->customer();
        $first = $this->invoice($buyer, 10000, 'INVOICE-ONE');
        $second = $this->invoice($buyer, 15000, 'INVOICE-TWO');
        $untouched = $this->invoice($buyer, 32000, 'INVOICE-THREE');
        $otherBuyer = $this->customer();
        $other = $this->invoice($otherBuyer, 10000, 'INVOICE-OTHER');
        $this->gateway();
        Http::preventStrayRequests();
        $transaction = [];
        Http::fake(function ($request) use (&$transaction) {
            if (str_ends_with($request->url(), '/helcim-pay/initialize')) {
                $this->assertEquals(250, $request['amount']);
                $this->assertSame(0, $request['hasConvenienceFee']);
                $this->assertCount(2, $request['invoiceRequest']['lineItems']);
                $this->assertNotEmpty($request['invoiceRequest']['lineItems'][0]['sku']);
                $transaction = ['invoiceNumber' => $request['invoiceRequest']['invoiceNumber'], 'transactionId' => '78910',
                    'status' => 'APPROVED', 'type' => 'purchase', 'currency' => 'CAD', 'amount' => '250.00'];
                return Http::response(['checkoutToken' => str_repeat('a', 22), 'secretToken' => 'never-stored']);
            }
            return Http::response(str_contains($request->url(), '/card-transactions?') ? [$transaction] : $transaction);
        });

        $this->actingAs($buyer)->get(route('customer.invoices'))->assertOk()->assertSee('Pay Outstanding Balance')->assertSee('Pay '.$first->label);
        $data = ['invoice_ids' => [$first->id, $second->id], 'expected_total' => 25000];
        $this->post(route('customer.invoice-payments.start'), ['invoice_ids' => [$other->id], 'expected_total' => 10000])->assertNotFound();
        $this->postJson(route('customer.invoice-payments.start'), array_replace($data, ['expected_total' => 24999]))->assertUnprocessable();
        $this->post(route('customer.invoice-payments.start'), $data)->assertRedirect()->assertSessionHas('open_helcim', true);
        $payment = InvoicePayment::sole();
        $this->post(route('customer.invoice-payments.start'), $data)->assertRedirect(route('customer.invoice-payments.show', $payment->reference));
        $this->assertDatabaseCount('invoice_payments', 1);
        $this->assertDatabaseCount('order_settlements', 0);
        $this->get(route('customer.invoice-payments.show', $payment->reference))->assertOk()->assertSee('Pay CAD $250.00 by card');
        $this->actingAs($otherBuyer)->get(route('customer.invoice-payments.show', $payment->reference))->assertNotFound();
        $this->actingAs($buyer)->postJson(route('customer.invoice-payments.confirm', $payment->reference), ['transaction_id' => '78910'])
            ->assertOk()->assertJson(['paid' => true]);

        $body = json_encode(['type' => 'cardTransaction', 'id' => '78910']);
        $time = (string) time();
        $signature = base64_encode(hash_hmac('sha256', 'invoice-test.'.$time.'.'.$body, 'webhook-test', true));
        $this->call('POST', '/payments/card-events?mode=live', [], [], [], ['CONTENT_TYPE' => 'application/json',
            'HTTP_WEBHOOK_ID' => 'invoice-test', 'HTTP_WEBHOOK_TIMESTAMP' => $time, 'HTTP_WEBHOOK_SIGNATURE' => 'v1,'.$signature], $body)->assertOk();

        $this->assertDatabaseCount('customer_receipts', 1);
        $this->assertDatabaseCount('order_settlements', 2);
        $this->assertSame(0, $first->order->fresh()->balance_cents);
        $this->assertSame(0, $second->order->fresh()->balance_cents);
        $this->assertSame(32000, $untouched->order->fresh()->balance_cents);
        $event = $payment->fresh()->receipt->events()->sole();
        $this->get(route('customer.documents.file', ['account-receipt', $event->id]))->assertNotFound();
        $this->actingAs($this->admin());
        $document = ['customer' => $buyer->customerRecord(), 'kind' => 'account-receipt', 'document' => $event->id];
        $this->get(route('admin.customers.documents.file', $document))->assertOk()
            ->assertSee($first->label)->assertSee($second->label)->assertSee('Card (Helcim)')->assertDontSee($untouched->label);
        $this->get(route('admin.customers.documents.file', $document + ['download' => 1]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame(['selected', 'ready', 'paid'], $payment->events()->pluck('action')->all());

        $history = $this->get(route('admin.invoice-payments.index', ['status' => 'paid']))->assertOk()
            ->assertSee('78910')->assertSee($payment->fresh()->receipt->number)
            ->assertSee($first->label)->assertSee($second->label)->assertSee(route('admin.invoice-payments.show', $payment->reference));
        $rows = $history->viewData('payments');
        $this->assertSame(1, $rows->total());
        $this->assertSame(25000, (int) $rows->items()[0]->amount_cents);
    }

    public function test_mismatched_gateway_amount_is_recorded_for_review_without_a_paid_receipt(): void
    {
        $buyer = $this->customer();
        $invoice = $this->invoice($buyer, 25000, 'REVIEW-INVOICE');
        $this->gateway();
        Http::preventStrayRequests();
        $row = [];
        $refund = null;
        Http::fake(function ($request) use (&$row, &$refund) {
            if (str_ends_with($request->url(), '/helcim-pay/initialize')) {
                $row = ['invoiceNumber' => $request['invoiceRequest']['invoiceNumber'], 'transactionId' => '78911', 'status' => 'APPROVED',
                    'type' => 'purchase', 'currency' => 'CAD', 'amount' => '200.00'];
                return Http::response(['checkoutToken' => str_repeat('b', 22)]);
            }
            return Http::response(str_contains($request->url(), '/card-transactions?') ? array_values(array_filter([$row, $refund])) : $row);
        });
        $this->actingAs($buyer)->post(route('customer.invoice-payments.start'), ['invoice_ids' => [$invoice->id], 'expected_total' => 25000])->assertRedirect();
        $payment = InvoicePayment::sole();
        $this->postJson(route('customer.invoice-payments.confirm', $payment->reference), ['transaction_id' => '78911'])->assertOk()->assertJson(['paid' => false]);
        $this->assertDatabaseHas('invoice_payments', ['transaction_id' => '78911', 'status' => 'needs_review']);
        $this->assertDatabaseCount('customer_receipts', 0);
        $this->assertSame(25000, $invoice->order->fresh()->balance_cents);
        $this->get(route('admin.invoice-payments.show', $payment->reference))->assertRedirect(route('customer.orders'));
        $this->actingAs($this->admin())->get(route('admin.invoice-payments.show', $payment->reference))->assertOk()
            ->assertSee('Transaction log')->assertSee('whose currency or amount differs');
        $this->get(route('admin.invoice-payments.index', ['status' => 'needs_review']))->assertOk()
            ->assertSee($invoice->label)->assertSee(route('admin.invoice-payments.show', $payment->reference));
        $this->get(route('admin.invoice-payments.index', ['status' => 'paid']))->assertOk()
            ->assertSee('No invoice payments match this filter.');
        $refund = array_replace($row, ['transactionId' => '78912', 'type' => 'refund']);
        $this->post(route('admin.invoice-payments.check', $payment->reference))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('refunded', $payment->fresh()->status);
        $this->assertDatabaseCount('customer_receipts', 0);
    }

    public function test_abandoned_or_declined_helcim_attempts_leave_the_invoice_unpaid(): void
    {
        $buyer = $this->customer();
        $invoice = $this->invoice($buyer, 25000, 'UNPAID-HELCIM');
        $this->gateway();
        Http::preventStrayRequests();
        $detail = [];
        $listed = [];
        Http::fake(function ($request) use (&$detail, &$listed) {
            if (str_ends_with($request->url(), '/helcim-pay/initialize')) {
                return Http::response(['checkoutToken' => str_repeat('c', 22)]);
            }

            return Http::response(str_contains($request->url(), '/card-transactions?') ? $listed : $detail);
        });
        $this->actingAs($buyer)->post(route('customer.invoice-payments.start'), ['invoice_ids' => [$invoice->id], 'expected_total' => 25000])
            ->assertRedirect()->assertSessionHas('open_helcim', true);
        $payment = InvoicePayment::sole();
        $confirmUrl = route('customer.invoice-payments.confirm', $payment->reference);
        $checkUrl = route('customer.invoice-payments.check', $payment->reference);
        $this->post($checkUrl)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('unpaid', $invoice->order->fresh()->payment_status);

        $detail = ['invoiceNumber' => $payment->provider_invoice, 'transactionId' => '78913', 'status' => 'DECLINED',
            'type' => 'purchase', 'currency' => 'CAD', 'amount' => '250.00'];
        $listed = [array_replace($detail, ['status' => 'APPROVED'])];
        $this->postJson($confirmUrl, ['transaction_id' => '78913'])->assertOk()->assertJson(['paid' => false]);
        $this->post($checkUrl)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertNull($payment->fresh()->paid_at);
        $this->assertSame('unpaid', $invoice->order->fresh()->payment_status);
        $this->assertSame(25000, $invoice->order->fresh()->balance_cents);
        $this->assertDatabaseCount('customer_receipts', 0);
        $this->assertDatabaseCount('order_settlements', 0);
    }

    public function test_portal_checkout_retries_an_invalid_token_and_supports_more_than_twenty_invoices(): void
    {
        $buyer = $this->customer();
        $ids = [];
        for ($i = 1; $i <= 21; $i++) {
            $ids[] = $this->invoice($buyer, 2500, 'GROUPED-HELCIM-'.$i)->id;
        }
        $this->gateway();
        Http::preventStrayRequests();
        $token = 'invalid-length-token';
        Http::fake(function ($request) use (&$token) {
            $this->assertStringEndsWith('/helcim-pay/initialize', $request->url());
            $this->assertEquals(525, $request['amount']);
            $this->assertCount(1, $request['invoiceRequest']['lineItems']);
            $this->assertEquals(525, $request['invoiceRequest']['lineItems'][0]['total']);

            return Http::response(['checkoutToken' => $token]);
        });
        $url = route('customer.invoice-payments.start');
        $selection = ['invoice_ids' => $ids, 'expected_total' => 52500];
        $this->actingAs($buyer)->post($url, $selection)->assertRedirect()->assertSessionHas('open_helcim', false);
        $this->assertSame('init_failed', InvoicePayment::sole()->status);
        $this->assertNull(InvoicePayment::sole()->checkout_token);
        $token = str_repeat('d', 22);
        $this->post($url, $selection)->assertRedirect()->assertSessionHas('open_helcim', true);
        $pending = InvoicePayment::where('status', 'pending')->sole();
        $this->assertEqualsCanonicalizing($ids, $pending->allocations()->pluck('customer_invoice_id')->all());
        $this->get(route('customer.invoice-payments.show', $pending->reference))->assertOk()->assertSee('data-open-on-load', false)
            ->assertSee('Pay CAD $525.00 by card');
        $this->assertDatabaseCount('order_settlements', 0);
    }

    public function test_support_is_owned_by_the_customer_and_staff_can_reply_update_status_and_keep_private_notes(): void
    {
        $buyer = $this->customer();
        $this->actingAs($buyer)->post(route('customer.support.store'), ['subject' => 'Delivery question', 'body' => 'Can you check my delivery?'])->assertRedirect();
        $ticket = SupportTicket::sole();
        $this->assertDatabaseHas('email_history', ['type' => 'support_request', 'recipient' => config('mail.order_notification_address'), 'status' => 'queued']);
        $this->assertSame('pending', $ticket->status);
        $this->get(route('customer.support.show', $ticket))->assertOk()->assertSee('Can you check my delivery?');
        $this->patch(route('admin.support.status', $ticket), ['status' => 'resolved'])->assertRedirect(route('customer.orders'));
        $this->actingAs($this->customer())->get(route('customer.support.show', $ticket))->assertNotFound();
        $this->post(route('customer.support.reply', $ticket), ['body' => 'Unauthorized'])->assertNotFound();
        $this->actingAs($this->admin())->get(route('admin.support.index'))->assertOk()->assertSee('Delivery question');
        $this->patch(route('admin.support.status', $ticket), ['status' => 'in_progress'])->assertRedirect();
        $this->post(route('admin.support.reply', $ticket), ['body' => 'We are looking into it.'])->assertRedirect();
        $this->post(route('admin.support.reply', $ticket), ['body' => 'Internal handover', 'internal' => true])->assertRedirect();
        $this->patch(route('admin.support.status', $ticket), ['status' => 'resolved'])->assertRedirect();
        $this->actingAs($buyer)->get(route('customer.support.show', $ticket))->assertOk()->assertSee('We are looking into it.')
            ->assertSee('Resolved')->assertDontSee('Internal handover');
        $this->post(route('customer.support.reply', $ticket), ['body' => 'I still have a question.'])->assertRedirect();
        $this->assertSame('pending', $ticket->fresh()->status);
    }

    private function gateway(): void
    {
        GatewaySetting::forceCreate(['id' => 1, 'mode' => 'live', 'helcim_enabled' => true, 'credentials' => [
            'live' => ['helcim' => ['api_token' => 'test-only-token', 'webhook_secret' => base64_encode('webhook-test')]],
        ]]);
    }

    private function customer(): User
    {
        return User::factory()->create(['role_id' => Role::where('name', 'Customer')->value('id'), 'is_active' => true, 'account_type' => 'individual']);
    }

    private function admin(): User
    {
        return User::factory()->create(['role_id' => Role::where('is_super', true)->value('id'), 'is_active' => true]);
    }

    private function invoice(User $buyer, int $amount, string $number): CustomerInvoice
    {
        $order = $this->order($buyer, $amount, $number, 'delivered');
        $order->items()->create(['name' => 'Invoice item', 'quantity' => 1, 'unit_cents' => $amount, 'line_cents' => $amount]);

        return app(CustomerInvoicing::class)->issue($order);
    }

    private function order(User $buyer, int $amount, string $number, string $status): Order
    {
        return Order::create(['customer_id' => $buyer->customerRecord()->id, 'number' => $number, 'checkout_token' => Str::uuid(),
            'first_name' => 'Invoice', 'last_name' => 'Buyer', 'email' => $buyer->email, 'phone' => '123',
            'address' => '', 'city' => '', 'province' => '', 'postal_code' => '', 'country' => 'Canada', 'fulfillment' => 'pickup',
            'ordered_at' => now(), 'status' => $status, 'payment_method' => 'credit', 'payment_status' => 'unpaid',
            'subtotal_cents' => $amount, 'delivery_cents' => 0, 'tax_cents' => 0, 'currency' => 'CAD']);
    }
}
