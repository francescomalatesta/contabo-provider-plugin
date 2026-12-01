# Architecture

## Overview

The plugin is PHP code that Vito extracts into `app/Vito/Plugins/Francescomalatesta/ContaboProviderPlugin` and autoloads under `App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin`. It runs inside Vito's processes: the web request that saves a provider or creates a server, and the `ssh` queue worker that installs it. It has no process, store or route of its own.

## Components

- **provider** (`Plugin.php`, `Contabo.php`): `Plugin::boot()` registers the provider with Vito; `Contabo` implements Vito's `ServerProvider` contract. Depends on api-client and catalog.
- **api-client** (`Api/`): the only code that talks to Contabo. Depends on Laravel's HTTP client and cache.
- **catalog** (`Support/Catalog.php`): static data and pure functions. No dependencies beyond Vito's `OperatingSystem` enum.

## Data

- Credentials live in Vito's `server_providers.credentials` (encrypted by Vito): `client_id`, `client_secret`, `api_user`, `api_password`.
- Per server, `servers.provider_data` holds `plan`, `region`, `period`, `ssh_secret_id`, `contabo_id`, and for a reused instance `existing_instance_id` and `adopted`. `servers.ip` is filled when Contabo assigns the IP.
- The OAuth token is cached in Vito's cache under `contabo-token:<sha256 of the credentials>`.

## Integrations

Contabo: `auth.contabo.com` for the token, `api.contabo.com` v1 for secrets, images, instances, power actions and cancellation. All wrapped in `Api/ContaboClient.php`.

## Cross-cutting

- Errors: the client throws `ContaboApiException` with a message safe to show (never credentials); `Contabo` turns it into Vito's `CouldNotConnectToProvider` or `ServerProviderError`, which Vito shows in the form or in the server log. `delete()` never throws and logs warnings instead.
- Retries: only calls that are safe to repeat; never ordering or reinstalling (see `docs/work/2026-12-01-contabo-provider/decisions.md`, D4).
- Configuration: none of its own; the provisioning timeout (1,800 s) is set at registration.

## Running locally

See the README, Development section.
