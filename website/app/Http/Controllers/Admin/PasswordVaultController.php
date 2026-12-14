<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\{PasswordVault, PasswordVaultSession};
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class PasswordVaultController extends Controller
{
    public function __construct(private PasswordVault $vault, private PasswordVaultSession $sessions) {}

    public function index(Request $request)
    {
        $initialized = $this->vault->initialized();
        $grant = $initialized ? $this->sessions->current($request) : null;

        return view('admin.password-vault.index', [
            'initialized' => $initialized,
            'recoveryEnabled' => $initialized && $this->vault->recoveryEnabled(),
            'unlocked' => $grant !== null,
            'expiresAt' => $grant['expires'] ?? null,
            'entries' => $grant === null ? [] : $this->vault->entries($grant['key']),
        ]);
    }

    public function setup(Request $request)
    {
        if ($this->vault->initialized()) {
            throw ValidationException::withMessages(['vault' => 'The vault has already been set up. Use Unlock vault.']);
        }
        $data = $request->validate([
            'vault_admin_password' => 'required|string|max:4096',
            'vault_passphrase' => 'required|string|min:16|max:512|confirmed',
        ]);
        $this->checkAccountPassword($request, $data['vault_admin_password']);
        if (trim($data['vault_passphrase']) === '' || hash_equals($data['vault_admin_password'], $data['vault_passphrase'])) {
            throw ValidationException::withMessages(['vault' => 'Choose a vault passphrase different from your account password.']);
        }

        $key = $this->vault->initialize($data['vault_passphrase']);
        if ($key === null) {
            throw ValidationException::withMessages(['vault' => 'The vault has already been set up. Use Unlock vault.']);
        }

        $this->sessions->open($request, $key);
        $this->audit($request, 'initialized');

        return $this->indexRedirect('Password Vault set up and unlocked.');
    }

    public function unlock(Request $request)
    {
        $data = $request->validate([
            'vault_admin_password' => 'required|string|max:4096',
            'vault_passphrase' => 'required|string|max:512',
        ]);
        $this->checkAccountPassword($request, $data['vault_admin_password']);
        $key = $this->vault->unlock($data['vault_passphrase']);
        if ($key === null) {
            $this->authenticationFailed($request);
        }

        $this->sessions->open($request, $key);
        $this->audit($request, 'unlocked');

        return $this->indexRedirect('Password Vault unlocked.');
    }

    public function enrollRecovery(Request $request)
    {
        $data = $request->validate([
            'vault_admin_password' => 'required|string|max:4096',
            'vault_passphrase' => 'nullable|string|min:10|max:512|confirmed|different:vault_admin_password|regex:/\S/',
        ]);
        $this->checkAccountPassword($request, $data['vault_admin_password']);
        $recovery = \Illuminate\Support\Facades\DB::transaction(function () use ($request, $data) {
            \Illuminate\Support\Facades\DB::table('password_vaults')->where('id', 1)->lockForUpdate()->firstOrFail();
            $grant = $this->grant($request);
            return [
                'code' => $this->vault->enrollRecovery($grant['key'], $data['vault_passphrase'] ?? null),
                'expiresAt' => $grant['expires'],
            ];
        });
        $this->audit($request, 'recovery_key_generated');

        return view('admin.password-vault.recovery-key', $recovery);
    }

    public function recover(Request $request)
    {
        $data = $request->validate([
            'vault_admin_password' => 'required|string|max:4096',
            'vault_recovery_code' => 'required|string|size:64',
            'vault_passphrase' => 'required|string|min:10|max:512|confirmed|different:vault_admin_password',
        ]);
        $this->checkAccountPassword($request, $data['vault_admin_password']);
        if (trim($data['vault_passphrase']) === '' || !$this->vault->recover($data['vault_recovery_code'], $data['vault_passphrase'])) {
            $this->authenticationFailed($request);
        }
        $this->sessions->close($request);
        $this->audit($request, 'passphrase_reset');
        return $this->indexRedirect('Vault password updated. Unlock the vault and generate a new recovery key.');
    }

    public function lock(Request $request)
    {
        $this->sessions->close($request);
        $this->audit($request, 'locked');

        return $this->indexRedirect('Password Vault locked.');
    }

    public function create(Request $request)
    {
        return view('admin.password-vault.entry', ['entry' => null, 'expiresAt' => $this->grant($request)['expires']]);
    }

    public function store(Request $request)
    {
        $grant = $this->grant($request);
        $entry = $this->vault->create($grant['key'], $this->fields($request, true));
        $this->audit($request, 'created', $entry);

        return $this->indexRedirect('Credential saved.');
    }

    public function edit(Request $request, string $entry)
    {
        $grant = $this->grant($request);

        return view('admin.password-vault.entry', [
            'entry' => Arr::except($this->vault->entry($entry, $grant['key']), ['password']),
            'expiresAt' => $grant['expires'],
        ]);
    }

    public function update(Request $request, string $entry)
    {
        $grant = $this->grant($request);
        $this->vault->update($entry, $grant['key'], $this->fields($request, false));
        $this->audit($request, 'updated', $entry);

        return $this->indexRedirect('Credential updated.');
    }

    public function reveal(Request $request, string $entry)
    {
        $grant = $this->grant($request);
        $secret = $this->vault->entry($entry, $grant['key'])['password'];
        $this->audit($request, 'revealed', $entry);

        return response()->json(['password' => $secret]);
    }

    public function destroy(Request $request, string $entry)
    {
        $this->grant($request);
        $this->vault->delete($entry);
        $this->audit($request, 'deleted', $entry);

        return $this->indexRedirect('Credential deleted.');
    }

    private function fields(Request $request, bool $creating): array
    {
        $data = $request->validate([
            'vault_title' => 'required|string|max:160',
            'vault_login' => 'nullable|string|max:255',
            'vault_password' => [$creating ? 'required' : 'nullable', 'string', 'max:2048'],
            'vault_url' => 'nullable|string|max:2048|url:http,https',
            'vault_notes' => 'nullable|string|max:4000',
        ]);

        return ['title' => $data['vault_title'], 'login' => $data['vault_login'] ?? '',
            'password' => $data['vault_password'] ?? null, 'url' => $data['vault_url'] ?? '', 'notes' => $data['vault_notes'] ?? ''];
    }

    private function grant(Request $request): array
    {
        $grant = $this->sessions->current($request);
        if ($grant !== null) {
            return $grant;
        }

        $message = 'Unlock Password Vault to continue.';
        throw new HttpResponseException($request->expectsJson()
            ? response()->json(['message' => $message], 423)->header('Cache-Control', 'no-store, private')
            : redirect()->route('admin.password-vault.index')->withErrors(['vault' => $message]));
    }

    private function checkAccountPassword(Request $request, #[\SensitiveParameter] string $password): void
    {
        if (! Hash::check($password, $request->user()->getAuthPassword())) {
            $this->authenticationFailed($request);
        }
    }

    private function authenticationFailed(Request $request): never
    {
        $this->audit($request, 'authentication_failed');
        throw ValidationException::withMessages(['vault' => 'The credentials could not be verified.']);
    }

    private function indexRedirect(string $message)
    {
        return redirect()->route('admin.password-vault.index')->with('status', $message);
    }

    private function audit(Request $request, string $action, ?string $entry = null): void
    {
        Log::info('password_vault', ['action' => $action, 'actor_id' => $request->user()->id, 'entry_id' => $entry]);
    }
}
