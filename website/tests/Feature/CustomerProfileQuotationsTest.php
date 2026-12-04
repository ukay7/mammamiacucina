<?php

namespace Tests\Feature;

use App\Models\{Customer, Product, Quotation, Role, User};
use App\Services\AdminNavigation;
use App\Support\BusinessTime;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CustomerProfileQuotationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_tab_lists_only_the_customers_quotations_for_authorized_staff(): void
    {
        $customer = $this->customer();
        $other = $this->customer();
        $viewer = $this->staff(['access.admin.customers.index', 'access.admin.quotations.index']);
        $ownQuote = $this->quote($customer, $viewer);
        $otherQuote = $this->quote($other, $viewer);
        $profile = route('admin.customers.show', [$customer, 'tab' => 'quotations']);
        $createUrl = route('admin.quotations.create', ['customer_id' => $customer->id]);

        $response = $this->actingAs($viewer)->get($profile)->assertOk()
            ->assertSee($ownQuote->number)->assertSee(route('admin.quotations.show', $ownQuote), false)
            ->assertDontSee($otherQuote->number)->assertDontSee($createUrl, false);
        $this->assertSame('true', $this->xpath($response)->evaluate('string(//*[@id="customer-tab-quotations"]/@aria-selected)'));
        $this->get($createUrl)->assertForbidden();

        $customerViewer = $this->staff(['access.admin.customers.index', 'quotations.view']);
        $this->actingAs($customerViewer)->get($profile)->assertOk()
            ->assertDontSee('id="customer-tab-quotations"', false)
            ->assertDontSee(route('admin.quotations.show', $ownQuote), false)->assertDontSee($createUrl, false);
    }

    public function test_manager_can_create_a_preselected_quotation_and_return_to_the_profile_tab(): void
    {
        $customer = $this->customer();
        $this->customer();
        $this->actingAs($this->staff(['access.admin.customers.index', 'access.admin.quotations.index', 'quotations.manage']));
        $profile = route('admin.customers.show', [$customer, 'tab' => 'quotations']);
        $createUrl = route('admin.quotations.create', ['customer_id' => $customer->id]);

        $this->get($profile)->assertOk()->assertSee('No quotations yet.')->assertSee('New quotation')->assertSee($createUrl, false);
        $form = $this->xpath($this->get($createUrl)->assertOk());
        $this->assertSame((string) $customer->id, $form->evaluate('string(//*[@id="quote-customer"]/option[@selected]/@value)'));
        $this->assertSame((string) $customer->id, $form->evaluate('string(//*[@id="quote-form"]//input[@type="hidden" and @name="profile_customer_id"]/@value)'));

        $this->post(route('admin.quotations.store'), $this->payload($customer) + ['profile_customer_id' => $customer->id])
            ->assertSessionHasNoErrors()->assertRedirect($profile);
        $quote = Quotation::sole();
        $this->assertSame($customer->id, $quote->customer_id);
        $this->get($profile)->assertOk()->assertSee($quote->number);
    }

    public function test_unmatched_or_inaccessible_profile_origins_use_the_standard_quotation_redirect(): void
    {
        $customer = $this->customer();
        $other = $this->customer();
        $payload = $this->payload($customer);
        $store = route('admin.quotations.store');
        $this->actingAs($this->staff(['access.admin.customers.index', 'access.admin.quotations.index', 'quotations.manage']));

        foreach ([[], ['profile_customer_id' => $other->id]] as $origin) {
            $response = $this->post($store, $payload + $origin)->assertSessionHasNoErrors();
            $response->assertRedirect(route('admin.quotations.show', Quotation::latest('id')->firstOrFail()));
        }

        $this->actingAs($this->staff(['orders.view', 'access.admin.quotations.index', 'quotations.manage']));
        $this->get(route('admin.customers.show', $customer))->assertForbidden();
        $form = $this->xpath($this->get(route('admin.quotations.create', ['customer_id' => $customer->id]))->assertOk());
        $this->assertSame('', $form->evaluate('string(//*[@id="quote-customer"]/option[@selected]/@value)'));
        $this->assertSame(0, $form->query('//*[@id="quote-form"]//input[@name="profile_customer_id"]')->length);
        $response = $this->post($store, $payload + ['profile_customer_id' => $customer->id])->assertSessionHasNoErrors();
        $response->assertRedirect(route('admin.quotations.show', Quotation::latest('id')->firstOrFail()));
        $this->assertDatabaseCount('quotations', 3);
    }

    private function customer(): Customer
    {
        return User::factory()->create(['account_type' => 'individual', 'is_active' => true])->customerRecord();
    }

    private function staff(array $permissions): User
    {
        $role = Role::create(['name' => 'Quotation fixture staff '.Role::count(), 'permissions' => AdminNavigation::normalize($permissions)]);

        return User::factory()->create(['role_id' => $role->id, 'is_active' => true]);
    }

    private function quote(Customer $customer, User $actor): Quotation
    {
        return Quotation::create([
            'customer_id' => $customer->id, 'created_by' => $actor->id, 'due_date' => BusinessTime::today()->addDays(30),
            'pricing_tier' => 'individual', 'customer_snapshot' => $customer->only(['id', 'name', 'email']), 'items' => [],
            'subtotal_cents' => 4200, 'line_discount_cents' => 0, 'discount_cents' => 0, 'charge_cents' => 0,
            'tax_cents' => 0, 'total_cents' => 4200, 'charge_basis_points' => 0, 'tax_basis_points' => 0,
        ]);
    }

    private function payload(Customer $customer): array
    {
        $product = Product::create(['category_id' => 1, 'slug' => 'profile-quotation-fixture', 'premium_marketing_name' => 'Fixture Cake',
            'is_active' => true, 'total_selling_price_cad' => 21]);

        return [
            'customer_id' => $customer->id, 'due_date' => BusinessTime::today()->addDays(30)->toDateString(), 'pricing_tier' => 'auto',
            'discount_percent' => 0, 'charge_percent' => 0, 'tax_percent' => 0,
            'items' => [['product_id' => $product->id, 'quantity' => 2, 'unit_price' => '21.00', 'discount_percent' => 0]],
        ];
    }

    private function xpath(TestResponse $response): DOMXPath
    {
        $dom = new DOMDocument;
        @$dom->loadHTML($response->getContent());

        return new DOMXPath($dom);
    }
}
