<?php

namespace App\Services;

use App\Models\{CustomerInvoice, InvoicePaymentAllocation};
use App\Support\BusinessTime;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class InvoicePaymentHistory
{
    public const FILTERS = [
        'received' => 'Payment Received',
        'outstanding' => 'Outstanding Payments',
        'cash' => 'Cash Received',
    ];

    public function __construct(private BusinessReports $reports, private ReceivableAging $aging) {}

    public function report(string $status, bool $includeRecorded, bool $full): array
    {
        if ($status === 'outstanding') {
            $rows = $this->outstanding();
            $total = ['Total outstanding' => $rows->sum('amount_cents')];
            if ($full) return [$rows, $total];

            $page = LengthAwarePaginator::resolveCurrentPage();
            $paginator = new LengthAwarePaginator($rows->forPage($page, 25)->values(), $rows->count(), 25, $page, [
                'path' => LengthAwarePaginator::resolveCurrentPath(),
            ]);

            return [$paginator->withQueryString(), $total];
        }

        $received = in_array($status, ['received', 'cash'], true);
        $source = $received ? $this->recordedPayments($status) : $this->checkoutAttempts($status, $includeRecorded);
        $query = DB::query()->fromSub($source, 'history');

        $total = $received
            ? [($status === 'cash' ? 'Net cash received' : 'Net payments received') => (int) (clone $query)->sum('amount_cents')]
            : [];
        // Date-only receipts are recorded on the Toronto calendar and display without a time.
        $query->orderByRaw("CASE WHEN LENGTH(occurred_at) = 10 THEN REPLACE('yyyy-mm-dd 12:00:00', 'yyyy-mm-dd', occurred_at) ELSE occurred_at END DESC")
            ->orderBy('source_type')->orderByDesc('source_id')->orderByDesc('order_id');

        if ($full) return [$this->attachInvoices($query->get()), $total];

        $payments = $query->paginate(25)->withQueryString();
        $payments->setCollection($this->attachInvoices($payments->getCollection()));

        return [$payments, $total];
    }

    private function checkoutAttempts(string $status, bool $includeRecorded): Builder
    {
        $query = DB::table('invoice_payments as p')->join('customers as c', 'c.id', '=', 'p.customer_id')
            ->leftJoin('customer_receipts as r', 'r.id', '=', 'p.customer_receipt_id')
            ->when($status !== '', fn ($query) => $query->where('p.status', $status))
            ->selectRaw("p.id AS source_id, 'portal' AS source_type, p.customer_id, c.business_name, c.name AS first_name, '' AS last_name,
                NULL AS order_id, NULL AS order_number, NULL AS invoice_number, r.number AS receipt_number,
                CAST(COALESCE(p.paid_at, p.created_at) AS CHAR) AS occurred_at, p.amount_cents, 'card' AS method, 'helcim' AS provider,
                p.transaction_id AS transaction_reference, p.status, p.reference AS checkout_reference, p.attention, p.mode,
                'attempt' AS entry_kind, NULL AS entry_label, NULL AS due_on");

        if ($includeRecorded && ($status === '' || $status === 'paid')) {
            $query->unionAll($this->recordedPayments());
        }

        return $query;
    }

    private function attachInvoices(Collection $payments): Collection
    {
        $attemptIds = $payments->where('source_type', 'portal')->pluck('source_id');
        $allocations = $attemptIds->isEmpty() ? collect() : InvoicePaymentAllocation::whereIntegerInRaw('invoice_payment_id', $attemptIds)
            ->orderBy('order_id')->get(['invoice_payment_id', 'invoice'])->groupBy('invoice_payment_id');

        return $payments->map(function (object $payment) use ($allocations) {
            $payment->invoices = $payment->source_type === 'portal'
                ? ($allocations->get($payment->source_id)?->pluck('invoice')->all() ?? [])
                : ($payment->invoice_number === null ? [] : ['INV-'.$payment->invoice_number]);

            return $payment;
        });
    }

    private function recordedPayments(?string $filter = null): Builder
    {
        $query = $this->reports->cash($filter === 'cash' ? ['method' => 'cash'] : [], false)
            ->leftJoin('customer_invoices as i', 'i.order_id', '=', 'o.id')
            ->leftJoin('customer_receipt_lines as l', fn ($join) => $join->on('l.id', '=', 'm.source_id')
                ->where('m.source_type', 'receipt-line'))
            ->leftJoin('customer_receipts as r', 'r.id', '=', 'l.customer_receipt_id')
            ->leftJoin('invoice_payments as p', fn ($join) => $join->on('p.customer_receipt_id', '=', 'r.id')->where('p.status', 'paid'))
            ->selectRaw("m.source_id, m.source_type, o.customer_id, o.business_name, o.first_name, o.last_name,
                o.id AS order_id, o.number AS order_number, i.number AS invoice_number, r.number AS receipt_number,
                CAST(m.occurred_at AS CHAR) AS occurred_at, m.amount_cents, m.method, m.provider,
                m.reference AS transaction_reference, 'paid' AS status, p.reference AS checkout_reference, p.attention, 'live' AS mode,
                m.entry_kind, m.entry_type AS entry_label, NULL AS due_on");

        if ($filter === null) {
            // The attempt row already represents the charge in All Payments and the legacy Paid view.
            $query->where('m.entry_kind', 'payment')->where('m.amount_cents', '>', 0)->whereNull('p.id');
        } elseif ($filter === 'received') {
            $query->unionAll($this->unitemizedGatewayRefunds());
        }

        return $query;
    }

    private function unitemizedGatewayRefunds(): Builder
    {
        // Some older gateway flows record only the verified refund total.
        $itemized = DB::table('payment_refunds')->whereIn('status', ['completed', 'succeeded'])
            ->select('payment_id')->selectRaw('SUM(amount_cents) AS amount')->groupBy('payment_id');

        return DB::table('payments as p')->joinSub($this->reports->orders(), 'o', 'o.id', '=', 'p.order_id')
            ->leftJoinSub($itemized, 'refunds', 'refunds.payment_id', '=', 'p.id')
            ->leftJoin('customer_invoices as i', 'i.order_id', '=', 'o.id')
            ->where('p.mode', 'live')->whereNotNull('p.paid_at')->whereRaw('p.refunded_cents > COALESCE(refunds.amount, 0)')
            ->selectRaw("p.id AS source_id, 'gateway-refund-balance' AS source_type, o.customer_id, o.business_name, o.first_name, o.last_name,
                o.id AS order_id, o.number AS order_number, i.number AS invoice_number, NULL AS receipt_number,
                NULL AS occurred_at, CAST(COALESCE(refunds.amount, 0) AS SIGNED) - CAST(p.refunded_cents AS SIGNED) AS amount_cents,
                CASE WHEN p.provider = 'paypal' THEN 'paypal' ELSE 'card' END AS method, p.provider,
                NULL AS transaction_reference, 'paid' AS status, NULL AS checkout_reference, NULL AS attention, 'live' AS mode,
                'refund' AS entry_kind, 'Gateway refund (date unavailable)' AS entry_label, NULL AS due_on");
    }

    private function outstanding(): Collection
    {
        return CustomerInvoice::with(['order.customer', 'order.payment', 'order.settlements'])
            ->lazyByIdDesc(200)
            ->map(function (CustomerInvoice $invoice) {
                $balance = $this->aging->invoiceBalance($invoice);
                if ($balance <= 0) return null;

                $order = $invoice->order;
                $customer = $order->customer;

                return (object) [
                    'customer_id' => $customer?->id, 'business_name' => $customer?->business_name,
                    'first_name' => $customer?->name ?: $order->first_name, 'last_name' => $customer?->name ? '' : $order->last_name,
                    'order_id' => $order->id, 'order_number' => $order->number, 'invoices' => [$invoice->label],
                    'occurred_at' => BusinessTime::format($invoice->issued_at, 'Y-m-d'), 'due_on' => $invoice->paymentDueDate(),
                    'amount_cents' => $balance, 'checkout_reference' => null,
                ];
            })->filter()->collect();
    }
}
