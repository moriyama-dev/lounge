<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Cloudflare Turnstile（ログイン画面の公開フォームの bot 避け）。
 * 鍵は .env の TURNSTILE_SITE_KEY（画面に出す公開の鍵）と TURNSTILE_SECRET_KEY（サーバーだけ）。
 * 秘密の鍵が無い環境（VM の一部・テスト）では確認を省く。本番は deploy.sh が鍵の有無を確かめる。
 */
class Turnstile
{
    public function enabled(): bool
    {
        return filled(config('services.turnstile.secret_key')) && filled(config('services.turnstile.site_key'));
    }

    public function siteKey(): ?string
    {
        return $this->enabled() ? config('services.turnstile.site_key') : null;
    }

    public function verify(?string $token, ?string $ip): bool
    {
        if (! $this->enabled()) {
            return true;
        }
        if (! is_string($token) || $token === '' || strlen($token) > 2048) {
            return false;
        }

        try {
            $res = Http::asForm()->timeout(10)->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                'secret' => config('services.turnstile.secret_key'),
                'response' => $token,
                'remoteip' => $ip,
            ]);

            return (bool) $res->json('success');
        } catch (Throwable $e) {
            // Cloudflare に届かないときは通さない（公開フォームなので、開けっ放しにしない）。
            Log::warning('turnstile verify failed', ['error' => $e->getMessage()]);

            return false;
        }
    }
}
