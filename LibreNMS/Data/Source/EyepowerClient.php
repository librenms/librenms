<?php

namespace LibreNMS\Data\Source;

use RuntimeException;

/**
 * @see https://www.eyepowerlimited.co.uk/wp-content/uploads/eyePower-Technical-Manual-V2.03.pdf#page=23
 */
final class EyepowerClient
{
    private const string DLE = "\x10";
    private const string START = "\x02";
    private const string END = "\x03";
    private const int MAX_FRAME_BYTES = 1024;

    /**
     * @return array{serial: string, sensors: array<string, array<string, array{string, int|float}>>}
     */
    public function read(string $hostname, int $port, int $timeout): array
    {
        $host = filter_var($hostname, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? "[$hostname]" : $hostname;
        $deadline = hrtime(true) + $timeout * 1_000_000_000;
        $socket = @stream_socket_client("tcp://$host:$port", $errno, $error, $timeout);
        if ($socket === false) {
            throw new RuntimeException("EyePower connection failed: $error");
        }

        try {
            $serial = strtoupper(bin2hex(substr($this->exchange($socket, "\xfa\x21", 6, $deadline), 2, 4)));
            $environment = $this->exchange($socket, "\xfa\x81\x01", 22, $deadline);
            $measurement = $this->exchange($socket, "\xfb\x41", 52, $deadline);
            $power = $this->exchange($socket, "\xfb\x42", 32, $deadline);
        } finally {
            fclose($socket);
        }

        $sensors = [
            'temperature' => [
                'internal' => ['Internal', $this->signedByte($environment[15])],
            ],
            'voltage' => [
                'main_12v' => ['Main 12V', ord($environment[6]) / 10],
                'input_main' => ['Main Input', $this->word($measurement, 2) / 10],
            ],
        ];

        $backupVoltage = $this->word($measurement, 4);
        if ($backupVoltage !== 0xffff) {
            $sensors['voltage']['input_backup'] = ['Backup Input', $backupVoltage / 10];
        }

        // The 0x81 environment reply uses 0xff for an absent 1-Wire reading.
        foreach (['temperature' => 18, 'humidity' => 21] as $class => $offset) {
            if ($environment[$offset] !== "\xff") {
                $sensors[$class]['external'] = ['External', $class === 'temperature' ? $this->signedByte($environment[$offset]) : ord($environment[$offset])];
            }
        }

        for ($outlet = 0; $outlet < 14; $outlet++) {
            $index = sprintf('outlet_%02d', $outlet + 1);
            $description = 'Outlet ' . ($outlet + 1);
            $sensors['current'][$index] = [$description, $this->word($measurement, 22 + 2 * $outlet) / 1000];
            $sensors['power'][$index] = [$description, $this->watts($power, 2 + 2 * $outlet)];
        }
        $sensors['current']['total'] = ['Total', $this->word($measurement, 50) / 1000];
        $sensors['power']['total'] = ['Total', $this->watts($power, 30)];

        return ['serial' => $serial, 'sensors' => $sensors];
    }

    /** @param resource $socket */
    private function exchange($socket, string $command, int $minimumLength, int $deadline): string
    {
        $packet = self::DLE . self::START . $command . chr($this->checksum($command)) . self::DLE . self::END;
        while ($packet !== '') {
            $this->setTimeout($socket, $deadline);
            $written = @fwrite($socket, $packet);
            if (! $written) {
                throw new RuntimeException('EyePower command could not be written');
            }
            $packet = substr($packet, $written);
        }

        $payload = '';
        $started = false;
        $escaped = false;
        for ($i = 0; $i < self::MAX_FRAME_BYTES; $i++) {
            $this->setTimeout($socket, $deadline);
            $byte = @fread($socket, 1);
            if ($byte === false || $byte === '') {
                throw new RuntimeException(feof($socket) ? 'EyePower closed the connection mid-reply' : 'EyePower reply timed out or could not be read');
            }

            if ($escaped) {
                $escaped = false;
                if (! $started && $byte === self::START) {
                    $started = true;
                } elseif ($started && $byte === self::END) {
                    if (strlen($payload) < $minimumLength + 1) {
                        throw new RuntimeException('EyePower reply is too short for command ' . bin2hex($command));
                    }

                    $body = substr($payload, 0, -1);
                    if ($this->checksum($body) !== ord($payload[-1])) {
                        throw new RuntimeException('Invalid EyePower reply checksum for command ' . bin2hex($command));
                    }

                    return $body;
                } elseif ($started && $byte === self::DLE) {
                    $payload .= $byte;
                } else {
                    throw new RuntimeException('Invalid EyePower reply framing');
                }
            } elseif ($byte === self::DLE) {
                $escaped = true;
            } elseif ($started) {
                $payload .= $byte;
            }
        }

        throw new RuntimeException('EyePower reply exceeded the frame size limit');
    }

    /** @param resource $socket */
    private function setTimeout($socket, int $deadline): void
    {
        $remaining = intdiv($deadline - hrtime(true), 1000);
        if ($remaining < 1) {
            throw new RuntimeException('EyePower transaction timed out');
        }

        stream_set_timeout($socket, intdiv($remaining, 1_000_000), $remaining % 1_000_000);
    }

    private function checksum(string $body): int
    {
        return array_sum(unpack('C*', $body)) & 0xff;
    }

    private function signedByte(string $byte): int
    {
        $value = ord($byte);

        return $value < 0x80 ? $value : $value - 0x100;
    }

    private function word(string $reply, int $offset): int
    {
        return (ord($reply[$offset]) << 8) | ord($reply[$offset + 1]);
    }

    private function watts(string $reply, int $offset): int|float
    {
        $value = $this->word($reply, $offset);

        return ($value & 0x8000) !== 0 ? $value & 0x7fff : $value / 10;
    }
}
