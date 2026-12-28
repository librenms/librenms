<?php

declare(strict_types=1);

namespace LibreNMS\Exceptions;

use RuntimeException;

/**
 * A polling method data source could not read the device, or read only part of its data.
 * Modules keep the existing data of the source.
 */
class DataSourceUnavailable extends RuntimeException
{
}
