<?php

/*
 * 売上にかける税（GST/HST）。
 *
 * Takumi Web Services は GST/HST に登録している。Web 制作・保守などのサービスの税は、
 * お客さんの事業所がある州・準州で決まる（オンタリオなら HST 13%）。会社ごとの州は
 * companies.tax_region に持ち、ここの表で率を引く（App\Services\SalesTax）。
 * サブスクの金額は税抜きで持ち、Stripe が請求のたびにこの率の税を上乗せする。
 *
 * - 率は 2026-12 時点（CRA の GST/HST の表。ノバスコシアは 2025-04-01 から 14%）。
 *   変わったらここを直す。Stripe の税率は後から率を変えられないので、新しい率は
 *   Stripe 側に別の税率として自動で作られ、稼働中のサブスクには毎日の照合
 *   （subscriptions:sync）で次回の請求から反映される。
 * - 州の売上税（BC・SK・MB の PST、ケベックの QST）は含めない。その州で登録したら足す。
 * - カナダ国外のお客さん（輸出のゼロ税率など）は条件があるので、まだ扱わない。
 */
return [

    // 自社の GST/HST 登録番号（例: 123456789RT0001）。Stripe の請求書・領収書に載る。
    // GitHub に載せないため .env にだけ書く。空なら番号なしで請求する。
    'registration_number' => env('GST_HST_NUMBER'),

    // 新しく作る会社の州。
    'default_region' => 'ON',

    'regions' => [
        'ON' => ['label' => 'HST', 'rate' => 13.0],
        'NB' => ['label' => 'HST', 'rate' => 15.0],
        'NL' => ['label' => 'HST', 'rate' => 15.0],
        'NS' => ['label' => 'HST', 'rate' => 14.0],
        'PE' => ['label' => 'HST', 'rate' => 15.0],
        'AB' => ['label' => 'GST', 'rate' => 5.0],
        'BC' => ['label' => 'GST', 'rate' => 5.0],
        'MB' => ['label' => 'GST', 'rate' => 5.0],
        'NT' => ['label' => 'GST', 'rate' => 5.0],
        'NU' => ['label' => 'GST', 'rate' => 5.0],
        'QC' => ['label' => 'GST', 'rate' => 5.0],
        'SK' => ['label' => 'GST', 'rate' => 5.0],
        'YT' => ['label' => 'GST', 'rate' => 5.0],
    ],

];
