<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * 一括の請求書を CAD にする（2026-12-09 決定。顧客はカナダの会社だけ）。
 *
 * - currency: 金額だけだと何の通貨か分からないので、請求書ごとに残す（サブスクと同じ小文字の ISO 4217）。
 *   ここまでの請求書は円で作っていたので jpy にしておく（本番は 0 件。VM とデモの架空データだけ）。
 * - tax_label: HST / GST。率だけだと、あとで会社の州が変わったときに何の税だったか分からない。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->string('currency', 3)->default('cad')->after('status');
            $table->string('tax_label', 10)->nullable()->after('tax_rate');
        });

        DB::table('invoices')->update(['currency' => 'jpy']);
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn(['currency', 'tax_label']);
        });
    }
};
