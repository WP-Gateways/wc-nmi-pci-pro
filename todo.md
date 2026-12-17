# NMI PCI Pro — pending work

## Open

- [ ] **Wallet payment in the browser.** Browser test on woosub, 2026-12-02, passed for classic checkout with Collect.js (order 579), block checkout (580), Direct Post with no Public Tokenization Key (581; the block checkout correctly hides NMI then), capture on status change (582), void on cancel (583) and a partial refund (579), all in the NMI sandbox. The Apple Pay and Google Pay buttons render with this plugin as the processor, but no wallet payment was made: pay once with Google Pay (Chrome) and Apple Pay (Safari), on woosub with this plugin active instead of NMI Enterprise, or on labs `/woo/`, where this is on `staging`.

## Release zip checks (2026-12-17)

- **Dev files in the release zip.** `release-zip-check` now fails a zip that ships dev files (added after GF QuickBooks Payments 1.0.0 was first cut with `.github` in it). A zip of `develop` would ship `/package.json`: add each to `.gitattributes` as `<path> export-ignore`. Test: a data-provider test that every dev path is marked `export-ignore` in `.gitattributes`, as in GF QuickBooks (`tests/php/RequirementsTest.php`, `test_dev_files_stay_out_of_the_release_zip`); then `release-zip-check` on the release zip prints OK.
- **Also at the next release:** `release-header-check` wants `Tested up to: 7.2` in the readme (it says 7.1) and `WC tested up to` at the latest WooCommerce major.minor (11.3 today).
