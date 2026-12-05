<?php
namespace Tests\Feature;
use App\Models\{Order,OrderSettlement,Payment,Role,StaffNote,User,Product};
use App\Services\AdminDashboard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
class DashboardNotesTest extends TestCase {
 use RefreshDatabase;
 private function admin(): User {return User::factory()->create(['role_id'=>Role::where('is_super',true)->value('id'),'is_active'=>true]);}
 private function order(array $extra=[]): Order {return Order::create(array_merge(['checkout_token'=>(string)Str::uuid(),'number'=>'TEST-'.Str::random(8),'first_name'=>'Dashboard','last_name'=>'Customer','email'=>'dashboard@example.test','phone'=>'123','address'=>'Address','city'=>'Toronto','province'=>'ON','postal_code'=>'M4S','country'=>'Canada','subtotal_cents'=>10000,'delivery_cents'=>0,'tax_cents'=>0,'currency'=>'CAD','payment_method'=>'cash','payment_status'=>'unpaid','status'=>'warehouse_pending'], $extra));}
 public function test_notes_are_private_crud_escape_html_and_login_destination_is_lightweight(): void {
  $a=$this->admin();$b=$this->admin();$this->actingAs($a);
  $this->assertSame('admin.start',$a->accountRoute());
  $this->get('/admin')->assertRedirect(route('admin.start'));
  $data=['title'=>'Call supplier','body'=>'<script>alert(1)</script>','color'=>'sage','due_date'=>today()->subDay()->toDateString(),'pinned'=>1];
  $this->post(route('admin.notes.store'),$data)->assertSessionHasNoErrors();$note=StaffNote::firstOrFail();
  $this->get(route('admin.notes.index'))->assertOk()->assertSee('Call supplier')->assertSee('&lt;script&gt;',false)->assertDontSee('<script>alert(1)</script>',false)->assertViewHas('counts',fn($c)=>$c['overdue']===1);
  $this->actingAs($b)->get(route('admin.notes.index'))->assertOk()->assertDontSee('Call supplier');
  $this->put(route('admin.notes.update',$note),$data)->assertNotFound();$this->patch(route('admin.notes.complete',$note),['completed'=>1])->assertNotFound();$this->delete(route('admin.notes.destroy',$note))->assertNotFound();
  $this->actingAs($a)->put(route('admin.notes.update',$note),array_merge($data,['title'=>'Call complete']))->assertSessionHasNoErrors();
  $this->patch(route('admin.notes.complete',$note),['completed'=>1])->assertSessionHasNoErrors();
  $this->get(route('admin.notes.index'))->assertDontSee('Call complete');$this->get(route('admin.notes.index',['filter'=>'done']))->assertSee('Call complete');
  $this->patch(route('admin.notes.complete',$note),['completed'=>0]);$this->delete(route('admin.notes.destroy',$note));$this->assertDatabaseCount('staff_notes',0);
 }
 public function test_balances_match_order_ledger_including_refunds_cancellation_and_unknown_totals(): void {
  $a=$this->admin();$this->actingAs($a);
  $unpaid=$this->order();
  $credit=$this->order(['subtotal_cents'=>5000,'manual_collected_cents'=>10000,'payment_status'=>'paid']);
  OrderSettlement::create(['order_id'=>$credit->id,'user_id'=>$a->id,'amount_cents'=>-2000,'method'=>'cash','note'=>'Actual partial refund']);
  $cancelled=$this->order(['status'=>'cancelled','payment_status'=>'paid','manual_collected_cents'=>1000]);
  $unknown=$this->order(['tax_cents'=>null]);
  $gateway=$this->order(['payment_method'=>'card','payment_status'=>'paid','subtotal_cents'=>4000]);
  Payment::create(['order_id'=>$gateway->id,'reference'=>(string)Str::uuid(),'provider'=>'helcim','expires_at'=>now()->addHour(),'mode'=>'live','status'=>'paid','amount_cents'=>10000,'refunded_cents'=>5000,'currency'=>'CAD','paid_at'=>now()]);
  $sandbox=$this->order(['subtotal_cents'=>999999]);Payment::create(['order_id'=>$sandbox->id,'reference'=>(string)Str::uuid(),'provider'=>'helcim','expires_at'=>now()->addHour(),'mode'=>'sandbox','status'=>'pending','amount_cents'=>999999,'currency'=>'CAD']);
  $rows=app(AdminDashboard::class)->balances()->get()->keyBy('id');
  foreach([$unpaid,$credit,$cancelled,$gateway] as $o)$this->assertEquals($o->fresh()->balance_cents,$rows[$o->id]->balance_cents);
  $this->get(route('admin.dashboard.balances',['kind'=>'refunds']))->assertOk()->assertSee($credit->number)->assertDontSee($unpaid->number)->assertViewHas('total',5000);
  $this->get(route('admin.dashboard.balances',['kind'=>'dues']))->assertOk()->assertSee($unpaid->number)->assertDontSee($credit->number)->assertViewHas('total',10000);
  $this->assertNull($rows[$unknown->id]->balance_cents);$this->assertFalse($rows->has($sandbox->id));
  $this->get(route('admin.dashboard'))->assertOk()->assertDontSee('The bigger picture.')->assertViewHas('sales',fn($s)=>(int)$s['money']->due===10000 && (int)$s['money']->refunds===5000 && (int)$s['money']->unpriced===1);
 }
 public function test_dashboard_defaults_to_toronto_month_and_filters_an_inclusive_date_range(): void {
  $this->travelTo(\App\Support\BusinessTime::start('2026-12-05'));
  $this->actingAs($this->admin());
  $start = \App\Support\BusinessTime::start('2026-11-30');
  $this->order(['ordered_at'=>$start, 'subtotal_cents'=>2500]);
  $this->order(['ordered_at'=>$start->addHours(23), 'subtotal_cents'=>3000]);
  $this->order(['ordered_at'=>$start->addDay(), 'subtotal_cents'=>4500]);
  $this->get(route('admin.dashboard'))->assertOk()->assertSee('01 Dec 2026')->assertSee('31 Dec 2026')
   ->assertDontSee('How customers pay')->assertDontSee('overdue cheque payments')->assertDontSee('My Notes')
   ->assertViewHas('sales',fn($sales)=>$sales['orders']===1 && $sales['value']===4500);
  $this->get(route('admin.dashboard',['from'=>'2026-11-30','to'=>'2026-11-30']))->assertOk()
   ->assertViewHas('sales',fn($sales)=>$sales['orders']===2 && $sales['value']===5500 && $sales['trend']->count()===1);
  $this->get(route('admin.dashboard',['from'=>'2026-12-01','to'=>'2026-11-30']))->assertSessionHasErrors('to');
 }
 public function test_payment_lists_include_business_name_and_keep_individual_and_guest_balances(): void {
  $this->actingAs($this->admin());
  $business=User::factory()->create(['account_type'=>'business','role_id'=>Role::where('name','Customer')->value('id'),'is_active'=>true])->customerRecord();
  $business->update(['business_name'=>'Bakery & <Cafe>']);
  $businessOrder=$this->order(['customer_id'=>$business->id,'first_name'=>'Taylor','last_name'=>'Buyer']);
  $individual=User::factory()->create(['account_type'=>'individual','role_id'=>Role::where('name','Customer')->value('id'),'is_active'=>true])->customerRecord();
  $individual->update(['business_name'=>'Old business label']);
  $this->order(['customer_id'=>$individual->id,'first_name'=>'Alex','last_name'=>'Individual']);
  $this->order(['first_name'=>'Sam','last_name'=>'Guest']);
  foreach ([route('admin.dashboard'),route('admin.dashboard.balances',['kind'=>'dues'])] as $url) {
   $response=$this->get($url)->assertOk()->assertSee('Bakery &amp; &lt;Cafe&gt;',false)->assertDontSee('Bakery & <Cafe>',false)
    ->assertDontSee('Old business label')->assertSee('Alex Individual')->assertSee('Sam Guest');
   $dom=new \DOMDocument;@$dom->loadHTML($response->getContent());$xpath=new \DOMXPath($dom);
   $row=$xpath->query('//tr[td[contains(.,"'.$businessOrder->number.'")]]')->item(0);
   $this->assertNotNull($row);
   $this->assertLessThan(strpos($row->textContent,'Taylor Buyer'),strpos($row->textContent,'Bakery & <Cafe>'));
  }
  $this->get(route('admin.dashboard.balances'))->assertViewHas('total',30000)->assertViewHas('rows',fn($rows)=>$rows->total()===3);
 }
 public function test_period_metrics_all_time_alerts_low_stock_and_restricted_roles(): void {
  $this->actingAs($this->admin());
  $old=$this->order(['status'=>'warehouse_issue','created_at'=>now()->subDays(100),'ordered_at'=>now()->subDays(100)]);$this->order(['status'=>'parked_admin']);$this->order(['status'=>'completed']);
  $p=Product::create(['category_id'=>1,'slug'=>'dashboard-stock','premium_marketing_name'=>'Low stock cake','is_active'=>true]);$p->inventory()->create(['quantity_on_hand'=>2,'low_stock_threshold'=>5]);
  $response=$this->get(route('admin.dashboard',['days'=>7]))->assertOk()->assertSee($old->number)->assertSee('Low stock cake')->assertViewHas('stock',fn($s)=>$s['low']===1);
  $sales=$response->viewData('sales');$this->assertSame(2,$sales['orders']);$this->assertSame(10000,$sales['value']);$this->assertSame(3,$sales['due_count']);
  $role=Role::create(['name'=>'Notes only','permissions'=>[]]);$limited=User::factory()->create(['role_id'=>$role->id,'is_active'=>true]);$this->actingAs($limited)->get(route('admin.notes.index'))->assertOk();$this->get(route('admin.dashboard'))->assertForbidden();
  $role->update(['permissions'=>['dashboard.view','warehouse.pack','orders.view']]);$limited->unsetRelation('role');$this->actingAs($limited)->get(route('admin.dashboard'))->assertOk()->assertDontSee($old->number)->assertDontSee('Outstanding balances');
  $this->get(route('admin.dashboard.balances'))->assertForbidden();
  $customer=User::factory()->create(['account_type'=>'individual','role_id'=>Role::where('name','Customer')->value('id'),'is_active'=>true]);$this->actingAs($customer)->get(route('admin.notes.index'))->assertRedirect(route('customer.orders'));
 }
}
