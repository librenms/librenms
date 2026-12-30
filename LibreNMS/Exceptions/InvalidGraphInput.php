<?php

declare(strict_types=1);

namespace LibreNMS\Exceptions;

/**
 * The graph input failed the graph's validation rules
 */
class InvalidGraphInput extends GraphException
{
    public function __construct(string $message)
    {
        parent::__construct($message, 'Invalid Input');
    }

    public function httpStatus(): int
    {
        return 422;
    }
}
