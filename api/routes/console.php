<?php

use App\Models\Attachment;
use App\Models\CallSignal;
use App\Models\PasskeyLink;
use App\Models\Subscription;
use App\Models\User;
use App\Services\AccountRequests;
use App\Services\BankDebitSetup;
use App\Services\LoginLockout;
use App\Services\PasskeyRecovery;
use App\Services\StripeBilling;
use App\Services\SubscriptionSync;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Minishlink\WebPush\VAPID;
use Stripe\Exception\ApiErrorException;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// デモサイトのみ: 訪問者がデータを荒らしてもきれいに戻るよう、DemoSeeder を定期リセット。
// DemoSeeder 自体が demo_mode ガードを持つため、本番でこの行が実行されても no-op。
// 有効化にはデモホスト側の cron に「* * * * * php artisan schedule:run」を1行登録する。
if (config('app.demo_mode')) {
    Schedule::call(function () {
        Artisan::call('db:seed', ['--class' => DemoSeeder::class, '--force' => true]);
    })->dailyAt('04:00')->name('demo-reset')->withoutOverlapping();

    // デモの添付ファイル（誰でも送れる公開アカウント）は 1 時間で消す。
    // 不快な画像を上げられても、次に来た人（採用担当者など）に長く見えないように（§31）。
    Schedule::call(function () {
        Attachment::where('created_at', '<', now()->subHour())->get()->each->delete();
    })->everyTenMinutes()->name('demo-prune-attachments')->withoutOverlapping();
}

// 通話のシグナル（SDP / ICE 候補）は接続が確立した時点で用済み。CallController も
// 通話作成時に古い行を落とすが、通話が長く作られない期間に取り残しが残らないよう
// 日次でも掃除する。schedule:run が動いていなくても実害は無い（容量だけの話）。
Schedule::call(function () {
    CallSignal::where('created_at', '<', now()->subDay())->delete();
})->dailyAt('04:30')->name('prune-call-signals')->withoutOverlapping();

/*
 * サブスクの照合。課金そのものは Stripe が自分の時計で行うので、ここが止まっても
 * 引き落としは止まらない。これは Webhook を取りこぼした（サーバー停止中に届いた等）
 * ときに、ポータル上の状態と請求履歴を Stripe に合わせ直すための保険。
 * 税（GST/HST の率と登録番号）も今の設定（config/tax.php・会社の州）に合わせる。
 * 銀行口座の確認待ちの契約は、確認が済んでいれば始め、失敗していれば待ちを解く。
 */
Artisan::command('subscriptions:sync', function (StripeBilling $stripe, SubscriptionSync $sync, BankDebitSetup $bank) {
    if (! $stripe->enabled()) {
        $this->warn('STRIPE_SECRET is not set — nothing to sync.');

        return;
    }

    $waiting = Subscription::with('company')->whereNotNull('stripe_setup_intent_id')
        ->whereIn('status', ['pending', 'incomplete_expired'])
        ->get();

    foreach ($waiting as $row) {
        try {
            $bank->reconcile($row, remind: true);
            $row->refresh();
            $this->line("bank setup #{$row->id} {$row->name}: ".($row->awaitsBankVerification() ? 'still waiting' : $row->status));
        } catch (ApiErrorException $e) {
            report($e);
            $this->error("failed bank setup #{$row->id}: {$e->getMessage()}");
        }
    }

    $rows = Subscription::with('company')->whereNotNull('stripe_subscription_id')
        // 解約から日が経ったものは Stripe 側でももう動かない。
        ->where(fn ($q) => $q->where('status', '!=', 'canceled')->orWhere('canceled_at', '>', now()->subDays(45)))
        ->get();

    foreach ($rows as $row) {
        try {
            $remote = $stripe->retrieveSubscription($row->stripe_subscription_id);
            if ($row->isLive() && $row->company && ! $stripe->taxIsCurrent($remote, $row->company)) {
                $remote = $stripe->applyTax($row);
                $this->line("tax updated #{$row->id} {$row->name}");
            }
            $sync->applySubscription($remote, $row);
            foreach ($stripe->invoicesFor($row->stripe_subscription_id) as $invoice) {
                $sync->applyInvoice($invoice);
            }
            $this->line("synced #{$row->id} {$row->name}: {$row->fresh()->status}");
        } catch (ApiErrorException $e) {
            report($e);
            $this->error("failed #{$row->id}: {$e->getMessage()}");
        }
    }
})->purpose('Re-sync subscriptions and their invoices from Stripe');

// 期限の切れたログイン（トークン）の行を消す。消さなくても使えないので、容量だけの話。
Schedule::command('sanctum:prune-expired', ['--hours' => 24])->dailyAt('04:45')->name('prune-tokens')->withoutOverlapping();

Schedule::command('subscriptions:sync')->dailyAt('05:00')->name('subscriptions-sync')->withoutOverlapping();

// Web Push の VAPID 鍵を作る。出力された3行を、設置先の .env（env.production / env.demo）に貼る。
// 鍵は本番とデモで別にすること。作り直すと既存の購読はすべて届かなくなる。
Artisan::command('push:vapid', function () {
    $keys = VAPID::createVapidKeys();
    $this->line('VAPID_PUBLIC_KEY='.$keys['publicKey']);
    $this->line('VAPID_PRIVATE_KEY='.$keys['privateKey']);
    $this->line('VAPID_SUBJECT='.config('app.url'));
})->purpose('Generate a VAPID key pair for Web Push');

// ログイン失敗の一時ロック（LoginLockout）を解く。本人が締め出されたとき用。
Artisan::command('auth:unlock {email}', function (LoginLockout $lockout, string $email) {
    $lockout->clear($lockout->bucketFor($email));
    $this->line("unlocked: {$email}");
})->purpose('Clear the failed-login lockout for an email address');

/*
 * パスキー追加リンクを発行する（/home/yoshi/CLAUDE.md のログイン仕様「復旧」）。
 * developer 本人が全部の端末で締め出されたときの非常口。本番サーバーに SSH で入って実行し、
 * 表示されたリンクを自分のスマホで開く。リンクは画面に1回だけ出る（DB にはハッシュだけ）。
 *   --hours=1   リンクの有効期間（既定 1 時間。すぐ使う前提なので短く）
 *   --revoke    今のパスキーとログイン中のセッションを全部無効にする（端末の紛失・盗難のとき）
 */
Artisan::command('passkey:link {email} {--hours=1} {--revoke}', function (string $email) {
    $user = User::whereRaw('LOWER(email) = ?', [mb_strtolower(trim($email))])->first();

    if (! $user) {
        $this->error("no such user: {$email}");

        return 1;
    }

    $hours = max(1, min(PasskeyLink::TTL_HOURS, (int) $this->option('hours')));
    $revoke = (bool) $this->option('revoke');

    if ($revoke && ! $this->confirm("Remove all {$user->passkeys()->count()} passkey(s) of {$user->email} and end their sessions?")) {
        return 1;
    }

    [$link, $token] = app(PasskeyRecovery::class)->issue($user, null, $hours * 60, $revoke);

    $this->line("user:    {$user->email} ({$user->role})");
    $this->line('expires: '.$link->expires_at->timezone('America/Toronto')->format('Y-m-d H:i T'));
    $this->line('link:    '.PasskeyLink::url($token));
    $this->warn('Open it on your phone. It works once, and is not shown again.');
})->purpose('Issue a one-time link that adds a passkey to an existing account (account recovery)');

// ログイン画面からの受付（「ログインできない」の連絡・パスワードの再設定）を送る。
// 画面の応答を速さで見分けられないように、メールと通知はここでまとめて送る（CLAUDE.md §22）。
Artisan::command('account-requests:process', function (AccountRequests $requests) {
    $n = $requests->process();
    if ($n > 0) {
        $this->line("processed {$n}");
    }
})->purpose('Send the mail and notifications for sign-in help and password reset requests');

Schedule::command('account-requests:process')->everyMinute()->name('account-requests')->withoutOverlapping(5);
