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
        $catalogue = $this->actingAs($accountant)->get(route('admin.accounting.index'))->assertOk()
            ->assertDontSee(route('admin.payment-reconciliation.index'))->assertDontSee('Post balanced journals');
        foreach (AccountingReports::REPORTS as $kind => $label) {
            $catalogue->assertSee($label)->assertSee(route('admin.accounting.report', $kind));
            $this->get(route('admin.accounting.report', $kind))->assertOk();
            $this->get(route('admin.accounting.report', [$kind, 'format' => 'csv']))->assertDownload($kind.'.csv');
            $this->get(route('admin.accounting.report', [$kind, 'format' => 'print']))->assertOk()->assertSee('Print / Save PDF');
        }
        $this->get(route('admin.accounting.report', 'documents'))->assertSee($invoice->label)->assertSee('Download PDF')
            ->assertDontSee('Pay invoice')->assertDontSee(route('admin.orders.settlement', $order));
        $this->get(route('admin.accounting.document', [$order->customer_id, 'invoice', $invoice->id, 'download' => 1]))->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->get(route('admin.accounting.document', [$order->customer_id, 'account-proof', $invoice->id]))->assertNotFound();
        $this->get(route('admin.orders.show', $order))->assertForbidden();
        $this->patch(route('admin.orders.update', $order))->assertForbidden();
        $this->put(route('admin.customers.update', $order->customer_id))->assertForbidden();
        $this->get(route('admin.accounting.template'))->assertForbidden();
        $this->post(route('admin.accounting.import'))->assertForbidden();
    }

    public function test_customer_suggestions_and_report_rows_open_the_correct_profile_order_and_document(): void
    {
        $order = $this->order();
        $order->customer->update(['account_type' => 'business', 'business_name' => 'Lookup Boutique']);
        $order->items()->create(['name' => 'Test item', 'quantity' => 1, 'unit_cents' => 10000, 'line_cents' => 10000]);
        $invoice = app(CustomerInvoicing::class)->issue($order);
        $super = User::factory()->create(['role_id' => Role::where('is_super', true)->value('id'), 'is_active' => true]);
        $this->actingAs($super);
        $profile = route('admin.customers.show', $order->customer_id);
        foreach (['Lookup Boutique', '#'.$order->customer_id] as $term) {
            $this->getJson(route('admin.customers.suggestions', ['q' => $term]))->assertOk()->assertJsonPath('0.href', $profile);
        }
        $this->get(route('admin.accounting.report', 'receivables'))->assertOk()->assertSee($profile);
        $this->get(route('admin.accounting.report', ['documents', 'document_number' => $invoice->label]))
            ->assertOk()->assertSee($profile)->assertSee(route('admin.orders.show', $order))->assertSee('View document');
        $this->actingAs($this->accountant())->getJson(route('admin.customers.suggestions', ['q' => 'Lookup']))->assertForbidden();
    }

    public function test_report_collects_against_the_selected_invoice_and_excludes_credit_and_settled_invoices(): void
    {
        $order = $this->order();
        $other = $this->order();
        foreach ([$order, $other] as $sale) {
            $sale->items()->create(['name' => 'Test item', 'quantity' => 1, 'unit_cents' => 10000, 'line_cents' => 10000]);
        }
        $invoice = app(CustomerInvoicing::class)->issue($order);
        $otherInvoice = app(CustomerInvoicing::class)->issue($other);
        $super = User::factory()->create(['role_id' => Role::where('is_super', true)->value('id'), 'is_active' => true]);
        $url = route('admin.accounting.report', ['documents', 'document_number' => $invoice->label]);
        $post = route('admin.orders.settlement', $order);
        $this->actingAs($super);
        $this->get(route('admin.accounting.report', 'documents'))->assertOk()
            ->assertSee($post)->assertSee(route('admin.orders.settlement', $other));
        $this->get($url.'&format=print')->assertOk()->assertDontSee('Pay invoice')->assertDontSee($post);
        $page = $this->get($url)->assertOk()->assertSee('Pay invoice '.$invoice->label)
            ->assertSee('aria-controls="pay-invoice-'.$invoice->id.'"', false)
            ->assertSee('value="110.00"', false)->assertSee($post)->assertDontSee(route('admin.orders.settlement', $other));
        $dialog = Str::between($page->getContent(), '<dialog class="invoice-payment"', '</dialog>');
        preg_match_all('/<option value="([^"]+)"/', $dialog, $matches);
        $this->assertEqualsCanonicalizing(['cash', 'card', 'paypal', 'etransfer', 'cheque'], $matches[1]);
        $data = ['invoice_id' => $invoice->id, 'revision' => $order->revision ?? 0, 'direction' => 'collect',
            'amount' => '40.00', 'note' => 'Verified at counter', 'received' => 1, 'method' => 'cash'];
        $this->from($url)->post($post, ['method' => 'credit', 'reference' => 'test'] + $data)->assertSessionHasErrors('method');
        $this->post($post, ['invoice_id' => $otherInvoice->id] + $data)->assertSessionHasErrors('invoice_id');
        $this->post($post, ['received' => 0] + $data)->assertSessionHasErrors('received');
        $this->assertSame(0, $order->settlements()->count());
        $this->post($post, $data)->assertRedirect($url)->assertSessionHasNoErrors();
        $this->assertSame(7000, $order->refresh()->balance_cents);
        $this->get($url)->assertOk()->assertSee('value="70.00"', false);
        $this->post($post, $data)->assertSessionHasErrors('order');
        $this->post($post, ['revision' => $order->revision, 'amount' => '70.00', 'method' => 'card', 'reference' => 'T-123'] + $data)
            ->assertSessionHasNoErrors();
        $this->assertSame(0, $order->refresh()->balance_cents);
        $this->assertSame(11000, $other->refresh()->balance_cents);
        $this->get($url)->assertOk()->assertSee('>No balance due</span>', false)->assertDontSee('Pay invoice')->assertDontSee($post);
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
        $this->assertContains(['Total', 'Net profit / loss', '120.00'], $this->reportWithExports('profit-loss', $dates));
        $this->assertContains(['Total', 'Assets', '1215.00'], $this->reportWithExports('balance-sheet', $dates));
        $this->assertContains(['Closing cash', '1235.00'], $this->reportWithExports('cash-flow', $dates));
        $payables = $this->reportWithExports('payables', [...$dates, 'supplier' => $supplier->id]);
        $this->assertSame(['Test Supplier', 'BILL-17', '2026-01-15', '0.00', '0.00', '70.00', '0.00', '0.00', '70.00'], $payables[0]);
        $tax = $this->reportWithExports('tax', $dates);
        $this->assertContains(['GST/HST collected', 'GST/HST', null, null, '2026-01-05', '25.00', ''], $tax);
        $this->assertContains(['Approved input tax credits', 'Recoverable tax', 'Test Supplier', 'BILL-17', '2026-01-06', '10.00', ''], $tax);
        $this->assertSame([['Rent', 'Test Supplier', '100.00']], $this->reportWithExports('expenses', $dates));
        $this->assertSame([['Inventory used', null, '30.00']], $this->reportWithExports('cogs', $dates));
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
        $order->updateQuietly(['delivery_cents' => 3000, 'delivery_tax_cents' => 390, 'delivery_tax_basis_points' => 1300, 'tax_cents' => 1390]);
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
        $report = fn (string $kind, array $filters = []) => $this->reportWithExports($kind, [...$dates, ...$filters]);
        $customer = $order->customer_id;
        $this->assertSame('103.90', $report('receivables', ['customer' => $customer])[1][7]);
        $sales = $report('sales', ['customer' => $customer, 'product' => $product->id, 'category' => $category->id, 'invoice_status' => 'outstanding']);
        $this->assertSame(['REPORT-1', 'Fixture carton', '2', '100.00'], array_map('strval', array_slice($sales[0], 2)));
        $this->assertSame(['cash', 'manual', 'Payment received', 1, '40.00'], $report('payments', ['transaction' => 'payment', 'method' => 'cash'])[0]);
        $this->assertSame('125.00', $report('inventory', ['supplier' => $supplier->id, 'product' => $product->id])[0][11]);
        [$supplierId, $name, $currency, $orders, $units, $value] = $report('purchases', ['supplier' => $supplier->id, 'product' => $product->id])[0];
        $this->assertSame([$supplier->id, $supplier->name, 'CAD', 1, 4.0, '50.00'], [(int) $supplierId, $name, $currency, (int) $orders, (float) $units, $value]);
        $this->assertSame([$invoice->label, $customer, '143.90', '13.90', '103.90'], array_slice($report('documents', ['document_type' => 'invoice'])[0], 2, 5));
        $this->assertSame([$invoice->label, BusinessTime::format($invoice->issued_at), '13.90'], array_slice($report('tax')[0], 3, 3));
    }

    public function test_default_report_dates_include_recent_activity_from_the_previous_month(): void
    {
        $this->travelTo(BusinessTime::start('2026-12-05'));
        $order = $this->order();
        $order->updateQuietly(['ordered_at' => '2026-11-28 17:00:00']);
        $order->items()->create(['name' => 'Prior-month item', 'quantity' => 1, 'unit_cents' => 10000, 'line_cents' => 10000]);
        $this->actingAs($this->accountant());
        $base = route('admin.accounting.report', 'sales');

        $page = $this->get($base)->assertOk()->assertSee('Prior-month item')->assertSee('Reset filters');
        $this->assertSame('2026-11-06', $page->viewData('filters')['from']);
        $this->assertSame('2026-12-05', $page->viewData('filters')['to']);
        $this->get($base.'?from=2026-12-01&to=2026-12-05')->assertOk()->assertDontSee('Prior-month item');
        $prior = $this->get($base.'?to=2026-11-30')->assertOk()->assertSee('Prior-month item');
        $this->assertSame('2026-11-01', $prior->viewData('filters')['from']);
        $this->assertSame('Prior-month item', $this->reportWithExports('sales')[0][3]);
    }

    public function test_original_payment_document_rows_require_confirmed_collections_and_sort_by_instant(): void
    {
        $manual = $this->order();
        $manual->updateQuietly(['paid_at' => '2026-11-01 05:59:03', 'payment_status' => 'paid', 'manual_collected_cents' => 10000]);
        $verified = $this->order();
        $attempted = $this->order();
        $attempted->updateQuietly(['paid_at' => '2026-11-01 06:30:00']);
        $unpaid = $this->order();
        $unpaid->updateQuietly(['paid_at' => '2026-11-01 06:30:00']);
        foreach ([[$verified, '2026-11-01 06:01:00'], [$attempted, null]] as [$order, $paidAt]) {
            Payment::create(['order_id' => $order->id, 'reference' => (string) Str::uuid(), 'provider' => 'helcim',
                'mode' => 'live', 'status' => $paidAt ? 'paid' : 'created', 'amount_cents' => 11000, 'refunded_cents' => 0,
                'currency' => 'CAD', 'expires_at' => '2026-11-01 07:00:00', 'paid_at' => $paidAt]);
        }

        $this->actingAs($this->accountant());
        $rows = $this->reportWithExports('documents', ['from' => '2026-11-01', 'to' => '2026-11-01', 'document_type' => 'initial-payment']);
        $this->assertSame([$verified->number, $manual->number], array_column($rows, 2));
        $this->assertSame(['01 Nov 2026 01:01 EST', '01 Nov 2026 01:59 EDT'], array_column($rows, 0));
        $this->assertSame(['110.00', '100.00'], array_column($rows, 4));
        $pdf = $this->get($rows[0][7])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
    }

    public function test_document_number_lookup_finds_old_and_colliding_numbers_and_respects_other_filters(): void
    {
        $this->travelTo(BusinessTime::start('2025-02-03'));
        $admin = $this->accountant();
        $order = $this->order();
        $order->updateQuietly(['number' => 'mmc-3014', 'paid_at' => now(), 'manual_collected_cents' => 1000]);
        $other = $this->order();
        $other->invoice()->create(['number' => 3014, 'total_cents' => 11000, 'snapshot' => [], 'issued_at' => now()]);
        $entry = $order->settlements()->create(['entry_kind' => 'payment', 'amount_cents' => 1200, 'method' => 'cheque',
            'reference' => '008532', 'note' => 'Cheque payment']);
        $receipt = DB::table('customer_receipts')->insertGetId(['number' => 'CR-003014', 'customer_id' => $other->customer_id,
            'customer_snapshot' => '{}', 'total_cents' => 5000, 'request_key' => (string) Str::uuid(), 'request_hash' => str_repeat('c', 64)]);
        DB::table('customer_receipt_lines')->insert(['customer_receipt_id' => $receipt, 'customer_id' => $other->customer_id,
            'client_key' => (string) Str::uuid(), 'method' => 'cheque', 'amount_cents' => 5000, 'payment_date' => '2025-02-03',
            'reference' => '008532', 'clearance_reference' => 'Bank_14%', 'status' => 'cleared', 'planned_allocations' => '[]']);
        $receiptEvent = ['customer_receipt_id' => $receipt, 'actor_name' => 'Reviewer', 'reason' => 'Cheque', 'created_at' => now()];
        DB::table('customer_receipt_events')->insert($receiptEvent + ['action' => 'record', 'snapshot' => json_encode(['lines' => [['reference' => '008532']]])]);
        DB::table('customer_receipt_events')->insert($receiptEvent + ['action' => 'clear', 'snapshot' => json_encode(['lines' => [['reference' => '008532', 'clearance_reference' => 'Bank_14%']]])]);
        $this->travelTo(BusinessTime::start('2026-12-11'));
        $this->actingAs($admin);
        $search = fn ($number, $filters = []) => $this->reportWithExports('documents', ['document_number' => $number] + $filters);
        $all = $search('3014');
        $this->assertEqualsCanonicalizing(['Invoice', 'Original payment receipt', 'Payment or adjustment', 'Account receipt', 'Account receipt'], array_column($all, 1));
        $this->assertSame('INV-3014', $search('inv-3014')[0][2]);
        $this->assertSame('PAY-mmc-3014', $search('PAY-MMC-3014')[0][9]);
        $this->assertSame('RCPT-'.$entry->id.', 008532', $search('rcpt-'.$entry->id)[0][9]);
        $this->assertCount(2, $search('CR-003014'));
        $this->assertCount(3, $search('008532'));
        $this->assertCount(1, $search('BANK_14%'));
        $this->assertSame([], $search('BANK%'));
        $this->assertSame([], $search('8532'));
        $this->assertSame([], $search('3014', ['from' => '2026-01-01']));
        $this->assertCount(1, $search('3014', ['to' => '2025-02-03', 'document_type' => 'invoice', 'customer' => $other->customer_id]));
        $this->assertSame([], $search('inv-3014', ['customer' => $order->customer_id]));
        $order->updateQuietly(['paid_at' => null]);
        $this->assertNull($search('PAY-MMC-3014')[0][0]);
        $this->assertSame([], $search('PAY-MMC-3014', ['from' => '2025-02-01']));
    }

    public function test_credit_refund_cheque_and_adjustment_numbers_find_their_saved_documents(): void
    {
        $order = $this->order();
        $accountant = $this->accountant();
        $refund = $order->refunds()->create(['number' => 'RF-03012', 'customer_id' => $order->customer_id, 'request_key' => (string) Str::uuid(),
            'request_hash' => str_repeat('a', 64), 'preview_hash' => str_repeat('b', 64), 'total_cents' => 1200, 'tax_cents' => 0,
            'reason' => 'Returned items', 'snapshot' => []]);
        $line = $refund->lines()->create(['client_key' => (string) Str::uuid(), 'method' => 'cheque', 'amount_cents' => 1200, 'tax_cents' => 0,
            'refund_date' => '2025-01-01', 'reference' => 'RET-0015', 'status' => 'cleared']);
        $line->credit()->create(['number' => 'CN-03012', 'order_id' => $order->id, 'customer_id' => $order->customer_id,
            'amount_cents' => 1200, 'tax_cents' => 0, 'snapshot' => []]);
        $refund->events()->create(['action' => 'clear', 'description' => 'Cleared', 'created_at' => now(),
            'snapshot' => ['confirmed_cents' => 1200, 'lines' => [['reference' => 'RET-0015']]]]);
        $order->revisions()->create(['created_by' => $accountant->id, 'customer_id' => $order->customer_id, 'revision' => 1,
            'number' => 'ADJ-03012', 'reason' => 'Correction', 'difference_cents' => -100, 'tax_difference_cents' => 0,
            'before' => [], 'after' => [], 'stock_returns' => [], 'brand' => []]);
        $this->actingAs($accountant);
        $rows = $this->reportWithExports('documents', ['document_number' => '3012']);
        $this->assertEqualsCanonicalizing(['CN-03012', 'RF-03012', 'ADJ-03012'], array_column($rows, 2));
        $this->assertSame('RF-03012', $this->reportWithExports('documents', ['document_number' => 'ret-0015'])[0][2]);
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

    private function reportWithExports(string $kind, array $filters = []): array
    {
        $url = fn (array $extra = []) => route('admin.accounting.report', [$kind, ...$filters, ...$extra]);
        $page = $this->get($url())->assertOk();
        $rows = $page->viewData('paginator')->items();
        $headers = $page->viewData('headers');
        $print = $this->get($url(['format' => 'print']))->assertOk()->assertSee($headers[0]);
        $this->assertSame($rows, $print->viewData('rows'));

        $csv = $this->get($url(['format' => 'csv']))->assertDownload($kind.'.csv')->streamedContent();
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, $csv);
        rewind($stream);
        $expected = [$headers, ...array_map(fn ($row) => array_map('strval', $row), $rows)];
        foreach ($expected as $row) {
            $this->assertSame($row, array_map('strval', fgetcsv($stream, escape: '')));
        }
        $this->assertFalse(fgetcsv($stream, escape: ''));
        fclose($stream);

        return $rows;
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
