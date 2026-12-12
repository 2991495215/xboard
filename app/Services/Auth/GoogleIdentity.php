<?php

namespace App\Services\Auth;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use UnexpectedValueException;

class GoogleIdentity
{
    public const CALLBACK = '/api/v1/passport/google/callback';

    public function origins(): array
    {
        $origins = array_map('trim', explode(',', (string) config('google_login.origins')));
        foreach ($origins as $origin) {
            if (!preg_match('~^https://[a-z0-9.-]+(?::[0-9]{1,5})?$~D', $origin)) {
                return [];
            }
        }
        return array_values(array_unique($origins));
    }

    public function configured(): bool
    {
        return $this->origins() !== []
            && filled(config('google_login.client_id')) && filled(config('google_login.client_secret'));
    }

    public function enabled(): bool
    {
        return $this->configured() && (bool) admin_setting('google_login_enabled', false);
    }

    public function authorizationUrl(string $origin, string $state, string $nonce, string $verifier): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
            'client_id' => config('google_login.client_id'),
            'redirect_uri' => $origin . self::CALLBACK,
            'response_type' => 'code',
            'scope' => 'openid email',
            'prompt' => 'select_account',
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => JWT::urlsafeB64Encode(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function identity(string $origin, string $code, string $verifier, string $nonce): array
    {
        $token = Http::asForm()->acceptJson()->timeout(8)->withoutRedirecting()
            ->post('https://oauth2.googleapis.com/token', [
                'code' => $code,
                'code_verifier' => $verifier,
                'client_id' => config('google_login.client_id'),
                'client_secret' => config('google_login.client_secret'),
                'redirect_uri' => $origin . self::CALLBACK,
                'grant_type' => 'authorization_code',
            ])->throw()->json('id_token');

        if (!is_string($token) || strlen($token) > 8192) {
            throw new UnexpectedValueException('Invalid Google identity token');
        }

        $header = json_decode(JWT::urlsafeB64Decode(explode('.', $token, 2)[0]), true);
        $kid = $header['kid'] ?? null;
        if (($header['alg'] ?? null) !== 'RS256' || !is_string($kid) || $kid === '' || strlen($kid) > 128) {
            throw new UnexpectedValueException('Invalid Google signing key');
        }

        $fetchKeys = static fn () =>
            Http::acceptJson()->timeout(8)->withoutRedirecting()
                ->get('https://www.googleapis.com/oauth2/v3/certs')->throw()->json();
        $keys = JWK::parseKeySet(Cache::remember('google-login:jwks', 300, $fetchKeys), 'RS256');
        if (!isset($keys[$kid])) {
            $freshKeys = $fetchKeys();
            $keys = JWK::parseKeySet($freshKeys, 'RS256');
            Cache::put('google-login:jwks', $freshKeys, 300);
        }
        $claims = JWT::decode($token, $keys);
        $client = config('google_login.client_id');

        if (!in_array($claims->iss ?? null, ['https://accounts.google.com', 'accounts.google.com'], true)
            || ($claims->aud ?? null) !== $client
            || (isset($claims->azp) && $claims->azp !== $client)
            || !is_int($claims->exp ?? null) || !is_int($claims->iat ?? null) || $claims->iat > time()
            || !is_string($claims->nonce ?? null) || !hash_equals($nonce, $claims->nonce)
            || !is_string($claims->sub ?? null) || $claims->sub === '' || strlen($claims->sub) > 255) {
            throw new UnexpectedValueException('Invalid Google identity claims');
        }

        $email = is_string($claims->email ?? null) && strlen($claims->email) <= 254 ? $claims->email : null;
        $verified = ($claims->email_verified ?? null) === true;
        return [
            'subject' => hash('sha256', $claims->sub),
            'email' => $email,
            'verified' => $verified,
            'owns_email' => $verified && $email !== null && (str_ends_with(strtolower($email), '@gmail.com')
                || (is_string($claims->hd ?? null) && $claims->hd !== '')),
        ];
    }
}
