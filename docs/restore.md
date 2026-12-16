# Undo and backups

WTA keeps recovery data for 30 days. Text recovery uses WordPress revisions. Image recovery uses encrypted file backups on your server.

## Undo a recent change

If the button for the item says **Undo**, click it. Reload the editor or image and confirm the original has returned.

## Find an earlier operation

1. Open **Tools → WTA – AI Watermark Remover → Rollback**.
2. Under **Rollback an operation**, search by title or ID.
3. Select the matching operation. Check the date and item before clicking **Rollback**.
4. Preview the restored page or image. Scan again if you want to confirm the original markers are back.

If someone has edited the item since cleanup, save a separate copy of the current content first. If restoration fails, keep both copies and [check the recovery requirements](help.md).

## What to preserve

Keep a separate site backup. Changing WordPress salts can make existing encrypted image backups unreadable. Removing revisions can prevent text recovery. Uninstalling the plugin preserves its stored data.
