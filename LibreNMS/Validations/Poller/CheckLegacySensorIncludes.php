<?php

declare(strict_types=1);

/**
 * CheckLegacySensorIncludes.php
 *
 * Find legacy sensor discovery and polling includes, support for them will be removed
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
 * @copyright  2026 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\Validations\Poller;

use LibreNMS\Interfaces\Validation;
use LibreNMS\ValidationResult;

/**
 * LibreNMS no longer ships these includes, any that exist were added locally (see LegacySensorDiscovery, LegacySensorPolling)
 */
readonly class CheckLegacySensorIncludes implements Validation
{
    /** @var list<string> */
    private array $directories;

    /**
     * @param  list<string>|null  $directories
     */
    public function __construct(?array $directories = null)
    {
        $this->directories = $directories ?? [
            base_path('includes/discovery/sensors'),
            base_path('includes/polling/sensors'),
        ];
    }

    /**
     * @inheritDoc
     */
    public function validate(): ValidationResult
    {
        return ValidationResult::warn(trans('validation.validations.poller.CheckLegacySensorIncludes.warn'), trans('validation.validations.poller.CheckLegacySensorIncludes.fix'))
            ->setList('Files', $this->files());
    }

    /**
     * @inheritDoc
     */
    public function enabled(): bool
    {
        return $this->files() !== [];
    }

    /**
     * @return list<string>
     */
    private function files(): array
    {
        $files = [];
        foreach ($this->directories as $directory) {
            array_push($files, ...(glob("$directory/*/*.inc.php") ?: []));
        }

        sort($files);

        return $files;
    }
}
