<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * SNS Service への入口（App\Services\SnsServiceLaunch）。入場券の形は SNS Service 側の検証と
 * 対になっているので、署名の対象・項目の型・期限をここで固定する。
 */
class SnsServiceLaunchTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-secret-test-secret-test-secret-0123';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.sns_service.url' => 'https://sns.example.test/',
            'services.sns_service.secret' => self::SECRET,
        ]);
    }

    private function decode(string $part): string
    {
        return base64_decode(strtr($part, '-_', '+/'));
    }

    /** @return array{0: array<string, mixed>, 1: string, 2: string} [中身, 署名の対象, 署名] */
    private function ticket(string $url): array
    {
        $this->assertStringStartsWith('https://sns.example.test/sso?token=', $url);
        [$body, $signature] = explode('.', substr($url, strlen('https://sns.example.test/sso?token=')));

        return [json_decode($this->decode($body), true), $body, $this->decode($signature)];
    }

    public function test_a_client_gets_a_signed_ticket_for_their_company(): void
    {
        $company = Company::factory()->create(['name' => '桜商事', 'timezone' => 'America/Toronto']);
        $client = User::factory()->client()->create(['name' => '山田 花子']);
        $client->companies()->attach($company->id);

        $url = $this->actingAs($client)->postJson('/sns-service/launch', ['locale' => 'en'])
            ->assertOk()->json('url');
        [$claims, $body, $signature] = $this->ticket($url);

        // 署名は JSON ではなく、base64url にした文字列に対して付ける。
        $this->assertTrue(hash_equals(hash_hmac('sha256', $body, self::SECRET, true), $signature));

        $this->assertSame('lounge', $claims['iss']);
        $this->assertSame('sns-service', $claims['aud']);
        $this->assertSame($client->id, $claims['sub']);
        $this->assertSame('山田 花子', $claims['name']);
        $this->assertSame($client->email, $claims['email']);
        $this->assertSame('client', $claims['role']);
        $this->assertSame('en', $claims['locale']);
        $this->assertSame($company->id, $claims['company_id']);
        $this->assertSame('桜商事', $claims['company_name']);
        $this->assertSame('America/Toronto', $claims['timezone']);

        // 期限は 60 秒。SNS Service は 120 秒を超える入場券を断る。
        $this->assertSame(60, $claims['exp'] - $claims['iat']);
        $this->assertEqualsWithDelta(now()->timestamp, $claims['iat'], 5);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{16,64}$/', $claims['jti']);
    }

    public function test_every_ticket_has_its_own_number(): void
    {
        $client = User::factory()->client()->create();

        $first = $this->ticket($this->actingAs($client)->postJson('/sns-service/launch')->json('url'))[0];
        $second = $this->ticket($this->actingAs($client)->postJson('/sns-service/launch')->json('url'))[0];

        $this->assertNotSame($first['jti'], $second['jti']);
    }

    public function test_someone_without_a_company_enters_on_their_own(): void
    {
        $developer = User::factory()->developer()->create();

        [$claims] = $this->ticket($this->actingAs($developer)->postJson('/sns-service/launch')->assertOk()->json('url'));

        $this->assertSame('developer', $claims['role']);
        $this->assertNull($claims['company_id']);
        $this->assertNull($claims['company_name']);
        $this->assertNull($claims['locale']);
    }

    public function test_the_locale_has_to_be_one_we_support(): void
    {
        $client = User::factory()->client()->create();

        $this->actingAs($client)->postJson('/sns-service/launch', ['locale' => 'fr'])->assertStatus(422);
    }

    public function test_a_visitor_who_is_not_signed_in_gets_no_ticket(): void
    {
        $this->postJson('/sns-service/launch')->assertStatus(401);
    }

    public function test_it_is_off_where_the_secret_is_not_set(): void
    {
        config(['services.sns_service.secret' => null]);
        $client = User::factory()->client()->create();

        $this->actingAs($client)->postJson('/sns-service/launch')->assertNotFound();
        $this->assertFalse($this->actingAs($client)->getJson('/auth/me')->assertOk()->json('data.sns_service'));
    }

    public function test_a_short_secret_does_not_turn_it_on(): void
    {
        config(['services.sns_service.secret' => 'too-short']);
        $client = User::factory()->client()->create();

        $this->actingAs($client)->postJson('/sns-service/launch')->assertNotFound();
    }

    public function test_the_signed_in_user_is_told_whether_the_button_should_show(): void
    {
        $client = User::factory()->client()->create();

        $this->assertTrue($this->actingAs($client)->getJson('/auth/me')->assertOk()->json('data.sns_service'));
    }
}
