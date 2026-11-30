<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Content-Security-Policy の違反報告の受け口（public_htaccess の report-uri / report-to）。
 *
 * CSP で止められた読み込みは利用者の画面では「何かが動かない」としか見えない。特に iPhone の
 * ホーム画面アプリでしか起きないものは、こちらから気付く手段がない。ブラウザが送ってくる
 * 報告をログに残し、許可の漏れに気付けるようにする。
 *
 * 未認証の窓口なので、受け取る量（サイズ・件数）に天井を付け、URL のクエリ（招待トークンなど）は
 * ログに残さない。ブラウザ拡張が原因の報告は、サイトの不具合ではないので捨てる。
 */
class CspReportController extends Controller
{
    private const MAX_BYTES = 16 * 1024;

    private const MAX_REPORTS = 5;

    public function __invoke(Request $request): Response
    {
        $raw = $request->getContent();
        if (strlen($raw) <= self::MAX_BYTES) {
            foreach (array_slice($this->reports(json_decode($raw, true)), 0, self::MAX_REPORTS) as $report) {
                if (! $this->fromExtension($report)) {
                    Log::error('csp violation', $report);
                }
            }
        }

        return response()->noContent();
    }

    /**
     * 2 つの書式を同じ形にそろえる。
     *  - report-uri（Safari・Firefox）: {"csp-report": {"document-uri": …, "violated-directive": …}}
     *  - report-to（Chrome）: [{"type": "csp-violation", "body": {"documentURL": …, "effectiveDirective": …}}]
     *
     * @return list<array<string, mixed>>
     */
    private function reports(mixed $data): array
    {
        if (! is_array($data)) {
            return [];
        }

        if (isset($data['csp-report']) && is_array($data['csp-report'])) {
            $r = $data['csp-report'];

            return [$this->clean([
                'page' => $r['document-uri'] ?? null,
                'directive' => $r['effective-directive'] ?? $r['violated-directive'] ?? null,
                'blocked' => $r['blocked-uri'] ?? null,
                'source' => $r['source-file'] ?? null,
                'line' => $r['line-number'] ?? null,
                'sample' => $r['script-sample'] ?? null,
                'disposition' => $r['disposition'] ?? null,
                'ua' => request()->userAgent(),
            ])];
        }

        $out = [];
        foreach ($data as $item) {
            if (! is_array($item) || ($item['type'] ?? null) !== 'csp-violation' || ! is_array($item['body'] ?? null)) {
                continue;
            }
            $b = $item['body'];
            $out[] = $this->clean([
                'page' => $b['documentURL'] ?? null,
                'directive' => $b['effectiveDirective'] ?? null,
                'blocked' => $b['blockedURL'] ?? null,
                'source' => $b['sourceFile'] ?? null,
                'line' => $b['lineNumber'] ?? null,
                'sample' => $b['sample'] ?? null,
                'disposition' => $b['disposition'] ?? null,
                'ua' => $item['user_agent'] ?? request()->userAgent(),
            ]);
        }

        return $out;
    }

    /** @param array<string, mixed> $r */
    private function clean(array $r): array
    {
        foreach (['page', 'blocked', 'source'] as $k) {
            if (is_string($r[$k])) {
                // クエリとフラグメントを落とし、招待・パスキー追加リンクのトークン（パスの中）を伏せる。
                $url = preg_replace('/[?#].*$/s', '', $r[$k]);
                $url = preg_replace('#/(invite|passkey-link)/[^/]+#', '/$1/…', $url);
                $r[$k] = mb_substr($url, 0, 300);
            }
        }
        foreach (['directive', 'sample', 'disposition', 'ua'] as $k) {
            if (is_string($r[$k])) {
                $r[$k] = mb_substr($r[$k], 0, 200);
            }
        }
        $r['line'] = is_numeric($r['line']) ? (int) $r['line'] : null;

        return array_filter($r, fn ($v) => $v !== null && $v !== '');
    }

    /** @param array<string, mixed> $r */
    private function fromExtension(array $r): bool
    {
        $scheme = '/^(chrome|moz|safari|safari-web|ms-browser)-extension:/i';

        return preg_match($scheme, (string) ($r['blocked'] ?? '')) === 1
            || preg_match($scheme, (string) ($r['source'] ?? '')) === 1;
    }
}
