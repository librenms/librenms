<?php

namespace LibreNMS\RRD;

use App\Facades\LibrenmsConfig;
use Closure;
use Illuminate\Support\Str;
use LibreNMS\Exceptions\RrdException;
use LibreNMS\Exceptions\RrdExecutableNotFoundException;
use LibreNMS\Util\Binaries;
use Psr\Log\LoggerInterface;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

class RrdProcess
{
    const COMMAND_COMPLETE = 'OK u:';

    private readonly string $rrd_dir;
    private InputStream $input;

    private ?Process $process = null;
    private Closure $processFactory;
    private float $lastUsed = 0;
    private bool $startedInRrdDir = true;

    public function __construct(private readonly LoggerInterface $logger, Binaries $binaries, private readonly int $timeout = 300, ?Closure $processFactory = null, ?string $timezone = null, bool $allowMissingRrdDir = false)
    {
        $this->rrd_dir = Str::finish(LibrenmsConfig::get('rrd_dir', LibrenmsConfig::get('install_dir') . '/rrd'), '/');
        // set up process factory
        if (! $processFactory instanceof \Closure) {
            $command = [$binaries->path('rrdtool'), '-'];
            $env = ['LC_ALL' => 'C']; // force english/standard output
            if (LibrenmsConfig::get('rrdcached', '')) {
                $env['RRDCACHED_ADDRESS'] = LibrenmsConfig::get('rrdcached', '');
            }
            if ($timezone) {
                $env['TZ'] = $timezone;
            }
            $this->processFactory = function () use ($command, $env, $allowMissingRrdDir): Process {
                $this->startedInRrdDir = ! $allowMissingRrdDir || is_dir($this->rrd_dir);

                return new Process(
                    command: $command,
                    cwd: $this->startedInRrdDir ? $this->rrd_dir : '/',
                    env: $env,
                );
            };
        } else {
            $this->processFactory = $processFactory;
        }
    }

    public function start(): void
    {
        // the idle timeout counts time between commands, so replace a process that sat idle
        // for half of it to leave the next command enough time before it is killed
        if ($this->process?->isRunning() && microtime(true) - $this->lastUsed > $this->timeout / 2) {
            $this->stop();
        }

        if ($this->process?->isRunning() && ! $this->startedInRrdDir && is_dir($this->rrd_dir)) {
            $this->stop();
        }

        if (! $this->process instanceof Process || ! $this->process->isRunning()) {
            // fresh input so nothing left unread by a stopped process (like quit) reaches the new one
            $this->input = new InputStream();
            $this->process = ($this->processFactory)();
            $this->process->setInput($this->input);
            $this->process->setTimeout($this->timeout);
            $this->process->setIdleTimeout($this->timeout);
            $this->process->start();
            $this->lastUsed = microtime(true);
        }
    }

    public function stop(): void
    {
        if ($this->process instanceof Process) {
            $this->input->write("quit\n");
            $this->process->stop();
            $this->process = null;
        }
    }

    /**
     * @throws RrdException
     */
    public function run(string $command, string $waitFor = self::COMMAND_COMPLETE): string
    {
        $this->runAsync($command);

        $this->process->waitUntil(function ($type, $buffer) use ($waitFor): bool {
            if ($type === Process::ERR) {
                if (str_contains($buffer, 'rrdtool: not found')) {
                    throw new RrdExecutableNotFoundException(trim($buffer));
                }

                if (str_contains($buffer, 'ERROR: ')) {
                    throw RrdException::parse($buffer);
                }

                if (trim($buffer) !== '') {
                    $this->logger->warning('RRDtool stderr: ' . trim($buffer));
                }

                return false;
            }

            if (str_contains($buffer, 'ERROR: ')) {
                throw RrdException::parse($buffer);
            }

            return str_contains($buffer, $waitFor);
        });

        $output = $this->process->getOutput();

        if ($waitFor === self::COMMAND_COMPLETE) {
            $output = substr($output, 0, strrpos($output, $waitFor)); // remove OK line
        }

        return rtrim($output);
    }

    private function runAsync(string $command): void
    {
        $this->start();

        $this->logger->debug("RRD[%g$command%n]", ['color' => true]);
        $this->process->clearOutput();
        $this->input->write("$command\n");
        $this->lastUsed = microtime(true);
    }

    public function __destruct()
    {
        $this->stop();
    }
}
