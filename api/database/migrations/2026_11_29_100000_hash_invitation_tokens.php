<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * 招待リンクのトークンをハッシュで保存する（/home/yoshi/CLAUDE.md のログイン仕様）。
 *
 * パスワードを無くすと、招待リンクがそのまま「アカウントを作る鍵」になる。
 * 平文で持っていると、DB のダンプや一覧 API から未使用の招待をそのまま使えてしまう。
 * リンクは発行したときに1回だけ画面に出し、以後は SHA-256 で照合する。
 *
 * 既存の未使用の招待は、ハッシュに置き換えるだけなので今のリンクのまま使える。
 * ただし期限は新しい上限（発行から 72 時間）に合わせて、今から 72 時間以内に縮める。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invitations', function (Blueprint $table) {
            $table->char('token_hash', 64)->nullable()->after('email');
        });

        foreach (DB::table('invitations')->get(['id', 'token', 'expires_at', 'accepted_at']) as $row) {
            $update = ['token_hash' => hash('sha256', $row->token)];

            $cap = now()->addHours(72);
            if ($row->accepted_at === null && $row->expires_at > $cap) {
                $update['expires_at'] = $cap;
            }

            DB::table('invitations')->where('id', $row->id)->update($update);
        }

        Schema::table('invitations', function (Blueprint $table) {
            $table->dropUnique(['token']);
            $table->dropColumn('token');
            $table->unique('token_hash');
        });
    }

    public function down(): void
    {
        // 平文のトークンは復元できない。列だけ戻し、ハッシュを入れておく（旧コードではどの招待も使えなくなる）。
        Schema::table('invitations', function (Blueprint $table) {
            $table->string('token', 64)->nullable()->after('email');
        });
        DB::table('invitations')->update(['token' => DB::raw('token_hash')]);
        Schema::table('invitations', function (Blueprint $table) {
            $table->dropUnique(['token_hash']);
            $table->dropColumn('token_hash');
            $table->unique('token');
        });
    }
};
