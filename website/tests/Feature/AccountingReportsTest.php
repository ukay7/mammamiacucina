<?php

namespace Tests\Feature;

use App\Models\{Category, Order, Payment, Product, Role, Supplier, SupplierOrder, User};
use App\Services\{AccountingLedger, AccountingReports, CustomerInvoicing, PaymentReconciliation};
use App\Support\BusinessTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AccountingReportsTest extends TestCase
{
    use RefreshDatabase;

    public function test_accounting_role_can_read_and_export_all_reports_without_mutating_business_records(): void
    {
        $accountant = $this->accountant();
        $order = $this->order();
        $order->items()->create(['name' => 'Test item', 'quantity' => 1, 'unit_cents' => 10000, 'line_cents' => 10000]);
        $invoice = app(CustomerInvoicing::class)->issue($order);
        $this->actingAs($accountant)->get(route('admin.accounting.index'))->assertOk()->assertSee('Profit and Loss')->assertDontSee('Post balanced journals');
        foreach (array_keys(AccountingReports::REPORTS) as $kind) {
            $this->get(route('admin.accounting.report', $kind))->assertOk();
            $this->get(route('admin.accounting.report', [$kind, 'format' => 'csv']))->assertDownload($kind.'.csv');
            $this->get(route('admin.accounting.report', [$kind, 'format' => 'print']))->assertOk()->assertSee('Print / Save PDF');
        }
        $this->get(route('admin.accounting.report', 'documents'))->assertSee($invoice->label)->assertSee('Download PDF');
        $this->get(route('admin.accounting.document', [$order->customer_id, 'invoice', $invoice->id, 'download' => 1]))->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->get(route('admin.accounting.document', [$order->customer_id, 'account-proof', $invoice->id]))->assertNotFound();
        $this->get(route('admin.orders.show', $order))->assertForbidden();
        $this->patch(route('admin.orders.update', $order))->assertForbidden();
        $this->put(route('admin.customers.update', $order->customer_id))->assertForbidden();
        $this->get(route('admin.accounting.template'))->assertForbidden();
        $this->post(route('admin.accounting.import'))->assertForbidden();
    }

    public function test_cash_flow_reports_confirmed_payments_until_bank_journals_are_available(): void
    {
        $dates = ['from' => '2026-11-01', 'to' => '2026-11-30'];
        $order = $this->order();
        $order->updateQuietly(['payment_method' => 'cash', 'payment_status' => 'paid', 'paid_at' => '2026-12-01 04:59:00', 'manual_collected_cents' => 10000]);
        foreach ([
            ['payment', 5000, 'etransfer', '2026-11-01'],
            ['refund', -2000, 'cash', '2026-11-12'],
            ['bounced_cheque', -1500, 'cheque', '2026-11-16'],
            ['correction_debit', -5000, 'etransfer', '2026-11-25'],
            ['payment', 900, 'cash', '2026-12-01'],
            ['payment', 800, 'cash', '2026-10-31'],
        ] as [$kind, $amount, $method, $received]) {
            $order->settlements()->create(['entry_kind' => $kind, 'amount_cents' => $amount, 'method' => $method, 'received_on' => $received, 'note' => 'Report fixture']);
        }
        $this->order();
        $sandbox = $this->order();
        Payment::create(['order_id' => $sandbox->id, 'reference' => (string) Str::uuid(), 'provider' => 'helcim',
            'mode' => 'sandbox', 'status' => 'paid', 'amount_cents' => 11000, 'refunded_cents' => 0,
            'currency' => 'CAD', 'expires_at' => '2026-11-15 20:00:00', 'paid_at' => '2026-11-15 19:00:00']);

        $this->actingAs($this->accountant());
        $url = fn (array $filters = []) => route('admin.accounting.report', ['cash-flow', ...$dates, ...$filters]);
        $rows = [['Customer payments received', '150.00'], ['Customer refunds paid', '-20.00'],
            ['Reversals and bounced cheques', '-15.00'], ['Net recorded customer payments', '115.00']];
        $report = $this->get($url())->assertOk()->assertSee('Source: confirmed customer payment activity')->assertDontSee('Closing cash');
        $this->assertSame($rows, $report->viewData('paginator')->items());
        $this->get($url(['source' => 'ledger']))->assertOk()->assertSee('No cash or bank journals have been imported');
        $this->get($url(['source' => 'payments', 'format' => 'print']))->assertOk()->assertSee('115.00');
        $csv = $this->get($url(['source' => 'payments', 'format' => 'csv']))->assertDownload('cash-flow.csv');
        $this->assertStringContainsString('"Net recorded customer payments",115.00', $csv->streamedContent());
        $this->get($url(['from' => '2026-10-01', 'to' => '2026-10-30', 'source' => 'payments']))->assertOk()->assertSee('No records match these filters.');

        $admin = User::factory()->create(['is_active' => true, 'role_id' => Role::where('is_super', true)->value('id')]);
        $this->actingAs($admin)->post(route('admin.accounting.import'), ['ledger' => $this->csv([
            ['opening', '2026-10-15', 'cash', 'Bank', '250', 'opening'],
            ['opening', '2026-10-15', 'equity', 'Capital', '-250'],
            ['income', '2026-11-08', 'cash', 'Bank', '150', 'operating'],
            ['income', '2026-11-08', 'revenue', 'Sales', '-150'],
        ])])->assertSessionHasNoErrors();
        $this->actingAs($this->accountant())->get($url())->assertOk()
            ->assertSeeTextInOrder(['Source: imported cash and bank journals', 'Opening cash', '250.00', 'Closing cash', '400.00'])
            ->assertDontSee('Net recorded customer payments');
        $this->assertSame($rows, $this->get($url(['source' => 'payments']))->assertOk()->viewData('paginator')->items());
    }

    public function test_balanced_ledger_import_populates_statements_and_ages_partial_supplier_payments(): void
    {
        $admin = User::factory()->create(['is_active' => true, 'role_id' => Role::where('is_super', true)->value('id')]);
        $supplier = Supplier::create(['name' => 'Test Supplier', 'name_key' => hash('sha256', 'test supplier')]);
        $data = [
            ['open', '2026-01-01', 'cash', 'Bank', '1000.00', 'opening'],
            ['open', '2026-01-01', 'equity', 'Capital', '-1000.00'],
            ['sale', '2026-01-05', 'cash', 'Bank', '275', 'operating'],
            ['sale', '2026-01-05', 'revenue', 'Sales', '-250'],
            ['sale', '2026-01-05', 'gst_collected', 'GST/HST', '-25'],
            ['bill', '2026-01-06', 'expense', 'Rent', '100', '', $supplier->id, 'BILL-17'],
            ['bill', '2026-01-06', 'gst_itc', 'Recoverable tax', '10', '', $supplier->id, 'BILL-17'],
            ['bill', '2026-01-06', 'payable', 'Vendor control', '-110', '', $supplier->id, 'BILL-17', '2026-01-15'],
            ['pay', '2026-01-19', 'payable', 'Vendor control', '40', '', $supplier->id, 'BILL-17'],
            ['pay', '2026-01-19', 'cash', 'Bank', '-40', 'operating'],
            ['cost', '2026-01-22', 'cogs', 'Inventory used', '30'],
            ['cost', '2026-01-22', 'asset', 'Inventory', '-30'],
        ];
        $this->actingAs($admin)->post(route('admin.accounting.import'), ['ledger' => $this->csv($data)])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('accounting_journals', 5);
        $this->post(route('admin.accounting.import'), ['ledger' => $this->csv($data)])->assertSessionHasErrors('ledger');
        $this->post(route('admin.accounting.import'), ['ledger' => $this->csv([['bad', '2026-01-06', 'expense', 'Rent', '25']])])
            ->assertSessionHasErrors('ledger');
        $this->assertDatabaseCount('accounting_journals', 5);
        $this->actingAs($this->accountant());
        $dates = ['from' => '2026-01-01', 'to' => '2026-03-01'];
        $this->get(route('admin.accounting.report', ['profit-loss', ...$dates]))->assertOk()->assertSee('120.00');
        $this->get(route('admin.accounting.report', ['balance-sheet', ...$dates]))->assertOk()->assertSee('1215.00');
        $this->get(route('admin.accounting.report', ['cash-flow', ...$dates]))->assertOk()->assertSee('1235.00');
        $payables = $this->get(route('admin.accounting.report', ['payables', ...$dates, 'supplier' => $supplier->id]));
        $payables->assertOk()->assertSee('BILL-17')->assertSee('31–60 Days');
        $this->assertSame('70.00', $payables->viewData('paginator')->items()[0][5]);
        $this->get(route('admin.accounting.report', ['tax', ...$dates]))->assertOk()->assertSee('Approved input tax credits')->assertSee('25.00');
        $this->get(route('admin.accounting.report', ['expenses', ...$dates]))->assertOk()->assertSee('Rent')->assertSee('100.00');
        $this->get(route('admin.accounting.report', ['cogs', ...$dates]))->assertOk()->assertSeeTextInOrder(['Inventory used', '30.00']);
    }

    public function test_operational_reports_reconcile_to_invoice_payment_inventory_and_purchase_records(): void
    {
        $this->travelTo(BusinessTime::local('2026-11-15 17:00:00'));
        $dates = ['from' => '2026-11-01', 'to' => '2026-11-30'];
        $supplier = Supplier::create(['name' => 'Fixture Supplier', 'name_key' => hash('sha256', 'fixture supplier')]);
        $category = Category::firstOrFail();
        $product = Product::create(['slug' => 'report-carton', 'category_id' => $category->id, 'supplier_id' => $supplier->id,
            'premium_marketing_name' => 'Fixture carton', 'product_code' => 'REPORT-1', 'is_active' => true]);
        $product->inventory()->create(['quantity_on_hand' => 10]);
        $product->pricingDraft()->create(['inputs' => ['purchase_price' => '12.50', 'purchase_basis' => 'carton', 'currency' => 'CAD'], 'options' => [], 'revision' => 1]);

        $order = $this->order();
        $order->items()->create(['product_id' => $product->id, 'product_code' => $product->product_code,
            'name' => $product->premium_marketing_name, 'quantity' => 2, 'unit_cents' => 5000, 'line_cents' => 10000]);
        $invoice = app(CustomerInvoicing::class)->issue($order);
        $order->settlements()->create(['method' => 'cash', 'entry_kind' => 'payment', 'amount_cents' => 4000,
            'received_on' => '2026-11-15', 'note' => 'Partial cash payment']);

        $purchase = SupplierOrder::create(['supplier_id' => $supplier->id, 'supplier_snapshot' => [], 'warehouse_name' => 'Fixture warehouse',
            'totals' => ['CAD' => '50.00'], 'request_key' => (string) Str::uuid(), 'request_hash' => str_repeat('a', 64), 'status' => 'received']);
        $purchaseItem = $purchase->items()->create(['product_id' => $product->id, 'name' => $product->premium_marketing_name,
            'quantity' => 4, 'currency' => 'CAD', 'unit_cost' => '12.50', 'line_total' => '50.00', 'pricing_snapshot' => []]);
        $purchase->receipt()->create(['add_to_inventory' => false, 'received_by_name' => 'Fixture receiver', 'received_at' => now(),
            'reason' => 'Fixture receipt', 'request_key' => (string) Str::uuid(), 'request_hash' => str_repeat('b', 64)])
            ->items()->create(['supplier_order_item_id' => $purchaseItem->id, 'product_id' => $product->id, 'name' => $product->premium_marketing_name, 'quantity' => 4]);

        $this->actingAs($this->accountant());
        $report = fn (string $kind, array $filters = []) => $this->get(route('admin.accounting.report', [$kind, ...$dates, ...$filters]))
            ->assertOk()->viewData('paginator')->items();
        $customer = $order->customer_id;
        $this->assertSame('70.00', $report('receivables', ['customer' => $customer])[1][7]);
        $sales = $report('sales', ['customer' => $customer, 'product' => $product->id, 'invoice_status' => 'outstanding']);
        $this->assertSame(['REPORT-1', 'Fixture carton', '2', '100.00'], array_map('strval', array_slice($sales[0], 2)));
        $this->assertSame(['cash', 'manual', 'Payment received', 1, '40.00'], $report('payments', ['transaction' => 'payment', 'method' => 'cash'])[0]);
        $this->assertSame('125.00', $report('inventory', ['supplier' => $supplier->id, 'product' => $product->id])[0][11]);
        [$supplierId, $name, $currency, $orders, $units, $value] = $report('purchases', ['supplier' => $supplier->id, 'product' => $product->id])[0];
        $this->assertSame([$supplier->id, $supplier->name, 'CAD', 1, 4.0, '50.00'], [(int) $supplierId, $name, $currency, (int) $orders, (float) $units, $value]);
        $this->assertSame([$invoice->label, $customer, '110.00', '10.00', '70.00'], array_slice($report('documents', ['document_type' => 'invoice'])[0], 2, 5));
        $this->assertSame([$invoice->label, BusinessTime::format($invoice->issued_at), '10.00'], array_slice($report('tax')[0], 3, 3));
    }

    public function test_weekly_review_groups_split_receipt_uses_local_dates_and_keeps_original_payments(): void
    {
        $week = BusinessTime::today()->subWeek()->startOfWeek()->toDateString();
        $order = $this->order();
        $other = $this->order($order->customer_id);
        $receipt = DB::table('customer_receipts')->insertGetId([
            'number' => 'RCPT-SPLIT', 'customer_id' => $order->customer_id, 'customer_snapshot' => '{}', 'total_cents' => 13000,
            'request_key' => (string) Str::uuid(), 'request_hash' => str_repeat('a', 64), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $line = DB::table('customer_receipt_lines')->insertGetId([
            'customer_receipt_id' => $receipt, 'customer_id' => $order->customer_id, 'client_key' => (string) Str::uuid(), 'method' => 'etransfer',
            'amount_cents' => 13000, 'payment_date' => $week, 'reference' => 'BANK-SPLIT', 'status' => 'confirmed', 'planned_allocations' => '[]',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ([[$order, 6000], [$other, 7000]] as [$allocated, $amount]) {
            $allocated->settlements()->create(['customer_receipt_line_id' => $line, 'received_on' => $week, 'amount_cents' => $amount,
                'entry_kind' => 'payment', 'method' => 'etransfer', 'reference' => 'BANK-SPLIT', 'note' => 'Test split receipt']);
        }
        $this->actingAs($this->accountant())->get(route('admin.payment-reconciliation.index', ['week' => $week]))
            ->assertOk()->assertSee('BANK-SPLIT')->assertSee('130.00')->assertSee('1 awaiting review');
        $url = route('admin.payment-reconciliation.record');
        $key = 'receipt-line:'.$line;
        $fingerprint = app(PaymentReconciliation::class)->source($week)->get($key)['fingerprint'];
        $data = ['week' => $week, 'movement' => $key, 'fingerprint' => $fingerprint, 'bank_reference' => 'STATEMENT-ABC', 'status' => 'matched'];
        $this->post(route('admin.payment-reconciliation.complete'), ['week' => $week])->assertSessionHasErrors('review');
        $this->post($url, $data + ['matched_cad' => '130.01'])->assertSessionHasErrors('review');
        $this->post($url, array_replace($data, ['status' => 'partial', 'matched_cad' => '120.00', 'notes' => 'Verify the remaining amount.']))->assertSessionHasNoErrors();
        $this->post($url, $data + ['matched_cad' => '130.00'])->assertSessionHasNoErrors();
        $this->post(route('admin.payment-reconciliation.complete'), ['week' => $week, 'notes' => 'Statement checked.'])->assertSessionHasNoErrors();
        $this->get(route('admin.payment-reconciliation.index', ['week' => $week]))->assertOk()->assertSee('Review completed')
            ->assertSee('Earlier reviews')->assertSee('Statement checked.');
        $this->post($url, $data + ['matched_cad' => '130.00'])->assertSessionHasErrors('review');
        $this->assertDatabaseCount('payment_reconciliation_reviews', 2);
        $this->assertDatabaseHas('customer_receipt_lines', ['id' => $line, 'amount_cents' => 13000]);
        $this->assertDatabaseCount('order_settlements', 2);
        $this->assertSame('unpaid', $order->fresh()->payment_status);
    }

    private function accountant(): User
    {
        return User::factory()->create(['is_active' => true, 'role_id' => Role::where('name', 'Accountant / Bookkeeper')->value('id')]);
    }

    private function order(?int $customer = null): Order
    {
        $customer ??= User::factory()->create(['account_type' => 'individual'])->customerRecord()->id;
        return Order::create(['customer_id' => $customer, 'number' => 'TEST-'.Str::random(6), 'checkout_token' => Str::uuid(),
            'first_name' => 'Test', 'last_name' => 'Buyer', 'email' => 'buyer@example.test', 'phone' => '123',
            'address' => '', 'city' => '', 'province' => '', 'postal_code' => '', 'country' => 'Canada', 'fulfillment' => 'pickup',
            'source' => 'website', 'status' => 'delivered', 'payment_method' => 'credit', 'payment_status' => 'unpaid',
            'subtotal_cents' => 10000, 'delivery_cents' => 0, 'tax_cents' => 1000, 'currency' => 'CAD']);
    }

    private function csv(array $rows): UploadedFile
    {
        $rows = array_map(fn ($row) => implode(',', array_pad($row, count(AccountingLedger::HEADERS), '')), $rows);
        return UploadedFile::fake()->createWithContent('journals.csv', implode(',', AccountingLedger::HEADERS)."\n".implode("\n", $rows));
    }
}
