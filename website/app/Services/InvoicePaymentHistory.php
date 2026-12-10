<?php

namespace App\Services;

use App\Models\InvoicePaymentAllocation;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class InvoicePaymentHistory
{
    public function __construct(private BusinessReports $reports) {}

    public function paginate(string $status, bool $includeRecorded): LengthAwarePaginator
    {
        $query = DB::table('invoice_payments as p')->join('customers as c', 'c.id', '=', 'p.customer_id')
            ->leftJoin('customer_receipts as r', 'r.id', '=', 'p.customer_receipt_id')
            ->when($status !== '', fn ($query) => $query->where('p.status', $status))
            ->selectRaw("p.id AS source_id, 'portal' AS source_type, p.customer_id, c.business_name, c.name AS first_name, '' AS last_name,
                NULL AS order_id, NULL AS order_number, NULL AS invoice_number, r.number AS receipt_number,
                CAST(COALESCE(p.paid_at, p.created_at) AS CHAR) AS occurred_at, p.amount_cents, 'card' AS method, 'helcim' AS provider,
                p.transaction_id AS transaction_reference, p.status, p.reference AS checkout_reference, p.attention, p.mode");

        if ($includeRecorded && ($status === '' || $status === 'paid')) {
            $query->unionAll($this->recordedPayments());
        }

        // A date-only receipt belongs to that Toronto day. Sort it within the day without assigning a displayed time.
        $payments = DB::query()->fromSub($query, 'history')
            ->orderByRaw("CASE WHEN LENGTH(occurred_at) = 10 THEN REPLACE('yyyy-mm-dd 12:00:00', 'yyyy-mm-dd', occurred_at) ELSE occurred_at END DESC")
            ->orderBy('source_type')->orderByDesc('source_id')->orderByDesc('order_id')
            ->paginate(25)->withQueryString();

        $attemptIds = $payments->getCollection()->where('source_type', 'portal')->pluck('source_id');
        $allocations = InvoicePaymentAllocation::whereIntegerInRaw('invoice_payment_id', $attemptIds)
            ->orderBy('order_id')->get(['invoice_payment_id', 'invoice'])->groupBy('invoice_payment_id');

        return $payments->through(function (object $payment) use ($allocations) {
            $payment->invoices = $payment->source_type === 'portal'
                ? ($allocations->get($payment->source_id)?->pluck('invoice')->all() ?? [])
                : ($payment->invoice_number === null ? [] : ['INV-'.$payment->invoice_number]);

            return $payment;
        });
    }

    private function recordedPayments(): Builder
    {
        return $this->reports->cash([], false)
            ->where('m.entry_kind', 'payment')->where('m.amount_cents', '>', 0)
            ->leftJoin('customer_invoices as i', 'i.order_id', '=', 'o.id')
            ->leftJoin('customer_receipt_lines as l', fn ($join) => $join->on('l.id', '=', 'm.source_id')
                ->where('m.source_type', 'receipt-line'))
            ->leftJoin('customer_receipts as r', 'r.id', '=', 'l.customer_receipt_id')
            // A confirmed portal charge already represents all of its invoice allocations above.
            ->whereNotExists(fn ($query) => $query->from('invoice_payments as p')->whereColumn('p.customer_receipt_id', 'r.id')
                ->where('p.status', 'paid'))
            ->selectRaw("m.source_id, m.source_type, o.customer_id, o.business_name, o.first_name, o.last_name,
                o.id AS order_id, o.number AS order_number, i.number AS invoice_number, r.number AS receipt_number,
                CAST(m.occurred_at AS CHAR) AS occurred_at, m.amount_cents, m.method, m.provider,
                m.reference AS transaction_reference, 'paid' AS status, NULL AS checkout_reference, NULL AS attention, 'live' AS mode");
    }
}
