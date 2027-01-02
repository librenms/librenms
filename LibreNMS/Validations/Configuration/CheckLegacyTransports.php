<?php

declare(strict_types=1);

namespace LibreNMS\Validations\Configuration;

use LibreNMS\Alert\Transport;
use LibreNMS\Interfaces\Alert\AlertTransport;
use LibreNMS\Interfaces\Validation;
use LibreNMS\ValidationResult;

/**
 * LibreNMS transports all implement AlertTransport, so any legacy ones were added locally.
 */
readonly class CheckLegacyTransports implements Validation
{
    /** @var list<class-string<Transport>> */
    private array $classes;

    /**
     * @param  list<class-string<Transport>>|null  $classes  transport classes to check, defaults to the installed transports
     */
    public function __construct(?array $classes = null)
    {
        $this->classes = $classes ?? array_map(Transport::getClass(...), array_keys(Transport::list()));
    }

    /**
     * @inheritDoc
     */
    public function validate(): ValidationResult
    {
        return ValidationResult::warn(trans('validation.validations.configuration.CheckLegacyTransports.warn'), trans('validation.validations.configuration.CheckLegacyTransports.fix'))
            ->setList(trans('validation.validations.configuration.CheckLegacyTransports.list'), $this->legacyTransports());
    }

    /**
     * @inheritDoc
     */
    public function enabled(): bool
    {
        return $this->legacyTransports() !== [];
    }

    /**
     * @return list<class-string<Transport>>
     */
    private function legacyTransports(): array
    {
        return array_values(array_filter($this->classes, fn (string $class): bool => ! is_a($class, AlertTransport::class, true)));
    }
}
