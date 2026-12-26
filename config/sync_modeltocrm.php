<?php

use Wazza\SyncModelToCrm\Http\Controllers\CrmProviders\HubSpotController;
use Wazza\SyncModelToCrm\Http\Controllers\CrmProviders\MondayController;
use Wazza\SyncModelToCrm\Http\Controllers\CrmProviders\PipedriveController;
use Wazza\SyncModelToCrm\Http\Controllers\CrmProviders\SalesforceController;
use Wazza\SyncModelToCrm\Http\Controllers\CrmProviders\ZohoController;

return [
    // Main switch. When off, nothing is sent to any CRM.
    // Useful for local development, tests and seeding.
    // ------------------------------------------------------------
    'enabled' => env('SYNC_MODEL_TO_CRM_ENABLED', true),

    // Determines the level of logging.
    // For production environments, we recommend using either 0 or 1.
    // `level` ......: 0=None; 1=High-Level (failures); 2=Mid-Level or 3=Low-Level (everything)
    // `indicator` ..: Log indicator used to locate specific items in the log file.
    //
    // Property values are never logged, except that level 3 includes the CRM's own error
    // messages, which can repeat the value that was rejected.
    // ------------------------------------------------------------
    'logging' => [
        'level' => env('SYNC_MODEL_TO_CRM_LOG_LEVEL', 1),
        'indicator' => env('SYNC_MODEL_TO_CRM_LOG_INDICATOR', 'sync-modeltocrm'),
    ],

    // What to do when a CRM request fails.
    // false: log it and fire the `ModelSyncToCrmFailed` event, so that saving a model never
    //        fails because of the CRM.
    // true:  also throw a `CrmApiException`, after the remaining environments were processed.
    // Queued syncs always throw, so that the queue can retry them.
    // ------------------------------------------------------------
    'throw_exceptions' => env('SYNC_MODEL_TO_CRM_THROW_EXCEPTIONS', false),

    // Settings for the `ShouldSyncToCrmOnSave` trait.
    // `associations` ..: Also sync the model's associations on every save.
    // ------------------------------------------------------------
    'on_save' => [
        'associations' => env('SYNC_MODEL_TO_CRM_ON_SAVE_ASSOCIATIONS', false),
    ],

    // Run the syncs started by the `ShouldSyncToCrmOnSave` and `ShouldSyncToCrmOnDelete` traits
    // on the queue. Recommended for production, but you need a running queue worker.
    // `connection` and `queue` also apply to `syncToCrmQueued()`. null = your default.
    // ------------------------------------------------------------
    'queue' => [
        'enabled' => env('SYNC_MODEL_TO_CRM_QUEUE_ENABLED', false),
        'connection' => env('SYNC_MODEL_TO_CRM_QUEUE_CONNECTION'),
        'queue' => env('SYNC_MODEL_TO_CRM_QUEUE_NAME'),
    ],

    // HTTP settings for the CRM requests.
    // `max_retries` ..: Retries inside a single request, for rate limits (429) and temporary
    //                   server errors. Keep it low if you don't use the queue.
    // ------------------------------------------------------------
    'http' => [
        'timeout' => env('SYNC_MODEL_TO_CRM_HTTP_TIMEOUT', 30),
        'connect_timeout' => env('SYNC_MODEL_TO_CRM_HTTP_CONNECT_TIMEOUT', 10),
        'max_retries' => env('SYNC_MODEL_TO_CRM_HTTP_MAX_RETRIES', 2),
    ],

    // CRM API configuration
    // ------------------------------------------------------------
    'api' => [
        'provider' => env('SYNC_MODEL_TO_CRM_PROVIDER', 'hubspot'), // the default provider to use if not defined in the model
        'environment' => env('SYNC_MODEL_TO_CRM_ENVIRONMENT', 'production'), // the default environment to use if not defined in the model
        'providers' => [
            'hubspot' => [
                'controller' => HubSpotController::class,

                // HubSpot documents an empty string as the way to clear a property.
                // false: `null` is sent as `null`, the same as before v1.3.0.
                // true:  `null` is sent as an empty string, which clears the HubSpot value.
                'clear_null_values' => env('SYNC_MODEL_TO_CRM_PROVIDER_HUBSPOT_CLEAR_NULL_VALUES', false),

                // Finds the CRM object type of models without a `$syncModelCrmRelatedObject`.
                // CRM object type => local table name (singular or plural)
                'object_table_mapping' => [
                    'contact'   => 'user',
                    'company'   => 'entity',
                    'deal'      => 'order',
                    'ticket'    => 'ticket',
                    'product'   => 'product',
                    'line_item' => 'order_item',
                    //... more to follow
                ],

                // The environments. You can add your own, e.g. 'staging' => [...].
                // Only the scheme and host of `baseuri` are used.
                'production' => [
                    'baseuri'       => env('SYNC_MODEL_TO_CRM_PROVIDER_HUBSPOT_PRODUCTION_URI', 'https://api.hubapi.com/crm/v4/'),
                    'access_token'  => env('SYNC_MODEL_TO_CRM_PROVIDER_HUBSPOT_PRODUCTION_TOKEN'),
                ],
                'sandbox' => [
                    'baseuri'       => env('SYNC_MODEL_TO_CRM_PROVIDER_HUBSPOT_SANDBOX_URI', 'https://api.hubapi.com/crm/v4/'),
                    'access_token'  => env('SYNC_MODEL_TO_CRM_PROVIDER_HUBSPOT_SANDBOX_TOKEN'),
                ],
            ],
            'pipedrive' => [
                'controller' => PipedriveController::class,

                // false: a local `null` is left out, so the value in Pipedrive stays.
                // true:  a local `null` clears the value in Pipedrive.
                'clear_null_values' => env('SYNC_MODEL_TO_CRM_PROVIDER_PIPEDRIVE_CLEAR_NULL_VALUES', false),

                // CRM object type => local table name (singular or plural)
                'object_table_mapping' => [
                    'person'       => 'user',
                    'organization' => 'entity',
                    'deal'         => 'order',
                    'product'      => 'product',
                ],

                // The access token is a personal API token (Pipedrive > Personal preferences > API).
                // Only the scheme and host of `baseuri` are used, e.g. https://yourcompany.pipedrive.com
                'production' => [
                    'baseuri'       => env('SYNC_MODEL_TO_CRM_PROVIDER_PIPEDRIVE_PRODUCTION_URI', 'https://api.pipedrive.com/api/v2/'),
                    'access_token'  => env('SYNC_MODEL_TO_CRM_PROVIDER_PIPEDRIVE_PRODUCTION_TOKEN'),
                ],
                'sandbox' => [
                    'baseuri'       => env('SYNC_MODEL_TO_CRM_PROVIDER_PIPEDRIVE_SANDBOX_URI', 'https://api.pipedrive.com/api/v2/'),
                    'access_token'  => env('SYNC_MODEL_TO_CRM_PROVIDER_PIPEDRIVE_SANDBOX_TOKEN'),
                ],
            ],
            'salesforce' => [
                'controller' => SalesforceController::class,
                'api_version' => env('SYNC_MODEL_TO_CRM_PROVIDER_SALESFORCE_API_VERSION', 'v68.0'),

                // false: a local `null` is left out, so the value in Salesforce stays.
                // true:  a local `null` clears the value in Salesforce.
                'clear_null_values' => env('SYNC_MODEL_TO_CRM_PROVIDER_SALESFORCE_CLEAR_NULL_VALUES', false),

                // CRM object type => local table name (singular or plural)
                'object_table_mapping' => [
                    'contact'     => 'user',
                    'account'     => 'entity',
                    'lead'        => 'lead',
                    'opportunity' => 'order',
                    'case'        => 'ticket',
                    'product'     => 'product',
                ],

                // `baseuri` is your My Domain url, e.g. https://yourcompany.my.salesforce.com
                // Use the client id and secret of an external client app with the client credentials
                // flow enabled. Or set an `access_token` that you manage yourself.
                'production' => [
                    'baseuri'       => env('SYNC_MODEL_TO_CRM_PROVIDER_SALESFORCE_PRODUCTION_URI'),
                    'client_id'     => env('SYNC_MODEL_TO_CRM_PROVIDER_SALESFORCE_PRODUCTION_CLIENT_ID'),
                    'client_secret' => env('SYNC_MODEL_TO_CRM_PROVIDER_SALESFORCE_PRODUCTION_CLIENT_SECRET'),
                    'access_token'  => env('SYNC_MODEL_TO_CRM_PROVIDER_SALESFORCE_PRODUCTION_TOKEN'),
                ],
                'sandbox' => [
                    'baseuri'       => env('SYNC_MODEL_TO_CRM_PROVIDER_SALESFORCE_SANDBOX_URI'),
                    'client_id'     => env('SYNC_MODEL_TO_CRM_PROVIDER_SALESFORCE_SANDBOX_CLIENT_ID'),
                    'client_secret' => env('SYNC_MODEL_TO_CRM_PROVIDER_SALESFORCE_SANDBOX_CLIENT_SECRET'),
                    'access_token'  => env('SYNC_MODEL_TO_CRM_PROVIDER_SALESFORCE_SANDBOX_TOKEN'),
                ],
            ],
            'zohocrm' => [
                'controller' => ZohoController::class,
                'api_version' => env('SYNC_MODEL_TO_CRM_PROVIDER_ZOHOCRM_API_VERSION', 'v8'),

                // false: a local `null` is left out, so the value in Zoho stays.
                // true:  a local `null` clears the value in Zoho.
                'clear_null_values' => env('SYNC_MODEL_TO_CRM_PROVIDER_ZOHOCRM_CLEAR_NULL_VALUES', false),

                // CRM object type => local table name (singular or plural)
                'object_table_mapping' => [
                    'contact' => 'user',
                    'account' => 'entity',
                    'lead'    => 'lead',
                    'deal'    => 'order',
                    'case'    => 'ticket',
                    'product' => 'product',
                ],

                // `baseuri` is the Zoho Accounts url of your data center, e.g. https://accounts.zoho.eu
                // The refresh token decides which organization is used, so a sandbox needs its own.
                'production' => [
                    'baseuri'       => env('SYNC_MODEL_TO_CRM_PROVIDER_ZOHOCRM_PRODUCTION_URI', 'https://accounts.zoho.com'),
                    'client_id'     => env('SYNC_MODEL_TO_CRM_PROVIDER_ZOHOCRM_PRODUCTION_CLIENT_ID'),
                    'client_secret' => env('SYNC_MODEL_TO_CRM_PROVIDER_ZOHOCRM_PRODUCTION_CLIENT_SECRET'),
                    'refresh_token' => env('SYNC_MODEL_TO_CRM_PROVIDER_ZOHOCRM_PRODUCTION_REFRESH_TOKEN'),
                ],
                'sandbox' => [
                    'baseuri'       => env('SYNC_MODEL_TO_CRM_PROVIDER_ZOHOCRM_SANDBOX_URI', 'https://accounts.zoho.com'),
                    'client_id'     => env('SYNC_MODEL_TO_CRM_PROVIDER_ZOHOCRM_SANDBOX_CLIENT_ID'),
                    'client_secret' => env('SYNC_MODEL_TO_CRM_PROVIDER_ZOHOCRM_SANDBOX_CLIENT_SECRET'),
                    'refresh_token' => env('SYNC_MODEL_TO_CRM_PROVIDER_ZOHOCRM_SANDBOX_REFRESH_TOKEN'),
                ],
            ],
            'monday' => [
                'controller' => MondayController::class,

                // monday.com supports a version for some quarters only, so update it now and then
                'api_version' => env('SYNC_MODEL_TO_CRM_PROVIDER_MONDAY_API_VERSION', '2026-10'),

                // false: a local `null` is left out, so the value in monday.com stays.
                // true:  a local `null` clears the value in monday.com.
                'clear_null_values' => env('SYNC_MODEL_TO_CRM_PROVIDER_MONDAY_CLEAR_NULL_VALUES', false),

                // CRM object type => local table name (singular or plural)
                'object_table_mapping' => [
                    'contact' => 'user',
                    'account' => 'entity',
                    'lead'    => 'lead',
                    'deal'    => 'order',
                ],

                // The access token is a personal API token (monday.com > Developers > API token).
                // `boards` has the board id of every object type. Add your own types if you need more.
                'production' => [
                    'baseuri'       => env('SYNC_MODEL_TO_CRM_PROVIDER_MONDAY_PRODUCTION_URI', 'https://api.monday.com'),
                    'access_token'  => env('SYNC_MODEL_TO_CRM_PROVIDER_MONDAY_PRODUCTION_TOKEN'),
                    'boards' => [
                        'contact' => env('SYNC_MODEL_TO_CRM_PROVIDER_MONDAY_PRODUCTION_BOARD_CONTACT'),
                        'account' => env('SYNC_MODEL_TO_CRM_PROVIDER_MONDAY_PRODUCTION_BOARD_ACCOUNT'),
                        'lead'    => env('SYNC_MODEL_TO_CRM_PROVIDER_MONDAY_PRODUCTION_BOARD_LEAD'),
                        'deal'    => env('SYNC_MODEL_TO_CRM_PROVIDER_MONDAY_PRODUCTION_BOARD_DEAL'),
                    ],
                ],
                'sandbox' => [
                    'baseuri'       => env('SYNC_MODEL_TO_CRM_PROVIDER_MONDAY_SANDBOX_URI', 'https://api.monday.com'),
                    'access_token'  => env('SYNC_MODEL_TO_CRM_PROVIDER_MONDAY_SANDBOX_TOKEN'),
                    'boards' => [
                        'contact' => env('SYNC_MODEL_TO_CRM_PROVIDER_MONDAY_SANDBOX_BOARD_CONTACT'),
                        'account' => env('SYNC_MODEL_TO_CRM_PROVIDER_MONDAY_SANDBOX_BOARD_ACCOUNT'),
                        'lead'    => env('SYNC_MODEL_TO_CRM_PROVIDER_MONDAY_SANDBOX_BOARD_LEAD'),
                        'deal'    => env('SYNC_MODEL_TO_CRM_PROVIDER_MONDAY_SANDBOX_BOARD_DEAL'),
                    ],
                ],
            ],
            // more providers to follow...
        ]
    ],

    // Hash salt and algo settings, used by `StringHelper::hash()`
    // ------------------------------------------------------------
    'hash' => [
        'salt' => env('SYNC_MODEL_TO_CRM_HASH_SALT', 'Ey4cw2BHvi0HmGYjyqYr'),
        'algo' => env('SYNC_MODEL_TO_CRM_HASH_ALGO', 'sha256'),
    ],

    // Local database Primary key format, applied when the migration runs
    // Options: 'int' (default) or 'uuid'
    // ------------------------------------------------------------
    'db' => [
        'primary_key_format' => env('SYNC_MODEL_TO_CRM_DB_PRIMARY_KEY_FORMAT', 'int'), // int or uuid (36)
    ],
];
