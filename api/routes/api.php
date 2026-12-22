<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BillingController;
use App\Http\Controllers\Api\BoardController;
use App\Http\Controllers\Api\CallController;
use App\Http\Controllers\Api\CallInboxController;
use App\Http\Controllers\Api\CallSignalController;
use App\Http\Controllers\Api\ClientController;
use App\Http\Controllers\Api\CompanyController;
use App\Http\Controllers\Api\CspReportController;
use App\Http\Controllers\Api\FeedbackController;
use App\Http\Controllers\Api\InvitationController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\MessageController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\PasskeyController;
use App\Http\Controllers\Api\PasskeyLinkController;
use App\Http\Controllers\Api\ProjectController;
use App\Http\Controllers\Api\PushSubscriptionController;
use App\Http\Controllers\Api\RequestQueueController;
use App\Http\Controllers\Api\SnsServiceController;
use App\Http\Controllers\Api\StripeWebhookController;
use App\Http\Controllers\Api\SubscriptionController;
use App\Http\Controllers\Api\TaskApprovalController;
use App\Http\Controllers\Api\TaskController;
use App\Http\Controllers\Api\TestLoginController;
use App\Http\Controllers\Api\WorkRequestController;
use Illuminate\Support\Facades\Route;

/*
 * `route('login')` の解決先。
 *
 * bootstrap/app.php が AuthenticationException を JSON 401 にしているので通常は
 * 呼ばれないが、フレームワークのどこかがこの名前を引いたときに
 * RouteNotFoundException で 500 にならないようにするための stub。
 * routes/web.php ではなくここに置くのは、web グループだとリクエストごとに
 * sessions 行が書かれるため。
 */
Route::any('/login', fn () => response()->json(['message' => 'Unauthenticated.'], 401))
    ->name('login');

/*
 * Public routes (no auth required).
 *
 * These three are the entire unauthenticated write surface, so they are the only
 * ones an anonymous visitor can spend our CPU on. Login is throttled hardest: a
 * failed attempt costs ~200ms of bcrypt whether or not the address exists, so
 * without a limit five requests a second saturate a core. See
 * AppServiceProvider::configureRateLimiting for why the keys are what they are.
 */
Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:login');
Route::get('/auth/methods', [AuthController::class, 'methods']);

// パスワードを忘れた（developer だけ。登録しているメールアドレスに再設定のリンクを送る）。§21
Route::post('/auth/forgot-password', [AccountController::class, 'forgotPassword'])->middleware('throttle:forgot-password');
Route::post('/auth/login-help', [AccountController::class, 'loginHelp'])->middleware('throttle:login-help');
Route::post('/auth/reset-password', [AccountController::class, 'resetPassword'])->middleware('throttle:reset-password');
// 確認用アカウントでのログイン（App\Services\TestLogin）。developer の画面が出した 1 分・1 回きりの券をログインに替える。
Route::post('/auth/test-login', [TestLoginController::class, 'redeem'])->middleware('throttle:invite');

// メールアドレスの変更の確認（新しいアドレスに届いたリンクを開いた人。未ログインでよい）。§21
Route::middleware('throttle:email-change-verify')->group(function () {
    Route::get('/email-changes/{token}', [AccountController::class, 'showEmailChange']);
    Route::post('/email-changes/{token}', [AccountController::class, 'confirmEmailChange']);
});

// パスキーでのログイン（CLAUDE.md のログイン仕様）。options は乱数を作ってキャッシュに置くだけ、
// 検証は署名1回なので bcrypt より安いが、未認証の窓口なので天井を付ける。
Route::middleware('throttle:passkey-login')->group(function () {
    Route::post('/auth/passkey/options', [PasskeyController::class, 'loginOptions']);
    Route::post('/auth/passkey', [PasskeyController::class, 'login']);
});
Route::get('/invitations/{token}', [InvitationController::class, 'show'])->middleware('throttle:invite');
Route::post('/invitations/{token}/passkey/options', [InvitationController::class, 'passkeyOptions'])->middleware('throttle:invite');
Route::post('/invitations/{token}/accept', [InvitationController::class, 'accept'])->middleware('throttle:invite');

// パスキー追加リンク（復旧）。招待と同じく、リンクそのものが鍵なので招待と同じ天井を付ける。
Route::middleware('throttle:invite')->group(function () {
    Route::get('/passkey-links/{token}', [PasskeyLinkController::class, 'show']);
    Route::post('/passkey-links/{token}/options', [PasskeyLinkController::class, 'options']);
    Route::post('/passkey-links/{token}', [PasskeyLinkController::class, 'redeem']);
});

/*
 * Stripe からの通知。ログインの外にあり、信用の根拠は署名だけ
 * （StripeWebhookController が検証してから中身を読む）。
 */
Route::post('/stripe/webhook', StripeWebhookController::class)->middleware('throttle:stripe-webhook');

// CSP の違反報告（public_htaccess の report-uri / report-to）。ブラウザが自動で送ってくる。
Route::post('/csp-report', CspReportController::class)->middleware('throttle:csp-report');

/*
 * view-as — 「この顧客として見る」トークン（App\Services\ViewAs）なら顧客本人に差し替え、閲覧専用にする。
 * auth:sanctum の直後に置くこと（以降の role / project.access は顧客本人で判定される）。
 * ログインが要るルートはすべてこのグループに入れる（ViewAsTest が確かめる）。
 */
Route::middleware(['auth:sanctum', 'view-as'])->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
    Route::get('/auth/me', [AuthController::class, 'me']);

    // 本人のパスキーの管理。書き込みは「この顧客として見る」からは 403（view-as ミドルウェア）。
    Route::get('/passkeys', [PasskeyController::class, 'index']);
    Route::middleware('throttle:passkeys')->group(function () {
        // 本人確認（パスキー）。ログインから時間がたっていても、確認から 10 分は下の recent-auth を通る。
        Route::post('/auth/reauth/options', [PasskeyController::class, 'reauthOptions']);
        Route::post('/auth/reauth', [PasskeyController::class, 'reauth']);
        // 自分の未使用のリンクの取り消し（/passkeys/{passkey} より先に置く）。
        Route::delete('/passkeys/link', [PasskeyLinkController::class, 'destroyOwn']);
        Route::patch('/passkeys/{passkey}', [PasskeyController::class, 'update']);
        // 追加・削除はログインまたは本人確認から 10 分以内だけ（App\Services\RecentAuth）。
        // ログイン状態を盗まれただけで、自分のパスキーを足されたり消されたりしないように。
        Route::middleware('recent-auth')->group(function () {
            Route::post('/passkeys/options', [PasskeyController::class, 'registerOptions']);
            Route::post('/passkeys', [PasskeyController::class, 'register']);
            Route::delete('/passkeys/{passkey}', [PasskeyController::class, 'destroy']);
            // 自分の別の端末（スマホなど）を足すリンク。パスキー画面に QR コードで出す（10 分・1回きり）。
            Route::post('/passkeys/link', [PasskeyLinkController::class, 'storeOwn']);
        });
    });

    // ログイン用メールアドレス（全員）とパスワード（developer だけ）。画面はパスキーの設定画面。§21
    Route::get('/account/email-change', [AccountController::class, 'emailChange']);
    Route::delete('/account/email-change', [AccountController::class, 'cancelEmailChange']);
    Route::post('/account/email-change', [AccountController::class, 'requestEmailChange'])
        ->middleware(['throttle:email-change', 'recent-auth']);
    Route::put('/account/password', [AccountController::class, 'updatePassword'])
        ->middleware(['role:developer', 'throttle:passkeys', 'recent-auth']);

    // Companies (developer only)
    Route::middleware('role:developer')->group(function () {
        Route::get('/companies', [CompanyController::class, 'index']);
        Route::post('/companies', [CompanyController::class, 'store']);
        Route::get('/companies/{company}', [CompanyController::class, 'show']);
        Route::put('/companies/{company}', [CompanyController::class, 'update']);
        Route::post('/companies/{company}/users', [CompanyController::class, 'addUser']);
        Route::delete('/companies/{company}/users/{user}', [CompanyController::class, 'removeUser']);
        Route::get('/companies/{company}/invitations', [InvitationController::class, 'index']);
        Route::post('/companies/{company}/invitations', [InvitationController::class, 'store']);
    });

    // Invitations (developer only)。コントローラの if に加えてルートでも閉じる（§14-4）。
    Route::middleware('role:developer')->group(function () {
        Route::get('/invitations', [InvitationController::class, 'globalIndex']);
        Route::delete('/invitations/{invitation}', [InvitationController::class, 'destroy']);
    });

    /*
     * 自分が案件を作れる会社の一覧。/companies と違って顧客も引ける
     * （返るのは自分の所属会社だけ）。
     */
    Route::get('/me/companies', [CompanyController::class, 'mine']);

    /*
     * SNS Service（別のアプリ）への入口。押すたびに、60 秒で切れる一度きりの入場券を出す。
     * POST なので「この顧客として見る」からは 403（view-as ミドルウェア）。
     */
    Route::post('/sns-service/launch', [SnsServiceController::class, 'launch'])
        ->middleware('throttle:sns-launch');

    /*
     * 「料金」ページ。案件をまたいだ請求書・領収書の読み取り専用の窓口。
     * 顧客に返るのは自社宛かつ送付済みのものだけ（BillingController::visible）。
     */
    Route::get('/billing/invoices', [BillingController::class, 'invoices']);
    Route::get('/billing/invoices/{invoice}', [BillingController::class, 'invoice']);

    /*
     * サブスク（会社ごとの定期契約。課金は Stripe が行う）。
     * 一覧・詳細は顧客も読める（自社のものだけ。Subscription::visibleTo）。
     * checkout・verify-bank は顧客本人だけ（カード・口座を入れる人）、作成・変更・解約は開発者だけ。
     */
    Route::get('/billing/subscriptions', [SubscriptionController::class, 'index']);
    Route::get('/billing/subscriptions/{subscription}', [SubscriptionController::class, 'show']);
    Route::middleware('throttle:billing-redirect')->group(function () {
        Route::post('/billing/subscriptions/{subscription}/checkout', [SubscriptionController::class, 'checkout']);
        Route::post('/billing/subscriptions/{subscription}/verify-bank', [SubscriptionController::class, 'verifyBank']);
        Route::post('/billing/portal', [SubscriptionController::class, 'portal']);
    });
    Route::middleware('role:developer')->group(function () {
        Route::post('/billing/subscriptions', [SubscriptionController::class, 'store']);
        Route::put('/billing/subscriptions/{subscription}', [SubscriptionController::class, 'update']);
        Route::post('/billing/subscriptions/{subscription}/cancel', [SubscriptionController::class, 'cancel']);
        Route::post('/billing/subscriptions/{subscription}/resume', [SubscriptionController::class, 'resume']);
        Route::post('/billing/subscriptions/{subscription}/refresh', [SubscriptionController::class, 'refresh']);
    });

    // Projects (index is scoped per role inside the controller)
    /*
     * メッセージ（§31）。左の一覧と、「なんでも相談」（顧客 1 人と developer の 1 対 1）。
     * {user} は相談の相手の顧客。見られるかどうかは MessageChannel が決める（顧客は自分の分だけ。それ以外は 404）。
     */
    Route::get('/conversations', [MessageController::class, 'conversations']);
    Route::get('/dm/{user}/messages', [MessageController::class, 'dmIndex']);
    Route::post('/dm/{user}/messages', [MessageController::class, 'dmStore'])->middleware('throttle:messages');
    Route::patch('/messages/{message}', [MessageController::class, 'update'])->middleware('throttle:messages');
    Route::post('/messages/{message}/reactions', [MessageController::class, 'react'])->middleware('throttle:message-reactions');
    Route::post('/messages/{message}/move', [MessageController::class, 'move'])->middleware(['role:developer', 'throttle:messages']);
    Route::get('/attachments/{attachment}', [MessageController::class, 'attachment']);

    /*
     * ミーティング（§32）。「なんでも相談」から始める入口と、呼べる人。
     * プロジェクトから始める入口は、下の /projects/{project}/calls（前からある）。
     */
    Route::post('/dm/{user}/calls', [CallController::class, 'dmStore'])->middleware('throttle:calls-create');
    Route::get('/dm/{user}/calls/invitees', [CallController::class, 'dmInvitees']);

    Route::get('/projects', [ProjectController::class, 'index']);
    Route::post('/projects', [ProjectController::class, 'store']);

    /*
     * Everything below hangs off a single project. Two guarantees are enforced
     * here rather than repeated in ten controllers:
     *
     *   project.access  — the caller may see this project at all (a client only
     *                     reaches projects belonging to their own company).
     *   scopeBindings() — {task} and {invoice} must belong to {project}, so an
     *                     id from someone else's project resolves to a 404.
     */
    Route::middleware('project.access')->scopeBindings()->group(function () {
        /*
         * Studio-only writes.
         *
         * These used to rely on an `if ($user->role !== 'developer')` line at the
         * top of each controller method, and four of them were missing it — a
         * client could mark their own invoice paid, rewrite a draft invoice's
         * amounts, and change a project's status. Role is a property of the route,
         * not of the method body, so it is enforced here where forgetting it is
         * not possible. The controllers keep their own checks as a second layer.
         *
         * Reads stay outside this group: a client must still see their project,
         * tasks, invoices and messages, and must still approve/reject tasks.
         */
        Route::middleware('role:developer')->group(function () {
            Route::put('/projects/{project}', [ProjectController::class, 'update']);
            Route::patch('/projects/{project}/status', [ProjectController::class, 'updateStatus']);

            Route::post('/projects/{project}/tasks', [TaskController::class, 'store']);
            Route::put('/projects/{project}/tasks/{task}', [TaskController::class, 'update']);
            Route::patch('/projects/{project}/tasks/{task}/deploy', [TaskController::class, 'markDeployed']);

            // 請求書。送付・入金の記録で顧客全員に通知が飛ぶので回数を抑える（デモは developer が公開アカウント）。
            Route::middleware('throttle:invoice-writes')->group(function () {
                Route::post('/projects/{project}/invoices', [InvoiceController::class, 'store']);
                Route::put('/projects/{project}/invoices/{invoice}', [InvoiceController::class, 'update']);
                Route::patch('/projects/{project}/invoices/{invoice}/send', [InvoiceController::class, 'send']);
                Route::patch('/projects/{project}/invoices/{invoice}/paid', [InvoiceController::class, 'markPaid']);
            });
        });

        Route::get('/projects/{project}', [ProjectController::class, 'show']);

        // Tasks
        Route::get('/projects/{project}/tasks', [TaskController::class, 'index']);
        Route::get('/projects/{project}/tasks/{task}', [TaskController::class, 'show']);
        Route::post('/projects/{project}/tasks/{task}/approve', [TaskController::class, 'approve']);
        Route::post('/projects/{project}/tasks/{task}/reject', [TaskController::class, 'reject']);

        // Task Approvals
        Route::get('/projects/{project}/tasks/{task}/approvals', [TaskApprovalController::class, 'index']);

        // Messages
        Route::get('/projects/{project}/messages', [MessageController::class, 'index']);
        // 1通ごとに案件のメンバー全員へお知らせとスマホ通知が飛ぶので、連打で通知を埋められないように。
        Route::post('/projects/{project}/messages', [MessageController::class, 'store'])->middleware('throttle:messages');

        /*
         * Video calls. The heavy lifting is peer-to-peer in the browser; these
         * routes only run the room. `heartbeat` is the hot one — every browser in
         * a call hits it once a second, and it deliberately answers both "who is
         * here" and "any signals for me" in a single round trip.
         */
        Route::get('/projects/{project}/calls', [CallController::class, 'index']);
        Route::post('/projects/{project}/calls', [CallController::class, 'store'])
            ->middleware('throttle:calls-create');
        Route::get('/projects/{project}/calls/invitees', [CallController::class, 'invitees']);
        Route::get('/projects/{project}/calls/{call}', [CallController::class, 'show']);
        Route::post('/projects/{project}/calls/{call}/join', [CallController::class, 'join']);
        Route::post('/projects/{project}/calls/{call}/heartbeat', [CallController::class, 'heartbeat'])
            ->middleware('throttle:call-poll');
        Route::post('/projects/{project}/calls/{call}/leave', [CallController::class, 'leave']);
        Route::post('/projects/{project}/calls/{call}/decline', [CallController::class, 'decline']);
        Route::post('/projects/{project}/calls/{call}/end', [CallController::class, 'end']);
        Route::post('/projects/{project}/calls/{call}/signals', [CallSignalController::class, 'store'])
            ->middleware('throttle:signals');

        // Invoices (reads only — every write is in the developer group above)
        Route::get('/projects/{project}/invoices', [InvoiceController::class, 'index']);
        Route::get('/projects/{project}/invoices/{invoice}', [InvoiceController::class, 'show']);
    });

    // Clients (developer only — the client directory holds every client's contact details)
    Route::middleware('role:developer')->group(function () {
        Route::get('/clients', [ClientController::class, 'index']);
        Route::put('/clients/{user}', [ClientController::class, 'update']);
        // 顧客の「削除」は無くした（記録が一緒に消えるため）。利用を止める・再開するだけ。
        Route::post('/clients/{user}/deactivate', [ClientController::class, 'deactivate']);
        Route::post('/clients/{user}/reactivate', [ClientController::class, 'reactivate']);
        // 顧客のパスキーの一覧と取り消し（紛失・盗難・退職など）。
        Route::get('/clients/{user}/passkeys', [ClientController::class, 'passkeys']);
        Route::delete('/clients/{user}/passkeys/{passkey}', [ClientController::class, 'revokePasskey']);
        // パスキー追加リンク（どの端末でも入れなくなった顧客に送る）の発行と取り消し。
        // 発行はログインまたは本人確認から 10 分以内だけ（developer のログイン状態を盗まれても、顧客のアカウントを奪うリンクを作られないように）。
        Route::post('/clients/{user}/passkey-links', [PasskeyLinkController::class, 'store'])->middleware('recent-auth');
        Route::delete('/clients/{user}/passkey-links', [PasskeyLinkController::class, 'destroy']);
        // この顧客として見る（閲覧専用。App\Services\ViewAs）
        Route::post('/clients/{user}/view-as', [ClientController::class, 'viewAs']);
        // 確認用アカウント（.env の TEST_ACCOUNT_EMAILS）として新しいタブでログインする（App\Services\TestLogin）。
        Route::get('/test-accounts', [TestLoginController::class, 'index']);
        Route::post('/test-accounts/{user}/ticket', [TestLoginController::class, 'ticket'])->middleware('throttle:passkeys');
    });

    /*
     * Call inbox — not nested under a project because every logged-in browser
     * polls it, whatever page they are on, to find out they are being called.
     */
    Route::get('/calls/ringing', [CallInboxController::class, 'ringing'])
        ->middleware('throttle:ringing');
    Route::get('/calls/ice', [CallInboxController::class, 'ice']);

    /*
     * ミーティングの部屋（§32）。置き場所（プロジェクト・「なんでも相談」）が違っても、作った後の
     * 操作はこの 1 組。project.access を通らないので、入れるかどうかはコントローラが決める
     * （呼ばれている人で、ホストに外されておらず、その置き場所を見られる人。それ以外は 403）。
     * {call} は数字だけ（/calls/ringing・/calls/ice と取り違えないように）。
     */
    Route::get('/meetings', [CallController::class, 'mine']);
    Route::whereNumber('call')->group(function () {
        Route::get('/calls/{call}', [CallController::class, 'showCall']);
        Route::post('/calls/{call}/join', [CallController::class, 'joinCall']);
        Route::post('/calls/{call}/heartbeat', [CallController::class, 'heartbeatCall'])
            ->middleware('throttle:call-poll');
        Route::post('/calls/{call}/leave', [CallController::class, 'leaveCall']);
        Route::post('/calls/{call}/decline', [CallController::class, 'declineCall']);
        Route::post('/calls/{call}/end', [CallController::class, 'endCall']);
        Route::post('/calls/{call}/signals', [CallSignalController::class, 'storeForCall'])
            ->middleware('throttle:signals');
        // 鳴らし直し・参加者を外す。人の手で押す操作なので、作成と同じ天井でよい。
        Route::middleware('throttle:calls-create')->group(function () {
            Route::post('/calls/{call}/ring', [CallController::class, 'ringCall']);
            Route::post('/calls/{call}/participants/{user}/remove', [CallController::class, 'removeParticipant']);
        });
    });

    /*
     * Whiteboards (the "Image" menu). Not nested under a project: a board is
     * personal by default and only optionally shared with one project's client.
     * Visibility is decided inside the controller (Board::visibleTo).
     */
    Route::get('/boards', [BoardController::class, 'index']);
    Route::get('/boards/{board}', [BoardController::class, 'show']);
    // 自動保存は最短 1 秒おき（60/分）なので、その 2 倍を天井にする。
    Route::middleware('throttle:board-save')->group(function () {
        Route::put('/boards/{board}', [BoardController::class, 'update']);
        Route::delete('/boards/{board}', [BoardController::class, 'destroy']);
    });
    // 作成と複製は人の手で押す操作。複製は小さな要求で最大 8MB を書き込めるので強めに抑える。
    Route::middleware('throttle:board-create')->group(function () {
        Route::post('/boards', [BoardController::class, 'store']);
        Route::post('/boards/{board}/duplicate', [BoardController::class, 'duplicate']);
    });

    /*
     * 端末への通知（Web Push）。購読は端末ごと、受け取る分類のオン・オフは利用者ごと。
     * 書き込みは自分の行にしか届かない（コントローラが $request->user() 起点で引く）。
     */
    Route::get('/push', [PushSubscriptionController::class, 'show']);
    Route::middleware('throttle:push')->group(function () {
        Route::post('/push/subscriptions', [PushSubscriptionController::class, 'store']);
        Route::delete('/push/subscriptions', [PushSubscriptionController::class, 'destroy']);
        Route::put('/push/preferences', [PushSubscriptionController::class, 'updatePreferences']);
        Route::post('/push/test', [PushSubscriptionController::class, 'test']);
    });

    /*
     * 依頼キュー（Conte Studios の VIP 方式）。顧客が依頼を積み、こちらが会社ごとの
     * 同時進行数の枠内で上から1件ずつ消化する。案件の下ではなく会社の下にぶら下がる
     * （案件は任意で紐づけるだけ）ので project.access の外に置き、会社の照合は
     * コントローラが行う（Company::isVisibleTo）。他社の依頼は 404。
     *
     * 着手・納品・保留・作業時間・枠の設定は開発者だけ。承認と修正依頼は顧客だけ
     * （コントローラ側で役割を見る。開発者が自分の納品を承認できないように）。
     */
    Route::get('/requests', [WorkRequestController::class, 'index']);
    Route::get('/requests/{workRequest}', [WorkRequestController::class, 'show']);
    Route::get('/request-queues/mine', [RequestQueueController::class, 'mine']);
    Route::get('/request-queues/{company}', [RequestQueueController::class, 'show']);
    Route::middleware('throttle:work-requests')->group(function () {
        Route::post('/requests', [WorkRequestController::class, 'store']);
        Route::put('/requests/{workRequest}', [WorkRequestController::class, 'update']);
        Route::post('/requests/reorder', [WorkRequestController::class, 'reorder']);
        Route::post('/requests/{workRequest}/comments', [WorkRequestController::class, 'comment']);
        Route::post('/requests/{workRequest}/approve', [WorkRequestController::class, 'approve']);
        Route::post('/requests/{workRequest}/revision', [WorkRequestController::class, 'revision']);
        Route::post('/requests/{workRequest}/cancel', [WorkRequestController::class, 'cancel']);
        Route::post('/request-queues/{company}/pause', [RequestQueueController::class, 'pause']);
        Route::post('/request-queues/{company}/resume', [RequestQueueController::class, 'resume']);

        Route::middleware('role:developer')->group(function () {
            Route::post('/requests/{workRequest}/start', [WorkRequestController::class, 'start']);
            Route::post('/requests/{workRequest}/deliver', [WorkRequestController::class, 'deliver']);
            Route::post('/requests/{workRequest}/hold', [WorkRequestController::class, 'hold']);
            Route::post('/requests/{workRequest}/time', [WorkRequestController::class, 'logTime']);
            Route::put('/request-queues/{company}', [RequestQueueController::class, 'update']);
            Route::post('/request-queues/{company}/next', [RequestQueueController::class, 'next']);
        });
    });
    Route::get('/request-queues', [RequestQueueController::class, 'index'])->middleware('role:developer');

    /*
     * 推薦文と紹介。書くのは顧客（自社名義だけ）、読むのは開発者（顧客は自社のものだけ）。
     * 直す・消すは書いた本人だけ（コントローラで照合）。紹介の状態を動かすのは開発者。
     */
    Route::get('/testimonials', [FeedbackController::class, 'testimonials']);
    Route::get('/referrals', [FeedbackController::class, 'referrals']);
    Route::middleware('throttle:work-requests')->group(function () {
        Route::post('/testimonials', [FeedbackController::class, 'storeTestimonial']);
        Route::patch('/testimonials/{testimonial}', [FeedbackController::class, 'updateTestimonial']);
        Route::delete('/testimonials/{testimonial}', [FeedbackController::class, 'destroyTestimonial']);
        Route::post('/referrals', [FeedbackController::class, 'storeReferral']);
        Route::patch('/referrals/{referral}', [FeedbackController::class, 'updateReferral']);
        Route::delete('/referrals/{referral}', [FeedbackController::class, 'destroyReferral']);
        Route::patch('/referrals/{referral}/status', [FeedbackController::class, 'updateReferralStatus'])->middleware('role:developer');
    });

    // Notifications
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::patch('/notifications/{notification}/read', [NotificationController::class, 'markRead']);
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead']);
});
