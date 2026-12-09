<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ログイン画面からの「ログインできない」の連絡と「パスワードを忘れた」の受付。
 * 画面への応答とは切り離して、スケジューラー（毎分）がメールと通知を送る。
 * 送信にかかる時間の差で「登録されているアドレスか」が分からないようにするため。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 32); // login_help | password_reset
            $table->string('locale', 5)->default('ja');
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
            $table->index(['processed_at', 'created_at']);
            $table->index(['user_id', 'kind', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_requests');
    }
};
