<?php

namespace App\Http\Resources\Api\V1;

use LogicException;

/**
 * A resource relationship. The name is also the Eloquent relation name. The related link,
 * its route, the include and the filter are all derived from this definition.
 */
final class Relationship
{
    public private(set) bool $required = false;

    /**
     * @param  class-string<JsonApiResource>  $resource
     */
    private function __construct(
        public readonly string $name,
        public readonly string $resource,
        public readonly bool $toMany,
    ) {
    }

    /**
     * A single related resource. It may be included, and the parent may be filtered by its key, such as filter[device]=1.
     *
     * @param  class-string<JsonApiResource>  $resource
     */
    public static function toOne(string $name, string $resource): self
    {
        return new self($name, $resource, toMany: false);
    }

    /**
     * Related resources, served as a paginated list at the related link. It may not be included.
     *
     * @param  class-string<JsonApiResource>  $resource
     */
    public static function toMany(string $name, string $resource): self
    {
        return new self($name, $resource, toMany: true);
    }

    /**
     * Every record has this relationship, so a missing one is a broken record and its related link is not found.
     */
    public function required(): self
    {
        if ($this->toMany) {
            throw new LogicException("The to-many $this->name relationship can't be required");
        }

        $this->required = true;

        return $this;
    }
}
