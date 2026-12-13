<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CompanyResource;
use App\Models\Company;
use App\Models\Subscription;
use App\Models\User;
use App\Services\SalesTax;
use App\Services\StripeBilling;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Stripe\Exception\ApiErrorException;

class CompanyController extends Controller
{
    /**
     * 呼び出した本人が案件を作れる会社。
     *
     * 顧客は /companies（開発者専用）を引けないので、案件作成フォームの選択肢は
     * ここから取る。開発者には全社を返すため、フォームは1本で済む。
     */
    public function mine(Request $request)
    {
        $user = $request->user();

        $companies = $user->role === 'developer'
            ? Company::orderBy('name')->get()
            : $user->companies()->orderBy('name')->get();

        return CompanyResource::collection($companies);
    }

    public function index()
    {
        // 担当者の数は、利用中の人だけ（止めた人は数えない）。
        $companies = Company::withCount(['users' => fn ($q) => $q->whereNull('users.deactivated_at')])
            ->withCount(['invitations as pending_invites_count' => fn ($q) => $q->whereNull('accepted_at')->where('expires_at', '>', now())])
            ->get();

        // 会社の編集画面の「州（税）」の選択肢も一緒に返す。
        return CompanyResource::collection($companies)
            ->additional(['meta' => ['tax_regions' => SalesTax::options()]]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'slug' => 'required|string|unique:companies,slug',
            'website' => 'nullable|url',
            'timezone' => 'nullable|string',
            'tax_region' => ['sometimes', Rule::in(SalesTax::regions())],
        ]);
        $company = Company::create($validated + ['tax_region' => config('tax.default_region', 'ON')]);

        return new CompanyResource($company);
    }

    public function show(Company $company)
    {
        $company->load(['users', 'invitations' => fn ($q) => $q->with('creator')->latest()]);

        return response()->json([
            'id' => $company->id,
            'name' => $company->name,
            'slug' => $company->slug,
            'website' => $company->website,
            'timezone' => $company->timezone,
            'tax_region' => $company->tax_region,
            'tax' => SalesTax::forCompany($company),
            'users' => $company->users->map(fn ($u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'is_primary' => (bool) $u->pivot->is_primary,
                'deactivated' => $u->isDeactivated(),
            ]),
            'invitations' => $company->invitations->map(fn ($i) => [
                'id' => $i->id,
                'email' => $i->email,
                'expires_at' => $i->expires_at,
                'accepted_at' => $i->accepted_at,
                'created_by' => $i->creator?->name,
                'is_expired' => $i->isExpired(),
            ]),
        ]);
    }

    public function update(Request $request, Company $company, StripeBilling $stripe)
    {
        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'slug' => 'sometimes|string|unique:companies,slug,'.$company->id,
            'website' => 'nullable|url',
            'timezone' => 'nullable|string',
            'tax_region' => ['sometimes', Rule::in(SalesTax::regions())],
        ]);
        $company->update($validated);

        if ($company->wasChanged('tax_region')) {
            $this->applyTaxToLiveSubscriptions($company, $stripe);
        }

        return new CompanyResource($company);
    }

    /**
     * 州が変わったら、稼働中のサブスクの税を次回の請求から新しい州の率にする。
     * Stripe が失敗しても会社の変更は保存したままにする（毎日の照合 subscriptions:sync が直す）。
     */
    private function applyTaxToLiveSubscriptions(Company $company, StripeBilling $stripe): void
    {
        if (! $stripe->enabled()) {
            return;
        }

        $company->subscriptions()
            ->whereNotNull('stripe_subscription_id')
            ->whereIn('status', Subscription::LIVE_STATUSES)
            ->get()
            ->each(function (Subscription $subscription) use ($company, $stripe) {
                try {
                    $stripe->applyTax($subscription->setRelation('company', $company));
                } catch (ApiErrorException $e) {
                    report($e);
                }
            });
    }

    public function addUser(Request $request, Company $company)
    {
        $data = $request->validate(['user_id' => 'required|exists:users,id']);
        $company->users()->syncWithoutDetaching([$data['user_id'] => ['is_primary' => false]]);

        return response()->json(['message' => 'User added']);
    }

    public function removeUser(Company $company, User $user)
    {
        $company->users()->detach($user->id);

        return response()->noContent();
    }
}
