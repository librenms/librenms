<?php

declare(strict_types=1);

namespace App\Services\Nvd\Data;

/**
 * A software release as NVD orders it: a numeric version plus, for Junos, an
 * R/S service release ("23.4R2-S4" is 23.4, R2, S4). A train product such as
 * NX-OS ("7.0(3)I7(8)") is identified and ordered by its whole version string.
 */
final readonly class Release
{
    /**
     * @param  string  $version  numeric version, build text dropped: "15.1(4)M" is 15.1
     * @param  array{int, int}|null  $service  Junos [R, S], null for none
     * @param  string  $train  whole lower-case version, used only by train products
     */
    private function __construct(
        public string $version,
        public ?array $service,
        public string $train,
        public bool $isTrain,
    ) {
    }

    public static function parse(string $raw, bool $isTrain = false): self
    {
        $raw = trim($raw);
        $text = (string) preg_replace('/\([^)]*\)/', '', $raw);
        $version = preg_match('/\d+(?:\.\d+)*/', $text, $matches) === 1 ? $matches[0] : trim($text);

        $service = null;
        if ($version !== '' && str_starts_with($text, $version)) {
            $tail = strtolower(ltrim(substr($text, strlen($version)), ' .-_'));
            if (preg_match('/^r(\d+)(?:-s(\d+))?/', $tail, $matches) === 1) {
                $service = [(int) $matches[1], (int) ($matches[2] ?? 0)];
            }
        }

        return new self($version, $service, strtolower($raw), $isTrain);
    }

    /**
     * An exact NVD criterion from the CPE version and update fields. The update
     * names a service release; '*', '-' or empty defers to any release in the
     * version field ("17.4r2"), else names every release. Null when the update
     * is not a service release this parser can match.
     */
    public static function criterion(string $version, string $update, bool $isTrain): ?self
    {
        $release = self::parse($version, $isTrain);
        if ($isTrain) {
            return $release;
        }

        $update = strtolower(trim($update));
        if (in_array($update, ['', '*', '-'], true)) {
            $service = $release->service;
        } elseif (preg_match('/r(\d+)(?:-s(\d+))?/', $update, $matches) === 1) {
            $service = [(int) $matches[1], (int) ($matches[2] ?? 0)];
        } else {
            return null;
        }

        return new self($release->version, $service, $release->train, false);
    }

    /**
     * Whether this is the release an exact criterion names. A criterion without
     * a service release names every service release of its version.
     */
    public function is(self $criterion): bool
    {
        if ($this->isTrain) {
            return $this->train === $criterion->train;
        }

        return version_compare($this->version, $criterion->version) === 0
            && ($criterion->service === null || $criterion->service === $this->service);
    }

    /** Order this release against another (-1, 0, 1). */
    public function compare(self $other): int
    {
        if ($this->isTrain) {
            return self::compareNumbers($this->train, $other->train);
        }

        if ($this->service === null && $other->service === null) {
            return version_compare($this->version, $other->version);
        }

        return self::compareNumbers(
            implode('.', [$this->version, ...$this->service ?? []]),
            implode('.', [$other->version, ...$other->service ?? []]),
        );
    }

    /** Compare the numbers in two strings in order, a missing number counting as 0. */
    private static function compareNumbers(string $a, string $b): int
    {
        preg_match_all('/\d+/', $a, $numbersA);
        preg_match_all('/\d+/', $b, $numbersB);
        $length = max(count($numbersA[0]), count($numbersB[0]));

        return array_pad(array_map(intval(...), $numbersA[0]), $length, 0)
            <=> array_pad(array_map(intval(...), $numbersB[0]), $length, 0);
    }
}
