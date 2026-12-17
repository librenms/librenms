<?php

declare(strict_types=1);

namespace LibreNMS\Exceptions;

/**
 * The agent did not answer or rejected the request
 */
class SnmpConnectionException extends DataSourceUnavailable
{
}
