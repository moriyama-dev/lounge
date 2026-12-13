<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Invoice;
use App\Models\Notification;
use App\Models\Project;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * 一括の請求書（案件ごとに developer が発行するもの）。
 *
 * - 通貨は CAD、税は会社の州の GST/HST（2026-12-09 決定）。金額はサーバーが明細から計算する。
 * - 下書き → 送付（顧客に見える・お知らせ）→ 入金済み（領収書・お知らせ）。どちらも1回だけ。
 * - 発行者欄の名前・連絡先は .env から（公開リポジトリの辞書に書かない）。
 */
class InvoiceTest extends TestCase
{
    use RefreshDatabase;

    private User $dev;

    private Project $project;

    private User $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dev = User::factory()->developer()->create();
        $this->project = Project::factory()->create();
        $this->client = User::factory()->client()->create();
        $this->client->companies()->attach($this->project->company_id);
    }

    private function base(): string
    {
        return "/projects/{$this->project->id}/invoices";
    }

    private function createDraft(array $items = [['description' => 'Build', 'quantity' => 1, 'unit_price' => 1000]]): Invoice
    {
        $id = $this->actingAs($this->dev)->postJson($this->base(), [
            'issued_at' => '2026-12-10',
            'due_at' => '2026-12-24',
            'items' => $items,
        ])->assertCreated()->json('data.id');

        return Invoice::findOrFail($id);
    }

    private function notificationsOf(string $type): int
    {
        return Notification::where('user_id', $this->client->id)->where('type', $type)->count();
    }

    // ------------------------------------------------------------ 金額

    public function test_amounts_are_computed_on_the_server_in_cad_with_the_companys_hst(): void
    {
        $res = $this->actingAs($this->dev)->postJson($this->base(), [
            'issued_at' => '2026-12-10',
            'due_at' => '2026-12-24',
            // 画面から合計を送ってきても使わない（明細と食い違う請求書を作れないように）。
            'subtotal' => 1, 'tax_rate' => 10, 'tax_amount' => 1, 'total' => 2,
            'items' => [
                ['description' => 'Design & build', 'quantity' => 1, 'unit_price' => 1000],
                ['description' => 'Content edits', 'quantity' => 3, 'unit_price' => 19.99],
            ],
        ])->assertCreated();

        // 1000.00 + 59.97 = 1059.97、HST 13% = 137.7961 → 137.80、合計 1197.77
        $res->assertJsonPath('data.currency', 'cad')
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.tax_label', 'HST');
        $invoice = Invoice::findOrFail($res->json('data.id'));
        $this->assertSame('1059.97', (string) $invoice->subtotal);
        $this->assertEquals(13, (float) $invoice->tax_rate);
        $this->assertSame('137.80', (string) $invoice->tax_amount);
        $this->assertSame('1197.77', (string) $invoice->total);
        $this->assertSame(['1000.00', '59.97'], $invoice->items()->orderBy('id')->pluck('amount')->map(fn ($a) => (string) $a)->all());
    }

    public function test_the_tax_follows_the_companys_province(): void
    {
        $this->project->company->update(['tax_region' => 'AB']);

        $invoice = $this->createDraft([['description' => 'Hosting', 'quantity' => 1, 'unit_price' => 149]]);

        $this->assertSame('GST', $invoice->tax_label);
        $this->assertSame('7.45', (string) $invoice->tax_amount);
        $this->assertSame('156.45', (string) $invoice->total);
    }

    public function test_line_items_must_be_whole_cents_and_at_least_one(): void
    {
        $this->actingAs($this->dev)->postJson($this->base(), [
            'items' => [['description' => 'Odd', 'quantity' => 1, 'unit_price' => 10.005]],
        ])->assertStatus(422)->assertJsonValidationErrors('items.0.unit_price');

        $this->actingAs($this->dev)->postJson($this->base(), ['items' => []])
            ->assertStatus(422)->assertJsonValidationErrors('items');

        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_a_draft_update_cannot_change_the_amounts(): void
    {
        $invoice = $this->createDraft();

        $this->actingAs($this->dev)->putJson("{$this->base()}/{$invoice->id}", [
            'notes' => 'Net 14',
            'subtotal' => 1, 'tax_amount' => 0, 'total' => 1,
        ])->assertOk();

        $invoice->refresh();
        $this->assertSame('Net 14', $invoice->notes);
        $this->assertSame('1130.00', (string) $invoice->total);
    }

    // ------------------------------------------------------------ 送付

    public function test_sending_shows_the_invoice_to_the_client_and_notifies_once(): void
    {
        $invoice = $this->createDraft();
        $this->actingAs($this->client)->getJson("/billing/invoices/{$invoice->id}")->assertForbidden();

        $this->actingAs($this->dev)->patchJson("{$this->base()}/{$invoice->id}/send")
            ->assertOk()->assertJsonPath('data.status', 'sent');
        $this->actingAs($this->client)->getJson("/billing/invoices/{$invoice->id}")->assertOk();
        $this->assertSame(1, $this->notificationsOf('invoice_sent'));

        // 二度押し: 何も変えず、お知らせも増やさない。
        $this->actingAs($this->dev)->patchJson("{$this->base()}/{$invoice->id}/send")->assertStatus(422);
        $this->assertSame(1, $this->notificationsOf('invoice_sent'));
    }

    // ------------------------------------------------------------ 入金済み

    public function test_a_draft_cannot_be_marked_paid(): void
    {
        $invoice = $this->createDraft();

        $this->actingAs($this->dev)->patchJson("{$this->base()}/{$invoice->id}/paid")->assertStatus(422);

        $this->assertSame('draft', $invoice->fresh()->status);
        $this->assertSame(0, $this->notificationsOf('invoice_paid'));
    }

    public function test_marking_paid_records_the_payment_date_and_notifies_the_client_once(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 15:00:00', 'UTC'));
        $invoice = $this->createDraft();
        $this->actingAs($this->dev)->patchJson("{$this->base()}/{$invoice->id}/send")->assertOk();

        $this->actingAs($this->dev)->patchJson("{$this->base()}/{$invoice->id}/paid", ['paid_on' => '2026-12-08'])
            ->assertOk()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.receipt_number', $invoice->receiptNumber());

        // トロントの 12/8 正午（EST）＝ UTC 17:00。どの画面でも 12/8 に見える。
        $this->assertSame('2026-12-08 17:00:00', $invoice->fresh()->paid_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(1, $this->notificationsOf('invoice_paid'));

        // 2回目は何もしない（最初の日付を残し、お知らせも増やさない）。
        $this->actingAs($this->dev)->patchJson("{$this->base()}/{$invoice->id}/paid", ['paid_on' => '2026-12-10'])->assertOk();
        $this->assertSame('2026-12-08 17:00:00', $invoice->fresh()->paid_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(1, $this->notificationsOf('invoice_paid'));

        // 顧客は領収書を開ける。
        $this->actingAs($this->client)->getJson("/billing/invoices/{$invoice->id}")
            ->assertOk()->assertJsonPath('data.receipt_number', $invoice->receiptNumber());
    }

    public function test_the_payment_date_cannot_be_in_the_future(): void
    {
        // トロントではまだ 12/9 の夜（UTC では 12/10）。12/10 は未来の日付。
        Carbon::setTestNow(Carbon::parse('2026-12-10 03:00:00', 'UTC'));
        $invoice = $this->createDraft();
        $this->actingAs($this->dev)->patchJson("{$this->base()}/{$invoice->id}/send")->assertOk();

        $this->actingAs($this->dev)->patchJson("{$this->base()}/{$invoice->id}/paid", ['paid_on' => '2026-12-10'])
            ->assertStatus(422)->assertJsonValidationErrors('paid_on');
        $this->actingAs($this->dev)->patchJson("{$this->base()}/{$invoice->id}/paid", ['paid_on' => '2026-12-09'])
            ->assertOk();
    }

    public function test_marking_paid_without_a_date_uses_now(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 15:00:00', 'UTC'));
        $invoice = $this->createDraft();
        $this->actingAs($this->dev)->patchJson("{$this->base()}/{$invoice->id}/send")->assertOk();

        $this->actingAs($this->dev)->patchJson("{$this->base()}/{$invoice->id}/paid")->assertOk();

        $this->assertTrue(now()->equalTo($invoice->fresh()->paid_at));
    }

    // ------------------------------------------------------------ 権限・回数

    public function test_clients_cannot_create_send_or_mark_paid(): void
    {
        $invoice = $this->createDraft();

        $this->actingAs($this->client)->postJson($this->base(), [
            'items' => [['description' => 'x', 'quantity' => 1, 'unit_price' => 1]],
        ])->assertForbidden();
        $this->actingAs($this->client)->patchJson("{$this->base()}/{$invoice->id}/send")->assertForbidden();
        $this->actingAs($this->client)->patchJson("{$this->base()}/{$invoice->id}/paid")->assertForbidden();

        $this->assertSame('draft', $invoice->fresh()->status);
        $this->assertDatabaseCount('invoices', 1);
    }

    public function test_invoice_writes_are_rate_limited(): void
    {
        $invoice = $this->createDraft(); // 1回目

        for ($i = 0; $i < 19; $i++) {
            $this->actingAs($this->dev)->putJson("{$this->base()}/{$invoice->id}", ['notes' => "n{$i}"])->assertOk();
        }

        $this->actingAs($this->dev)->putJson("{$this->base()}/{$invoice->id}", ['notes' => 'over'])->assertStatus(429);
    }

    // ------------------------------------------------------------ 発行者欄

    public function test_the_issuer_comes_from_the_env_and_only_with_a_visible_invoice(): void
    {
        config([
            'invoice.issuer.name' => 'Example Web Studio',
            'invoice.issuer.contact' => 'Pat Example',
            'invoice.issuer.contact_ja' => '例 太郎',
            'invoice.issuer.email' => 'billing@example.test',
            'tax.registration_number' => '123456789 RT 0001',
        ]);
        $invoice = $this->createDraft();
        $this->actingAs($this->dev)->patchJson("{$this->base()}/{$invoice->id}/send")->assertOk();

        $this->actingAs($this->client)->getJson("/billing/invoices/{$invoice->id}")
            ->assertOk()
            ->assertJsonPath('meta.issuer.name', 'Example Web Studio')
            ->assertJsonPath('meta.issuer.contact', 'Pat Example')
            ->assertJsonPath('meta.issuer.contact_ja', '例 太郎')
            ->assertJsonPath('meta.issuer.email', 'billing@example.test')
            ->assertJsonPath('meta.issuer.tax_number', '123456789RT0001');

        // ほかの会社の顧客には請求書ごと返さない（発行者欄も出ない）。
        $outsider = User::factory()->client()->create();
        $outsider->companies()->attach(Company::factory()->create()->id);
        $this->actingAs($outsider)->getJson("/billing/invoices/{$invoice->id}")
            ->assertForbidden()->assertJsonMissingPath('meta');
    }

    // ------------------------------------------------------------ お支払い方法

    public function test_the_payment_details_come_from_the_env_and_only_with_a_visible_invoice(): void
    {
        config([
            'invoice.payment.etransfer' => 'pay@example.test',
            'invoice.payment.bank' => "Example Bank\nAccount 0000000",
        ]);
        $invoice = $this->createDraft();
        $this->actingAs($this->dev)->patchJson("{$this->base()}/{$invoice->id}/send")->assertOk();

        $this->actingAs($this->client)->getJson("/billing/invoices/{$invoice->id}")
            ->assertOk()
            ->assertJsonPath('meta.payment.etransfer', 'pay@example.test')
            ->assertJsonPath('meta.payment.bank', "Example Bank\nAccount 0000000");

        // ほかの会社の顧客には返さない。
        $outsider = User::factory()->client()->create();
        $outsider->companies()->attach(Company::factory()->create()->id);
        $this->actingAs($outsider)->getJson("/billing/invoices/{$invoice->id}")
            ->assertForbidden()->assertJsonMissingPath('meta');
    }

    public function test_the_payment_details_are_null_when_not_configured(): void
    {
        config(['invoice.payment.etransfer' => null, 'invoice.payment.bank' => '']);
        $invoice = $this->createDraft();
        $this->actingAs($this->dev)->patchJson("{$this->base()}/{$invoice->id}/send")->assertOk();

        $this->actingAs($this->client)->getJson("/billing/invoices/{$invoice->id}")
            ->assertOk()
            ->assertJsonPath('meta.payment.etransfer', null)
            ->assertJsonPath('meta.payment.bank', null);
    }

    // ------------------------------------------------------------ デモ

    public function test_the_demo_invoice_is_in_cad_with_consistent_hst(): void
    {
        config(['app.demo_mode' => true]);
        $this->seed(DemoSeeder::class);

        $invoice = Invoice::where('invoice_number', 'INV-DEMO-001')->firstOrFail();
        $this->assertSame('cad', $invoice->currency);
        $this->assertSame('HST', $invoice->tax_label);

        $subtotal = (int) round($invoice->items->sum(fn ($i) => $i->quantity * $i->unit_price) * 100);
        $this->assertSame($subtotal, (int) round($invoice->subtotal * 100));
        $this->assertSame((int) round($subtotal * 0.13), (int) round($invoice->tax_amount * 100));
        $this->assertSame($subtotal + (int) round($subtotal * 0.13), (int) round($invoice->total * 100));
    }
}
