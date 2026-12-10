<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\InvoiceResource;
use App\Models\Invoice;
use App\Models\Notification;
use App\Models\Project;
use App\Services\SalesTax;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class InvoiceController extends Controller
{
    /** 入金日を決めるときの「今日」。developer も顧客もトロントにいる。 */
    private const LOCAL_TIMEZONE = 'America/Toronto';

    /** invoices の金額の列（decimal(10,2)）に入る上限（セント）。 */
    private const MAX_TOTAL_CENTS = 9_999_999_999;

    // client には下書き（送る前の金額・社内メモ）を見せない。「料金」ページの BillingController::visible と同じ線引き。
    public function index(Request $request, Project $project)
    {
        $invoices = $project->invoices()
            ->when($request->user()->role !== 'developer', fn ($q) => $q->where('status', '!=', 'draft'))
            ->with('items')
            ->get();

        return InvoiceResource::collection($invoices);
    }

    /**
     * 下書きを作る。
     *
     * 金額（小計・税・合計）は画面から受け取らず、明細と会社の州（GST/HST）からここで計算する。
     * 以前は画面が計算した値をそのまま保存していて、明細と合計が食い違う請求書を作れた。
     * 通貨は CAD（config/invoice.php）。計算はセント単位の整数で行う。
     */
    public function store(Request $request, Project $project)
    {
        if ($request->user()->role !== 'developer') {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $validated = $request->validate([
            'issued_at' => ['nullable', 'date'],
            'due_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.description' => ['required', 'string', 'max:500'],
            'items.*.quantity' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:999999'],
            'items.*.unit_price' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999'],
        ]);

        $lines = array_map(fn (array $item) => [
            'description' => $item['description'],
            'quantity' => $item['quantity'],
            'unit_price' => $item['unit_price'],
            'cents' => (int) round($item['quantity'] * $item['unit_price'] * 100),
        ], $validated['items']);

        $tax = SalesTax::forCompany($project->company);
        $subtotal = array_sum(array_column($lines, 'cents'));
        $taxCents = SalesTax::amountCents($subtotal, $tax);

        if ($subtotal + $taxCents > self::MAX_TOTAL_CENTS) {
            return response()->json(['message' => 'The invoice total is too large.', 'errors' => ['items' => ['too_large']]], 422);
        }

        $invoice = DB::transaction(function () use ($project, $validated, $lines, $tax, $subtotal, $taxCents) {
            // Auto-generate invoice number INV-YYYY-NNN
            $year = now()->year;
            $count = Invoice::whereYear('created_at', $year)->count() + 1;

            $invoice = $project->invoices()->create([
                'company_id' => $project->company_id,
                'invoice_number' => 'INV-'.$year.'-'.str_pad($count, 3, '0', STR_PAD_LEFT),
                'status' => 'draft',
                'currency' => config('invoice.currency', 'cad'),
                'issued_at' => $validated['issued_at'] ?? null,
                'due_at' => $validated['due_at'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'subtotal' => self::dollars($subtotal),
                'tax_rate' => $tax['rate'] ?? 0,
                'tax_label' => $tax['label'] ?? null,
                'tax_amount' => self::dollars($taxCents),
                'total' => self::dollars($subtotal + $taxCents),
            ]);

            foreach ($lines as $line) {
                $invoice->items()->create([
                    'description' => $line['description'],
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                    'amount' => self::dollars($line['cents']),
                ]);
            }

            return $invoice;
        });

        return new InvoiceResource($invoice->load('items'));
    }

    public function show(Request $request, Project $project, Invoice $invoice)
    {
        abort_if($invoice->status === 'draft' && $request->user()->role !== 'developer', 404);

        return new InvoiceResource($invoice->load('items'));
    }

    /**
     * 下書きの日付と備考を直す。
     * 金額は明細と会社の州から決まるもの（store）なので、ここでは書き換えさせない。
     */
    public function update(Request $request, Project $project, Invoice $invoice)
    {
        if ($invoice->status !== 'draft') {
            return response()->json(['message' => 'Only draft invoices can be updated'], 422);
        }

        $validated = $request->validate([
            'issued_at' => ['nullable', 'date'],
            'due_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $invoice->update($validated);

        return new InvoiceResource($invoice->load('items'));
    }

    /**
     * 顧客に送る（下書き → 送付済み）。ここで初めて顧客の画面に出る。
     * 状態を条件にして1行だけ書き換えるので、二度押しや同時の操作でもお知らせは1回しか飛ばない。
     */
    public function send(Project $project, Invoice $invoice)
    {
        $sent = Invoice::whereKey($invoice->getKey())->where('status', 'draft')->update(['status' => 'sent']);

        if (! $sent) {
            return response()->json(['message' => 'Only draft invoices can be sent'], 422);
        }

        $this->notifyClients($project, $invoice, 'invoice_sent');

        return new InvoiceResource($invoice->fresh()->load('items'));
    }

    /**
     * 入金を記録する（送付済み → 入金済み）。領収書が出るようになり、顧客に知らせる。
     *
     * paid_on は入金のあった日（領収書の日付）。省略したら今。トロントの正午として持つ
     * （UTC の 0 時だと、トロントの画面では前の日に見えるため）。
     * 二重に記録しても最初の日付を残し、お知らせも1回だけ（2回目は何もしない）。
     */
    public function markPaid(Request $request, Project $project, Invoice $invoice)
    {
        $today = now(self::LOCAL_TIMEZONE)->toDateString();
        $validated = $request->validate([
            'paid_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$today],
        ]);

        if ($invoice->status === 'draft') {
            return response()->json(['message' => 'Send the invoice before recording a payment'], 422);
        }

        $paidAt = isset($validated['paid_on'])
            ? Carbon::parse($validated['paid_on'].' 12:00:00', self::LOCAL_TIMEZONE)->setTimezone(config('app.timezone'))
            : now();

        $paid = Invoice::whereKey($invoice->getKey())
            ->whereIn('status', ['sent', 'overdue'])
            ->update(['status' => 'paid', 'paid_at' => $invoice->paid_at ?? $paidAt]);

        if ($paid) {
            $this->notifyClients($project, $invoice, 'invoice_paid');
        }

        return new InvoiceResource($invoice->fresh()->load('items'));
    }

    /** 案件の会社の顧客全員へのお知らせ（スマホ通知も Notification から自動で飛ぶ）。 */
    private function notifyClients(Project $project, Invoice $invoice, string $type): void
    {
        foreach ($project->company->users as $user) {
            Notification::create([
                'user_id' => $user->id,
                'type' => $type,
                'data' => ['invoice_id' => $invoice->id, 'invoice_number' => $invoice->invoice_number, 'project_id' => $project->id],
            ]);
        }
    }

    /** セントを decimal の列に入れる文字列にする（浮動小数の誤差を持ち込まない）。 */
    private static function dollars(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
