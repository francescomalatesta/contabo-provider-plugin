<?php

namespace App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin\tests\Support;

use App\Exceptions\SSHConnectionError;
use App\Facades\SSH;
use App\Support\Testing\SSHFake;
use App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin\Support\CloudInit;
use Illuminate\Contracts\View\View;

/**
 * Vito's SSH fake, with scripted answers to the provider's readiness check. Every other command
 * behaves as in SSHFake.
 */
class ScriptedSSH extends SSHFake
{
    public const UNREACHABLE = 'unreachable';

    public int $readinessChecks = 0;

    /**
     * @param  array<int, string>  $readiness  answers in order; the last one repeats
     */
    public function __construct(private array $readiness = [CloudInit::READY])
    {
        parent::__construct();
    }

    /**
     * @param  array<int, string>  $readiness
     */
    public static function install(array $readiness = [CloudInit::READY]): self
    {
        $fake = new self($readiness);
        SSH::swap($fake);

        return $fake;
    }

    public function exec(string|View $command, string $log = '', ?int $siteId = null, ?bool $stream = false, ?callable $streamCallback = null, int $timeout = 0): string
    {
        if (is_string($command) && $command === CloudInit::readinessCheck()) {
            $answer = $this->readiness[min($this->readinessChecks, count($this->readiness) - 1)];
            $this->readinessChecks++;

            if ($answer === self::UNREACHABLE) {
                throw new SSHConnectionError('Connection refused');
            }

            return $answer."\n";
        }

        return parent::exec($command, $log, $siteId, $stream, $streamCallback, $timeout);
    }
}
