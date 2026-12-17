<?php

declare(strict_types=1);

namespace App\Services\Nvd\Data;

/**
 * One vulnerable NVD cpeMatch: an exact release, or a range with optional bounds.
 */
final readonly class CpeMatch
{
    public function __construct(
        public ?Release $exact = null,
        public ?Release $startIncluding = null,
        public ?Release $startExcluding = null,
        public ?Release $endIncluding = null,
        public ?Release $endExcluding = null,
    ) {
    }

    public function covers(Release $installed): bool
    {
        if ($this->exact instanceof Release) {
            return $installed->is($this->exact);
        }

        return (! $this->startIncluding instanceof Release || $installed->compare($this->startIncluding) >= 0)
            && (! $this->startExcluding instanceof Release || $installed->compare($this->startExcluding) > 0)
            && (! $this->endIncluding instanceof Release || $installed->compare($this->endIncluding) <= 0)
            && (! $this->endExcluding instanceof Release || $installed->compare($this->endExcluding) < 0);
    }
}
