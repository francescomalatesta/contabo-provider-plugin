<?php

namespace App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin\tests\Support;

use App\Models\ServerProvider;
use App\Models\User;
use App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin\Contabo;
use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Http;

/**
 * Fakes of the Contabo API, shaped like the responses documented in its OpenAPI reference.
 */
final class ContaboFake
{
    /** @var array<int, string> */
    private static array $calls = [];

    public const CREDENTIALS = [
        'client_id' => 'INT-12345',
        'client_secret' => 'client-secret-value',
        'api_user' => 'owner@example.com',
        'api_password' => 'api-password-value',
    ];

    public const IMAGES = [
        'ubuntu_20' => 'img-ubuntu-2004',
        'ubuntu_22' => 'img-ubuntu-2204',
        'ubuntu_24' => 'img-ubuntu-2404',
        'ubuntu_26' => 'img-ubuntu-2604',
        'debian_12' => 'img-debian-12',
        'debian_13' => 'img-debian-13',
    ];

    /**
     * Fake every Contabo call. $routes maps "METHOD /path" (the path may end with * as a wildcard)
     * to a response, a sequence or a closure receiving the request. The token endpoint answers by
     * default; unmatched API calls fail the test.
     *
     * @param  array<string, mixed>  $routes
     */
    public static function fake(array $routes = []): void
    {
        $routes += ['POST /token' => self::token()];
        self::$calls = [];

        Http::fake(function (Request $request) use ($routes) {
            $key = self::key($request);
            // Recorded here because Http::recorded() misses requests that end in a connection error.
            self::$calls[] = $key;

            foreach ($routes as $pattern => $response) {
                if (! self::matches($pattern, $key)) {
                    continue;
                }

                if ($response instanceof Closure || $response instanceof ResponseSequence) {
                    return $response($request);
                }

                return $response;
            }

            throw new \RuntimeException('Unexpected Contabo call: '.$key);
        });
    }

    private static function key(Request $request): string
    {
        $url = parse_url($request->url());
        $path = ($url['host'] ?? '') === 'auth.contabo.com' ? '/token' : ($url['path'] ?? '/');

        return $request->method().' '.$path;
    }

    private static function matches(string $pattern, string $key): bool
    {
        if (str_ends_with($pattern, '*')) {
            return str_starts_with($key, substr($pattern, 0, -1));
        }

        return $pattern === $key;
    }

    public static function token(int $expiresIn = 300): PromiseInterface
    {
        return Http::response([
            'access_token' => 'test-access-token',
            'expires_in' => $expiresIn,
            'token_type' => 'Bearer',
        ]);
    }

    public static function connectionError(): Closure
    {
        return fn () => throw new ConnectionException('cURL error 28: Operation timed out');
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    public static function list(array $items, int $page = 1, int $totalPages = 1): PromiseInterface
    {
        return Http::response([
            '_pagination' => [
                'size' => 100,
                'totalElements' => count($items),
                'totalPages' => $totalPages,
                'page' => $page,
            ],
            'data' => $items,
            '_links' => ['self' => '/v1/list', 'first' => '/v1/list?page=1', 'last' => '/v1/list?page='.$totalPages],
        ]);
    }

    /**
     * @param  array<string, mixed>  $item
     */
    public static function single(array $item, int $status = 200): PromiseInterface
    {
        return Http::response(['data' => [$item], '_links' => ['self' => '/v1/item']], $status);
    }

    public static function error(int $status, string $message): PromiseInterface
    {
        return Http::response(['statusCode' => $status, 'message' => $message], $status);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function instance(array $overrides = []): array
    {
        return array_replace_recursive([
            'tenantId' => 'INT',
            'customerId' => '54321',
            'instanceId' => 202512010,
            'name' => 'vmi202512010',
            'displayName' => 'vito-1-server',
            'dataCenter' => 'European Union 2',
            'region' => 'EU',
            'regionName' => 'European Union',
            'productId' => 'V153',
            'imageId' => self::IMAGES['ubuntu_24'],
            'ipConfig' => [
                'v4' => ['ip' => '', 'netmaskCidr' => 20, 'gateway' => ''],
                'v6' => ['ip' => '', 'netmaskCidr' => 64, 'gateway' => ''],
            ],
            'status' => 'provisioning',
            'errorMessage' => null,
            'sshKeys' => [],
            'cancelDate' => null,
            'defaultUser' => 'root',
        ], $overrides);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function images(): array
    {
        $image = fn (string $id, string $name, string $description, string $version): array => [
            'imageId' => $id,
            'tenantId' => 'INT',
            'customerId' => '54321',
            'name' => $name,
            'description' => $description,
            'url' => '',
            'sizeMb' => 2048,
            'uploadedSizeMb' => 2048,
            'osType' => 'Linux',
            'version' => $version,
            'format' => 'qcow2',
            'status' => 'downloaded',
            'errorMessage' => '',
            'standardImage' => true,
            'gpu' => false,
            'creationDate' => '2026-01-01T00:00:00.000Z',
            'lastModifiedDate' => '2026-01-01T00:00:00.000Z',
            'tags' => [],
        ];

        return [
            // Listed first so that a match ignoring osType or gpu would pick them.
            array_replace($image('img-windows-ubuntu', 'windows-server-2022', 'Windows Server 2022 (Ubuntu 24.04 tools)', '24.04'), ['osType' => 'Windows']),
            array_replace($image('img-ubuntu-2404-gpu', 'ubuntu-24.04-gpu', 'Ubuntu 24.04 with GPU drivers', '24.04'), ['gpu' => true]),
            array_replace($image('img-ubuntu-2404-custom', 'ubuntu-24.04', 'My own Ubuntu 24.04', '24.04'), ['standardImage' => false]),
            $image(self::IMAGES['ubuntu_20'], 'ubuntu-20.04', 'Ubuntu 20.04 LTS', '20.04'),
            $image(self::IMAGES['ubuntu_22'], 'ubuntu-22.04', 'Ubuntu 22.04 LTS', '22.04'),
            $image(self::IMAGES['ubuntu_24'], 'ubuntu-24.04', 'Ubuntu 24.04 LTS', '24.04'),
            $image(self::IMAGES['ubuntu_26'], 'ubuntu-26.04', 'Ubuntu 26.04 LTS', '26.04'),
            $image('img-debian-11', 'debian-11', 'Debian 11 Bullseye', '11'),
            $image(self::IMAGES['debian_12'], 'debian-12', 'Debian 12 Bookworm', '12'),
            $image(self::IMAGES['debian_13'], 'debian-13', 'Debian 13 Trixie', '13'),
        ];
    }

    public static function provider(User $user): ServerProvider
    {
        /** @var ServerProvider $provider */
        $provider = ServerProvider::factory()->create([
            'user_id' => $user->id,
            'project_id' => $user->current_project_id,
            'provider' => Contabo::id(),
            'profile' => 'contabo',
            'credentials' => self::CREDENTIALS,
        ]);

        return $provider;
    }

    /**
     * Requests sent to Contabo, as "METHOD /path".
     *
     * @return array<int, string>
     */
    public static function calls(): array
    {
        return self::$calls;
    }

    /**
     * @return array<int, string>
     */
    public static function apiCalls(): array
    {
        return array_values(array_filter(self::calls(), fn (string $call): bool => $call !== 'POST /token'));
    }
}
