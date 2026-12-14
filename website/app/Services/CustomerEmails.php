<?php

namespace App\Services;

use App\Models\EmailHistory;
use App\Models\Customer;
use App\Models\EmailTemplate;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

class CustomerEmails
{
    public function sendAccountInvitation(User $user): void
    {
        app(OutgoingEmail::class)->template('customer_account_invitation', $user->email, [
            'account_url' => route('customer.login'),
            'password_url' => route('customer.password.forgot'),
        ], $user);
    }

    public function queue(string $key, string $type, string $recipient, array $values, ?array $document = null, ?Customer $customer = null): void
    {
        $orderId = null;
        if (preg_match('/^order-(?:created|status|paid|office):(\d+)(?::|$)/', $key, $match)) {
            $orderId = $match[1];
        } elseif (preg_match('/^(settlement|invoice-email):(\d+)$/', $key, $match)) {
            $orderId = \Illuminate\Support\Facades\DB::table($match[1] === 'settlement' ? 'order_settlements' : 'customer_invoices')->where('id', $match[2])->value('order_id');
        }
        if ($orderId) {
            $order = Order::find($orderId);
            if (! $order) return;
            $customer ??= $order->customer;
        }
        if (! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            return;
        }
        $message = EmailTemplate::renderMessage($type, $values + ['site_name' => 'Mamma Mia Cucina']);
        if ($type === 'order_status' && isset($document['doc']['number'])) {
            $message['body'] .= "\n\nAttached invoice: ".$document['doc']['number'];
        }
        if ($type === 'new_order_notification' && isset($values['office_details'])) {
            $message['body'] .= "\n\nOrder details\n".$values['office_details'];
        }
        $alternate = app(CustomerEmailRecipients::class)->alternate($type, $recipient, $customer);
        // Unique event key is the final concurrency guard; payload is encrypted at rest.
        $html = $type === 'business_registration_notification'
            ? view('emails.business-registration', ['body'=>$message['body'], 'reviewUrl'=>$values['admin_customer_url'], 'settings'=>\App\Models\GeneralSetting::find(1)])->render()
            : null;
        EmailHistory::firstOrCreate(['event_key' => $key], [
            'order_id' => $orderId, 'recipient' => $recipient, 'alternate_recipient' => $alternate, 'type' => $type, 'subject' => $message['subject'], 'status' => 'queued',
            'available_at' => now(), 'payload' => ['body' => $message['body'], 'document' => $document, 'idempotency_key' => 'mmc-'.Str::uuid()] + ($html === null ? [] : ['html'=>$html]),
        ]);
    }

    public function businessRegistration(User $user): void
    {
        if (!$user->isCustomer() || $user->account_type !== 'business' || $user->business_approved_at) return;
        $customer = $user->customerRecord()->fresh();
        $this->queue('business-registration:'.$user->id, 'business_registration_notification', config('mail.business_notification_address'), [
            'name'=>$user->name, 'customer_number'=>$customer->id, 'business_name'=>$customer->business_name,
            'email'=>$user->email, 'phone'=>$user->phone, 'business_email'=>$customer->business_email,
            'business_phone'=>$customer->business_phone, 'business_bin'=>$customer->business_bin,
            'address'=>implode(', ', array_filter($customer->only(['address','city','province','postal_code','country']))) ?: 'Not provided at registration',
            'registered_at'=>\App\Support\BusinessTime::format($user->created_at),
            'verification_status'=>$user->email_verified_at ? 'Verified' : 'Awaiting customer email verification',
            'admin_customer_url'=>route('admin.customers.show', $customer),
        ]);
    }

    public function business(User $user): void
    {
        if ($user->account_type !== 'business' || ! $user->business_approved_at || ! $user->is_active) {
            return;
        }
        if ($user->email_verified_at) {
            $this->queue('business-active:'.$user->id, 'business_active', $user->email,
                ['name' => $user->name, 'account_url' => route('customer.login')], customer: $user->customer()->first());
        } else {
            $this->queue('business-approved:'.$user->id, 'business_approved', $user->email,
                ['name' => $user->name, 'verification_url' => URL::temporarySignedRoute('customer.invite', now()->addDays(2), ['user' => $user->id, 'hash' => sha1($user->email)])], customer: $user->customer()->first());
        }
    }

    public function order(Order $order, string $type, string $key, ?int $amount = null, ?\App\Models\OrderSettlement $settlement = null): void
    {
        $order = $order->fresh(['items', 'payment', 'settlements']);
        if (! $order || $order->trashed() || (! $order->email && $type !== 'order_confirmation')) {
            return;
        }
        $money = fn ($c) => $c === null ? 'To be confirmed' : ($c < 0 ? '-' : '').'$'.number_format(abs($c) / 100, 2).' '.($order->currency ?: 'CAD');
        $status = $order->status === 'ready_to_dispatch' ? ($order->fulfillment === 'pickup' ? 'Ready for pickup' : 'Ready for delivery') : $order->status_label;
        $instructions = match ($order->payment_method) {
            'cheque', 'etransfer' => 'If payment is outstanding, sign in to your customer portal and upload your payment receipt or cheque photo. Uploading a receipt does not confirm payment; our team verifies funds received or cheque clearance separately from delivery.',
            'credit' => 'This order is on customer credit. The outstanding balance remains due until settled.',
            'cash' => 'Any outstanding cash payment is due on '.($order->fulfillment === 'pickup' ? 'pickup.' : 'delivery.'),
            default => 'Payment is only confirmed after verification by the payment provider.',
        };
        $test = $order->payment?->mode === 'sandbox';
        $values = ['name' => trim($order->first_name.' '.$order->last_name), 'order_number' => $order->number,
            'status' => $status, 'payment_status' => $order->payment_status_label,
            'total' => $money($order->final_total_cents), 'received' => $money($order->net_received_cents),
            'balance' => $order->final_total_cents === null ? 'To be confirmed' : ($order->balance_cents < 0 ? 'Refund due: ' : 'Amount due: ').$money(abs($order->balance_cents)),
            'amount' => $money($amount), 'payment_method' => $order->payment_label,
            'fulfillment' => $order->fulfillment === 'pickup' ? 'Pickup: '.$order->pickup_address : 'Delivery: '.implode(', ', array_filter([$order->address, $order->city, $order->province, $order->postal_code, $order->country])),
            'order_url' => route('order.track', $order->tracking_token), 'account_url' => route('customer.login'),
            'instructions' => $instructions, 'environment' => $test ? 'TEST ORDER — no live payment is represented by this email.' : '',
        ];
        if ($order->fulfillment === 'delivery' && $order->delivery_scheduled_at) {
            $values['fulfillment'] .= "\nDelivery date & time: ".\App\Support\BusinessTime::format($order->delivery_scheduled_at, 'D, d M Y, g:i A T').' (Toronto)';
        } elseif ($order->fulfillment_date) {
            $values['fulfillment'] .= "\nRequested ".($order->fulfillment === 'pickup' ? 'pickup' : 'delivery').' date: '.$order->fulfillment_date;
        }
        $document = in_array($type, ['order_confirmation', 'payment_received']) ? [
            'values' => $values, 'date' => \App\Support\BusinessTime::format(now()), 'subtotal' => $money($order->subtotal_cents),
            'delivery' => $money($order->delivery_cents), 'tax' => $money($order->tax_cents),
            'items' => $order->items->map(fn ($i) => ['name' => $i->name, 'code' => $i->product_code, 'quantity' => $i->quantity, 'unit' => $money($i->unit_cents), 'total' => $money($i->line_cents)])->all(),
        ] : null;
        if ($document) {
            $theme = app(DocumentTheme::class);
            $document['doc'] = $theme->order($order, receipt: $settlement, asConfirmation: $type === 'order_confirmation');
            if ($type === 'payment_received') {
                $document['doc'] = $theme->receiptPaymentFields($order, $settlement, $amount) + $document['doc'];
                $document['doc']['title'] = 'Payment Receipt';
                $document['doc']['totals'] = ['This payment'=>$money($amount)] + $document['doc']['totals'];
                $values['payment_method'] = $document['doc']['receipt_payment_method'];
                $document['values'] = $values;
            }
        }
        if ($type === 'order_status' && $order->status === 'ready_to_dispatch' && $order->invoice) {
            $document = ['doc' => app(DocumentTheme::class)->invoice($order->invoice)];
        }
        $this->queue($key, $type, (string) $order->email, $values, $document, $order->customer);
        if ($type === 'order_confirmation') {
            // A separate internal event gives the office its own delivery/retry history.
            // Never route this message through a customer's alternate address.
            $officeDetails = array_filter([
                'Order '.mb_strtoupper($order->number),
                'Customer: '.$values['name'],
                $order->customer?->business_name ? 'Business: '.$order->customer->business_name : null,
                $order->customer_id ? 'Account #'.$order->customer_id : null,
                $order->email ? 'Email: '.$order->email : null,
                $order->phone ? 'Phone: '.$order->phone : null,
                $values['fulfillment'],
                $order->notes ? 'Instructions: '.$order->notes : null,
                'Items:',
                ...$order->items->map(fn ($item) => $item->quantity.' × '.$item->name.($item->product_code ? ' ('.$item->product_code.')' : ''))->all(),
            ]);
            $this->queue('order-office:'.$order->id, 'new_order_notification', config('mail.order_notification_address'),
                $values + ['customer_email' => $order->email ?: 'Not provided',
                    'office_details' => implode("\n", $officeDetails),
                    'source' => $order->source === 'pos' ? 'Quick Sale / POS' : 'Website',
                    'placed_by' => $order->creator?->name ?: trim($order->first_name.' '.$order->last_name),
                    'admin_order_url' => route('admin.orders.show', $order)], $document);
        }
    }

    public function changed(Order $order): void
    {
        // Internal warehouse issues and administrative edits do not email customers.
        if ($order->wasChanged('status') && in_array($order->status, ['parked_admin', 'packing', 'warehouse_pending', 'ready_to_dispatch', 'out_for_delivery', 'delivered', 'completed', 'cancelled'])) {
            $this->order($order, 'order_status', 'order-status:'.$order->id.':'.$order->revision.':'.$order->status);
        }
        if ($order->wasChanged('payment_status') && $order->payment_status === 'paid') {
            $increase = (int) $order->manual_collected_cents - (int) $order->getRawOriginal('manual_collected_cents');
            if (! $order->settlements()->exists() || $increase > 0) {
                $this->order($order, 'payment_received', 'order-paid:'.$order->id, $increase > 0 ? $increase : $order->fresh()->collected_cents);
            }
        }
    }
}
