<?php

namespace App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin\Support;

/**
 * The cloud-init user data sent with every new or reinstalled Contabo VPS.
 *
 * Right after the first boot, Ubuntu and Debian run their daily apt jobs (the image is weeks old,
 * so the timers catch up at once). Those jobs hold the apt locks while Vito runs `apt-get upgrade`,
 * which then fails with "Could not get lock /var/cache/apt/archives/lock". The script below runs
 * inside cloud-init, which Vito waits for before provisioning:
 *
 *  1. it pauses the apt timers so that no new apt job starts during Vito's installation;
 *  2. it waits for any apt job already running to finish;
 *  3. it installs psmisc when `fuser` is missing, which Vito uses to wait for apt locks;
 *  4. it schedules the timers to start again after two hours, so automatic security updates go on.
 *
 * Every step tolerates failure: a problem here must never stop the VPS from booting.
 */
final class CloudInit
{
    public const SCRIPT_PATH = '/usr/local/sbin/vito-quiet-apt';

    public const RESUME_AFTER = '2h';

    /**
     * Seconds to wait for apt jobs already running. Vito gives cloud-init 300 seconds to finish
     * (wait-for-boot) and then waits up to 300 more for the apt locks with fuser, so this stays
     * well under 300 and leaves room for installing psmisc.
     */
    public const MAX_WAIT_SECONDS = 210;

    public static function userData(): string
    {
        $script = self::indent(self::script(), 6);
        $path = self::SCRIPT_PATH;

        return <<<YAML
        #cloud-config
        write_files:
          - path: {$path}
            permissions: '0755'
            owner: root:root
            content: |
        {$script}
        runcmd:
          - [{$path}]

        YAML;
    }

    public static function script(): string
    {
        $maxRounds = intdiv(self::MAX_WAIT_SECONDS, 5);
        $resumeAfter = self::RESUME_AFTER;

        return <<<SH
        #!/bin/sh
        # Installed by the Contabo provider plugin for VitoDeploy: keeps apt free while Vito provisions this server.
        timers="apt-daily.timer apt-daily-upgrade.timer"

        systemctl stop \$timers 2>/dev/null || true

        rounds=0
        while systemctl is-active --quiet apt-daily.service apt-daily-upgrade.service 2>/dev/null \\
            || pgrep -x 'apt|apt-get|dpkg' >/dev/null 2>&1; do
            if [ "\$rounds" -ge {$maxRounds} ]; then
                echo "vito-quiet-apt: apt is still busy, giving up waiting" >&2
                break
            fi
            rounds=\$((rounds + 1))
            sleep 5
        done

        if ! command -v fuser >/dev/null 2>&1; then
            DEBIAN_FRONTEND=noninteractive apt-get -qq update >/dev/null 2>&1 || true
            DEBIAN_FRONTEND=noninteractive apt-get -qq install -y psmisc >/dev/null 2>&1 || true
        fi

        systemd-run --unit=vito-resume-apt-timers --on-active={$resumeAfter} systemctl start \$timers >/dev/null 2>&1 || true
        exit 0

        SH;
    }

    private static function indent(string $text, int $spaces): string
    {
        $pad = str_repeat(' ', $spaces);

        return implode("\n", array_map(
            fn (string $line): string => $line === '' ? '' : $pad.$line,
            explode("\n", rtrim($text, "\n")),
        ));
    }
}
