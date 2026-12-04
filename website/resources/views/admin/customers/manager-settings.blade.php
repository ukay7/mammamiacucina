<h3>Manager Settings</h3>
<form method="post" action="{{ route('admin.customers.terms',$customer) }}">@csrf
<input type="hidden" name="revision" value="{{ $customer->commercial_revision }}">
<div class="row">
@foreach(['credit_limit'=>['Credit Limit (CAD)',$customer->credit_limit_cents/100],'overage'=>['Allowed Overage Amount (CAD)',$customer->overage_cents/100]] as $key=>$field)
<div class="col-md-6 mb-3"><label for="manager-{{ $key }}">{{ $field[0] }}</label><input id="manager-{{ $key }}" name="{{ $key }}" class="form-control" type="number" min="0" max="9999999" step="0.01" required value="{{ old($key,$field[1]) }}"></div>@endforeach
<div class="col-md-6 mb-3"><label for="manager-policy">When Limit Is Exceeded</label><select id="manager-policy" class="form-control" name="credit_policy">@foreach(['block'=>'Block Credit Order','warn'=>'Allow with Warning'] as $v=>$label)<option value="{{ $v }}" @selected(old('credit_policy',$customer->credit_policy)===$v)>{{ $label }}</option>@endforeach</select></div>
<div class="col-md-6 mb-3"><label for="manager-cheque">Cheque Payment Terms</label><select id="manager-cheque" class="form-control" name="cheque_days">@foreach([7,10,15] as $days)<option value="{{ $days }}" @selected((int)old('cheque_days',$customer->cheque_days)===$days)>{{ $days }} days</option>@endforeach</select></div>
<div class="col-md-6 mb-3">
    <label for="manager-invoice-terms">Invoice payment terms (days)</label>
    <input id="manager-invoice-terms" class="form-control" name="invoice_term_days" type="number" min="0" max="365" step="1" value="{{ old('invoice_term_days', $customer->invoice_term_days) }}" aria-describedby="manager-invoice-terms-help">
    <small id="manager-invoice-terms-help" class="form-text text-muted">Applies to new invoices without a recorded cheque due date. Leave blank to age from the issue date.</small>
</div>
</div><p>Credit allowance is the limit plus overage. A zero credit limit disables customer credit. Blocking credit does not block cash or card payments.</p>
<div class="row">@foreach(['website'=>'Website','pos'=>'Order Processing'] as $source=>$label)<fieldset class="col-md-6 mb-3"><legend class="h5">{{ $label }} Payment Methods</legend>@foreach(\App\Services\CustomerTerms::METHODS as $method=>$name)<div class="custom-control custom-checkbox mb-2"><input type="hidden" name="permissions[{{ $source }}][{{ $method }}]" value="0"><input class="custom-control-input" type="checkbox" id="method-{{ $source }}-{{ $method }}" name="permissions[{{ $source }}][{{ $method }}]" value="1" @checked(old('permissions.'.$source.'.'.$method,$customer->payment_permissions[$source][$method]??true))><label class="custom-control-label" for="method-{{ $source }}-{{ $method }}">{{ $name }}</label></div>@endforeach</fieldset>@endforeach</div>
<p class="text-muted">Order Processing card payments remain unavailable until enabled system-wide.</p><button class="btn btn-primary">Save Settings</button></form>
