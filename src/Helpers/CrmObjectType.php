<?php

namespace Wazza\SyncModelToCrm\Helpers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class CrmObjectType
{
    /**
     * Get the CRM object type of a model (e.g. contact, company, deal)
     *
     * `$syncModelCrmRelatedObject` on the model wins. Otherwise the model's table is looked up in the
     * provider's `object_table_mapping`, where `user` also matches the table `users`.
     *
     * @param Model $model
     * @param string $provider
     * @return string|null
     */
    public static function resolve(Model $model, string $provider): ?string
    {
        if (!empty($model->syncModelCrmRelatedObject)) {
            return $model->syncModelCrmRelatedObject;
        }

        $mapping = array_filter(
            (array) config('sync_modeltocrm.api.providers.' . $provider . '.object_table_mapping', []),
            'is_string'
        );

        // an exact match first, then ignore singular vs plural
        $objectType = array_search($model->getTable(), $mapping, true);
        if ($objectType === false) {
            $objectType = array_search(
                Str::singular($model->getTable()),
                array_map(fn (string $table) => Str::singular($table), $mapping),
                true
            );
        }

        return $objectType === false ? null : (string) $objectType;
    }
}
