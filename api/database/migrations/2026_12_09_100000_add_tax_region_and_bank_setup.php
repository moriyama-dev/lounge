<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            // GST/HST の率を決める州・準州（ON・BC などの2文字）。サービスの税は
            // お客さんの事業所がある州で決まる。使える値は config/tax.php の表だけ。
            $table->string('tax_region', 2)->default('ON')->after('timezone');
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            // 銀行口座（口座引き落とし）の登録が、少額入金での確認待ちになっている
            // Stripe の SetupIntent（seti_...）。確認が済むとサブスクを作り、空に戻す。
            $table->string('stripe_setup_intent_id')->nullable()->after('stripe_price_id');
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropColumn('stripe_setup_intent_id');
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('tax_region');
        });
    }
};
