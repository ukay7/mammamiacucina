<?php

namespace Tests\Feature;

use App\Models\{Role, User};
use App\Services\AdminNavigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Hash, Log};
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PasswordVaultTest extends TestCase
{
    use RefreshDatabase;

    private const COOKIE = 'mmc_password_vault';
    private const ADMIN_PASSWORD = 'Fixture admin password 45!';
    private const PASSPHRASE = 'A strong fixture vault passphrase 98!';
    private const ENTRY_PASSWORD = '  Fixture-portal-secret-132! ';
    private const ENTRY_LOGIN = 'fixture-vault-user@example.test';
    private const ENTRY_NOTES = 'Fixture confidential vault note';
    private const ENTRY_URL = 'https://fixture.internal.example.test/login';

    public function test_non_super_admins_cannot_read_unlock_or_modify_the_vault(): void
    {
        $index = route('admin.password-vault.index');
        $this->get($index)->assertRedirect(route('admin.login'));

        $permissions = AdminNavigation::normalize([...array_keys(AdminNavigation::nodes()), ...array_keys(config('admin.permissions'))]);
        $ordinaryRole = Role::create(['name' => 'Vault access fixture: ordinary administrator', 'permissions' => $permissions, 'is_super' => false]);
        $this->actingAs(User::factory()->create(['role_id' => $ordinaryRole->id, 'is_active' => true]));
        $this->get($index)->assertForbidden();
        $this->post(route('admin.password-vault.setup'), $this->setupInput())->assertForbidden();
        $this->post(route('admin.password-vault.unlock'), $this->unlockInput())->assertForbidden();
        $this->post(route('admin.password-vault.store'), $this->entryInput())->assertForbidden();
        $this->postJson(route('admin.password-vault.reveal', ['entry' => (string) Str::uuid()]))->assertForbidden();

        $customer = User::factory()->create(['role_id' => Role::where('name', 'Customer')->value('id'), 'account_type' => 'individual', 'is_active' => true]);
        $this->actingAs($customer)->get($index)->assertRedirect(route('customer.orders'));
        $this->post(route('admin.password-vault.store'), $this->entryInput())->assertRedirect(route('customer.orders'));
        $this->assertDatabaseCount('password_vaults', 0);
        $this->assertDatabaseCount('password_vault_entries', 0);
    }

    public function test_setup_requires_current_password_and_matching_strong_passphrase_without_flashing_them(): void
    {
        $index = route('admin.password-vault.index');
        $this->signInAsSuperAdmin();
        $this->get($index)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertHeader('X-Frame-Options', 'DENY');

        $this->post(route('admin.password-vault.setup'), $this->setupInput(['vault_admin_password' => 'Incorrect login password']))
            ->assertSessionHasErrors('vault');
        $this->assertNoSecretOldInput();
        $this->post(route('admin.password-vault.setup'), $this->setupInput(['vault_passphrase' => 'short', 'vault_passphrase_confirmation' => 'short']))
            ->assertSessionHasErrors('vault_passphrase');
        $this->assertNoSecretOldInput();
        $this->post(route('admin.password-vault.setup'), $this->setupInput(['vault_passphrase_confirmation' => 'different confirmation']))
            ->assertSessionHasErrors('vault_passphrase');
        $this->assertNoSecretOldInput();
        $this->assertDatabaseCount('password_vaults', 0);

        $this->setupAndUnlock();
        $wrappedKey = DB::table('password_vaults')->value('wrapped_key');
        $this->post(route('admin.password-vault.setup'), $this->setupInput())->assertSessionHasErrors('vault');
        $this->assertSame($wrappedKey, DB::table('password_vaults')->value('wrapped_key'));
    }

    public function test_production_vault_requires_https_and_issues_a_secure_cookie(): void
    {
        $this->signInAsSuperAdmin();
        $this->app->instance('env', 'production');
        $this->get('http://localhost/admin/password-vault')->assertForbidden();
        $this->get('https://localhost/admin/password-vault')->assertOk();

        $token = Str::random(40);
        $response = $this->withSession(['_token' => $token])
            ->post('https://localhost/admin/password-vault/setup', $this->setupInput(['_token' => $token]));
        $response->assertRedirect()->assertSessionHasNoErrors()->assertCookie(self::COOKIE);
        $this->assertTrue($response->getCookie(self::COOKIE)->isSecure());
    }

    public function test_unlock_requires_both_credentials_and_lock_revokes_the_cookie(): void
    {
        $index = route('admin.password-vault.index');
        $this->signInAsSuperAdmin();
        $this->setupAndUnlock();
        $entry = $this->storeEntry();
        $this->post(route('admin.password-vault.lock'))->assertRedirect($index)->assertCookieExpired(self::COOKIE);
        $this->get(route('admin.password-vault.create'))->assertRedirect($index)->assertSessionHasErrors('vault');
        $this->reveal($entry)->assertStatus(423);

        foreach (['vault_admin_password' => 'Incorrect login password', 'vault_passphrase' => 'Incorrect vault passphrase'] as $field => $wrongValue) {
            $this->post(route('admin.password-vault.unlock'), $this->unlockInput([$field => $wrongValue]))
                ->assertSessionHasErrors('vault');
            $this->assertNoSecretOldInput();
            $this->reveal($entry)->assertStatus(423);
        }

        $this->unlock();
        $this->reveal($entry)->assertExactJson(['password' => self::ENTRY_PASSWORD]);
    }

    public function test_unlock_expires_after_ten_minutes_even_when_used_and_is_bound_to_the_session(): void
    {
        $this->signInAsSuperAdmin();
        $this->freezeTime();
        $this->setupAndUnlock();
        $entry = $this->storeEntry();

        $this->travel(9)->minutes();
        $this->reveal($entry)->assertOk();
        $this->travel(1)->minutes();
        $this->reveal($entry)->assertStatus(423);

        $this->unlock();
        $this->reveal($entry)->assertOk();
        $this->withCookie(config('session.cookie'), Str::random(40));
        $this->reveal($entry)->assertStatus(423);
    }

    public function test_entry_crud_keeps_ciphertext_at_rest_and_only_reveals_the_password_on_request(): void
    {
        $this->signInAsSuperAdmin();
        $this->setupAndUnlock();
        $index = route('admin.password-vault.index');
        $this->get(route('admin.password-vault.create'))->assertOk();
        $this->from(route('admin.password-vault.create'))->post(route('admin.password-vault.store'), $this->entryInput(['vault_title' => '']))
            ->assertSessionHasErrors('vault_title');
        $this->assertNoSecretOldInput();
        $this->assertDatabaseCount('password_vault_entries', 0);

        $entry = $this->storeEntry();
        $this->assertTrue(Str::isUuid($entry));
        $row = DB::table('password_vault_entries')->where('id', $entry)->first();
        $this->assertNotEmpty($row->ciphertext);
        foreach ($row as $storedValue) {
            foreach (['Fixture vault entry', self::ENTRY_PASSWORD, self::ENTRY_LOGIN, self::ENTRY_NOTES, self::ENTRY_URL] as $plainText) {
                $this->assertStringNotContainsString($plainText, (string) $storedValue);
            }
        }
        foreach (DB::table('password_vaults')->first() as $storedValue) {
            $this->assertStringNotContainsString(self::PASSPHRASE, (string) $storedValue);
            $this->assertStringNotContainsString(self::ADMIN_PASSWORD, (string) $storedValue);
        }

        $this->get($index)->assertOk()->assertSee('Fixture vault entry')->assertDontSee(self::ENTRY_PASSWORD);
        $this->get(route('admin.password-vault.edit', ['entry' => $entry]))->assertOk()->assertDontSee(self::ENTRY_PASSWORD);
        $this->reveal($entry)->assertOk()->assertExactJson(['password' => self::ENTRY_PASSWORD])->assertHeader('Cache-Control', 'no-store, private');

        $this->patch(route('admin.password-vault.update', ['entry' => $entry]), $this->entryInput(['vault_title' => 'Renamed vault entry', 'vault_password' => '']))
            ->assertSessionHasNoErrors()->assertRedirect($index);
        $this->get($index)->assertOk()->assertSee('Renamed vault entry');
        $this->reveal($entry)->assertOk()->assertExactJson(['password' => self::ENTRY_PASSWORD]);

        $this->patch(route('admin.password-vault.update', ['entry' => $entry]), $this->entryInput(['vault_password' => 'Changed-fixture-password!']))
            ->assertSessionHasNoErrors()->assertRedirect($index);
        $this->reveal($entry)->assertOk()->assertExactJson(['password' => 'Changed-fixture-password!']);
        $this->delete(route('admin.password-vault.destroy', ['entry' => $entry]))->assertRedirect($index);
        $this->assertDatabaseCount('password_vault_entries', 0);
        $this->reveal($entry)->assertNotFound();
    }

    public function test_reveal_audits_the_actor_and_entry_without_credential_data(): void
    {
        Log::spy();
        $actor = $this->signInAsSuperAdmin();
        $this->setupAndUnlock();
        $entry = $this->storeEntry();
        $this->reveal($entry)->assertOk();

        Log::shouldHaveReceived('info')->with('password_vault', [
            'action' => 'revealed', 'actor_id' => $actor->id, 'entry_id' => $entry,
        ])->once();
    }

    public function test_setup_and_unlock_share_a_six_attempt_rate_limit(): void
    {
        $this->signInAsSuperAdmin();
        foreach (range(1, 6) as $attempt) {
            $this->post(route('admin.password-vault.setup'), $this->setupInput(['vault_admin_password' => 'Incorrect fixture password']))
                ->assertSessionHasErrors('vault');
        }

        $this->post(route('admin.password-vault.setup'), $this->setupInput())->assertStatus(429);
        $this->post(route('admin.password-vault.unlock'), $this->unlockInput())->assertStatus(429);
        $this->assertDatabaseCount('password_vaults', 0);
    }

    public function test_moving_ciphertext_to_a_different_entry_does_not_reveal_a_password(): void
    {
        config(['app.debug' => false]);
        $this->signInAsSuperAdmin();
        $this->setupAndUnlock();
        $first = $this->storeEntry();
        $this->post(route('admin.password-vault.store'), $this->entryInput(['vault_title' => 'Other fixture entry']))
            ->assertSessionHasNoErrors()->assertRedirect(route('admin.password-vault.index'));
        $second = DB::table('password_vault_entries')->where('id', '!=', $first)->value('id');
        $ciphertext = DB::table('password_vault_entries')->where('id', $first)->value('ciphertext');
        DB::table('password_vault_entries')->where('id', $second)->update(['ciphertext' => $ciphertext]);

        $this->reveal($second)->assertServerError()->assertDontSee(self::ENTRY_PASSWORD);
        $this->reveal($first)->assertOk()->assertExactJson(['password' => self::ENTRY_PASSWORD]);
    }

    public function test_enrollment_can_change_the_password_and_revokes_the_old_grant(): void
    {
        $this->signInAsSuperAdmin();
        $this->setupAndUnlock();
        $entry = $this->storeEntry();
        $new = $this->setupInput(['vault_passphrase' => 'Another fixture password!', 'vault_passphrase_confirmation' => 'Another fixture password!']);
        $this->post(route('admin.password-vault.enrollRecovery'), $new)->assertOk();
        $this->reveal($entry)->assertStatus(423);
        $this->rememberGrant($this->post(route('admin.password-vault.unlock'), $new));
        $this->reveal($entry)->assertExactJson(['password' => self::ENTRY_PASSWORD]);
    }

    public function test_recovery_key_resets_only_the_vault_and_preserves_credentials(): void
    {
        $admin = $this->signInAsSuperAdmin();
        $this->setupAndUnlock();
        $id = $this->storeEntry();
        $url = route('admin.password-vault.enrollRecovery');
        $this->post($url, ['vault_admin_password' => 'wrong'])->assertSessionHasErrors('vault');
        $response = $this->post($url, ['vault_admin_password' => self::ADMIN_PASSWORD])
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $code = $response->viewData('code');
        $reset = $this->setupInput(['vault_passphrase' => 'Fixture42!', 'vault_passphrase_confirmation' => 'Fixture42!', 'vault_recovery_code' => $code]);
        $this->post(route('admin.password-vault.lock'));
        $this->post(route('admin.password-vault.recover'), ['vault_recovery_code' => str_repeat('0', 64)] + $reset)->assertSessionHasErrors('vault');
        $this->assertArrayNotHasKey('vault_recovery_code', session()->getOldInput());
        $this->post(route('admin.password-vault.recover'), $reset)->assertRedirect(route('admin.password-vault.index'));
        $this->assertNull(DB::table('password_vaults')->value('recovery_wrapped_key'));
        $this->post(route('admin.password-vault.recover'), $reset)->assertSessionHasErrors('vault');
        $this->post(route('admin.password-vault.unlock'), $this->unlockInput())->assertTooManyRequests();
        $this->travel(11)->minutes();
        $this->post(route('admin.password-vault.unlock'), $this->unlockInput())->assertSessionHasErrors('vault');
        $this->rememberGrant($this->post(route('admin.password-vault.unlock'), $reset));
        $this->reveal($id)->assertExactJson(['password' => self::ENTRY_PASSWORD]);
        $this->assertTrue(Hash::check(self::ADMIN_PASSWORD, $admin->fresh()->getAuthPassword()));
    }

    private function signInAsSuperAdmin(): User
    {
        $admin = User::factory()->create(['role_id' => Role::where('is_super', true)->value('id'), 'is_active' => true,
            'password' => Hash::make(self::ADMIN_PASSWORD)]);
        $this->actingAs($admin)->withCredentials();

        return $admin;
    }

    private function setupInput(array $changes = []): array
    {
        return $changes + $this->unlockInput() + ['vault_passphrase_confirmation' => self::PASSPHRASE];
    }

    private function unlockInput(array $changes = []): array
    {
        return $changes + ['vault_admin_password' => self::ADMIN_PASSWORD, 'vault_passphrase' => self::PASSPHRASE];
    }

    private function entryInput(array $changes = []): array
    {
        return $changes + ['vault_title' => 'Fixture vault entry', 'vault_login' => self::ENTRY_LOGIN,
            'vault_password' => self::ENTRY_PASSWORD, 'vault_url' => self::ENTRY_URL, 'vault_notes' => self::ENTRY_NOTES];
    }

    private function setupAndUnlock(): void
    {
        $response = $this->post(route('admin.password-vault.setup'), $this->setupInput());
        $this->rememberGrant($response);
    }

    private function unlock(): void
    {
        $response = $this->post(route('admin.password-vault.unlock'), $this->unlockInput());
        $this->rememberGrant($response);
    }

    private function rememberGrant(TestResponse $response): void
    {
        $response->assertSessionHasNoErrors()->assertRedirect(route('admin.password-vault.index'))->assertCookie(self::COOKIE);
        $this->rememberSession($response);
        $cookie = $response->getCookie(self::COOKIE);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('strict', $cookie->getSameSite());
        $this->assertNotSame($cookie->getValue(), $response->getCookie(self::COOKIE, false)->getValue());
        $this->withCookie(self::COOKIE, $cookie->getValue());
    }

    private function rememberSession(TestResponse $response): void
    {
        $name = config('session.cookie');
        $this->withCookie($name, $response->getCookie($name)->getValue());
    }

    private function storeEntry(): string
    {
        $this->post(route('admin.password-vault.store'), $this->entryInput())
            ->assertSessionHasNoErrors()->assertRedirect(route('admin.password-vault.index'));

        return DB::table('password_vault_entries')->value('id');
    }

    private function reveal(string $entry): TestResponse
    {
        return $this->postJson(route('admin.password-vault.reveal', ['entry' => $entry]));
    }

    private function assertNoSecretOldInput(): void
    {
        foreach (['vault_admin_password', 'vault_passphrase', 'vault_passphrase_confirmation', 'vault_password', 'vault_login', 'vault_notes', 'vault_url'] as $field) {
            $this->assertArrayNotHasKey($field, session()->getOldInput());
        }
    }
}
