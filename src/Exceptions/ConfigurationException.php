<?php

namespace Wazza\SyncModelToCrm\Exceptions;

/**
 * The package, provider or model is configured incorrectly.
 * Always thrown, because retrying can't fix it.
 */
class ConfigurationException extends SyncModelToCrmException
{
}
