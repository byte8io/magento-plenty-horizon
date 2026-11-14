# Item export (Magento → PlentyONE)
Module: module-plenty-item
Tags: export, item, variation, barcode, configurable, duplicate, mapping, integrity, pim

## How item export works

The item export profile (`plenty_item_export`) sends Magento products to PlentyONE as items and variations. A product is matched to PlentyONE through `catalog_product_entity.plenty_item_id` and `plenty_variation_id`; `SkuToItemVariationResolver` looks the variation up by SKU. Export runs are batched into PIM commands (`PimBatchExecutor`), one PlentyONE call per batch; a failing variation in a batch is reported per SKU in the profile history. Products are queued for export in `plenty_item_export_queue` by the admin save observer (admin area only, so an import never triggers an export) and by `plenty:item:add`.

## Barcode error "barcodes.0.code muss ausgefüllt sein"

PlentyONE rejects a variation update when a barcode is sent with an empty code. Before November 2026 the connector sent `code: ""` whenever the mapped Magento barcode attribute had no value, intending to clear the barcode, and the whole variation update failed on every run. Fixed in module-plenty-item (commit 87cac62): a barcode without a value is skipped, an existing PlentyONE barcode is left untouched, values are trimmed before comparing. Consequence: clearing a barcode in Magento no longer deletes it in PlentyONE. Related: children of a configurable were loaded with listing attributes only, so their barcode looked empty even when set (see next section).

## Configurable children exported with empty attributes

`Configurable::getUsedProducts()` loads child products with the attributes flagged "Used in Product Listing" plus the configurable axes only. Mapped attributes such as barcodes, properties, dimensions and prices were unloaded on children and exported as empty. Fixed in module-plenty-item (87cac62): children are loaded through the product repository by id. Workaround on installations without the fix: enable "Used in Product Listing" on the mapped attribute (for example the barcode attribute) and re-export.

## Duplicate products overwrite the original in PlentyONE

Magento's "Save & Duplicate" copies every attribute of a product including the static attributes `plenty_item_id` and `plenty_variation_id`. The duplicate (SKU with a `-1` suffix) then points at the original's PlentyONE variation; exporting it updates the original variation instead of creating a new one. Fixed in module-plenty-item (96fe6c2): a `catalog_product_save_before` observer clears both ids on a product flagged `is_duplicate`. Guard added in f3d3891: `plenty:item:check-integrity` reports products sharing one `plenty_variation_id` (section `shared_variation_ids`), the scheduled integrity email counts them, and the export pre-flight drops every product that shares a variation id from the batch with an error message per SKU ("Export skipped: Magento products [...] share PlentyONE variation ID ... (duplicate mapping)"). Fix for affected data: run the integrity check, then `plenty:item:unmap` the duplicate and re-export it so it gets its own variation.

## Integrity check command name

The item mapping integrity check is `bin/magento plenty:item:check-integrity` (options `--log`, `--email`). There is no `plenty:item:check-mapping-integrity`; a Pulsar log alert "Command plenty:item:check-mapping-integrity is not defined" means someone typed the wrong name on the server, nothing ran. The scheduled version is the cron job `plenty_item_data_integrity_check` (config path `plenty/item_config/data_integrity/integrity_check_schedule`), which calls the service class directly and never goes through the CLI.

## Export queue stuck or growing

`plenty_item_export_queue` holds products waiting for export with `status`, `attempts` and `message`. Rows with `attempts >= 3` have exhausted retries; their message holds the last PlentyONE response. A growing pending count with no processing means the export profile is not running: check its schedule (`byte8_profile_schedule.status`, 0 = off) and the cron rows for `plenty_item_export`. Rows stuck in `running` or `processing` are not unlocked automatically.
