<?php

namespace wedevstudios\quickseo\helpers;

use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\Json;
use wedevstudios\quickseo\db\Table;

/**
 * What background work has to remember from one run to the next. A cache can be emptied at any time, so it's in
 * the database.
 */
final class State
{
    public static function get(string $name): mixed
    {
        $value = (new Query())->select(['value'])->from(Table::STATE)->where(['name' => $name])->scalar();

        return is_string($value) ? Json::decodeIfJson($value) : null;
    }

    public static function set(string $name, mixed $value): void
    {
        Db::upsert(Table::STATE, ['name' => $name, 'value' => Json::encode($value)]);
    }
}
