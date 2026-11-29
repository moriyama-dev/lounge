<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * パスキー（WebAuthn）。サーバーには公開鍵だけを置く（生体データは扱わない）。
 *
 * credential_id は最大 1023 バイトあり、そのままでは一意索引を張れない
 * （utf8mb4 の索引上限を超える）。push_subscriptions の endpoint と同じく
 * SHA-256 で引く。
 *
 * users.webauthn_id は、端末に保存される「ユーザーの識別子」（user handle）。
 * メールや連番を端末に渡さないよう、ランダムな値を最初の登録時に作る。
 * 1人の全パスキーで同じ値を使う（同じ端末で登録し直したとき、端末側が
 * 古いものを置き換えられるように）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('webauthn_id', 64)->nullable()->unique()->after('password');
        });

        Schema::create('passkeys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('credential_id_hash', 64)->unique();
            $table->text('credential_id');
            $table->string('name', 100);
            // ライブラリの CredentialRecord を JSON にしたもの（公開鍵・署名回数など）。
            $table->text('data');
            $table->boolean('backed_up')->default(false);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('passkeys');

        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['webauthn_id']);
            $table->dropColumn('webauthn_id');
        });
    }
};
