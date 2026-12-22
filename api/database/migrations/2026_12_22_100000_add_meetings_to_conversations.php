<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * ミーティング（ビデオ通話）を、メッセージと同じ 2 種類の置き場所から始められるようにする（§32）。
 *   - プロジェクト（今までどおり。project_id）
 *   - 「なんでも相談」＝顧客 1 人と developer の 1 対 1（dm_user_id＝その顧客）
 * どちらか片方だけが入る（messages と同じ形。§31）。
 *
 * 参加者には 2 つ足す。
 *   - removed_at … ホストがミーティングから外した時刻。外された人は入り直せない。
 *   - rung_at    … 「もう一度呼び出す」を押した時刻。着信として鳴らすのは、始まった直後と、この直後だけ。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('calls', function (Blueprint $table) {
            $table->unsignedBigInteger('project_id')->nullable()->change();
            $table->foreignId('dm_user_id')->nullable()->after('project_id')
                ->constrained('users')->cascadeOnDelete();
            $table->index(['dm_user_id', 'status']);
        });

        Schema::table('call_participants', function (Blueprint $table) {
            $table->timestamp('rung_at')->nullable()->after('last_seen_at');
            $table->timestamp('removed_at')->nullable()->after('rung_at');
        });
    }

    public function down(): void
    {
        Schema::table('call_participants', function (Blueprint $table) {
            $table->dropColumn(['rung_at', 'removed_at']);
        });

        // 「なんでも相談」のミーティングは project_id が空なので、戻す前に消す（NOT NULL に戻せないため）。
        // メッセージに残した目印（kind=call）も一緒に消す。
        $ids = DB::table('calls')->whereNull('project_id')->pluck('id');
        DB::table('messages')->where('kind', 'call')->get(['id', 'meta'])
            ->filter(fn ($m) => $ids->contains((int) (json_decode((string) $m->meta, true)['call_id'] ?? 0)))
            ->each(fn ($m) => DB::table('messages')->where('id', $m->id)->delete());
        DB::table('calls')->whereNull('project_id')->delete();

        Schema::table('calls', function (Blueprint $table) {
            $table->dropIndex(['dm_user_id', 'status']);
            $table->dropConstrainedForeignId('dm_user_id');
            $table->unsignedBigInteger('project_id')->nullable(false)->change();
        });
    }
};
