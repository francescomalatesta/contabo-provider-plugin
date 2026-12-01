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
