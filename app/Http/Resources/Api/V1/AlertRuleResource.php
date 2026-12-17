<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Http\Resources\Api\V1\Fields\Field;
use App\Models\AlertRule;
use Illuminate\Http\Request;

/**
 * @mixin AlertRule
 */
class AlertRuleResource extends JsonApiResource
{
    public static string $model = AlertRule::class;

    public function toType(Request $request): string
    {
        return 'alert-rules';
    }

    /**
     * @return list<Field>
     */
    public function fields(): array
    {
        return [
            Field::attribute('name', 'name')->sortable()->filterable(),
            Field::attribute('severity', 'severity')->sortable()->filterable(),
            Field::boolean('isEnabled', 'disabled', inverted: true)->filterable(),
            Field::attribute('notes', 'notes'),
            Field::attribute('procedureUrl', 'proc'),
            Field::attribute('builder', 'builder'),
            Field::attribute('query', 'query'),
            Field::computed('isQueryOverridden', fn (): bool => (bool) ($this->extra['options']['override_query'] ?? false)),
            Field::computed('isInverted', fn (): bool => (bool) ($this->extra['invert'] ?? false)),
            Field::computed('isMuted', fn (): bool => (bool) ($this->extra['mute'] ?? false)),
            Field::computed('isRecoveryNotificationEnabled', fn (): bool => (bool) ($this->extra['recovery'] ?? true)),
            Field::computed('isAcknowledgementNotificationEnabled', fn (): bool => (bool) ($this->extra['acknowledgement'] ?? true)),
            Field::boolean('isMappingInverted', 'invert_map')->filterable(),
            Field::boolean('isNotifiedPerEntity', 'notify_per_entity'),
            Field::attribute('maximumEntities', 'max_entities'),
        ];
    }

    /**
     * @return list<Relationship>
     */
    public static function relationships(): array
    {
        return [
            Relationship::toMany('devices', DeviceResource::class),
            Relationship::toMany('groups', DeviceGroupResource::class),
            Relationship::toMany('locations', LocationResource::class),
            Relationship::toOne('alertTemplate', AlertTemplateResource::class),
        ];
    }
}
