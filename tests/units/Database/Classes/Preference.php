<?php

namespace Cube\Tests\Units\Database\Classes;

use Cube\Data\Models\Model;
use Cube\Data\Models\ModelField;

/**
 * @property int   $id
 * @property mixed $settings
 * @property mixed $payload
 * @property mixed $tags
 */
class Preference extends Model
{
    public static function table(): string
    {
        return 'preference';
    }

    public static function primaryKey(): string
    {
        return 'id';
    }

    public static function fields(): array
    {
        return [
            'id' => ModelField::id(),
            'settings' => ModelField::json('settings'),
            'payload' => ModelField::jsonb('payload'),
            'tags' => ModelField::json('tags')->notNull()->default([]),
        ];
    }

    public static function relations(): array
    {
        return [];
    }
}
