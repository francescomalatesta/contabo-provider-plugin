<?php

use App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin\Api\ContaboApiException;
use App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin\Api\ContaboClient;
use App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin\tests\Support\ContaboFake;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class);

function contaboClient(?string $traceId = null): ContaboClient
{
    return new ContaboClient(ContaboFake::CREDENTIALS, $traceId);
}

function tokenRequests(): int
{
    return count(array_filter(ContaboFake::calls(), fn (string $call): bool => $call === 'POST /token'));
}

test('the token is requested once and reused while it is valid', function (): void {
    ContaboFake::fake([
        'POST /token' => ContaboFake::token(expiresIn: 300),
        'GET /v1/compute/instances' => ContaboFake::list([]),
    ]);

    contaboClient()->instances();
    contaboClient()->instances();
    expect(tokenRequests())->toBe(1);

    $this->travel(269)->seconds();
    contaboClient()->instances();
    expect(tokenRequests())->toBe(1);

    $this->travel(2)->seconds();
    contaboClient()->instances();
    expect(tokenRequests())->toBe(2);
});

test('different credentials do not share a token', function (): void {
    ContaboFake::fake(['GET /v1/compute/instances' => ContaboFake::list([])]);

    contaboClient()->instances();
    (new ContaboClient(array_merge(ContaboFake::CREDENTIALS, ['api_user' => 'other@example.com'])))->instances();

    expect(tokenRequests())->toBe(2);
});

test('every request has its own UUID v4 request id and the trace id', function (): void {
    ContaboFake::fake(['GET /v1/compute/instances*' => ContaboFake::list([])]);

    $client = contaboClient('vito-server-7');
    $client->instances();
    $client->instances();

    $ids = Http::recorded()
        ->map(fn (array $pair): ?string => $pair[0]->header('x-request-id')[0] ?? null)
        ->filter()
        ->values();

    expect($ids)->toHaveCount(2)
        ->and($ids[0])->not->toBe($ids[1]);
    $ids->each(fn (string $id) => expect(Str::isUuid($id))->toBeTrue()
        ->and($id[14])->toBe('4'));

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'api.contabo.com')
        && $request->hasHeader('x-trace-id', 'vito-server-7'));
});

test('a 401 refreshes the token once and repeats the call', function (): void {
    ContaboFake::fake([
        'GET /v1/compute/instances' => Http::sequence()
            ->push(['message' => 'Unauthorized'], 401)
            ->push(['_pagination' => ['totalPages' => 1], 'data' => [ContaboFake::instance()]]),
    ]);

    $instances = contaboClient()->instances();

    expect($instances)->toHaveCount(1)
        ->and(tokenRequests())->toBe(2);
});

test('a second 401 is reported as an error', function (): void {
    ContaboFake::fake([
        'GET /v1/compute/instances' => ContaboFake::error(401, 'Unauthorized'),
    ]);

    expect(fn () => contaboClient()->instances())->toThrow(ContaboApiException::class, 'Unauthorized');
    expect(tokenRequests())->toBe(2);
});

test('reads are retried on 429 and on connection errors', function (): void {
    Sleep::fake();
    $responses = [
        ContaboFake::error(429, 'Too Many Requests'),
        ContaboFake::connectionError(),
        ContaboFake::list([ContaboFake::instance()]),
    ];
    ContaboFake::fake([
        'GET /v1/compute/instances' => function () use (&$responses) {
            $next = array_shift($responses);

            return $next instanceof Closure ? $next() : $next;
        },
    ]);

    expect(contaboClient()->instances())->toHaveCount(1);
    Sleep::assertSleptTimes(2);
});

test('retries stop after three attempts', function (): void {
    Sleep::fake();
    ContaboFake::fake([
        'GET /v1/compute/instances' => ContaboFake::error(429, 'Too Many Requests'),
    ]);

    expect(fn () => contaboClient()->instances())->toThrow(ContaboApiException::class, 'Too Many Requests');
    expect(ContaboFake::apiCalls())->toHaveCount(1 + ContaboClient::MAX_RETRIES);
});

test('ordering an instance is never retried', function (Closure|PromiseInterface $failure): void {
    Sleep::fake();
    ContaboFake::fake([
        'POST /v1/compute/instances' => $failure,
    ]);

    expect(fn () => contaboClient()->createInstance(['productId' => 'V153']))->toThrow(ContaboApiException::class);
    expect(ContaboFake::apiCalls())->toBe(['POST /v1/compute/instances']);
})->with([
    'rate limited' => fn () => ContaboFake::error(429, 'Too Many Requests'),
    'connection lost' => fn () => ContaboFake::connectionError(),
]);

test('reinstalling an instance is never retried', function (): void {
    Sleep::fake();
    ContaboFake::fake([
        'PUT /v1/compute/instances/5' => ContaboFake::error(429, 'Too Many Requests'),
    ]);

    expect(fn () => contaboClient()->reinstallInstance(5, ['imageId' => 'x']))->toThrow(ContaboApiException::class);
    expect(ContaboFake::apiCalls())->toBe(['PUT /v1/compute/instances/5']);
});

test('an error message comes from the JSON body', function (): void {
    ContaboFake::fake([
        'POST /v1/compute/instances' => ContaboFake::error(400, 'productId V999 is not available in region EU'),
    ]);

    expect(fn () => contaboClient()->createInstance([]))
        ->toThrow(ContaboApiException::class, 'Contabo could not create the instance: productId V999 is not available in region EU');
});

test('an error without a JSON message shows the status and the start of the body', function (): void {
    ContaboFake::fake([
        'GET /v1/compute/instances/9' => Http::response('<html><body>Bad Gateway</body></html>', 502),
    ]);

    expect(fn () => contaboClient()->instance(9))
        ->toThrow(ContaboApiException::class, 'Contabo could not read the instance: HTTP 502 Bad Gateway');
});

test('error messages never contain the credentials or the token', function (): void {
    Sleep::fake();
    $messages = [];
    $capture = function (Closure $call) use (&$messages): void {
        try {
            $call();
        } catch (ContaboApiException $e) {
            $messages[] = $e->getMessage();
        }
    };

    ContaboFake::fake(['POST /token' => Http::response(['error' => 'invalid_grant'], 401)]);
    $capture(fn () => contaboClient()->instances());

    ContaboFake::fake(['POST /token' => ContaboFake::connectionError()]);
    $capture(fn () => contaboClient()->instances());

    ContaboFake::fake(['GET /v1/compute/instances' => ContaboFake::error(500, 'Internal error')]);
    $capture(fn () => contaboClient()->instances());

    expect($messages)->toHaveCount(3);
    foreach ($messages as $message) {
        foreach ([...array_values(ContaboFake::CREDENTIALS), 'test-access-token'] as $secret) {
            expect($message)->not->toContain($secret);
        }
    }
});

test('standard images are read across all pages', function (): void {
    ContaboFake::fake([
        'GET /v1/compute/images' => function (Request $request) {
            $page = (int) ($request->data()['page'] ?? 1);

            return ContaboFake::list([['imageId' => 'image-'.$page, 'name' => 'page '.$page]], $page, totalPages: 3);
        },
    ]);

    $images = contaboClient()->standardImages();

    expect(array_column($images, 'imageId'))->toBe(['image-1', 'image-2', 'image-3']);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'standardImage=true'));
});

test('deleting a secret that no longer exists succeeds', function (): void {
    ContaboFake::fake([
        'DELETE /v1/secrets/77' => ContaboFake::error(404, 'Not Found'),
    ]);

    contaboClient()->deleteSecret(77);

    expect(ContaboFake::apiCalls())->toBe(['DELETE /v1/secrets/77']);
});
