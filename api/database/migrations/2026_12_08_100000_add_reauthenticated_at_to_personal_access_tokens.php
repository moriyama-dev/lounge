<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ログイン状態（トークン）ごとに「最後に本人確認した時刻」を持つ。
 * パスキーの追加・削除などは、ログインまたは本人確認から 10 分以内に限る（App\Services\RecentAuth）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->timestamp('reauthenticated_at')->nullable()->after('last_used_at');
        });
    }

    public function down(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->dropColumn('reauthenticated_at');
        });
    }
};
