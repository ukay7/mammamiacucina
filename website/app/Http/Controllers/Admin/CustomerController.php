<?php
namespace App\Http\Controllers\Admin;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Services\AdminNavigation;
use Illuminate\Http\Request;
class CustomerController extends Controller {
 public function create(){return view('admin.customers.create');}
 public function store(Request $r){
  $r->merge(['email'=>strtolower(trim((string)$r->input('email')))]);
  $d=$r->validate(['name'=>'required|string|max:100','email'=>'required|email|max:255|unique:users,email|unique:customers,email','password'=>'required|string|min:10|confirmed','account_type'=>'required|in:individual,business','phone'=>'nullable|string|max:40','address'=>'nullable|string|max:255','city'=>'nullable|string|max:100','province'=>'nullable|string|max:100','postal_code'=>'nullable|string|max:30','country'=>'nullable|string|max:100','website'=>'nullable|url:http,https|max:255'] + \App\Services\BusinessDetails::rules($r->input('account_type')==='business'));
  $customer=\Illuminate\Support\Facades\DB::transaction(function()use($d){
   $user=new \App\Models\User;
   $user->forceFill(\Illuminate\Support\Arr::only($d,['name','email','password','phone','account_type'])+['is_active'=>true,'email_verified_at'=>now()])->save();
   $customer=$user->customerRecord();
   $customer->update(\Illuminate\Support\Arr::only($d,array_merge(['address','city','province','postal_code','country','website'],\App\Services\BusinessDetails::FIELDS)));
   return $customer;
  });
  if(\App\Models\SmtpSetting::find(1)?->ready()){
   try{app(\App\Services\CustomerEmails::class)->sendAccountInvitation($customer->user);}
   catch(\Throwable $e){return redirect()->route('admin.customers.show',$customer)->withErrors(['email'=>'Customer created. The welcome email could not be sent. The customer can sign in with their account password.']);}
  }
  return redirect()->route('admin.customers.show',$customer)->with('status',$customer->user->businessApprovalPending()?'Business customer created and awaiting approval.':'Customer created. Login uses the email and password you entered.');
 }
 public function suggestions(Request $request)
 {
     $term = trim($request->validate(['q' => 'required|string|max:150'])['q']);
     $digits = ltrim($term, '#');
     $customers = Customer::query()->where(function ($query) use ($term, $digits) {
         if (ctype_digit($digits)) {
             $query->where('id', $digits);
         } else {
             $query->where('business_name', 'like', '%'.$term.'%')->orWhere('name', 'like', '%'.$term.'%');
         }
     })->orderBy('business_name')->orderBy('name')->orderBy('id')->limit(8)->get(['id', 'name', 'business_name']);
     return response()->json($customers->map(fn ($c) => [
         'label' => ($c->business_name ?: $c->name).' #'.$c->id,
         'group' => 'Customer profile', 'href' => route('admin.customers.show', $c),
     ]));
 }
 public function index(Request $request,\App\Services\CustomerColumns $columns){
  $columnLabels=$columns->labels();$selectedColumns=$columns->selected($request);
  $query=$this->listingQuery($request);
  $customers=$query->paginate((int)($request->input('per_page')?:25))->withQueryString();
  $customers->getCollection()->loadCount('orders')->loadMax('orders','ordered_at');
  $search=trim((string)$request->input('search',''));
  return view('admin.customers.index',compact('customers','search','columnLabels','selectedColumns'));
 }
 public function businessRequests(Request $request){
  $businessRequests=$this->listingQuery($request)->whereHas('user',fn($q)=>$q->where('account_type','business')->whereNull('business_approved_at'))
   ->paginate((int)($request->input('per_page')?:25))->withQueryString();
  $search=trim((string)$request->input('search',''));
  return view('admin.customers.approvals',compact('businessRequests','search'));
 }
 private function listingQuery(Request $request){
  $request->validate(['search'=>'nullable|string|max:200','account_type'=>'nullable|in:individual,business','active'=>'nullable|in:0,1','verified'=>'nullable|in:0,1','approval'=>'nullable|in:pending,approved','per_page'=>'nullable|in:10,25,50,100','sort'=>'nullable|in:id,name,email,created_at','direction'=>'nullable|in:asc,desc']);
  $search=trim((string)$request->input('search',''));
  $query=Customer::with('user');
  if($search!=='') $query->where(function($q)use($search){
   if(ctype_digit(ltrim($search,'#'))) $q->orWhere('id',ltrim($search,'#'));
   foreach(['name','email','alternate_email','phone','business_name','business_bin','business_email','business_phone','city','postal_code'] as $field) $q->orWhere($field,'like','%'.$search.'%');
  });
  if($request->filled('account_type')) $query->whereHas('user',fn($q)=>$q->where('account_type',$request->input('account_type')));
  if($request->filled('active')) $query->whereHas('user',fn($q)=>$q->where('is_active',(int)$request->input('active')));
  if($request->filled('verified')) $query->whereHas('user',fn($q)=>$request->input('verified')==='1'?$q->whereNotNull('email_verified_at'):$q->whereNull('email_verified_at'));
  if($request->filled('approval')) $query->whereHas('user',fn($q)=>$q->where('account_type','business')->when($request->input('approval')==='approved',fn($q)=>$q->whereNotNull('business_approved_at'),fn($q)=>$q->whereNull('business_approved_at')));
  $sort=$request->input('sort')?:'id';$direction=$request->input('direction')?:'desc';
  $query->orderBy($sort,$direction);
  if($sort!=='id')$query->orderBy('id',$direction);
  return $query;
 }
 public function approveBusiness(Customer $customer){
  \Illuminate\Support\Facades\DB::transaction(function()use($customer){
   $user=\App\Models\User::whereKey($customer->user_id)->lockForUpdate()->firstOrFail();
   abort_unless($user->account_type==='business',404);
   if(!$user->is_active)throw \Illuminate\Validation\ValidationException::withMessages(['business'=>'Activate the customer before approving the business account.']);
   \Illuminate\Support\Facades\Validator::make($customer->fresh()->toArray(),\App\Services\BusinessDetails::rules(true))->validate();
   if(!$user->business_approved_at)$user->forceFill(['business_approved_at'=>now(),'business_approved_by'=>auth()->id()])->save();
  });
  return back()->with('status',$customer->user->email_verified_at?'Business account approved. Business pricing and dashboard access are available.':'Business account approved. The customer still needs to verify their email.');
 }
 public function show(Request $request, Customer $customer){
  $customer->load('user')->loadCount('orders');
  $orders=$customer->orders()->orderByDesc('ordered_at')->orderByDesc('id')->paginate(20);
  request()->validate(['invoice_search'=>'nullable|string|max:100','payment_search'=>'nullable|string|max:100','payment_method'=>'nullable|in:cash,cheque,etransfer,card,credit,paypal']);
  $invoiceSearch=trim((string)request('invoice_search'));$paymentSearch=trim((string)request('payment_search'));
  $invoices=\App\Models\CustomerInvoice::with(['order.payment','order.settlements'])->whereHas('order',fn($q)=>$q->where('customer_id',$customer->id))->when($invoiceSearch,fn($q)=>$q->where(fn($q)=>$q->where('number',str_ireplace('INV-','',$invoiceSearch))->orWhereHas('order',fn($o)=>$o->where('number','like','%'.$invoiceSearch.'%')->orWhere('id',$invoiceSearch))))->latest('number')->paginate(20,['*'],'invoices_page');
  $paymentOrders=$customer->orders()->with(['payment','settlements.author','settlements.receiptLine.receipt'])->when($paymentSearch,fn($q)=>$q->where(fn($q)=>$q->where('number','like','%'.$paymentSearch.'%')->orWhere('id',$paymentSearch)))->when(request('payment_method'),fn($q)=>$q->where(fn($q)=>$q->where('payment_method',request('payment_method'))->orWhereHas('settlements',fn($s)=>$s->where('method',request('payment_method')))))->orderByDesc('ordered_at')->orderByDesc('id')->paginate(20,['*'],'payments_page');
  $balances=app(\App\Services\CustomerInvoicing::class)->balances($customer);
  $latestOrder=$customer->orders()->orderByDesc('ordered_at')->orderByDesc('id')->first();
  $notes=\App\Models\CustomerNote::with('author')->where('customer_id',$customer->id)->latest('id')->paginate(8,['*'],'notes_page')->withQueryString();
  $accountReceipts=auth()->user()->isSuper()?\App\Models\CustomerReceipt::with('lines','author')->where('customer_id',$customer->id)->latest('id')->paginate(10,['*'],'receipts_page')->withQueryString():null;
  $documents=app(\App\Services\CustomerDocuments::class)->listing($customer,auth()->user(),request());
  $accountRefunds=auth()->user()->isSuper()?\App\Models\CustomerRefund::summary()->with('lines','order:id,number','author')->where('customer_id',$customer->id)->latest('id')->paginate(10,['*'],'refunds_page')->withQueryString():null;
  $aging=app(\App\Services\ReceivableAging::class)->report($customer->id);
  $balances['receivables']=$aging['totals']['total'];
  $viewer = $request->user();
  $canManageQuotations = $viewer->hasAdminPermission('quotations.manage');
  $canViewQuotations = ($canManageQuotations || $viewer->hasAdminPermission('quotations.view'))
      && AdminNavigation::allowed($viewer, AdminNavigation::nodes()['access.admin.quotations.index']);
  $quotations = $canViewQuotations
      ? $customer->quotations()->latest('id')->paginate(20, ['id', 'created_at', 'due_date', 'total_cents'], 'quotations_page')
      : null;
  $activeTab = $canViewQuotations && $request->query('tab') === 'quotations' ? 'quotations' : 'details';

  return view('admin.customers.show',compact('customer','orders','latestOrder','notes','invoices','paymentOrders','balances','accountReceipts','accountRefunds','documents','aging','quotations','canManageQuotations','activeTab'));
 }
 public function storeNote(Request $request,Customer $customer){
  $data=$request->validate(['body'=>'required|string|max:5000']);
  \App\Models\CustomerNote::create(['customer_id'=>$customer->id,'user_id'=>$request->user()->id,'body'=>$data['body']]);
  return redirect()->route('admin.customers.show',$customer)->with('status','Customer note added.');
 }
 public function edit(Customer $customer){$documents=app(\App\Services\CustomerDocuments::class)->listing($customer,auth()->user(),request());return view('admin.customers.edit',compact('customer','documents'));}
 public function update(Request $r,Customer $customer){
  $d=$r->validate(['name'=>'required|string|max:100','alternate_email'=>'sometimes|nullable|email:filter|max:255','phone'=>'nullable|string|max:40','address'=>'nullable|string|max:255','city'=>'nullable|string|max:100','province'=>'nullable|string|max:100','postal_code'=>'nullable|string|max:30','country'=>'nullable|string|max:100','website'=>'nullable|url:http,https|max:255'] + \App\Services\BusinessDetails::rules($customer->account_type==='business'));
  $d += $r->validate(['tier'=>['sometimes','required',\Illuminate\Validation\Rule::in(array_keys(Customer::TIERS))]]);
  \Illuminate\Support\Facades\DB::transaction(function()use($customer,$d){
   $customer->user->forceFill(\Illuminate\Support\Arr::only($d,['name','phone']))->save();
   $customer->update(\Illuminate\Support\Arr::only($d,array_merge(['tier','alternate_email','address','city','province','postal_code','country','website'],\App\Services\BusinessDetails::FIELDS)));
  });
  return back()->with('status','Customer details updated.');
 }
 public function password(Request $r,Customer $customer){
  $d=$r->validate(['password'=>'required|string|min:10|confirmed']);
  \Illuminate\Support\Facades\DB::transaction(function()use($customer,$d){
   $customer->user->forceFill(['password'=>$d['password'],'remember_token'=>\Illuminate\Support\Str::random(60)])->save();
   \Illuminate\Support\Facades\Password::deleteToken($customer->user);
  });
  return back()->with('status','Customer password updated. Email verification is still required if not already verified.');
 }
 public function verifyEmail(Request $r,Customer $customer){
  $d=$r->validate(['reason'=>'required|string|min:5|max:500']);
  \Illuminate\Support\Facades\DB::transaction(function()use($r,$customer,$d){
   $user=\App\Models\User::whereKey($customer->user_id)->lockForUpdate()->firstOrFail();
   abort_unless($user->isCustomer() && $user->is_active,422,'Only active customers can be manually verified.');
   if($user->email_verified_at)return;
   $user->forceFill(['email_verified_at'=>now()])->save();
   \Illuminate\Support\Facades\DB::table('customer_email_verifications')->insert(['user_id'=>$user->id,'verified_by'=>$r->user()->id,'reason'=>$d['reason'],'created_at'=>now()]);
  });
  return back()->with('status','Customer email manually verified. Business approval, if required, remains separate.');
 }
 public function active(Request $r,Customer $customer){
  $d=$r->validate(['is_active'=>'required|boolean']);
  $customer->user->forceFill(['is_active'=>(bool)$d['is_active'],'remember_token'=>\Illuminate\Support\Str::random(60)])->save();
  return back()->with('status',$d['is_active']?'Customer account activated.':'Customer account deactivated. Login and account access are blocked.');
 }
 public function resend(Customer $customer){
  $user=$customer->user;
  if(!$user->is_active)return back()->withErrors(['customer'=>'Activate this customer before sending verification.']);
  if($user->email_verified_at)return back()->with('status','This email is already verified.');
  $url=\Illuminate\Support\Facades\URL::temporarySignedRoute('customer.invite',now()->addDays(2),['user'=>$user->id,'hash'=>sha1($user->email)]);
  app(\App\Services\OutgoingEmail::class)->template('admin_verification',$user->email,['verification_url'=>$url,'expires_minutes'=>2880],$user);
  return back()->with('status','Verification email sent.');
 }
}
