---
covers:
  - Plugin.php
  - Contabo.php
---
# Provider

## Purpose

Makes Contabo a server provider in Vito: the credentials form, the Create server fields, validation, ordering or reinstalling a VPS, waiting for it, and releasing it. It does not talk HTTP itself (api-client does) and holds no product data (catalog does).

## Entry points

- `Plugin::boot()`: `RegisterServerProvider` with the credentials form, the create form (`period`, `existing_instance_id`, a notice), default user `root`, every Vito OS, timeout 1,800 s.
- `Contabo`: `connect()`, `regions()`, `plans()`, `createRules()`, `data()`, `create()`, `isRunning()`, `delete()`.

## Key concepts

- **Order** vs **reuse**: without `existing_instance_id`, `create()` orders a VPS (`POST /v1/compute/instances`); with it, it reinstalls that instance (`PUT`) and marks it `adopted`.
- **Failed statuses** (`Contabo::FAILED_STATUSES`): statuses after which the VPS will not come up without someone acting; `isRunning()` throws on them with a recovery hint.

## Interactions

Called by Vito's `CreateServerProvider`, `CreateServer`, `InstallServer` and the `Server` model's `deleting` hook. Uses `ContaboClient` and `Catalog`.

## Invariants and pitfalls

- `create()` stores `ssh_secret_id` as soon as the secret exists and `contabo_id` as the last step: when `create()` throws, Vito deletes the server and calls `delete()`, which must only cancel an instance that is really bound to it.
- An order is never retried; a lost response is resolved by looking for the instance by `displayName` (`vito-<server id>-<name slug>`).
- `delete()` never throws: stop failures are logged, a cancel failure sends Vito's `FailedToDeleteServerFromProvider`.
- Vito's select sends no value until changed, so `data()` defaults `period` to 1.

## Testing

`tests/Feature/*` drive Vito's real routes and jobs with `Http::fake()`; run `scripts/test.sh`.
