<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * CSP の違反報告の受け口（App\Http\Controllers\Api\CspReportController）。
 * 報告をログに残すこと、トークンを残さないこと、ログを埋められないことが要点。
 */
class CspReportTest extends TestCase
{
    private function send(string $body, string $type = 'application/csp-report')
    {
        return $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => $type], $body);
    }

    public function test_a_report_uri_report_is_logged_without_tokens(): void
    {
        Log::spy();

        $this->send(json_encode(['csp-report' => [
            'document-uri' => 'https://lounge.takumi.ca/invite/SECRET-TOKEN-123?openExternalBrowser=1',
            'violated-directive' => 'script-src-elem',
            'effective-directive' => 'script-src-elem',
            'blocked-uri' => 'https://evil.example/x.js?k=SECRET-QUERY',
            'line-number' => 12,
        ]]))->assertNoContent();

        Log::shouldHaveReceived('error')->once()->withArgs(function ($message, $context) {
            $flat = json_encode($context);

            return $message === 'csp violation'
                && $context['page'] === 'https://lounge.takumi.ca/invite/…'
                && $context['directive'] === 'script-src-elem'
                && $context['blocked'] === 'https://evil.example/x.js'
                && $context['line'] === 12
                && ! str_contains($flat, 'SECRET');
        });
    }

    public function test_a_report_to_report_is_logged(): void
    {
        Log::spy();

        $this->send(json_encode([[
            'type' => 'csp-violation',
            'url' => 'https://lounge.takumi.ca/passkey-link/SECRET',
            'user_agent' => 'Chrome',
            'body' => [
                'documentURL' => 'https://lounge.takumi.ca/passkey-link/SECRET',
                'effectiveDirective' => 'img-src',
                'blockedURL' => 'https://cdn.example/a.png',
            ],
        ]]), 'application/reports+json')->assertNoContent();

        Log::shouldHaveReceived('error')->once()->withArgs(fn ($message, $context) => $context['page'] === 'https://lounge.takumi.ca/passkey-link/…'
            && $context['directive'] === 'img-src'
            && $context['blocked'] === 'https://cdn.example/a.png');
    }

    public function test_browser_extension_reports_and_junk_are_ignored(): void
    {
        Log::spy();

        $this->send(json_encode(['csp-report' => [
            'document-uri' => 'https://lounge.takumi.ca/dashboard',
            'effective-directive' => 'script-src-elem',
            'blocked-uri' => 'chrome-extension://abcdef/inject.js',
        ]]))->assertNoContent();
        $this->send('not json')->assertNoContent();
        $this->send(json_encode([['type' => 'deprecation', 'body' => []]]), 'application/reports+json')->assertNoContent();
        $this->send(str_repeat('x', 20000))->assertNoContent();

        Log::shouldNotHaveReceived('error');
    }

    public function test_it_is_rate_limited(): void
    {
        Log::spy();
        $body = json_encode(['csp-report' => ['document-uri' => 'https://x/', 'effective-directive' => 'img-src', 'blocked-uri' => 'data']]);

        for ($i = 0; $i < 20; $i++) {
            $this->send($body)->assertNoContent();
        }
        $this->send($body)->assertStatus(429);
    }
}
