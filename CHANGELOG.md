# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

## [0.3.0] - 2026-12-01

### Added

- New and reinstalled Contabo VPS accept SSH logins with keys only, from their first boot, so they are never open to password guessing

## [0.2.2] - 2026-12-01

### Fixed

- Provisioning no longer times out on the apt lock while Contabo's first-boot setup upgrades the system: Vito starts only once that setup has finished and apt is free, and waits up to 30 minutes for it

## [0.2.1] - 2026-12-01

### Fixed

- Provisioning no longer stops at the upgrade step with "Could not get lock /var/cache/apt/archives/lock": a new or reinstalled VPS pauses its automatic apt jobs until Vito has installed it, and resumes them two hours later

## [0.2.0] - 2026-12-01

### Added

- A "Check prices" link under the plan in the Create server form, to Contabo's price list

### Fixed

- The link in the credentials help no longer runs into the sentence before it

## [0.1.1] - 2026-12-01

### Fixed

- The credentials form and the README point to Account › Security & Access in the Contabo Customer Control Panel, and explain that the API password is set from an email link

## [0.1.0] - 2026-12-01

### Added

- Contabo server provider for VitoDeploy 4.x, connected with the four Contabo API credentials
- Order a Contabo VPS from Vito's Create server form, with region, plan, operating system and a 1, 12 or 24 month contract
- Reuse an existing Contabo instance by reinstalling it, also to recover from a failed installation without a second contract
- Wait for Contabo to activate the VPS for up to 15 minutes, and fail at once with the reason when Contabo needs someone to act
- Power off and cancel the VPS at the end of its term when the server is deleted from the provider
