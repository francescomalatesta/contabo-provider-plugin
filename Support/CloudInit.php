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
 * It also writes an sshd drop-in that turns password logins off (see sshConfig()), so the VPS is
 * never open to password guessing; the script checks it with `sshd -t` and removes it if rejected.
 *
 * Every step tolerates failure: a problem here must never stop the VPS from booting.
 */
final class CloudInit
{
    public const SCRIPT_PATH = '/usr/local/sbin/vito-quiet-apt';

    public const RESUME_AFTER = '2h';

    /**
     * sshd keeps the first value it reads and includes sshd_config.d/*.conf in name order before
     * its main file, so "00-" wins over cloud-init's own "50-cloud-init.conf".
     */
    public const SSH_DROP_IN = '/etc/ssh/sshd_config.d/00-vito-contabo.conf';

    /**
     * Seconds to wait for apt jobs already running. Vito gives cloud-init 300 seconds to finish
     * (wait-for-boot) and then waits up to 300 more for the apt locks with fuser, so this stays
     * well under 300 and leaves room for installing psmisc.
     */
    public const MAX_WAIT_SECONDS = 210;

    public const READY = 'VITO_CONTABO_READY';

    public const BUSY = 'VITO_CONTABO_BUSY';

    /**
     * Shell command run over SSH before the provider tells Vito the server is up. It prints READY
     * only when cloud-init has finished (Contabo's own cloud-config runs a full dist-upgrade on
     * first boot, which can take more than ten minutes) and nothing holds the apt locks.
     *
     * Vito's wait-for-boot only waits for cloud-init when `cloud-init status` says "running"; when
     * an earlier module failed it says "error" while cloud-init is still running, so this checks
     * the extended status too.
     */
    public static function readinessCheck(): string
    {
        $ready = self::READY;
        $busy = self::BUSY;

        return <<<SH
        if command -v cloud-init >/dev/null 2>&1 && cloud-init status --long 2>/dev/null | grep -Eq '^(status|extended_status): .*running'; then echo "{$busy} cloud-init"; exit 0; fi
        if command -v fuser >/dev/null 2>&1 && fuser /var/lib/dpkg/lock-frontend /var/lib/dpkg/lock /var/lib/apt/lists/lock /var/cache/apt/archives/lock >/dev/null 2>&1; then echo "{$busy} apt"; exit 0; fi
        if pgrep -x 'apt|apt-get|dpkg' >/dev/null 2>&1; then echo "{$busy} apt"; exit 0; fi
        echo "{$ready}"
        SH;
    }

    /**
     * Keys only for SSH logins. Only PasswordAuthentication: an option the installed OpenSSH does
     * not know would stop sshd from starting and lock everyone out.
     */
    public static function sshConfig(): string
    {
        return <<<'CONF'
        # Written by the Contabo provider plugin for VitoDeploy: SSH logins use keys only.
        # To allow passwords again, delete this file and run: systemctl reload ssh
        PasswordAuthentication no

        CONF;
    }

    public static function userData(): string
    {
        $script = self::indent(self::script(), 6);
        $path = self::SCRIPT_PATH;
        $sshConfig = self::indent(self::sshConfig(), 6);
        $sshDropIn = self::SSH_DROP_IN;

        return <<<YAML
        #cloud-config
        write_files:
          - path: {$path}
            permissions: '0755'
            owner: root:root
            content: |
        {$script}
          - path: {$sshDropIn}
            permissions: '0644'
            owner: root:root
            content: |
        {$sshConfig}
        runcmd:
          - [{$path}]

        YAML;
    }

    public static function script(): string
    {
        $maxRounds = intdiv(self::MAX_WAIT_SECONDS, 5);
        $sshDropIn = self::SSH_DROP_IN;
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

        # write_files runs before sshd starts; reload anyway in case it was already running.
        if [ -f {$sshDropIn} ] && command -v sshd >/dev/null 2>&1; then
            if sshd -t >/dev/null 2>&1; then
                systemctl try-reload-or-restart ssh.service sshd.service >/dev/null 2>&1 || true
            else
                echo "vito-quiet-apt: sshd rejects {$sshDropIn}, removing it" >&2
                rm -f {$sshDropIn}
            fi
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
