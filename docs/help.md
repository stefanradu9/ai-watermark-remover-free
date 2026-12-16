# Troubleshooting

## The plugin appears twice

The old and new folders can coexist. Deactivate the older **AI Watermark Remover** entry and keep only **WTA – AI Watermark Remover** active. See [upgrade instructions](install.md#upgrade-from-an-older-version).

## I cannot see the controls

Use an administrator account. Check **Tools → WTA – AI Watermark Remover**. If the editor has unsaved changes, save them before scanning. For Elementor, use the WordPress Tools page.

## A scan found nothing

The scanner recognizes specific Unicode patterns and metadata. A clean result cannot establish human authorship. If the mark is visible in the image itself, metadata cleanup will leave it in place.

## An image scan is partial

WordPress may store the original and several resized files. Check that the attachment and its registered sizes exist, are readable and match their expected format. Ask your host to inspect missing files before changing permissions. Scan again after the files are available.

## An operation is missing

Check the item title, ID and date. The picker shows up to 50 recent eligible operations. Check whether the 30-day window has elapsed, the relevant revision still exists and the site’s salts have changed. If necessary, recover from your own site backup.

## Report a problem

[Open a GitHub issue](https://github.com/stefanradu9/ai-watermark-remover-free/issues) with your WordPress, PHP and plugin versions, the file format and steps to reproduce the problem. Use a sample file you can share publicly. Keep private content, passwords, site salts and raw logs out of the report.
