<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Notification;
use App\Models\Subscription;
use App\Models\User;
use App\Services\StripeBilling;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Mockery\MockInterface;
use Stripe\SetupIntent;
use Stripe\Subscription as StripeSubscription;
use Tests\TestCase;

/**
 * 銀行口座（カナダの口座引き落とし＝PAD）でのサブスクの開始と、州ごとの GST/HST。
 *
 * Stripe への通信は StripeBilling をモックして止める。Webhook の署名検証は本物を通す。
 * 口座の確認は「その場で済む」「少額入金で 1〜2 営業日後」「失敗」のどれもありえて、
 * Webhook は重複・順不同で届くので、サブスクが必ず 1 回だけ作られることを確かめる。
 */
class BankDebitSubscriptionTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK_SECRET = 'whsec_test_secret';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.stripe.webhook_secret' => self::WEBHOOK_SECRET]);
    }

    private function company(array $attrs = []): Company
    {
        $company = Company::factory()->create();
        $company->forceFill(['stripe_customer_id' => 'cus_123', ...$attrs])->save();

        return $company;
    }

    private function clientOf(Company $company): User
    {
        $client = User::factory()->client()->create();
        $client->companies()->attach($company->id);

        return $client;
    }

    private function subscription(Company $company, array $attrs = []): Subscription
    {
        return Subscription::create([
            'company_id' => $company->id,
            'name' => 'Hosting & maintenance',
            'amount_cents' => 4900,
            'currency' => 'cad',
            'interval' => 'month',
            'status' => 'pending',
            ...$attrs,
        ]);
    }

    /** 銀行口座を登録して、少額入金での確認を待っている契約。 */
    private function waitingForBank(Company $company, string $setupIntentId = 'seti_1'): Subscription
    {
        $sub = $this->subscription($company);
        $sub->forceFill(['stripe_setup_intent_id' => $setupIntentId])->save();

        return $sub;
    }

    private function setupIntent(string $status, int $localId, string $id = 'seti_1', array $extra = []): SetupIntent
    {
        return SetupIntent::constructFrom([
            'id' => $id,
            'object' => 'setup_intent',
            'status' => $status,
            'customer' => 'cus_123',
            'payment_method' => 'pm_bank',
            'payment_method_types' => ['acss_debit'],
            'metadata' => ['lounge_subscription_id' => (string) $localId],
            ...$extra,
        ]);
    }

    private function remoteSubscription(int $localId, array $overrides = [], int $amount = 4900): StripeSubscription
    {
        return StripeSubscription::constructFrom([
            'id' => 'sub_123',
            'object' => 'subscription',
            'status' => 'active',
            'cancel_at_period_end' => false,
            'canceled_at' => null,
            'start_date' => 1_790_000_000,
            'metadata' => ['lounge_subscription_id' => (string) $localId],
            'items' => [
                'object' => 'list',
                'data' => [[
                    'id' => 'si_123',
                    'object' => 'subscription_item',
                    'current_period_end' => 1_792_592_000,
                    'price' => [
                        'id' => 'price_123',
                        'object' => 'price',
                        'product' => 'prod_123',
                        'currency' => 'cad',
                        'unit_amount' => $amount,
                        'recurring' => ['interval' => 'month'],
                    ],
                ]],
            ],
            ...$overrides,
        ]);
    }

    private function postWebhook(array $event)
    {
        $payload = json_encode($event);
        $t = time();
        $sig = 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$payload, self::WEBHOOK_SECRET);

        return $this->call('POST', '/stripe/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $sig,
        ], $payload);
    }

    private function event(string $type, array $object): array
    {
        return ['id' => 'evt_'.uniqid(), 'object' => 'event', 'type' => $type, 'data' => ['object' => $object]];
    }

    private function setupSessionCompleted(int $localId, string $setupIntentId = 'seti_1'): array
    {
        return $this->event('checkout.session.completed', [
            'id' => 'cs_bank', 'object' => 'checkout.session', 'mode' => 'setup',
            'setup_intent' => $setupIntentId, 'client_reference_id' => (string) $localId,
            'metadata' => ['lounge_subscription_id' => (string) $localId],
        ]);
    }

    private function notified(User $user, string $type): int
    {
        return Notification::where('user_id', $user->id)->where('type', $type)->count();
    }

    // ------------------------------------------------------------------
    // 支払い方法の選択
    // ------------------------------------------------------------------

    public function test_choosing_bank_gives_the_client_a_bank_setup_url(): void
    {
        $company = $this->company();
        $client = $this->clientOf($company);
        $sub = $this->subscription($company);

        $this->mock(StripeBilling::class, function (MockInterface $m) use ($sub) {
            $m->shouldReceive('enabled')->andReturnTrue();
            $m->shouldReceive('ensureCustomer')->once()->andReturn('cus_123');
            $m->shouldReceive('bankSetupUrl')->once()
                ->withArgs(fn ($s, $cus, $ok, $cancel) => $s->is($sub) && $cus === 'cus_123'
                    && str_contains($ok, 'checkout=bank') && str_contains($cancel, 'checkout=canceled'))
                ->andReturn('https://checkout.stripe.com/c/pay/bank');
            $m->shouldNotReceive('checkoutUrl');
        });

        $this->actingAs($client)->postJson("/billing/subscriptions/{$sub->id}/checkout", ['method' => 'bank'])
            ->assertOk()->assertJsonPath('url', 'https://checkout.stripe.com/c/pay/bank');
    }

    public function test_an_unknown_payment_method_is_rejected(): void
    {
        $company = $this->company();
        $client = $this->clientOf($company);
        $sub = $this->subscription($company);

        $this->mock(StripeBilling::class, function (MockInterface $m) {
            $m->shouldNotReceive('checkoutUrl', 'bankSetupUrl', 'ensureCustomer');
        });

        $this->actingAs($client)->postJson("/billing/subscriptions/{$sub->id}/checkout", ['method' => 'paypal'])
            ->assertUnprocessable()->assertJsonValidationErrors('method');
    }

    // ------------------------------------------------------------------
    // 口座の確認と開始（Webhook）
    // ------------------------------------------------------------------

    public function test_a_bank_account_verified_on_the_spot_starts_the_subscription_once(): void
    {
        $dev = User::factory()->developer()->create();
        $company = $this->company();
        $client = $this->clientOf($company);
        $sub = $this->subscription($company);

        $this->partialMock(StripeBilling::class, function (MockInterface $m) use ($sub) {
            $m->shouldReceive('retrieveSetupIntent')->with('seti_1')->andReturn($this->setupIntent('succeeded', $sub->id));
            $m->shouldReceive('startWithBankAccount')->once()
                ->withArgs(fn ($s, $cus, $pm, $seti) => $s->is($sub) && $cus === 'cus_123' && $pm === 'pm_bank' && $seti === 'seti_1')
                ->andReturn($this->remoteSubscription($sub->id));
        });

        // checkout.session.completed と setup_intent.succeeded の両方が届き、さらに再送もある。
        $this->postWebhook($this->setupSessionCompleted($sub->id))->assertOk();
        $this->postWebhook($this->event('setup_intent.succeeded', $this->setupIntent('succeeded', $sub->id)->toArray()))->assertOk();
        $this->postWebhook($this->setupSessionCompleted($sub->id))->assertOk();

        $sub->refresh();
        $this->assertSame('active', $sub->status);
        $this->assertSame('sub_123', $sub->stripe_subscription_id);
        $this->assertNull($sub->stripe_setup_intent_id);
        $this->assertSame(1, $this->notified($dev, 'subscription_started'));
        $this->assertSame(0, $this->notified($client, 'subscription_started'));
    }

    public function test_micro_deposit_verification_waits_then_starts_when_verified(): void
    {
        $company = $this->company();
        $client = $this->clientOf($company);
        $sub = $this->subscription($company);

        $this->partialMock(StripeBilling::class, function (MockInterface $m) use ($sub) {
            $m->shouldReceive('retrieveSetupIntent')->with('seti_1')->andReturn($this->setupIntent('requires_action', $sub->id));
            $m->shouldReceive('startWithBankAccount')->once()->andReturn($this->remoteSubscription($sub->id));
        });

        $this->postWebhook($this->setupSessionCompleted($sub->id))->assertOk();

        $this->assertSame('seti_1', $sub->fresh()->stripe_setup_intent_id);
        $this->actingAs($client)->getJson("/billing/subscriptions/{$sub->id}")
            ->assertJsonPath('data.awaits_bank_verification', true)
            ->assertJsonPath('data.is_live', false);

        // 1〜2 営業日後、顧客が入金額を入れて確認が済んだ。
        $this->postWebhook($this->event('setup_intent.succeeded', $this->setupIntent('succeeded', $sub->id)->toArray()))->assertOk();

        $this->actingAs($client)->getJson("/billing/subscriptions/{$sub->id}")
            ->assertJsonPath('data.awaits_bank_verification', false)
            ->assertJsonPath('data.awaits_checkout', false)
            ->assertJsonPath('data.is_live', true);
    }

    public function test_a_failed_verification_clears_the_wait_and_tells_the_client_once(): void
    {
        $dev = User::factory()->developer()->create();
        $company = $this->company();
        $client = $this->clientOf($company);
        $sub = $this->waitingForBank($company);

        $failed = $this->event('setup_intent.setup_failed', $this->setupIntent('requires_payment_method', $sub->id)->toArray());
        $this->postWebhook($failed)->assertOk();
        $this->postWebhook($failed)->assertOk(); // 再送

        $sub->refresh();
        $this->assertNull($sub->stripe_setup_intent_id);
        $this->assertTrue($sub->awaitsCheckout()); // もう一度、口座かカードを登録できる
        $this->assertSame(1, $this->notified($client, 'subscription_bank_failed'));
        $this->assertSame(1, $this->notified($dev, 'subscription_bank_failed'));
    }

    public function test_a_late_failure_for_an_older_bank_account_is_ignored(): void
    {
        $company = $this->company();
        $client = $this->clientOf($company);
        $sub = $this->waitingForBank($company, 'seti_new');

        $this->postWebhook($this->event('setup_intent.setup_failed',
            $this->setupIntent('requires_payment_method', $sub->id, id: 'seti_old')->toArray()))->assertOk();

        $this->assertSame('seti_new', $sub->fresh()->stripe_setup_intent_id);
        $this->assertSame(0, $this->notified($client, 'subscription_bank_failed'));
    }

    public function test_a_bank_account_of_another_stripe_customer_is_never_used(): void
    {
        $company = $this->company();
        $sub = $this->subscription($company);

        $this->partialMock(StripeBilling::class, function (MockInterface $m) use ($sub) {
            $m->shouldReceive('retrieveSetupIntent')
                ->andReturn($this->setupIntent('succeeded', $sub->id, extra: ['customer' => 'cus_someone_else']));
            $m->shouldNotReceive('startWithBankAccount');
        });

        $this->postWebhook($this->setupSessionCompleted($sub->id))->assertOk();

        $sub->refresh();
        $this->assertNull($sub->stripe_subscription_id);
        $this->assertSame('pending', $sub->status);
    }

    public function test_a_card_checkout_supersedes_a_pending_bank_verification(): void
    {
        $company = $this->company();
        $sub = $this->waitingForBank($company);

        $this->partialMock(StripeBilling::class, function (MockInterface $m) use ($sub) {
            $m->shouldReceive('retrieveSubscription')->with('sub_123')->andReturn($this->remoteSubscription($sub->id));
            $m->shouldNotReceive('startWithBankAccount');
        });

        // 確認を待たずに、カードで始めた。
        $this->postWebhook($this->event('checkout.session.completed', [
            'id' => 'cs_card', 'object' => 'checkout.session', 'mode' => 'subscription',
            'subscription' => 'sub_123', 'client_reference_id' => (string) $sub->id,
            'metadata' => ['lounge_subscription_id' => (string) $sub->id],
        ]))->assertOk();

        $this->assertNull($sub->fresh()->stripe_setup_intent_id);

        // その後で口座の確認が済んでも、二重には始めない。
        $this->postWebhook($this->event('setup_intent.succeeded', $this->setupIntent('succeeded', $sub->id)->toArray()))->assertOk();

        $sub->refresh();
        $this->assertSame('sub_123', $sub->stripe_subscription_id);
        $this->assertSame('active', $sub->status);
    }

    public function test_a_subscription_whose_first_payment_expired_can_be_restarted_with_a_bank_account(): void
    {
        $company = $this->company();
        $sub = $this->subscription($company, [
            'status' => 'incomplete_expired',
            'stripe_subscription_id' => 'sub_expired',
        ]);

        $this->partialMock(StripeBilling::class, function (MockInterface $m) use ($sub) {
            $m->shouldReceive('retrieveSetupIntent')->with('seti_1')->andReturn($this->setupIntent('succeeded', $sub->id));
            $m->shouldReceive('startWithBankAccount')->once()->andReturn($this->remoteSubscription($sub->id));
        });

        $this->postWebhook($this->setupSessionCompleted($sub->id))->assertOk();

        $sub->refresh();
        $this->assertSame('sub_123', $sub->stripe_subscription_id);
        $this->assertSame('active', $sub->status);
    }

    // ------------------------------------------------------------------
    // 確認ページへ（Lounge のボタン）と、取りこぼしの追いつき
    // ------------------------------------------------------------------

    public function test_the_client_can_open_the_deposit_amounts_page_from_lounge(): void
    {
        $company = $this->company();
        $client = $this->clientOf($company);
        $sub = $this->waitingForBank($company);
        $notWaiting = $this->subscription($company, ['name' => 'Not waiting']);
        $url = 'https://payments.stripe.com/microdeposit/sacs_test';

        $this->mock(StripeBilling::class, function (MockInterface $m) use ($sub, $url) {
            $m->shouldReceive('enabled')->andReturnTrue();
            $m->shouldReceive('retrieveSetupIntent')->with('seti_1')->andReturn($this->setupIntent('requires_action', $sub->id, extra: [
                'next_action' => [
                    'type' => 'verify_with_microdeposits',
                    'verify_with_microdeposits' => ['hosted_verification_url' => $url, 'microdeposit_type' => 'amounts'],
                ],
            ]));
            $m->shouldNotReceive('startWithBankAccount');
        });

        $this->actingAs($client)->postJson("/billing/subscriptions/{$sub->id}/verify-bank")
            ->assertOk()->assertJsonPath('url', $url)->assertJsonPath('data.awaits_bank_verification', true);

        // 口座を入れるのは契約先の顧客本人だけ。
        $dev = User::factory()->developer()->create();
        $this->actingAs($dev)->postJson("/billing/subscriptions/{$sub->id}/verify-bank")->assertForbidden();
        $outsider = $this->clientOf(Company::factory()->create());
        $this->actingAs($outsider)->postJson("/billing/subscriptions/{$sub->id}/verify-bank")->assertForbidden();

        $this->actingAs($client)->postJson("/billing/subscriptions/{$notWaiting->id}/verify-bank")->assertUnprocessable();
    }

    public function test_verify_bank_starts_the_subscription_when_the_webhook_was_missed(): void
    {
        $company = $this->company();
        $client = $this->clientOf($company);
        $sub = $this->waitingForBank($company);

        $this->partialMock(StripeBilling::class, function (MockInterface $m) use ($sub) {
            $m->shouldReceive('enabled')->andReturnTrue();
            $m->shouldReceive('retrieveSetupIntent')->with('seti_1')->andReturn($this->setupIntent('succeeded', $sub->id));
            $m->shouldReceive('startWithBankAccount')->once()->andReturn($this->remoteSubscription($sub->id));
        });

        $this->actingAs($client)->postJson("/billing/subscriptions/{$sub->id}/verify-bank")
            ->assertOk()
            ->assertJsonPath('url', null)
            ->assertJsonPath('data.is_live', true)
            ->assertJsonPath('data.awaits_bank_verification', false);
    }

    public function test_the_daily_sync_starts_verified_bank_accounts_and_releases_failed_ones(): void
    {
        $company = $this->company();
        $client = $this->clientOf($company);
        $verified = $this->waitingForBank($company, 'seti_ok');
        $failed = $this->waitingForBank($company, 'seti_bad');

        $this->partialMock(StripeBilling::class, function (MockInterface $m) use ($verified, $failed) {
            $m->shouldReceive('enabled')->andReturnTrue();
            $m->shouldReceive('retrieveSetupIntent')->with('seti_ok')
                ->andReturn($this->setupIntent('succeeded', $verified->id, id: 'seti_ok'));
            $m->shouldReceive('retrieveSetupIntent')->with('seti_bad')
                ->andReturn($this->setupIntent('requires_payment_method', $failed->id, id: 'seti_bad'));
            $m->shouldReceive('startWithBankAccount')->once()->andReturn($this->remoteSubscription($verified->id));
            // 始まった契約は、続けていつもの照合も通る。
            $m->shouldReceive('retrieveSubscription')->with('sub_123')->andReturn($this->remoteSubscription($verified->id));
            $m->shouldReceive('taxIsCurrent')->andReturnTrue();
            $m->shouldReceive('invoicesFor')->andReturn([]);
        });

        $this->artisan('subscriptions:sync')->assertSuccessful();

        $this->assertSame('active', $verified->fresh()->status);
        $this->assertNull($failed->fresh()->stripe_setup_intent_id);
        $this->assertSame(1, $this->notified($client, 'subscription_bank_failed'));
    }

    // ------------------------------------------------------------------
    // 少額入金の確認忘れの催促（毎日の照合のとき）
    // ------------------------------------------------------------------

    /** 少額入金の金額の入力待ちの SetupIntent。$registeredAt に口座を登録した。 */
    private function waitingIntent(Subscription $sub, Carbon $registeredAt, string $id = 'seti_1'): SetupIntent
    {
        return $this->setupIntent('requires_action', $sub->id, id: $id, extra: [
            'created' => $registeredAt->timestamp,
            'next_action' => [
                'type' => 'verify_with_microdeposits',
                'verify_with_microdeposits' => [
                    'hosted_verification_url' => 'https://payments.stripe.com/microdeposit/sacs_test',
                    'microdeposit_type' => 'amounts',
                ],
            ],
        ]);
    }

    public function test_the_daily_sync_reminds_about_an_unverified_bank_account_after_three_and_seven_days_only(): void
    {
        $company = $this->company();
        $client = $this->clientOf($company);
        $outsider = $this->clientOf(Company::factory()->create());
        $dev = User::factory()->developer()->create();
        $sub = $this->waitingForBank($company);
        $registeredAt = now();

        $this->partialMock(StripeBilling::class, function (MockInterface $m) use ($sub, $registeredAt) {
            $m->shouldReceive('enabled')->andReturnTrue();
            $m->shouldReceive('retrieveSetupIntent')->with('seti_1')->andReturn($this->waitingIntent($sub, $registeredAt));
            $m->shouldNotReceive('startWithBankAccount');
        });

        // 2 日目まで：少額入金がまだ届いていないかもしれないので、何も出さない。
        $this->travel(2)->days();
        $this->artisan('subscriptions:sync')->assertSuccessful();
        $this->assertSame(0, $this->notified($client, 'subscription_bank_reminder'));

        // 3 日目：顧客と開発者に 1 回。同じ日にもう一度走っても、4 日目に走っても増えない。
        $this->travel(1)->days();
        $this->artisan('subscriptions:sync')->assertSuccessful();
        $this->artisan('subscriptions:sync')->assertSuccessful();
        $this->travel(1)->days();
        $this->artisan('subscriptions:sync')->assertSuccessful();
        $this->assertSame(1, $this->notified($client, 'subscription_bank_reminder'));
        $this->assertSame(1, $this->notified($dev, 'subscription_bank_reminder'));
        $this->assertSame(0, $this->notified($outsider, 'subscription_bank_reminder'));

        // 7 日目：もう 1 回。それ以降は出さない。
        $this->travel(3)->days();
        $this->artisan('subscriptions:sync')->assertSuccessful();
        $this->travel(2)->days();
        $this->artisan('subscriptions:sync')->assertSuccessful();
        $this->assertSame(2, $this->notified($client, 'subscription_bank_reminder'));
        $this->assertSame(2, $this->notified($dev, 'subscription_bank_reminder'));
        $this->assertTrue($sub->fresh()->awaitsBankVerification());
    }

    public function test_a_missed_week_sends_one_reminder_and_a_new_bank_account_starts_counting_again(): void
    {
        $company = $this->company();
        $client = $this->clientOf($company);
        $sub = $this->waitingForBank($company);
        $first = now();

        $this->partialMock(StripeBilling::class, function (MockInterface $m) use ($sub, $first) {
            $m->shouldReceive('enabled')->andReturnTrue();
            $m->shouldReceive('retrieveSetupIntent')->with('seti_1')->andReturn($this->waitingIntent($sub, $first));
            $m->shouldReceive('retrieveSetupIntent')->with('seti_2')
                ->andReturnUsing(fn () => $this->waitingIntent($sub, $first->copy()->addDays(8), 'seti_2'));
        });

        // 照合が 8 日止まっていた：2 回ぶんの日数が過ぎていても、出すのは 1 通。
        $this->travel(8)->days();
        $this->artisan('subscriptions:sync')->assertSuccessful();
        $this->assertSame(1, $this->notified($client, 'subscription_bank_reminder'));

        // 別の口座で登録し直した：その登録から数え直す（すぐには出さず、3 日後に出す）。
        $sub->forceFill(['stripe_setup_intent_id' => 'seti_2'])->save();
        $this->artisan('subscriptions:sync')->assertSuccessful();
        $this->assertSame(1, $this->notified($client, 'subscription_bank_reminder'));
        $this->travel(3)->days();
        $this->artisan('subscriptions:sync')->assertSuccessful();
        $this->assertSame(2, $this->notified($client, 'subscription_bank_reminder'));
    }

    public function test_opening_the_deposit_page_from_lounge_never_sends_a_reminder(): void
    {
        $company = $this->company();
        $client = $this->clientOf($company);
        $sub = $this->waitingForBank($company);
        $registeredAt = now();

        $this->mock(StripeBilling::class, function (MockInterface $m) use ($sub, $registeredAt) {
            $m->shouldReceive('enabled')->andReturnTrue();
            $m->shouldReceive('retrieveSetupIntent')->with('seti_1')->andReturn($this->waitingIntent($sub, $registeredAt));
        });

        $this->travel(5)->days();
        $this->actingAs($client)->postJson("/billing/subscriptions/{$sub->id}/verify-bank")->assertOk();

        $this->assertSame(0, $this->notified($client, 'subscription_bank_reminder'));
    }

    // ------------------------------------------------------------------
    // 引き落としの手続き中（口座引き落としは確定まで数営業日）
    // ------------------------------------------------------------------

    public function test_a_bank_debit_in_progress_is_shown_as_processing_not_as_a_failure(): void
    {
        $company = $this->company();
        $client = $this->clientOf($company);
        $sub = $this->subscription($company, ['status' => 'active', 'stripe_subscription_id' => 'sub_123']);

        $invoice = fn (string $type, string $status) => $this->event($type, [
            'id' => 'in_1', 'object' => 'invoice', 'number' => 'ABC-0001', 'status' => $status,
            'amount_due' => 5537, 'amount_paid' => 0, 'currency' => 'cad',
            'parent' => ['type' => 'subscription_details', 'subscription_details' => [
                'subscription' => 'sub_123', 'metadata' => ['lounge_subscription_id' => (string) $sub->id],
            ]],
            'lines' => ['object' => 'list', 'data' => [[
                'id' => 'il_1', 'object' => 'line_item', 'period' => ['start' => 1_790_000_000, 'end' => 1_792_592_000],
            ]]],
        ]);

        $this->postWebhook($invoice('invoice.finalized', 'open'))->assertOk();
        $this->actingAs($client)->getJson("/billing/subscriptions/{$sub->id}")
            ->assertJsonPath('data.payment_processing', true);

        // 数日後に引き落としが失敗した（残高不足など）。
        $this->postWebhook($invoice('invoice.payment_failed', 'open'))->assertOk();
        $this->actingAs($client)->getJson("/billing/subscriptions/{$sub->id}")
            ->assertJsonPath('data.payment_processing', false);
    }

    // ------------------------------------------------------------------
    // 州ごとの GST/HST
    // ------------------------------------------------------------------

    public function test_subscriptions_show_the_tax_of_the_companys_province(): void
    {
        $ontario = $this->company();
        $alberta = Company::factory()->create(['tax_region' => 'AB']);
        $dev = User::factory()->developer()->create();
        $this->subscription($ontario, ['name' => 'ON plan']);
        $this->subscription($alberta, ['name' => 'AB plan']);

        $rows = collect($this->actingAs($dev)->getJson('/billing/subscriptions')->assertOk()->json('data'))->keyBy('name');

        $this->assertSame(['region' => 'ON', 'label' => 'HST', 'rate' => 13], $rows['ON plan']['tax']);
        $this->assertEquals(6.37, $rows['ON plan']['tax_amount']);
        $this->assertEquals(55.37, $rows['ON plan']['amount_with_tax']);
        $this->assertSame('GST', $rows['AB plan']['tax']['label']);
        $this->assertEquals(2.45, $rows['AB plan']['tax_amount']);
        $this->assertEquals(51.45, $rows['AB plan']['amount_with_tax']);
    }

    public function test_a_company_gets_ontario_by_default_and_only_known_provinces(): void
    {
        $dev = User::factory()->developer()->create();

        $this->actingAs($dev)->postJson('/companies', ['name' => 'Acme', 'slug' => 'acme'])
            ->assertCreated()->assertJsonPath('data.tax_region', 'ON');
        $this->actingAs($dev)->postJson('/companies', ['name' => 'West', 'slug' => 'west', 'tax_region' => 'BC'])
            ->assertCreated()->assertJsonPath('data.tax.label', 'GST');
        $this->actingAs($dev)->postJson('/companies', ['name' => 'Nowhere', 'slug' => 'nowhere', 'tax_region' => 'ZZ'])
            ->assertUnprocessable()->assertJsonValidationErrors('tax_region');

        $regions = collect($this->actingAs($dev)->getJson('/companies')->assertOk()->json('meta.tax_regions'));
        $this->assertSame(['region' => 'ON', 'label' => 'HST', 'rate' => 13], $regions->firstWhere('region', 'ON'));
        $this->assertCount(13, $regions);
    }

    public function test_changing_a_companys_province_updates_tax_on_its_live_subscriptions_only(): void
    {
        $dev = User::factory()->developer()->create();
        $company = $this->company();
        $live = $this->subscription($company, ['status' => 'active', 'stripe_subscription_id' => 'sub_123']);
        $this->subscription($company, ['name' => 'Not started']);

        $this->mock(StripeBilling::class, function (MockInterface $m) use ($live) {
            $m->shouldReceive('enabled')->andReturnTrue();
            $m->shouldReceive('applyTax')->once()
                ->withArgs(fn ($s) => $s->is($live) && $s->company->tax_region === 'NS')
                ->andReturn($this->remoteSubscription($live->id));
        });

        $this->actingAs($dev)->putJson("/companies/{$company->id}", ['tax_region' => 'NS'])
            ->assertOk()->assertJsonPath('data.tax.rate', 14);
        // 同じ州のままの保存では Stripe を触らない。
        $this->actingAs($dev)->putJson("/companies/{$company->id}", ['tax_region' => 'NS', 'name' => 'Renamed'])->assertOk();
    }

    public function test_clients_cannot_change_a_companys_province(): void
    {
        $company = $this->company();
        $client = $this->clientOf($company);

        $this->actingAs($client)->putJson("/companies/{$company->id}", ['tax_region' => 'AB'])->assertForbidden();
        $this->assertSame('ON', $company->fresh()->tax_region);
    }

    // ------------------------------------------------------------------
    // 金額の変更のお知らせ（口座引き落としは前もって知らせる決まり）
    // ------------------------------------------------------------------

    public function test_a_live_price_change_tells_the_clients_the_new_amount_and_from_when(): void
    {
        $dev = User::factory()->developer()->create();
        $company = $this->company();
        $client = $this->clientOf($company);
        $live = $this->subscription($company, [
            'status' => 'active', 'stripe_subscription_id' => 'sub_123', 'stripe_item_id' => 'si_123', 'stripe_product_id' => 'prod_123',
        ]);

        $this->mock(StripeBilling::class, function (MockInterface $m) use ($live) {
            $m->shouldReceive('changePrice')->once()->andReturn($this->remoteSubscription($live->id, amount: 7900));
        });

        $this->actingAs($dev)->putJson("/billing/subscriptions/{$live->id}", ['amount' => 79])->assertOk();

        $note = Notification::where('user_id', $client->id)->where('type', 'subscription_amount_changed')->sole();
        $this->assertEquals(79, $note->data['amount']);
        $this->assertSame('CAD', $note->data['currency']);
        $this->assertSame(1_792_592_000, Carbon::parse($note->data['effective_at'])->getTimestamp());
        $this->assertSame(0, $this->notified($dev, 'subscription_amount_changed'));

        // 名前だけの変更や、まだ始まっていない契約の変更では知らせない。
        $this->actingAs($dev)->putJson("/billing/subscriptions/{$live->id}", ['name' => 'Care plan'])->assertOk();
        $pending = $this->subscription($company, ['name' => 'Pending']);
        $this->actingAs($dev)->putJson("/billing/subscriptions/{$pending->id}", ['amount' => 99])->assertOk();
        $this->assertSame(1, $this->notified($client, 'subscription_amount_changed'));
    }
}
