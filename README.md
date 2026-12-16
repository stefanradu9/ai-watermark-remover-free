<p align="center"><img src="docs/public/wta.svg" width="70" alt="WTA"></p>
<h1 align="center">WTA – AI Watermark Remover</h1>
<p align="center">Find hidden characters in WordPress text and inspect image metadata before you publish.</p>
<p align="center"><strong><a href="https://github.com/stefanradu9/ai-watermark-remover-free/releases/latest/download/wta-ai-watermark-remover.zip">Download the free plugin</a></strong> · <a href="https://aiwatermarkremoverplugin.com/documentation/">User guide</a> · <a href="https://aiwatermarkremoverplugin.com/wordpress-plugin/">Website</a> · <a href="https://github.com/stefanradu9/ai-watermark-remover-free/releases">Releases</a></p>

**WordPress 6.7+** · **PHP 7.4+** · Tested on WordPress 7.2 · [GPL-2.0-or-later](LICENSE)

When you paste a draft into WordPress, invisible characters can come along with it. An uploaded photo can also carry records of the tools that edited it. WTA shows you what it finds and lets you decide what to remove. Scans run on your own site without an account or external API.

![WordPress dashboard showing a completed scan and a separate Clean and back up button for each result](docs/images/batch-scan.png)

## What can I check?

| Content | What WTA looks for | What stays intact |
| --- | --- | --- |
| Posts and pages, including Elementor text | Recognized patterns of invisible Unicode characters | Visible wording and ambiguous characters used in languages and emoji |
| JPEG, PNG and WebP images | Technical records such as C2PA, JUMBF and selected XMP metadata | Image pixels, visible logos and watermarks |

A match cannot establish who wrote a post or created an image. Removing provenance records can affect how other tools verify an image’s history. Keep a copy of the original.

## Install and try it

> **Upgrading from 0.1.x?** Back up your site and deactivate the old plugin first. The new folder makes WordPress list it separately. [Follow the migration steps](docs/install.md#upgrade-from-an-older-version).

1. [Download the plugin ZIP](https://github.com/stefanradu9/ai-watermark-remover-free/releases/latest/download/wta-ai-watermark-remover.zip). Leave it zipped.
2. As an administrator, open **Plugins → Add New → Upload Plugin**, select the file and choose **Install Now**. Activate **WTA – AI Watermark Remover**.
3. Open **Tools → WTA – AI Watermark Remover**. Under **Scan one object**, select a saved draft by title and click **Scan**.

Scanning leaves the draft unchanged. Open **Technical details** to inspect a finding. If you choose **Clean and back up**, you can [restore the original](docs/restore.md) during the 30-day backup window.

## Guides

[Scan a post or page](docs/text.md) · [Choose an image mode](docs/images.md) · [Scan your library](docs/batch.md) · [Troubleshooting](docs/help.md)

For a single file outside WordPress, try the [browser-based checker](https://aiwatermarkremoverplugin.com/ai-watermark-checker/).

## Development

Run `php tests/run-smoke.php` from the repository root. See the [plugin readme](readme.txt) for the changelog and [third-party notices](THIRD-PARTY-NOTICES.txt) for credits.

The guide uses [VitePress](https://vitepress.dev/). Edit the Markdown files in `docs/` directly on GitHub, or run `cd docs && npm ci && npm run dev` for a local preview. Run `npm run build` inside that directory to generate the static site.
