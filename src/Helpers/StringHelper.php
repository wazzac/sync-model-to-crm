<?php

namespace Wazza\SyncModelToCrm\Helpers;

class StringHelper
{
    /**
     * Hash a given string using the configured hash algorithm and salt.
     *
     * @param string $string
     * @return string
     */
    public static function hash(string $string): string
    {
        return hash_hmac(
            config('sync_modeltocrm.hash.algo'),
            $string,
            config('sync_modeltocrm.hash.salt')
        );
    }
}
