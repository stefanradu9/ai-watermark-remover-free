# Install or upgrade

You need administrator access, WordPress 6.7 or later and PHP 7.4 or later. Version 1.0.0 was tested on WordPress 7.2.

## First installation

1. [Download the installable ZIP](https://github.com/stefanradu9/ai-watermark-remover-free/releases/latest/download/wta-ai-watermark-remover.zip). If you use the GitHub release page, select the plugin ZIP under **Assets**. GitHub’s **Source code** archives include development files.
2. In WordPress, go to **Plugins → Add New → Upload Plugin**.
3. Choose the unopened ZIP, click **Install Now**, then **Activate Plugin**.
4. Open **Tools → WTA – AI Watermark Remover**. You should see **Scan and clean**. [Try a read-only scan](index.md).

## Upgrade from an older version

The plugin folder changed from `ai-watermark-remover` to `wta-ai-watermark-remover`. WordPress can show both entries.

1. Back up your site, including the database and uploads. Keep the existing WordPress salts unchanged. They protect the encrypted image backups.
2. In **Plugins → Installed Plugins**, deactivate the old **AI Watermark Remover**.
3. Install the new ZIP following the steps above. Activate only **WTA – AI Watermark Remover**.
4. Check **Rollback an operation** for a recent operation you recognize. If you have none, scan a saved draft to confirm the new plugin responds.

The new version reuses the same storage on the same site. The change of folder does not extend the 30-day recovery window. If activation fails, leave the new edition inactive before reactivating the previous one.
