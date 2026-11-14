# Authentication, tokens and throttling
Module: module-plenty-core
Tags: auth, token, login, refresh, invalid_grant, session, throttling, 429, rate limit, credentials

## How authentication works

Login is `POST {url}/rest/login` with the API user's credentials; PlentyONE returns an access token (Bearer JWT, 24 hours), a refresh token, the token type, and since September 2026 the session counters `concurrent_sessions` and `max_current_sessions` plus `user_id`. Refresh is `POST /rest/login/refresh`. Tokens are stored in `core_config_data` under `plenty/client_config/access_token`, `refresh_token`, `token_type`, `token_expires_in`; the token age is the row's `updated_at` (snapshot: `client.token_last_updated_at`, `token_age_seconds`, `token_expired`). Before each request the client re-authenticates when the token expires within the next 60 minutes, which is why tokens refresh roughly every 23 hours. On 401 the client re-authenticates once and retries.

## September 2026 PlentyONE auth changes

Expired, rotated or revoked refresh tokens now return HTTP 400 `invalid_grant` instead of 401; the connector falls back to a credential login. Throttled responses carry `Retry-After`. PlentyONE enforces a session pool per API user (`x-session-expiration`, sliding window of about one hour); every credential login consumes a session. Give the connector a dedicated PlentyONE API user that no other tool shares, otherwise sessions run out when several systems log in.

## Sync suddenly stopped, everything fails with invalid_grant or unauthorized

Order of checks: (1) module versions, the legacy client below 2.1.7 retried a dead refresh token forever; (2) `client.has_access_token` and `has_refresh_token` in the snapshot, missing tokens mean the last refresh wiped them; (3) token age against `token_expires_in`; (4) regenerate tokens with `plenty:client:token` (it prints the stored tokens; its generate option performs a fresh login); if the stored refresh token is dead and regeneration keeps failing, delete the two token rows from `core_config_data`, flush cache and log in again; (5) `plenty:client:test` to confirm connectivity.

## Sessions exhausted

Symptom: many of the API user's sessions in use, sporadic failures around the same time each day, `max_current_sessions` reached. Cause on legacy: several processes (queue consumers and crons) refresh independently inside the same pre-expiry window; the first rotates the refresh token, the others get `invalid_grant` and each falls back to a credential login, consuming a session. byte8 serialises the refresh across processes and shares the new token; legacy does not. Mitigation on legacy: restart queue consumers after any auth incident (`bin/magento queue:consumers:restart`), reduce consumer count, dedicated API user, spread heavy profile schedules.

## A long-running consumer keeps failing until it is restarted

Legacy limitation: a consumer that re-authenticated once does not re-authenticate again on a later 401 and fails every request until the process restarts; it also caches the client config in memory and never sees tokens refreshed by sibling processes. Fixed in byte8. Workaround on legacy: restart consumers.

## Throttling (HTTP 429)

PlentyONE's global call budget per account, visible in the `x-plenty-global-short-period-*` (per minute) and `x-plenty-global-long-period-*` response headers, is shared by every API consumer of that account. When exhausted PlentyONE returns 429 with `Retry-After`; the connector waits and retries up to 5 times for waits of 60 seconds or less and otherwise surfaces a `ThrottlingException` in the profile history. Not a connector bug. Check what else uses the account's API, lengthen cron intervals for heavy profiles (item import, full stock sync), reduce batch sizes, or ask PlentyONE for a higher limit; the headers reveal the current plan's budget.

## Debug switches

`plenty/api_config/debug_mode` logs successful requests; `plenty/api_config/verbose_mode` adds request payloads to error logs. Both are reported in the snapshot's `client` section. Turn verbose on for one reproduction, then off: payloads contain order and customer data.

## Credentials stop decrypting after moving environments

Magento stores the API password encrypted with the installation's crypt key. Copying the database to another environment without the same `env.php` key leaves a password that no longer decrypts; every login fails with 401. Re-enter the credentials on the new environment.
