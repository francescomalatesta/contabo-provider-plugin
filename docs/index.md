# Contabo provider plugin docs

A VitoDeploy 4.x plugin that adds Contabo as a server provider: connect an API account, order or reuse a VPS, wait for it, cancel it.

- [Architecture](architecture.md) — components, boundaries, main flows
- [Features](../FEATURES.md) and [architecture overview](../ARCHITECTURE.md) — for people: what the plugin does and how it works

## Components

| Component | Code | What it does |
|---|---|---|
| [provider](components/provider.md) | `Plugin.php`, `Contabo.php` | registration in Vito and the `ServerProvider` contract: forms, validation, create, wait, delete |
| [api-client](components/api-client.md) | `Api/` | OAuth token, request headers, retries and error messages for the Contabo API |
| [catalog](components/catalog.md) | `Support/` | regions, products, OS to image matching, and the cloud-init that keeps apt free during provisioning |
| [dev-tooling](components/dev-tooling.md) | `scripts/`, `tests/`, `.github/workflows/` | the Vito checkout the plugin is tested in, checks, release archive check, probe of a real account |

## Flows

| Flow | What it covers |
|---|---|
| [server-lifecycle](flows/server-lifecycle.md) | from the Create server form to a ready server, and its deletion, across Vito, the provider and Contabo |
