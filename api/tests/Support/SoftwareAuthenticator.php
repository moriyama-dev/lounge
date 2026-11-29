<?php

namespace Tests\Support;

use App\Services\Passkeys;

/**
 * テスト用の「端末」。iPhone の Face ID や Windows Hello の代わりに、
 * 本物の P-256 鍵で WebAuthn の応答（登録・ログイン）を作る。
 *
 * サーバー側の検証はライブラリが本物の暗号処理で行うので、ここで作った応答が
 * 通るなら、実機の応答も同じ経路で検証される。逆に、署名・challenge・接続元を
 * わざと壊した応答で、拒否されることも確かめられる。
 */
class SoftwareAuthenticator
{
    /** @var array<string, array{key: \OpenSSLAsymmetricKey, userHandle: string, counter: int}> */
    private array $credentials = [];

    public function __construct(
        public string $origin = 'https://lounge.test',
        public string $rpId = 'lounge.test',
    ) {}

    /** navigator.credentials.create() の代わり。返り値はブラウザが JSON にしたものと同じ形。 */
    public function create(array $publicKey, array $override = []): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $ec = openssl_pkey_get_details($key)['ec'];
        $credentialId = random_bytes(32);
        $userHandle = Passkeys::b64urlDecode($publicKey['user']['id']);

        $this->credentials[$credentialId] = ['key' => $key, 'userHandle' => $userHandle, 'counter' => 0];

        $coseKey = self::cbor([1 => 2, 3 => -7, -1 => 1, -2 => self::bytes(str_pad($ec['x'], 32, "\0", STR_PAD_LEFT)), -3 => self::bytes(str_pad($ec['y'], 32, "\0", STR_PAD_LEFT))]);

        $flags = 0x01 | 0x04 | 0x08 | 0x10 | 0x40; // UP, UV, BE, BS, AT
        $authData = hash('sha256', $override['rpId'] ?? $this->rpId, true)
            .chr($flags)
            .pack('N', 0)
            .str_repeat("\0", 16)                       // AAGUID（none のときは 0）
            .pack('n', strlen($credentialId)).$credentialId
            .$coseKey;

        $clientData = json_encode([
            'type' => 'webauthn.create',
            'challenge' => $override['challenge'] ?? $publicKey['challenge'],
            'origin' => $override['origin'] ?? $this->origin,
            'crossOrigin' => false,
        ]);

        $attestationObject = self::cbor(['fmt' => 'none', 'attStmt' => [], 'authData' => self::bytes($authData)]);

        $id = Passkeys::b64urlEncode($credentialId);

        return [
            'id' => $id,
            'rawId' => $id,
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => Passkeys::b64urlEncode($clientData),
                'attestationObject' => Passkeys::b64urlEncode($attestationObject),
                'transports' => ['internal', 'hybrid'],
            ],
        ];
    }

    /** navigator.credentials.get() の代わり。$credentialId を省くと最後に作ったパスキーを使う。 */
    public function get(array $publicKey, ?string $credentialId = null, array $override = []): array
    {
        $credentialId ??= array_key_last($this->credentials);
        $cred = &$this->credentials[$credentialId];
        $cred['counter']++;

        $flags = $override['flags'] ?? (0x01 | 0x04 | 0x08 | 0x10); // UP, UV, BE, BS
        $authData = hash('sha256', $override['rpId'] ?? $this->rpId, true)
            .chr($flags)
            .pack('N', $cred['counter']);

        $clientData = json_encode([
            'type' => 'webauthn.get',
            'challenge' => $override['challenge'] ?? $publicKey['challenge'],
            'origin' => $override['origin'] ?? $this->origin,
            'crossOrigin' => false,
        ]);

        openssl_sign($authData.hash('sha256', $clientData, true), $signature, $cred['key'], OPENSSL_ALGO_SHA256);

        if (! empty($override['corruptSignature'])) {
            $signature[10] = chr(ord($signature[10]) ^ 0xFF);
        }

        $id = Passkeys::b64urlEncode($credentialId);

        return [
            'id' => $id,
            'rawId' => $id,
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => Passkeys::b64urlEncode($clientData),
                'authenticatorData' => Passkeys::b64urlEncode($authData),
                'signature' => Passkeys::b64urlEncode($signature),
                'userHandle' => Passkeys::b64urlEncode($cred['userHandle']),
            ],
        ];
    }

    public function credentialIds(): array
    {
        return array_keys($this->credentials);
    }

    // --- 最小限の CBOR（WebAuthn の応答に必要な型だけ） --------------------

    private static function bytes(string $raw): object
    {
        return (object) ['bytes' => $raw];
    }

    private static function cbor(mixed $v): string
    {
        return match (true) {
            is_object($v) => self::head(2, strlen($v->bytes)).$v->bytes,
            is_int($v) && $v >= 0 => self::head(0, $v),
            is_int($v) => self::head(1, -1 - $v),
            is_string($v) => self::head(3, strlen($v)).$v,
            is_array($v) => self::head(5, count($v)).implode('', array_map(
                fn ($k) => self::cbor($k).self::cbor($v[$k]),
                array_keys($v)
            )),
        };
    }

    private static function head(int $major, int $len): string
    {
        $m = $major << 5;

        return match (true) {
            $len < 24 => chr($m | $len),
            $len < 0x100 => chr($m | 24).chr($len),
            $len < 0x10000 => chr($m | 25).pack('n', $len),
            default => chr($m | 26).pack('N', $len),
        };
    }
}
