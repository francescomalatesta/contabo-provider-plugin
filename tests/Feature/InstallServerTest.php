<?php

use App\Enums\ServerStatus;
use App\Exceptions\ServerProviderError;
use App\Jobs\Server\InstallJob;
use App\Models\Server;
use App\Models\ServerLog;
use App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin\Contabo;
use App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin\Plugin;
use App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin\Support\CloudInit;
use App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin\tests\Support\ContaboFake;
use App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin\tests\Support\ScriptedSSH;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    (new Plugin)->boot();
    Sleep::fake();
    $this->ssh = ScriptedSSH::install();
    $this->contabo = ContaboFake::provider($this->user);
    $this->contaboServer = Server::factory()->create([
        'project_id' => $this->user->current_project_id,
        'user_id' => $this->user->id,
        'provider' => 'contabo',
        'provider_id' => $this->contabo->id,
        'ip' => '',
        'status' => ServerStatus::INSTALLING,
        'provider_data' => ['plan' => 'V153', 'region' => 'EU', 'period' => 1, 'ssh_secret_id' => 345, 'contabo_id' => 202512010],
    ]);
});

/**
 * @param  array<string, mixed>  $overrides
 */
function instanceResponse(array $overrides): PromiseInterface
{
    return ContaboFake::single(ContaboFake::instance($overrides));
}

function contaboProvider(Server $server): Contabo
{
    /** @var Contabo $provider */
    $provider = $server->refresh()->provider();

    return $provider;
}

test('an instance that is still provisioning is not running', function (): void {
    ContaboFake::fake(['GET /v1/compute/instances/202512010' => instanceResponse(['status' => 'provisioning'])]);

    expect(contaboProvider($this->contaboServer)->isRunning())->toBeFalse();
});

test('a running instance without an IP is not running yet', function (): void {
    ContaboFake::fake(['GET /v1/compute/instances/202512010' => instanceResponse(['status' => 'running'])]);

    expect(contaboProvider($this->contaboServer)->isRunning())->toBeFalse()
        ->and($this->contaboServer->refresh()->ip)->toBeEmpty();
});

test('the IP is saved as soon as Contabo assigns it, and a running instance with an IP is running', function (): void {
    ContaboFake::fake([
        'GET /v1/compute/instances/202512010' => Http::sequence()
            ->push(['data' => [ContaboFake::instance(['status' => 'installing', 'ipConfig' => ['v4' => ['ip' => '203.0.113.7']]])]])
            ->push(['data' => [ContaboFake::instance(['status' => 'running', 'ipConfig' => ['v4' => ['ip' => '203.0.113.7']]])]]),
    ]);

    expect(contaboProvider($this->contaboServer)->isRunning())->toBeFalse()
        ->and($this->contaboServer->refresh()->ip)->toBe('203.0.113.7')
        ->and(contaboProvider($this->contaboServer)->isRunning())->toBeTrue();
});

test('a transient API failure is not an error', function (): void {
    ContaboFake::fake(['GET /v1/compute/instances/202512010' => ContaboFake::error(500, 'Internal error')]);

    expect(contaboProvider($this->contaboServer)->isRunning())->toBeFalse();
});

test('statuses that need someone to act fail at once with a recovery hint', function (string $status): void {
    ContaboFake::fake(['GET /v1/compute/instances/202512010' => instanceResponse([
        'status' => $status,
        'errorMessage' => 'Please verify your account',
    ])]);

    expect(fn () => contaboProvider($this->contaboServer)->isRunning())
        ->toThrow(ServerProviderError::class, 'Contabo reports instance 202512010 as "'.$status.'": Please verify your account.');
})->with(Contabo::FAILED_STATUSES);

test('an instance that disappeared fails at once', function (): void {
    ContaboFake::fake(['GET /v1/compute/instances/202512010' => ContaboFake::error(404, 'Not Found')]);

    expect(fn () => contaboProvider($this->contaboServer)->isRunning())
        ->toThrow(ServerProviderError::class, 'Contabo instance 202512010 no longer exists.');
});

test('installation waits for Contabo, then provisions the server', function (): void {
    $this->ssh = ScriptedSSH::install([CloudInit::BUSY.' cloud-init', CloudInit::BUSY.' apt', CloudInit::READY]);
    ContaboFake::fake([
        'GET /v1/compute/instances/202512010' => Http::sequence()
            ->push(['data' => [ContaboFake::instance(['status' => 'provisioning'])]])
            ->push(['data' => [ContaboFake::instance(['status' => 'installing', 'ipConfig' => ['v4' => ['ip' => '203.0.113.7']]])]])
            // Contabo says running from here on, while the first-boot work goes on inside the VPS.
            ->whenEmpty(Http::response(['data' => [ContaboFake::instance(['status' => 'running', 'ipConfig' => ['v4' => ['ip' => '203.0.113.7']]])]])),
    ]);

    dispatch(new InstallJob($this->contaboServer))->onQueue('ssh');

    $server = $this->contaboServer->refresh();
    expect($server->status)->toBe(ServerStatus::READY)
        ->and($server->ip)->toBe('203.0.113.7')
        ->and($this->ssh->readinessChecks)->toBe(3);
    Sleep::assertSleptTimes(4);
});

test('installation fails with the Contabo status instead of an SSH timeout', function (): void {
    ContaboFake::fake([
        'GET /v1/compute/instances/202512010' => instanceResponse(['status' => 'verification_required']),
    ]);

    try {
        dispatch(new InstallJob($this->contaboServer))->onQueue('ssh');
    } catch (ServerProviderError) {
        // The sync queue rethrows after InstallJob::failed() has run.
    }

    $server = $this->contaboServer->refresh();
    expect($server->status)->toBe(ServerStatus::INSTALLATION_FAILED);

    $log = ServerLog::query()->where('server_id', $server->id)->where('type', 'server-installation-failed')->latest('id')->first();
    expect($log)->not->toBeNull()
        ->and($log->getContent())->toContain('Contabo reports instance 202512010 as "verification_required"');
});

test('a running instance is not ready while cloud-init or apt is still busy', function (string $answer): void {
    $this->ssh = ScriptedSSH::install([$answer]);
    ContaboFake::fake(['GET /v1/compute/instances/202512010' => instanceResponse([
        'status' => 'running',
        'ipConfig' => ['v4' => ['ip' => '203.0.113.7']],
    ])]);

    expect(contaboProvider($this->contaboServer)->isRunning())->toBeFalse()
        ->and($this->ssh->readinessChecks)->toBe(1)
        ->and($this->contaboServer->refresh()->ip)->toBe('203.0.113.7');
})->with([
    'cloud-init running' => CloudInit::BUSY.' cloud-init',
    'apt locked' => CloudInit::BUSY.' apt',
    'not reachable over SSH yet' => ScriptedSSH::UNREACHABLE,
    'unexpected output' => 'fake output',
]);

test('the readiness check is not run before Contabo reports the instance running', function (): void {
    ContaboFake::fake(['GET /v1/compute/instances/202512010' => instanceResponse([
        'status' => 'installing',
        'ipConfig' => ['v4' => ['ip' => '203.0.113.7']],
    ])]);

    expect(contaboProvider($this->contaboServer)->isRunning())->toBeFalse()
        ->and($this->ssh->readinessChecks)->toBe(0);
});
