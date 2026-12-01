<?php

use App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin\Support\CloudInit;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

uses(TestCase::class);

test('the user data is a cloud-config that writes the script and runs it', function (): void {
    $userData = CloudInit::userData();

    expect($userData)->toStartWith("#cloud-config\n")
        ->toContain('  - path: '.CloudInit::SCRIPT_PATH."\n")
        ->toContain("    permissions: '0755'\n")
        ->toContain("runcmd:\n  - [".CloudInit::SCRIPT_PATH."]\n");

    // Every line of the script is indented under "content: |", as YAML block scalars require.
    $script = CloudInit::script();
    foreach (explode("\n", rtrim($script, "\n")) as $line) {
        expect($userData)->toContain($line === '' ? "\n\n" : '      '.$line."\n");
    }
});

test('the script pauses the apt timers, waits for apt, installs fuser and resumes the timers later', function (): void {
    $script = CloudInit::script();

    expect($script)->toStartWith("#!/bin/sh\n")
        ->toContain('systemctl stop $timers')
        ->toContain('systemctl is-active --quiet apt-daily.service apt-daily-upgrade.service')
        ->toContain("pgrep -x 'apt|apt-get|dpkg'")
        ->toContain('apt-get -qq install -y psmisc')
        ->toContain('--on-active='.CloudInit::RESUME_AFTER.' systemctl start $timers')
        ->toEndWith("exit 0\n")
        // The unattended-upgrades shutdown helper is always running and is named "unattended-upgr" too.
        ->not->toContain('unattended-upgr');
});

test('the script waits less than Vito waits for cloud-init', function (): void {
    expect(CloudInit::MAX_WAIT_SECONDS)->toBeLessThan(300);
});

test('the script is valid shell', function (): void {
    $path = storage_path('app/vito-quiet-apt-test.sh');
    File::put($path, CloudInit::script());

    $process = new Process(['sh', '-n', $path]);
    $process->run();
    File::delete($path);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
});

test('the readiness check waits for cloud-init, including a run that reports an earlier error', function (): void {
    $check = CloudInit::readinessCheck();

    expect($check)->toContain("cloud-init status --long 2>/dev/null | grep -Eq '^(status|extended_status): .*running'")
        ->toContain('fuser /var/lib/dpkg/lock-frontend /var/lib/dpkg/lock /var/lib/apt/lists/lock /var/cache/apt/archives/lock')
        ->toContain("pgrep -x 'apt|apt-get|dpkg'")
        ->toEndWith('echo "'.CloudInit::READY.'"');
});

test('the readiness check answers busy or ready as expected', function (string $cloudInit, bool $aptBusy, string $expected): void {
    // Run the real check with stub commands in front of PATH, under "set -e" as Vito runs it.
    $bin = storage_path('app/readiness-bin');
    File::ensureDirectoryExists($bin);
    File::put($bin.'/cloud-init', "#!/bin/sh\nprintf '%s' ".escapeshellarg($cloudInit)."\nexit 2\n");
    File::put($bin.'/fuser', "#!/bin/sh\nexit ".($aptBusy ? '0' : '1')."\n");
    File::put($bin.'/pgrep', "#!/bin/sh\nexit 1\n");
    foreach (['cloud-init', 'fuser', 'pgrep'] as $stub) {
        chmod($bin.'/'.$stub, 0755);
    }

    $process = new Process(['sh', '-c', 'set -e; '.CloudInit::readinessCheck()], null, ['PATH' => $bin.':'.getenv('PATH')]);
    $process->run();
    File::deleteDirectory($bin);

    expect($process->getExitCode())->toBe(0)
        ->and(trim($process->getOutput()))->toBe($expected);
})->with([
    'cloud-init running' => ["status: running\nextended_status: running\n", false, CloudInit::BUSY.' cloud-init'],
    'cloud-init running after an earlier error' => ["status: error\nextended_status: error - running\n", false, CloudInit::BUSY.' cloud-init'],
    'cloud-init done, apt locked' => ["status: done\nextended_status: done\n", true, CloudInit::BUSY.' apt'],
    'cloud-init done with errors, apt free' => ["status: error\nextended_status: error - done\n", false, CloudInit::READY],
    'cloud-init done, apt free' => ["status: done\nextended_status: done\n", false, CloudInit::READY],
]);

test('new VPS accept SSH logins with keys only', function (): void {
    $userData = CloudInit::userData();

    expect($userData)->toContain('  - path: '.CloudInit::SSH_DROP_IN."\n")
        ->toContain("    permissions: '0644'\n")
        ->toContain("      PasswordAuthentication no\n")
        ->and(CloudInit::SSH_DROP_IN)->toStartWith('/etc/ssh/sshd_config.d/00-');

    // Any other option could be unknown to an older OpenSSH, which would then refuse to start.
    $options = collect(explode("\n", CloudInit::sshConfig()))
        ->map(fn (string $line): string => trim($line))
        ->reject(fn (string $line): bool => $line === '' || str_starts_with($line, '#'))
        ->values()
        ->all();
    expect($options)->toBe(['PasswordAuthentication no']);
});

test('the script reloads sshd only with a valid configuration and drops the file otherwise', function (): void {
    expect(CloudInit::script())
        ->toContain('if sshd -t >/dev/null 2>&1; then')
        ->toContain('systemctl try-reload-or-restart ssh.service sshd.service')
        ->toContain('rm -f '.CloudInit::SSH_DROP_IN);
});
