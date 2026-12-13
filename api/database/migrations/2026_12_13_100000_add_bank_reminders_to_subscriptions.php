<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            // 銀行口座の確認（少額入金の金額の入力）がまだのとき、顧客と開発者に出した催促の回数。
            // どの登録（SetupIntent）に対する催促かも持つ。登録し直したら、数え直す。
            $table->string('bank_reminder_intent_id')->nullable()->after('stripe_setup_intent_id');
            $table->unsignedTinyInteger('bank_reminders_sent')->default(0)->after('bank_reminder_intent_id');
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropColumn(['bank_reminder_intent_id', 'bank_reminders_sent']);
        });
    }
};
