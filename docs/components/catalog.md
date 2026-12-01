---
covers:
  - Support/
---
# Catalog and cloud-init

## Purpose

Static Contabo data the API does not expose: the nine regions instance creation accepts, the documented product IDs with labels, contract periods, and the rules that pick a standard image for a Vito operating system.

## Entry points

- `Support/Catalog.php`: `regions()`, `products()`, `plans()`, `imageIdFor()`, `PERIODS`, `DEFAULT_PERIOD`.
- `Support/CloudInit.php`: the cloud-init user data sent with every order and reinstall. It pauses the apt timers, waits up to 210 s for running apt jobs, installs `psmisc` (for Vito's `fuser` lock wait) and resumes the timers after two hours, so that Vito's `apt-get upgrade` does not collide with the first-boot apt jobs. It also writes `/etc/ssh/sshd_config.d/00-vito-contabo.conf` (`PasswordAuthentication no`), which wins over cloud-init's `50-cloud-init.conf` because sshd keeps the first value it reads; the script validates it with `sshd -t` and removes it if sshd rejects it.

## Invariants and pitfalls

- Update `products()` when Contabo changes its product IDs; the list comes from the API reference of `POST /v1/compute/instances`.
- `imageIdFor()` only considers standard Linux images without GPU whose name or description contains the distribution, then matches the version as a whole number in name, description, then version. Check it against a real account with `scripts/probe.php`.

- `CloudInit::MAX_WAIT_SECONDS` must stay under 300: Vito gives cloud-init 300 s in wait-for-boot. The script must never fail the boot (every step ends in `|| true`) and must not match the always-running `unattended-upgrade-shutdown` process.
- The SSH drop-in must hold only options every supported OpenSSH knows: an unknown one stops sshd and locks everyone out, Vito included.
- Whether Contabo merges this user data with its own cloud-init (root SSH key) is to be confirmed on a real reinstall.

## Testing

`tests/Unit/CatalogTest.php`, `tests/Unit/CloudInitTest.php`.
