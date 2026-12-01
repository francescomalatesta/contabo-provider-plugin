---
covers:
  - Api/
---
# API client

## Purpose

Wraps the Contabo API v1: OAuth token, headers, retries, error messages, and the typed calls the provider needs. Knows nothing about Vito servers.

## Entry points

`Api/ContaboClient.php` (`token()`, `instances()`, `instance()`, `createInstance()`, `reinstallInstance()`, `stopInstance()`, `cancelInstance()`, `createSshSecret()`, `deleteSecret()`, `standardImages()`), `Api/ContaboApiException.php`.

## Key concepts

- Token: `password` grant at `auth.contabo.com`, cached for `expires_in − 30` s under a hash of all four credentials; dropped and renewed once on a 401.
- Headers: a new UUID v4 `x-request-id` per request (required by Contabo), `x-trace-id` per Vito server.
- Retries: up to 3, on 429 (honouring `Retry-After`) and connection errors, only for `retry: true` calls.

## Interactions

Laravel `Http` and `Cache` facades; `Sleep` for backoff (faked in tests).

## Invariants and pitfalls

- `createInstance()` and `reinstallInstance()` pass `retry: false`; keep it that way.
- Exception messages must never contain credentials or tokens (tested).
- Contabo wraps every payload in `data` (an array, even for one item); `first()` and `data()` unwrap it.

## Testing

`tests/Unit/ContaboClientTest.php`.
