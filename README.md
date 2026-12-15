# AI Watermark Remover

A free WordPress plugin that finds and removes hidden AI watermarks from your posts, pages, and images. Everything runs on your own site: no account, no cloud, no tracking.

**Plugin page:** https://aiwatermarkremoverplugin.com/wordpress-plugin/ · **Download:** [latest release](https://github.com/stefanradu9/ai-watermark-remover-free/releases/latest)

## What it cleans

- **Text** in posts and pages, including pages built with Elementor: hidden zero-width character marks.
- **Images** (JPEG, PNG, WebP): AI-provenance metadata such as C2PA. Pixels are not re-encoded.

It does not remove visible logos or watermarks, and it does not tell you whether a person or an AI made something.

## How to use it

- **Many items:** open **Tools > AI Watermark Remover**, run a batch scan, then clean each item it finds.
- **One item:** use **Scan** and **Clean and back up** while editing a post, a page, or an image.
- **Changed your mind?** Click **Undo**. Originals are kept for 30 days.

## Install

Requires WordPress 6.7+ and PHP 7.4+.

1. Download `ai-watermark-remover-<version>.zip` from the [latest release](https://github.com/stefanradu9/ai-watermark-remover-free/releases/latest).
2. In WordPress, go to **Plugins > Add New > Upload Plugin** and choose the ZIP.
3. Activate **AI Watermark Remover**.

## No WordPress site?

Use the [online AI watermark checker and remover](https://aiwatermarkremoverplugin.com/ai-watermark-checker/) in your browser.

## Development

Run the smoke tests with `php tests/run-smoke.php`. Limits and the changelog are in [readme.txt](readme.txt).

## License

GPL-2.0-or-later.
