# Spec — Contabo server provider plugin for VitoDeploy

Status: draft for G1 · Work directory: `docs/work/2026-12-01-contabo-provider/`

## 1. Goal and users

A VitoDeploy 4.x plugin that adds **Contabo** as a server provider, so that a Vito user can connect a Contabo API account, order a Contabo VPS from Vito's "Create server" form, have Vito provision it like a Hetzner or Vultr server, and release it from Vito when the server is deleted.

Users: the owner of a self-hosted Vito instance who rents VPS from Contabo. Today they add Contabo machines as "Custom" servers by hand.

## 2. Core user journeys

- **J1 Connect a Contabo account.** In Settings › Server Providers, the user picks "Contabo", enters Client ID, Client Secret, API User and API Password, and saves. Vito checks the credentials against the Contabo API and stores them encrypted.
- **J2 Order and provision a new VPS.** In Create server, the user picks the Contabo provider, a region, a plan, an operating system and a contract period, and submits. The plugin orders the VPS; Vito waits until it is running and reachable over SSH, then installs the selected services.
- **J3 Reuse a VPS the user already pays for.** Same form, with the number of an existing Contabo instance filled in: the plugin reinstalls that instance with the chosen OS and Vito's SSH key instead of ordering a new one. *(Scope to be confirmed at G1, see §9.)*
- **J4 Remove a server.** When the user deletes the server in Vito with "delete from provider", the plugin powers the VPS off, requests the cancellation of its contract, and removes the SSH key it uploaded.

## 3. Requirements and acceptance criteria

Modality: **must** is binding, **should** is expected unless a good reason is recorded in `decisions.md`, **may** is optional.

### R1 Registration (must)

The plugin registers a server provider `contabo`, labelled "Contabo", with SSH default user `root` for every OS, all the operating systems in `core.operating_systems` (Debian included), and a provisioning timeout of 900 s.

- AC1.1 With the plugin enabled, "Contabo" appears among the server providers and in the Create server form.
- AC1.2 Ubuntu and Debian releases supported by Vito are selectable for a Contabo server.
- AC1.3 `config('server-provider.providers.contabo.provision_timeout')` is 900.

### R2 Credentials (must)

The credentials form has four fields: Client ID (text), Client Secret (password), API User (text, the login email) and API Password (password). All are required. `connect()` obtains an OAuth token and makes one authenticated read call.

- AC2.1 Valid credentials are saved; Vito stores them encrypted (Vito's own `encrypted:array` cast).
- AC2.2 A rejected token request or a failing read call surfaces as `CouldNotConnectToProvider('Contabo')` and nothing is saved.
- AC2.3 Secrets never appear in logs or exception messages produced by the plugin.

### R3 Contabo API client (must)

All calls go through one client that:

- requests the token with the `password` grant at `https://auth.contabo.com/auth/realms/contabo/protocol/openid-connect/token`, and caches it for `expires_in − 30` seconds under a key derived from a hash of the credentials (so it also works in `connect()`, before the provider record exists);
- sends `Authorization: Bearer`, a fresh UUID v4 `x-request-id` on every request, and an `x-trace-id` that groups the calls made for one Vito server;
- on 401, drops the cached token, gets a new one and retries once;
- on 429 and on connection errors, retries the calls that are safe to repeat (reads, deletes, stop, cancellation and secret creation) up to 3 times with backoff; it **never automatically retries ordering (`POST /v1/compute/instances`) or reinstalling (`PUT /v1/compute/instances/{id}`)** (see R6);
- turns an error response into a short message: the `message` field of the JSON body when present, otherwise the status code and a truncated body.

- AC3.1 Two calls within the token lifetime request the token once.
- AC3.2 Every request carries a distinct, valid UUID v4 `x-request-id`.
- AC3.3 A 401 followed by success yields the successful result with exactly one token refresh.
- AC3.4 A 429 on a GET is retried; a 429 on instance creation is not.

### R4 Regions (must)

`regions()` returns the regions accepted by `POST /v1/compute/instances` as `slug => label`: `EU` European Union, `US-central` United States (Central), `US-east` United States (East), `US-west` United States (West), `SIN` Asia (Singapore), `UK` United Kingdom, `AUS` Asia (Australia), `JPN` Asia (Japan), `IND` Asia (India). The list is static (see D3).

- AC4.1 The region picker lists the nine regions with readable labels and submits the slug used by the Contabo API.

### R5 Plans and contract period (must)

`plans($region)` returns a static catalogue of the product IDs documented by the Contabo API, keyed by product ID, each `['label' => …, 'available' => true]`. The label names the product and its disk, for example "Cloud VPS 4 — 100 GB SSD (V153)". The catalogue lives in one PHP class of the plugin so that it can be updated in one place.

Initial catalogue (from the API reference of `POST /v1/compute/instances`): V153–V158 Cloud VPS 4/6/8/12/16/18 (SSD), V159–V164 Cloud VPS Plus 4/6/8/12/16/18 (NVMe), V93/V96/V99/V102/V105 VPS 10–50 Storage, V8/V9/V10/V11/V16 VDS S/M/L/XL/XXL.

The Create server form gains a "Contract period (months)" select with `1`, `12`, `24`, and a short notice that Contabo contracts run for at least the chosen period and that deleting the server cancels the contract at the end of it.

- AC5.1 The plan picker lists the catalogue for any region.
- AC5.2 `createRules()` requires `plan` and `region` (unless an existing instance is given, R10), requires `plan` to be in the catalogue and `region` to be one of the nine slugs, and accepts `period` only as 1, 12 or 24.
- AC5.3 A missing `period` is stored as 1 (Vito's select shows a default without always submitting it).
- AC5.4 `data()` stores `plan`, `region` and `period` in `provider_data`.

### R6 Ordering a new VPS (must)

`create()`:

1. generates the server key pair (inherited `generateKeyPair()`);
2. uploads the public key as a Contabo secret of type `ssh`, named `vito-server-{serverId}`, and stores its `secretId` in `provider_data.ssh_secret_id` immediately;
3. resolves the `imageId` of the chosen OS among the standard images (R7);
4. calls `POST /v1/compute/instances` once with `imageId`, `productId`, `region`, `period`, `sshKeys: [secretId]`, `defaultUser: root` and `displayName: vito-{serverId}-{server-name-slug}` (at most 255 characters);
5. on 201, stores `instanceId` in `provider_data.contabo_id` before anything else can fail; leaves `server->ip` empty;
6. on any non-201 response, throws `ServerProviderError` with Contabo's message, so that Vito shows it in the form;
7. on a connection error or timeout of that call, looks for an instance with that `displayName` before failing: if one exists, it adopts its ID as in step 5 instead of failing, so that a VPS created by a lost response is not left unbilled-but-unknown.

When `create()` throws, Vito deletes the server record, which calls `delete()`: the uploaded secret is removed, and an instance is cancelled only if its ID was stored.

- AC6.1 A successful order sends the documented body (`defaultUser` is `root`, `sshKeys` holds the integer `secretId`) and stores `ssh_secret_id`, `contabo_id`, `plan`, `region` and `period`.
- AC6.2 A 4xx from Contabo on instance creation shows its message in the form, and the secret is deleted.
- AC6.3 A connection error on instance creation followed by a matching instance in the list results in a server bound to that instance; without a match, the error is shown and the secret is deleted.

### R7 Operating system images (must)

The image for an OS is found by listing the standard images (`GET /v1/compute/images?standardImage=true`, all pages) and matching distribution and version (for example Ubuntu 24.04 for `ubuntu_24`, Debian 13 for `debian_13`) on the image name, falling back to description and version fields. Exact names are verified against the real API before release (see §8).

- AC7.1 For each Vito OS, a fixture of the image list resolves the expected `imageId`.
- AC7.2 An OS with no matching image fails `create()` with "Contabo does not offer <OS> as a standard image".

### R8 Waiting for the VPS (must)

`isRunning()` reads `GET /v1/compute/instances/{contabo_id}`:

- stores `ipConfig.v4.ip` in `server->ip` as soon as it is present;
- returns `true` only when `status` is `running` and the IP is known;
- returns `false` for `provisioning`, `installing`, `stopped`, `uninstalled`, `unknown`, `other`, `reset_password` and for transient HTTP failures;
- throws `ServerProviderError` naming the status and the instance's `errorMessage` for `error`, `product_not_available`, `verification_required`, `pending_payment`, `manual_provisioning` and `rescue`, so the installation fails at once with a clear reason instead of a generic SSH timeout after 900 s. The message tells the user how to recover without a second order (see R10).

- AC8.1 `provisioning` → `false`; `running` without IP → `false`; `running` with IP → `true` and IP saved.
- AC8.2 `verification_required` makes the installation fail with a message that contains the status.

### R9 Deleting (must)

`delete()`:

1. if `contabo_id` is set: requests `POST …/actions/stop`, then `POST …/cancel` without `cancelDate` (end of the current term); a failed cancellation sends Vito's `FailedToDeleteServerFromProvider` notification; a failed stop is logged and does not block the cancellation;
2. if `ssh_secret_id` is set: deletes the secret, ignoring a 404;
3. never throws: a provider failure must not block the deletion of the server in Vito.

- AC9.1 Deleting a server sends stop, cancel and secret deletion in this order.
- AC9.2 A failing cancel sends the notification and the server is still deleted.
- AC9.3 Deleting a server whose `create()` failed before ordering deletes only the secret.

### R10 Reusing an existing instance (should — scope to be confirmed at G1)

The Create server form gains an optional "Existing Contabo instance ID" field. When it is filled:

- `createRules()` checks that the instance exists in the account (`GET /v1/compute/instances/{id}`) and that no other Vito server is bound to it;
- `create()` reinstalls it with `PUT /v1/compute/instances/{id}` (`imageId`, `sshKeys`, `defaultUser: root`) instead of ordering one, and stores `contabo_id` and `adopted: true`; `region`, `plan` and `period` are taken from the instance and not ordered;
- the field description states that the disk of that instance will be **erased**;
- `delete()` treats an adopted instance like an ordered one (stop and cancel) only when the user asks for "delete from provider"; Vito already asks this at deletion.

- AC10.1 With an instance ID, no `POST /v1/compute/instances` is sent and a `PUT` with the chosen image is.
- AC10.2 An unknown instance ID, or one already bound to a Vito server, is a validation error on that field.

R10 is also the recovery path for a failed installation. Vito has no "retry installation": when Contabo activates a VPS too slowly or needs a manual step, the only way out in Vito is to delete the server and create it again. With R10 the user deletes it **without** "delete from provider" and creates it again with the instance ID, so the contract just ordered is reused instead of cancelled and ordered twice.

### R11 Distribution (must)

The plugin installs through Vito's plugin manager from the public GitHub repository: code under the namespace `App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin`, `Plugin.php` at the repository root, a published GitHub release, and the `vitodeploy-plugin` topic. The README explains installation, credentials, costs and behaviours specific to Contabo (contract periods, cancellation at the end of the term, activation times).

- AC11.1 Downloading the release zip and extracting it as Vito does yields a plugin that Vito discovers, installs and enables without errors.

## 4. Out of scope for the first version

- Dynamic plan catalogue and prices (the API has no catalogue endpoint).
- Private networks (`ProvidesPrivateNetworks`): Contabo private networking is a paid add-on per instance.
- Editing credentials in place (`HasEditableCredentials`): every field but the user name is a secret, and Vito's edit form must not hold secrets.
- Add-ons, licences, additional IPs, backups, custom images, firewalls, snapshots, upgrades and region changes.
- Windows images.
- Any change to Vito core, including its delete confirmation dialog.

## 5. Stack

- **PHP 8.4, Laravel 13, inside Vito 4.x.** The plugin is not a Composer package: Vito loads its classes through its own `App\` PSR-4 autoload, so the plugin can use only what Vito ships. Rationale: that is how Vito plugins work; anything else would not install.
- **Laravel HTTP client** (`Http` facade) for the API and **Laravel cache** for the token. Rationale: already in Vito, and `Http::fake()` makes every behaviour testable without the network.
- **Pest**, **Laravel Pint** and **Larastan** from Vito's own dev dependencies for tests, formatting and static analysis. Rationale: the plugin is checked with the same rules as Vito's own providers.

## 6. Architecture

```
Plugin.php                 boot(): RegisterServerProvider (forms, default user, OSes, timeout)
Contabo.php                extends AbstractProvider: the 13 contract methods (journeys J1–J4)
Api/ContaboClient.php      OAuth token cache, headers, retries, error messages, typed calls
Support/Catalog.php        regions, product catalogue, OS → image matching rules
tests/                     Pest tests, run inside a Vito checkout with Http::fake()
```

- `Contabo` owns Vito's lifecycle rules (what to store in `provider_data`, which statuses fail, what `delete()` tolerates). `ContaboClient` owns the HTTP protocol. `Catalog` is static data.
- `provider_data` keys: `plan`, `region`, `period`, `ssh_secret_id`, `contabo_id`, and `adopted` (R10).
- Credentials keys: `client_id`, `client_secret`, `api_user`, `api_password`.
- External integrations: `auth.contabo.com` (token) and `api.contabo.com` (`/v1/secrets`, `/v1/compute/images`, `/v1/compute/instances`, its `actions/stop` and `cancel`).

How Vito uses the contract, verified in the code at `c8de1e5`:

- `CreateServer` calls `data()` before saving, then `create()`; any exception deletes the server, which runs `delete()` (`deleteFromProvider` defaults to true), and shows the message on the `provider` field.
- `InstallServer` calls `isRunning()` every 10 s up to `provision_timeout`, then connects over SSH as `default_user` with the server key; an exception thrown by `isRunning()` fails `InstallJob` and lands in the server log. The `ssh` queue job timeout is 3,630 s, so 900 s of waiting leaves about 45 minutes for installing services.
- Regions are cached by Vito for 10 minutes; plans are not cached.

## 7. Quality baseline

- **Tests.** Pest tests under `tests/` of the plugin, run inside a Vito 4.x checkout where the plugin is linked at `app/Vito/Plugins/Francescomalatesta/ContaboProviderPlugin`. They use Vito's `Tests\TestCase` (SQLite database `database-test.sqlite`, separate from any development database) and `Http::fake()` for every Contabo call; no test reaches the network. Feature tests drive Vito's real routes (`server-providers` store, `servers.store`, server deletion, `InstallJob`) to cover J1, J2 and J4 end to end.
- **Format and analysis.** Vito's `pint` and `phpstan` (level 5) run on the plugin directory.
- **One command each:** `scripts/setup.sh` (clone Vito at a pinned ref into the git-ignored `.vito/`, install its dependencies, link the plugin), `scripts/test.sh` (tests), `scripts/lint.sh` (pint and phpstan).
- **CI:** a GitHub Actions workflow on PHP 8.4 runs setup, lint and tests on push and pull request.
- **Manual acceptance on a real account** (§8) is done by the user, because each order is billed.
- There is no UI of the plugin's own beyond Vito's dynamic forms, so there is no prototype phase and no E2E browser suite.

## 8. Facts to verify against the real API (user-run, before the first release)

1. `expires_in` of the token and behaviour after expiry.
2. The exact names of the standard images for Ubuntu 20.04–26.04 and Debian 12–13 (R7).
3. The format of an error body (assumed `{ "message": … }`, R3).
4. Whether cancelling without `cancelDate` schedules the end of the current term, and the `cancelDate` returned.
5. Whether `root` can log in with the secret's key right after activation (`defaultUser: root`).
6. Activation time on the user's account, to confirm the 900 s timeout.
7. Which products are orderable in which region (the catalogue is the same everywhere; an unavailable product fails with Contabo's message).

A `scripts/probe.php`, run with `php artisan tinker` on the user's Vito, prints facts 1–3 read-only; facts 4–7 come from the first real order or reinstall.

## 9. Open product decisions for G1

- **Q1 Reuse of an existing instance (R10)** in the first version: recommended, because it is the only way to recover from a failed installation without a second contract, and it lets the first real test run on a VPS already paid for.
- **Q2 Power off before cancelling (R9)**: recommended, because the VPS otherwise stays on and reachable until the end of the term, which can be 1, 12 or 24 months away.
