# Release Notes

## v1.3.0 `2026-12-26` - Reliability Release 🛠️

This release fixes several bugs that could create duplicate CRM records or skip syncs without a warning. **Upgrading is recommended for all users.** There are no database changes. See [Upgrading from v1.2](README.md#-upgrading-from-v12) for what to check.

### Fixed

- **Failed requests could create duplicates.** Any error while loading a record, such as a timeout, rate limit or expired token, was treated as "not found", so the record was created again. Only a record that really doesn't exist is now created.
- **Delete, restore and create-only syncs never ran.** `syncToCrmDelete()`, `syncToCrmRestore()` and `syncToCrmCreate()` did a create or update instead, because the default actions were never cleared.
- **An unrelated CRM record could be overwritten.** Without unique search filters, HubSpot was searched without any filter and the first result was used. An empty filter value is now never searched for either.
- **New records weren't mapped.** The id of a created record was lost, so the mapping was only saved by a later sync, and associations failed right after a create.
- **A record removed from the CRM was created again on every save**, because its old mapping was never replaced.
- **State leaked between syncs.** The controller was a singleton, so actions of one sync carried over to the next, and the log identifier kept growing in queue workers and Octane.
- **Two syncs at the same time could both create the same record**, for example the company of two contacts. Creating a record now uses a cache lock.
- **A hard or soft delete that was rolled back still reached the CRM.** Deletes now wait for the database transaction to commit.
- Unique search filters with a `date` cast were searched as a UTC time, so an existing record could be missed.
- Personal data in the response of HubSpot could end up in the log and the `failed_jobs` table through the original client exception.
- Passing an array of environments or providers skipped all of them.
- Restoring a model didn't apply its active rules.
- Creating a record failed for models without `$syncModelCrmActiveRules`.
- Setting a delete rule to `false` threw an exception instead of disabling it, and hard deletes were never possible.
- Delete and restore syncs crashed for models without `SoftDeletes`.
- Associations were deleted and created again on every sync when HubSpot had added its own association types. They are now added before old ones are removed, so a failure can't leave a record without any.
- Two association rules for the same object type removed each other's associations.
- Associations were loaded from a wrong paging position, so existing ones could be missed.
- Models with a primary key that isn't named `id` are now supported.
- The `SyncModelToCrm` facade and `StringHelper::hash()` didn't work at all.
- `SmtcExternalKeyLookup::viaObjectCreate()` ignored the provider and environment, and its factory didn't work outside this package.
- The `object_table_mapping` config now also matches plural table names, such as `users`.
- The migration is now anonymous, so its class name can't conflict with yours.

### Added

- **Pipedrive support**, for persons, organizations, deals and products. It uses version 2 of the Pipedrive API. See [Using Pipedrive](README.md#using-pipedrive).
- **Salesforce support**, for contacts, accounts, leads, opportunities, cases, products and custom objects. It logs in with the OAuth client credentials flow. See [Using Salesforce](README.md#using-salesforce).
- **Zoho CRM support**, for contacts, accounts, leads, deals, cases, products, vendors and custom modules. It uses version 8 of the Zoho CRM API. See [Using Zoho CRM](README.md#using-zoho-crm).
- **monday.com support**, for items on any board, including those of monday CRM. See [Using monday.com](README.md#using-mondaycom).
- `$syncModelCrmRelatedObject` can be an array with a type per provider, so one model can sync to several CRMs.
- `InteractsWithCrm` trait, with the http client, retries and helpers for custom providers.
- **Laravel 13 support**, and HubSpot client v10 up to v15.
- **Deals, tickets, products, line items and custom objects**, besides contacts and companies, plus more association type constants.
- **Queue support** with `SyncModelToCrmJob`, `syncToCrmQueued()` and `SYNC_MODEL_TO_CRM_QUEUE_ENABLED`.
- **`ShouldSyncToCrmOnDelete`** trait, to automatically sync deletes and restores.
- **`sync-modeltocrm:sync`** command, to sync existing models.
- **`ModelSyncedToCrm` and `ModelSyncToCrmFailed`** events.
- **Typed exceptions**, `throwOnFailure()` and `SYNC_MODEL_TO_CRM_THROW_EXCEPTIONS`.
- `SYNC_MODEL_TO_CRM_ENABLED`, to turn all syncing off.
- Automatic retries for rate limits and temporary server errors, and timeouts for all requests.
- Conversion of dates, booleans, enums and arrays to the format that HubSpot expects.
- If HubSpot reports that a record already exists, that record is updated instead.
- `SYNC_MODEL_TO_CRM_PROVIDER_HUBSPOT_CLEAR_NULL_VALUES`, to clear HubSpot properties when the local value is `null`.
- `AGENTS.md`, `CLAUDE.md`, `.env.example`, `.gitattributes` and a CI workflow.
- A real test suite: from 6 tests, 2 of them placeholders, to 330.

### Changed

- Only properties that differ from the CRM are sent, and no update is sent when nothing changed.
- **Property values are no longer logged**, and the default log level is now `1` instead of `3`.
- `CrmSyncController` is resolved as a new instance each time, and is no longer based on Laravel's routing controller.
- The access tokens have no placeholder default any more. A missing token is logged as a failed sync.
- The host of the `baseuri` config is now used. It was ignored before.
- All Composer dependencies updated, which resolves the known security advisories in the development lock file. The abandoned `laravel/legacy-factories` is removed.
- `composer.json` now requires `laravel/framework` instead of `illuminate/support`, as the package already used more than the latter, and its support links are corrected.

## v1.2.0 `2025-06-17`

### Added

- Introduced `ShouldSyncToCrmOnSave` to automatically initiate CRM sync after model save.

### Changed

- Renamed `CrmTrait` to `HasCrmSync` in `namespace Wazza\SyncModelToCrm\Traits;`.
- Renamed `CrmController` to `CrmSyncController` in `namespace Wazza\SyncModelToCrm\Http\Controllers;`.
- Enhanced inline documentation in both trait files to better explain their use cases.
- Updated code to use the singleton instance for CRM sync instead of creating new instances. e.g. `app(CrmSyncController::class)` instead of `new CrmSyncController()`

### Important changes from v1.1.0
- Bulk update `CrmTrait` to `HasCrmSync` for all `Wazza\SyncModelToCrm\Traits\HasCrmSync` used files.

## v1.1.0 `2025-06-04`

### Stable Release 🚀

Our first stable release. The package has been in beta for a few months without any major issues. We will keep on improving the codebase and continue to add more sync functionality.

- Added the ability for the `smtc_external_key_lookup` mapping table to support both `uuid` and `int` foreign keys.
- Fixed a bug in the `HasCrmSync` file where the Model instance was not given but the Model name (string).
- Fixed PHP class types.
- Documentation updates.

## v1.0.0-beta `2024-09-06`

### Beta Release 🥳

Although only supporting `User` (Contact) and `Entity` (Company) synchronization for now, it should be working as intended.

## v0.3.0-alpha `2024-07-19`

Moving closer to Beta release. The aim for this release is to complete all unit testing and finalize a few loose ends.

### Added

-   `CODE_OF_CONDUCT.md` file.
-   `CONTRIBUTING.md` file.
-   `SECURITY.md` file.
-   Unit tests.

### Updated

-   Composer packages.

## v0.2.0-alpha `2024-07-04`

This marks the initial Alpha release of the project. The codebase is functional, though unit tests have not yet been implemented. Documentation remains incomplete, and several development tasks are still pending. Further Alpha updates will be released soon.

### Added

-   **all files**: First official deployment _(...as Alpha release)_.
