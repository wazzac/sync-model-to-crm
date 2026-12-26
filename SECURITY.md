# Security Policy

## Supported Versions

| Version | Supported          |
| ------- | ------------------ |
| 1.x     | :white_check_mark: |
| < 1.0   | :x:                |

## Reporting a Vulnerability ⚠️

Please **don't** open a public issue for a security problem. Email `warren.coetzee@gmail.com` instead, with:

- The type of vulnerability and its impact
- The affected file(s) and version
- Steps to reproduce it, or a proof of concept if you have one

Please allow reasonable time for a fix before disclosing it publicly. We're happy to credit you ~Thanks

## Using This Package Safely

- **Access tokens**: keep them in `.env`, never in version control. Use a separate token for each environment, and give the HubSpot app only the scopes it needs: read and write for the objects you sync. A Pipedrive API token has all the permissions of its user, so create a dedicated user for it. A Salesforce app has the permissions of the user it runs as, so do the same there. The same goes for Zoho: a refresh token doesn't expire, so revoke it when it's no longer used. A monday.com token has all the permissions of its user as well.
- **Cache**: Salesforce and Zoho access tokens are cached, encrypted with your `APP_KEY`.
- **Personal data**: only map the properties your CRM really needs. Everything in `$syncModelCrmPropertyMapping` leaves your application.
- **Logging**: property values and tokens are not logged. Log level 3 does include the CRM's own error messages, which can repeat a rejected value, so use level 0 or 1 in production.
- **Exceptions**: the message of a `CrmApiException` has no personal data, but `getResponseBody()` and the previous exception can. Keep that in mind for your error tracker.
- **Test environments**: set `SYNC_MODEL_TO_CRM_ENABLED=false` where nothing should reach a CRM.
