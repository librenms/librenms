<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Http\Resources\Api\V1\Fields\Field;
use App\Models\AlertTemplate;
use Illuminate\Http\Request;

/**
 * @mixin AlertTemplate
 */
class AlertTemplateResource extends JsonApiResource
{
    public static string $model = AlertTemplate::class;

    public function toType(Request $request): string
    {
        return 'alert-templates';
    }

    /**
     * @return list<Field>
     */
    public function fields(): array
    {
        return [
            Field::attribute('name', 'name')->sortable()->filterable(),
            Field::attribute('template', 'template'),
            Field::attribute('title', 'title'),
            Field::attribute('recoveryTitle', 'title_rec'),
        ];
    }

    /**
     * @return list<Relationship>
     */
    public static function relationships(): array
    {
        return [
            Relationship::toMany('alertRules', AlertRuleResource::class),
        ];
    }
}
