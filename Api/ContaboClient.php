<?php

namespace App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin\Api;

use App\Models\ServerProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

/**
 * Thin client for the parts of the Contabo API v1 the provider uses.
 *
 * Retries: a call that is safe to repeat (reads, deletes, power actions, cancellation, secret
 * creation) is retried up to MAX_RETRIES times on HTTP 429 and on connection errors. Ordering and
 * reinstalling an instance are never retried: they are billed or destructive, and a lost response
 * does not mean that Contabo did not act on them.
 */
class ContaboClient
{
    public const AUTH_URL = 'https://auth.contabo.com/auth/realms/contabo/protocol/openid-connect/token';

    public const API_URL = 'https://api.contabo.com';

    public const MAX_RETRIES = 3;

    private const TIMEOUT_SECONDS = 30;

    private const PAGE_SIZE = 100;

    private const MAX_PAGES = 50;

    /**
     * @param  array<string, mixed>  $credentials  client_id, client_secret, api_user, api_password
     */
    public function __construct(private readonly array $credentials, private readonly ?string $traceId = null) {}

    public static function for(ServerProvider $provider, ?string $traceId = null): self
    {
        return new self($provider->getCredentials(), $traceId);
    }

    public function withTrace(string $traceId): self
    {
        return new self($this->credentials, $traceId);
    }

    public function token(bool $fresh = false): string
    {
        $key = $this->tokenCacheKey();

        if (! $fresh && is_string($cached = Cache::get($key))) {
            return $cached;
        }

        try {
            $response = Http::asForm()
                ->acceptJson()
                ->timeout(self::TIMEOUT_SECONDS)
                ->post(self::AUTH_URL, [
                    'grant_type' => 'password',
                    'client_id' => (string) ($this->credentials['client_id'] ?? ''),
                    'client_secret' => (string) ($this->credentials['client_secret'] ?? ''),
                    'username' => (string) ($this->credentials['api_user'] ?? ''),
                    'password' => (string) ($this->credentials['api_password'] ?? ''),
                ]);
        } catch (ConnectionException $e) {
            throw ContaboApiException::connection('authenticate', $e);
        }

        $token = $response->json('access_token');

        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw ContaboApiException::authentication($response);
        }

        $expiresIn = (int) ($response->json('expires_in') ?? 0);
        Cache::put($key, $token, max($expiresIn - 30, 1));

        return $token;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<int, array<string, mixed>>
     */
    public function instances(array $query = []): array
    {
        $response = $this->send('GET', '/v1/compute/instances', ['query' => $query], 'list instances', retry: true);

        return $this->data($response, 'list instances', [200]);
    }

    /**
     * @return array<string, mixed>
     */
    public function instance(int $instanceId): array
    {
        $response = $this->send('GET', '/v1/compute/instances/'.$instanceId, [], 'read the instance', retry: true);

        return $this->first($response, 'read the instance', [200]);
    }

    /**
     * Order a new instance. Never retried.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function createInstance(array $body): array
    {
        $response = $this->send('POST', '/v1/compute/instances', ['json' => $body], 'create the instance', retry: false);

        return $this->first($response, 'create the instance', [201]);
    }

    /**
     * Reinstall an existing instance, erasing its disk. Never retried.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function reinstallInstance(int $instanceId, array $body): array
    {
        $response = $this->send('PUT', '/v1/compute/instances/'.$instanceId, ['json' => $body], 'reinstall the instance', retry: false);

        return $this->first($response, 'reinstall the instance', [200]);
    }

    public function stopInstance(int $instanceId): void
    {
        $response = $this->send('POST', '/v1/compute/instances/'.$instanceId.'/actions/stop', ['json' => (object) []], 'stop the instance', retry: true);

        $this->ensure($response, 'stop the instance', [200, 201]);
    }

    /**
     * Cancel the instance's contract at the end of its current term.
     *
     * @return array<string, mixed>
     */
    public function cancelInstance(int $instanceId): array
    {
        $response = $this->send('POST', '/v1/compute/instances/'.$instanceId.'/cancel', ['json' => (object) []], 'cancel the instance', retry: true);

        return $this->first($response, 'cancel the instance', [200, 201]);
    }

    public function createSshSecret(string $name, string $publicKey): int
    {
        $response = $this->send('POST', '/v1/secrets', ['json' => [
            'name' => $name,
            'type' => 'ssh',
            'value' => $publicKey,
        ]], 'store the SSH key', retry: true);

        $secretId = $this->first($response, 'store the SSH key', [201])['secretId'] ?? null;

        if (! is_numeric($secretId)) {
            throw ContaboApiException::fromResponse($response, 'store the SSH key');
        }

        return (int) $secretId;
    }

    /**
     * Delete a secret. A secret that no longer exists counts as deleted.
     */
    public function deleteSecret(int $secretId): void
    {
        $response = $this->send('DELETE', '/v1/secrets/'.$secretId, [], 'delete the SSH key', retry: true);

        $this->ensure($response, 'delete the SSH key', [200, 204, 404]);
    }

    /**
     * All standard images, across pages.
     *
     * @return array<int, array<string, mixed>>
     */
    public function standardImages(): array
    {
        $images = [];
        $page = 1;

        do {
            $response = $this->send('GET', '/v1/compute/images', ['query' => [
                'standardImage' => 'true',
                'size' => self::PAGE_SIZE,
                'page' => $page,
            ]], 'list images', retry: true);

            $images = array_merge($images, $this->data($response, 'list images', [200]));
            $totalPages = (int) ($response->json('_pagination.totalPages') ?? 1);
            $page++;
        } while ($page <= $totalPages && $page <= self::MAX_PAGES);

        return $images;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    protected function send(string $method, string $path, array $options, string $action, bool $retry): Response
    {
        $refreshed = false;
        $retries = 0;

        while (true) {
            try {
                $response = Http::withToken($this->token($refreshed))
                    ->withHeaders(array_filter([
                        'x-request-id' => (string) Str::uuid(),
                        'x-trace-id' => $this->traceId,
                    ]))
                    ->acceptJson()
                    ->timeout(self::TIMEOUT_SECONDS)
                    ->send($method, self::API_URL.$path, $options);
            } catch (ConnectionException $e) {
                if ($retry && $retries < self::MAX_RETRIES) {
                    Sleep::sleep($this->backoff(++$retries));

                    continue;
                }

                throw ContaboApiException::connection($action, $e);
            }

            if ($response->status() === 401 && ! $refreshed) {
                $refreshed = true;
                Cache::forget($this->tokenCacheKey());

                continue;
            }

            if ($response->status() === 429 && $retry && $retries < self::MAX_RETRIES) {
                $retries++;
                $retryAfter = $response->header('Retry-After');
                Sleep::sleep(is_numeric($retryAfter) ? min(max((int) $retryAfter, 1), 30) : $this->backoff($retries));

                continue;
            }

            return $response;
        }
    }

    private function backoff(int $attempt): int
    {
        return 2 ** ($attempt - 1);
    }

    /**
     * @param  array<int, int>  $expected
     */
    private function ensure(Response $response, string $action, array $expected): void
    {
        if (! in_array($response->status(), $expected, true)) {
            throw ContaboApiException::fromResponse($response, $action);
        }
    }

    /**
     * @param  array<int, int>  $expected
     * @return array<int, array<string, mixed>>
     */
    private function data(Response $response, string $action, array $expected): array
    {
        $this->ensure($response, $action, $expected);

        $data = $response->json('data');

        if (! is_array($data)) {
            throw ContaboApiException::fromResponse($response, $action);
        }

        return array_values(array_filter($data, 'is_array'));
    }

    /**
     * @param  array<int, int>  $expected
     * @return array<string, mixed>
     */
    private function first(Response $response, string $action, array $expected): array
    {
        $data = $this->data($response, $action, $expected);

        if ($data === []) {
            throw ContaboApiException::fromResponse($response, $action);
        }

        return $data[0];
    }

    private function tokenCacheKey(): string
    {
        return 'contabo-token:'.hash('sha256', implode("\0", [
            (string) ($this->credentials['client_id'] ?? ''),
            (string) ($this->credentials['api_user'] ?? ''),
            (string) ($this->credentials['client_secret'] ?? ''),
            (string) ($this->credentials['api_password'] ?? ''),
        ]));
    }
}
