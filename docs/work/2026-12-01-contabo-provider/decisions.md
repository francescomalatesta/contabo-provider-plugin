# Decisions

## D1 Plugin code is plain PHP inside Vito, with no Composer package of its own

Vito installs a plugin by extracting the GitHub release zip into `app/Vito/Plugins/<PsrUser>/<PsrRepo>` and autoloading it through its own `App\` namespace; it never runs Composer for a plugin. The namespace is therefore `App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin`, and the plugin depends only on what Vito ships.

Rejected: a Composer package with its own dependencies (for example a generated Contabo SDK). Vito would not install its dependencies.

## D2 Catalogue and regions are PHP data, not a Laravel config file

A plugin's `config/` directory is not loaded by Vito. Plans, regions and image matching rules live in `Support/Catalog.php`.

Rejected: `config/contabo.php` merged from `boot()` — it works, but adds a load step for data that never changes at runtime and that users cannot override anyway.

## D3 Regions are static

`POST /v1/compute/instances` accepts a closed enum of nine regions. `/v1/data-centers` returns data centers with a `regionSlug` that is expected, but not documented, to match that enum. A static list removes one API call from the form and the risk of offering a slug that instance creation rejects.

Rejected: building `regions()` from `/v1/data-centers`, as the feasibility note suggested.

## D4 Instance creation is never retried automatically

`POST /v1/compute/instances` opens a paid contract and is not idempotent; `PUT /v1/compute/instances/{id}` erases a disk. Neither is retried. Retries on 429 and connection errors apply to the calls that are safe to repeat: reads, deletes, stop, cancellation, and secret creation (a duplicate secret is harmless). A connection error on creation is resolved by looking the instance up by its unique `displayName` (spec R6, step 7).

Applied after approval: R3 said "read and delete calls" while this decision listed secret creation too; R3 now states the rule above, which also covers stop and cancellation (G1 spec+plan, clarification, no behaviour a user sees).

Rejected: the generic "retry 429 up to 3 times" for every call, from the feasibility note — a retried order could create two contracts.

## D5 Token cache key is a hash of the credentials

`connect()` runs before the provider record exists, so a key based on the provider ID does not exist yet there. A SHA-256 of all four credentials works in both cases and changes automatically when credentials change.

Rejected: `contabo-token:{serverProvider->id}` from the feasibility note.

## D6 `period` defaults to 1 on the server side

Vito's dynamic select displays its `default` but does not always submit it (the value is only set on change). `data()` stores 1 when `period` is missing, and the select options are the strings `1`, `12`, `24`, shown as they are (the select renders option values, not labels).

## D7 Tests run inside a pinned Vito checkout, on Vito's own test case

The plugin cannot be tested alone: it extends Vito classes and its feature tests drive Vito's routes and jobs. `scripts/setup.sh` clones Vito `4.x` at a pinned commit into the git-ignored `.vito/` and links the plugin into it; tests extend `Tests\TestCase` and use `Http::fake()`.

Vito requires PHP ^8.4. Where only PHP 8.3 is available (this cloud session), dependencies are installed with `--ignore-platform-req=php`: the only 8.4-only function found in Vito's `app/` is `array_find`, which `symfony/polyfill-php84` provides; the walking skeleton confirms that the suite runs this way, otherwise tests run in a PHP 8.4 container. CI runs on real PHP 8.4 either way.

Rejected: a stub of Vito's classes inside the plugin — it would test against a copy of the contract instead of the real one, and could not cover the journeys.

## D8 Recovery from a failed installation goes through "existing instance"

Vito has no "retry installation". Instead of keeping a Contabo-specific retry, the plugin relies on spec R10: delete the Vito server without deleting from the provider, then create it again with the instance ID. Terminal statuses in `isRunning()` say so in their message.

## D9 PHP 8.4 runner for this session

Vito's test dependencies (PHPUnit 13) use PHP 8.4 syntax, so PHP 8.3 with `--ignore-platform-req=php` installs Vito but cannot run its tests (D7's first option failed). The scripts take a `PHP_RUN` prefix that runs PHP commands elsewhere; in this session it is a local `php:8.4-cli` image with `ssh-keygen` added (Vito creates server keys with it). Locally with PHP 8.4, and in CI, `PHP_RUN` stays empty.

## D10 Slices T1–T7 implemented together

The provider class was written in one pass because its methods share helpers and `provider_data` keys; tests were written per slice and the whole set was verified together (76 tests). Review ran as one explicit pass against R1–R10 instead of one review per task.
