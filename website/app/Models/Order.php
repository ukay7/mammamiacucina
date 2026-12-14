<?php

namespace App\Models;

use App\Services\CustomerEmails;
use App\Services\CustomerInvoicing;
use App\Services\CustomerOrderHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class Order extends Model
{
    use SoftDeletes;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['ordered_at' => 'datetime', 'delivery_scheduled_at' => 'immutable_datetime', 'deleted_at' => 'datetime', 'deletion_restock' => 'boolean', 'cancellation_restock' => 'boolean',
            'delivery_tax_cents' => 'integer', 'delivery_tax_basis_points' => 'integer'];
    }

    public function assertEditable(): void
    {
        if ($this->trashed()) {
            throw ValidationException::withMessages(['order' => 'This order is deleted and read-only.']);
        }
    }

    public function deletionBlockReason(): ?string
    {
        if ($this->revisions()->exists()) return 'This order has saved revisions after delivery. Preserve it and its original invoice for the audit history.';
        if ($this->refunds()->exists()) return 'This order has refund records. Preserve the order and its credit notes for the audit history.';
        if ($this->trashed()) {
            return 'This order is already deleted.';
        }
        $receiptAllocations = $this->settlements()->whereNotNull('customer_receipt_line_id')->get()->groupBy('customer_receipt_line_id');
        if ($this->net_received_cents > 0 && $receiptAllocations->contains(fn ($entries) => $entries->sum('amount_cents') > 0)) {
            return 'This order has an active customer receipt allocation. Resolve or reverse it from the customer receipt before deleting this order.';
        }
        if ($this->payment && (! in_array($this->payment->status, ['paid', 'partially_refunded', 'refunded', 'cancelled', 'expired', 'failed'], true) || $this->payment->attention)) {
            return 'Resolve the in-progress gateway payment before deleting this order.';
        }
        if ($this->payment && DB::table('payment_refunds')->where('payment_id', $this->payment->id)->whereNotIn('status', ['completed', 'succeeded', 'failed'])->exists()) {
            return 'Resolve the pending gateway refund before deleting this order.';
        }

        return null;
    }

    protected static function booted(): void
    {
        static::updating(function ($order) {
            if ($order->getRawOriginal('deleted_at')) {
                $order->assertEditable();
            }
            if (!$order->original_payment_method && ((int) $order->manual_collected_cents > 0 || in_array($order->payment_status, ['paid', 'refunded'], true))) {
                $order->original_payment_method = $order->getRawOriginal('payment_method') ?: $order->payment_method;
            }
        });
        static::updated(function ($order) {
            if ($order->customer_id && $order->wasChanged('status')) {
                app(CustomerOrderHistory::class)->record($order);
            }
            if (in_array($order->status, CustomerInvoicing::ELIGIBLE)) {
                app(CustomerInvoicing::class)->issue($order);
            }
            app(CustomerEmails::class)->changed($order);
        });
        static::creating(function ($order) {
            if ((int) $order->manual_collected_cents > 0 || in_array($order->payment_status, ['paid', 'refunded'], true)) $order->original_payment_method ??= $order->payment_method;
            $order->tracking_token ??= Str::random(48);
            // created_at remains the audit timestamp; ordered_at is the business date.
            $order->ordered_at ??= $order->created_at ?? now();
        });
        static::created(function ($order) {
            if ($order->customer_id && $order->status && $order->status !== 'parked_admin') {
                app(CustomerOrderHistory::class)->record($order);
            }
        });
    }

    public const POS_CHANNELS = [
        'in_person' => 'In person', 'whatsapp' => 'WhatsApp', 'website' => 'Website',
        'email' => 'Email', 'phone' => 'Phone call', 'sms' => 'Text message',
        'social' => 'Social media', 'other' => 'Other',
    ];

    public function getOrderChannelLabelAttribute(): string
    {
        return self::POS_CHANNELS[$this->order_channel] ?? ($this->source === 'pos' ? 'Quick Sale / POS' : 'Website');
    }

    public const PACKED_STATUSES = ['ready_to_dispatch', 'out_for_delivery', 'delivered', 'completed'];

    public const STATUSES = ['parked_admin' => 'Parked to Admin', 'awaiting_payment' => 'Awaiting payment', 'payment_review' => 'Payment needs review', 'out_for_delivery' => 'Out for Delivery', 'delivered' => 'Delivered', 'completed' => 'Completed', 'warehouse_pending' => 'Sent to warehouse', 'packing' => 'Packing', 'warehouse_issue' => 'Warehouse issue — admin action needed', 'ready_to_dispatch' => 'Ready for dispatch', 'cancelled' => 'Cancelled'];

    public function getStatusLabelAttribute(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function getFinalTotalCentsAttribute(): ?int
    {
        return $this->delivery_cents === null || $this->tax_cents === null ? null : $this->subtotal_cents + $this->delivery_cents + $this->tax_cents;
    }

    public function getProductTaxCentsAttribute(): ?int
    {
        return $this->tax_cents === null ? null : $this->tax_cents - (int) $this->delivery_tax_cents;
    }

    public function getDeliveryTotalCentsAttribute(): ?int
    {
        return $this->delivery_cents === null ? null : $this->delivery_cents + (int) $this->delivery_tax_cents;
    }

    public static function taxBreakdownFor(array $amounts): array
    {
        $tax = $amounts['tax_cents'] ?? null;
        $deliveryTax = $amounts['delivery_tax_cents'] ?? null;
        $deliveryRate = $amounts['delivery_tax_basis_points'] ?? null;
        if ($tax === null || $deliveryTax === null || $deliveryRate === null || ($amounts['delivery_cents'] ?? 0) <= 0) {
            return ['Tax' => $tax];
        }

        $rate = \App\Support\NumberDisplay::decimal($deliveryRate / 100, trim: true);

        return ['Product tax' => $tax - $deliveryTax, 'Delivery tax ('.$rate.'%)' => $deliveryTax];
    }

    public function getTaxBreakdownAttribute(): array
    {
        return self::taxBreakdownFor($this->getAttributes());
    }

    public function deliveryTaxForCharge(?int $charge, ?GeneralSetting $settings = null): array
    {
        if ($charge === ($this->delivery_cents === null ? null : (int) $this->delivery_cents)) {
            // Unchanged charges keep their original tax, including legacy orders.
            return ['delivery_tax_cents' => $this->delivery_tax_cents, 'delivery_tax_basis_points' => $this->delivery_tax_basis_points];
        }

        $rate = $charge > 0 ? ($this->delivery_tax_basis_points ?? ($settings ?? GeneralSetting::findOrFail(1))->delivery_tax_basis_points) : null;

        return ['delivery_tax_cents' => $charge === null ? null : GeneralSetting::taxAtRate($charge, $rate ?? 0), 'delivery_tax_basis_points' => $rate];
    }

    public function settlements()
    {
        return $this->hasMany(OrderSettlement::class);
    }

    public function refunds() { return $this->hasMany(CustomerRefund::class); }
    public function revisions() { return $this->hasMany(OrderRevision::class); }
    public function isFulfilled(): bool { return in_array($this->status, ['delivered', 'completed'], true); }
    public function canAmendBy(User $actor): bool
    {
        return !$this->trashed() && $actor->is_active && $actor->hasAdminPermission('orders.manage')
            && !in_array($this->status, ['cancelled','out_for_delivery','awaiting_payment','payment_review'], true)
            && (!$this->isFulfilled() || $actor->isSuper());
    }
    public function credits() { return $this->hasMany(OrderCredit::class); }
    public function getAdjustedTotalCentsAttribute(): ?int
    {
        return $this->final_total_cents === null ? null : $this->final_total_cents - (int)$this->refund_credit_cents;
    }

    public function getCollectedCentsAttribute(): int
    {
        if ($this->payment) {
            return $this->payment->paid_at ? (int) $this->payment->amount_cents : 0;
        }

        return $this->manual_collected_cents !== null ? (int) $this->manual_collected_cents : (in_array($this->payment_status, ['paid', 'refunded'], true) ? ($this->final_total_cents ?? 0) : 0);
    }

    public function getNetReceivedCentsAttribute(): int
    {
        $refund = $this->payment ? (int) $this->payment->refunded_cents : ($this->manual_refunded_cents ?? ($this->payment_status === 'refunded' ? $this->collected_cents : 0));

        return $this->collected_cents - $refund + (int) $this->settlements->sum('amount_cents');
    }

    public function getRefundedCentsAttribute(): int
    {
        return (int) ($this->payment?->refunded_cents ?? $this->manual_refunded_cents ?? ($this->payment_status === 'refunded' ? $this->collected_cents : 0))
            - (int) $this->settlements->filter(fn ($entry) => $entry->kind === 'refund')->sum('amount_cents');
    }

    public function getReversedCentsAttribute(): int
    {
        return -(int) $this->settlements->filter(fn ($entry) => in_array($entry->kind, ['reversal', 'bounced_cheque'], true))->sum('amount_cents');
    }

    public function getCorrectionCentsAttribute(): int
    {
        return (int) $this->settlements->filter(fn ($entry) => in_array($entry->kind, ['correction_debit', 'correction_credit'], true))->sum('amount_cents');
    }

    public function getBalanceCentsAttribute(): int
    {
        if ($this->status === 'cancelled') {
            return -$this->net_received_cents;
        }
        if ($this->payment_status === 'refunded' && $this->net_received_cents === 0 && !(int)$this->refund_credit_cents) {
            return 0;
        }

        return ($this->adjusted_total_cents ?? 0) - $this->net_received_cents;
    }

    public function getStatusOptionsAttribute(): array
    {
        if ($this->trashed()) {
            return [$this->status => $this->status_label];
        }
        $choices = match ($this->status) {
            'parked_admin' => ['warehouse_pending', 'cancelled'],
            'warehouse_pending' => ['warehouse_issue'],
            'packing' => ['warehouse_issue'],
            'warehouse_issue' => ['warehouse_pending'],
            'ready_to_dispatch' => $this->fulfillment === 'pickup' ? ['delivered', 'warehouse_pending'] : ['out_for_delivery', 'warehouse_pending'],
            'out_for_delivery' => ['delivered'],
            'delivered' => ['completed'],
            default => [],
        };
        if (! in_array($this->status, ['completed', 'delivered', 'cancelled', 'out_for_delivery', 'awaiting_payment', 'payment_review']) && ! $this->payment && $this->payment_status === 'unpaid') {
            $choices[] = 'cancelled';
        }

        return [$this->status => $this->status_label] + array_intersect_key(self::STATUSES, array_flip($choices));
    }

    private const WAREHOUSE_INCOMING_STATUSES = ['parked_admin', 'awaiting_payment', 'payment_review'];

    public function awaitingWarehouseRelease(): bool
    {
        return $this->source === 'website' && in_array($this->status, self::WAREHOUSE_INCOMING_STATUSES, true);
    }

    public function scopeVisibleToWarehouse($query, int $userId, bool $includeIncoming = true)
    {
        return $query->where(fn ($visible) => $visible
            ->where(fn ($own) => $own->where('source', 'pos')->where('created_by', $userId))
            ->orWhere(fn ($parked) => $parked->whereIn('source', ['website', 'pos'])
                ->whereIn('status', ['warehouse_pending', 'packing', 'ready_to_dispatch']))
            ->when($includeIncoming, fn ($scope) => $scope
                ->orWhere(fn ($incoming) => $incoming->where('source', 'website')
                    ->whereIn('status', self::WAREHOUSE_INCOMING_STATUSES))));
    }

    public function getPaymentStatusLabelAttribute(): string
    {
        if ((int)$this->refund_credit_cents > 0) {
            return $this->balance_cents > 0 ? 'Partially refunded · Balance due' : ($this->adjusted_total_cents === 0 ? 'Fully refunded' : 'Partially refunded · Paid');
        }
        if ($this->payment_status === 'paid' && $this->balance_cents > 0) return 'Partially paid · Balance due';
        if ($this->payment_status === 'pending') {
            return 'Unpaid · Bank Processing';
        }
        if ($this->payment_status === 'unpaid') {
            if ($this->status !== 'cancelled' && $this->net_received_cents > 0 && $this->balance_cents > 0) return 'Partially paid';
            return $this->payment_method === 'credit' ? 'Unpaid · Line of Credit' : (in_array($this->payment_method, ['cheque', 'etransfer']) || ($this->source === 'website' && $this->payment_method === 'cash') ? 'Unpaid · Awaiting Admin Verification' : 'Unpaid');
        }

        return ucfirst(str_replace('_', ' ', $this->payment_status));
    }

    public function getCustomerDisplayNameAttribute(): string
    {
        return trim((string) $this->customer?->business_name) ?: trim($this->first_name.' '.$this->last_name);
    }

    public function getPaymentLabelAttribute(): string
    {
        if ($this->payment_method === 'credit') {
            return 'Customer Credit';
        }

        return $this->payment_method === 'etransfer' ? 'E-transfer' : ($this->payment_method === 'cash' ? ($this->fulfillment === 'pickup' ? 'Cash on pick up' : 'Cash on delivery') : ucfirst($this->payment_method));
    }

    public function invoice()
    {
        return $this->hasOne(CustomerInvoice::class);
    }

    public function deletedBy()
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function payment()
    {
        return $this->hasOne(Payment::class)->whereNull('superseded_at');
    }

    public function paymentAttempts()
    {
        return $this->hasMany(Payment::class);
    }

    public function events()
    {
        return $this->hasMany(OrderEvent::class)->orderBy('id');
    }

    public function items()
    {
        return $this->hasMany(OrderItem::class);
    }
}
