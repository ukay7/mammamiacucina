<div class="report-kpis">
@foreach($cash?['transactions'=>'Transactions','received'=>'Received','refunded'=>'Refunded','reversed'=>'Reversed','adjustments'=>'Method adjustments','net'=>'Net collected']:['orders'=>'Orders','value'=>'Original order value','credits'=>'Credit notes','adjusted_value'=>'Adjusted order value','received'=>'Net received','due'=>'Amount due','refund_due'=>'Refund due'] as $key=>$label)
<div class="report-kpi"><span>{{ $label }}</span><strong>{{ in_array($key,['orders','transactions'])?$summary[$key]:$money($summary[$key]) }}</strong><small>{{ in_array($key,['orders','transactions'])?'Matching filters':'CAD' }}</small></div>
@endforeach
</div>
