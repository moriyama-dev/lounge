<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 確認用アカウントでのログイン（App\Services\TestLogin）の受け渡し券。
 * developer の画面が発行し、新しいタブが 1 分以内に 1 回だけログインに替える。
 * 券そのものは保存せず、ハッシュだけを持つ。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('test_login_tickets', function (Blueprint $table) {
            $table->id();
            $table->char('token_hash', 64)->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('developer_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('test_login_tickets');
    }
};
