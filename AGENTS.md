# AGENTS.md

Guidance for coding agents working in this repository. This is the single shared source of truth: tool-specific files such as `CLAUDE.md` point here, so add anything that applies to every agent to this file.

## Project

`wazza/sync-model-to-crm`: a Laravel 12 and 13 package (PHP ^8.2, namespace `Wazza\SyncModelToCrm`) that keeps Eloquent models in sync with CRM records. It supports HubSpot, Pipedrive, Salesforce, Zoho CRM and monday.com.

This package writes to other people's live CRM data. A wrong match overwrites somebody's customer, and a missed match creates a duplicate. Treat changes to loading, matching, association removal and deleting with particular care.

## Commands

```bash
composer install

composer test                                  # all tests (vendor/bin/pest)
composer test-coverage                         # needs a coverage driver
vendor/bin/pest tests/Feature/SyncTest.php     # one file
vendor/bin/pest --filter="conflict"            # tests by name
composer validate --strict                     # also runs in CI
composer audit                                 # also runs in CI
```

- There is no linter or static analyser. Follow the style of the surrounding code.
- `composer.lock` is generated on PHP 8.5 and needs PHP 8.4 or higher to install, because of Pest 5. To test an older stack, use `composer update` with narrower constraints in a copy of the repo.
- CI covers PHP 8.2 to 8.5, Laravel 12 and 13, and HubSpot client 10.2, 13 and 15.

## Architecture

### Request flow

1. **Entry points**: the traits `HasCrmSync` (manual), `ShouldSyncToCrmOnSave` and `ShouldSyncToCrmOnDelete` (automatic), the `SyncModelToCrm` facade, the `sync-modeltocrm:sync` command, and `Jobs/SyncModelToCrmJob`. The automatic traits go through `Helpers/CrmSyncDispatcher`, which picks the queue or an inline sync.
2. **`Http/Controllers/CrmSyncController`** is the provider-independent service. Despite the namespace it isn't an HTTP controller, and the package has no routes. It loops over the model's environments and providers, decides on the action, and maintains the id mapping and associations.
3. **`Http/Controllers/CrmProviders/HubSpotController`**, **`PipedriveController`**, **`SalesforceController`**, **`ZohoController`** and **`MondayController`** implement `Http/Contracts/CrmControllerInterface`, and are the only code that talks to a CRM. They share `Concerns/InteractsWithCrm`: the loaded records, http client, timeouts and retries.
4. **`Models/SmtcExternalKeyLookup`** maps a local model to its CRM record, per provider and environment.

### Which action runs

`CrmSyncController::applyAction()` runs at most one action:

| CRM record | Requested | Model state | Result |
| --- | --- | --- | --- |
| Not found | create | any | create |
| Found | update | any | update |
| Found | delete | soft deleted | `delete(true)`: applies the `soft_delete` properties |
| Found | delete | hard deleted (`exists` is false) | `delete(false)`: archives, if the `hard_delete` rule is on |
| Found | restore | not deleted | `restore()`, or `update()` for providers without `SupportsRestore` |

### Finding the CRM record

By the mapped id first. If the CRM returns 404, or there is no mapping, by the unique search filters. In HubSpot, a `409` on create that names an existing id updates that record instead, because new records take a moment to show up in HubSpot's search.

### Errors

- `ConfigurationException` always throws, because retrying can't fix it.
- `CrmApiException` is logged, announced with `ModelSyncToCrmFailed` and by default not thrown, so a CRM outage never stops a model from being saved. The queue job uses `throwOnFailure()`, so the queue can retry. With several failures a retryable one is thrown.
- A **value** that can't be searched is a `CrmApiException` with status 400, because one odd record must not break a save or a backfill. A **column or field type** that can't be searched is a `ConfigurationException`.
- Both extend `SyncModelToCrmException`.

### Pipedrive

- Uses **API v2** with plain Guzzle. The v1 endpoints are out of support since August 2026, and the official PHP client only allows Guzzle 7. The OpenAPI spec is at `https://developers.pipedrive.com/docs/api/v1/openapi-v2.yaml`.
- **Search results are only candidates.** The search takes one term, can't target one custom field and returns summaries, so `search()` loads the complete records and checks every filter itself.
- **A deleted record exists for another 30 days** with `is_deleted`, and counts as not found.
- **`emails` and `phones` are replaced as a whole**, so `replacePrimary()` must keep the other items, also the primary one if the person was matched by a secondary email.
- **There is no association API.** `associate()` sets a field such as `org_id`.
- **Types are strict**: numeric strings are rejected, so `propertyValue()` converts the known numeric fields.
- **Redirects are off**, because Guzzle would forward the `x-api-token` header to another host.

### Salesforce

- Uses the **REST API** with plain Guzzle. The official guide is a PDF: `https://resources.docs.salesforce.com/latest/latest/en-us/sfdc/pdf/api_rest.pdf`. The docs website blocks automated requests.
- **`setup()` sends requests**: a login and a describe of the object, because values and SOQL literals depend on the field type. Both are cached, the token encrypted. A `401` gets a new token once.
- **SOQL is built as text**, so `soqlLiteral()` must escape or check every value, and `fieldType()` must accept every field name first.
- **Only a 404 with `NOT_FOUND` or `ENTITY_IS_DELETED` counts as not found.** A wrong url gives a 404 too.
- **A create returns only the id, and an update nothing**, so the loaded record is updated locally.
- **There is no association API.** `associate()` sets a lookup field such as `AccountId`.
- **`UNABLE_TO_LOCK_ROW` and `REQUEST_LIMIT_EXCEEDED` are temporary**, although their status is 400 and 403. Hence `$retryable` in `CrmApiException`.

### Zoho CRM

- Uses **API v8** with plain Guzzle, under the provider key `zohocrm`. The docs are at `https://www.zoho.com/crm/developer/docs/api/v8/`.
- **Never use the Search API to find a record.** Its `equals` works like "contains", so `ABC` also returns `ABC Inc`. `load()` uses COQL, and compares every result itself.
- **COQL has no documented way to escape a quote**, so `coqlCondition()` never sends one. It searches for a part of the text with `like` instead. If there are too many results to compare, it throws.
- **Load by id with the list and its `ids` filter**: a missing record is a clear `204`, and `converted=both` includes converted leads. It allows 50 fields per request.
- **Errors can have a successful status.** A failed login is a `200` with `error`, and a failed record can be in a `207`. `errorCodes()` finds them all.
- **Only refresh the token for `TOKEN_ERRORS`.** A missing scope is a `401` too, and Zoho allows 10 new tokens in 10 minutes.
- **There is no association API.** `associate()` sets a lookup field, which `lookupField()` finds in the field metadata.

### monday.com

- Uses the **GraphQL API** with plain Guzzle. Every docs page has a Markdown version (add `.md`), and the public schema is at `https://api.monday.com/v2/get_schema?format=sdl`. Validate the query constants against it after changing them.
- **An object type is a board**, from `boards` in the config. A numeric type is a board id.
- **Never use `items_page_by_column_values`.** It matches the display text of an email column, not the address, so it would miss items. `searchRule()` uses `contains_text`, and `load()` compares the complete values.
- **Errors have status 200**, sometimes with partial data. Any error throws, except when `create_item` returned an id: the item exists then, so its id must be mapped.
- **Every request has an `Idempotency-Key`**, so `shouldRetry()` can retry a create after a server error too. Always use a new key for a new request, because monday.com replays the stored response.
- **Archived and deleted items can still be loaded**, so check `state`. An item on another board throws, because creating it again would be a duplicate.
- **Connect boards columns hold many links**, also to other boards. `associate()` only removes links to the target's board.
- **The date `value` is UTC**, but its `text` is in the timezone of the user.

## Rules

- **Never treat an API error as "not found".** Only a real 404 or an empty search result may lead to a create. Anything else must throw, otherwise an outage creates duplicates.
- **Never search with an empty filter value or without filters.** The CRM could return an unrelated record, which would then be overwritten.
- **Never log property values or tokens, or put them in exception messages.** Log property names. The CRM's own error messages can repeat values, so they are only logged at level 3. Never add a client exception as the previous one either, because Laravel writes the whole chain to the log and `failed_jobs`: use `noResponse()`. Tests check this.
- **Don't make `CrmSyncController` a singleton.** It holds the state of one sync, which would leak into the next in queue workers and Octane.
- **Call the HubSpot client with named arguments.** Client v14 swapped the first two parameters of `update()`, and both are strings.
- **Don't add methods to `CrmControllerInterface`** in a minor release, because it breaks custom providers. Use an optional interface such as `SupportsRestore`.
- **Only retry a create after a 429.** After a server error the record may exist already. The exception is a request with an `Idempotency-Key`, if the CRM supports that.

## Behaviour to keep in mind

- **Associations are led by the local model.** `associate()` removes the record's other associations of the same object type. `$keepObjectIds` protects targets of other rules, and `null` disables removal when not every target is known. New associations are added before old ones are removed.
- **HubSpot adds its own association types** (unlabeled and primary), so extra remote types count as a match.
- **`update()` sends only the properties that differ** from the loaded record. `null`, an empty string and a missing property are equal.
- **Hard deletes never use the queue**, because a worker can't load the model any more. Inline deletes wait for the commit, inline saves don't.
- **`whileLocked()` covers finding or creating an unmapped record.** Associations run outside the lock, so that two syncs can't wait for each other. There is no lock inside a transaction, where other syncs can't see the mapping anyway.
- **A restore with both automatic traits syncs twice**: Eloquent's `restore()` saves the model first.
- **`object_type` in the mapping table is the model's table name**, not its class. Renaming a table orphans its mappings.
- **The `object_id` column type is chosen at migration time** from `db.primary_key_format`, and applies to all models.
- **`mergeConfigFrom()` is shallow.** An app with an older published config misses new nested keys, so always read those with a default.
- **HubSpot ignores a `lifecyclestage` that moves backwards** unless the property is cleared first.

## Conventions

- Include a test with code changes. Tests use Pest and in-memory SQLite through Testbench.
- `tests/Fixtures/FakeHubSpotController.php` runs the real HubSpot client against queued responses, and `FakePipedriveController.php`, `FakeSalesforceController.php`, `FakeZohoController.php` and `FakeMondayController.php` share its queue and history. Queue them with the helpers in `tests/Pest.php` (`hubspot()`, `record()`, `found()`), and assert on `sent()` and `sentBody()`. A request without a queued response fails.
- Prefix PR titles with `Feat` or `Fix` (`CONTRIBUTING.md`).
- CI runs on `main` and `develop/**`. Release work uses `develop/vX.Y.Z` branches, with commit messages prefixed by the branch name.
- Record user-facing changes in `CHANGELOG.md` under the release version, and keep `README.md`, `.env.example` and the config comments accurate when behaviour changes.
