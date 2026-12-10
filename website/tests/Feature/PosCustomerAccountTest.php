<?php
namespace Tests\Feature;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Models\{User,Role,Product,Order};
use Illuminate\Support\Facades\{Mail,Password,Hash};
class PosCustomerAccountTest extends TestCase {
 use RefreshDatabase;
 public function test_new_pos_account_can_set_password_and_see_order_without_verifying_email():void {
  $messages=[];Mail::shouldReceive('raw')->andReturnUsing(function($text,$callback)use(&$messages){$messages[]=$text;});
  $admin=User::factory()->create(['role_id'=>Role::where('is_super',true)->value('id'),'is_active'=>true]);$this->actingAs($admin);
  $p=Product::create(['category_id'=>1,'slug'=>'pos-account','premium_marketing_name'=>'Cake','qr_code'=>'PC1','is_active'=>true,'total_selling_price_cad'=>10]);
  $customerData=['first_name'=>'New','last_name'=>'Customer','email'=>'new@example.test','phone'=>'555123','account_type'=>'individual'];
  $this->postJson(route('admin.pos.customer'),array_diff_key($customerData,['email'=>1]))->assertUnprocessable();
  $id=$this->postJson(route('admin.pos.customer'),$customerData)->assertOk()->json('customer.id');
  $quote=$this->postJson(route('admin.pos.quote'),['customer_id'=>$id,'items'=>[['id'=>$p->id,'quantity'=>1]],'fulfillment'=>'pickup'])->assertOk()->json('quote');
  $data=['quote'=>$quote,'customer_id'=>$id,'packing_confirmed'=>1,'payment_method'=>'cash','payment_status'=>'paid'];
  $this->postJson(route('admin.pos.store'),$data)->assertOk();
  $u=User::where('email','new@example.test')->firstOrFail();$o=Order::firstOrFail();
  $this->assertEquals($u->customerRecord()->id,$o->customer_id);$this->assertEquals($admin->id,$o->created_by);$this->assertNotNull($u->email_verified_at);
  $this->postJson(route('admin.pos.store'),$data)->assertOk();$this->assertDatabaseCount('orders',1);
  $this->assertDatabaseHas('email_history',['type'=>'customer_account_invitation','recipient'=>$u->email]);
  $this->assertStringContainsString(route('customer.password.forgot'),$messages[0]);
  $this->assertStringNotContainsString('Verify your email',$messages[0]);
  auth()->logout();
  $this->post(route('customer.password.send'),['email'=>$u->email])->assertSessionHas('status');
  $this->assertNotEmpty($messages);
  $token=Password::createToken($u);
  $payload=['email'=>$u->email,'token'=>$token,'password'=>'new-password-123','password_confirmation'=>'new-password-123'];
  $this->post(route('customer.password.update'),$payload)->assertRedirect(route('customer.login'));
  $this->assertTrue(Hash::check('new-password-123',$u->fresh()->password));
  $this->post(route('customer.password.update'),$payload)->assertSessionHasErrors();
  $this->actingAs($u->fresh())->get(route('customer.orders'))->assertOk()->assertSee($o->number);
  $this->get(route('customer.order',$o))->assertOk();
  $this->actingAs($admin);
  $quote=$this->postJson(route('admin.pos.quote'),['customer_id'=>$u->customerRecord()->id,'items'=>[['id'=>$p->id,'quantity'=>1]],'fulfillment'=>'pickup'])->json('quote');
  $this->postJson(route('admin.pos.store'),['quote'=>$quote,'customer_id'=>$u->customerRecord()->id,'email'=>'spoof@example.test','packing_confirmed'=>1,'payment_method'=>'cash','payment_status'=>'paid'])->assertOk();
  $this->assertSame(2,$u->customerRecord()->orders()->count());
  $this->assertSame($u->email,Order::latest('id')->first()->email);
 }
 public function test_reset_does_not_disclose_or_reset_staff():void {
  Mail::shouldReceive('raw')->never();
  $u=User::factory()->create();
  $this->post(route('customer.password.send'),['email'=>$u->email])->assertSessionHas('status');
  $this->post(route('customer.password.send'),['email'=>'missing@example.test'])->assertSessionHas('status');
  $this->post(route('customer.password.update'),['email'=>$u->email,'token'=>Password::createToken($u),'password'=>'new-password-123','password_confirmation'=>'new-password-123'])->assertSessionHasErrors();
 }
 public function test_pos_business_customer_requires_and_persists_business_details():void {
  Mail::fake();$admin=User::factory()->create(['role_id'=>Role::where('is_super',true)->value('id'),'is_active'=>true]);$this->actingAs($admin);
  $p=Product::create(['category_id'=>1,'slug'=>'business-pos','premium_marketing_name'=>'Business Cake','qr_code'=>'BIZ-POS','is_active'=>true,'total_selling_price_cad'=>10]);
  $data=['first_name'=>'Business','email'=>'pos-business@example.test','phone'=>'555123','account_type'=>'business'];
  $this->postJson(route('admin.pos.customer'),$data)->assertUnprocessable()->assertJsonValidationErrors(['business_bin','business_name','business_phone','business_email']);
  $fields=['business_bin'=>'BIN-POS','business_name'=>'POS Company','business_phone'=>'555123','business_email'=>'office@example.test'];
  $id=$this->postJson(route('admin.pos.customer'),$data+$fields)->assertOk()->assertJsonPath('pending',true)->json('customer.id');
  $u=User::where('email',$data['email'])->firstOrFail();$this->assertDatabaseHas('customers',$fields+['user_id'=>$u->id]);
  $this->assertNotNull($u->email_verified_at);$this->assertNull($u->business_approved_at);
  $this->postJson(route('admin.pos.quote'),['customer_id'=>$id,'items'=>[['id'=>$p->id,'quantity'=>1]],'fulfillment'=>'pickup'])->assertUnprocessable();
  $this->assertDatabaseCount('orders',0);
 }
}
