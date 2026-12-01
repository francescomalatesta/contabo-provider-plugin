<?php

use App\Models\ServerProvider;
use App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin\Plugin;
use App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin\tests\Support\ContaboFake;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    (new Plugin)->boot();
});

function connectContabo(array $overrides = []): TestResponse
{
    return test()->post(route('server-providers.store'), array_merge([
        'provider' => 'contabo',
        'name' => 'contabo',
    ], ContaboFake::CREDENTIALS, $overrides));
}

test('valid credentials connect the account and are stored encrypted', function (): void {
    $this->actingAs($this->user);
    ContaboFake::fake([
        'GET /v1/compute/instances' => ContaboFake::list([]),
    ]);

    connectContabo()->assertSessionDoesntHaveErrors();

    $provider = ServerProvider::query()->where('provider', 'contabo')->firstOrFail();
    expect($provider->credentials)->toBe(ContaboFake::CREDENTIALS);

    $raw = (string) DB::table('server_providers')->where('id', $provider->id)->value('credentials');
    expect($raw)->not->toContain('client-secret-value')
        ->and($raw)->not->toContain('api-password-value');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://auth.contabo.com/auth/realms/contabo/protocol/openid-connect/token'
        && $request['grant_type'] === 'password'
        && $request['client_id'] === 'INT-12345'
        && $request['client_secret'] === 'client-secret-value'
        && $request['username'] === 'owner@example.com'
        && $request['password'] === 'api-password-value');

    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://api.contabo.com/v1/compute/instances')
        && $request->hasHeader('Authorization', 'Bearer test-access-token')
        && Str::isUuid($request->header('x-request-id')[0] ?? ''));
});

test('rejected credentials are not saved', function (): void {
    $this->actingAs($this->user);
    ContaboFake::fake([
        'POST /token' => Http::response(['error' => 'invalid_grant', 'error_description' => 'Invalid user credentials'], 401),
    ]);

    connectContabo()->assertSessionHasErrors('provider');

    $this->assertDatabaseMissing('server_providers', ['provider' => 'contabo']);
});

test('credentials without API permissions are not saved', function (): void {
    $this->actingAs($this->user);
    ContaboFake::fake([
        'GET /v1/compute/instances' => ContaboFake::error(403, 'Forbidden'),
    ]);

    connectContabo()->assertSessionHasErrors('provider');

    $this->assertDatabaseMissing('server_providers', ['provider' => 'contabo']);
});

test('all four credentials are required', function (): void {
    $this->actingAs($this->user);
    ContaboFake::fake();

    connectContabo(['client_id' => '', 'client_secret' => '', 'api_user' => '', 'api_password' => ''])
        ->assertSessionHasErrors(['client_id', 'client_secret', 'api_user', 'api_password']);

    Http::assertNothingSent();
});
