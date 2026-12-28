<p align="center">
    <a href="https://github.com/wazzac/sync-model-to-crm/actions"><img alt="GitHub Actions" src="https://github.com/wazzac/sync-model-to-crm/actions/workflows/tests.yml/badge.svg"></a>
    <a href="https://github.com/wazzac/sync-model-to-crm/issues"><img alt="GitHub issues" src="https://img.shields.io/github/issues/wazzac/sync-model-to-crm"></a>
    <a href="https://github.com/wazzac/sync-model-to-crm/stargazers"><img alt="GitHub stars" src="https://img.shields.io/github/stars/wazzac/sync-model-to-crm"></a>
    <a href="https://github.com/wazzac/sync-model-to-crm/blob/main/LICENSE"><img alt="GitHub license" src="https://img.shields.io/github/license/wazzac/sync-model-to-crm"></a>
    <a href="https://github.com/wazzac/sync-model-to-crm"><img alt="GitHub version" src="https://img.shields.io/github/v/tag/wazzac/sync-model-to-crm?label=version&sort=semver"></a>
    <a href="https://buymeacoffee.com/wazzac"><img alt="Buy me a coffee" src="https://img.shields.io/badge/Buy%20me%20a%20coffee-☕-yellow?style=flat&logo=buy-me-a-coffee&logoColor=white"></a>
</p>

# Sync Model to CRM

Keep your Laravel Eloquent models in sync with your CRM. Describe on the model which attributes and relationships belong in the CRM, and this package creates, updates, associates and archives the CRM records for you.

## ✨ Features

- **Property mapping**: choose which model attributes go to which CRM properties. Dates, booleans, enums and arrays are converted for you
- **No duplicates**: records are matched by a stored id first, then by your own unique properties
- **Associations**: link related models, e.g. a `User` to its `Entity` (contact to company)
- **Deletes and restores**: update the CRM record on a soft delete, or archive it on a hard delete
- **Multiple environments**: sync to e.g. sandbox and production, each with its own token
- **Automatic, manual or queued**: use a trait, call a method, or let a queue worker do it with retries
- **Backfill command**: sync the models you already have
- **Safe by default**: a CRM outage is logged, and never stops your model from being saved

## 🔌 Supported CRMs

| CRM | Objects |
| --- | --- |
| **HubSpot** | Contacts, companies, deals, tickets, products, line items and custom objects |
| **Pipedrive** | Persons, organizations, deals and products |
| **Salesforce** | Contacts, accounts, leads, opportunities, cases, products and custom objects |
| **Zoho CRM** | Contacts, accounts, leads, deals, cases, products, vendors and custom modules |
| **monday.com** | Items on any board, such as the contacts, accounts, leads and deals of monday CRM |

A model can sync to all of them at the same time. You can also [add your own provider](#adding-a-crm-provider).

## 📋 Requirements

- **PHP**: 8.2 or higher (8.3 or higher for Laravel 13)
- **Laravel**: 12.x or 13.x
- **HubSpot**: an access token of a private app, with read and write scopes for the objects you sync
- **Pipedrive**: a personal API token
- **Salesforce**: an edition with API access, and an external client app with the client credentials flow
- **Zoho CRM**: a self client with a refresh token
- **monday.com**: a personal API token

## 🚀 Installation

### 1. Install via Composer

```bash
composer require wazza/sync-model-to-crm
```

### 2. Add your access token

```dotenv
SYNC_MODEL_TO_CRM_ENVIRONMENT=production
SYNC_MODEL_TO_CRM_PROVIDER_HUBSPOT_PRODUCTION_TOKEN=pat-xxx
SYNC_MODEL_TO_CRM_PROVIDER_HUBSPOT_SANDBOX_TOKEN=pat-xxx

# and/or Pipedrive
SYNC_MODEL_TO_CRM_PROVIDER_PIPEDRIVE_PRODUCTION_TOKEN=xxx

# and/or Salesforce
SYNC_MODEL_TO_CRM_PROVIDER_SALESFORCE_PRODUCTION_URI=https://yourcompany.my.salesforce.com
SYNC_MODEL_TO_CRM_PROVIDER_SALESFORCE_PRODUCTION_CLIENT_ID=xxx
SYNC_MODEL_TO_CRM_PROVIDER_SALESFORCE_PRODUCTION_CLIENT_SECRET=xxx

# and/or Zoho CRM
SYNC_MODEL_TO_CRM_PROVIDER_ZOHOCRM_PRODUCTION_URI=https://accounts.zoho.com
SYNC_MODEL_TO_CRM_PROVIDER_ZOHOCRM_PRODUCTION_CLIENT_ID=xxx
SYNC_MODEL_TO_CRM_PROVIDER_ZOHOCRM_PRODUCTION_CLIENT_SECRET=xxx
SYNC_MODEL_TO_CRM_PROVIDER_ZOHOCRM_PRODUCTION_REFRESH_TOKEN=xxx

# and/or monday.com
SYNC_MODEL_TO_CRM_PROVIDER_MONDAY_PRODUCTION_TOKEN=xxx
SYNC_MODEL_TO_CRM_PROVIDER_MONDAY_PRODUCTION_BOARD_CONTACT=1234567890
```

### 3. Set the primary key format (UUID or ULID models only)

The package stores which CRM record belongs to which model. If your models use UUIDs or ULIDs, set this **before migrating**:

```dotenv
SYNC_MODEL_TO_CRM_DB_PRIMARY_KEY_FORMAT=uuid
```

### 4. Run the migration

```bash
php artisan migrate
```

The migration is loaded automatically. Publishing is optional, for when you want to change something:

```bash
php artisan vendor:publish --tag="sync-modeltocrm-config"
php artisan vendor:publish --tag="sync-modeltocrm-migrations"
```

## 📖 Usage

### Set up a model

```php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Wazza\SyncModelToCrm\Http\Controllers\CrmProviders\HubSpotController;
use Wazza\SyncModelToCrm\Traits\ShouldSyncToCrmOnDelete;
use Wazza\SyncModelToCrm\Traits\ShouldSyncToCrmOnSave;

class User extends Model
{
    use SoftDeletes, ShouldSyncToCrmOnSave, ShouldSyncToCrmOnDelete;

    // The CRM object type of this model
    public $syncModelCrmRelatedObject = 'contact';

    // What to sync: local attribute => CRM property
    public $syncModelCrmPropertyMapping = [
        'hubspot' => [
            'name' => 'firstname',
            'email' => 'email',
        ],
    ];

    // How to recognise an existing CRM record: local attribute => CRM property
    public $syncModelCrmUniqueSearch = [
        'hubspot' => [
            'email' => 'email',
        ],
    ];

    // Extra CRM properties for new and restored records
    public $syncModelCrmActiveRules = [
        'hubspot' => [
            'hs_lead_status' => 'OPEN',
        ],
    ];

    // What to do on a delete
    public $syncModelCrmDeleteRules = [
        'soft_delete' => [
            'hubspot' => ['hs_lead_status' => 'UNQUALIFIED'],
        ],
        'hard_delete' => [
            'hubspot' => false, // true = archive the CRM record
        ],
    ];

    // Which related models to associate
    public $syncModelCrmAssociateRules = [
        [
            'assocMethod' => 'entity',
            'provider' => [
                'hubspot' => [
                    [
                        'association_category' => HubSpotController::ASSOCIATION_CATEGORY__HUBSPOT_DEFINED,
                        'association_type_id' => HubSpotController::ASSOCIATION_TYPE_ID__CONTACT_TO_COMPANY,
                    ],
                ],
            ],
        ],
    ];

    public function entity()
    {
        return $this->belongsTo(Entity::class);
    }
}
```

That's it: saving, deleting or restoring a `User` now updates HubSpot. The related `Entity` needs its own mapping too. For the other CRMs, see [Using Pipedrive](#using-pipedrive), [Using Salesforce](#using-salesforce), [Using Zoho CRM](#using-zoho-crm) and [Using monday.com](#using-mondaycom).

### Model properties

All properties must be `public`.

| Property | Required | Description |
| --- | --- | --- |
| `$syncModelCrmPropertyMapping` | Yes | Local attributes and their CRM properties, per provider. Without it, the model isn't synced. |
| `$syncModelCrmUniqueSearch` | Recommended | Finds an existing CRM record when the model isn't mapped yet. All properties must match. Without it, or if a value is empty, a new record is created. |
| `$syncModelCrmRelatedObject` | Recommended | `contact`, `company`, `deal`, `ticket`, `product`, `line_item`, or a HubSpot custom object such as `2-3465404`. For Pipedrive: `person`, `organization`, `deal` or `product`. For Salesforce: `contact`, `account`, `lead`, `opportunity`, `case`, `product`, or a custom object such as `Car__c`. For Zoho CRM: `contact`, `account`, `lead`, `deal`, `case`, `product`, `vendor`, or the API name of a custom module such as `Cars`. For monday.com: a type from the `boards` config, or a board id. Can be an array with a type per provider. Defaults to the `object_table_mapping` config. |
| `$syncModelCrmEnvironment` | No | One or more environments, e.g. `['sandbox', 'production']`. Defaults to the config. |
| `$syncModelCrmActiveRules` | No | Extra CRM properties to set when a record is created or restored. |
| `$syncModelCrmDeleteRules` | No | What to do on soft and hard deletes. A missing or `false` rule does nothing. |
| `$syncModelCrmAssociateRules` | No | The relationships to associate. |

> HubSpot ignores a `lifecyclestage` that moves backwards. If you use it in your delete rules, a restore can't simply set the previous stage again.

### Choose how to sync

| | Use it to |
| --- | --- |
| `ShouldSyncToCrmOnSave` trait | Sync automatically after every create and update |
| `ShouldSyncToCrmOnDelete` trait | Sync automatically after deletes and restores |
| `HasCrmSync` trait | Sync when you decide |
| `SyncModelToCrm` facade | Sync a model without adding a trait |

The traits can be combined. With `HasCrmSync` you get these methods:

```php
$user->syncToCrm();         // create or update, the same as syncToCrmPatch()
$user->syncToCrmCreate();   // only if it isn't in the CRM yet
$user->syncToCrmUpdate();   // only if it's in the CRM
$user->syncToCrmDelete();   // after $user->delete() or $user->forceDelete()
$user->syncToCrmRestore();  // after $user->restore()
$user->syncToCrmQueued();   // create or update, on the queue

// without associations, and to one environment only
$user->syncToCrm(associations: false, environment: 'sandbox');
```

And with the facade:

```php
use Wazza\SyncModelToCrm\Facades\SyncModelToCrm;

SyncModelToCrm::setModel($user)->execute();                       // without associations
SyncModelToCrm::setModel($user)->execute(associate: true);
SyncModelToCrm::setModel($user)->throwOnFailure()->execute();
```

Anything that skips model events, such as `saveQuietly()` or a bulk `update()`, also skips the automatic sync.

### Use the queue

A sync takes one or more HTTP requests, so for production we recommend the queue:

```dotenv
SYNC_MODEL_TO_CRM_QUEUE_ENABLED=true
SYNC_MODEL_TO_CRM_QUEUE_NAME=crm
```

The automatic traits then dispatch a `SyncModelToCrmJob`. It waits for your database transaction to commit, syncs one model at a time to prevent duplicates, and retries temporary failures. `syncToCrmQueued()` always uses the queue. Hard deletes don't use the queue, because there is no model left for a worker to load. They run right after your transaction commits.

**Without the queue, a save inside a database transaction syncs before the commit**, so the CRM keeps the change if you roll back. Deletes always wait for the commit.

A record that isn't mapped yet is found or created under a [cache lock](https://laravel.com/docs/cache#atomic-locks), so that two workers can't both create the same company. Workers on several servers need a shared cache for this, such as Redis or the database.

### Sync existing models

```bash
php artisan sync-modeltocrm:sync "App\Models\User"

# Only some records, to one environment
php artisan sync-modeltocrm:sync User --id=1 --id=2 --environment=sandbox

# Let your queue workers do it
php artisan sync-modeltocrm:sync User --queue
```

Also available: `--provider`, `--without-associations` and `--chunk`. The command fails if your model doesn't use the given environment or provider.

### Associations

- `assocMethod` is a relationship that returns **a single model**, such as `belongsTo`. To associate a collection, sync it from the other side.
- A related model that isn't in the CRM yet is created first.
- **Your application is leading.** In HubSpot, associations with other records of the same object type are removed from the CRM record. For example, if a contact is linked to a second company in HubSpot, a sync removes that link unless another rule covers it.
- `ShouldSyncToCrmOnSave` skips associations, unless you set `SYNC_MODEL_TO_CRM_ON_SAVE_ASSOCIATIONS=true`.
- `HubSpotController` has constants for the common [association types](https://developers.hubspot.com/docs/api-reference/crm-associations-v4/guide).

### Using Pipedrive

Pipedrive works the same way, under the `pipedrive` key. This model syncs to both CRMs:

```php
public $syncModelCrmRelatedObject = [
    'hubspot' => 'contact',
    'pipedrive' => 'person',
];

public $syncModelCrmPropertyMapping = [
    'hubspot' => ['name' => 'firstname', 'email' => 'email'],
    'pipedrive' => [
        'name' => 'name',
        'email' => 'email',
        'phone' => 'phone',
        'loyalty_number' => 'dcf558aac1ae4e8c4f849ba5e668430d8df9be12', // a custom field
    ],
];

public $syncModelCrmUniqueSearch = [
    'hubspot' => ['email' => 'email'],
    'pipedrive' => ['email' => 'email'],
];

public $syncModelCrmAssociateRules = [
    [
        'assocMethod' => 'entity',
        'provider' => [
            'hubspot' => [/* ... */],
            'pipedrive' => true,
        ],
    ],
];
```

- **Properties** have the names of the [Pipedrive API v2](https://developers.pipedrive.com/docs/api/v1), and custom fields use their 40-character key.
- **`email` and `phone`** set the primary email and phone of a person. Others that were added in Pipedrive are kept. If the new value is already one of those, it becomes the primary one and the old primary is kept too.
- **Unique search** needs at least one of these, or a custom field: `email`, `phone` or `name` for persons, `name` or `address` for organizations, `title` for deals, and `code` or `name` for products. You can add other properties to narrow it down.
- **Associations** are fields in Pipedrive: a person has one organization, and a deal has one person and one organization. Use `true` for those, or `[['field' => 'custom field key']]` for a custom field.
- **Types are strict.** Option fields take the id of the option, and a numeric custom field needs a real number, so add a `float` or `integer` cast to your model.
- **Hard deletes** move the record to Pipedrive's deleted items, where it's removed after 30 days.
- **`null` values are skipped**, so the value in Pipedrive stays. Set `SYNC_MODEL_TO_CRM_PROVIDER_PIPEDRIVE_CLEAR_NULL_VALUES=true` to clear it instead.
- OAuth apps aren't supported, only API tokens.

### Using Salesforce

Salesforce uses the `salesforce` key:

```php
public $syncModelCrmRelatedObject = ['salesforce' => 'contact'];

public $syncModelCrmPropertyMapping = [
    'salesforce' => [
        'last_name' => 'LastName',
        'email' => 'Email',
        'loyalty_number' => 'Loyalty_Number__c', // a custom field
    ],
];

public $syncModelCrmUniqueSearch = [
    'salesforce' => ['email' => 'Email'],
];

public $syncModelCrmAssociateRules = [
    ['assocMethod' => 'entity', 'provider' => ['salesforce' => true]],
];
```

To connect, create an [external client app](https://help.salesforce.com/s/articleView?id=xcloud.external_client_apps.htm) in Salesforce with the OAuth client credentials flow enabled, and choose the user it runs as. That user needs access to the objects and fields you sync. The package requests and renews the access tokens itself, and keeps them encrypted in your cache.

- **The url is your My Domain url**, such as `https://yourcompany.my.salesforce.com`, or `https://yourcompany--uat.sandbox.my.salesforce.com` for a sandbox.
- **Properties** are the API names of the fields. The package looks up their types, and converts your values to match.
- **Map the required fields**, or creating fails: `LastName` for contacts, `LastName` and `Company` for leads, `Name` for accounts, and `Name`, `StageName` and `CloseDate` for opportunities. Your organization can require more.
- **Unique search** works with any field that can be filtered, so not with long text. The oldest match is used.
- **Associations** are lookup fields in Salesforce. Use `true` to link a contact, opportunity or case to its account, or a case to its contact. For other links, use `[['field' => 'Reseller__c']]`.
- **Duplicate rules** in Salesforce can block a create. That's reported as a failed sync, and nothing is overwritten.
- **Hard deletes** move the record to the Recycle Bin.
- **`null` values are skipped**, so the value in Salesforce stays. Set `SYNC_MODEL_TO_CRM_PROVIDER_SALESFORCE_CLEAR_NULL_VALUES=true` to clear it instead.
- **New fields** are picked up automatically. After changing the type of an existing field, run `php artisan cache:clear`, as types are cached for a day.

### Using Zoho CRM

Zoho CRM uses the `zohocrm` key:

```php
public $syncModelCrmRelatedObject = ['zohocrm' => 'contact'];

public $syncModelCrmPropertyMapping = [
    'zohocrm' => [
        'last_name' => 'Last_Name',
        'email' => 'Email',
        'loyalty_number' => 'Loyalty_Number', // a custom field
    ],
];

public $syncModelCrmUniqueSearch = [
    'zohocrm' => ['email' => 'Email'],
];

public $syncModelCrmAssociateRules = [
    ['assocMethod' => 'entity', 'provider' => ['zohocrm' => true]],
];
```

To connect:

1. Create a **Self Client** in the [Zoho API console](https://api-console.zoho.com), and copy its client id and secret.
2. Generate a code with the scope `ZohoCRM.modules.ALL,ZohoCRM.settings.fields.READ,ZohoCRM.coql.READ`, and choose the organization to sync with.
3. Exchange the code for a refresh token before it expires, which can be within minutes:

```bash
curl https://accounts.zoho.com/oauth/v2/token \
  -d grant_type=authorization_code -d client_id=xxx -d client_secret=xxx -d code=xxx
```

The refresh token doesn't expire. The package uses it to request access tokens, and keeps those encrypted in your cache.

- **The url is the Zoho Accounts url of your data center**: `https://accounts.zoho.com`, `.eu`, `.in`, `.com.au`, `.jp`, `.com.cn` or `.sa`, or `https://accounts.zohocloud.ca` for Canada. Use the same one in the command above.
- **A sandbox needs its own refresh token.** The token decides which organization is used, so check it before your first sync.
- **Share the cache between your servers.** Zoho allows 10 new access tokens in 10 minutes, so don't use the `array` cache driver.
- **Properties** are the API names of the fields, with the exact same capitals (Setup > Developer Hub > APIs & SDKs > API Names). The package looks up their types, and converts your values to match.
- **Map the required fields**, or creating fails: `Last_Name` for contacts and leads, `Account_Name` for accounts, `Deal_Name` and `Stage` for deals, `Product_Name` for products, and `Subject`, `Status` and `Case_Origin` for cases. Your organization can require more.
- **Unique search** is an exact match that ignores capitals. Encrypted text fields and multi-select picklists can't be searched. The oldest match is used.
- **Associations** are lookup fields in Zoho. With `true`, the package finds the field that refers to the other module, such as `Account_Name` for a contact. If there's more than one, use `[['field' => 'Reseller']]`.
- **Unique fields** in Zoho can block a create. That's reported as a failed sync, and nothing is overwritten.
- **`null` values are skipped**, so the value in Zoho stays. Set `SYNC_MODEL_TO_CRM_PROVIDER_ZOHOCRM_CLEAR_NULL_VALUES=true` to clear it instead.
- **New fields** are picked up automatically. After changing the type of an existing field, run `php artisan cache:clear`, as types are cached for a day.

### Using monday.com

monday.com has no fixed objects: a record is an item on a board, and its properties are columns. So first tell the package which board has your contacts, accounts, leads and deals. A board's id is the number in its url.

```dotenv
SYNC_MODEL_TO_CRM_PROVIDER_MONDAY_PRODUCTION_TOKEN=xxx
SYNC_MODEL_TO_CRM_PROVIDER_MONDAY_PRODUCTION_BOARD_CONTACT=1234567890
SYNC_MODEL_TO_CRM_PROVIDER_MONDAY_PRODUCTION_BOARD_ACCOUNT=1234567891
```

You can add other types to `boards` in the config. Then use the `monday` key, with the column ids as properties:

```php
public $syncModelCrmRelatedObject = ['monday' => 'contact'];

public $syncModelCrmPropertyMapping = [
    'monday' => [
        'name' => 'name', // required, the name of the item
        'email' => 'contact_email',
        'loyalty_number' => 'text_mkabc123',
    ],
];

public $syncModelCrmUniqueSearch = [
    'monday' => ['email' => 'contact_email'],
];

public $syncModelCrmAssociateRules = [
    ['assocMethod' => 'entity', 'provider' => ['monday' => true]],
];
```

Copy your token in monday.com under **Developers > API token**. To see the column ids of a board, run this in the [API playground](https://developer.monday.com/api-reference/docs/api-playground):

```graphql
query { boards(ids: 1234567890) { columns { id title type } } }
```

- **Column ids can differ per board**, but your mapping is the same for every environment. So a sandbox board needs the same column ids. Try duplicating the real board, and check the ids afterwards.
- **The user of the token must see the whole board.** An item that's hidden from that user looks like it doesn't exist, so it would be created again.
- **Unique search** works with the name, email, phone, text, long text, number and status columns. It's an exact match that ignores capitals. If more than one item matches, the lowest id is used.
- **Phone numbers** need their country code, such as `+12025550169`. To also set the flag, map an attribute that returns `['phone' => '+12025550169', 'countryShortName' => 'US']`.
- **Status and dropdown** columns take the text of a label that exists on the board.
- **Other columns**, such as people or location, take an array in the [format of monday.com](https://developer.monday.com/api-reference/reference/column-types-reference).
- **Associations** use connect boards columns. With `true`, the package finds the column that's connected to the other board. If there's more than one, use `[['field' => 'connect_boards_1']]`. Links to other items of that board are removed, and links to other boards are kept.
- **Moved items** aren't created again. If someone moves an item to another board, its syncs fail until you change the mapping.
- **`null` values are skipped**, so the value in monday.com stays. Set `SYNC_MODEL_TO_CRM_PROVIDER_MONDAY_CLEAR_NULL_VALUES=true` to clear it instead.
- **API versions expire.** monday.com releases one every quarter and supports each for a limited time. Set `SYNC_MODEL_TO_CRM_PROVIDER_MONDAY_API_VERSION` to move to a newer one.

### Value conversion

For HubSpot. Pipedrive keeps numbers and booleans as they are, and has no milliseconds in its dates. For Salesforce, Zoho CRM and monday.com, the type of the field decides the format.

| Local value | Sent to HubSpot |
| --- | --- |
| `date` cast | `2026-03-04` |
| Any other date object | UTC, `2026-03-04T05:06:07.000Z` |
| Boolean | `true` or `false` |
| Enum | Its value |
| List | Separated by semicolons, for multiple checkboxes |
| `null` | `null`. Set `SYNC_MODEL_TO_CRM_PROVIDER_HUBSPOT_CLEAR_NULL_VALUES=true` to send an empty string, which is how HubSpot documents clearing a property |

Only properties that differ from HubSpot are sent.

## 🛠️ Advanced

### Handling failures

A failed CRM request is logged and fires an event. To get an exception as well, use `throwOnFailure()` or set `SYNC_MODEL_TO_CRM_THROW_EXCEPTIONS=true`.

| Exception | When |
| --- | --- |
| `CrmApiException` | The CRM rejected a request, or didn't answer. Has `getStatusCode()`, `getResponseBody()` and `isRetryable()` |
| `ConfigurationException` | Something is set up incorrectly. Always thrown |
| `SyncModelToCrmException` | The base class of both |

### Events

| Event | Properties |
| --- | --- |
| `ModelSyncedToCrm` | `model`, `provider`, `environment`, `action`, `crmObjectId` |
| `ModelSyncToCrmFailed` | `model`, `provider`, `environment`, `exception` |

```php
use Illuminate\Support\Facades\Event;
use Wazza\SyncModelToCrm\Events\ModelSyncToCrmFailed;

Event::listen(function (ModelSyncToCrmFailed $event) {
    // notify your team
});
```

### Find the CRM id of a model

```php
use Wazza\SyncModelToCrm\Models\SmtcExternalKeyLookup;

$hubspotId = SmtcExternalKeyLookup::object($user->getTable(), $user->id)
    ->where('ext_provider', 'hubspot')
    ->where('ext_environment', 'production')
    ->value('ext_object_id');
```

### Configuration

Every setting has an environment variable. See [.env.example](.env.example) for the full list, and [config/sync_modeltocrm.php](config/sync_modeltocrm.php) for the details.

| Variable | Default | Description |
| --- | --- | --- |
| `SYNC_MODEL_TO_CRM_ENABLED` | `true` | Set to `false` to send nothing, e.g. locally or in your tests |
| `SYNC_MODEL_TO_CRM_ENVIRONMENT` | `production` | The default environment |
| `SYNC_MODEL_TO_CRM_QUEUE_ENABLED` | `false` | Run automatic syncs on the queue |
| `SYNC_MODEL_TO_CRM_THROW_EXCEPTIONS` | `false` | Throw when a CRM request fails |
| `SYNC_MODEL_TO_CRM_HTTP_MAX_RETRIES` | `2` | Retries for rate limits and temporary server errors |
| `SYNC_MODEL_TO_CRM_LOG_LEVEL` | `1` | `0` = nothing, `1` = failures, `3` = everything |

### Adding a CRM Provider

1. Create a class that implements `Wazza\SyncModelToCrm\Http\Contracts\CrmControllerInterface`. Use `PipedriveController` as the example, and its `InteractsWithCrm` trait for the http client, retries and helpers.
2. Throw a `CrmApiException` when a request fails. Only leave the object item empty when the record really doesn't exist, otherwise you'll create duplicates.
3. Optionally implement `SupportsRestore`.
4. Add it to `api.providers` in the config, and use its name in your models:

```php
'mycrm' => [
    'controller' => App\Crm\MyCrmController::class,
    'object_table_mapping' => ['Contact' => 'user'],
    'production' => ['access_token' => env('MYCRM_TOKEN')],
],
```

## 🔄 Upgrading from v1.2

There are no database changes, and your models keep working. Please check these points:

- **Delete, restore and create-only syncs now work.** In v1.2, `syncToCrmDelete()`, `syncToCrmRestore()` and `syncToCrmCreate()` ran a create or update instead. If you call them, your delete and active rules now take effect, and `hard_delete => true` archives records.
- **The default log level is now 1** instead of 3. Set `SYNC_MODEL_TO_CRM_LOG_LEVEL=3` to see everything again.
- **`CrmSyncController` is no longer a singleton.** Chain the calls on one instance, rather than calling `app(CrmSyncController::class)` for each step.
- **A `baseuri` in your config is now used.** It was ignored before. Leave it at the default unless you use a proxy.
- **Did you publish the config?** Then copy the new `pipedrive`, `salesforce`, `zohocrm` or `monday` section from [the package's config](config/sync_modeltocrm.php) before using that CRM. Your `api` section replaces the default one completely.
- **The HubSpot client can now be v10 up to v15.** If your own code uses the client, pin the version you need with `composer require hubspot/api-client:^10.2`.

See the [changelog](CHANGELOG.md) for everything else.

## 🐛 Troubleshooting

| Problem | Solution |
| --- | --- |
| Nothing happens | Set the log level to `3` and check the log. The mapping may be missing, or not `public` |
| "No provider controller found for `pipedrive`", `salesforce`, `zohocrm` or `monday` | Your published config is from an older version. See [Upgrading](#-upgrading-from-v12) |
| Status 401 | The token of that environment is missing or wrong. Run `php artisan config:clear` after changing `.env` |
| Status 403 | The HubSpot app is missing a scope for this object, or the CRM doesn't allow it for this user or account |
| "has no field" | The Salesforce or Zoho field name is wrong, or the user has no access to the field |
| "No monday.com board configured" | Add the board id of this object type to `.env` or the `boards` config |
| "OAUTH_SCOPE_MISMATCH" | The Zoho refresh token misses a scope. Generate a new one, see [Using Zoho CRM](#using-zoho-crm) |
| Status 400 | A mapped property doesn't exist in the CRM, or has an invalid value. Log level `3` shows the CRM's explanation |
| Duplicate records | Set `$syncModelCrmUniqueSearch`, and use the queue so that a model isn't synced twice at the same time |
| Queued syncs don't run | Start a worker for the right queue: `php artisan queue:work --queue=crm` |

```bash
tail -f storage/logs/laravel.log | grep sync-modeltocrm
```

## 🧪 Testing

```bash
composer test
```

The tests run the real providers against fake responses, so they need no account or token.

## 🤝 Contributing

Contributions are welcome! Please see [CONTRIBUTING.md](CONTRIBUTING.md) for details. Coding agents should start with [AGENTS.md](AGENTS.md).

## 🛡️ Security

Please review our [security policy](SECURITY.md) for reporting security vulnerabilities, and for tips on using this package safely.

## ☕ Support

If this package helps you, consider [buying me a coffee](https://coff.ee/wazzac)!

## 👨‍💻 Author

**Warren Coetzee**
- Website: [wazzac.dev](https://www.wazzac.dev)
- GitHub: [@wazzac](https://github.com/wazzac)

## 📜 License

This package is open-sourced software licensed under the [MIT license](LICENSE).

---

**Made with ❤️ for the Laravel community**
