<?php

/*
|--------------------------------------------------------------------------
| パスキー（WebAuthn）
|--------------------------------------------------------------------------
| パスキーは「ドメイン（rp_id）」に結び付く。VM・デモ・本番では別々になり、
| VM で作ったパスキーは本番では使えない（/home/yoshi/CLAUDE.md のログイン仕様）。
|
| rp_id   … パスキーを結び付けるドメイン。既定は APP_URL のホスト名。
|            IP アドレスは使えない（ブラウザが拒否する）ので、VM で試すときは
|            Tailscale Funnel のホスト名を WEBAUTHN_RP_ID に入れる。
| origins … ブラウザが報告する接続元として許すもの（カンマ区切り）。
|            既定は APP_URL のスキーム＋ホスト（＋ポート）。
*/

$appUrl = (string) env('APP_URL', 'http://localhost');
$parsed = parse_url($appUrl) ?: [];
$defaultOrigin = ($parsed['scheme'] ?? 'https').'://'.($parsed['host'] ?? 'localhost')
    .(isset($parsed['port']) ? ':'.$parsed['port'] : '');

return [

    'rp_id' => env('WEBAUTHN_RP_ID') ?: ($parsed['host'] ?? 'localhost'),

    'rp_name' => env('WEBAUTHN_RP_NAME') ?: 'Takumi Web Services',

    'origins' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) (env('WEBAUTHN_ORIGINS') ?: $defaultOrigin))
    ))),

    // ブラウザの認証画面を出しておく時間（ミリ秒）。
    'timeout' => 120000,

    // 発行した challenge の有効期間（秒）。timeout より少し長くする。
    'ceremony_ttl' => 180,

];
