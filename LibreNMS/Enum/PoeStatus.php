<?php

namespace LibreNMS\Enum;

/**
 * Power over Ethernet state of a port as the device reports it
 */
enum PoeStatus: string
{
    case Unknown = 'unknown';
    case Off = 'off';
    case On = 'on';
    case Starting = 'starting';
    case Disabled = 'disabled';
    case WaitingForLoad = 'waiting_for_load';
    case Test = 'test';
    case Passive24v = '24v';
    case Passive48v = '48v';
    case Passive24vh = '24vh';
    case Passive48vh = '48vh';
    case Overload = 'overload';
    case ShortCircuit = 'short_circuit';
    case Nonstandard = 'nonstandard';
    case VoltageHigh = 'voltage_high';
    case VoltageLow = 'voltage_low';
    case CurrentLow = 'current_low';
    case HardwareFault = 'hardware_fault';
    case Fault = 'fault';
    case OverTemperature = 'over_temperature';
    case PowerReset = 'power_reset';
    case ControllerError = 'controller_error';
    case ControllerUpgrade = 'controller_upgrade';
    case PoeInDetected = 'poe_in_detected';
    case NoValidPsu = 'no_valid_psu';
    case ControllerInit = 'controller_init';
    case LowVoltageTooLow = 'low_voltage_too_low';

    public function label(): string
    {
        return __('port.poe.states.' . $this->value);
    }

    /**
     * Whether this state means PoE is enabled on the port, null when it does not tell
     */
    public function impliesEnabled(): ?bool
    {
        return match ($this) {
            self::Disabled => false,
            self::On, self::Starting, self::WaitingForLoad, self::Passive24v, self::Passive48v, self::Passive24vh, self::Passive48vh => true,
            default => null,
        };
    }
}
