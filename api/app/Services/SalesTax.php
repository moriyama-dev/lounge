<?php

namespace App\Services;

use App\Models\Company;

/**
 * 売上にかける GST/HST（config/tax.php）。会社の州から率を引く。
 *
 * 実際の税額は Stripe が請求書で計算する。ここの計算は、ポータルの画面に
 * 「税込いくらになるか」を前もって見せるためのもの。
 */
class SalesTax
{
    /** @return string[] 選べる州・準州のコード */
    public static function regions(): array
    {
        return array_keys(config('tax.regions', []));
    }

    /** @return array{region: string, label: string, rate: float}|null */
    public static function forRegion(?string $region): ?array
    {
        $region = strtoupper(trim((string) ($region ?: config('tax.default_region', 'ON'))));
        $row = config('tax.regions.'.$region);
        if (! is_array($row)) {
            return null;
        }

        return ['region' => $region, 'label' => (string) $row['label'], 'rate' => (float) $row['rate']];
    }

    /** @return array{region: string, label: string, rate: float}|null */
    public static function forCompany(?Company $company): ?array
    {
        return self::forRegion($company?->tax_region);
    }

    /** 選択肢（会社の編集画面の州の一覧）。 */
    public static function options(): array
    {
        return array_values(array_filter(array_map(self::forRegion(...), self::regions())));
    }

    /** 税額（セント）。品目ごとに四捨五入する。 */
    public static function amountCents(int $baseCents, ?array $tax): int
    {
        return $tax ? (int) round($baseCents * $tax['rate'] / 100) : 0;
    }

    /**
     * Stripe の税率を探すときの目印。率を変えたら目印も変わるので、新しい税率が作られる。
     * 例: CA-ON-HST-13
     */
    public static function key(array $tax): string
    {
        $rate = rtrim(rtrim(number_format($tax['rate'], 3, '.', ''), '0'), '.');

        return 'CA-'.$tax['region'].'-'.$tax['label'].'-'.$rate;
    }

    /**
     * 自社の GST/HST 登録番号を Stripe の形（123456789RT0001）にそろえる。
     * 空・形が違うときは null（請求は番号なしで続ける）。
     */
    public static function registrationNumber(): ?string
    {
        $raw = strtoupper(preg_replace('/[\s-]+/', '', (string) config('tax.registration_number')));
        if ($raw === '') {
            return null;
        }
        if (! preg_match('/^\d{9}RT\d{4}$/', $raw)) {
            report(new \UnexpectedValueException('GST_HST_NUMBER is not in the form 123456789RT0001; invoices go out without it.'));

            return null;
        }

        return $raw;
    }
}
