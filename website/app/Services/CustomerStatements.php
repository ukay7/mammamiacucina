<?php

namespace App\Services;

use App\Models\CustomerInvoice;
use App\Support\BusinessTime;
use Illuminate\Support\Collection;

class CustomerStatements
{
    public function __construct(private ReceivableAging $aging, private DocumentTheme $theme) {}

    public function build(Collection $customers): array
    {
        $asOf = BusinessTime::now();
        $brand = $this->theme->brand();
        $doc = ['brand' => $brand, 'title' => 'Statement of Account', 'number' => null, 'date' => $asOf->format('Y-m-d H:i:s T')];
        $methods = $this->theme->remittance($brand);
        $statements = [];
        foreach ($customers as $customer) {
            $statements[$customer->id] = ['customer' => $customer, 'doc' => $doc, 'methods' => $methods, 'rows' => [], 'total' => 0];
        }

        $invoices = CustomerInvoice::whereHas('order', fn ($query) => $query->whereIntegerInRaw('customer_id', array_keys($statements)))
            ->with(['order.payment', 'order.settlements'])->oldest('issued_at')->oldest('id')->lazy(200);
        foreach ($invoices as $invoice) {
            $balance = $this->aging->invoiceBalance($invoice);
            if ($balance <= 0) {
                continue;
            }
            $id = $invoice->order->customer_id;
            if (! isset($statements[$id])) {
                continue;
            }
            $statements[$id]['rows'][] = [
                'invoice' => $invoice->label,
                'order' => $invoice->order->number,
                'issued' => BusinessTime::format($invoice->issued_at, 'd M Y'),
                'due' => $invoice->paymentDueDate(),
                'balance' => $balance,
            ];
            $statements[$id]['total'] += $balance;
        }

        return array_values($statements);
    }
}
