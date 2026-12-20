<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * メッセージの置き場所を 2 種類にする（§31）。
 *   - プロジェクト（今までどおり。project_id）
 *   - 「なんでも相談」＝顧客 1 人と developer の 1 対 1（dm_user_id＝その顧客）
 * どちらか片方だけが入る。ほかに、リアクション・どこまで読んだか・編集した日時・
 * 「プロジェクトへ移しました」の目印（kind / meta）を足す。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->unsignedBigInteger('project_id')->nullable()->change();
            $table->foreignId('dm_user_id')->nullable()->after('project_id')
                ->constrained('users')->cascadeOnDelete();
            $table->string('kind', 20)->default('text')->after('user_id');
            $table->json('meta')->nullable()->after('body');
            $table->timestamp('edited_at')->nullable()->after('meta');
            $table->index(['dm_user_id', 'id']);
        });

        Schema::create('message_reactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('message_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('emoji', 16);
            $table->timestamps();
            $table->unique(['message_id', 'user_id', 'emoji']);
        });

        Schema::create('message_reads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // 'project:<id>' または 'dm:<顧客の id>'
            $table->string('channel', 40);
            $table->unsignedBigInteger('last_read_message_id')->default(0);
            $table->timestamps();
            $table->unique(['user_id', 'channel']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_reads');
        Schema::dropIfExists('message_reactions');
        // 1 対 1 のメッセージは project_id が空なので、戻す前に消す（NOT NULL に戻せないため）。
        DB::table('messages')->whereNull('project_id')->delete();
        Schema::table('messages', function (Blueprint $table) {
            $table->dropIndex(['dm_user_id', 'id']);
            $table->dropConstrainedForeignId('dm_user_id');
            $table->dropColumn(['kind', 'meta', 'edited_at']);
            $table->unsignedBigInteger('project_id')->nullable(false)->change();
        });
    }
};
