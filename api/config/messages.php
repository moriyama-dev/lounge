<?php

/*
 * メッセージ（§31）。数字を変えるときは /var/www/CLAUDE.md §31 も直す。
 * デモ（DEMO_MODE=true）は誰でも使える公開アカウントなので、添付の上限を小さくする。
 */
$demo = (bool) env('DEMO_MODE', false);

return [
    // 送ったあとで直せるのは、送ってからこの時間まで（記録としての重みを残すため、ずっとは直せない）。
    'edit_window_hours' => 24,

    // 1 通の本文の長さの上限（文字）。
    'max_body' => 10000,

    'attachments' => [
        // 1 ファイルの上限（KB）
        'max_file_kb' => (int) env('MESSAGE_ATTACHMENT_MAX_KB', $demo ? 2048 : 10240),
        // 1 通に付けられる数
        'max_files' => 5,
        // 1 人が送ったファイルの合計の上限（MB）
        'quota_mb' => (int) env('MESSAGE_ATTACHMENT_QUOTA_MB', $demo ? 20 : 300),
        // 画像と PDF だけ。SVG・HTML などの中でスクリプトが動くものは受け付けない。
        'mimes' => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf'],
        'mimetypes' => ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf'],
    ],

    // 押せるリアクション（キー => 絵文字）。キーで保存する。
    'reactions' => [
        'thumbsup' => '👍',
        'check' => '✅',
        'eyes' => '👀',
    ],
];
