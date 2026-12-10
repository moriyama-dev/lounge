<?php

/*
 * 一括の請求書（案件ごとに developer が発行するもの。サブスクは Stripe が請求する）。
 */
return [

    // 通貨（ISO 4217、小文字）。顧客はカナダの会社だけなので、サブスクと同じ CAD（2026-12-09 決定）。
    'currency' => strtolower((string) env('STRIPE_CURRENCY', 'cad')),

    /*
     * 請求書・領収書の発行者欄。
     * 名前・連絡先は個人情報なので、コード（公開リポジトリ）や画面の辞書には書かず、.env にだけ置く。
     * 値は、その請求書を見られる人にだけ API で返す（BillingController::invoice）。
     * GST/HST の登録番号は config/tax.php の registration_number（GST_HST_NUMBER）。
     */
    'issuer' => [
        // 空（INVOICE_ISSUER_NAME= の行だけ）でも屋号を出す。
        'name' => env('INVOICE_ISSUER_NAME') ?: 'Takumi Web Services',
        // 担当者の名前。日本語の画面では _JA があればそちらを出す。
        'contact' => env('INVOICE_ISSUER_CONTACT'),
        'contact_ja' => env('INVOICE_ISSUER_CONTACT_JA'),
        'email' => env('INVOICE_ISSUER_EMAIL'),
    ],

];
