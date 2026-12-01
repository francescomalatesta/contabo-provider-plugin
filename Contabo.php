<?php

namespace App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin;

use App\Enums\OperatingSystem;
use App\Exceptions\CouldNotConnectToProvider;
use App\Exceptions\ServerProviderError;
use App\Facades\Notifier;
use App\Models\Server;
use App\Notifications\FailedToDeleteServerFromProvider;
use App\ServerProviders\AbstractProvider;
use App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin\Api\ContaboApiException;
use App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin\Api\ContaboClient;
use App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin\Support\Catalog;
use App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin\Support\CloudInit;
use Closure;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Throwable;

class Contabo extends AbstractProvider
{
    /**
     * Statuses after which the instance will not become reachable without someone acting on it.
     *
     * @var array<int, string>
     */
    public const FAILED_STATUSES = [
        'error',
        'product_not_available',
        'verification_required',
        'pending_payment',
        'manual_provisioning',
        'rescue',
    ];

    public static function id(): string
    {
        return 'contabo';
    }

    public function credentialValidationRules(array $input): array
    {
        return [
            'client_id' => ['required', 'string'],
            'client_secret' => ['required', 'string'],
            'api_user' => ['required', 'string'],
            'api_password' => ['required', 'string'],
        ];
    }

    public function credentialData(array $input): array
    {
        return [
            'client_id' => (string) $input['client_id'],
            'client_secret' => (string) $input['client_secret'],
            'api_user' => (string) $input['api_user'],
            'api_password' => (string) $input['api_password'],
        ];
    }

    /**
     * @throws CouldNotConnectToProvider
     */
    public function connect(array $credentials): bool
    {
        try {
            (new ContaboClient($credentials))->instances(['size' => 1]);
        } catch (ContaboApiException $e) {
            throw new CouldNotConnectToProvider('Contabo', previous: $e);
        }

        return true;
    }

    public function regions(): array
    {
        return Catalog::regions();
    }

    /**
     * @return array<string, array{label: string, available: bool}>
     */
    public function plans(?string $region): array
    {
        return Catalog::plans();
    }

    public function createRules(array $input): array
    {
        $reusing = $this->reusesInstance($input);

        return [
            'existing_instance_id' => ['nullable', 'integer', 'min:1', $this->existingInstanceRule()],
            'plan' => $reusing ? ['nullable'] : ['required', Rule::in(array_keys(Catalog::products()))],
            'region' => $reusing ? ['nullable'] : ['required', Rule::in(array_keys(Catalog::regions()))],
            'period' => ['nullable', Rule::in(Catalog::PERIODS)],
        ];
    }

    public function data(array $input): array
    {
        if ($this->reusesInstance($input)) {
            return [
                'existing_instance_id' => (int) $input['existing_instance_id'],
            ];
        }

        return [
            'plan' => $input['plan'],
            'region' => $input['region'],
            'period' => filled($input['period'] ?? null) ? (int) $input['period'] : Catalog::DEFAULT_PERIOD,
        ];
    }

    /**
     * @throws ServerProviderError
     */
    public function create(): void
    {
        $this->generateKeyPair();

        try {
            $client = $this->client();

            $secretId = $client->createSshSecret('vito-server-'.$this->server->id, $this->server->sshKey()['public_key']);
            $this->server->jsonUpdate('provider_data', 'ssh_secret_id', $secretId);

            $imageId = $this->imageId($client, $this->server->os);

            $existing = $this->server->provider_data['existing_instance_id'] ?? null;

            if (is_numeric($existing)) {
                $this->reinstall($client, (int) $existing, $imageId, $secretId);

                return;
            }

            $this->order($client, $imageId, $secretId);
        } catch (ContaboApiException $e) {
            throw new ServerProviderError($e->getMessage(), previous: $e);
        }
    }

    /**
     * @throws ServerProviderError
     */
    public function isRunning(): bool
    {
        $instanceId = $this->instanceId();

        if ($instanceId === null) {
            return false;
        }

        try {
            $instance = $this->client()->instance($instanceId);
        } catch (ContaboApiException $e) {
            if ($e->isNotFound()) {
                throw new ServerProviderError(sprintf('Contabo instance %d no longer exists.', $instanceId), previous: $e);
            }

            return false;
        }

        $this->rememberIp($instance);

        $status = strtolower((string) ($instance['status'] ?? 'unknown'));

        if (in_array($status, self::FAILED_STATUSES, true)) {
            throw new ServerProviderError($this->failedStatusMessage($instanceId, $status, $instance['errorMessage'] ?? null));
        }

        return $status === 'running' && filled($this->server->ip) && $this->bootFinished();
    }

    /**
     * Whether the VPS has finished its first-boot work, checked over SSH: Vito starts installing
     * as soon as this provider says the server is running, and its own waits are too short for
     * the dist-upgrade Contabo's cloud-config runs on first boot.
     */
    private function bootFinished(): bool
    {
        try {
            $output = $this->server->ssh()->exec(CloudInit::readinessCheck(), timeout: 30);
        } catch (Throwable) {
            // Not reachable over SSH yet, or still booting: ask again on Vito's next poll.
            return false;
        }

        return str_contains($output, CloudInit::READY);
    }

    /**
     * Power the instance off, cancel its contract at the end of the current term and remove the
     * SSH key uploaded for it. Never throws: a Contabo failure must not block deleting the server.
     */
    public function delete(): void
    {
        $instanceId = $this->instanceId();
        $secretId = $this->server->provider_data['ssh_secret_id'] ?? null;

        if ($instanceId !== null) {
            $this->attempt(fn () => $this->client()->stopInstance($instanceId), 'stop instance '.$instanceId);

            $cancelled = $this->attempt(function () use ($instanceId): void {
                $cancellation = $this->client()->cancelInstance($instanceId);
                Log::info('Contabo instance cancellation requested', [
                    'server_id' => $this->server->id,
                    'instance_id' => $instanceId,
                    'cancel_date' => $cancellation['cancelDate'] ?? null,
                ]);
            }, 'cancel instance '.$instanceId);

            if (! $cancelled) {
                $this->attempt(
                    fn () => Notifier::send($this->server, new FailedToDeleteServerFromProvider($this->server)),
                    'send the failed deletion notification',
                );
            }
        }

        if (is_numeric($secretId)) {
            $this->attempt(fn () => $this->client()->deleteSecret((int) $secretId), 'delete SSH key secret '.$secretId);
        }
    }

    protected function client(): ContaboClient
    {
        $traceId = $this->server->id ? 'vito-server-'.$this->server->id : null;

        return ContaboClient::for($this->serverProvider, $traceId);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function reusesInstance(array $input): bool
    {
        return filled($input['existing_instance_id'] ?? null);
    }

    private function existingInstanceRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_numeric($value) || (int) $value < 1) {
                return;
            }

            $bound = Server::query()
                ->where('provider', self::id())
                ->where('provider_data->contabo_id', (int) $value)
                ->exists();

            if ($bound) {
                $fail('This Contabo instance is already used by another server in Vito.');

                return;
            }

            try {
                $this->client()->instance((int) $value);
            } catch (ContaboApiException $e) {
                $fail($e->isNotFound() ? 'Contabo has no instance with this ID in your account.' : $e->getMessage());
            }
        };
    }

    /**
     * @throws ServerProviderError
     */
    private function imageId(ContaboClient $client, OperatingSystem $os): string
    {
        $imageId = Catalog::imageIdFor($os, $client->standardImages());

        if ($imageId === null) {
            throw new ServerProviderError(sprintf('Contabo does not offer %s as a standard image.', $os->getLabel()));
        }

        return $imageId;
    }

    private function order(ContaboClient $client, string $imageId, int $secretId): void
    {
        $displayName = $this->displayName();

        try {
            $instance = $client->createInstance([
                'imageId' => $imageId,
                'productId' => $this->server->provider_data['plan'],
                'region' => $this->server->provider_data['region'],
                'period' => (int) ($this->server->provider_data['period'] ?? Catalog::DEFAULT_PERIOD),
                'sshKeys' => [$secretId],
                'defaultUser' => 'root',
                'displayName' => $displayName,
                'userData' => CloudInit::userData(),
            ]);
        } catch (ContaboApiException $e) {
            // The order may have gone through even if its response was lost: look for it before giving up.
            $instance = $e->isConnectionError() ? $this->findByDisplayName($client, $displayName) : null;

            if ($instance === null) {
                throw $e;
            }
        }

        $this->bind($instance);
    }

    private function reinstall(ContaboClient $client, int $instanceId, string $imageId, int $secretId): void
    {
        $instance = $client->instance($instanceId);

        $client->reinstallInstance($instanceId, [
            'imageId' => $imageId,
            'sshKeys' => [$secretId],
            'defaultUser' => 'root',
            'userData' => CloudInit::userData(),
        ]);

        $providerData = $this->server->provider_data;
        $providerData['plan'] = $instance['productId'] ?? null;
        $providerData['region'] = $instance['region'] ?? null;
        $providerData['adopted'] = true;
        $this->server->provider_data = $providerData;

        $this->bind($instance);
    }

    /**
     * Store the instance on the server. Nothing that can fail may run after this in create().
     *
     * @param  array<string, mixed>  $instance
     */
    private function bind(array $instance): void
    {
        $providerData = $this->server->provider_data;
        $providerData['contabo_id'] = (int) $instance['instanceId'];
        $this->server->provider_data = $providerData;
        $this->rememberIp($instance, save: false);
        $this->server->save();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findByDisplayName(ContaboClient $client, string $displayName): ?array
    {
        try {
            $matches = array_filter(
                $client->instances(['displayName' => $displayName]),
                fn (array $instance): bool => ($instance['displayName'] ?? null) === $displayName
                    && is_numeric($instance['instanceId'] ?? null),
            );
        } catch (ContaboApiException) {
            return null;
        }

        return array_values($matches)[0] ?? null;
    }

    /**
     * @param  array<string, mixed>  $instance
     */
    private function rememberIp(array $instance, bool $save = true): void
    {
        $ip = data_get($instance, 'ipConfig.v4.ip');

        if (! is_string($ip) || $ip === '' || $this->server->ip === $ip) {
            return;
        }

        $this->server->ip = $ip;

        if ($save) {
            $this->server->save();
        }
    }

    private function instanceId(): ?int
    {
        $id = $this->server->provider_data['contabo_id'] ?? null;

        return is_numeric($id) ? (int) $id : null;
    }

    private function displayName(): string
    {
        return mb_substr('vito-'.$this->server->id.'-'.str($this->server->name)->slug(), 0, 255);
    }

    private function failedStatusMessage(int $instanceId, string $status, mixed $errorMessage): string
    {
        $detail = is_string($errorMessage) && trim($errorMessage) !== '' ? ': '.trim($errorMessage) : '';

        return sprintf(
            'Contabo reports instance %d as "%s"%s. Resolve it in the Contabo Customer Control Panel. '
            .'Once the instance is running, delete this server in Vito without deleting it from the provider, '
            .'then create it again with "Existing Contabo instance ID" set to %d, so the same contract is reused.',
            $instanceId,
            $status,
            $detail,
            $instanceId,
        );
    }

    private function attempt(callable $action, string $description): bool
    {
        try {
            $action();

            return true;
        } catch (Throwable $e) {
            Log::warning('Contabo: could not '.$description, [
                'server_id' => $this->server->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }
}
