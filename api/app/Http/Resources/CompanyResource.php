<?php

namespace App\Http\Resources;

use App\Services\SalesTax;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CompanyResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'website' => $this->website,
            'timezone' => $this->timezone,
            // GST/HST の州と率（サブスクの「税込いくら」の表示に使う）。
            'tax_region' => $this->tax_region,
            'tax' => SalesTax::forCompany($this->resource),
            // 会社一覧（/companies）が withCount で数えたときだけ返す。
            'users_count' => $this->whenCounted('users'),
            'pending_invites_count' => $this->whenCounted('pending_invites'),
        ];
    }
}
