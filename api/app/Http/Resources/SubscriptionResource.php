<?php

namespace App\Http\Resources;

use App\Services\SalesTax;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SubscriptionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // 金額は税抜き。GST/HST は会社の州の率で Stripe が請求のたびに足す。
        $tax = $this->relationLoaded('company') ? SalesTax::forCompany($this->company) : null;
        $taxCents = SalesTax::amountCents($this->amount_cents, $tax);

        return [
            'id' => $this->id,
            'company_id' => $this->company_id,
            'company' => new CompanyResource($this->whenLoaded('company')),
            'name' => $this->name,
            'description' => $this->description,
            // 画面は金額をドルで扱う。セントのまま返すと、フロントの全箇所で割り忘れが起きる。
            'amount' => round($this->amount_cents / 100, 2),
            'tax' => $tax,
            'tax_amount' => round($taxCents / 100, 2),
            'amount_with_tax' => round(($this->amount_cents + $taxCents) / 100, 2),
            'currency' => strtoupper($this->currency),
            'interval' => $this->interval,
            'status' => $this->status,
            'awaits_checkout' => $this->awaitsCheckout(),
            // 銀行口座を登録し、少額入金での確認を待っている（確認が済むと始まる）。
            'awaits_bank_verification' => $this->awaitsBankVerification(),
            // 最新の請求の引き落としが手続き中（口座引き落としは確定まで数営業日かかる）。
            // この間は Stripe の status が incomplete でも「支払いの失敗」ではない。
            'payment_processing' => $this->paymentProcessing(),
            'is_live' => $this->isLive(),
            'started_at' => $this->started_at,
            'current_period_end' => $this->current_period_end,
            'cancel_at_period_end' => $this->cancel_at_period_end,
            'canceled_at' => $this->canceled_at,
            'created_at' => $this->created_at,
            'payments' => SubscriptionPaymentResource::collection($this->whenLoaded('payments')),
        ];
    }

    private function paymentProcessing(): bool
    {
        if (! $this->relationLoaded('payments')) {
            return false;
        }

        $latest = $this->payments->sortByDesc(fn ($p) => [$p->period_start?->getTimestamp() ?? 0, $p->id])->first();

        return $latest !== null
            && $latest->status === 'open'
            && $latest->failed_at === null
            && $latest->amount_due > 0;
    }
}
