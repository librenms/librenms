<?php

/**
 * Git.php
 *
 * -Description-
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 *
 * @copyright  2019 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\Util;

use App\Facades\LibrenmsConfig;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Str;
use LibreNMS\Traits\RuntimeClassCache;
use Symfony\Component\Process\Process;

class Git
{
    use RuntimeClassCache;

    private readonly string|bool $install_dir;

    public function __construct(int $cache = 0)
    {
        $this->runtimeCacheExternalTTL = $cache;
        $this->install_dir = realpath(__DIR__ . '/../..');
    }

    public static function make(int $cache = 0): self
    {
        try {
            $git = app()->make('git'); // get the singleton
            $git->runtimeCacheExternalTTL = $cache;

            return $git;
        } catch (BindingResolutionException) {
            return new static($cache); // no container, just return a regular instance
        }
    }

    public function isAvailable(): bool
    {
        return $this->cacheGet('isAvailable', fn (): bool => $this->repoPresent() && $this->binaryExists());
    }

    public function repoPresent(): bool
    {
        return $this->cacheGet('repoPresent', fn (): bool => is_dir("$this->install_dir/.git"));
    }

    public function binaryExists(): bool
    {
        return $this->cacheGet('binaryExists', fn (): bool => $this->run('version', [])->isSuccessful());
    }

    public function tag(): string
    {
        return $this->cacheGet('tag', fn (): string => $this->isAvailable()
            ? rtrim($this->run('describe', ['--tags'])->getOutput())
            : '');
    }

    public function shortTag(): string
    {
        return $this->cacheGet('shortTag', fn (): string => $this->isAvailable()
            ? rtrim($this->run('describe', ['--tags', '--abbrev=0'])->getOutput())
            : '');
    }

    /**
     * Returns the commit hash of the local HEAD commit
     */
    public function commitHash(): string
    {
        return $this->headCommit()[0] ?? '';
    }

    /**
     * Get the date of the local HEAD commit
     */
    public function commitDate(): string
    {
        return $this->headCommit()[1] ?? '';
    }

    /**
     * Get the current branch
     */
    public function branch(): string
    {
        return $this->cacheGet('branch', fn (): string => $this->isAvailable()
            ? rtrim($this->run('rev-parse', ['--abbrev-ref', 'HEAD'])->getOutput())
            : '');
    }

    /**
     * Detect if there are local uncommitted changes.
     */
    public function hasChanges(): bool
    {
        return $this->cacheGet('hasChanges', fn (): bool => $this->isAvailable() && ! $this->run('diff-index', ['--quiet', 'HEAD'])->isSuccessful());
    }

    /**
     * Note: It assumes origin/master points to github.com/librenms/librenms for this to work.
     */
    public function isOfficialCommits(): bool
    {
        return $this->cacheGet('isOfficialCommits', function (): bool {
            if (! $this->isAvailable()) {
                return false;
            }

            $process = $this->run('log', ['--exit-code', '--max-count=1', '--oneline', 'origin/master..HEAD']);

            return $process->isSuccessful();
        });
    }

    /**
     * Get the url of the origin remote
     */
    public function remoteUrl(): string
    {
        return $this->cacheGet('remoteUrl', fn (): string => $this->isAvailable()
            ? rtrim($this->run('remote', ['get-url', 'origin'])->getOutput())
            : '');
    }

    public function message(): string
    {
        return $this->cacheGet('remoteUrl', fn (): string => $this->isAvailable()
            ? rtrim($this->run('log', ['--pretty=format:%s', '-n', '1'])->getOutput())
            : '');
    }

    public function log(int $lines = 10): string
    {
        return $this->cacheGet('changelog' . $lines, fn (): string => $this->isAvailable()
            ? rtrim($this->run('log', ['-' . $lines])->getOutput())
            : '');
    }

    /**
     * Fetches the remote commit hash from the github api if on the daily release channel
     */
    public function remoteHash(): string
    {
        return $this->remoteCommit()['sha'] ?? '';
    }

    /**
     * Fetches the remote commit from the github api if on the daily release channel
     */
    private function remoteCommit(): array
    {
        return $this->cacheGet('remoteCommit', function (): array {
            if ($this->isAvailable()) {
                try {
                    return (array) Http::client()->get(LibrenmsConfig::get('github_api') . 'commits/master')->json();
                } catch (ConnectionException) {
                }
            }

            return [];
        });
    }

    private function headCommit(): array
    {
        return $this->cacheGet('headCommit', function (): array {
            if (! $this->isAvailable()) {
                return [];
            }

            $version_process = $this->run('show', ['--quiet', '--pretty=%H|%ct']);

            // failed due to permissions issue
            if ($version_process->getExitCode() == 128 && Str::startsWith($version_process->getErrorOutput(), 'fatal: unsafe repository')) {
                $this->run('config', ['--global', '--add', 'safe.directory', $this->install_dir]); // try to fix
                $version_process = $this->run('show', ['--quiet', '--pretty=%H|%ct']); // and try again
            }

            return explode('|', rtrim($version_process->getOutput()));
        });
    }

    /**
     * @param  bool[]|string[]  $options
     */
    private function run(string $command, array $options): Process
    {
        $version_process = new Process(array_merge([resolve(Binaries::class)->path('git'), $command], $options), $this->install_dir);
        $version_process->run();

        return $version_process;
    }
}
