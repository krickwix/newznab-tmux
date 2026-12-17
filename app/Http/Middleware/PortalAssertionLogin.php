<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Events\UserLoggedIn;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Logs a guest in from media-portal's signed X-Portal-Assertion header.
 *
 * Format (see mediahome apps/portal ApiAssertionSigner):
 *   v1.<b64url(payload json)>.<b64url(HMAC-SHA256(key, "v1." + payload part))>
 *   payload {"sub":portalUserId,"adm":bool,"app":appId,"iat":unix,"exp":unix}
 *
 * The HMAC key is shared only by the portal and this app, so a header sent on
 * a direct request (bypassing Traefik) cannot be forged; a captured one is
 * only replayable until its short expiry.
 */
final class PortalAssertionLogin
{
    public const HEADER = 'X-Portal-Assertion';

    public function handle(Request $request, Closure $next): Response
    {
        $raw = (string) $request->header(self::HEADER, '');

        if ($raw !== '' && $request->hasSession() && Auth::guard()->guest()) {
            $user = $this->userFor($raw);
            if ($user !== null) {
                $this->login($request, $user);
            }
        }

        return $next($request);
    }

    private function userFor(string $assertion): ?User
    {
        $key = self::decodeBase64Url((string) config('portal_sso.key', ''));
        $users = self::parseUserMap((string) config('portal_sso.users', ''));
        if ($key === null || strlen($key) < 32 || $users === []) {
            return null;
        }

        $payload = self::verify(
            $assertion,
            $key,
            (string) config('portal_sso.app', 'nntmux'),
            time(),
            max(0, (int) config('portal_sso.leeway', 30)),
        );
        if ($payload === null) {
            Log::warning('Portal SSO: rejected X-Portal-Assertion');

            return null;
        }

        $username = $users[$payload['sub']] ?? null;
        if ($username === null) {
            return null;
        }

        $user = User::query()->where('username', $username)->first();
        if ($user === null) {
            Log::warning('Portal SSO: mapped NNTmux user does not exist', ['username' => $username]);
        }

        return $user;
    }

    private function login(Request $request, User $user): void
    {
        Auth::guard()->login($user);
        $request->session()->regenerate();

        // Join the account's current session generation instead of rotating
        // it, so an SSO login does not log the user's other devices out.
        $token = (string) ($user->session_token ?? '');
        if ($token !== '') {
            $request->session()->put('session_token_web', $token);
        }

        // The portal login is a passkey, so it satisfies NNTmux's own 2FA.
        $twoFactor = (string) config('google2fa.session_var', 'google2fa');
        $request->session()->put($twoFactor, true);
        $request->session()->put($twoFactor.'.auth.passed_at', time());

        $ip = config('nntmux:settings.store_user_ip') ? (string) $request->ip() : '';
        event(new UserLoggedIn($user, $ip));

        Log::info('Portal SSO: logged in', ['username' => $user->username]);
    }

    /**
     * @return array{sub: string, app: string, iat: int, exp: int}|null
     */
    public static function verify(string $assertion, string $key, string $app, int $now, int $leeway): ?array
    {
        $parts = explode('.', $assertion);
        if (count($parts) !== 3 || $parts[0] !== 'v1' || $parts[1] === '' || $parts[2] === '') {
            return null;
        }

        $signature = self::decodeBase64Url($parts[2]);
        $expected = hash_hmac('sha256', 'v1.'.$parts[1], $key, true);
        if ($signature === null || ! hash_equals($expected, $signature)) {
            return null;
        }

        $json = self::decodeBase64Url($parts[1]);
        $payload = $json === null ? null : json_decode($json, true);
        if (! is_array($payload)
            || ! is_string($payload['sub'] ?? null) || $payload['sub'] === ''
            || ($payload['app'] ?? null) !== $app
            || ! is_int($payload['iat'] ?? null)
            || ! is_int($payload['exp'] ?? null)) {
            return null;
        }

        if ($now > $payload['exp'] + $leeway || $now < $payload['iat'] - $leeway) {
            return null;
        }

        return [
            'sub' => $payload['sub'],
            'app' => $payload['app'],
            'iat' => $payload['iat'],
            'exp' => $payload['exp'],
        ];
    }

    /**
     * @return array<string, string> portal user id => NNTmux username
     */
    public static function parseUserMap(string $value): array
    {
        $map = [];
        foreach (explode(',', $value) as $pair) {
            [$sub, $username] = array_pad(explode(':', trim($pair), 2), 2, '');
            $sub = trim($sub);
            $username = trim($username);
            if ($sub !== '' && $username !== '') {
                $map[$sub] = $username;
            }
        }

        return $map;
    }

    public static function decodeBase64Url(string $value): ?string
    {
        $value = trim($value);
        if ($value === '' || preg_match('/^[A-Za-z0-9_-]+={0,2}$/', $value) !== 1) {
            return null;
        }

        $decoded = base64_decode(strtr(rtrim($value, '='), '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}
