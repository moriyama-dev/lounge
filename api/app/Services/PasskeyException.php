<?php

namespace App\Services;

use RuntimeException;

/** パスキーの登録・ログインに失敗した。メッセージは利用者に見せてよい一般的な文だけにする。 */
class PasskeyException extends RuntimeException {}
