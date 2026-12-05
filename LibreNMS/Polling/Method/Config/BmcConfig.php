<?php

namespace LibreNMS\Polling\Method\Config;

/**
 * The SNMP settings and credentials for the BMC or iDRAC, queried at its own address.
 */
readonly class BmcConfig extends SnmpConfig
{
    public function __construct(
        public readonly string $hostname,
        string $version,
        ?string $community,
        ?string $authname,
        ?string $authpass,
        ?string $authlevel,
        ?string $authalgo,
        ?string $cryptopass,
        ?string $cryptoalgo,
        string $transport,
        int $port,
        ?string $context,
        int|float $timeout,
        int $retries,
        int $maxRepeaters,
        int $maxOid,
        bool $bulk,
        string $portAssociationMode,
    ) {
        parent::__construct(
            version: $version,
            community: $community,
            authname: $authname,
            authpass: $authpass,
            authlevel: $authlevel,
            authalgo: $authalgo,
            cryptopass: $cryptopass,
            cryptoalgo: $cryptoalgo,
            transport: $transport,
            port: $port,
            context: $context,
            timeout: $timeout,
            retries: $retries,
            maxRepeaters: $maxRepeaters,
            maxOid: $maxOid,
            bulk: $bulk,
            portAssociationMode: $portAssociationMode,
        );
    }
}
