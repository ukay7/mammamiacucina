<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Cookie as ResponseCookie;

class PasswordVaultSession
{
    public const COOKIE = 'mmc_password_vault';

    private const PATH = '/admin/password-vault';

    private const MINUTES = 10;

    public function open(Request $request, #[\SensitiveParameter] string $key): void
    {
        $token = bin2hex(random_bytes(32));
        $expires = now()->addMinutes(self::MINUTES);
        abort_unless(Cache::put($this->binding($request), hash('sha256', $token), $expires), 503, 'The vault session is unavailable.');

        // Laravel encrypts this HttpOnly cookie. The server cache holds only a short-lived token hash.
        $cookie = json_encode(['key' => base64_encode($key), 'token' => $token, 'expires' => $expires->getTimestamp()], JSON_THROW_ON_ERROR);
        $this->queueCookie($request, $cookie, $expires->getTimestamp());
    }

    public function current(Request $request): ?array
    {
        $value = $request->cookie(self::COOKIE);
        $data = is_string($value) ? json_decode($value, true) : null;
        if (! is_array($data) || ! is_int($data['expires'] ?? null) || $data['expires'] <= now()->getTimestamp()
            || ! is_string($data['token'] ?? null) || ! is_string($data['key'] ?? null)) {
            return null;
        }

        $tokenHash = Cache::get($this->binding($request));
        $key = base64_decode($data['key'], true);
        if (! is_string($tokenHash) || ! hash_equals($tokenHash, hash('sha256', $data['token'])) || $key === false || strlen($key) !== 32) {
            return null;
        }

        return ['key' => $key, 'expires' => $data['expires']];
    }

    public function close(Request $request): void
    {
        Cache::forget($this->binding($request));
        $this->queueCookie($request, null, 1);
    }

    private function queueCookie(Request $request, #[\SensitiveParameter] ?string $value, int $expires): void
    {
        Cookie::queue(new ResponseCookie(self::COOKIE, $value, $expires, self::PATH, null,
            $request->isSecure() || app()->isProduction(), true, false, ResponseCookie::SAMESITE_STRICT));
    }

    private function binding(Request $request): string
    {
        $user = $request->user();

        $wrappedKey = DB::table('password_vaults')->where('id', 1)->value('wrapped_key');
        return 'password-vault:'.hash('sha256', implode("\0", [$user->id, $request->session()->getId(), $user->getAuthPassword(), $wrappedKey]));
    }
}
