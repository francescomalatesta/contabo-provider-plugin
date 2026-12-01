<?php

use App\Enums\OperatingSystem;
use App\Enums\ServerStatus;
use App\Jobs\Server\InstallJob;
use App\Models\Server;
use App\Models\ServerProvider;
use App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin\Plugin;
use App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin\Support\CloudInit;
use App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin\tests\Support\ContaboFake;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    (new Plugin)->boot();
    Queue::fake();
    Sleep::fake();
    $this->actingAs($this->user);
    $this->contabo = ContaboFake::provider($this->user);
});

/**
 * @param  array<string, mixed>  $input
 */
function createContaboServer(ServerProvider $provider, array $input = []): TestResponse
{
    return test()->post(route('servers.store'), array_merge([
        'provider' => 'contabo',
        'server_provider' => $provider->id,
        'name' => 'Web 1',
        'os' => OperatingSystem::UBUNTU24->value,
        'region' => 'EU',
        'plan' => 'V153',
        'period' => '12',
    ], $input));
}

/**
 * @param  array<string, mixed>  $routes
 */
function fakeOrder(array $routes = []): void
{
    ContaboFake::fake($routes + [
        'POST /v1/secrets' => ContaboFake::single(['secretId' => 345, 'name' => 'vito-server', 'type' => 'ssh'], 201),
        'DELETE /v1/secrets/345' => Http::response(null, 204),
        'GET /v1/compute/images' => ContaboFake::list(ContaboFake::images()),
        'POST /v1/compute/instances' => ContaboFake::single(['instanceId' => 202512010, 'status' => 'provisioning'], 201),
    ]);
}

function contaboServer(): Server
{
    return Server::query()->where('provider', 'contabo')->latest('id')->firstOrFail();
}

// T3: the form

test('the region and plan pickers list the Contabo catalogue', function (): void {
    ContaboFake::fake();

    $this->get(route('server-providers.regions', $this->contabo))
        ->assertSuccessful()
        ->assertJsonPath('EU', 'European Union')
        ->assertJsonPath('US-east', 'United States (East)')
        ->assertJsonCount(9);

    $this->get(route('server-providers.plans', ['serverProvider' => $this->contabo, 'region' => 'SIN']))
        ->assertSuccessful()
        ->assertJsonPath('V153.label', 'Cloud VPS 4 — 100 GB SSD (V153)')
        ->assertJsonPath('V153.available', true)
        ->assertJsonCount(22);

    Http::assertNothingSent();
});

test('the form rejects plans, regions and periods Contabo does not offer', function (array $input, string $field): void {
    fakeOrder();

    createContaboServer($this->contabo, $input)->assertSessionHasErrors($field);

    expect(Server::query()->where('provider', 'contabo')->exists())->toBeFalse();
    Http::assertNothingSent();
})->with([
    'unknown plan' => [['plan' => 'V999'], 'plan'],
    'missing plan' => [['plan' => ''], 'plan'],
    'unknown region' => [['region' => 'MARS'], 'region'],
    'missing region' => [['region' => ''], 'region'],
    'six months' => [['period' => '6'], 'period'],
]);

test('plan, region and period are stored with the server', function (): void {
    fakeOrder();

    createContaboServer($this->contabo)->assertSessionDoesntHaveErrors();

    expect(contaboServer()->provider_data)->toMatchArray(['plan' => 'V153', 'region' => 'EU', 'period' => 12]);
});

test('a period that was not submitted is one month', function (): void {
    fakeOrder();

    createContaboServer($this->contabo, ['period' => null])->assertSessionDoesntHaveErrors();

    expect(contaboServer()->provider_data['period'])->toBe(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && str_ends_with($request->url(), '/v1/compute/instances')
        && $request['period'] === 1);
});

// T4: ordering

test('ordering a VPS uploads the key, picks the image and creates the instance as root', function (): void {
    fakeOrder();

    createContaboServer($this->contabo)->assertSessionDoesntHaveErrors();

    $server = contaboServer();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && str_ends_with($request->url(), '/v1/secrets')
        && $request['type'] === 'ssh'
        && $request['name'] === 'vito-server-'.$server->id
        && str_starts_with($request['value'], 'ssh-'));

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && str_ends_with($request->url(), '/v1/compute/instances')
        && $request->data() === [
            'imageId' => ContaboFake::IMAGES['ubuntu_24'],
            'productId' => 'V153',
            'region' => 'EU',
            'period' => 12,
            'sshKeys' => [345],
            'defaultUser' => 'root',
            'displayName' => 'vito-'.$server->id.'-web-1',
            'userData' => CloudInit::userData(),
        ]);

    expect(ContaboFake::apiCalls())->toBe([
        'POST /v1/secrets',
        'GET /v1/compute/images',
        'POST /v1/compute/instances',
    ])
        ->and($server->provider_data)->toMatchArray(['ssh_secret_id' => 345, 'contabo_id' => 202512010])
        ->and($server->ip)->toBeEmpty()
        ->and($server->ssh_user)->toBe('root');

    Queue::assertPushed(InstallJob::class);
});

test('each operating system is ordered with its own image', function (string $os): void {
    fakeOrder();

    createContaboServer($this->contabo, ['os' => $os])->assertSessionDoesntHaveErrors();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && str_ends_with($request->url(), '/v1/compute/instances')
        && $request['imageId'] === ContaboFake::IMAGES[$os]);
})->with(array_keys(ContaboFake::IMAGES));

test('an error from Contabo is shown in the form and the uploaded key is removed', function (): void {
    fakeOrder([
        'POST /v1/compute/instances' => ContaboFake::error(400, 'Product V153 is not available in region EU'),
    ]);

    createContaboServer($this->contabo)
        ->assertSessionHasErrors(['provider' => 'Contabo could not create the instance: Product V153 is not available in region EU']);

    expect(Server::query()->where('provider', 'contabo')->exists())->toBeFalse()
        ->and(ContaboFake::apiCalls())->toBe([
            'POST /v1/secrets',
            'GET /v1/compute/images',
            'POST /v1/compute/instances',
            'DELETE /v1/secrets/345',
        ]);
    Queue::assertNothingPushed();
});

test('an operating system Contabo does not offer fails before ordering', function (): void {
    fakeOrder([
        'GET /v1/compute/images' => ContaboFake::list(array_values(array_filter(
            ContaboFake::images(),
            fn (array $image): bool => $image['imageId'] !== ContaboFake::IMAGES['debian_13'],
        ))),
    ]);

    createContaboServer($this->contabo, ['os' => OperatingSystem::DEBIAN13->value])
        ->assertSessionHasErrors(['provider' => 'Contabo does not offer Debian 13 as a standard image.']);

    expect(ContaboFake::apiCalls())->not->toContain('POST /v1/compute/instances')
        ->and(ContaboFake::apiCalls())->toContain('DELETE /v1/secrets/345');
});

test('an order whose response was lost is found by its display name', function (): void {
    fakeOrder([
        'POST /v1/compute/instances' => ContaboFake::connectionError(),
        'GET /v1/compute/instances' => function (Request $request) {
            return ContaboFake::list([
                ContaboFake::instance(['instanceId' => 1, 'displayName' => 'someone-else']),
                ContaboFake::instance(['instanceId' => 202512099, 'displayName' => $request->data()['displayName']]),
            ]);
        },
    ]);

    createContaboServer($this->contabo)->assertSessionDoesntHaveErrors();

    expect(contaboServer()->provider_data['contabo_id'])->toBe(202512099)
        ->and(ContaboFake::apiCalls())->toBe([
            'POST /v1/secrets',
            'GET /v1/compute/images',
            'POST /v1/compute/instances',
            'GET /v1/compute/instances',
        ]);
});

test('an order whose response was lost and that is not found fails without a second order', function (): void {
    fakeOrder([
        'POST /v1/compute/instances' => ContaboFake::connectionError(),
        'GET /v1/compute/instances' => ContaboFake::list([]),
    ]);

    createContaboServer($this->contabo)
        ->assertSessionHasErrors(['provider' => 'Could not reach Contabo to create the instance.']);

    expect(array_count_values(ContaboFake::apiCalls())['POST /v1/compute/instances'])->toBe(1)
        ->and(ContaboFake::apiCalls())->toContain('DELETE /v1/secrets/345')
        ->and(ContaboFake::apiCalls())->not->toContain('POST /v1/compute/instances/202512010/cancel');
});

// T7: reusing an existing instance

test('an existing instance is reinstalled instead of ordering a new one', function (): void {
    fakeOrder([
        'GET /v1/compute/instances/202400001' => ContaboFake::single(ContaboFake::instance([
            'instanceId' => 202400001,
            'productId' => 'V159',
            'region' => 'US-east',
            'status' => 'running',
            'ipConfig' => ['v4' => ['ip' => '203.0.113.10']],
        ])),
        'PUT /v1/compute/instances/202400001' => ContaboFake::single(['instanceId' => 202400001]),
    ]);

    createContaboServer($this->contabo, [
        'existing_instance_id' => '202400001',
        'region' => '',
        'plan' => '',
        'period' => null,
        'os' => OperatingSystem::DEBIAN12->value,
    ])->assertSessionDoesntHaveErrors();

    $server = contaboServer();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
        && str_ends_with($request->url(), '/v1/compute/instances/202400001')
        && $request->data() === [
            'imageId' => ContaboFake::IMAGES['debian_12'],
            'sshKeys' => [345],
            'defaultUser' => 'root',
            'userData' => CloudInit::userData(),
        ]);

    expect(ContaboFake::apiCalls())->not->toContain('POST /v1/compute/instances')
        ->and($server->provider_data)->toMatchArray([
            'contabo_id' => 202400001,
            'adopted' => true,
            'plan' => 'V159',
            'region' => 'US-east',
            'ssh_secret_id' => 345,
        ])
        ->and($server->ip)->toBe('203.0.113.10');
});

test('an instance that is not in the account cannot be reused', function (): void {
    fakeOrder([
        'GET /v1/compute/instances/404' => ContaboFake::error(404, 'Not Found'),
    ]);

    createContaboServer($this->contabo, ['existing_instance_id' => '404'])
        ->assertSessionHasErrors(['existing_instance_id' => 'Contabo has no instance with this ID in your account.']);

    expect(ContaboFake::apiCalls())->toBe(['GET /v1/compute/instances/404']);
});

test('an instance already used by another Vito server cannot be reused', function (): void {
    fakeOrder();
    Server::factory()->create([
        'project_id' => $this->user->current_project_id,
        'provider' => 'contabo',
        'provider_id' => $this->contabo->id,
        'provider_data' => ['contabo_id' => 202400001],
    ]);

    createContaboServer($this->contabo, ['existing_instance_id' => '202400001'])
        ->assertSessionHasErrors(['existing_instance_id' => 'This Contabo instance is already used by another server in Vito.']);

    Http::assertNothingSent();
});

test('a failed reinstall leaves the existing instance alone', function (): void {
    fakeOrder([
        'GET /v1/compute/instances/202400001' => ContaboFake::single(ContaboFake::instance(['instanceId' => 202400001])),
        'PUT /v1/compute/instances/202400001' => ContaboFake::error(409, 'Instance is locked'),
    ]);

    createContaboServer($this->contabo, ['existing_instance_id' => '202400001'])
        ->assertSessionHasErrors(['provider' => 'Contabo could not reinstall the instance: Instance is locked']);

    expect(ContaboFake::apiCalls())->toContain('DELETE /v1/secrets/345')
        ->and(collect(ContaboFake::apiCalls())->filter(fn (string $call): bool => str_contains($call, '/actions/') || str_contains($call, '/cancel')))->toBeEmpty();
});

test('a failed installation is recovered by reusing the same instance', function (): void {
    // A server whose installation failed is still bound to its paid instance.
    $failed = Server::factory()->create([
        'project_id' => $this->user->current_project_id,
        'user_id' => $this->user->id,
        'provider' => 'contabo',
        'provider_id' => $this->contabo->id,
        'name' => 'web-1',
        'status' => ServerStatus::INSTALLATION_FAILED,
        'provider_data' => ['plan' => 'V153', 'region' => 'EU', 'period' => 1, 'ssh_secret_id' => 300, 'contabo_id' => 202512010],
    ]);

    fakeOrder([
        'GET /v1/compute/instances/202512010' => ContaboFake::single(ContaboFake::instance(['status' => 'running'])),
        'PUT /v1/compute/instances/202512010' => ContaboFake::single(['instanceId' => 202512010]),
    ]);

    // Deleting it without "delete from provider" leaves Contabo alone.
    $this->delete(route('servers.destroy', $failed), ['name' => 'web-1', 'delete_from_provider' => false])
        ->assertSessionDoesntHaveErrors();
    expect(ContaboFake::calls())->toBe([]);

    // Creating it again with the instance ID reinstalls the same contract.
    createContaboServer($this->contabo, ['existing_instance_id' => '202512010'])->assertSessionDoesntHaveErrors();

    expect(contaboServer()->provider_data['contabo_id'])->toBe(202512010)
        ->and(ContaboFake::apiCalls())->toContain('PUT /v1/compute/instances/202512010')
        ->and(ContaboFake::apiCalls())->not->toContain('POST /v1/compute/instances');
});
