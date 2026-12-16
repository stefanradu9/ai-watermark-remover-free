=== WTA – AI Watermark Remover ===
Contributors: stefanradu
Tags: ai, metadata, privacy, media, content credentials
Requires at least: 6.7
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Inspect and clean technical AI-provenance metadata from WordPress posts, pages, and JPEG/PNG/WebP attachments.

== Description ==

WTA – AI Watermark Remover is a local, administrator-only utility. It reports technical indicators such as C2PA/JUMBF-like image metadata and invisible Unicode carrier characters. These indicators are evidence about file or text provenance; they are not proof that content was authored by AI or by a human.

Free 1.0.0 includes:

* Individual scan and clean for posts and pages, including text built with Elementor.
* Individual scan and clean for JPEG, PNG, and WebP attachments.
* Manual resumable batch scans.
* AI-only and removable-metadata modes for supported images.
* WordPress revision rollback for text and verified file backups for images.
* Thirty-day retention with encrypted-at-rest image backups and unconditional uninstall preservation.

This plugin does not remove visible watermarks, logos, stock-photo marks, or pixels. Unsupported formats are left untouched. Free performs all analysis locally and sends no content to a remote service.

== Metadata behavior ==

The removable-metadata mode is an allowlisted, format-specific operation. It is not a literal blanket metadata strip and does not re-encode pixels.

* JPEG: preserves the SOI/frame/scan structure, APP0/JFIF, APP2 ICC profiles, and APP14 color-transform data. Removable APP1/APP11/APP13 metadata is dropped according to the selected mode.
* PNG: preserves IHDR, IDAT, IEND, iCCP, tRNS, gAMA, and animation chunks. Text, EXIF, time, and recognized provenance ancillary chunks are removable.
* WebP: preserves VP8/VP8L, VP8X, ALPH, ANIM, ANMF, ICCP, and unknown extension chunks. Only explicitly allowlisted EXIF, XMP, and C2PA/JUMBF-like metadata is removable; corresponding VP8X feature bits are cleared only for removed chunks.
* Text: confirmed zero-width evidence is removable; soft hyphen, Mongolian Vowel Separator, ZWJ/ZWNJ, bidi controls, and other ambiguous controls are reported for review and preserved.

If a registered image size is missing, unsafe, unreadable, or has a format mismatch, the valid files are reported as a partial image set and the issue is retained in the result. It is not silently reported as fully supported.

== Privacy ==

No external service is used by Free 1.0.0. Scan reports store hashes, technical findings, and object IDs in site-owned database tables; raw post content and raw image bytes are not stored in reports. New image rollback backups are encrypted at rest using a key derived from the site's WordPress salts, and web-server deny files remain defense in depth where supported. Backups and plugin data are preserved unconditionally on uninstall. Rotating WordPress salts before retention expiry makes encrypted backups unrecoverable; plan any salt rotation with the retention window in mind.

== Installation ==

Upgrading from the GitHub edition installed in the ai-watermark-remover folder? Back up the site, deactivate the previous edition, then activate this one on the same site. Keep your WordPress salts unchanged so encrypted backups remain readable. Do not activate both editions together.

1. Upload the `wta-ai-watermark-remover` folder to `/wp-content/plugins/`.
2. Activate **WTA – AI Watermark Remover** from Plugins.
3. Open **Tools > WTA – AI Watermark Remover** as an administrator.

== Limitations ==

The plugin detects known technical markers; absence of a marker does not establish authorship. It does not perform visible watermark removal or generative image inpainting. PRO capabilities are distributed as a separate add-on and are not required by Free.

== Changelog ==

= 1.0.0 =
* Introduce WTA – AI Watermark Remover with a new plugin folder and translation domain. Existing scan history and backups use the same storage.

= 0.1.27 =
* Load the result display and batch scan controls as separate admin scripts.

= 0.1.26 =
* The admin header now shows the same logo as the plugin website.

= 0.1.25 =
* Scan, clean, and undo the text of posts and pages built with Elementor.

= 0.1.24 =
* Show only Scan and Clean (then Undo) when you edit a post, a page, or an image.
* Reload the editor after a clean, so a later save cannot bring the watermark back.

= 0.1.23 =
* Put the batch scan first on the page and in its menu.

= 0.1.22 =
* Keep the orientation of a photo when Remove removable metadata strips its EXIF data, so it is not shown sideways.

= 0.1.21 =
* List only items with something to clean in the batch scan, and shorten every result message.

= 0.1.20 =
* Explain every scan, clean, and rollback result in a sentence; the raw response moves under Technical details.

= 0.1.19 =
* Offer Clean and back up in the batch scan list only where something was found; an image that only misses a file has no clean button.

= 0.1.18 =
* Group the batch scan results by what to do with them, each with a plain explanation, instead of technical status labels.

= 0.1.17 =
* List items whose only findings are probably intentional characters (emoji, some languages, typography) apart from the items to review in the batch scan.

= 0.1.16 =
* Say how many invisible characters a clean kept in the batch list, and why; image rows name the metadata findings that AI-only cleaning keeps.

= 0.1.15 =
* Clean and back up, or undo, each item directly in the batch scan list; choosing a title scans it and shows its findings. Items cleaned after the scan are marked as cleaned.

= 0.1.14 =
* Show who ran each operation in the rollback list.

= 0.1.13 =
* Simplify the batch scan to Scan all and Stop: it continues an unfinished scan automatically, shows readable progress against the total, and lists the items that need review so you can open them in Scan one object.

= 0.1.12 =
* Pick the post, page, or image to scan by title instead of typing its ID, and pick the operation to roll back from a list of restorable cleans.

= 0.1.11 =
* Report the IPTC digital source type for content composited with a trained algorithm (for example Photoshop generative edits) as an AI marker; AI-only cleaning now removes it.

= 0.1.10 =
* Keep text rollback exact by slashing the revision payload and verifying the rollback anchor.
* Continue the daily retention cleanup in bounded batches and reconcile old orphan backups only after fail-closed reference checks.
* Share one error result type between the scanners and cleaners.

= 0.1.9 =
* Maintenance release with refreshed package metadata and QA/release reconciliation.

= 0.1.8 =
* Release the hardened integrity, bounded-processing, retention, and rollback safeguards covered by the local regression suite.

= 0.1.7 =
* Consolidate the hardened release candidate and its verified local scan, cleanup, backup, rollback, and permission boundaries.

= 0.1.6 =
* Use the pink accent for the active admin navigation label and icon.

= 0.1.5 =
* Remove the decorative card top accent and add visible dropdown chevrons with capitalized object-type labels in the admin UI.

= 0.1.4 =
* Rebuild the admin shell with a section navigation, design-system spacing, and larger accessible controls.

= 0.1.3 =
* Ensure hidden conditional controls remain hidden when grid layout rules are applied.

= 0.1.2 =
* Render the installed Free version in the admin description instead of a stale hardcoded value.
* Use exact removable-metadata wording, validate minimum JPEG/PNG/WebP structure, preserve ambiguous Unicode controls, and report incomplete registered image sets as partial.

= 0.1.1 =
* Hardened licensing transport, clean-lock ownership, encrypted image backups, cron operations, and regression coverage.

= 0.1.0 =
* Initial local scan, clean, batch, backup, and rollback implementation.
