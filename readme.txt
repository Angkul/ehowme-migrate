=== EHM WP Migrate ===
Contributors: ehowme
Tags: migration, backup, export, import, google drive
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Move or back up a whole WordPress site (database + wp-content) as one archive. Download it, or upload it to your own Google Drive.

== Description ==

EHM WP Migrate packs your site into a single archive and restores it on any host.

Thai manual with screenshots: https://www.ehowme.com/ehm-wp-migrate/docs/

* **Export** the database and everything in wp-content (media, themes, plugins, must-use plugins) into one file.
* **Download** the archive through your browser, or **upload it to Google Drive** in a folder you choose (default "eHowMe Backups").
* **Import** an archive on another site. Old addresses are replaced with the new site's address using a serialization-safe search/replace, so widget settings, theme options and page-builder data stay intact.
* **Built for shared hosting** such as Hostinger: all work runs in short AJAX steps (about 10 seconds each), so PHP time limits and upload size limits are not a problem. No shell commands are used.
* **Zip by default** through PHP's ZipArchive; if ZipArchive is missing the plugin automatically uses an uncompressed tar archive instead.
* **Safe import order**: the database is loaded into temporary tables and only swapped in at the very end, so a failed import leaves the current site's database untouched.
* Backups are stored in `wp-content/ehowme-migrate-storage/` with web access blocked.

What you can leave out (Export → Advanced options): spam comments, post revisions, the whole database, the media library, themes, plugins, must-use plugins, cache folders.

== Installation ==

1. Zip the `ehowme-migrate` folder (or use the provided `ehowme-migrate.zip`).
2. In WordPress go to Plugins → Add New → Upload Plugin, choose the zip and activate it.
3. Open **EHM WP Migrate** in the admin menu.

= Connecting Google Drive (uses your own Google Cloud client) =

1. Go to https://console.cloud.google.com/ and create or select a project.
2. APIs & Services → Library → enable **Google Drive API**.
3. Google Auth Platform → External. Fill in the app name and your email, then open Audience and click **Publish app**. While the app is in Testing, Google disconnects it every 7 days.
4. APIs & Services → Credentials → Create credentials → **OAuth client ID** → application type **Web application**.
5. Under "Authorized redirect URIs" paste the address shown in EHM WP Migrate → Settings (it looks like `https://your-site.com/wp-admin/admin-post.php?action=emg_gdrive_callback`).
6. Copy the Client ID and Client secret into EHM WP Migrate → Settings, click **Save settings**, then **Connect Google Drive** and allow access.

The plugin asks only for the `drive.file` permission: it can see and manage only the files and folders it creates. The client secret and the Google refresh token are stored encrypted with your site's security keys.

= Home server behind Cloudflare Tunnel =

* Open wp-admin through the public https domain (not a LAN IP or localhost) when you click Connect Google Drive; Google always returns to the public address.
* The Google redirect URI is generated with https whenever the site address or the visitor's connection is https (X-Forwarded-Proto / CF-Visitor), because Google refuses http redirect URIs for public sites. Override with the `emg_gdrive_redirect_uri` filter if needed.
* Cloudflare accepts request bodies up to 100 MB and waits up to 100 seconds for an answer. Import uploads are at most 5 MB per piece and each step works about 10 seconds, so both stay well inside those limits.
* If links in wp-admin come out as http or you get redirect loops, add the snippet shown on the plugin's "วิธีใช้ / Help" page to wp-config.php so WordPress knows visitors use HTTPS.
* nginx and Caddy ignore .htaccess: add the deny rule shown on the Help page for `wp-content/ehowme-migrate-storage/`.
* The Help page has a system check (Cloudflare detected, HTTPS seen by WordPress, redirect URI, upload piece size, step time, ZipArchive, disk space).

= Deploy over SSH =

The build puts a deploy kit next to `ehowme-migrate.zip` in `dist/`:

* macOS/Linux/Git Bash: `./deploy.sh <ssh-host> <wordpress-path> [web-user|auto] [--cron]`
* Windows: `powershell -ExecutionPolicy Bypass -File deploy.ps1 -SshHost <ssh-host> -WpPath <wordpress-path> [-Cron]`

It copies the zip over SSH, installs it into wp-content/plugins (the previous copy is kept in /tmp), sets the owner to the web user, installs WP-CLI if missing, activates the plugin and prints `wp ehowme status`. `--cron` also adds a nightly 03:00 Drive backup keeping 7 local copies. Step-by-step Thai instructions: `README-TH.md`.

= Over SSH (WP-CLI) =

Run these from the WordPress folder, as the web server user (e.g. `sudo -u www-data wp …`):

* `wp ehowme status` — system check (HTTPS behind the tunnel, redirect URI, limits, Drive connection)
* `wp ehowme export [--drive] [--keep=<n>] [--no-database] [--no-media] [--no-themes] [--no-plugins] [--no-muplugins] [--keep-cache] [--no-spam-comments] [--no-post-revisions]`
* `wp ehowme backups`
* `wp ehowme drive-upload <backup-name>`
* `wp ehowme import <file> [--yes]`

Nightly backup to Google Drive, keeping the 7 newest local copies (crontab of the web user):
`0 3 * * * cd /path/to/wordpress && /usr/local/bin/wp ehowme export --drive --keep=7 --quiet`

Connect Google Drive once in wp-admin (Settings) through the browser; after that `--drive` works from the command line. The "วิธีใช้ / Help" page shows all commands with this server's real paths, plus the wp-config.php, nginx and php-zip commands.

== Frequently Asked Questions ==

= How big can my site be? =

There is no fixed limit. Uploads to the Import page are sent in pieces (up to 5 MB, smaller if your host limits uploads), and Google Drive uploads use resumable 8 MB pieces. Exporting needs free disk space of about your site's size plus 300 MB; importing needs twice the archive size plus 300 MB.

= My site is very large and zip export is slow =

ZipArchive rewrites the zip file each time new files are added. For sites of many gigabytes choose **Tar, uncompressed** under Settings → Archive format; tar is written strictly in order and resumes even in the middle of a large file.

= What happens to my login after an import? =

The imported database brings its own users, so you are signed out. Log in with a username and password from the imported site, then visit Settings → Permalinks and click Save once.

= Does it work with multisite? =

Not in this version.

= Which files are never included? =

The plugin's own storage folder, other backup plugins' folders (ai1wm-backups, updraft, backups-dup-lite, wpvividbackups), `upgrade`, `debug.log`, and the host-specific cache drop-ins `object-cache.php` and `advanced-cache.php`. Developers can change the list with the `emg_export_excludes` filter.

= Can I add my own search/replace on import? =

Developers can use the `emg_import_replacements` filter (array of old => new strings).

== Developer notes ==

* Step length: `emg_step_seconds` filter (default 10 seconds, never more than a third of max_execution_time).
* Storage folder: `emg_storage_dir` filter.
* Archive layout: `manifest.json`, `wp-content/...`, `database.sql`.

== Screenshots ==

1. Export: choose what to leave out and where to keep the file
2. Import: check the source and target site before you confirm
3. Done: the site address was updated

== Changelog ==

= 1.0.2 =
* Banner, icon and screenshots in the details window and on the update screens.
* Tested with WordPress 7.2.

= 1.0.1 =
* Renamed from eHowMe Migrate to EHM WP Migrate. The plugin folder, settings, backups and WP-CLI commands are unchanged, and backups made with 1.0.0 can still be imported.
* Added links to the online manual.
* Google Drive setup steps now say to publish the Google app, because connections made in Testing expire after 7 days.

= 1.0.0 =
* First release: export/import of database and wp-content, browser download, Google Drive upload with OAuth 2.0 and 8 MB resumable chunks, serialization-safe URL replacement, zip with tar fallback, chunked AJAX processing.
* Automatic updates from GitHub releases.
