<?php

declare(strict_types=1);

namespace LibreNMS\Polling\Secrets\Data;

interface SecretData
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(): array;
}
