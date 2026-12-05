<?php
namespace App\Services;
use App\Models\{GeneralSetting,Order,OrderSettlement};
use Illuminate\Support\Facades\Storage;
class DocumentTheme {
 private function paymentReferences(Order $order):array {
  $payment=$order->payment;
  if(!$payment)return [];
  $provider=match($payment->provider){'helcim'=>'Helcim','stripe'=>'Stripe','paypal'=>'PayPal',default=>null};
  if(!$provider)return [];
  // Only customer-facing references, never checkout tokens, URLs or gateway credentials.
  $references=['Payment provider'=>$provider.($payment->mode==='sandbox'?' (test)':'')];
  if($payment->provider==='helcim' && $payment->provider_order_id)$references['Helcim invoice reference']=$payment->provider_order_id;
  if($payment->transaction_id)$references['Transaction reference']=$payment->transaction_id;
  return $references;
 }
 private function deliveryDetails(array $order):string {
  if(($order['fulfillment']??null)==='pickup')return 'Pick up'.(!empty($order['pickup_address'])?': '.$order['pickup_address']:'');
  $lines=['Delivery: '.implode(', ',array_filter(array_map(fn($field)=>$order[$field]??null,['address','city','province','postal_code','country'])))];
  if(!empty($order['delivery_scheduled_at']))$lines[]='Delivery date & time: '.\App\Support\BusinessTime::format($order['delivery_scheduled_at'],'D, d M Y, g:i A T').' (Toronto)';
  $route=[];
  $service=$order['delivery_service_name']??null;
  if(!$service && !empty($order['delivery_service']))$service=ucwords(str_replace('_',' ',$order['delivery_service']));
  if($service)$route[]='Courier: '.$service;
  foreach(['from'=>'From','to'=>'To'] as $direction=>$label){
   $postal=$order['delivery_'.$direction.'_postal']??null;
   $zone=$order['delivery_'.$direction.'_zone']??null;
   if($direction==='to' && ($service || $zone!==null))$postal=$postal?:($order['postal_code']??null);
   if($postal || $zone!==null)$route[]=$label.': '.trim(($postal??'').($zone!==null?' (Zone '.$zone.')':''));
  }
  if(isset($order['delivery_rate_cents']))$route[]='Saved route rate: CAD '.number_format($order['delivery_rate_cents']/100,2);
  if($route)$lines[]=implode(' | ',$route);
  return implode("\n",$lines);
 }
 public function dateLabel(string $date):string {
  $date=trim($date);
  if($date==='')return $date;
  // Legacy saved document strings may explicitly carry UTC. Convert their instant on rendering.
  return \Illuminate\Support\Carbon::parse($date,\App\Support\BusinessTime::zone())->setTimezone(\App\Support\BusinessTime::zone())->format(preg_match('/\d{1,2}:\d{2}/',$date)?'l, d M Y H:i T':'l, d M Y');
 }
 public function brand():array {
  $s=GeneralSetting::find(1);$path=$s?->logo_path?Storage::disk('local')->path($s->logo_path):public_path('logo.png');
  if(!is_file($path))$path=public_path('logo.png');
  $logo=null;
  if(is_file($path)) {
   $cache=storage_path('framework/cache/document-logo-'.sha1_file($path).'.jpg');
   if(is_file($cache)) {$path=$cache;}
   $bytes=file_get_contents($path);$mime=mime_content_type($path);
   $previousLimit=ini_get('memory_limit');
   if(!is_file($cache) && extension_loaded('gd')) ini_set('memory_limit','512M');
   if(!is_file($cache) && extension_loaded('gd') && ($source=@imagecreatefromstring($bytes))) {
    $w=imagesx($source);$h=imagesy($source);$scale=min(1,240/max($w,$h));$small=imagecreatetruecolor(max(1,(int)round($w*$scale)),max(1,(int)round($h*$scale)));
    imagefill($small,0,0,imagecolorallocate($small,255,255,255));imagecopyresampled($small,$source,0,0,0,0,imagesx($small),imagesy($small),$w,$h);
    ob_start();imagejpeg($small,null,90);$bytes=ob_get_clean();$mime='image/jpeg';imagedestroy($source);imagedestroy($small);unset($source,$small);file_put_contents($cache,$bytes,LOCK_EX);
   }
   ini_set('memory_limit',$previousLimit);
   $logo='data:'.$mime.';base64,'.base64_encode($bytes);
  }
  // Document addresses are separate from checkout pickup instructions.
  $warehouse=$s && array_key_exists('document_warehouse_address',$s->getAttributes())?$s->document_warehouse_address:$s?->pickup_address;
  return ['name'=>$s?->document_company_name?:GeneralSetting::DOCUMENT_COMPANY_NAME,'logo'=>$logo,
   'address'=>$warehouse,'mailing_address'=>$s?->mailing_address,'warehouse_address'=>$warehouse,
   'email'=>$s?->email,'phone'=>$s?->phone,'registration'=>$s?->business_number,'tax_number'=>$s?->gst_hst_number??$s?->tax_number];
 }
 public function invoice(\App\Models\CustomerInvoice $invoice): array
 {
  $order = $invoice->order;
  $issuedFulfillment = data_get($invoice->snapshot, 'order.fulfillment', $order->fulfillment);
  $changedToDelivery = $issuedFulfillment === 'pickup' && $order->fulfillment === 'delivery';
  $additionalDeliveryCents = $changedToDelivery && $order->final_total_cents !== null
   ? max(0, (int)$order->delivery_cents - (int)data_get($invoice->snapshot, 'order.delivery_cents'))
   : 0;
  $doc = $this->order($order, $invoice, additionalDeliveryCents: $additionalDeliveryCents);
  if ($changedToDelivery) {
   $doc['current_delivery'] = $this->deliveryDetails(
    $order->only(['fulfillment', 'address', 'city', 'province', 'postal_code', 'country', 'delivery_scheduled_at'])
   );
   if (!$order->delivery_scheduled_at) {
    $doc['current_delivery'] .= "\nDelivery date & time: To be confirmed";
   }
  }
  $aging = app(ReceivableAging::class);
  $balance = $aging->report($order->customer_id, $order->customer_id ? null : $invoice->id)['totals'];
  $money = fn ($cents) => '$'.number_format($cents / 100, 2);
  $doc['summary'] = [
   'Total Due' => $money($aging->invoiceBalance($invoice)),
   'Current Balance Owing' => $money($balance['total']),
  ];
  foreach (ReceivableAging::BUCKETS as $bucket => $label) {
   if ($bucket !== 'current') {
    $doc['summary'][$label] = $money($balance[$bucket]);
   }
  }
  $doc['invoice_due_date'] = $invoice->paymentDueDate();
  $doc['invoice_fulfillment'] = $issuedFulfillment;
  if ($order->payment_method === 'cheque') {
   $doc['instructions'] = 'Cheque payment is confirmed only after admin clearance.';
  }
  $doc['invoice_payment_methods'] = $this->remittance($doc['brand']);

  return $doc;
 }

 public function remittance(array $brand): array
 {
  $settings = GeneralSetting::find(1) ?? new GeneralSetting;

  return [
   'eft' => array_filter([
    'transit' => $settings->invoice_eft_transit,
    'institution' => $settings->invoice_eft_institution,
    'account' => $settings->invoice_eft_account,
   ], fn ($value) => $value !== null),
   'etransfer' => $settings->eTransferEmail(),
   'cheque' => $brand['mailing_address'],
  ];
 }

 public function usesRevisedFinancialLayout(): bool
 {
  return GeneralSetting::find(1)?->financial_document_layout === 'compact';
 }

 private function taxLabel(array $order): string
 {
  $rate = $order['tax_basis_points'] ?? null;
  $tax = (int) ($order['tax_cents'] ?? 0) - (int) ($order['delivery_tax_cents'] ?? 0);
  // An older snapshot or a manual override can have an amount without a matching rate.
  if (!$rate || $tax <= 0 || intdiv((int) ($order['subtotal_cents'] ?? 0) * (int) $rate + 5000, 10000) !== $tax) {
   return 'GST/HST';
  }

  $percent = rtrim(rtrim(number_format($rate / 100, 2, '.', ''), '0'), '.');
  return ((int) $rate === 1300 ? 'HST' : 'GST/HST').' ('.$percent.'%)';
 }

 public function receiptPaymentFields(Order $order, ?OrderSettlement $receipt = null, ?int $amountCents = null): array
 {
  $method = $receipt?->method ?? ($order->original_payment_method ?: $order->payment_method);
  $label = CustomerTerms::METHODS[$method] ?? ($method === 'paypal' ? 'PayPal' : ucfirst($method ?: 'Unspecified'));
  $amount = $amountCents ?? $receipt?->amount_cents ?? $order->collected_cents;

  return [
   'invoice_reference' => $order->invoice?->label,
   'payment_amount' => '$'.number_format($amount / 100, 2),
   'receipt_payment_method' => $label,
  ];
 }

 public function initialPaymentReceipt(Order $order): array
 {
  $doc = $this->receiptPaymentFields($order) + $this->order($order, $order->revisions()->exists() ? $order->invoice : null);
  $doc['title'] = 'Payment Receipt';
  $doc['number'] = 'PAY-'.$order->number;
  $doc['date'] = \App\Support\BusinessTime::format($order->paid_at ?? $order->payment?->paid_at ?? $order->ordered_at ?? $order->created_at);
  $doc['totals'] = ['This payment' => $doc['payment_amount']] + $doc['totals'];
  $doc['payment'] = $doc['receipt_payment_method'].' / Original recorded collection';
  $doc['notice'] .= ' Original receipt retained. Any subsequent payment corrections or reversals are recorded separately; balances shown are current.';

  return $doc;
 }

 public function order(Order $order,?\App\Models\CustomerInvoice $invoice=null,?OrderSettlement $receipt=null,int $additionalDeliveryCents=0,bool $asConfirmation=false):array {
  $order->loadMissing('items','customer','payment','settlements');$money=fn($n)=>$n===null?'To be confirmed':'$'.number_format($n/100,2);
  $snapshot=$invoice?->snapshot;$o=$snapshot['order']??$order->getAttributes();$items=$snapshot['items']??$order->items->toArray();$c=$order->customer;
  $images=app(DocumentProductImages::class)->forItems($items);
  $isReceipt=$receipt || (!$asConfirmation && $order->source==='pos' && $order->collected_cents>0 && !$invoice);
  $title=$invoice?'Invoice':($isReceipt?($receipt?->amount_cents<0?'Refund Receipt':'Payment Receipt'):'Order Confirmation');
  $adjustment=$receipt && in_array($receipt->kind,['reversal','bounced_cheque','correction_debit','correction_credit'],true);
  if($adjustment)$title=in_array($receipt->kind,['reversal','bounced_cheque'],true)?'Payment Reversal':'Payment Correction';
  $number=$invoice?->label??($receipt?'RCPT-'.$receipt->id:$order->number);
  $summary=['This document'=>$money($invoice?->total_cents??($receipt?->amount_cents??$order->final_total_cents)),'Net received on order'=>$money($order->net_received_cents),'Order balance due'=>$money(max(0,$order->balance_cents))];
  if($c){$b=app(CustomerInvoicing::class)->balances($c);$summary=['Other open order balances'=>$money(max(0,$b['pending']-max(0,$order->balance_cents)))]+$summary+['Current account outstanding'=>$money($b['pending']),'Credit allowance'=>$money($b['allowance']),'Available credit'=>$money($b['available'])];}
  $instructions=match($order->payment_method){'credit'=>'Customer credit: the outstanding balance remains payable until payment is recorded.','cheque'=>'Cheque payment is confirmed only after admin clearance.'.($order->cheque_due_date?' Due date: '.$order->cheque_due_date.'.':''),'etransfer'=>'Include the order number with your transfer. Uploaded proof does not confirm payment until verified.',default=>'Keep the order number as your payment reference. Any outstanding balance remains payable.'};
  $charges=['Product subtotal'=>$money($o['subtotal_cents']),'Delivery'=>$money($o['delivery_cents'])]
   +array_map($money, Order::taxBreakdownFor($o));
  if (isset($o['delivery_tax_cents'], $o['delivery_tax_basis_points']) && $o['delivery_cents'] > 0) {
   $charges['Delivery incl. tax'] = $money($o['delivery_cents'] + $o['delivery_tax_cents']);
  }
  $totals=$charges+['Total CAD'=>$money($invoice?->total_cents??$order->final_total_cents),'Net received'=>$money($order->net_received_cents),'Balance due'=>$money(max(0,$order->balance_cents))];
  if($receipt)$totals=[($adjustment?'This correction / reversal':'This payment')=>$money(abs($receipt->amount_cents))]+$totals;
  if($order->balance_cents<0)$totals['Refund due']=$money(-$order->balance_cents);
  if($order->refund_credit_cents){
   $totals=$charges+['Original document total CAD'=>$money($invoice?->total_cents??$order->final_total_cents),'Current credit notes'=>'-'.$money($order->refund_credit_cents),'Current adjusted order amount'=>$money($order->adjusted_total_cents),'Net received'=>$money($order->net_received_cents),'Current balance due'=>$money(max(0,$order->balance_cents))];
   if($order->balance_cents<0)$totals['Current refund due']=$money(-$order->balance_cents);
  }
  if($invoice && ($order->final_total_cents !== $invoice->total_cents || $additionalDeliveryCents > 0)){
   $change = $order->final_total_cents - $invoice->total_cents;
   $adjustments = ['Subsequent order adjustment' => $money($change)];
   if ($additionalDeliveryCents > 0) {
    $adjustments = ['Additional delivery charge' => $money($additionalDeliveryCents)];
    $additionalDeliveryTax = max(0, (int) $order->delivery_tax_cents - (int) ($o['delivery_tax_cents'] ?? 0));
    if ($additionalDeliveryTax > 0) {
     $adjustments['Additional delivery tax'] = $money($additionalDeliveryTax);
     $adjustments['Additional delivery incl. tax'] = $money($additionalDeliveryCents + $additionalDeliveryTax);
    }
    $otherChange = $change - $additionalDeliveryCents - $additionalDeliveryTax;
    if ($otherChange !== 0) {
     $adjustments['Other order adjustments'] = ($otherChange < 0 ? '-' : '').$money(abs($otherChange));
    }
   }
   $creditRows = $additionalDeliveryCents === 0 || $order->refund_credit_cents ? [
    'Current credit notes' => '-'.$money($order->refund_credit_cents),
    'Current adjusted order amount' => $money($order->adjusted_total_cents),
   ] : [];
   $totals = $charges + [
    'Original invoice total CAD' => $money($invoice->total_cents),
   ] + $adjustments + [
    'Current order total CAD' => $money($order->final_total_cents),
   ] + $creditRows + [
    'Net received' => $money($order->net_received_cents),
    'Current balance due' => $money(max(0,$order->balance_cents)),
   ];
   if($order->balance_cents<0)$totals['Current refund due']=$money(-$order->balance_cents);
  }
  $billing=array_filter([$c?->business_name?:trim(($o['first_name']??'').' '.($o['last_name']??'')),$c?'Customer account #'.$c->id:null,$c?->address?:($o['address']??null),implode(', ',array_filter([$c?->city?:($o['city']??null),$c?->province?:($o['province']??null),$c?->postal_code?:($o['postal_code']??null)])),$o['email']??null,$o['phone']??null]);
  $paymentFields = $title === 'Payment Receipt' ? $this->receiptPaymentFields($order, $receipt) : [];
  return $paymentFields + ['tax_label'=>$this->taxLabel($o),'brand'=>$this->brand(),'title'=>$title,'number'=>$number,'balance_date'=>\App\Support\BusinessTime::format(now()),'date'=>\App\Support\BusinessTime::format($invoice?->issued_at??$receipt?->created_at??$order->ordered_at),'order_number'=>$order->number,'billing'=>$billing,'business_customer'=>$c?->account_type==='business','summary'=>$summary,'items'=>collect($items)->map(fn($i,$index)=>['image'=>$images[$index]??null,'code'=>$i['qr_code']?:$i['product_code'],'name'=>$i['name'],'quantity'=>$i['quantity'],'original'=>($i['discount_bps']??0)?$money($i['original_unit_cents']):null,'unit'=>$money($i['unit_cents']),'total'=>$money($i['line_cents']),'discount'=>($i['discount_bps']??0)?($i['discount_bps']/100).'% admin special discount':null])->all(),'totals'=>$totals,'instructions'=>$instructions,'payment_references'=>$receipt?[]:$this->paymentReferences($order),'payment'=>$receipt?((CustomerTerms::METHODS[$receipt->method]??ucfirst($receipt->method)).' / '.$receipt->entry_label.' / Reference: '.($receipt->reference?:'Cash')):$order->payment_label.' / '.$order->payment_status_label,'delivery'=>$this->deliveryDetails($o),'notes'=>$receipt?$receipt->note:$order->notes,'notice'=>($adjustment?'This records a payment correction or reversal only. No customer refund or new collection was made. ': '').($invoice?'Invoice amounts are fixed at issuance. Account and payment balances below are current.':'An unpaid or pending order is not proof of payment.').($order->status==='cancelled'?' Order cancelled. No further payment due.':'').($invoice && $order->final_total_cents!==null && $order->final_total_cents!=$invoice->total_cents?' Subsequent order adjustment: '.$money($order->final_total_cents-$invoice->total_cents).'.':''),'discount'=>$o['order_discount_cents']?'Additional order discount: '.$money($o['order_discount_cents']).' (included in product subtotal).':null];
 }
}
