<?php

use App\Facades\Notifier;
use App\Models\Server;
use App\Notifications\FailedToDeleteServerFromProvider;
use App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin\Plugin;
use App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin\tests\Support\ContaboFake;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    (new Plugin)->boot();
    Sleep::fake();
    $this->actingAs($this->user);
    $this->contabo = ContaboFake::provider($this->user);
});

/**
 * @param  array<string, mixed>  $providerData
 */
function contaboServerWith(array $providerData): Server
{
    /** @var Server $server */
    $server = Server::factory()->create([
        'project_id' => test()->user->current_project_id,
        'user_id' => test()->user->id,
        'provider' => 'contabo',
        'provider_id' => test()->contabo->id,
        'name' => 'web-1',
        'provider_data' => $providerData,
    ]);

    return $server;
}

function deleteServer(Server $server, bool $fromProvider = true): TestResponse
{
    return test()->delete(route('servers.destroy', $server), [
        'name' => $server->name,
        'delete_from_provider' => $fromProvider,
    ]);
}

test('deleting a server powers the VPS off, cancels it and removes its key', function (): void {
    $server = contaboServerWith(['contabo_id' => 202512010, 'ssh_secret_id' => 345]);
    ContaboFake::fake([
        'POST /v1/compute/instances/202512010/actions/stop' => ContaboFake::single(['instanceId' => 202512010, 'action' => 'stop'], 201),
        'POST /v1/compute/instances/202512010/cancel' => ContaboFake::single(['instanceId' => 202512010, 'cancelDate' => '2026-12-31'], 201),
        'DELETE /v1/secrets/345' => Http::response(null, 204),
    ]);

    deleteServer($server)->assertSessionDoesntHaveErrors();

    $this->assertDatabaseMissing('servers', ['id' => $server->id]);
    expect(ContaboFake::apiCalls())->toBe([
        'POST /v1/compute/instances/202512010/actions/stop',
        'POST /v1/compute/instances/202512010/cancel',
        'DELETE /v1/secrets/345',
    ]);
});

test('a VPS that cannot be stopped is still cancelled', function (): void {
    $server = contaboServerWith(['contabo_id' => 202512010, 'ssh_secret_id' => 345]);
    ContaboFake::fake([
        'POST /v1/compute/instances/202512010/actions/stop' => ContaboFake::error(409, 'Instance is already stopped'),
        'POST /v1/compute/instances/202512010/cancel' => ContaboFake::single(['instanceId' => 202512010, 'cancelDate' => '2026-12-31'], 201),
        'DELETE /v1/secrets/345' => Http::response(null, 204),
    ]);

    deleteServer($server)->assertSessionDoesntHaveErrors();

    expect(ContaboFake::apiCalls())->toContain('POST /v1/compute/instances/202512010/cancel', 'DELETE /v1/secrets/345');
});

test('a failed cancellation notifies the user and the server is deleted anyway', function (): void {
    Notification::fake();
    $notified = false;
    Notifier::partialMock()
        ->shouldReceive('send')
        ->withArgs(function (mixed $notifiable, mixed $notification) use (&$notified): bool {
            $notified = $notified || $notification instanceof FailedToDeleteServerFromProvider;

            return true;
        });

    $server = contaboServerWith(['contabo_id' => 202512010, 'ssh_secret_id' => 345]);
    ContaboFake::fake([
        'POST /v1/compute/instances/202512010/actions/stop' => ContaboFake::single(['instanceId' => 202512010], 201),
        'POST /v1/compute/instances/202512010/cancel' => ContaboFake::error(400, 'Instance is already cancelled'),
        'DELETE /v1/secrets/345' => Http::response(null, 204),
    ]);

    deleteServer($server)->assertSessionDoesntHaveErrors();

    $this->assertDatabaseMissing('servers', ['id' => $server->id]);
    expect($notified)->toBeTrue()
        ->and(ContaboFake::apiCalls())->toContain('DELETE /v1/secrets/345');
});

test('Contabo being unreachable does not block deleting the server', function (): void {
    $server = contaboServerWith(['contabo_id' => 202512010, 'ssh_secret_id' => 345]);
    ContaboFake::fake([
        'POST /token' => ContaboFake::connectionError(),
    ]);

    deleteServer($server)->assertSessionDoesntHaveErrors();

    $this->assertDatabaseMissing('servers', ['id' => $server->id]);
});

test('a server whose order never went through only removes its key', function (): void {
    $server = contaboServerWith(['plan' => 'V153', 'region' => 'EU', 'period' => 1, 'ssh_secret_id' => 345]);
    ContaboFake::fake([
        'DELETE /v1/secrets/345' => Http::response(null, 204),
    ]);

    deleteServer($server)->assertSessionDoesntHaveErrors();

    expect(ContaboFake::apiCalls())->toBe(['DELETE /v1/secrets/345']);
});

test('keeping the VPS on Contabo makes no Contabo call', function (): void {
    $server = contaboServerWith(['contabo_id' => 202512010, 'ssh_secret_id' => 345]);
    ContaboFake::fake();

    deleteServer($server, fromProvider: false)->assertSessionDoesntHaveErrors();

    $this->assertDatabaseMissing('servers', ['id' => $server->id]);
    Http::assertNothingSent();
});
