<?php

namespace App\Http\Controllers;

use App\Models\InvoicePayment;
use App\Services\HelcimGateway;
use App\Services\InvoicePaymentHistory;
use App\Services\InvoicePayments;
use App\Services\ReceivableAging;
use App\Support\BusinessTime;
use Carbon\CarbonImmutable;
use Dompdf\{Dompdf, Options};
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class InvoicePaymentController extends Controller
{
    public function invoices(Request $request, InvoicePayments $payments, ReceivableAging $aging)
    {
        $customer = $request->user()->customerRecord();
        $invoices = $payments->invoices($customer)->latest('issued_at')->latest('id')->paginate(20);
        $today = BusinessTime::today()->toDateString();
        $date = CarbonImmutable::parse($today, 'UTC');
        $rows = $invoices->getCollection()->mapWithKeys(function ($invoice) use ($payments, $aging, $date) {
            $issued = BusinessTime::format($invoice->issued_at, 'Y-m-d');
            $due = $invoice->paymentDueDate();
            return [$invoice->id => [
                'balance' => $aging->invoiceBalance($invoice), 'payable' => $payments->payableBalance($invoice), 'due' => $due,
                'outstanding_days' => max(0, (int) CarbonImmutable::parse($issued, 'UTC')->diffInDays($date)),
                'overdue_days' => $due ? max(0, (int) CarbonImmutable::parse($due, 'UTC')->diffInDays($date)) : null,
            ]];
        });
        $active = $payments->active($customer);
        $canPay = $payments->canPay($customer);
        $payable = [];
        $outstanding = 0;
        foreach ($payments->invoices($customer)->lazyById(150) as $invoice) {
            $outstanding += $aging->invoiceBalance($invoice);
            if ($canPay && ! $active && ($amount = $payments->payableBalance($invoice))) {
                $payable[] = ['id' => $invoice->id, 'label' => $invoice->label, 'order' => $invoice->order->number, 'amount' => $amount];
            }
        }
        $recentPayments = InvoicePayment::where('customer_id', $customer->id)->with('allocations')->latest('id')->limit(5)->get();

        return view('customer.invoices', compact('invoices', 'rows', 'active', 'canPay', 'payable', 'outstanding', 'recentPayments'));
    }

    public function start(Request $request, InvoicePayments $payments)
    {
        $data = $request->validate(['invoice_ids' => 'required|array|min:1|max:100', 'invoice_ids.*' => 'required|integer|min:1|distinct',
            'expected_total' => 'required|integer|min:1|max:999999999']);
        $payment = $payments->start($request->user()->customerRecord(), array_map('intval', $data['invoice_ids']), (int) $data['expected_total']);

        return redirect()->route('customer.invoice-payments.show', $payment->reference)
            ->with('open_helcim', $payment->status === 'pending' && $payment->expires_at->isFuture());
    }

    public function show(Request $request, InvoicePayment $invoicePayment, InvoicePayments $payments)
    {
        $this->owns($request, $invoicePayment);

        return $this->details($invoicePayment, false, $payments->canPay($request->user()->customerRecord()));
    }

    public function confirm(Request $request, InvoicePayment $invoicePayment, HelcimGateway $gateway, InvoicePayments $payments)
    {
        $this->owns($request, $invoicePayment);
        $data = $request->validate(['transaction_id' => ['required', 'string', 'regex:/^[0-9]{1,20}$/D']]);
        try {
            $transaction = $gateway->transaction($invoicePayment->mode, $data['transaction_id']);
            if (($transaction['invoiceNumber'] ?? '') !== $invoicePayment->provider_invoice) {
                return response()->json(['message' => 'This charge does not belong to the selected invoices.'], 422);
            }
            if (($transaction['status'] ?? '') !== 'APPROVED' || ($transaction['type'] ?? '') !== 'purchase') {
                return response()->json(['paid' => false, 'message' => 'Helcim did not confirm an approved card purchase for this attempt.']);
            }
            $payment = $payments->sync($invoicePayment, $transaction);
        } catch (\RuntimeException | \Illuminate\Http\Client\ConnectionException) {
            return response()->json(['message' => 'Confirmation is pending. Use Check payment status before trying again.'], 503);
        }

        return response()->json(['paid' => $payment->status === 'paid', 'redirect' => route('customer.invoice-payments.show', $payment->reference)]);
    }

    public function check(Request $request, InvoicePayment $invoicePayment, InvoicePayments $payments)
    {
        $this->owns($request, $invoicePayment);

        return $this->refresh($invoicePayment, $payments);
    }

    public function adminIndex(Request $request, InvoicePaymentHistory $history)
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(InvoicePaymentHistory::FILTERS + InvoicePayment::STATUSES))],
            'format' => 'nullable|in:print,pdf',
        ]);
        $filter = $filters['status'] ?? '';
        $format = $filters['format'] ?? null;
        $user = $request->user();
        $canViewOrderPayments = ! $user->isWarehouseOnly()
            && ($user->hasAdminPermission('orders.view') || $user->hasAdminPermission('orders.manage'));
        abort_if(isset(InvoicePaymentHistory::FILTERS[$filter]) && ! $canViewOrderPayments, 403);

        [$payments, $totals] = $history->report($filter, $canViewOrderPayments, $format !== null);
        $filterLabel = (InvoicePaymentHistory::FILTERS + InvoicePayment::STATUSES)[$filter] ?? 'All payments';
        $description = match ($filter) {
            'received' => 'Recorded payments, refunds, reversals and method corrections across all payment methods.',
            'cash' => 'Confirmed cash activity, including any refunds, reversals or method corrections.',
            'outstanding' => 'Current unpaid balances on issued invoices, including partially paid invoices.',
            default => $canViewOrderPayments
                ? 'Received amounts show the original payment or its allocation to each invoice. Card attempts show the amount requested.'
                : 'Card attempts show the amount requested.',
        };
        $data = compact('filter', 'payments', 'canViewOrderPayments', 'totals', 'filterLabel', 'description');
        if ($format === null) return view('admin.invoice-payments', $data);

        $isPdf = $format === 'pdf';
        $print = view('admin.invoice-payments-print', $data + ['isPdf' => $isPdf]);
        if (! $isPdf) return $print;

        $pdf = new Dompdf(new Options([
            'isRemoteEnabled' => false, 'isPhpEnabled' => false, 'defaultFont' => 'DejaVu Sans', 'defaultMediaType' => 'print',
        ]));
        $pdf->loadHtml($print->render());
        $pdf->setPaper('A4', 'landscape');
        $pdf->render();

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="invoice-payments-'.($filter ?: 'all').'.pdf"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function adminShow(InvoicePayment $invoicePayment)
    {
        return $this->details($invoicePayment, true, false);
    }

    public function adminCheck(InvoicePayment $invoicePayment, InvoicePayments $payments)
    {
        return $this->refresh($invoicePayment, $payments);
    }

    private function details(InvoicePayment $payment, bool $staff, bool $canPay)
    {
        $payment->load(['customer', 'allocations', 'receipt.events', 'events']);

        return view('customer.invoice-payment', compact('payment', 'staff', 'canPay'));
    }

    private function refresh(InvoicePayment $payment, InvoicePayments $payments)
    {
        try {
            $payments->sync($payment);
        } catch (\RuntimeException | \Illuminate\Http\Client\ConnectionException) {
            return back()->withErrors(['payment' => 'Helcim did not confirm the payment status. Check again later.']);
        }

        return back()->with('status', 'Payment status checked.');
    }

    private function owns(Request $request, InvoicePayment $payment): void
    {
        abort_unless((int) $payment->customer_id === $request->user()->customerRecord()->id, 404);
    }
}
