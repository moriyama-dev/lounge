<?php

/*
 * 端末への通知（Web Push）の文面。キー構造は en/push.php と完全一致させる。
 * :name 形式はお知らせの data の値で置き換わる（App\Services\PushNotifier::payload）。
 */
return [
    'message_received' => [
        'title' => ':sender_name さんからメッセージ',
        'body' => '【:project_title】:excerpt',
    ],
    'dm_received' => [
        'title' => ':sender_name さんからメッセージ',
        'body' => '【なんでも相談】:excerpt',
    ],
    'task_pending_review' => [
        'title' => '確認をお願いします',
        'body' => '「:task_title」の確認待ちです',
    ],
    'task_approved' => [
        'title' => 'タスクが承認されました',
        'body' => '「:task_title」',
    ],
    'task_rejected' => [
        'title' => 'タスクが差し戻されました',
        'body' => '「:task_title」:comment',
    ],
    'request_created' => [
        'title' => '新しいご依頼',
        'body' => ':company_name：「:request_title」',
    ],
    'request_started' => [
        'title' => 'ご依頼に着手しました',
        'body' => '「:request_title」',
    ],
    'request_delivered' => [
        'title' => 'ご確認をお願いします',
        'body' => '「:request_title」を納品しました',
    ],
    'request_revision' => [
        'title' => '修正のご依頼',
        'body' => '「:request_title」:excerpt',
    ],
    'request_approved' => [
        'title' => 'ご依頼が完了しました',
        'body' => '「:request_title」が承認されました',
    ],
    'request_comment' => [
        'title' => ':actor_name さんからコメント',
        'body' => '「:request_title」:excerpt',
    ],
    'request_on_hold' => [
        'title' => 'ご依頼を保留にしました',
        'body' => '「:request_title」:excerpt',
    ],
    'request_cancelled' => [
        'title' => 'ご依頼が取り下げられました',
        'body' => '「:request_title」',
    ],
    'queue_paused' => [
        'title' => '依頼キューが休止されました',
        'body' => ':company_name :excerpt',
    ],
    'queue_resumed' => [
        'title' => '依頼キューが再開されました',
        'body' => ':company_name',
    ],
    'testimonial_received' => [
        'title' => '推薦文が届きました（★:rating）',
        'body' => ':company_name：:excerpt',
    ],
    'testimonial_updated' => [
        'title' => '推薦文が直されました（★:rating）',
        'body' => ':company_name：:excerpt',
    ],
    'testimonial_deleted' => [
        'title' => '推薦文が取り下げられました',
        'body' => ':company_name：:excerpt',
    ],
    'invitation_accepted' => [
        'title' => '招待から新しい顧客が登録しました',
        'body' => ':company_name の :actor_name（:email）',
    ],
    'own_passkey_added' => [
        'title' => 'あなたのアカウントにパスキーが追加されました',
        'body' => '端末: :device。心当たりが無い場合は、すぐに Takumi Web Services にご連絡ください。',
    ],
    'passkey_added' => [
        'title' => 'パスキーが追加されました',
        'body' => ':actor_name（:email）が「:device」を追加しました',
    ],
    'own_email_changed' => [
        'title' => 'ログイン用メールアドレスを変更しました',
        'body' => '新しいアドレス: :email。心当たりが無い場合は、すぐに Takumi Web Services にご連絡ください。',
    ],
    'email_changed' => [
        'title' => 'メールアドレスが変更されました',
        'body' => ':actor_name: :old_email → :email',
    ],
    'login_help' => [
        'title' => 'ログインできないと連絡がありました',
        'body' => ':actor_name（:email）。パスキー追加リンクを送ってください。',
    ],
    'own_password_changed' => [
        'title' => 'パスワードを変更しました',
        'body' => '心当たりが無い場合は、すぐにパスキーでログインしてパスワードを変更してください。',
    ],
    'passkey_link_used' => [
        'title' => 'パスキー追加リンクが使われました',
        'body' => ':actor_name（:email）にパスキーが追加されました',
    ],
    'referral_received' => [
        'title' => 'ご紹介が届きました',
        'body' => ':company_name から「:referred_name」',
    ],
    'invoice_sent' => [
        'title' => '請求書が届きました',
        'body' => '請求書 :invoice_number',
    ],
    'invoice_paid' => [
        'title' => 'お支払いを確認しました',
        'body' => '請求書 :invoice_number の領収書を見られます',
    ],
    // body_dm は「なんでも相談」から始めたミーティング（プロジェクト名が無い）。
    'call_scheduled' => [
        'title' => 'ミーティングの予定が入りました',
        'body' => ':host_name さん・:at（:project_title）',
        'body_dm' => ':host_name さん・:at',
    ],
    'call_incoming' => [
        'title' => ':host_name さんがミーティングに呼んでいます',
        'body' => ':project_title — タップして参加',
        'body_dm' => 'タップして参加',
    ],
    'subscription_created' => [
        'title' => 'サブスクのご案内',
        'body' => '「:subscription_name」の支払い方法の登録をお願いします',
    ],
    'subscription_started' => [
        'title' => 'サブスクが開始されました',
        'body' => '「:subscription_name」',
    ],
    'subscription_canceled' => [
        'title' => 'サブスクが解約されました',
        'body' => '「:subscription_name」',
    ],
    'subscription_payment_failed' => [
        'title' => 'お支払いに失敗しました',
        'body' => '「:subscription_name」:amount',
    ],
    'subscription_amount_changed' => [
        'title' => 'サブスクの金額が変わります',
        'body' => '「:subscription_name」次回のお支払いから :amount（税抜き）',
    ],
    'subscription_bank_failed' => [
        'title' => '銀行口座を確認できませんでした',
        'body' => '「:subscription_name」もう一度ご登録ください',
    ],
    'subscription_bank_reminder' => [
        'title' => '銀行口座の確認がまだ済んでいません',
        'body' => '「:subscription_name」少額入金の金額の入力待ちです',
    ],
    'test' => [
        'title' => 'テスト通知',
        'body' => 'この端末で通知を受け取れます',
    ],
];
