<?php

namespace Cube\Tests\Units\Database\Classes;

use Cube\Data\Models\Model;
use Cube\Data\Models\ModelField;
use Cube\Data\Models\Relations\HasOne;

/**
 * @property int                $id
 * @property \DateTimeImmutable $starts_at
 * @property ?int               $follows
 * @property ?Meeting           $_follows
 */
class Meeting extends Model
{
    public static function table(): string
    {
        return 'meeting';
    }

    public static function primaryKey(): string
    {
        return 'id';
    }

    public static function fields(): array
    {
        return [
            'id' => ModelField::id(),
            'starts_at' => ModelField::datetime('starts_at')->notNull(),
            'follows' => ModelField::integer('follows'),
        ];
    }

    public function _follows(): HasOne
    {
        return $this->hasOne('_follows', 'follows', Meeting::class, 'id');
    }

    public static function relations(): array
    {
        return ['_follows'];
    }
}
