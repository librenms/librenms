<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Fields;

use LibreNMS\Util\Mac;

/**
 * Stored as 12 hex digits. Filters accept any common notation, and partial
 * addresses for the pattern operators. An empty value, such as filter[macAddress]=,
 * matches a null address like other fields.
 */
final class MacField extends Field
{
    protected function filterValue(mixed $value, string $operator): mixed
    {
        if (in_array($operator, ['is_empty', 'is_not_empty'], true)) {
            return '';
        }

        if ($value === null) {
            return null;
        }

        return $this->convertFilterValue($value, $operator, function (mixed $value): ?string {
            $mac = Mac::searchHex((string) $value);

            return ctype_xdigit($mac) && strlen($mac) <= 12 ? $mac : null;
        });
    }
}
