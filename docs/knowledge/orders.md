# Orders (export, status sync, referrers)
Module: module-plenty-order
Tags: order, export, referrer, payment, shipping, mapping, integrity, duplicate, guard

## Orders are not exported

An order must pass every processor guard of the export profile: order status filter, store filter, channel filter, settlement check (payment methods configured to require settlement wait for the invoice), retry eligibility, and not being locked (`plenty_order_entity.status_lock`). The profile history message names the guard that skipped the order and why; read it before debugging code. Common cases: order status not in the "Process order status filter"; invoice not yet created for a settlement-gated payment method; store not mapped to a PlentyONE client or webstore; order already exported (`plenty_order_entity.plenty_id` set) or marked skipped; payment or shipping method without a mapping (export fails with a mapping error for that order).

## Create Referrer button does nothing

The "Create Referrer" modal on the order export profile posts each row as `referrer_data[0][name]`. Until November 2026 the referrer service read only `backendName`, skipped every row, sent nothing to PlentyONE and returned an empty result; the controller answered with an error that no component on the page rendered, so the click looked dead. Fixed in module-plenty-core 7721888 (service accepts `name` as backend name), module-plenty-order 65f5e7b (modal shows the result; clear error when nothing was created), module-core 468b2ee (ajax modal insert forms render server messages). After deploying, static content must be redeployed or the old JavaScript stays cached. If the referrer already exists in PlentyONE, the modal now says so: collect the configuration data to refresh the local referrer list and pick it from the dropdown.

## Mapping dropdown does not show a new PlentyONE status, referrer or warehouse

Reference data (referrers, order statuses, payment methods, shipping profiles, warehouses, VAT rates) is cached locally in `plenty_client_config` by `config_source`. The mapping dropdowns read the cache. Re-collect the configuration data (admin button on the client configuration, or the setup collect CLI) and reload the profile form. The snapshot's `client.reference_cache` shows the row count and age per source.

## Duplicate or missing PlentyONE orders

`bin/magento plenty:order:check-integrity --date-from=YYYY-MM-DD --skip-collect` compares `plenty_order_entity` with `sales_order` on existing data: one Magento order with several PlentyONE orders, or a PlentyONE order whose Magento order cannot be found. Without `--skip-collect` the command first collects orders from PlentyONE for the date range. The incident of 2026-04-16 (duplicate order export) is documented in `packages/__docs/INCIDENT_2026-04-16_DUPLICATE_ORDER_EXPORT.md`. The snapshot runs the check on the last 7 days of existing data.

## Order export messages and where they live

Per-order results are in `plenty_order_entity.message` (JSON list of `{message, status, metadata}`) and in the profile history row of the run (`byte8_profile_history.message`). Structured failures with exception class and stack trace go to the Profile Notification Center (`byte8_profile_notification`). The PlentyONE HTTP error for a failed call is in `var/log/byte8/core.log` with `uri` and `method`.
