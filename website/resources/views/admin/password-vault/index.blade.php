@extends('admin.layout')
@section('title', 'Password Vault')
@push('styles')
    <link rel="stylesheet" href="{{ asset('admin-assets/password-vault.css') }}?v={{ filemtime(public_path('admin-assets/password-vault.css')) }}">
@endpush
@section('content')
<div class="vault-page" data-password-vault data-vault-home="{{ route('admin.password-vault.index') }}"
    @if($unlocked) data-vault-expires="{{ $expiresAt }}" data-vault-now="{{ now()->getTimestamp() }}" @endif>
    @if($unlocked)
        <section class="panel panel-content">
            <div class="vault-toolbar mb-3">
                <div>
                    <h2 class="mb-1">Shared entries</h2>
                    <p class="text-muted mb-0" data-vault-countdown>Locks after 10 minutes.</p>
                </div>
                <div class="vault-actions">
                    <form method="post" action="{{ route('admin.password-vault.lock') }}" data-vault-lock data-confirm="Lock the vault for this session?">
                        @csrf
                        <button class="btn btn-outline-primary" type="submit"><i class="fas fa-lock" aria-hidden="true"></i> Lock vault</button>
                    </form>
                    <a class="btn btn-primary" href="{{ route('admin.password-vault.create') }}"><i class="fas fa-plus" aria-hidden="true"></i> Add entry</a>
                </div>
            </div>

            <details class="mb-3">
                <summary>Vault recovery key</summary>
                <form method="post" action="{{ route('admin.password-vault.enrollRecovery') }}" autocomplete="off">
                    @csrf
                    <p>Keep this one-time key offline. Generating a key replaces any previous recovery key.</p>
                    <label>Your admin account password <input class="form-control" type="password" name="vault_admin_password" autocomplete="current-password" required></label>
                    <label>New vault password (optional)<input class="form-control" type="password" name="vault_passphrase" minlength="10" maxlength="512" autocomplete="new-password"></label>
                    <label>Confirm new vault password<input class="form-control" type="password" name="vault_passphrase_confirmation" maxlength="512" autocomplete="new-password"></label>
                    <button class="btn btn-outline-primary">Generate recovery key</button>
                </form>
            </details>

            @if($entries === [])
                <p class="mb-0">No entries yet.</p>
            @else
                <div class="form-group vault-search" data-vault-search-field hidden>
                    <label for="vault-search">Search entries</label>
                    <input class="form-control" id="vault-search" type="search" autocomplete="off" placeholder="Title, login or website" data-vault-search>
                </div>
                <div class="table-responsive">
                    <table class="table vault-entries mb-0">
                        <thead><tr><th scope="col">Entry</th><th scope="col">Login</th><th scope="col">Website</th></tr></thead>
                        <tbody>
                            @foreach($entries as $entry)
                                <tr data-vault-row>
                                    <th scope="row"><a href="{{ route('admin.password-vault.edit', $entry['id']) }}">{{ $entry['title'] }}</a></th>
                                    <td>{{ $entry['login'] ?? '' }}</td>
                                    <td>{{ $entry['url'] ?? '' }}</td>
                                </tr>
                            @endforeach
                            <tr data-vault-no-results hidden><td colspan="3">No entries match your search.</td></tr>
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    @else
        <section class="panel panel-content vault-unlock">
            <h2><i class="fas fa-lock" aria-hidden="true"></i> {{ $initialized ? 'Unlock the shared vault' : 'Set up the shared vault' }}</h2>
            <p class="text-muted">Your admin password verifies your account. The master passphrase unlocks the shared vault.</p>
            @unless($initialized)
                <p id="vault-passphrase-help">Use at least 16 characters and keep the passphrase safe. After setup, generate a recovery key and keep it somewhere private.</p>
            @endunless
            <form method="post" action="{{ route($initialized ? 'admin.password-vault.unlock' : 'admin.password-vault.setup') }}" autocomplete="off">
                @csrf
                <div class="form-group">
                    <label for="vault-admin-password">Your admin account password</label>
                    <input class="form-control" id="vault-admin-password" name="vault_admin_password" type="password" autocomplete="current-password" maxlength="4096" required>
                </div>
                <div class="form-group">
                    <label for="vault-master-passphrase">Vault master passphrase</label>
                    <input class="form-control" id="vault-master-passphrase" name="vault_passphrase" type="password" autocomplete="{{ $initialized ? 'off' : 'new-password' }}" maxlength="512"
                        @unless($initialized) minlength="16" aria-describedby="vault-passphrase-help" @endunless required>
                </div>
                @unless($initialized)
                    <div class="form-group">
                        <label for="vault-passphrase-confirmation">Confirm vault master passphrase</label>
                        <input class="form-control" id="vault-passphrase-confirmation" name="vault_passphrase_confirmation" type="password" autocomplete="new-password" minlength="16" maxlength="512" required>
                    </div>
                @endunless
                <button class="btn btn-primary" type="submit">{{ $initialized ? 'Unlock vault' : 'Set up vault' }}</button>
            </form>
            @if($recoveryEnabled)
                <details class="mt-3"><summary>Reset vault password with recovery key</summary>
                    <form method="post" action="{{ route('admin.password-vault.recover') }}" autocomplete="off">
                        @csrf
                        <label>Your admin account password <input class="form-control" type="password" name="vault_admin_password" autocomplete="current-password" required></label>
                        <label>One-time recovery key <input class="form-control" type="password" name="vault_recovery_code" maxlength="64" required></label>
                        <label>New vault passphrase <input class="form-control" type="password" name="vault_passphrase" minlength="10" maxlength="512" autocomplete="new-password" required></label>
                        <label>Confirm vault passphrase <input class="form-control" type="password" name="vault_passphrase_confirmation" minlength="10" maxlength="512" autocomplete="new-password" required></label>
                        <button class="btn btn-primary">Reset vault password</button>
                    </form>
                </details>
            @elseif($initialized)
                <p class="mt-3">Unlock with the current passphrase to set up recovery.</p>
            @endif
        </section>
    @endif
</div>
<script defer src="{{ asset('admin-assets/password-vault.js') }}?v={{ filemtime(public_path('admin-assets/password-vault.js')) }}"></script>
@endsection
