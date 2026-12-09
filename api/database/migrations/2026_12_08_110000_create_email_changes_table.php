<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ログイン用メールアドレスの変更の確認待ち（App\Models\EmailChange）。
 * 新しいアドレスに送るリンク（token_hash）と、本人の画面に出す 6 桁のコード（code。APP_KEY で暗号化）の両方で確かめる。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('email_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('new_email');
            $table->string('token_hash', 64)->unique();
            $table->text('code');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('locale', 5)->default('ja');
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_changes');
    }
};
