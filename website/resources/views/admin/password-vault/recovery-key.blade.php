@extends('admin.layout')
@section('title', 'Vault recovery key')
@section('content')
<section class="panel panel-content" data-password-vault data-vault-home="{{ route('admin.password-vault.index') }}" data-vault-expires="{{ $expiresAt }}" data-vault-now="{{ now()->timestamp }}">
    <p class="text-muted" data-vault-countdown></p>
    <p>Save this key in a private location outside the vault. This is the only time it is displayed.</p>
    <p><code data-recovery-key>{{ $code }}</code></p>
    <a class="btn btn-primary" href="{{ route('admin.password-vault.index') }}">Back to vault</a>
</section>
<script defer src="{{ asset('admin-assets/password-vault.js') }}?v={{ filemtime(public_path('admin-assets/password-vault.js')) }}"></script>
@endsection
