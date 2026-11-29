<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * パスキー追加リンク（/home/yoshi/CLAUDE.md のログイン仕様「復旧」）。
 * 既存のユーザーにパスキーを1つ足すための、使い捨てのリンク。招待（新しいユーザーを作る）とは別物。
 *
 * あわせて、ログイン状態を「使うたびに延びる」形にするため、期限の無い既存のトークンに
 * これまでと同じ期限（発行から 14 日）を書き込む。以後は使うたびに延びる（App\Models\PersonalAccessToken）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('passkey_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // null = 管理画面ではなく artisan コマンドから発行（developer 本人の締め出し対策）
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->boolean('revoked_existing')->default(false);
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
        });

        DB::table('personal_access_tokens')->whereNull('expires_at')->orderBy('id')
            ->each(function ($token) {
                DB::table('personal_access_tokens')->where('id', $token->id)
                    ->update(['expires_at' => Carbon::parse($token->created_at)->addDays(14)]);
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('passkey_links');
    }
};
