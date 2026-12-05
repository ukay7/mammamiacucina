<?php

namespace Tests\Feature;

use App\Models\{GeneralSetting, Order, Product, Role, User};
use App\Services\{CustomerInvoicing, OrderDeliveryDocuments};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\{Carbon, Str};
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OrderDeliveryDocumentsTest extends TestCase
{
    use RefreshDatabase;

    protected function fixture(): array
    {
        $this->travelTo(Carbon::parse('2026-11-12 16:00:00', 'UTC'));
        GeneralSetting::findOrFail(1)->update(['document_company_name'=>'Mamma Mia Cucina INC.',
            'email'=>'dispatch@example.test','phone'=>'+1 416 555 0100','mailing_address'=>'10 Sample Company Office, Toronto, ON',
            'document_warehouse_address'=>'20 Sample Company Warehouse, Vaughan, ON','gst_hst_number'=>'TEST-REGISTRATION']);
        $admin=User::factory()->create(['is_active'=>true,'role_id'=>Role::where('is_super',true)->value('id')]);
        $user=User::factory()->create(['name'=>'Alex Receiver','email'=>'receiver@example.test','account_type'=>'business',
            'is_active'=>true,'email_verified_at'=>now(),'role_id'=>Role::where('name','Customer')->value('id')]);
        $customer=$user->customerRecord();
        $customer->update(['account_type'=>'business','business_name'=>'Sample Bakery & Cafe',
            'address'=>'100 Customer Head Office','city'=>'Markham','province'=>'ON','postal_code'=>'L3P 1A1','country'=>'Canada']);
        $product=Product::create(['category_id'=>1,'slug'=>Str::uuid(),'premium_marketing_name'=>'Current catalogue cake',
            'qr_code'=>Str::uuid(),'is_active'=>true,'size_diameter_cm'=>'18','unit_weight_g'=>85,'pieces_per_pack'=>12,
            'pack_weight_kg'=>1.02,'dna'=>['net_carton_kg'=>'10.2','pieces_per_carton'=>120],
            'uom'=>'Pack','total_selling_price_cad'=>123.45,'business_selling_price_cad'=>98.76]);
        $order=Order::create(['checkout_token'=>Str::uuid(),'number'=>'MMC-DELIVERY-QA','source'=>'website','customer_id'=>$customer->id,
            'first_name'=>'Alex','last_name'=>'Receiver','email'=>'order-contact@example.test','phone'=>'+1 416 555 0123',
            'address'=>'975 Sample Receiving Road, Unit 4','city'=>'Woodbridge','province'=>'ON','postal_code'=>'L4H 2Z7','country'=>'Canada',
            'fulfillment'=>'delivery','delivery_scheduled_at'=>'2026-11-14 14:45:00','delivery_service'=>'bullet','delivery_service_name'=>'Bullet',
            'delivery_from_postal'=>'M2N','delivery_to_postal'=>'L4H 2Z7','delivery_from_zone'=>8,'delivery_to_zone'=>3,'delivery_rate_cents'=>5876,
            'subtotal_cents'=>24690,'delivery_cents'=>5876,'tax_cents'=>3210,'currency'=>'CAD','payment_method'=>'credit',
            'payment_status'=>'unpaid','status'=>'parked_admin','notes'=>'Please use the side receiving entrance.','ordered_at'=>now()]);
        $order->items()->create(['product_id'=>$product->id,'name'=>'Saved order cake','product_code'=>'SUP-1','qr_code'=>'MMC-CAKE-18',
            'quantity'=>2,'unit_cents'=>12345,'line_cents'=>24690,'original_unit_cents'=>15000,'discount_bps'=>1770]);
        $this->actingAs($admin);
        return compact('order','customer','product','admin','user');
    }

    public function test_buttons_are_available_on_pending_completed_and_detail_views(): void
    {
        $f=$this->fixture(); $order=$f['order'];
        foreach (['parked_admin'=>'admin.orders.index','completed'=>'admin.orders.completed'] as $status=>$listing) {
            $order->updateQuietly(['status'=>$status]);
            foreach ([route($listing),route('admin.orders.show',$order)] as $url) {
                $response=$this->get($url)->assertOk();
                foreach (['delivery-print','delivery-form'] as $kind) $response->assertSee(route('admin.orders.'.$kind,$order), false);
            }
        }
    }

    public function test_form_uses_product_record_columns_and_delivery_handover_without_printed_amounts(): void
    {
        $f=$this->fixture();
        $f['order']->items()->create(['name'=>'Second item','product_code'=>'SECOND',
            'quantity'=>3,'unit_cents'=>2000,'line_cents'=>6000]);
        $response=$this->get(route('admin.orders.delivery-form',$f['order']))->assertOk()->assertSee('Print 2 copies');
        foreach (['Sample Bakery &amp; Cafe','Alex Receiver','Customer account #'.$f['customer']->id,
            '100 Customer Head Office','975 Sample Receiving Road, Unit 4','order-contact@example.test','+1 416 555 0123',
            '14 Nov 2026, 9:45 AM EST','Bullet','M2N (Zone 8)','Current catalogue cake','MMC-CAKE-18',
            'Premium Marketing Name','Delivery Order Handover Form','Payment handed over','side receiving entrance'] as $text) {
            $response->assertSee($text, false);
        }
        $text=html_entity_decode(strip_tags($response->getContent()));
        foreach (['123.45','246.90','58.76','32.10','150.00','17.7%','Saved order cake',
            'Receiver name','Receiver signature','Size / pack','Account summary','Unit price','Line total','Subtotal','Balance due','Payment instructions','Saved route rate'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden,$text);
        }
        $this->assertStringContainsString('no-store',$response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private',$response->headers->get('Cache-Control'));
        $dom=new \DOMDocument; @$dom->loadHTML($response->getContent()); $xpath=new \DOMXPath($dom);
        $this->assertSame(0,$xpath->query('//table[contains(@class,"doc-header")]//*[contains(text(),"GST/HST")]')->length);
        $copies = $xpath->query('//main[contains(@class,"doc-delivery-form")]');
        $this->assertSame(2, $copies->length);
        $this->assertSame(1, $xpath->query('//main[contains(@class,"delivery-form-next-copy")]')->length);
        foreach ($copies as $index => $copy) {
            $label = $xpath->query('.//td[h2[normalize-space()="Deliver to"]]/p[@class="delivery-copy-label"][not(following-sibling::*)]', $copy);
            $this->assertSame(1, $label->length);
            $this->assertSame(1, $xpath->query('./preceding-sibling::div[normalize-space()="975 Sample Receiving Road, Unit 4"]', $label->item(0))->length);
            $this->assertSame($index, $xpath->query('./br', $label->item(0))->length);
            $copyName = $xpath->evaluate('normalize-space(text()[1])', $label->item(0));
            $this->assertSame($index === 0 ? 'Customer Copy' : 'Company Copy', $copyName);
            if ($index === 1) $this->assertSame('SIGNATURE REQUIRED', $xpath->evaluate('normalize-space(br/following-sibling::text()[1])', $label->item(0)));
            $this->assertSame(1, $xpath->query('.//footer//div[contains(@class,"doc-registration")]', $copy)->length);
            $cells = $xpath->query('.//table[contains(@class,"delivery-products")]/tbody/tr[1]/td', $copy);
            $this->assertSame(8, $cells->length);
            foreach ([0=>'1',2=>'MMC-CAKE-18',3=>'Current catalogue cake',4=>'10.2',5=>'1.02',6=>'120',7=>'2'] as $i=>$value) {
                $this->assertSame($value, trim($cells->item($i)->textContent));
            }
            $totalRow = './/table[contains(@class,"delivery-products")]/tbody/tr[last()][@class="delivery-quantity-total"]';
            $this->assertSame(1, $xpath->query($totalRow.'/td[1][@colspan="6"]', $copy)->length);
            $this->assertSame('Total Qty', trim($xpath->query($totalRow.'/th', $copy)->item(0)->textContent));
            $this->assertSame('5', trim($xpath->query($totalRow.'/td[last()]', $copy)->item(0)->textContent));
            $this->assertSame(10, $xpath->query('.//table[contains(@class,"handover-table")]/tbody/tr', $copy)->length);
            $this->assertSame('CAD$', trim($xpath->query('.//table[contains(@class,"handover-table")]/tbody/tr[8]/td[6]', $copy)->item(0)->textContent));
            $this->assertSame(1, $xpath->query('.//table[contains(@class,"handover-table")]/tbody/tr[1]/td[@rowspan="3"]', $copy)->length);
        }
    }

    public function test_envelope_keeps_order_destination_when_profile_addresses_change(): void
    {
        $f=$this->fixture();
        $f['customer']->update(['address'=>'Changed company office','delivery_address'=>['address'=>'Changed next delivery']]);
        $response=$this->get(route('admin.orders.delivery-print',$f['order']))->assertOk();
        foreach (['Deliver to','975 Sample Receiving Road, Unit 4','Sample Bakery &amp; Cafe','MMC-DELIVERY-QA',
            '14 Nov 2026, 9:45 AM EST','241.3mm 104.775mm'] as $text) $response->assertSee($text,false);
        foreach (['Changed company office','Changed next delivery','100 Customer Head Office','Bill to','123.45','Customer Copy','Company Copy','SIGNATURE REQUIRED'] as $text) $response->assertDontSee($text);
        $dom = new \DOMDocument;
        @$dom->loadHTML($response->getContent());
        $xpath = new \DOMXPath($dom);
        $artwork = $xpath->query('//img[@class="envelope-background"]');
        $this->assertSame(1, $artwork->length);
        $source = $artwork->item(0)->getAttribute('src');
        $prefix = 'data:image/png;base64,';
        $this->assertStringStartsWith($prefix, $source);
        $this->assertSame(hash_file('sha256', resource_path('images/delivery/envelope.png')),
            hash('sha256', base64_decode(substr($source, strlen($prefix)), true)));
    }

    public function test_pdf_downloads_have_exact_paper_sizes_and_do_not_change_order_data(): void
    {
        $f=$this->fixture(); $order=$f['order']; $order->updateQuietly(['status'=>'completed']);
        app(CustomerInvoicing::class)->issue($order);
        $tables=['orders','order_items','customer_invoices','order_events','order_settlements','email_history','inventory_movements'];
        $snapshot=fn()=>collect($tables)->mapWithKeys(fn($table)=>[$table=>DB::table($table)->orderBy('id')->get()->toJson()])->all();
        $before=$snapshot();
        foreach (['delivery-print'=>[684,297,1],'delivery-form'=>[595.28,841.89,2]] as $kind=>$size) {
            $response=$this->get(route('admin.orders.'.$kind,[$order,'download'=>1]))->assertOk()->assertHeader('Content-Type','application/pdf');
            $bytes=$response->getContent();
            $this->assertStringStartsWith('%PDF-',$bytes);
            $this->assertStringContainsString('attachment;',$response->headers->get('Content-Disposition'));
            $this->assertSame(1,preg_match('/\/MediaBox\s*\[\s*0(?:\.0+)?\s+0(?:\.0+)?\s+([\d.]+)\s+([\d.]+)/',$bytes,$box));
            $this->assertEqualsWithDelta($size[0],(float)$box[1],0.1);
            $this->assertEqualsWithDelta($size[1],(float)$box[2],0.1);
            $this->assertSame($size[2],preg_match_all('/\/Type\s*\/Page\b/',$bytes));
        }
        $this->assertSame($before,$snapshot());
    }

    public function test_access_follows_admin_permissions_warehouse_scope_and_deleted_orders(): void
    {
        $f=$this->fixture(); $order=$f['order'];
        $restricted=User::factory()->create(['role_id'=>Role::create(['name'=>'Delivery QA restricted','permissions'=>['dashboard.view']])->id,'is_active'=>true]);
        $warehouse=User::factory()->create(['role_id'=>Role::create(['name'=>'Delivery QA warehouse','permissions'=>['warehouse.pack']])->id,'is_active'=>true]);
        foreach (['delivery-print','delivery-form'] as $kind) {
            $url=route('admin.orders.'.$kind,$order);
            $this->actingAs($f['user'])->get($url)->assertRedirect(route('customer.orders'));
            $this->actingAs($restricted)->get($url)->assertForbidden();
            $this->actingAs($warehouse)->get($url)->assertNotFound();
            $this->get($url.'?download=1')->assertNotFound();
            $order->updateQuietly(['status'=>'warehouse_pending']);
            $this->get($url)->assertOk();
            $this->get(route('admin.orders.index'))->assertOk()->assertSee($url,false);
            $order->updateQuietly(['status'=>'completed','source'=>'pos','created_by'=>$warehouse->id]);
            $this->get($url)->assertOk();
            $this->get(route('admin.orders.completed'))->assertOk()->assertSee($url,false);
            $order->updateQuietly(['status'=>'parked_admin','source'=>'website','created_by'=>null]);
        }
        $this->actingAs($f['admin']); $order->delete();
        foreach (['delivery-print','delivery-form'] as $kind) $this->get(route('admin.orders.'.$kind,$order))->assertNotFound();
    }

    public function test_long_envelopes_stay_on_one_page_and_large_forms_keep_all_items(): void
    {
        $f=$this->fixture(); $order=$f['order'];
        $f['customer']->update(['business_name'=>'Sample Bakery, Patisserie and Wholesale Food Distribution Company']);
        $order->updateQuietly(['first_name'=>'Alexandria-Catherine','last_name'=>'Sample Receiver',
            'address'=>'975 Sample Receiving Road, Building B, Unit 409, North Warehouse Receiving Entrance',
            'email'=>'warehouse.receiving.department@example.test']);
        $response=$this->get(route('admin.orders.delivery-print',[$order,'download'=>1]))->assertOk();
        $this->assertSame(1,preg_match_all('/\/Type\s*\/Page\b/',$response->getContent()));

        \Illuminate\Support\Facades\Storage::fake('local');
        $image=\Illuminate\Http\UploadedFile::fake()->image('cake.png',320,240)->store('product-media','local');
        $f['product']->media()->create(['kind'=>'image','mime_type'=>'image/png','path'=>$image,'original_name'=>'cake.png','sort_order'=>0]);
        for ($i=2;$i<=30;$i++) $order->items()->create(['product_id'=>$f['product']->id,'name'=>'Delivery item '.$i,
            'product_code'=>'ITEM-'.$i,'quantity'=>3,'unit_cents'=>99999,'line_cents'=>299997]);
        $html=$this->get(route('admin.orders.delivery-form',$order))->assertOk()->assertSee('data:image/jpeg;base64,',false)->getContent();
        $dom=new \DOMDocument; @$dom->loadHTML($html); $xpath=new \DOMXPath($dom);
        $copies = $xpath->query('//main[contains(@class,"doc-delivery-form")]');
        $this->assertSame(2, $copies->length);
        foreach ($copies as $copy) {
            $productRows = './/table[contains(@class,"delivery-products")]/tbody/tr[not(th)]';
            $this->assertSame(30, $xpath->query($productRows, $copy)->length);
            $this->assertSame('30', trim($xpath->query($productRows.'[last()]/td[1]', $copy)->item(0)->textContent));
            $this->assertSame('ITEM-30', trim($xpath->query($productRows.'[last()]/td[3]', $copy)->item(0)->textContent));
            $this->assertSame('89', trim($xpath->query('.//tr[@class="delivery-quantity-total"]/td[last()]', $copy)->item(0)->textContent));
            $handover = './div[@class="delivery-completion"][preceding-sibling::table[contains(@class,"delivery-products")]]/section[@class="handover"]';
            $this->assertSame(1, $xpath->query($handover, $copy)->length);
        }
        $this->assertStringNotContainsString('999.99',$html);
        $pdf=$this->get(route('admin.orders.delivery-form',[$order,'download'=>1]))->assertOk();
        $this->assertSame(6,preg_match_all('/\/Type\s*\/Page\b/',$pdf->getContent()));
    }

    public function test_pickup_guests_missing_products_and_escaping_are_supported(): void
    {
        $f=$this->fixture(); $order=$f['order'];
        $order->updateQuietly(['customer_id'=>null,'fulfillment'=>'pickup','pickup_address'=>'Saved pickup counter','first_name'=>'<script>alert(1)</script>']);
        $order->items()->update(['product_id'=>null]);
        foreach (['delivery-print','delivery-form'] as $kind) {
            $response=$this->get(route('admin.orders.'.$kind,$order))->assertOk()->assertSee('Saved pickup counter')->assertSee('Pick up at');
            $response->assertDontSee('<script>alert(1)</script>',false)->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;',false);
            $response->assertDontSee('14 Nov 2026, 9:45 AM EST')->assertDontSee('Courier:')->assertDontSee('18 cm');
            $this->get(route('admin.orders.'.$kind,[$order,'download'=>'invalid']))->assertSessionHasErrors('download');
        }
        $html=$this->get(route('admin.orders.delivery-form',$order))->assertSee('Saved order cake')->assertSee('MMC-CAKE-18')
            ->assertSee('Pickup Order Handover Form')->assertSee('Received by')->assertDontSee('Payment received')->assertDontSee('Payment handed over')->getContent();
        $dom=new \DOMDocument; @$dom->loadHTML($html); $xpath=new \DOMXPath($dom);
        $this->assertSame(2, $xpath->query('//table[contains(@class,"handover-table")]')->length);
        $this->assertSame(8,$xpath->query('//table[contains(@class,"handover-table")]/tbody/tr')->length);
        foreach ([5,6,7] as $column) $this->assertSame('—',trim($xpath->query('//table[contains(@class,"delivery-products")]/tbody/tr/td['.$column.']')->item(0)->textContent));
        $pdf=$this->get(route('admin.orders.delivery-form',[$order,'download'=>1]))->assertOk();
        $this->assertSame(2,preg_match_all('/\/Type\s*\/Page\b/',$pdf->getContent()));
    }

    public function test_carton_data_is_not_invented_from_pack_or_unpublished_pricing_inputs(): void
    {
        $f=$this->fixture();
        $f['product']->update(['dna'=>[],'pack_weight_kg'=>null,'premium_marketing_name'=>'<b>Premium & special</b>']);
        $f['product']->pricingDraft()->create(['inputs'=>['pieces_per_carton'=>999],'options'=>[],'revision'=>1]);
        $response=$this->get(route('admin.orders.delivery-form',$f['order']))->assertOk()
            ->assertSee('&lt;b&gt;Premium &amp; special&lt;/b&gt;',false)->assertDontSee('<b>Premium & special</b>',false);
        $dom=new \DOMDocument; @$dom->loadHTML($response->getContent()); $xpath=new \DOMXPath($dom);
        foreach ([5,6,7] as $column) $this->assertSame('—',trim($xpath->query('//table[contains(@class,"delivery-products")]/tbody/tr/td['.$column.']')->item(0)->textContent));
    }
}
