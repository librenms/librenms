<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit\Validations;

use LibreNMS\Tests\TestCase;
use LibreNMS\Validations\Programs;
use LibreNMS\Validator;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;

final class FpingVersionTest extends TestCase
{
    #[DataProvider('versions')]
    public function testFpingVersion(string $version, bool $fails): void
    {
        $validator = Mockery::mock(Validator::class);
        if ($fails) {
            $validator->shouldReceive('fail')->once()->withArgs(fn (string $message, string $fix): bool => str_starts_with($message, "fping $version is older than 4.3.")
                && $fix === 'Update fping to version 4.3 or newer.');
        } else {
            $validator->shouldNotReceive('fail');
            $validator->shouldNotReceive('warn');
        }

        (new Programs)->checkFpingVersion($validator, $version);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function versions(): array
    {
        return [
            'unknown' => ['', false],
            '3.16' => ['3.16', true],
            '4.0' => ['4.0', true],
            '4.2' => ['4.2', true],
            '4.3' => ['4.3', false],
            '5.5' => ['5.5', false],
        ];
    }
}
