@if($order->canAmendBy(auth()->user()))
<div class="order-items-editor">
<p>@if($order->isFulfilled())<strong>Super Admin correction after delivery.</strong> Reduced quantities are not restocked unless you confirm a saleable return below. Added quantities deduct stock; arrange any replacement delivery separately. A revision is saved and the original invoice is retained.@else Quantity changes adjust reserved stock.@endif Existing line prices are kept unless you edit them. Paid amounts stay unchanged; any difference becomes an amount due or refund due.</p>
@php
    $amendment = app(\App\Services\OrderAmendment::class);
    $chargeSettings = \App\Models\GeneralSetting::findOrFail(1);
@endphp
<form method="post" action="{{ route('admin.orders.amend',$order) }}" id="order-amend-form" data-matrix-delivery="{{ $order->delivery_service || $chargeSettings->matrix_delivery_enabled?'1':'0' }}" data-delivery-options="{{ route('admin.orders.delivery-options') }}" data-tax-rate="{{ $order->tax_basis_points ?? $chargeSettings->tax_basis_points }}" data-received="{{ $order->net_received_cents }}" data-credits="{{ $order->refund_credit_cents }}" data-discount-bps="{{ $order->order_discount_bps }}"
    data-default-delivery="{{ number_format($chargeSettings->deliveryWithFuel($chargeSettings->delivery_cents)/100,2,'.','') }}"
    data-original-service="{{ $order->delivery_service }}" data-original-postal="{{ $order->delivery_to_postal ?: $order->postal_code }}"
    data-original-delivery="{{ $order->delivery_cents }}" data-original-delivery-tax="{{ $order->delivery_tax_cents }}" data-delivery-tax-rate="{{ $order->delivery_tax_basis_points ?? $chargeSettings->delivery_tax_basis_points }}">@csrf<input type="hidden" name="revision" value="{{ $order->revision }}">
<div class="table-responsive"><table class="table order-edit-table">
    <colgroup><col style="width:7%"><col style="width:27%"><col style="width:10%"><col style="width:18%"><col style="width:12%"><col style="width:14%"><col style="width:12%"></colgroup>
    <thead><tr><th scope="col">Photo</th><th scope="col">Product</th><th scope="col">Quantity</th><th scope="col">Unit price before discount (CAD)</th><th scope="col">Discount (%)</th><th scope="col">Line total (CAD)</th><th scope="col">Action</th></tr></thead>
    <tbody>
        @foreach($order->items as $item)
            @php
                $pricing = $amendment->savedLinePricing($item);
            @endphp
            <tr data-existing-item>
                <td>
                    @if($item->product?->media->first())
                        <img class="order-edit-photo" src="{{ route('admin.orders.item-image', [$order, $item]) }}" alt="" width="44" height="44" loading="lazy" decoding="async">
                    @else
                        <span class="order-edit-photo-placeholder" aria-hidden="true"><i class="fas fa-box"></i></span>
                    @endif
                </td>
                <td>
                    {{ $item->name }}
                    @if($order->isFulfilled() && $item->stock_deducted)<label class="d-block mt-2"><input type="checkbox" name="items[{{ $item->id }}][restock_returned]" value="1" @checked(old("items.$item->id.restock_returned"))> Restock removed quantity: received back and saleable</label>@endif
                    @if($item->warehouse_note)<small class="d-block text-danger">{{ $item->warehouse_note }}</small>@endif
                </td>
                <td><input class="form-control" aria-label="Quantity for {{ $item->name }}" type="number" min="0" max="999" name="items[{{ $item->id }}][quantity]" value="{{ old('items.'.$item->id.'.quantity', $item->quantity) }}" required></td>
                <td><input class="form-control" aria-label="Unit price before discount for {{ $item->name }}" type="number" data-number-display="decimal" min="0" step=".01" name="items[{{ $item->id }}][unit_price]" value="{{ old('items.'.$item->id.'.unit_price', number_format($pricing['original_unit_cents']/100, 2, '.', '')) }}" required></td>
                <td><input class="form-control" aria-label="Discount percentage for {{ $item->name }}" type="number" min="0" max="100" step=".01" name="items[{{ $item->id }}][discount_percent]" value="{{ old('items.'.$item->id.'.discount_percent', number_format($pricing['discount_bps']/100, 2, '.', '')) }}" required></td>
                <td><strong data-line-total>CAD {{ number_format($item->line_cents/100, 2) }}</strong></td>
                <td><button type="button" class="btn btn-outline-danger" data-remove-existing>Remove</button></td>
            </tr>
        @endforeach
    </tbody>
    <tbody id="order-new-items" data-previous-items="{{ json_encode(old('add_items', [])) }}"></tbody>
</table></div>
<button type="button" class="btn btn-outline-primary mb-3" data-add-order-item>Add Item</button>
@php
 $canViewProductMedia = auth()->user()->hasAdminPermission('products.view');
 $addableProducts = \App\Models\Product::where('is_active',true)->orderBy('premium_marketing_name')
     ->when($canViewProductMedia, fn ($query) => $query->with(['media' => fn ($media) => $media->coverImage()]))
     ->get(['id','premium_marketing_name','qr_code','product_code','total_selling_price_cad','business_selling_price_cad']);
 $addablePrices = $amendment->productPrices($order, $addableProducts);
@endphp
<template id="order-add-template"><tr data-add-row><td>
    <span class="order-edit-photo-placeholder" data-product-placeholder aria-hidden="true"><i class="fas fa-box"></i></span>
    <img class="order-edit-photo" data-product-photo alt="" width="44" height="44" hidden>
</td><td>
<select data-field="product_id" aria-label="Product" hidden><option value="">Select a product</option>
@foreach($addableProducts as $product)
    @php
        $pricing = $addablePrices[$product->id];
        $photo = $canViewProductMedia ? $product->media->first() : null;
    @endphp
    <option value="{{ $product->id }}" data-price="{{ $pricing['original_unit_cents'] === null ? '' : number_format($pricing['original_unit_cents']/100, 2, '.', '') }}"
            data-discount="{{ $pricing['discount_bps']/100 }}" data-photo="{{ $photo ? route('admin.products.media', [$product, $photo]) : '' }}"
            data-search="#{{ $product->id }} {{ $product->premium_marketing_name }} {{ $product->product_code }} {{ $product->qr_code }}">{{ $product->premium_marketing_name }}</option>
@endforeach
</select>
<button type="button" class="form-control order-product-select" data-product-toggle aria-haspopup="listbox" aria-expanded="false"><span>Select a product</span><span aria-hidden="true">⌄</span></button>
</td><td><input class="form-control" aria-label="Quantity for added item" data-field="quantity" type="number" min="1" max="999" value="1" required></td>
<td><input class="form-control" aria-label="Unit price before discount for added item" data-field="unit_price" type="number" data-number-display="decimal" min="0" step=".01" required></td>
<td><input class="form-control" aria-label="Discount percentage for added item" data-field="discount_percent" type="number" min="0" max="100" step=".01" value="0" required></td>
<td><strong data-line-total>—</strong></td><td><button type="button" class="btn btn-outline-danger" data-remove-order-item>Remove</button></td></tr></template>
<style>
.order-charge-fields label{display:block;width:100%}.order-charge-fields .form-control{width:100%}.order-charge-fields{align-items:start;margin-top:20px}.order-charge-fields small{font-size:12px}.order-live-totals{max-width:520px;margin-left:auto;padding:20px;border:1px solid #ddc391;border-radius:6px;background:#fff9ef}.order-live-totals p{display:flex;justify-content:space-between;gap:20px}.order-edit-table{min-width:750px;table-layout:fixed}.order-edit-table td{vertical-align:middle}.order-product-select{display:flex;align-items:center;justify-content:space-between;text-align:left;gap:8px}.order-product-select span:first-child{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.order-product-popup{position:fixed;z-index:9999;background:#fffaf2;border:1px solid #d5b580;border-radius:5px;padding:8px;box-shadow:0 6px 20px #0002}.order-product-options{max-height:230px;overflow:auto;margin-top:6px}.order-product-options button{display:block;width:100%;border:0;background:transparent;padding:10px;text-align:left;color:#382a1b}.order-product-options button:hover,.order-product-options button:focus{background:#f1e3cb}.order-product-options p{padding:10px;margin:0}
.mmc-admin .order-edit-table th { white-space: normal; }
.order-edit-photo,.order-edit-photo-placeholder { width:44px;height:44px;border:1px solid var(--theme-accent,#dfcba5);border-radius:6px;background:var(--theme-surface,#fffaf2); }
.order-edit-photo { object-fit:contain; }
.order-edit-photo-placeholder { display:inline-grid;place-items:center;color:var(--theme-text,#514231); }
.order-edit-table [hidden] { display:none; }
</style>
<details class="mt-3 mb-3"><summary>Customer &amp; Delivery / Pick up</summary><div class="row">
@foreach(['first_name'=>'First name','last_name'=>'Last name','email'=>'Email','phone'=>'Phone','address'=>'Address','city'=>'City','province'=>'Province','postal_code'=>'Postal code','country'=>'Country'] as $key=>$label)<div class="form-group col-md-4"><label>{{ $label }}<input class="form-control" name="{{ $key }}" value="{{ old($key,$order->$key) }}" @required($key==='first_name')></label></div>@endforeach
</div></details><div class="row order-charge-fields"><div class="form-group col-md-4"><label>Fulfillment<select class="form-control" name="fulfillment" data-order-fulfillment><option value="delivery" @selected(old('fulfillment',$order->fulfillment)==='delivery')>Delivery</option><option value="pickup" @selected(old('fulfillment',$order->fulfillment)==='pickup')>Pick up</option></select></label></div>
<div class="form-group col-md-4"><label><span data-fulfillment-charge-label>Delivery charge CAD</span><input class="form-control" type="number" data-number-display="decimal" min="0" step=".01" name="delivery" data-amend-delivery value="{{ old('delivery',number_format(($order->delivery_cents??0)/100,2,'.','')) }}" required></label><small class="d-block">Pick up is free. You can edit the delivery charge before tax.</small><input type="hidden" name="delivery_override" value="{{ old('delivery_override', 0) }}"></div>
@if($order->delivery_service || $chargeSettings->matrix_delivery_enabled)
<div class="form-group col-md-12"><label>Delivery service<select class="form-control" name="delivery_service" id="amend-delivery-service"><option value="">Select a delivery service</option>@foreach(\Illuminate\Support\Facades\DB::table('delivery_services')->where('is_active',true)->get() as $service)<option data-notes="{{ $service->notes }}" value="{{ $service->code }}" @selected(old('delivery_service',$order->delivery_service)===$service->code)>{{ $service->name }}{{ trim($service->description ?? '') !== '' ? ' ('.trim($service->description).')' : '' }}</option>@endforeach</select></label><p id="amend-delivery-feedback" role="status">Changing the service or destination loads a new suggested charge.</p></div>
@endif
<input type="hidden" name="tax_mode" value="recalculate">
<div class="form-group col-md-4"><label>Total tax · CAD<input class="form-control" type="number" data-number-display="decimal" min="0" step=".01" name="tax" readonly value="{{ old('tax',number_format(($order->tax_cents??0)/100,2,'.','')) }}" required></label></div>
</div>
@include('partials.delivery-schedule',['scheduleSavedAt'=>$order->delivery_scheduled_at,'schedulePrefix'=>'amend','scheduleFulfillment'=>'#order-amend-form [data-order-fulfillment]','scheduleInitialFulfillment'=>$order->fulfillment])
<div class="order-live-totals mb-3" aria-live="polite" aria-atomic="true">
<h3>Order total preview</h3>
@if($order->order_discount_bps)<p>Order discount ({{ $order->order_discount_bps/100 }}%) <strong data-total="order-discount">—</strong></p>@endif
<p>Product subtotal <strong data-total="subtotal">—</strong></p>
<p><span data-fulfillment-total-label>Delivery charge</span> <strong data-total="delivery">—</strong></p>
<p>Product tax <strong data-total="product-tax">—</strong></p>
<p data-amend-delivery-tax>Delivery tax <strong data-total="delivery-tax">—</strong></p>
<p data-amend-delivery-total>Delivery incl. tax <strong data-total="delivery-total">—</strong></p>
<p class="h4">Grand total <strong data-total="grand">—</strong></p>
@if($order->refund_credit_cents)<p>Existing sales credits <strong>CAD {{ number_format($order->refund_credit_cents/100,2) }}</strong></p>@endif
<p>Received (after refunds) <strong data-total="received">—</strong></p>
<p><span data-balance-label>{{ $order->balance_cents < 0 ? 'Refund due' : 'Amount due' }}</span> <strong data-total="balance">—</strong></p>
<small data-preview-note>Preview only. Save Order Changes to apply.</small>
</div>
<label class="d-block">Reason for change<textarea class="form-control" name="reason" maxlength="1000" required>{{ old('reason') }}</textarea></label><p>@if($order->isFulfilled())This saves a correction to a delivered order. Payments remain recorded separately; return any refund due using the Refund option.@else Changing an order already in packing or ready for dispatch returns it to admin review. Send it back to warehouse after resolving the changes.@endif</p><button class="btn btn-primary">Save Order Changes</button>
</form></div>
<script src="{{ asset('admin-assets/order-amend.js') }}?v={{ filemtime(public_path('admin-assets/order-amend.js')) }}"></script>
<script src="{{ asset('assets/js/delivery-schedule.js') }}?v={{ filemtime(public_path('assets/js/delivery-schedule.js')) }}"></script>
@if($order->delivery_service || \App\Models\GeneralSetting::findOrFail(1)->matrix_delivery_enabled)
<script src="{{ asset('admin-assets/order-delivery.js') }}?v={{ filemtime(public_path('admin-assets/order-delivery.js')) }}"></script>
@endif
@else
@include('partials.order-lines')
@endif
