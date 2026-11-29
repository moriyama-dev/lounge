<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Invitation;
use App\Models\Notification;
use App\Models\User;
use App\Services\PasskeyException;
use App\Services\Passkeys;
use App\Services\ShadowUsers;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 招待リンク。受け取った人はパスキー（顔・指紋など）を作って参加する。パスワードは使わない。
 * 仕様は /home/yoshi/CLAUDE.md の「ログイン（パスキー＋生体認証）の仕様」。
 *
 * パスワードが無いので、招待リンクがそのまま「アカウントを作る鍵」になる。そのため:
 *   - トークンはハッシュで保存し、平文は発行したときの応答で1回だけ返す（一覧には出さない）
 *   - 期限は 72 時間（Invitation::TTL_HOURS）
 *   - 受諾は一度だけ。同時に2回押されても1人しか作られない（条件付き UPDATE で判定）
 *   - 宛先メールを指定した招待は、そのメールでしか登録できない
 *   - 登録されたら developer に通知する（ベル＋スマホ。設定でオフにできない）
 */
class InvitationController extends Controller
{
    // Developer: list ALL pending invitations across all companies
    public function globalIndex(Request $request)
    {
        if ($request->user()->role !== 'developer') {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $invitations = Invitation::with('company')
            ->whereNull('accepted_at')
            ->latest()
            ->get()
            ->map(fn ($i) => [
                'id' => $i->id,
                'email' => $i->email,
                'company' => $i->company->only(['id', 'name']),
                'expires_at' => $i->expires_at,
                'is_expired' => $i->isExpired(),
                'created_at' => $i->created_at,
            ]);

        return response()->json($invitations);
    }

    // Developer: cancel a pending invitation
    public function destroy(Request $request, Invitation $invitation)
    {
        if ($request->user()->role !== 'developer') {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        $invitation->delete();

        return response()->noContent();
    }

    // Developer: generate an invite link for a company. The token is returned only here.
    public function store(Request $request, Company $company)
    {
        if ($request->user()->role !== 'developer') {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $data = $request->validate(['email' => 'nullable|email']);

        [$invitation, $token] = Invitation::issue($company->id, $request->user()->id, $data['email'] ?? null);

        return response()->json([
            'id' => $invitation->id,
            'token' => $token,
            'expires_at' => $invitation->expires_at,
        ], 201);
    }

    // Anyone: view invite info by token (no auth required)
    public function show(string $token)
    {
        $invitation = Invitation::findByToken($token);

        if ($response = $this->unusable($invitation)) {
            return $response;
        }

        return response()->json([
            'company' => $invitation->company->only(['id', 'name']),
            'email' => $invitation->email,
            'expires_at' => $invitation->expires_at,
        ]);
    }

    /**
     * Anyone: 1往復目。名前とメールを確かめてから、パスキー作成の options を返す。
     * ここで入力の誤り（使用済みのメールなど）を先に返し、端末の認証画面を無駄に出さない。
     */
    public function passkeyOptions(Request $request, string $token, Passkeys $passkeys)
    {
        $invitation = Invitation::findByToken($token);

        if ($response = $this->unusable($invitation)) {
            return $response;
        }

        $data = $request->validate($this->registrationRules($invitation));

        return response()->json($passkeys->creationOptionsForInvitation(
            $invitation,
            trim($data['name']),
            Str::lower(trim($data['email'])),
        ));
    }

    /**
     * Anyone: 2往復目。パスキーを検証し、ユーザーを作って会社に加え、招待を使用済みにする。
     */
    public function accept(Request $request, string $token, Passkeys $passkeys)
    {
        $invitation = Invitation::findByToken($token);

        if ($response = $this->unusable($invitation)) {
            return $response;
        }

        $data = $request->validate([
            'ceremony' => ['required', 'string', 'max:64'],
            'credential' => ['required', 'array'],
        ]);

        try {
            $verified = $passkeys->verifyInvitationRegistration($invitation, $data['ceremony'], $data['credential']);
        } catch (PasskeyException) {
            return response()->json(['message' => 'The passkey could not be verified. Please try again.'], 422);
        }

        try {
            $user = DB::transaction(function () use ($invitation, $verified, $passkeys, $request) {
                // 一度きりの判定。同時に2つの受諾が来ても、この UPDATE が 1 行を変えるのは片方だけ。
                $claimed = Invitation::whereKey($invitation->id)
                    ->whereNull('accepted_at')
                    ->where('expires_at', '>', now())
                    ->update(['accepted_at' => now()]);

                if ($claimed !== 1) {
                    return null;
                }

                $user = User::create([
                    'name' => $verified['name'],
                    'email' => $verified['email'],
                    // パスワードでは入れない（誰も知らない乱数）。ログインはパスキーだけ。
                    'password' => Str::random(64),
                    'role' => 'client',
                ]);
                $user->forceFill(['webauthn_id' => $verified['handle']])->save();

                $invitation->company->users()->attach($user->id, ['is_primary' => false]);
                $passkeys->savePasskey($user, $verified['record'], Passkeys::guessDeviceName($request->userAgent()));

                return $user;
            });
        } catch (QueryException|PasskeyException) {
            // options の後に同じメールで別の登録が済んでいた、など。招待は使われずに残る。
            return response()->json(['message' => 'This email address is already registered.'], 422);
        }

        if (! $user) {
            return response()->json(['message' => 'This invitation has already been used.'], 409);
        }

        $this->notifyDevelopers($invitation, $user);

        return response()->json([
            'token' => $user->createToken('passkey')->plainTextToken,
            // 登録した本人なので、メールも含めて返す（UserResource はログイン前の要求ではメールを伏せる）。
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'avatar_path' => $user->avatar_path,
                'has_passkey' => true,
            ],
        ], 201);
    }

    // Developer: list invitations for a specific company
    public function index(Request $request, Company $company)
    {
        if ($request->user()->role !== 'developer') {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $invitations = $company->invitations()->latest()->get()->map(fn ($i) => [
            'id' => $i->id,
            'email' => $i->email,
            'expires_at' => $i->expires_at,
            'accepted_at' => $i->accepted_at,
        ]);

        return response()->json($invitations);
    }

    // ---------------------------------------------------------------------

    /** 存在しない・期限切れ・使用済みの招待への応答。使えるなら null。 */
    private function unusable(?Invitation $invitation)
    {
        if (! $invitation) {
            return response()->json(['message' => 'Not found.'], 404);
        }
        if ($invitation->isAccepted()) {
            return response()->json(['message' => 'This invitation has already been used.'], 409);
        }
        if ($invitation->isExpired()) {
            return response()->json(['message' => 'This invitation has expired.'], 410);
        }

        return null;
    }

    private function registrationRules(Invitation $invitation): array
    {
        $email = ['required', 'email', 'max:255', 'unique:users,email', app(ShadowUsers::class)->reservedEmailRule()];

        // 宛先を指定した招待は、そのメールでしか登録できない（転送されたリンクで別人が登録しないように）。
        if ($invitation->email) {
            $email[] = function (string $attribute, mixed $value, \Closure $fail) use ($invitation) {
                if (Str::lower(trim((string) $value)) !== Str::lower(trim($invitation->email))) {
                    $fail('This invitation is for a different email address.');
                }
            };
        }

        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => $email,
        ];
    }

    private function notifyDevelopers(Invitation $invitation, User $user): void
    {
        foreach (User::where('role', 'developer')->pluck('id') as $developerId) {
            Notification::create([
                'user_id' => $developerId,
                'type' => 'invitation_accepted',
                'data' => [
                    'company_id' => $invitation->company_id,
                    'company_name' => $invitation->company->name,
                    'actor_name' => $user->name,
                    'email' => $user->email,
                    'client_id' => $user->id,
                ],
            ]);
        }
    }
}
