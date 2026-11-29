<?php

use App\Models\CallSignal;
use App\Models\PasskeyLink;
use App\Models\Subscription;
use App\Models\User;
use App\Services\LoginLockout;
use App\Services\PasskeyRecovery;
use App\Services\ShadowUsers;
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
 */
Artisan::command('subscriptions:sync', function (StripeBilling $stripe, SubscriptionSync $sync) {
    if (! $stripe->enabled()) {
        $this->warn('STRIPE_SECRET is not set — nothing to sync.');

        return;
    }

    $rows = Subscription::whereNotNull('stripe_subscription_id')
        // 解約から日が経ったものは Stripe 側でももう動かない。
        ->where(fn ($q) => $q->where('status', '!=', 'canceled')->orWhere('canceled_at', '>', now()->subDays(45)))
        ->get();

    foreach ($rows as $row) {
        try {
            $sync->applySubscription($stripe->retrieveSubscription($row->stripe_subscription_id), $row);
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

/*
 * Shadow ユーザー（CLAUDE.md §18）の照合。新規登録時は User::created が自動で作るので、
 * これは既存ユーザー分の作成と、除外・削除された元ユーザーの Shadow の掃除のため。
 * 何度実行しても同じ結果になる。deploy.sh も migrate の直後に呼ぶ。
 */
Artisan::command('shadow:sync', function (ShadowUsers $shadows) {
    if (! $shadows->enabled()) {
        $this->warn('SHADOW_PASSWORD is not set — shadow users are disabled.');

        return;
    }

    ['created' => $created, 'removed' => $removed] = $shadows->sync();
    $this->line("shadow users: {$created} created, {$removed} removed");
})->purpose('Create missing shadow users and remove ones that should not exist');

Schedule::command('shadow:sync')->dailyAt('05:15')->name('shadow-sync')->withoutOverlapping();

// ログイン失敗の一時ロック（LoginLockout）を解く。本人が締め出されたとき用。
// Shadow の枠を解くときは shadow+<ID>@takumi.ca のどれかを渡す（全 Shadow で共有の枠）。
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

    if (! $user || $user->isShadow()) {
        $this->error("no such user: {$email}");

        return 1;
    }

    $hours = max(1, min(PasskeyLink::TTL_HOURS, (int) $this->option('hours')));
    $revoke = (bool) $this->option('revoke');

    if ($revoke && ! $this->confirm("Remove all {$user->passkeys()->count()} passkey(s) of {$user->email} and end their sessions?")) {
        return 1;
    }

    [$link, $token] = app(PasskeyRecovery::class)->issue($user, null, $hours, $revoke);

    $this->line("user:    {$user->email} ({$user->role})");
    $this->line('expires: '.$link->expires_at->timezone('America/Toronto')->format('Y-m-d H:i T'));
    $this->line('link:    '.PasskeyLink::url($token));
    $this->warn('Open it on your phone. It works once, and is not shown again.');
})->purpose('Issue a one-time link that adds a passkey to an existing account (account recovery)');
