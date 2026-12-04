<?php

declare(strict_types=1);

namespace Database\Migrations\Support;

use App\Enums\FieldTypeEnum;
use Illuminate\Database\Eloquent\Model;

/**
 * Field storage metadata used to compile an immutable operand during the role grant import.
 *
 * @property int $id
 * @property string $name
 * @property FieldTypeEnum $type
 * @property array<string, mixed>|null $settings
 */
final class ReleasedCollectionFieldSnapshot extends Model
{
    protected $table = 'collections_fields';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['type' => FieldTypeEnum::class, 'settings' => 'array'];
    }

    /** Preserve legacy relation storage and per-field image/file cardinality. */
    public function hasArrayStorage(): bool
    {
        if ($this->type === FieldTypeEnum::Image || $this->type === FieldTypeEnum::Files) {
            $flag = data_get($this->settings, 'allow_multiple', $this->type === FieldTypeEnum::Files);

            return in_array($flag, [true, 1, '1', 'true', 'on'], true);
        }

        return $this->type->isArrayStorage();
    }
}
