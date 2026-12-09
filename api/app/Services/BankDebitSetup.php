<?php

namespace App\Services;

use App\Models\Subscription;
use Illuminate\Support\Facades\DB;

/**
 * 銀行口座（カナダの口座引き落とし＝PAD）でサブスクを始める流れ。Webhook から呼ばれる。
 *
 * Stripe Checkout はサブスクでは口座引き落としに対応していないので、2 段にしている。
 *   1. 顧客が Checkout の setup モードで口座を登録し、引き落としに同意する
 *      （StripeBilling::bankSetupUrl。口座番号はこのサーバーを通らない）
 *   2. 口座の確認が済んだら、ここで Stripe のサブスクを作る
 * 確認はその場で済む（オンラインバンキングにログイン）ことも、少額入金の確認で
 * 1〜2 営業日かかることもある。届く Webhook とその順番がそれで変わるので、
 * checkout.session.completed と setup_intent.succeeded のどちらから来ても、
 * サブスクは 1 回だけ作る（行のロック＋Stripe の冪等キー）。
 * Webhook を取りこぼしても、reconcile（毎日の照合と、顧客の「確認する」ボタン）で追いつく。
 */
class BankDebitSetup
{
    public function __construct(private StripeBilling $stripe, private SubscriptionSync $sync) {}

    /** checkout.session.completed（mode=setup）。顧客が口座を登録し終えた。 */
    public function sessionCompleted(object $session): void
    {
        $local = $this->localFor($session);
        $setupIntentId = is_string($session->setup_intent ?? null)
            ? $session->setup_intent
            : data_get($session, 'setup_intent.id');
        if (! $local || ! $setupIntentId) {
            return;
        }

        $this->handle($local, $this->stripe->retrieveSetupIntent($setupIntentId));
    }

    /** setup_intent.succeeded。口座の確認が済んだ（少額入金の確認が済んだときも、その場で済んだときも届く）。 */
    public function setupSucceeded(object $setupIntent): void
    {
        if ($local = $this->localFor($setupIntent)) {
            $this->handle($local, $setupIntent);
        }
    }

    /** setup_intent.setup_failed。少額入金の確認に失敗した・期限が切れたなど。登録し直してもらう。 */
    public function setupFailed(object $setupIntent): void
    {
        if ($local = $this->localFor($setupIntent)) {
            $this->markFailed($local, $setupIntent->id);
        }
    }

    /**
     * 口座の確認待ちの契約を、Stripe の今の状態に合わせる（Webhook の取りこぼし対策）。
     * 確認が済んでいれば始め、失敗していれば登録し直しを案内する。
     *
     * @return string|null まだ少額入金の確認待ちなら、Stripe の確認ページ（金額を入れる画面）の URL
     */
    public function reconcile(Subscription $local): ?string
    {
        if (! $local->awaitsBankVerification()) {
            return null;
        }

        $setupIntent = $this->stripe->retrieveSetupIntent($local->stripe_setup_intent_id);
        $status = $setupIntent->status ?? null;

        if ($status === 'succeeded') {
            $this->handle($local, $setupIntent);

            return null;
        }
        // 確認に失敗すると、SetupIntent は支払い方法の入れ直し待ちに戻る。
        if (in_array($status, ['requires_payment_method', 'canceled'], true)) {
            $this->markFailed($local, $setupIntent->id);

            return null;
        }

        $url = data_get($setupIntent, 'next_action.verify_with_microdeposits.hosted_verification_url');

        return is_string($url) && str_starts_with($url, 'https://') ? $url : null;
    }

    private function handle(Subscription $local, object $setupIntent): void
    {
        $status = $setupIntent->status ?? null;

        if ($status !== 'succeeded') {
            // 少額入金での確認待ち。確認が済むと setup_intent.succeeded が届く。
            if (in_array($status, ['requires_action', 'processing'], true) && $local->awaitsCheckout()) {
                $local->forceFill(['stripe_setup_intent_id' => $setupIntent->id])->save();
            }

            return;
        }

        $paymentMethodId = is_string($setupIntent->payment_method ?? null)
            ? $setupIntent->payment_method
            : data_get($setupIntent, 'payment_method.id');
        $customerId = is_string($setupIntent->customer ?? null)
            ? $setupIntent->customer
            : data_get($setupIntent, 'customer.id');
        if (! $paymentMethodId || ! $customerId) {
            return;
        }

        $started = DB::transaction(function () use ($local, $setupIntent, $paymentMethodId, $customerId) {
            $row = Subscription::with('company')->whereKey($local->id)->lockForUpdate()->first();

            // もう始まっている（カードで始めた・同じ通知の再送）、または取り消された契約。
            if (! $row || ! $row->awaitsCheckout()) {
                return null;
            }
            // その会社の Stripe Customer の口座でなければ使わない。
            if (! $row->company || $row->company->stripe_customer_id !== $customerId) {
                return null;
            }

            $remote = $this->stripe->startWithBankAccount($row, $customerId, $paymentMethodId, $setupIntent->id);
            $row->forceFill(['stripe_subscription_id' => $remote->id, 'stripe_setup_intent_id' => null])->save();
            $this->sync->applySubscription($remote, $row);

            return $row;
        });

        if ($started) {
            // 「顧客が支払いを登録した」を開発者へ（カードのときと同じお知らせ）。
            $started->notify('subscription_started', developers: true, clients: false);
        }
    }

    /** 口座の確認ができなかった。待ちを解いて、顧客（と開発者）に登録し直しを知らせる。1 回だけ。 */
    private function markFailed(Subscription $local, string $setupIntentId): void
    {
        $failed = DB::transaction(function () use ($local, $setupIntentId) {
            $row = Subscription::with('company')->whereKey($local->id)->lockForUpdate()->first();

            // 別の口座・カードで登録し直した後に、前の口座の失敗が届いた場合は何もしない。
            if (! $row || $row->stripe_setup_intent_id !== $setupIntentId) {
                return null;
            }

            $row->forceFill(['stripe_setup_intent_id' => null])->save();

            return $row;
        });

        $failed?->notify('subscription_bank_failed', developers: true);
    }

    private function localFor(object $obj): ?Subscription
    {
        $id = data_get($obj, 'metadata.lounge_subscription_id') ?? ($obj->client_reference_id ?? null);

        return ctype_digit((string) $id) ? Subscription::with('company')->find((int) $id) : null;
    }
}
