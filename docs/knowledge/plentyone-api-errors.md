# PlentyONE REST API errors
Module: module-plenty-core
Tags: api, rest, http, 400, 401, 404, 422, 429, 500, validation, throttling, invalid_grant, token

## Where API errors are logged

The HTTP client logs every failed PlentyONE request at ERROR level to `var/log/byte8/core.log` with the `uri` and `method` in the context; with verbose mode on (`plenty/api_config/verbose_mode`) the request body is added. Debug mode (`plenty/api_config/debug_mode`) logs successful calls too. The snapshot's `api_errors` section parses the tail of that file and groups errors by message pattern and endpoint.

## HTTP 400 invalid_grant

Since September 2026 PlentyONE answers an expired, rotated or revoked refresh token with HTTP 400 `invalid_grant` instead of 401. The connector falls back to a fresh credential login. A storm of `invalid_grant` across all profiles means the stored refresh token is dead and the fallback is not happening: check `client.has_refresh_token`, `token_age_seconds` and the module version, then regenerate the tokens.

## HTTP 401 Unauthorized

Expired or invalid access token, or wrong credentials. The client re-authenticates once and retries. Persistent 401 after re-authentication: credentials changed in PlentyONE, the API user was disabled, or the Magento crypt key changed so the stored password no longer decrypts (happens when env.php is moved between environments). Re-enter the credentials.

## HTTP 429 Too Many Requests (throttling)

The PlentyONE account's global call budget is exhausted. Every response carries `x-plenty-global-short-period-*` (per minute, e.g. 120) and `x-plenty-global-long-period-*` headers; when `calls-left` hits zero PlentyONE returns 429 with `Retry-After`. The budget is shared by every system talking to that PlentyONE account, not just Magento. The connector waits `Retry-After` (fallback: the period decay) and retries up to 5 times for waits of 60 seconds or less; longer waits surface as `ThrottlingException` in the profile history. Advice: find the other API consumers, lengthen cron intervals of heavy profiles, reduce batch sizes, or ask PlentyONE for a higher limit.

## HTTP 422 validation errors ("muss ausgefüllt sein")

PlentyONE validation messages are German: "muss ausgefüllt sein" = must be filled, "ist ungültig" = is invalid, "existiert nicht" = does not exist. The field path names the payload element, for example `barcodes.0.code` is the first barcode's code, `variationSalesPrices.0.price` the first price. A 422 fails the whole variation update, so one empty barcode blocks every other change for that variation. See item export → barcode error.

## HTTP 404 on a variation or item

The connector addressed a PlentyONE variation or item id that no longer exists: the mapping on `catalog_product_entity` is stale (variation deleted or merged in PlentyONE). `plenty:item:check-integrity` lists mappings whose variation is missing from the mirror tables; unmap the product and re-export or re-import it.

## HTTP 5xx and timeouts

PlentyONE side errors or network. Transient 5xx are retried by the profile on the next run. Repeated 5xx on one endpoint with the same payload usually hides a validation problem PlentyONE fails to report; verbose mode shows the payload. A PlentyONE instance migration changes the base URL (for example to a `*.plentymarkets-cloud02.com` host): update `plenty/client_config/url` and log in again.
