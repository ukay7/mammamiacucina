@php
    $collect = $order->balance_cents > 0;
    $retry = !isset($invoice) || (string) old('invoice_id') === (string) $invoice->id;
    $previous = fn ($key, $default = '') => $retry ? old($key, $default) : $default;
    $method = $previous('method', $order->payment_method);
@endphp
<form method="post" enctype="multipart/form-data" action="{{ route('admin.orders.settlement', $order) }}" class="payment-entry" data-etransfer-payment-form>
    @csrf
    @isset($invoice)
        <input type="hidden" name="invoice_id" value="{{ $invoice->id }}">
        <h2 id="invoice-title-{{ $invoice->id }}">Pay invoice {{ $invoice->label }}</h2>
        <p>{{ $order->customer_display_name }} · {{ $order->number }} · Balance <strong>CAD {{ number_format($order->balance_cents / 100, 2) }}</strong></p>
        @if($manualPaymentLimit < $order->balance_cents)
            <p>CAD {{ number_format(($order->balance_cents - $manualPaymentLimit) / 100, 2) }} is reserved for cheques awaiting clearance.</p>
        @endif
    @else
        <h2>Record {{ $collect ? 'a payment' : 'a refund' }}</h2>
        @if($order->payment_method === 'etransfer')
            <p>Record only funds you have verified in the bank account. Partial payments remain pending until the full amount is confirmed. Attach a receipt here if none has been uploaded to the order.</p>
        @endif
    @endisset
    <p>Record a completed transaction. This form does not charge a card or initiate a bank transfer.</p>
    <input type="hidden" name="revision" value="{{ $order->revision }}">
    <input type="hidden" name="direction" value="{{ $collect ? 'collect' : 'refund' }}">
    <div class="fields">
        <label>Amount (CAD)
            <input class="form-control" name="amount" type="number" data-number-display="decimal" min="0.01" step="0.01"
                max="{{ $manualPaymentLimit / 100 }}" value="{{ $previous('amount', number_format($manualPaymentLimit / 100, 2, '.', '')) }}" required>
        </label>
        <label>Method
            <select class="form-control" name="method" required>
                <option value="">Choose a payment method</option>
                @foreach(\App\Services\OrderAmendment::SETTLEMENT_METHODS as $value => $label)
                    <option value="{{ $value }}" @selected($method === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label>Transaction reference (required except cash)
            <input class="form-control" name="reference" maxlength="255" value="{{ $previous('reference') }}">
        </label>
        <label>Receipt (JPG, PNG, WebP or PDF, max 5 MB)
            <input class="form-control" type="file" name="receipt" accept="image/jpeg,image/png,image/webp,application/pdf">
        </label>
    </div>
    @if($collect)
        <div data-etransfer-account @if($method !== 'etransfer') hidden @endif>
            @include('partials.etransfer-instructions', ['etransferVerify' => true])
        </div>
    @endif
    <label class="mt-3">Notes<textarea class="form-control" name="note" maxlength="1000" required>{{ $previous('note') }}</textarea></label>
    <label class="my-3"><input type="checkbox" name="received" value="1" required> I confirm this money has actually been {{ $collect ? 'received' : 'refunded' }}.</label>
    <button type="submit" class="btn btn-primary">Record {{ $collect ? 'payment' : 'refund' }}</button>
</form>
@once
    <script defer src="{{ asset('admin-assets/etransfer-payment.js') }}?v={{ filemtime(public_path('admin-assets/etransfer-payment.js')) }}"></script>
@endonce
