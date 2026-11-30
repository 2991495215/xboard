<?php

namespace App\Services\Auth;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class DisposableEmailDomains
{
    private const URL = 'https://raw.githubusercontent.com/disposable-email-domains/disposable-email-domains/main/disposable_email_blocklist.conf';
    private const CACHE_KEY = 'auth:disposable-email-domains';
    public const DEFAULT_TIME = '04:00';

    public function refresh(): void
    {
        $body = Http::connectTimeout(3)->timeout(10)->get(self::URL)->throw()->body();
        $domains = [];
        foreach (preg_split('/\R/', strtolower(trim($body))) as $domain) {
            if (!str_contains($domain, '.') || !filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
                throw new RuntimeException('Invalid disposable email list');
            }
            $domains[$domain] = true;
        }
        if (count($domains) < 1000 || !Cache::forever(self::CACHE_KEY, $domains)) {
            throw new RuntimeException('Could not store disposable email list');
        }
    }

    public function hasList(): bool
    {
        return Cache::has(self::CACHE_KEY);
    }

    public function blocks(string $email): bool
    {
        if (!admin_setting('email_disposable_block_enable', false)) {
            return false;
        }
        $domains = Cache::get(self::CACHE_KEY, []);
        $domain = strtolower(substr(strrchr($email, '@') ?: '', 1));
        while (($dot = strpos($domain, '.')) !== false) {
            if (isset($domains[$domain])) {
                return true;
            }
            $domain = substr($domain, $dot + 1);
        }
        return false;
    }
}
