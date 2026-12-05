@php
    $initialPickup = old('fulfillment') === 'pickup';
    $awaitingDeliveryQuote = !$initialPickup && $settings->matrix_delivery_enabled;
    $showDeliveryTax = !$initialPickup && !$awaitingDeliveryQuote && $charges['delivery'] > 0;
    $initialTotal = $cart['total'] + $charges['tax'] + ($initialPickup ? 0 : $charges['delivery'] + $charges['delivery_tax']);
@endphp
@if($errors->any())<div class="mmc-panel mmc-error-alert" role="alert"><p>Please check the following:</p><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul><a href="{{ route('theme.cart') }}">Review your cart</a></div>@endif
<form class="mmc-cart-layout mmc-form" method="post" enctype="multipart/form-data" action="{{ route('checkout.store') }}" data-place-order data-base-total="{{ $cart['total']+$charges['tax'] }}" data-flat-delivery="{{ $charges['delivery'] }}" data-flat-delivery-tax="{{ $charges['delivery_tax'] }}" data-delivery-tax-rate="{{ $charges['delivery_tax_rate'] }}">
@csrf<input type="hidden" name="checkout_token" value="{{ $token }}">
<section class="mmc-panel"><h2>Customer & Delivery Details</h2><div class="mmc-form-grid">
@foreach(['first_name'=>['First name','given-name',100],'last_name'=>['Last name','family-name',100],'email'=>['Email address','email',255],'phone'=>['Phone number','tel',40]] as $key=>$field)
<div><label for="checkout-{{ $key }}">{{ $field[0] }}</label><input class="form-control" id="checkout-{{ $key }}" name="{{ $key }}" type="{{ $key==='email'?'email':($key==='phone'?'tel':'text') }}" autocomplete="{{ $field[1] }}" maxlength="{{ $field[2] }}" value="{{ old($key,$profile[$key]??'') }}" required @readonly($key==='email') @error($key) aria-invalid="true" @enderror></div>
@endforeach
<div style="grid-column:1/-1"><label for="checkout-fulfillment">Order type</label><select class="form-control" id="checkout-fulfillment" name="fulfillment"><option value="delivery" @selected(old('fulfillment','delivery')==='delivery')>Delivery</option><option value="pickup" @selected(old('fulfillment')==='pickup') @disabled(!trim($settings->pickup_address ?? ''))>Pick up{{ trim($settings->pickup_address ?? '') ? '' : ' — currently unavailable' }}</option></select></div>
<div id="checkout-pickup-address" style="grid-column:1/-1;white-space:pre-line" hidden><strong>Pickup address</strong><br>{{ $settings->pickup_address }}</div>
</div>
<label for="order-notes">Order notes (optional)</label><textarea class="form-control" id="order-notes" name="notes" maxlength="2000" rows="3">{{ old('notes') }}</textarea></section>
<aside class="mmc-panel mmc-checkout-summary"><p class="mmc-eyebrow">ORDER SUMMARY</p><h2>Your Order</h2>
<div class="mmc-checkout-items">
    @foreach($cart['items'] as $item)
        <div class="mmc-checkout-item">
            <span>{{ $item['product']->premium_marketing_name }}<small>Quantity: {{ $item['quantity'] }}</small></span>
            <strong>
                @if($item['discount_bps'])
                    <del>&#36;{{ number_format($item['original_unit_cents']*$item['quantity']/100,2) }}</del><br>
                    <abbr tabindex="0" title="Admin special discount for your account">* {{ $item['discount_bps']/100 }}% discount</abbr><br>
                @endif
                &#36;{{ number_format($item['line_cents']/100,2) }}
            </strong>
            @if($catalogueReview ?? false)
                <button type="submit" form="catalogue-remove-item" formaction="{{ route('customer.catalogue.cart.remove', $item['product']->id) }}"
                        class="customer-catalogue-remove" aria-label="Remove {{ $item['product']->premium_marketing_name }} from cart" title="Remove from cart">&times;</button>
            @endif
        </div>
    @endforeach
</div>
@if($cart['order_discount_cents'])<p><abbr tabindex="0" title="Admin special discount for your account">* Additional order discount</abbr>: −&#36;{{ number_format($cart['order_discount_cents']/100,2) }}</p>@endif
<div class="mmc-checkout-charges">
    <div class="mmc-checkout-subtotal"><strong>Product subtotal <small>(CAD)</small></strong><strong>${{ number_format($cart['total']/100,2) }}</strong></div>
    <div><span id="checkout-delivery-label">{{ $initialPickup ? 'Pick up' : 'Delivery' }}</span><span id="checkout-delivery-amount">{{ $awaitingDeliveryQuote ? 'Select a service' : '$'.number_format(($initialPickup ? 0 : $charges['delivery'])/100,2) }}</span></div>
    <div><span>Product tax ({{ number_format($charges['rate']/100,2) }}%)</span><span>${{ number_format($charges['tax']/100,2) }}</span></div>
    <div data-checkout-delivery-tax @style(['display:none' => !$showDeliveryTax])>
        <span>Delivery tax (<span data-delivery-tax-rate>{{ number_format($charges['delivery_tax_rate']/100,2) }}</span>%)</span><span data-delivery-tax-amount>${{ number_format($charges['delivery_tax']/100,2) }}</span>
    </div>
    <div data-checkout-delivery-total @style(['display:none' => !$showDeliveryTax])>
        <span>Delivery incl. tax</span><span data-delivery-total-amount>${{ number_format(($charges['delivery']+$charges['delivery_tax'])/100,2) }}</span>
    </div>
</div>
<div class="mmc-checkout-total"><div><strong>Total amount</strong><small>CAD · Includes delivery and tax</small></div><strong id="checkout-grand-total">{{ $awaitingDeliveryQuote ? 'Awaiting delivery quote' : '$'.number_format($initialTotal/100,2) }}</strong></div>
<div class="mmc-payment-options"><label for="checkout-payment">How would you like to pay?</label>
<select id="checkout-payment" class="form-control" name="payment_method" required>
@php
    $terms = app(\App\Services\CustomerTerms::class);
    $paymentMethods = $terms->allowed($customer, 'website');
    $cardOffered = in_array('card', $paymentMethods, true) && app(\App\Services\PaymentGateway::class)->ready('helcim');
    $cardMinimum = \App\Http\Controllers\CheckoutController::CARD_MINIMUM_CENTS;
@endphp
@foreach($paymentMethods as $method)
<option @disabled($method==='card' && !$cardOffered) value="{{ $method }}" @selected(old('payment_method','cash')===$method && ($method !== 'card' || $cardOffered))>{{ $method==='cash'?'Cash on delivery':($method==='card'?($cardOffered?'Pay by card':'Pay by card (unavailable)'):\App\Services\CustomerTerms::METHODS[$method]) }}</option>
@endforeach
</select><p id="checkout-transfer-note" hidden>Your payment awaits admin verification. Proof can be uploaded now or later.</p>
@if($cardOffered)
    <div id="checkout-card-notice" data-minimum-cents="{{ $cardMinimum }}" @if(old('payment_method') !== 'card') hidden @endif>
        <p><strong>Credit card minimum: CAD ${{ number_format($cardMinimum / 100, 2) }}</strong></p>
        <p>Additional card processing fees may apply. Any applicable fee will be disclosed before payment and shown on your invoice.</p>
        <p id="checkout-card-minimum-warning" class="mmc-error-alert" role="status" hidden>Your order total is below the credit card minimum. Please choose another payment method or update your cart.</p>
    </div>
@endif
</div>
<div id="checkout-etransfer-account" hidden>@include('partials.etransfer-instructions')</div>
<div id="checkout-proof" hidden><label for="checkout-proof-file">Receipt / cheque photo (optional)</label><input id="checkout-proof-file" class="form-control" type="file" name="receipt" accept="image/jpeg,image/png,image/webp,application/pdf"><small>Maximum 5 MB. Uploading proof does not confirm payment.</small></div>
@if($warning=$terms->warning(auth()->user()->customerRecord()))<p role="alert">{{ $warning }}</p>@endif
<p id="checkout-credit-warning" role="status" data-used="{{ $terms->used(auth()->user()->customerRecord()) }}" data-limit="{{ auth()->user()->customerRecord()->credit_limit_cents+auth()->user()->customerRecord()->overage_cents }}" data-policy="{{ auth()->user()->customerRecord()->credit_policy }}"></p>
@include('partials.delivery-address',['addressCustomer'=>$customer,'addressPrefix'=>'checkout'])
@if($settings->matrix_delivery_enabled)
<div data-delivery-field><label for="delivery-service">Delivery service</label><select class="form-control" id="delivery-service" name="delivery_service" required><option value="">Choose a service</option>@foreach(\Illuminate\Support\Facades\DB::table('delivery_services')->where('is_active',true)->get() as $service)<option data-notes="{{ $service->notes }}" value="{{ $service->code }}" @selected(old('delivery_service')===$service->code)>{{ $service->name }}{{ trim($service->description ?? '') !== '' ? ' ('.trim($service->description).')' : '' }}</option>@endforeach</select><p id="delivery-quote-feedback" role="status">Enter your postal code and select a service.</p></div>
@endif
@include('partials.delivery-schedule')
<button class="mmc-button" type="submit" data-checkout-submit>Place Order</button></aside></form>
<script src="{{ asset('assets/js/delivery-schedule.js') }}?v={{ filemtime(public_path('assets/js/delivery-schedule.js')) }}"></script>
<script src="{{ asset('assets/js/delivery-address.js') }}?v={{ filemtime(public_path('assets/js/delivery-address.js')) }}"></script>
<script>window.deliveryOptionsUrl=@json(route('checkout.delivery-options'));window.deliveryQuoteUrl=@json(route('checkout.delivery-quote'));</script><script src="{{ asset('assets/js/delivery-quote.js') }}?v={{ filemtime(public_path('assets/js/delivery-quote.js')) }}"></script>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const select = document.getElementById('checkout-payment');
    const creditNote = document.getElementById('checkout-credit-warning');
    const total = document.getElementById('checkout-grand-total');
    const cardNotice = document.getElementById('checkout-card-notice');
    const cardWarning = document.getElementById('checkout-card-minimum-warning');

    function update() {
        const method = select.value;
        const amount = Number(total.dataset.totalCents ?? 0);
        document.getElementById('checkout-etransfer-account').hidden = method !== 'etransfer';
        document.getElementById('checkout-proof').hidden = !['cheque', 'etransfer'].includes(method);

        if (cardNotice) {
            const cardSelected = method === 'card';
            const belowMinimum = cardSelected && total.hasAttribute('data-total-cents') && amount < Number(cardNotice.dataset.minimumCents);
            cardNotice.hidden = !cardSelected;
            cardWarning.hidden = !belowMinimum;
            select.setCustomValidity(belowMinimum ? cardWarning.textContent.trim() : '');
            if (cardSelected) select.setAttribute('aria-describedby', cardNotice.id);
            else select.removeAttribute('aria-describedby');
        }

        if (method !== 'credit') {
            creditNote.textContent = '';
            return;
        }
        const used = Number(creditNote.dataset.used), limit = Number(creditNote.dataset.limit);
        creditNote.textContent = 'Customer Credit: allowance $'+(limit/100).toFixed(2)+', unsettled $'+(used/100).toFixed(2)+', available $'+(Math.max(0,limit-used)/100).toFixed(2)+'.';
        if (amount + used > limit) {
            creditNote.textContent += ' Warning: this order exceeds the allowance by $'+((amount+used-limit)/100).toFixed(2)+(creditNote.dataset.policy==='block'?'. Credit checkout will be blocked; choose another payment method.':'. Your account allows ordering with this warning.');
        }
    }

    select.addEventListener('change', update);
    new MutationObserver(update).observe(total, { attributes: true, attributeFilter: ['data-total-cents'] });
    update();
});
</script>
