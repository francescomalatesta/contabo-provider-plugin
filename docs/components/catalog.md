---
covers:
  - Support/
---
# Catalog

## Purpose

Static Contabo data the API does not expose: the nine regions instance creation accepts, the documented product IDs with labels, contract periods, and the rules that pick a standard image for a Vito operating system.

## Entry points

`Support/Catalog.php`: `regions()`, `products()`, `plans()`, `imageIdFor()`, `PERIODS`, `DEFAULT_PERIOD`.

## Invariants and pitfalls

- Update `products()` when Contabo changes its product IDs; the list comes from the API reference of `POST /v1/compute/instances`.
- `imageIdFor()` only considers standard Linux images without GPU whose name or description contains the distribution, then matches the version as a whole number in name, description, then version. Check it against a real account with `scripts/probe.php`.

## Testing

`tests/Unit/CatalogTest.php`.
