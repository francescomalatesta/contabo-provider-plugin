# Contabo provider for VitoDeploy

A [VitoDeploy](https://vitodeploy.com) 4.x plugin that adds **Contabo** as a server provider. Vito can then order a Contabo VPS, wait for it, install it like any other server, and cancel it when you delete the server.

## What is different about Contabo

Contabo is not billed by the hour like Hetzner or Vultr. Read this before ordering:

- **Every new VPS is a contract** of 1, 12 or 24 months, chosen in the Create server form ("Contract period").
- **Deleting cannot end a contract early.** When you delete a server in Vito with "delete from provider", the plugin powers the VPS off and asks Contabo to cancel it. The contract still runs to the end of its current term and is billed until then. Contabo does not end contracts early, and its support cannot either.
- **Activation can be slow.** A VPS is usually running in a few minutes, then Contabo's first-boot setup upgrades every package, which can take more than ten. Vito waits up to 30 minutes, until that setup has finished and apt is free. If Contabo needs a manual step (account verification, pending payment, manual provisioning), the installation fails right away and the server log says why.
- **SSH logins use keys only.** From its first boot, every VPS ordered or reinstalled by the plugin refuses password logins over SSH (`/etc/ssh/sshd_config.d/00-vito-contabo.conf`). Vito and anyone with a key added to the server are not affected, and the Contabo VNC console still accepts the root password. To allow SSH passwords again, delete that file and run `systemctl reload ssh`: Vito's "enable password authentication" action edits only `/etc/ssh/sshd_config`, which this file overrides.
- **You can reuse a VPS you already pay for.** Put its instance ID in "Existing Contabo instance ID" and the plugin reinstalls it with the chosen operating system, instead of ordering a new one. **Everything on its disk is erased.**

## Install

1. In Vito, go to **Admin › Plugins**, find "contabo-provider-plugin" in the **Community** tab and install it. You can also install it from its GitHub URL, `https://github.com/francescomalatesta/contabo-provider-plugin`.
2. In the **Installed** tab, open the plugin's menu and choose **Enable**.

Requires VitoDeploy 4.x. The plugin is tested against Vito `4.x` at commit `c8de1e5`.

## Connect your Contabo account

In **Settings › Server Providers**, add a provider, choose **Contabo** and fill in the four API credentials. You find them in the Contabo Customer Control Panel, under **Account › Security & Access** ([Contabo's guide](https://help.contabo.com/support/solutions/articles/103000270527-how-can-i-access-the-contabo-api-)):

| Field | Where it comes from |
|---|---|
| Client ID | "Client ID" under Security & Access |
| Client Secret | "Client Secret" under Security & Access |
| API User | your Contabo login email |
| API Password | not your login password: click **Send Link** under Security & Access and set it from the email Contabo sends. Contabo never shows it again, so set a new one if you forget it |

Vito checks them against the API before saving and stores them encrypted.

## Create a server

Choose the Contabo provider, then pick the options below. The "Check prices" link right under the plan opens Contabo's price list, since the API returns no prices.

- **Region**: EU, UK, US Central, US East, US West, Singapore, Japan, India or Australia.
- **Plan**: Cloud VPS, Cloud VPS Plus, VPS Storage and VDS products, listed by Contabo product ID (for example `V153`, Cloud VPS 4). The API has no catalogue, so prices are not shown and every plan is offered in every region. If a product is not sold in a region, Contabo's error appears in the form.
- **Operating system**: Ubuntu 20.04–26.04 or Debian 12–13, if Contabo offers it as a standard image.
- **Contract period (months)**: 1, 12 or 24. If you leave it unchanged, it is 1.
- **Existing Contabo instance ID** (optional): reinstall that instance instead of ordering one. Region, plan and contract are those of the instance; the region and plan you picked are ignored.

The plugin uploads the server's SSH key to Contabo as a secret named `vito-server-<id>`, orders the VPS with `root` as its login user, and names it `vito-<id>-<server name>`.

## If an installation fails

Vito has no "retry installation". To avoid paying for a second contract:

1. Fix the cause in the Contabo Customer Control Panel, and wait until the VPS is running.
2. Delete the server in Vito **without** "delete from provider".
3. Create it again with **Existing Contabo instance ID** set to the instance ID shown in the error.

## Development

The plugin runs inside Vito, so its checks run in a Vito checkout, kept in the git-ignored `.vito/`. You need PHP 8.4 with the `intl`, `zip`, `ftp` and `pdo_sqlite` extensions, Composer, git and `ssh-keygen`.

```bash
scripts/setup.sh
```

```bash
scripts/test.sh
```

```bash
scripts/lint.sh
```

- `scripts/setup.sh` clones Vito at the commit pinned in `scripts/env.sh`, installs its dependencies and copies the plugin into `app/Vito/Plugins/Francescomalatesta/ContaboProviderPlugin`.
- `scripts/test.sh` runs the Pest tests. They use Vito's SQLite test database and fake every Contabo call, so they never touch a real account or a development database. Arguments go to Pest, for example `--filter=delete`.
- `scripts/lint.sh` runs Pint and PHPStan with Vito's configuration. `--fix` applies Pint's fixes to this repository.
- `scripts/release-check.sh` builds the archive GitHub serves for a release and installs it with Vito's plugin actions.

Without PHP 8.4 on your machine, set `PHP_RUN` to a command prefix that runs PHP 8.4 in the Vito checkout, for example a Docker image that also has `ssh-keygen` (see `scripts/env.sh`).

To work on the plugin in a running Vito, put the repository in `app/Vito/Plugins/Francescomalatesta/ContaboProviderPlugin` of that Vito and install it from the **Discover** tab.

## Releases

Releases are automatic. Describe every change that matters to users under `## [Unreleased]` in `CHANGELOG.md`, in the [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) sections. When CI passes on `main`, the `release` workflow picks the next version from those sections, moves the entries into a dated version section, commits it, then creates the tag and the GitHub release. Vito installs from that release.

| Under `[Unreleased]` | Next version from 1.0.0 on | Before 1.0.0 |
|---|---|---|
| `### Removed`, or an entry starting with `**BREAKING**` | major | minor |
| `### Added`, `### Changed` or `### Deprecated` | minor | minor |
| only `### Fixed` and/or `### Security` | patch | patch |
| nothing | no release | no release |

To force a bump, for example to publish 1.0.0, run the `release` workflow by hand from the Actions tab and choose `major`, `minor` or `patch`. Changes to tests, scripts or docs need no changelog entry and make no release.

## Checking a real account

`scripts/probe.php` reads facts from a real Contabo account and changes nothing: token lifetime, standard image names and the image each Vito OS resolves to, region slugs, the format of an error, and your instances with their IDs. Run it in a Vito instance where the plugin is installed and a Contabo provider is connected:

```bash
php artisan tinker --execute="require '/path/to/contabo-provider-plugin/scripts/probe.php';"
```

### First real test

1. Run the probe. Every Vito OS should resolve to an image, and the region slugs should be offered.
2. Reinstall an idle VPS with "Existing Contabo instance ID". If you have none, order the smallest plan for 1 month.
3. Check that the server becomes ready in Vito, and note how long Contabo took.
4. Delete it with "delete from provider" and check the termination date in the Customer Control Panel.

## License

[GNU Affero General Public License v3.0](LICENSE), the same licence as VitoDeploy.
