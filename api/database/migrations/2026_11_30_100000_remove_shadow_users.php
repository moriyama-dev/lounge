<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Shadow ユーザー（共通パスワードでログインする影の行）を廃止する。
 * 代わりに、ログイン中の developer が「この顧客として見る」を押す方式（App\Services\ViewAs）。
 * 影の行とそのトークンを消し、users を Shadow 導入前の形に戻す。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'shadow_of_id')) {
            return;
        }

        DB::table('personal_access_tokens')
            ->where('tokenable_type', 'App\\Models\\User')
            ->whereIn('tokenable_id', DB::table('users')->where('role', 'shadow')->select('id'))
            ->delete();
        DB::table('users')->where('role', 'shadow')->delete();

        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['shadow_of_id']);
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['shadow_of_id']);
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('shadow_of_id');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->enum('role', ['developer', 'client'])->default('client')->change();
        });
    }

    public function down(): void
    {
        // 影の行は作り直さない（戻すのは列だけ）。
        Schema::table('users', function (Blueprint $table) {
            $table->enum('role', ['developer', 'client', 'shadow'])->default('client')->change();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('shadow_of_id')->nullable()->unique()->after('role')
                ->constrained('users')->cascadeOnDelete();
        });
    }
};
