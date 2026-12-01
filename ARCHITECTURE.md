# Architecture

## In one paragraph

The plugin is a few PHP classes that live inside a VitoDeploy 4.x installation (Laravel 13, PHP 8.4). Vito extracts them into `app/Vito/Plugins/Francescomalatesta/ContaboProviderPlugin`, autoloads them under its own `App\` namespace and calls them at fixed points of a server's life: when a provider is connected, when the Create server form is filled and submitted, while the server is being installed, and when it is deleted. The plugin answers those calls by talking to the Contabo API v1 over HTTPS. It has no process, database table, route or dependency of its own.

## Runtime

```
 Vito web request                  Vito "ssh" queue worker
 (connect, create, delete)         (InstallJob)
        │                                  │
        ▼                                  ▼
   Contabo (provider) ──────────────► ContaboClient ──► auth.contabo.com  (token)
        │                                  │       └──► api.contabo.com   (v1)
        ▼                                  ▼
     Catalog                       Vito cache (token)
```

Everything runs in Vito's processes. The web request connects the account, validates and submits the Create server form (which uploads the key and orders or reinstalls the VPS), and deletes servers. The queue worker runs Vito's `InstallJob`, which asks the plugin every 10 seconds whether the VPS is up before connecting over SSH.

## Code map

- `Plugin.php`: the entry point Vito boots; registers the Contabo provider, its forms, default SSH user, operating systems and timeout.
- `Contabo.php`: Vito's `ServerProvider` contract for Contabo.
- `Api/`: the Contabo API client and its exception.
- `Support/`: the static catalogue of regions, products and image rules.
- `tests/`: Pest tests that run inside a Vito checkout.
- `scripts/`: the development scripts (Vito checkout, tests, lint, release check, real-account probe).
- `docs/`: the system docs and the work history.

## How it works: ordering a server

The user submits Vito's Create server form. Vito validates it with its own rules plus `Contabo::createRules()`, saves the server with what `data()` returns in `provider_data`, and calls `create()`. The plugin generates the server's key pair through Vito, uploads the public key to Contabo as an `ssh` secret, lists the standard images to find the one for the chosen OS, and orders the VPS once, with `root` as its login user and `vito-<id>-<name>` as its display name. Only then does it store the instance ID. If anything fails, Vito deletes the server, and the plugin's `delete()` removes the secret without touching any instance, because none was stored.

Vito then queues `InstallJob`. The job calls `isRunning()` every 10 seconds for up to 1,800 seconds. The plugin reads the instance, saves its IP as soon as Contabo assigns one, and once the status is `running` it connects over SSH to check that cloud-init has finished and that nothing holds the apt locks; only then does it answer yes. Vito connects as root with the server's key and installs the server. If Contabo reports a status that needs a person (error, verification, payment, manual provisioning, rescue), `isRunning()` throws. The job fails at once and the server log holds the reason and how to reuse the instance.

## How it works: deleting a server

When the user deletes the server with "delete from provider", Vito calls `delete()` while removing the record. The plugin powers the VPS off, asks Contabo to cancel it at the end of its term, and deletes the SSH secret. Each step is independent and none can stop the deletion in Vito. A refused cancellation sends Vito's "failed to delete from provider" notification. Without "delete from provider", the plugin is not called and the VPS stays as it is, ready to be reused.

## Data

The plugin owns no storage. It writes into Vito's records: the four credentials in the encrypted `server_providers.credentials`, and per server `provider_data` (plan, region, period, secret ID, instance ID, and whether an existing instance was reused) and `ip`. The OAuth token sits in Vito's cache for slightly less than its lifetime. Losing the cache only costs a new token.

## Security and access

Vito decides who can connect providers and create or delete servers. The plugin never logs or returns credentials or tokens: its exception messages are built from Contabo's error text and status codes only. The server's private key never leaves Vito; only the public key is uploaded.

## Integrations

Contabo is the only integration: `auth.contabo.com` for the OAuth `password` grant, and `api.contabo.com/v1` for secrets, images, instances, power actions and cancellation. Every call goes through `ContaboClient`, which adds a fresh `x-request-id` (Contabo requires one per request) and an `x-trace-id` per Vito server.

## Cross-cutting

- **Errors.** The client throws `ContaboApiException`. The provider turns it into Vito's `CouldNotConnectToProvider` (connect) or `ServerProviderError` (create, wait), which Vito shows in the form or the server log.
- **Retries.** Up to three, on HTTP 429 and connection errors, and only for calls that can be repeated safely. A 401 renews the token once.
- **Configuration.** None of its own. Timeout, forms and operating systems are fixed at registration; products and regions are in `Support/Catalog.php`.

## Decisions and constraints

- **No Composer dependencies.** Vito does not install a plugin's dependencies, so the plugin uses only what Vito ships.
- **An order or a reinstall is never retried.** Repeating it could open a second contract or erase a disk twice. A lost order response is resolved by looking the instance up by its display name.
- **The instance ID is stored last in `create()`.** Vito calls `delete()` whenever `create()` fails, and `delete()` cancels whatever instance is stored.
- **`delete()` never throws.** A Contabo outage must not keep a server in Vito.
- **Static regions and products.** The API has no product catalogue, and instance creation accepts a fixed set of regions.
- **Reusing an instance is the recovery path.** Vito cannot retry an installation, and a Contabo contract cannot be ended early.
