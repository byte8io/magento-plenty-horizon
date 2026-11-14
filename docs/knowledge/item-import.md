# Item import (PlentyONE → Magento)
Module: module-plenty-item
Tags: import, item, variation, attribute set, properties, inheritance, sku, collect, visibility

## Collect, then import

Importing is two steps. Collect copies PlentyONE items, variations, properties, prices and stock into the mirror tables (`plenty_item_entity`, `plenty_variation_entity`, `plenty_property_relation`, ...), stamping `collected_at`. Import builds Magento products from the mirror tables. If imported data looks stale, check `plenty_variation_entity.collected_at` first: the collect step may not have run. CLI: `plenty:item:collect` then `plenty:item:import`.

## Attribute set resolution for imported products

The attribute set of an imported product is resolved in this order: (1) an existing Magento product keeps its stored attribute set; (2) a new product takes the attribute set configured on the PlentyONE item; (3) otherwise the profile's "Default Attribute Set" (Profile Configuration → Attribute Configuration). When none applies the import fails for that variation with "Cannot determine product attribute set for variation ...". A PlentyONE property mapped to the static attribute `attribute_set_id` overrides all three; it is applied by the property generator after the product entity generator.

## Child variations fall to the default attribute set

A child variation often has no `attribute_set_id` property of its own because customers configure the property on the main variation only and disable property inheritance on children so other properties can diverge. Since May 2026 (module-plenty-item 1786750) the property generator falls back to the main variation's `attribute_set_id` property for such children. Since November 2026 (3c7fbb6) it also falls back to the attribute set of the main variation's existing Magento product when no property exists anywhere, for new child products only; an existing child keeps the set it has, because moving a product between sets drops the values of attributes the new set lacks. Symptom on installations without these fixes: configurable parent in set X, children in the default set. Legacy `softcommerce/module-plenty-item-profile` has neither fallback.

## Property inheritance

`plenty_variation_entity.properties_inherited` mirrors PlentyONE's "inherit properties from main variation" flag. When set, the import reads the main variation's properties for the child. When not set, only the child's own property relations are used (see the attribute set fallback above for the one exception). The same pattern exists for categories, sales prices, clients, suppliers and warehouses (`*_inherited` columns).

## Non-main variations are not visible

By design a non-main variation imports with visibility "Not Visible Individually"; the main variation gets "Catalog, Search". A simple product that is a child of a configurable in PlentyONE is therefore invisible on the storefront on purpose. "Imported but not visible" for a main variation: reindex prices, stock and fulltext, flush cache, check website assignment.

## SKU and identifier mapping

By default the PlentyONE variation number becomes the Magento SKU and products are matched by SKU. With a custom mapping attribute (Attribute Configuration → product mapping identifier) the variation number is written to that attribute and the SKU comes from a PlentyONE property; the import falls back to the SKU lookup and logs a warning "Product found via SKU fallback but custom attribute ... is missing" when an existing product lacks the custom value. Products are also matched by `plenty_variation_id` on `catalog_product_entity`.
