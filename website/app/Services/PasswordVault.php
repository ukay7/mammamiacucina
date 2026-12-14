<?php

namespace App\Services;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use JsonException;
use RuntimeException;
use SensitiveParameter;
use SodiumException;

class PasswordVault
{
    private const VAULT_ID = 1;
    private const KEY_BYTES = 32;
    private const VERSION = "\x01";
    private const WRAPPED_KEY_CONTEXT = 'mmc/password-vault/v1/wrapped-key';
    private const ENTRY_CONTEXT = 'mmc/password-vault/v1/entry/';
    private const FIELDS = ['title', 'login', 'password', 'url', 'notes'];
    private const LIST_FIELDS = ['id' => true, 'title' => true, 'login' => true, 'url' => true];

    public function available(): bool
    {
        return extension_loaded('sodium')
            && defined('SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13')
            && function_exists('sodium_crypto_pwhash')
            && function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt')
            && function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_decrypt')
            && function_exists('sodium_memzero');
    }

    public function initialized(): bool
    {
        return DB::table('password_vaults')->where('id', self::VAULT_ID)->exists();
    }

    public function initialize(#[SensitiveParameter] string $passphrase): ?string
    {
        $this->requireSodium();
        if ($this->initialized()) {
            return null;
        }

        $key = random_bytes(self::KEY_BYTES);
        $columns = $this->wrapForPassphrase($key, $passphrase);

        try {
            DB::table('password_vaults')->insert($columns + [
                'id' => self::VAULT_ID,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            // The first insert wins when two administrators initialize at the same time.
            sodium_memzero($key);

            return null;
        }

        return $key;
    }

    public function unlock(#[SensitiveParameter] string $passphrase): ?string
    {
        $this->requireSodium();
        $vault = DB::table('password_vaults')->where('id', self::VAULT_ID)->first();
        if ($vault === null) {
            return null;
        }

        $salt = base64_decode($vault->salt, true);
        if ($salt === false || strlen($salt) !== SODIUM_CRYPTO_PWHASH_SALTBYTES) {
            return null;
        }

        $wrappingKey = $this->deriveKey($passphrase, $salt);
        try {
            $key = $this->decrypt($vault->wrapped_key, $wrappingKey, self::WRAPPED_KEY_CONTEXT);
        } finally {
            sodium_memzero($wrappingKey);
        }

        return $key !== null && strlen($key) === self::KEY_BYTES ? $key : null;
    }

    public function recoveryEnabled(): bool
    {
        return DB::table('password_vaults')->where('id', self::VAULT_ID)->whereNotNull('recovery_wrapped_key')->exists();
    }

    public function enrollRecovery(#[SensitiveParameter] string $key, #[SensitiveParameter] ?string $passphrase = null): string
    {
        $this->requireKey($key);
        $code = random_bytes(self::KEY_BYTES);
        $wrapped = $this->encrypt($key, $code, self::WRAPPED_KEY_CONTEXT.'/recovery');
        $changes = $passphrase === null ? [] : $this->wrapForPassphrase($key, $passphrase);
        DB::table('password_vaults')->where('id', self::VAULT_ID)->update($changes + ['recovery_wrapped_key' => $wrapped, 'updated_at' => now()]);

        return bin2hex($code);
    }

    public function recover(#[SensitiveParameter] string $code, #[SensitiveParameter] string $passphrase): bool
    {
        if (strlen($code) !== 64 || !ctype_xdigit($code)) return false;

        return DB::transaction(function () use ($code, $passphrase) {
            $query = DB::table('password_vaults')->where('id', self::VAULT_ID);
            $wrapped = $query->lockForUpdate()->value('recovery_wrapped_key');
            if (!$wrapped) return false;
            $key = $this->decrypt($wrapped, hex2bin($code), self::WRAPPED_KEY_CONTEXT.'/recovery');
            if ($key === null) return false;

            try {
                $query->update($this->wrapForPassphrase($key, $passphrase) + ['recovery_wrapped_key' => null, 'updated_at' => now()]);
            } finally {
                sodium_memzero($key);
            }
            return true;
        }, 3);
    }

    private function wrapForPassphrase(#[SensitiveParameter] string $key, #[SensitiveParameter] string $passphrase): array
    {
        $salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
        $wrappingKey = $this->deriveKey($passphrase, $salt);
        try {
            return ['salt' => base64_encode($salt), 'wrapped_key' => $this->encrypt($key, $wrappingKey, self::WRAPPED_KEY_CONTEXT)];
        } finally {
            sodium_memzero($wrappingKey);
        }
    }

    public function entries(#[SensitiveParameter] string $key): array
    {
        $this->requireKey($key);

        return DB::table('password_vault_entries')->orderByDesc('created_at')->orderBy('id')->get(['id', 'ciphertext'])
            ->map(fn ($row) => array_intersect_key($this->decryptEntry($row, $key), self::LIST_FIELDS))->all();
    }

    public function entry(string $id, #[SensitiveParameter] string $key): array
    {
        $this->requireKey($key);
        $row = DB::table('password_vault_entries')->where('id', $id)->first(['id', 'ciphertext']);
        abort_if($row === null, 404);

        return $this->decryptEntry($row, $key);
    }

    public function create(#[SensitiveParameter] string $key, #[SensitiveParameter] array $fields): string
    {
        $this->requireKey($key);
        if (! $this->initialized()) {
            throw new RuntimeException('The password vault is not set up.');
        }

        $id = (string) Str::uuid();
        DB::table('password_vault_entries')->insert([
            'id' => $id,
            'ciphertext' => $this->encryptEntry($id, $key, $fields),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    public function update(string $id, #[SensitiveParameter] string $key, #[SensitiveParameter] array $fields): void
    {
        $this->requireKey($key);
        if (($fields['password'] ?? '') === '') {
            unset($fields['password']);
        }

        DB::transaction(function () use ($id, $key, $fields) {
            $row = DB::table('password_vault_entries')->where('id', $id)->lockForUpdate()->first(['id', 'ciphertext']);
            abort_if($row === null, 404);
            $values = $fields + $this->decryptEntry($row, $key);
            DB::table('password_vault_entries')->where('id', $id)->update([
                'ciphertext' => $this->encryptEntry($row->id, $key, $values),
                'updated_at' => now(),
            ]);
        }, 3);
    }

    public function delete(string $id): void
    {
        $this->requireSodium();
        abort_unless(DB::table('password_vault_entries')->where('id', $id)->delete() === 1, 404);
    }

    private function requireSodium(): void
    {
        if (! $this->available()) {
            throw new RuntimeException('Password vault encryption is unavailable.');
        }
    }

    private function requireKey(#[SensitiveParameter] string $key): void
    {
        $this->requireSodium();
        if (strlen($key) !== self::KEY_BYTES) {
            throw new RuntimeException('The password vault must be unlocked.');
        }
    }

    private function deriveKey(#[SensitiveParameter] string $passphrase, string $salt): string
    {
        try {
            // Version 1 uses Argon2id with two passes and 64 MiB of memory.
            return sodium_crypto_pwhash(self::KEY_BYTES, $passphrase, $salt, 2, 64 * 1024 * 1024, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
        } catch (SodiumException) {
            throw new RuntimeException('Unable to derive the password vault key.');
        }
    }

    private function encrypt(#[SensitiveParameter] string $plaintext, #[SensitiveParameter] string $key, string $context): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        try {
            return base64_encode(self::VERSION.$nonce.sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, $context, $nonce, $key));
        } catch (SodiumException) {
            throw new RuntimeException('Unable to encrypt password vault data.');
        }
    }

    private function decrypt(string $envelope, #[SensitiveParameter] string $key, string $context): ?string
    {
        $packed = base64_decode($envelope, true);
        $nonceLength = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if ($packed === false || strlen($packed) < 1 + $nonceLength + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES
            || $packed[0] !== self::VERSION) {
            return null;
        }

        try {
            $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
                substr($packed, 1 + $nonceLength), $context, substr($packed, 1, $nonceLength), $key,
            );
        } catch (SodiumException) {
            return null;
        }

        return $plaintext === false ? null : $plaintext;
    }

    private function encryptEntry(string $id, #[SensitiveParameter] string $key, #[SensitiveParameter] array $fields): string
    {
        $entry = [];
        foreach (self::FIELDS as $field) {
            $value = $fields[$field] ?? '';
            if (! is_string($value)) {
                throw new RuntimeException('Invalid password vault entry.');
            }
            $entry[$field] = $value;
        }

        try {
            $plaintext = json_encode($entry, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException) {
            throw new RuntimeException('Invalid password vault entry.');
        }
        try {
            return $this->encrypt($plaintext, $key, self::ENTRY_CONTEXT.$id);
        } finally {
            sodium_memzero($plaintext);
        }
    }

    private function decryptEntry(object $row, #[SensitiveParameter] string $key): array
    {
        $plaintext = $this->decrypt($row->ciphertext, $key, self::ENTRY_CONTEXT.$row->id);
        if ($plaintext === null) {
            throw new RuntimeException('Unable to open the password vault entry.');
        }
        try {
            $fields = json_decode($plaintext, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Unable to open the password vault entry.');
        } finally {
            sodium_memzero($plaintext);
        }
        if (! is_array($fields) || array_keys($fields) !== self::FIELDS || count(array_filter($fields, 'is_string')) !== count(self::FIELDS)) {
            throw new RuntimeException('Unable to open the password vault entry.');
        }

        return ['id' => $row->id] + $fields;
    }
}
