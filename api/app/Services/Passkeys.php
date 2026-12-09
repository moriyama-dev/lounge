<?php

namespace App\Services;

use App\Models\Invitation;
use App\Models\Notification;
use App\Models\Passkey;
use App\Models\PasskeyLink;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\SerializerInterface;
use Throwable;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;

/**
 * パスキー（WebAuthn）の登録とログイン。
 *
 * 流れはどちらも2往復:
 *   1. options … サーバーが challenge（使い捨ての乱数）を作り、ブラウザに渡す
 *   2. verify  … ブラウザ（端末の生体認証）が challenge に署名して返し、サーバーが検証する
 *
 * API は Sanctum のトークン認証でセッションを持たないので、1 で作った options は
 * キャッシュに「ceremony ID」で置き、2 で一度だけ取り出す（Cache::pull）。
 * 同じ challenge を2回使わせないため。
 *
 * 検証そのもの（署名・challenge・接続元・ドメイン・生体認証の有無など）は
 * web-auth/webauthn-lib に任せ、ここでは自前で暗号の処理を書かない。
 */
class Passkeys
{
    private const CACHE_PREFIX = 'webauthn:ceremony:';

    // ES256（ほぼ全端末）と RS256（古い Windows Hello）。ライブラリの既定の検証対象と一致させる。
    private const ALGORITHMS = [-7, -257];

    private ?SerializerInterface $serializer = null;

    /** 登録の options。excludeCredentials で、同じ端末への二重登録を端末側で止めてもらう。 */
    public function creationOptions(User $user): array
    {
        $options = $this->buildCreationOptions($this->userHandle($user), $user->email, $user->name, $this->excludesFor($user));

        return $this->startCeremony('create', $options, $user->id);
    }

    /**
     * 招待リンクからの登録の options。まだユーザーが無いので、ユーザー識別子（handle）を
     * ここで作り、名前・メール・招待と一緒に ceremony に覚えておく（受諾時にその値でユーザーを作る）。
     */
    public function creationOptionsForInvitation(Invitation $invitation, string $name, string $email): array
    {
        $handle = random_bytes(32);
        $options = $this->buildCreationOptions($handle, $email, $name, []);

        return $this->startCeremony('invite', $options, null, [
            'invitation_id' => $invitation->id,
            'handle' => self::b64urlEncode($handle),
            'name' => $name,
            'email' => $email,
        ]);
    }

    /**
     * パスキー追加リンクからの登録の options。ログインしていない人が使うので、ceremony に
     * リンクの ID も覚えておき、検証時に同じリンクから来たことを確かめる。
     */
    public function creationOptionsForLink(PasskeyLink $link): array
    {
        $user = $link->user;
        $options = $this->buildCreationOptions($this->userHandle($user), $user->email, $user->name, $this->excludesFor($user));

        return $this->startCeremony('link', $options, $user->id, ['link_id' => $link->id]);
    }

    /**
     * パスキー追加リンクからの登録の検証。保存は呼び出し側が、一度きりの判定と一緒に行う。
     *
     * @throws PasskeyException
     */
    public function verifyLinkRegistration(PasskeyLink $link, string $ceremony, array $credential): CredentialRecord
    {
        $saved = $this->finishCeremony($ceremony, 'link', $link->user_id);

        if (($saved['link_id'] ?? null) !== $link->id) {
            throw new PasskeyException('The request expired. Please try again.');
        }

        return $this->verifyRegistration($saved, $credential);
    }

    /**
     * 登録の検証。成功したらパスキーを保存して返す。
     *
     * @throws PasskeyException
     */
    public function register(User $user, string $ceremony, array $credential, ?string $name): Passkey
    {
        $saved = $this->finishCeremony($ceremony, 'create', $user->id);
        $record = $this->verifyRegistration($saved, $credential);

        return $this->savePasskey($user, $record, $name);
    }

    /**
     * 招待リンクからの登録の検証。ユーザーはまだ作らない（受諾の一度きりの判定と一緒に、
     * 呼び出し側がトランザクションの中で作る）。
     *
     * @return array{record: CredentialRecord, name: string, email: string, handle: string}
     *
     * @throws PasskeyException
     */
    public function verifyInvitationRegistration(Invitation $invitation, string $ceremony, array $credential): array
    {
        $saved = $this->finishCeremony($ceremony, 'invite', null);

        // 別の招待のために作った ceremony は使わせない。
        if (($saved['invitation_id'] ?? null) !== $invitation->id) {
            throw new PasskeyException('The request expired. Please try again.');
        }

        return [
            'record' => $this->verifyRegistration($saved, $credential),
            'name' => $saved['name'],
            'email' => $saved['email'],
            'handle' => $saved['handle'],
        ];
    }

    /** @throws PasskeyException */
    public function savePasskey(User $user, CredentialRecord $record, ?string $name): Passkey
    {
        try {
            return $user->passkeys()->create([
                'credential_id_hash' => Passkey::hashId($record->publicKeyCredentialId),
                'credential_id' => self::b64urlEncode($record->publicKeyCredentialId),
                'name' => $name ?: 'Passkey',
                'data' => $this->serializeRecord($record),
                'backed_up' => (bool) $record->backupStatus,
            ]);
        } catch (QueryException $e) {
            // 一意制約。同じ credential が別の行（別のユーザーを含む）に既にある。
            throw new PasskeyException('This passkey is already registered.', previous: $e);
        }
    }

    /** 登録済みのパスキー。excludeCredentials に渡し、同じ端末への二重登録を端末側で止めてもらう。 */
    private function excludesFor(User $user): array
    {
        return $user->passkeys()->get()->map(fn (Passkey $p) => PublicKeyCredentialDescriptor::create(
            PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
            self::b64urlDecode($p->credential_id),
        ))->all();
    }

    private function buildCreationOptions(string $handle, string $email, string $name, array $excludes): PublicKeyCredentialCreationOptions
    {
        return PublicKeyCredentialCreationOptions::create(
            rp: PublicKeyCredentialRpEntity::create(config('webauthn.rp_name'), $this->rpId()),
            user: PublicKeyCredentialUserEntity::create($email, $handle, $name),
            challenge: random_bytes(32),
            pubKeyCredParams: array_map(fn ($alg) => PublicKeyCredentialParameters::createPk($alg), self::ALGORITHMS),
            // residentKey=required … メール入力なしでログインできる（端末がアカウントを覚える）
            // userVerification=required … 毎回、生体認証か端末のパスコードを求める
            authenticatorSelection: AuthenticatorSelectionCriteria::create(
                null,
                AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED,
                AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_REQUIRED,
            ),
            attestation: PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            excludeCredentials: $excludes,
            timeout: config('webauthn.timeout'),
        );
    }

    /** @throws PasskeyException */
    private function verifyRegistration(array $saved, array $credential): CredentialRecord
    {
        $options = $this->serializer()->deserialize($saved['options'], PublicKeyCredentialCreationOptions::class, 'json');
        $response = $this->loadCredential($credential)->response;

        if (! $response instanceof AuthenticatorAttestationResponse) {
            throw new PasskeyException('Not a registration response.');
        }

        try {
            return AuthenticatorAttestationResponseValidator::create($this->ceremonySteps()->creationCeremony())
                ->check($response, $options, self::rpIdOf($options));
        } catch (Throwable $e) {
            throw $this->rejected('registration', $e);
        }
    }

    /** ログインの options。allowCredentials を空にして、端末に保存されたパスキーから選んでもらう。 */
    public function requestOptions(): array
    {
        $options = PublicKeyCredentialRequestOptions::create(
            challenge: random_bytes(32),
            rpId: $this->rpId(),
            allowCredentials: [],
            userVerification: PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_REQUIRED,
            timeout: config('webauthn.timeout'),
        );

        return $this->startCeremony('get', $options, null);
    }

    /**
     * ログインの検証。成功したら、そのパスキーの持ち主を返す。
     *
     * @throws PasskeyException
     */
    public function authenticate(string $ceremony, array $credential): User
    {
        $options = $this->serializer()->deserialize(
            $this->finishCeremony($ceremony, 'get', null)['options'],
            PublicKeyCredentialRequestOptions::class,
            'json'
        );
        $publicKeyCredential = $this->loadCredential($credential);
        $response = $publicKeyCredential->response;

        if (! $response instanceof AuthenticatorAssertionResponse) {
            throw new PasskeyException('Not a login response.');
        }

        $passkey = Passkey::with('user')
            ->where('credential_id_hash', Passkey::hashId($publicKeyCredential->rawId))
            ->first();

        // 取り消し済み・別環境（VM で作ったものを本番で使う等）のパスキー。
        if (! $passkey || ! $passkey->user) {
            throw new PasskeyException('Unknown passkey.');
        }

        $record = $this->deserializeRecord($passkey->data);

        try {
            $record = AuthenticatorAssertionResponseValidator::create($this->ceremonySteps()->requestCeremony())
                ->check($record, $response, $options, self::rpIdOf($options), $response->userHandle);
        } catch (Throwable $e) {
            throw $this->rejected('login', $e);
        }

        // 端末が返したユーザー識別子が、いまのユーザーのものと一致すること（念のための二重確認）。
        $handle = $passkey->user->webauthn_id;
        if ($handle === null || ! hash_equals(self::b64urlDecode($handle), $record->userHandle)) {
            throw new PasskeyException('User handle mismatch.');
        }

        $passkey->forceFill([
            'data' => $this->serializeRecord($record),
            'backed_up' => (bool) $record->backupStatus,
            'last_used_at' => now(),
        ])->save();

        return $passkey->user;
    }

    /**
     * パスキーが足されたことを、本人（own_passkey_added）と developer 全員（passkey_added）に知らせる。
     * 本人の知らない追加（ログイン状態を盗まれた等）に、本人のほかの端末と developer が気づけるように。
     */
    public function notifyAdded(User $user, Passkey $passkey): void
    {
        $data = [
            'actor_name' => $user->name,
            'email' => $user->email,
            'client_id' => $user->role === 'client' ? $user->id : null,
            'device' => $passkey->name,
        ];

        Notification::create(['user_id' => $user->id, 'type' => 'own_passkey_added', 'data' => $data]);

        foreach (User::where('role', 'developer')->whereKeyNot($user->id)->pluck('id') as $developerId) {
            Notification::create(['user_id' => $developerId, 'type' => 'passkey_added', 'data' => $data]);
        }
    }

    /** User-Agent から「iPhone（Safari）」のような既定の名前を作る。本人があとで変えられる。 */
    public static function guessDeviceName(?string $userAgent): string
    {
        $ua = (string) $userAgent;

        $device = match (true) {
            str_contains($ua, 'iPhone') => 'iPhone',
            str_contains($ua, 'iPad') => 'iPad',
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'CrOS') => 'Chromebook',
            str_contains($ua, 'Macintosh') => 'Mac',
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Linux') => 'Linux',
            default => 'Passkey',
        };

        $browser = match (true) {
            str_contains($ua, 'Edg/') => 'Edge',
            str_contains($ua, 'Firefox/') || str_contains($ua, 'FxiOS') => 'Firefox',
            str_contains($ua, 'Chrome/') || str_contains($ua, 'CriOS') => 'Chrome',
            str_contains($ua, 'Safari/') => 'Safari',
            default => null,
        };

        return $browser ? "{$device} ({$browser})" : $device;
    }

    /**
     * パスキーを結び付けるドメイン。
     *
     * 開いているアドレス（Origin ヘッダー）が設定の origins にあれば、そのホスト名を使う。
     * VM は Funnel のドメインと localhost の両方から開けるので、それぞれで使えるようにするため
     * （パスキーはドメインごとに別物なので、一方で作ったものはもう一方では使えない）。
     * 本番・デモは origins が1つだけなので、常に設定のドメインになる。
     * 一覧に無いアドレスからは設定の rp_id で作り、ブラウザ側が不一致として断る。
     */
    public function rpId(): string
    {
        $origin = rtrim((string) request()->headers->get('Origin'), '/');

        if ($origin !== '' && in_array($origin, config('webauthn.origins'), true)) {
            return (string) parse_url($origin, PHP_URL_HOST);
        }

        return (string) config('webauthn.rp_id');
    }

    /** 検証では、options を作ったときのドメインを使う（途中で変わらないように）。 */
    private static function rpIdOf(PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions $options): string
    {
        return $options instanceof PublicKeyCredentialCreationOptions
            ? (string) $options->rp->id
            : (string) $options->rpId;
    }

    // ---------------------------------------------------------------------

    private function startCeremony(string $kind, PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions $options, ?int $userId, array $extra = []): array
    {
        $json = $this->serializer()->serialize($options, 'json', [
            AbstractObjectNormalizer::SKIP_NULL_VALUES => true,
        ]);

        $id = Str::random(43);
        Cache::put(self::CACHE_PREFIX.$id, [
            'kind' => $kind,
            'user_id' => $userId,
            'options' => $json,
        ] + $extra, config('webauthn.ceremony_ttl'));

        return ['ceremony' => $id, 'publicKey' => json_decode($json, true)];
    }

    /**
     * options を一度だけ取り出す。種類（登録/ログイン）と、登録なら本人であることも確かめる
     * （別のユーザー宛ての ceremony を使って、他人のアカウントにパスキーを足させない）。
     */
    private function finishCeremony(string $id, string $kind, ?int $userId): array
    {
        $saved = Cache::pull(self::CACHE_PREFIX.$id);

        if (! is_array($saved) || $saved['kind'] !== $kind || $saved['user_id'] !== $userId) {
            throw new PasskeyException('The request expired. Please try again.');
        }

        return $saved;
    }

    private function loadCredential(array $credential): PublicKeyCredential
    {
        try {
            $loaded = $this->serializer()->deserialize(json_encode($credential), PublicKeyCredential::class, 'json');
        } catch (Throwable $e) {
            throw new PasskeyException('Malformed credential.', previous: $e);
        }

        if (! $loaded instanceof PublicKeyCredential) {
            throw new PasskeyException('Malformed credential.');
        }

        return $loaded;
    }

    private function ceremonySteps(): CeremonyStepManagerFactory
    {
        $factory = new CeremonyStepManagerFactory;
        // localhost だけは http でも試せる（ブラウザ側も localhost を安全な接続元として扱う）。
        $factory->setAllowedOrigins(config('webauthn.origins'), false);
        $factory->setSecuredRelyingPartyId(['localhost']);

        return $factory;
    }

    /** 端末に保存される「ユーザー識別子」。最初の登録時にランダムに作る（メールや連番は渡さない）。 */
    private function userHandle(User $user): string
    {
        if ($user->webauthn_id === null) {
            $user->forceFill(['webauthn_id' => self::b64urlEncode(random_bytes(32))])->save();
        }

        return self::b64urlDecode($user->webauthn_id);
    }

    private function rejected(string $what, Throwable $e): PasskeyException
    {
        // 理由は利用者には見せない（攻撃者の手がかりになる）。原因調査用にログにだけ残す。
        Log::info("Passkey {$what} rejected: ".$e->getMessage());

        return new PasskeyException('The passkey could not be verified.', previous: $e);
    }

    private function serializeRecord(CredentialRecord $record): string
    {
        return $this->serializer()->serialize($record, 'json');
    }

    private function deserializeRecord(string $json): CredentialRecord
    {
        return $this->serializer()->deserialize($json, CredentialRecord::class, 'json');
    }

    private function serializer(): SerializerInterface
    {
        return $this->serializer ??= (new WebauthnSerializerFactory(
            new AttestationStatementSupportManager([new NoneAttestationStatementSupport])
        ))->create();
    }

    public static function b64urlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function b64urlDecode(string $text): string
    {
        return (string) base64_decode(strtr($text, '-_', '+/'), true);
    }
}
