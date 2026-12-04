---
name: laravel-backup-database
description: "Flamix laravel-backup database run. Use when scheduling or debugging backup:database, BACKUP_TELEGRAM_BOT_TOKEN, BACKUP_TELEGRAM_CHAT_ID, BACKUP_TELEGRAM_CHUNK_SIZE, backup.database.ignore, or restoring a .zip.001 split backup. Also use for the symptoms: no backup arrives in Telegram although the command succeeds, «mysqldump failed», «Dump file is empty», «Backup zip is empty», ignored tables still in the dump, the wrong database dumped, files under storage/backup disappearing, a backup too big for Telegram. Skip for Telegram log alerts (telegram-log-delivery) and for file or storage-disk backups, which this package does not do."
---

# Laravel Backup: the database run

`backup:database` (`Flamix\LaravelBackup\Console\Commands\DatabaseBackup`) runs `mysqldump` twice, zips the two files with `FilesController`, and posts them with `TelegramController` to `https://api.telegram.org/bot<token>/sendDocument`.

Full docs: vendor/flamix/laravel-backup/docs/configuration.md and backup.md. Below is how to diagnose a run.

## When a backup does not arrive

| What you see | Cause | Do this |
|---|---|---|
| Exit 0, nothing in the chat, «Zip size: N bytes» with no «Sending to telegram (1/…)» after it | `BACKUP_TELEGRAM_ENABLED=false`: the zip is deleted at the end | Set `BACKUP_TELEGRAM_ENABLED=true` |
| Exit 0, nothing in the chat, «Database backup is disabled!» | `BACKUP_ENABLED=false` | Set it to `true` |
| «mysqldump failed (exit 127)» | No `mysqldump` binary on the server's `PATH` | Install `mysql-client` / `mariadb-client` |
| «mysqldump failed (exit 2): Access denied» | The default connection's credentials are wrong for `mysqldump`, or the DB user has no grant for the host it connects from | Check `DB_*` env and the user's host grant |
| «Backup zip is empty» or «Cannot write zip» | ZipArchive could not write into storage/backup | Check free disk space and write permission on storage/ |
| A Telegram 4xx in the error message | Wrong token or chat id, or the bot never got `/start` | Check with `getUpdates` |

## Traps

- `--no-defaults` must stay the first argument: without it a `~/.my.cnf` of the system user (a shared host, another site's login) overrides `MYSQL_PWD` and the run fails with «Access denied».
- The password goes through `MYSQL_PWD`, not `-p`. Do not "fix" it into the argument list: argv shows in `ps`.
- In tests, `Http::fake()` covers Telegram, but `mysqldump` is a Symfony `Process`, so `Process::fake()` does not. Put a fake `mysqldump` script first on `PATH` (set `putenv`, `$_ENV` and `$_SERVER`), as the package's own tests do.

## Restore from parts

Steps are in docs/backup.md. The `.0*` glob there and in the chat note stops at part 099 (about 4.4 GB at the default 45 MB); past that, list the parts explicitly.
