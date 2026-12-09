<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Subscription;
use Stripe\Event;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Invoice;
use Stripe\SetupIntent;
use Stripe\StripeClient;
use Stripe\Subscription as StripeSubscription;
use Stripe\Webhook;

/**
 * Stripe API の呼び出しをここに集める。
 *
 * コントローラーやコマンドは StripeClient を直接触らない。テストではこのクラスを
 * モックに差し替えるので、Stripe への通信は1か所だけ見ればよい。
 * Stripe から届いたオブジェクトを DB に写すのは SubscriptionSync の仕事。
 */
class StripeBilling
{
    private ?StripeClient $client = null;

    /** @var array<string, string> 税の目印（SalesTax::key）→ Stripe の税率 id。1 回の処理の間だけ覚える。 */
    private array $taxRateIds = [];

    /** @var string[]|null 自社の GST/HST 登録番号の Stripe の tax id */
    private ?array $accountTaxIds = null;

    /** 鍵が無い環境（デモ・ローカル）では支払い登録を出さない。 */
    public function enabled(): bool
    {
        return filled(config('services.stripe.secret'));
    }

    private function client(): StripeClient
    {
        return $this->client ??= new StripeClient((string) config('services.stripe.secret'));
    }

    /** 会社の Stripe Customer。無ければ作って会社に覚えさせる。 */
    public function ensureCustomer(Company $company): string
    {
        if ($company->stripe_customer_id) {
            return $company->stripe_customer_id;
        }

        $customer = $this->client()->customers->create([
            'name' => $company->name,
            'metadata' => ['lounge_company_id' => (string) $company->id],
        ]);

        $company->forceFill(['stripe_customer_id' => $customer->id])->save();

        return $customer->id;
    }

    /**
     * 顧客がカードを登録してサブスクを始める Stripe Checkout の URL。
     *
     * 価格は契約ごとに違うので price_data でその場で作る。metadata に契約の id を
     * 積んでおくと、Webhook がどの順で届いても（checkout より先に subscription.created
     * が来ても）どの行の話か引ける。金額は税抜きで、GST/HST は Stripe が請求のたびに足す。
     */
    public function checkoutUrl(Subscription $subscription, string $customerId, string $successUrl, string $cancelUrl): string
    {
        $meta = ['lounge_subscription_id' => (string) $subscription->id];

        $session = $this->client()->checkout->sessions->create([
            'mode' => 'subscription',
            'customer' => $customerId,
            'client_reference_id' => (string) $subscription->id,
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => $subscription->currency,
                    'unit_amount' => $subscription->amount_cents,
                    'recurring' => ['interval' => $subscription->interval],
                    'product_data' => ['name' => $subscription->name],
                ],
            ]],
            'subscription_data' => ['metadata' => $meta, ...$this->taxParams($subscription->company)],
            // 画面で「クレジットカード」を選んだ人の入口なので、カード（Apple Pay・Google Pay を含む）だけにする。
            'allowed_payment_method_types' => ['card'],
            'metadata' => $meta,
            'locale' => 'auto',
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
        ]);

        return $session->url;
    }

    /**
     * 顧客が銀行口座（カナダの口座引き落とし＝PAD）を登録する Stripe Checkout の URL。
     *
     * Checkout はサブスクでは口座引き落としに対応していないので、setup モードで口座と
     * 引き落としの同意（mandate）だけを取り、口座の確認が済んだら startWithBankAccount で
     * サブスクを作る（BankDebitSetup）。口座番号はこのサーバーを一切通らない。
     */
    public function bankSetupUrl(Subscription $subscription, string $customerId, string $successUrl, string $cancelUrl): string
    {
        $meta = ['lounge_subscription_id' => (string) $subscription->id];

        $session = $this->client()->checkout->sessions->create([
            'mode' => 'setup',
            'customer' => $customerId,
            'client_reference_id' => (string) $subscription->id,
            'currency' => $subscription->currency,
            // 口座引き落としだけに絞る（API 2026-09-30 から payment_method_types は使えない）。
            // Stripe ダッシュボードの「決済手段」で Canadian pre-authorized debits が有効になっている必要がある。
            'allowed_payment_method_types' => ['acss_debit'],
            'payment_method_options' => [
                'acss_debit' => [
                    'currency' => $subscription->currency,
                    'mandate_options' => [
                        // この口座をサブスク・請求書の引き落としに使う同意にする。引き落としの周期・日付は
                        // Stripe がサブスクから決めるので、payment_schedule・interval_description は
                        // 一緒に渡せない（渡すと Stripe が拒否する。2026-12 にテスト環境で確認）。
                        'default_for' => ['invoice', 'subscription'],
                        // お客さんは会社（事業用の口座）。
                        'transaction_type' => 'business',
                    ],
                    // その場で確認（オンラインバンキングにログイン）、無理なら少額入金で確認。
                    'verification_method' => 'automatic',
                ],
            ],
            'setup_intent_data' => ['metadata' => $meta],
            'metadata' => $meta,
            'locale' => 'auto',
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
        ]);

        return $session->url;
    }

    public function retrieveSetupIntent(string $id): SetupIntent
    {
        return $this->client()->setupIntents->retrieve($id);
    }

    /**
     * 確認の済んだ銀行口座でサブスクを始める。
     *
     * 口座は会社（Stripe Customer）の既定の支払い方法にする。サブスク側に持たせないので、
     * お客さんがカスタマーポータルで支払い方法を変えたときも、既定が差し替わるだけで済む。
     * Webhook の再送で二重に作らないよう、SetupIntent ごとの冪等キーを付ける。
     */
    public function startWithBankAccount(Subscription $subscription, string $customerId, string $paymentMethodId, string $setupIntentId): StripeSubscription
    {
        $this->client()->customers->update($customerId, [
            'invoice_settings' => ['default_payment_method' => $paymentMethodId],
        ]);

        $meta = ['lounge_subscription_id' => (string) $subscription->id];
        $key = "lounge-{$subscription->id}-{$setupIntentId}";

        // サブスクの price_data は商品を名前で作れない（Checkout と違う）ので、先に商品を作る。
        $product = $this->client()->products->create([
            'name' => $subscription->name,
            'metadata' => $meta,
        ], ['idempotency_key' => $key.'-product']);

        return $this->client()->subscriptions->create([
            'customer' => $customerId,
            'items' => [[
                'price_data' => [
                    'currency' => $subscription->currency,
                    'product' => $product->id,
                    'unit_amount' => $subscription->amount_cents,
                    'recurring' => ['interval' => $subscription->interval],
                ],
            ]],
            'collection_method' => 'charge_automatically',
            'metadata' => $meta,
            ...$this->taxParams($subscription->company),
        ], ['idempotency_key' => $key.'-subscription']);
    }

    public function retrieveSubscription(string $id): StripeSubscription
    {
        return $this->client()->subscriptions->retrieve($id);
    }

    /**
     * 金額・周期の変更。日割りはしない（次回の請求から新しい金額になる）。
     * 料金ページの規約「日割りの返金は行っていません」と揃えている。
     * 税もここで今の設定（会社の州・率）に合わせ直す。
     */
    public function changePrice(Subscription $subscription): StripeSubscription
    {
        return $this->client()->subscriptions->update($subscription->stripe_subscription_id, [
            'items' => [[
                'id' => $subscription->stripe_item_id,
                'price_data' => [
                    'currency' => $subscription->currency,
                    'product' => $subscription->stripe_product_id,
                    'unit_amount' => $subscription->amount_cents,
                    'recurring' => ['interval' => $subscription->interval],
                ],
            ]],
            'proration_behavior' => 'none',
            ...$this->taxParams($subscription->company, clearing: true),
        ]);
    }

    /**
     * 会社の州が変わった・税率を直したときに、稼働中のサブスクの税を今の設定に合わせる
     * （次回の請求から）。会社の編集と、毎日の照合（subscriptions:sync）から呼ばれる。
     */
    public function applyTax(Subscription $subscription): StripeSubscription
    {
        return $this->client()->subscriptions->update(
            $subscription->stripe_subscription_id,
            $this->taxParams($subscription->company, clearing: true),
        );
    }

    /** Stripe 上のサブスクの税（税率と登録番号）が、今の設定どおりか。 */
    public function taxIsCurrent(StripeSubscription $remote, Company $company): bool
    {
        $ids = fn (mixed $list) => collect($list ?? [])
            ->map(fn ($x) => is_string($x) ? $x : data_get($x, 'id'))
            ->filter()->sort()->values()->all();

        $rate = $this->taxRateFor($company);

        return $ids(data_get($remote, 'default_tax_rates')) === ($rate ? [$rate] : [])
            && $ids(data_get($remote, 'invoice_settings.account_tax_ids')) === collect($this->accountTaxIds())->sort()->values()->all();
    }

    /**
     * 会社の州の GST/HST にあたる Stripe の税率（txr_...）。無ければ作る。
     *
     * Stripe の税率は後から率を変えられないので、「州・種類・率」の目印（metadata）で探し、
     * 見つからなければ新しく作る。config/tax.php の率を直すと、次からは新しい税率が使われる。
     */
    public function taxRateFor(?Company $company): ?string
    {
        $tax = SalesTax::forCompany($company);
        if (! $tax) {
            return null;
        }

        $key = SalesTax::key($tax);
        if (isset($this->taxRateIds[$key])) {
            return $this->taxRateIds[$key];
        }

        foreach ($this->client()->taxRates->all(['active' => true, 'limit' => 100])->autoPagingIterator() as $rate) {
            if (data_get($rate, 'metadata.lounge_tax_key') === $key && ! $rate->inclusive) {
                return $this->taxRateIds[$key] = $rate->id;
            }
        }

        $rate = $this->client()->taxRates->create([
            'display_name' => $tax['label'],
            'description' => "{$tax['label']} {$tax['rate']}% ({$tax['region']})",
            'percentage' => $tax['rate'],
            'inclusive' => false,
            'country' => 'CA',
            'state' => $tax['region'],
            'jurisdiction' => $tax['region'],
            'tax_type' => strtolower($tax['label']),
            'metadata' => ['lounge_tax_key' => $key],
        ], ['idempotency_key' => 'lounge-tax-rate-'.$key]);

        return $this->taxRateIds[$key] = $rate->id;
    }

    /**
     * 請求書・領収書に載せる自社の GST/HST 登録番号（Stripe の tax id。txi_...）。
     * .env に番号が無ければ空。Stripe に無ければ登録する。
     *
     * @return string[]
     */
    public function accountTaxIds(): array
    {
        if ($this->accountTaxIds !== null) {
            return $this->accountTaxIds;
        }

        $number = SalesTax::registrationNumber();
        if (! $number) {
            return $this->accountTaxIds = [];
        }

        foreach ($this->client()->taxIds->all(['owner' => ['type' => 'self'], 'limit' => 100])->autoPagingIterator() as $taxId) {
            if ($taxId->type === 'ca_gst_hst' && strtoupper(preg_replace('/[\s-]+/', '', (string) $taxId->value)) === $number) {
                return $this->accountTaxIds = [$taxId->id];
            }
        }

        $taxId = $this->client()->taxIds->create([
            'type' => 'ca_gst_hst',
            'value' => $number,
            'owner' => ['type' => 'self'],
        ]);

        return $this->accountTaxIds = [$taxId->id];
    }

    /**
     * サブスクに付ける税の項目。clearing=true は既存のサブスクの更新用で、
     * 税が無くなったときに Stripe 側の値を空にする（Stripe は '' で消す）。
     */
    private function taxParams(?Company $company, bool $clearing = false): array
    {
        $rate = $this->taxRateFor($company);
        $taxIds = $this->accountTaxIds();
        $params = [];

        if ($rate || $clearing) {
            $params['default_tax_rates'] = $rate ? [$rate] : '';
        }
        if ($taxIds || $clearing) {
            $params['invoice_settings'] = ['account_tax_ids' => $taxIds ?: ''];
        }

        return $params;
    }

    public function setCancelAtPeriodEnd(string $id, bool $cancel): StripeSubscription
    {
        return $this->client()->subscriptions->update($id, ['cancel_at_period_end' => $cancel]);
    }

    public function cancelNow(string $id): StripeSubscription
    {
        return $this->client()->subscriptions->cancel($id);
    }

    /** カードの変更・Stripe 発行の請求書の閲覧ができる Stripe のカスタマーポータル。 */
    public function portalUrl(string $customerId, string $returnUrl): string
    {
        $params = ['customer' => $customerId, 'return_url' => $returnUrl];

        // API で作ったポータル設定は Stripe の「既定」にならないので、id を明示して使う。
        // 未設定ならダッシュボードで保存した既定の設定が使われる。
        if ($configuration = config('services.stripe.portal_configuration')) {
            $params['configuration'] = $configuration;
        }

        return $this->client()->billingPortal->sessions->create($params)->url;
    }

    /** @return iterable<Invoice> */
    public function invoicesFor(string $subscriptionId): iterable
    {
        return $this->client()->invoices->all([
            'subscription' => $subscriptionId,
            'limit' => 100,
        ])->autoPagingIterator();
    }

    /**
     * Webhook の署名を検証してイベントにする。偽装された POST はここで例外になる。
     *
     * @throws \UnexpectedValueException|SignatureVerificationException
     */
    public function constructEvent(string $payload, string $signature): Event
    {
        return Webhook::constructEvent($payload, $signature, (string) config('services.stripe.webhook_secret'));
    }
}
