# SAS eBay Product Importer v0.1.2

## Safe legacy-image cleanup

This update adds a cleanup scanner for images created by the old eBay importer.

It preserves:

- every featured and gallery image currently assigned to products 77–79
- every generation-2 repaired image
- any attachment used by another WordPress post or WooCommerce product

It marks for deletion only:

- attachments carrying `_sas_ebay_source_image_url`
- not currently assigned to products 77–79
- created before image generation 2
- not used by another post or product

When confirmed, it permanently deletes the legacy WordPress attachments,
their local files and the exact R2 object keys recorded in `_sas_r2_map`.

## Run the cleanup

1. Replace v0.1.1 with this ZIP.
2. Open WooCommerce → eBay Product Import.
3. Review the Legacy and duplicate image cleanup count.
4. Expand the preview.
5. Confirm the repaired images are correct.
6. Tick the confirmation box.
7. Click Delete legacy and duplicate eBay images.

The cleanup is intentionally not automatic. It requires a preview, a checkbox,
a WordPress nonce and a browser confirmation because attachment deletion is
permanent.
