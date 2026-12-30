# Specialist Auction Services plugins (private release repo)

Delivery route for the custom WordPress plugins on specialistauctionservices.com. Same setup as the Business SOS and Tutwoo repos. It holds signed zips and a manifest; the site pulls from it, nothing is pushed to the site and nothing installs by itself.

- `manifest.json`: per plugin, the latest version, the zip's sha256 and an Ed25519 signature over `slug|version|sha256`.
- `releases/<slug>-<version>.zip`: one zip per release; the folder inside the zip equals the slug.
- `plugins/<slug>/`: plugin source. Only `sas-*` slugs are handled.
- `plugins/sas-updater/`: the plugin the site runs. It reads a read-only GitHub token (Tools > Plugin Updates), installs new versions of the sas-* plugins already on the site by itself (hourly; they also show in the Plugins screen), and refuses any zip whose signature does not verify against the public key built into it. It updates itself the same way.
- `tools/publish.php`: zips, signs, updates the manifest and (with `--push`) commits and pushes.

The private signing key is never stored in this repo or on the site.

Publish: `SAS_KEY=/path/to/sas-updater.secret php tools/publish.php --push sas-ebay-listings-integration`
Always bump the plugin's `Version:` header first, or the site will not offer an update.

## Source layout
The live site has four custom plugins: sas-ebay-listings-integration, sas-ebay-product-importer, sas-homepage-listings-fix and sas-woocommerce-theme. All four are in `plugins/` at the versions live on 16 Dec 2026 (listings integration 0.1.1, product importer 0.1.2, homepage listings fix 0.1.0, WooCommerce theme 0.1.3). The site is sometimes edited in place, so re-sync the source from the site before cutting a release.

## SAS Commerce Suite
`plugins/sas-commerce-suite/` holds the tools that used to be must-use files (eBay auto lister, intake app, fulfilment queue, stock/price safety, AI settings, alerts, Postmark, site styling), moved 30 Dec 2026. `modules/` keeps the original file names and load order. On first activation the suite removes each old must-use copy whose bytes match its own copy; a changed copy is left running and reported (Tools > Plugin Updates log, option `sas_suite_handover`).
