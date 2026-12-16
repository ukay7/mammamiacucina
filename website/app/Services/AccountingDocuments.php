<?php

namespace App\Services;

use App\Models\CustomerInvoice;
use App\Models\CustomerReceiptLine;
use App\Models\Order;
use App\Models\User;
use App\Support\BusinessTime;
use Illuminate\Support\Facades\DB;

class AccountingDocuments
{
    public const TYPES = [
        'invoice' => 'Invoice', 'initial-payment' => 'Original payment receipt', 'settlement' => 'Payment or adjustment',
        'account-receipt' => 'Account receipt', 'credit-note' => 'Credit note', 'refund' => 'Refund record', 'revision' => 'Order adjustment',
    ];

    public function __construct(private ReceivableAging $aging) {}

    /** Load payment controls only for invoices on the current interactive report page. */
    public function payableInvoices(array $headers, array $rows, User $user): array
    {
        if (! $user->hasAdminPermission('orders.manage')) return [];

        $ids = [];
        foreach ($rows as $values) {
            $row = array_combine($headers, $values);
            if ($row['Document type'] === self::TYPES['invoice'] && $row['Current balance CAD'] > 0) {
                $ids[] = $row['Order ID'];
            }
        }
        if (! $ids) return [];

        $reserved = CustomerReceiptLine::query()
            ->join('customer_receipts as r', 'r.id', '=', 'customer_receipt_lines.customer_receipt_id')
            ->whereIn('r.target_order_id', $ids)->where('customer_receipt_lines.status', 'awaiting_clearance')
            ->groupBy('r.target_order_id')->selectRaw('r.target_order_id, SUM(customer_receipt_lines.amount_cents) as cents')
            ->pluck('cents', 'target_order_id');
        $nodes = AdminNavigation::nodes();
        $payable = [];
        foreach (CustomerInvoice::with(['order.payment', 'order.settlements', 'order.customer'])->whereIn('order_id', $ids)->get() as $invoice) {
            $order = $invoice->order;
            $limit = $this->aging->invoiceBalance($invoice) - (int) $reserved->get($invoice->order_id, 0);
            if ($limit <= 0 || ($order->payment && (! $order->payment->paid_at || $order->payment->attention))) continue;

            $node = in_array($order->status, Order::PACKED_STATUSES, true) ? 'access.admin.orders.completed' : 'access.admin.orders.index';
            if (AdminNavigation::allowed($user, $nodes[$node])) {
                $payable[$invoice->label] = ['invoice' => $invoice, 'order' => $order, 'manualPaymentLimit' => $limit];
            }
        }
        return $payable;
    }

    public function report(array $f): array
    {
        $rows = [];
        $lookup = isset($f['document_number']) ? $this->lookupReferences($f['document_number']) : [];
        foreach (self::TYPES as $kind => $label) {
            if (isset($f['document_type']) && $f['document_type'] !== $kind) continue;
            if (isset($f['invoice_status']) && $kind !== 'invoice') continue;
            foreach ($this->query($kind, $f, $lookup) as $record) {
                $balance = $kind === 'invoice' ? $this->aging->invoiceBalance($record) : null;
                if ($kind === 'invoice' && isset($f['invoice_status']) && match ($f['invoice_status']) {
                    'outstanding' => $balance === 0, 'settled' => $balance > 0, default => false,
                }) continue;

                $snapshot = $kind === 'invoice' ? $record->snapshot : json_decode($record->snapshot ?? '{}', true);
                [$reference, $customer, $date, $amount, $tax] = $kind === 'invoice'
                    ? [$record->label, $record->order->customer_id, $record->issued_at, $record->total_cents, data_get($snapshot, 'order.tax_cents')]
                    : [$record->reference, $record->customer_id, $record->recorded_at,
                        $record->amount ?? ($snapshot['confirmed_cents'] ?? null), $record->tax ?? null];
                $isReportedOriginal = $kind !== 'initial-payment' || $amount > 0;
                if (! $isReportedOriginal) continue;
                $recordedAt = $date ? BusinessTime::local($date) : null;
                $row = [
                    BusinessTime::format($recordedAt), $label, $reference, $customer,
                    AccountingReports::money($amount), AccountingReports::money($tax), AccountingReports::money($balance),
                    $customer ? route('admin.accounting.document', [$customer, $kind, $record->id, 'download' => 1]) : '',
                    $kind === 'invoice' ? $record->order->customer_display_name : ($record->customer_name ?? ''),
                ];
                if ($lookup) {
                    $references = match ($kind) {
                        'invoice' => [$record->order->number],
                        'initial-payment' => ['PAY-'.$record->reference, $record->transaction_reference, $record->provider_reference],
                        'settlement' => ['RCPT-'.$record->id, $record->payment_reference],
                        'credit-note', 'revision' => [$record->order_number],
                        default => array_merge([$record->order_number ?? null, $record->event_reference ?? null],
                            ...array_map(fn ($line) => [$line['reference'] ?? null, $line['clearance_reference'] ?? null], $snapshot['lines'] ?? [])),
                    };
                    // A later cheque clearance can introduce a reference absent from earlier saved versions.
                    if (in_array($kind, ['account-receipt', 'refund'], true) && isset($snapshot['lines'])
                        && ! array_intersect($lookup, array_map(fn ($ref) => mb_strtolower((string) $ref), [$reference, ...$references]))) continue;
                    $row[] = implode(', ', array_unique(array_filter($references, fn ($ref) => filled($ref))));
                }
                $row[] = $kind === 'invoice' ? $record->order_id : ($record->order_id ?? '');
                $rows[] = [$recordedAt?->timestamp ?? PHP_INT_MIN, $row];
            }
        }
        usort($rows, fn ($a, $b) => $b[0] <=> $a[0]);
        $headers = ['Recorded (Toronto)', 'Document type', 'Reference', 'Customer #', 'Recorded CAD', 'Tax CAD', 'Current balance CAD', 'PDF', 'Customer'];
        if ($lookup) $headers[] = 'Related references';
        $headers[] = 'Order ID';
        return [$headers, array_column($rows, 1), 'Each row identifies a source document or saved version. Amounts across document types should not be added together.'];
    }

    /** A bare number can belong to several document types. Keep cheque references exactly as entered. */
    private function lookupReferences(string $input): array
    {
        $term = mb_strtolower(trim($input));
        $refs = [$term];
        if (ctype_digit($term)) {
            $digits = ltrim($term, '0') ?: '0';
            $refs[] = 'mmc-'.$digits;
            $refs[] = 'inv-'.$digits;
            $refs[] = 'rcpt-'.$digits;
            foreach (['cr' => 6, 'cn' => 5, 'rf' => 5, 'adj' => 5] as $prefix => $width) {
                $refs[] = $prefix.'-'.str_pad($digits, $width, '0', STR_PAD_LEFT);
            }
        }
        return $refs;
    }

    private function query(string $kind, array $f, array $lookup): iterable
    {
        $from = isset($f['from']) ? BusinessTime::start($f['from']) : null;
        $to = isset($f['to']) ? BusinessTime::end($f['to']) : null;
        if ($kind === 'invoice') {
            return CustomerInvoice::query()->when($from, fn ($q) => $q->where('issued_at', '>=', $from))
                ->when($to, fn ($q) => $q->where('issued_at', '<', $to))
                ->when($lookup, fn ($q) => $q->where(function ($match) use ($lookup) {
                    $match->whereHas('order', fn ($o) => $o->whereIn(DB::raw('LOWER(number)'), $lookup));
                    if (preg_match('/^(?:inv-)?([0-9]+)$/D', $lookup[0], $m)) $match->orWhere('number', $m[1]);
                }))
                ->whereHas('order', fn ($q) => $q->where('currency', 'CAD')
                    ->whereDoesntHave('payment', fn ($p) => $p->where('mode', 'sandbox'))
                    ->when($f['customer'] ?? null, fn ($q, $v) => $q->where('customer_id', $v))
                    ->when($f['method'] ?? null, fn ($q, $v) => $q->where('payment_method', $v))
                    ->when($f['payment_status'] ?? null, fn ($q, $v) => $q->where('payment_status', $v)))
                ->with(['order.payment', 'order.settlements', 'order.customer'])->lazyById(200);
        }
        if ($kind === 'account-receipt') {
            return DB::table('customer_receipt_events as d')->join('customer_receipts as r', 'r.id', '=', 'd.customer_receipt_id')
                ->join('customers as c', 'c.id', '=', 'r.customer_id')
                ->selectRaw("d.id, r.customer_id, r.number AS reference, d.reference AS event_reference, d.created_at AS recorded_at, d.snapshot, COALESCE(NULLIF(c.business_name, ''), c.name) AS customer_name")
                ->when($from, fn ($q) => $q->where('d.created_at', '>=', $from))
                ->when($to, fn ($q) => $q->where('d.created_at', '<', $to))
                ->when($lookup, fn ($q) => $q->where(function ($match) use ($lookup) {
                    $match->whereIn(DB::raw('LOWER(r.number)'), $lookup)->orWhereRaw('LOWER(d.reference) = ?', [$lookup[0]]);
                    $this->matchPaymentLine($match, 'customer_receipt_lines', 'customer_receipt_id', $lookup[0]);
                }))
                ->when($f['customer'] ?? null, fn ($q, $v) => $q->where('r.customer_id', $v))
                ->when($f['method'] ?? null, fn ($q, $v) => $q->whereExists(fn ($line) => $line->from('customer_receipt_lines')
                    ->whereColumn('customer_receipt_id', 'r.id')->where('method', $v)
                    ->where(fn ($q) => $q->whereNull('d.customer_receipt_line_id')->orWhereColumn('id', 'd.customer_receipt_line_id'))))
                ->when(isset($f['payment_status']), fn ($q) => $q->whereRaw('1 = 0'))
                ->lazyById(200, 'd.id', 'id');
        }
        [$table, $date, $select] = match ($kind) {
            'initial-payment' => ['orders', 'COALESCE(o.paid_at, p.paid_at)',
                "o.number AS reference, p.transaction_id AS transaction_reference, p.provider_order_id AS provider_reference,
                    CASE WHEN p.id IS NOT NULL THEN CASE WHEN p.paid_at IS NOT NULL THEN p.amount_cents ELSE 0 END
                    ELSE COALESCE(o.manual_collected_cents, CASE WHEN o.payment_status IN ('paid', 'refunded') THEN o.subtotal_cents + o.delivery_cents + o.tax_cents ELSE 0 END) END AS amount"],
            'settlement' => ['order_settlements', 'd.created_at', 'o.number AS reference, d.amount_cents AS amount, d.reference AS payment_reference'],
            'credit-note' => ['order_credits', 'd.created_at', 'd.number AS reference, d.amount_cents AS amount, d.tax_cents AS tax'],
            'refund' => ['customer_refund_events', 'd.created_at', 'r.number AS reference, d.snapshot'],
            'revision' => ['order_revisions', 'd.created_at', 'd.number AS reference, d.difference_cents AS amount, d.tax_difference_cents AS tax'],
        };
        $query = DB::table($table.' as d');
        if ($kind === 'refund') {
            $query->join('customer_refunds as r', 'r.id', '=', 'd.customer_refund_id')->join('orders as o', 'o.id', '=', 'r.order_id');
        } else {
            $query->join('orders as o', 'o.id', '=', $kind === 'initial-payment' ? 'd.id' : 'd.order_id');
        }
        $query->leftJoin('customers as c', 'c.id', '=', 'o.customer_id')
            ->leftJoin('payments as p', fn ($q) => $q->on('p.order_id', '=', 'o.id')->whereNull('p.superseded_at'))
            ->where(fn ($q) => $q->whereNull('p.id')->orWhere('p.mode', 'live'))
            ->whereNull('o.deleted_at')->where('o.currency', 'CAD')
            ->when($from, fn ($q) => $q->whereRaw("$date >= ?", [$from]))
            ->when($to, fn ($q) => $q->whereRaw("$date < ?", [$to]))
            ->when($lookup, fn ($q) => $q->where(function ($match) use ($kind, $lookup) {
                $term = $lookup[0];
                $match->whereIn(DB::raw('LOWER(o.number)'), $lookup);
                if ($kind === 'initial-payment') {
                    if (str_starts_with($term, 'pay-')) $match->orWhereRaw('LOWER(o.number) = ?', [substr($term, 4)]);
                    $match->orWhereRaw('LOWER(p.transaction_id) = ?', [$term])->orWhereRaw('LOWER(p.provider_order_id) = ?', [$term]);
                } elseif ($kind === 'settlement') {
                    if (preg_match('/^(?:rcpt-)?([0-9]+)$/D', $term, $m)) $match->orWhere('d.id', $m[1]);
                    $match->orWhereRaw('LOWER(d.reference) = ?', [$term]);
                } elseif ($kind === 'refund') {
                    $match->orWhereIn(DB::raw('LOWER(r.number)'), $lookup);
                    $this->matchPaymentLine($match, 'customer_refund_lines', 'customer_refund_id', $term);
                } else {
                    $match->orWhereIn(DB::raw('LOWER(d.number)'), $lookup);
                }
            }))
            ->when($f['customer'] ?? null, fn ($q, $v) => $q->where('o.customer_id', $v))
            ->when($f['payment_status'] ?? null, fn ($q, $v) => $q->where('o.payment_status', $v))
            ->when($f['method'] ?? null, fn ($q, $v) => $q->where($kind === 'settlement' ? 'd.method' : 'o.payment_method', $v));

        $query->addSelect('c.business_name', 'o.first_name', 'o.last_name', 'o.number as order_number', 'o.id as order_id');

        return $query->selectRaw("d.id, o.customer_id, $date AS recorded_at, $select")->lazyById(200, 'd.id', 'id')
            ->map(function ($row) {
                $row->customer_name = BusinessReports::customerName($row);

                return $row;
            });
    }

    private function matchPaymentLine($match, string $table, string $parentKey, string $term): void
    {
        $match->orWhereExists(fn ($lines) => $lines->from($table.' as l')
            ->whereColumn('l.'.$parentKey, 'r.id')
            ->where(fn ($ref) => $ref->whereRaw('LOWER(l.reference) = ?', [$term])->orWhereRaw('LOWER(l.clearance_reference) = ?', [$term])));
    }
}
