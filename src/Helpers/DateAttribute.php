<?php

namespace Wazza\SyncModelToCrm\Helpers;

use Illuminate\Database\Eloquent\Model;

class DateAttribute
{
    /**
     * Is the attribute cast to a date without a time?
     *
     * @param Model $model
     * @param string|null $attribute
     * @return bool
     */
    public static function isDateOnly(Model $model, ?string $attribute): bool
    {
        $cast = $model->getCasts()[$attribute] ?? null;
        return is_string($cast) && in_array(explode(':', $cast)[0], ['date', 'immutable_date'], true);
    }
}
