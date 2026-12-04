@extends('admin.layout')
@section('title', $entry === null ? 'Add vault entry' : 'Edit vault entry')
@push('styles')
    <link rel="stylesheet" href="{{ asset('admin-assets/password-vault.css') }}?v={{ filemtime(public_path('admin-assets/password-vault.css')) }}">
@endpush
@section('content')
<div class="vault-page vault-entry-page" data-password-vault data-vault-home="{{ route('admin.password-vault.index') }}"
    data-vault-expires="{{ $expiresAt }}" data-vault-now="{{ now()->getTimestamp() }}">
    <div class="vault-toolbar mb-3">
        <a href="{{ route('admin.password-vault.index') }}"><i class="fas fa-arrow-left" aria-hidden="true"></i> Password Vault</a>
        <div class="vault-actions">
            <span class="text-muted" data-vault-countdown>Locks after 10 minutes.</span>
            <form method="post" action="{{ route('admin.password-vault.lock') }}" data-vault-lock data-confirm="Lock the vault for this session?">
                @csrf
                <button class="btn btn-outline-primary" type="submit"><i class="fas fa-lock" aria-hidden="true"></i> Lock vault</button>
            </form>
        </div>
    </div>

    @if($entry !== null)
        <section class="panel panel-content" aria-labelledby="vault-saved-password" data-vault-reveal-panel>
            <h2 id="vault-saved-password">Saved password</h2>
            <div class="vault-password-line">
                <span class="vault-password-mask" aria-label="Password hidden" data-vault-mask>••••••••</span>
                <code class="vault-password-value" id="vault-password-value" data-vault-value hidden></code>
                <div class="vault-actions">
                    <button class="btn btn-outline-primary" type="button" data-vault-reveal="{{ route('admin.password-vault.reveal', $entry['id']) }}" aria-controls="vault-password-value"><i class="fas fa-eye" aria-hidden="true"></i> Reveal password</button>
                    <button class="btn btn-outline-primary" type="button" data-vault-hide hidden>Hide password</button>
                    <button class="btn btn-outline-primary" type="button" data-vault-copy hidden>Copy password</button>
                </div>
            </div>
            <p class="text-muted mt-2 mb-0" data-vault-reveal-status role="status"></p>
        </section>
    @endif

    <section class="panel panel-content" aria-labelledby="vault-entry-details">
        <h2 id="vault-entry-details">Entry details</h2>
        <form method="post" action="{{ $entry === null ? route('admin.password-vault.store') : route('admin.password-vault.update', $entry['id']) }}"
            autocomplete="off" data-vault-entry-form>
            @csrf
            @if($entry !== null) @method('PATCH') @endif
            <div class="vault-fields">
                <div class="form-group">
                    <label for="vault-title">Title</label>
                    <input class="form-control" id="vault-title" name="vault_title" type="text" value="{{ $entry['title'] ?? '' }}" maxlength="160" required>
                </div>
                <div class="form-group">
                    <label for="vault-login">Login</label>
                    <input class="form-control" id="vault-login" name="vault_login" type="text" value="{{ $entry['login'] ?? '' }}" maxlength="255" spellcheck="false" autocapitalize="off">
                </div>
                <div class="form-group">
                    <label for="vault-entry-password">{{ $entry === null ? 'Password' : 'Replacement password' }}</label>
                    <input class="form-control" id="vault-entry-password" name="vault_password" type="password" autocomplete="new-password" spellcheck="false" maxlength="2048"
                        @if($entry === null) required @else aria-describedby="vault-password-help" @endif>
                    @if($entry !== null)<small id="vault-password-help" class="form-text text-muted">Leave blank to keep the saved password.</small>@endif
                </div>
                <div class="form-group">
                    <label for="vault-url">Website URL</label>
                    <input class="form-control" id="vault-url" name="vault_url" type="url" value="{{ $entry['url'] ?? '' }}" maxlength="2048" spellcheck="false" autocapitalize="off">
                </div>
            </div>
            <div class="form-group">
                <label for="vault-notes">Notes</label>
                <textarea class="form-control" id="vault-notes" name="vault_notes" rows="4" maxlength="4000">{{ $entry['notes'] ?? '' }}</textarea>
            </div>
            <div class="vault-actions">
                <button class="btn btn-primary" type="submit">{{ $entry === null ? 'Add entry' : 'Save changes' }}</button>
                <a class="btn btn-outline-primary" href="{{ route('admin.password-vault.index') }}">Cancel</a>
            </div>
        </form>
    </section>

    @if($entry !== null)
        <form method="post" action="{{ route('admin.password-vault.destroy', $entry['id']) }}" data-confirm="Permanently delete this vault entry?">
            @csrf
            @method('DELETE')
            <button class="btn btn-outline-danger" type="submit">Delete entry</button>
        </form>
    @endif
</div>
<script defer src="{{ asset('admin-assets/password-vault.js') }}?v={{ filemtime(public_path('admin-assets/password-vault.js')) }}"></script>
@endsection
