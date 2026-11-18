<div align="center">

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="media/readme/logo-light.svg">
  <img src="media/readme/logo.svg" alt="SMCstylus" width="72">
</picture>

# SMCStylus Media Manager

**A wordpress plugin that organises the Media Library in real upload folders, with journaled moves and rollback, image conversion, safe SVG uploads and resumable thumbnail regeneration.**

[![WordPress](https://img.shields.io/badge/WordPress-6.5%20–%207.1%20tested-21759B?logo=wordpress&logoColor=white)](#requirements)
[![PHP](https://img.shields.io/badge/PHP-8.1%2B-777BB4?logo=php&logoColor=white)](#requirements)
[![License: GPL v2 or later](https://img.shields.io/badge/License-GPLv2%20or%20later-2ea44f)](LICENSE)

[What it does](#what-it-does) · [Requirements](#requirements) · [Install](#install) · [Features](#features) · [Configuration](#configuration)

<a href="media/readme/library-grid.png"><img src="media/readme/library-grid.png" alt="The Media Library grid with the folder tree, a folder selected and the result of a move" width="900"></a>

<sub>A folder tree beside the grid; the panel under the tree shows the finished move with a Rollback button.</sub>

</div>

---

## What it does

| | |
| --- | --- |
| 📁 **Physical folders** | A folder tree in the Media Library that matches real directories under `wp-content/uploads`. Create, rename and delete folders; filter list, grid and the media picker by folder. |
| 🔀 **Safe moves** | Drag attachments onto a folder or use a bulk action. Every file of an attachment (all sizes, originals) is copied, verified, then removed, and the move is journaled so it can be resumed, cancelled or rolled back. |
| 🔗 **No broken links** | Old URLs keep working through 301 redirects, and references in posts, options and serialized data are rewritten idempotently. |
| 🖼️ **Image tools** | Convert uploads to JPEG, PNG, WebP or AVIF with a quality setting, accept SVG after strict sanitising, and rebuild thumbnails in the background. |
| 🔎 **Reconciliation** | Scan the library, export a CSV of findings and register image files that sit in uploads but are missing from the Media Library. |

## Requirements

- WordPress 6.5 or later (tested up to 7.1)
- PHP 8.1 or later, with the image library your chosen output format needs (WebP and AVIF depend on the server)
- [Composer](https://getcomposer.org/), only to install the autoloader when you install from a source checkout
- Optional: WPML, to move translated attachments together

## Install

```bash
cd wp-content/plugins
git clone https://github.com/smcstylus/wp-plugin-media-manager.git smcstylus-media-manager
cd smcstylus-media-manager
composer install --no-dev --optimize-autoloader
wp plugin activate smcstylus-media-manager
```

The compiled admin scripts and styles are part of the repository (`assets/build/`), so no Node.js is needed to run the plugin.

<details>
<summary>Manual install</summary>

1. Download the repository as a ZIP and unpack it as `wp-content/plugins/smcstylus-media-manager`.
2. Run `composer install --no-dev --optimize-autoloader` inside that folder. Without it the plugin only shows an admin notice.
3. Activate **SMCStylus Media Manager** under Plugins.

</details>

First run: open **Media > Media Manager Settings** and review the defaults, then use **Scan library** to build the folder index. Existing media is never migrated automatically; scans and moves are explicit administrator actions.

<a href="media/readme/settings.png"><img src="media/readme/settings.png" alt="The Media Manager Settings page: operations and image upload options" width="900"></a>

<sub>The first settings: file verification, batch size, retention and image upload options.</sub>

Update: pull the new version, run `composer install --no-dev --optimize-autoloader` again and reload the admin.

## Features

- **Media Library sidebar.** A folder tree for the list and grid views, with counts, drag-and-drop moves and a progress panel for running operations.
- **List view.** A Folder column, a folder filter dropdown and a **Move to folder** bulk action.
- **Media picker.** Folder controls in the media modal used by posts, pages and products (can be switched off).
- **Upload destination.** Pick a folder before uploading; with none selected WordPress uses its normal uploads path.
- **Operations and recovery.** Moves and renames of non-empty folders are journaled with persistent progress. Cancel stops unclaimed work, resume continues from the journal, rollback restores a completed operation from its recorded state.
- **Image uploads.** Keep the uploaded format or convert to JPEG, PNG, WebP or AVIF; optionally keep the uploaded original as a recovery copy.
- **SVG uploads.** Files are accepted only after scripts, event handlers, external references and unsupported markup are removed.
- **Regenerate Thumbnails.** Rebuild all images or selected attachments in a persistent, cron-driven queue, generating only missing or changed sizes by default.
- **Unregistered Media.** List image files found in uploads but not in the Media Library and register them without moving them.
- **WPML.** Translations of a moved attachment can follow it.
- **Role permissions.** Eleven plugin capabilities can be assigned per role. By default only administrators hold them (and always keep all of them): moves, renames and rewrites change files and URLs site-wide, so grant them to other roles sparingly.

**List view with the Folder column**

<a href="media/readme/library-list.png"><img src="media/readme/library-list.png" alt="The Media Library list view filtered to the Products folder, with a Folder column and a Move to folder control" width="900"></a>

<sub>List view filtered to a folder and its subfolders: each row shows its folder, and attachments can be moved in bulk.</sub>

**Unregistered Media**

<a href="media/readme/unregistered-media.png"><img src="media/readme/unregistered-media.png" alt="The Unregistered Media page listing image files found in uploads that are not in the Media Library" width="900"></a>

<sub>Image files found on disk but missing from the Media Library; Register adds one without moving it.</sub>

### Good to know

- **Renaming a non-empty folder** first syncs that folder with the disk, then renames the directory and every attachment in it. It is refused, with nothing changed, when the folder contains files that are not Media Library attachments (an unregistered image, a PDF, a text file), because their URLs would break and no redirect could be recorded for them; register or move such files first. Housekeeping files (`index.php`, `.htaccess`, `.DS_Store`, `web.config`) do not count. Rolling a rename back is refused while attachments added to the folder since the rename would be left behind.
- **Reference rewriting** replaces a path only where it is a whole upload path, so a moved `logo.png` never changes `site-logo.png` or `/2023/01/logo.png`. Each pass handles up to 200 URL mappings; run `rewrite-dry-run` and `rewrite-apply` again until no mappings remain. Values are written exactly as planned and a rollback restores them byte for byte. A mapping whose new path contains characters outside letters, numbers, combining marks, space and `. _ ~ ( ) - , /` (quotes, angle brackets, `= & ; # % +`, a backtick, a backslash, invisible characters) is never written into content: it is journaled as skipped and the redirect still works.
- **Folder names** for new folders may contain letters and numbers of any script, spaces and `. - _ ( ) ,`, and cannot start or end with a dot or a space. Folders that already exist on disk under other names keep working; they are never renamed for you.
- **Who can do what.** The plugin capabilities say a user may use a feature; they are not enough on their own. Moving needs `edit_post` on every attachment involved (including translations that follow a move), regenerating the whole library or deleting unregistered sizes needs `manage_options`, and an operation can be read, run, cancelled or rolled back only by the user who started it or by someone with `manage_options`.
- **Operation history.** Finished operations (completed, cancelled, rolled back, failed) and their journal rows older than **Operation history retention** (90 days by default, `0` keeps everything) are deleted every night. Running operations, the latest reconciliation report and the URL map are never deleted by retention. A reconciliation reports an unregistered file once: later runs keep that finding instead of adding a row per file every night.
- **Thumbnails and moves.** An attachment whose folder is being moved or renamed is skipped by regeneration and retried a few minutes later; regeneration holds the folder lock while it works, so a move cannot start under it.
- **Offloaded media.** Plugins that copy uploads to a CDN or object storage (WP Offload Media and similar) are out of scope: moving or renaming a file does not move its remote copy, so offloaded URLs can break.
- **Multisite.** Folders and operations work per site. On the main site of a network the `sites/` upload folder (the other sites' media) is ignored by scans and reconciliation. Activation, deactivation and uninstall reach every site of the network, however many there are.
- **Ignored upload folders.** Scans and reconciliation skip top-level upload folders that are not media (`cache`, `wc-logs`, `woocommerce_uploads`, `wpforms`, `wpml`, ...). To skip your own, add names or glob patterns to the `smc__media_manager_extra_ignored_dirs` option, for example with WP-CLI: `wp option update smc__media_manager_extra_ignored_dirs '["my_cache","theme_*"]' --format=json`. The `smc__media_manager_sync_denylist` filter receives the full list.

### Limitations

- References are rewritten in post content, post meta and options (plain, URL-encoded, JSON-escaped, `\uXXXX`-escaped, serialized and double-serialized values). Term meta and post excerpts are not rewritten; the 301 redirect keeps the old URLs working.
- Scan, reconciliation and rewrite passes work in small time-limited steps, so a very large library needs several passes (the progress shown in the admin or the WP-CLI output tells you when it is done).

### WP-CLI

```bash
wp smcstylus-media-manager sync                         # discover folders and rebuild the index
wp smcstylus-media-manager move 12 15 --to-folder=8 --execute --yes
wp smcstylus-media-manager operations                   # list operations
wp smcstylus-media-manager operation-run <id>           # run or resume an operation
wp smcstylus-media-manager operation-rollback <id>      # roll a completed operation back
wp smcstylus-media-manager thumbnails-regenerate        # queue thumbnail regeneration
wp smcstylus-media-manager thumbnails-status            # read the queue state
wp smcstylus-media-manager export                       # export the folder and attachment inventory
```

Run `wp help smcstylus-media-manager` for every subcommand and its options. The REST API lives under `/wp-json/smcstylus-media-manager/v1`; the **Media Manager Help** page lists the routes.

### Translations

Source strings are English with the text domain `smcstylus-media-manager`; the template is `languages/smcstylus-media-manager.pot`. A Romanian translation ships in `languages/`: the `.mo` file for the PHP strings and one JSON file per script handle (`smcstylus-media-manager-ro_RO-smcstylus-media-manager-media-library.json`, `...-media-modal.json`, `...-editor.json`, `...-thumbnail-regenerator.json`) for the folder panel and the other scripts, because WordPress loads script strings from JSON. To add a language, translate the template and create the same four JSON files from the `.po` file (`wp i18n make-json`).

## Configuration

**Media > Media Manager Settings**

| Setting | Default |
| --- | --- |
| File verification (size, balanced hashes, full hash) | Balanced |
| Background batch size | 100 |
| Redirect retention (days, 0 keeps them) | 0 |
| Operation history retention (days, 0 keeps it) | 90 |
| Media modal folder filter | On |
| Move WPML translations together | On |
| Image output format | Keep uploaded format |
| Image quality | 82 |
| Keep the uploaded original as a recovery file | On |
| Sanitised SVG uploads | On |
| Regenerate only missing or changed sizes | On |
| When the plugin is deleted | Keep plugin data |

## Uninstall

Deleting the plugin keeps its data by default. Choose **Remove plugin tables and settings** in the settings first to drop the five `smc__media_manager_*` tables (folders, items, operations, journal and URL map), the plugin options, the scheduled events and the capabilities. Media files and attachments are never deleted, in any mode.

## Build and test

```bash
composer install
npm ci
composer lint:wpcs
composer analyse
npm run test:js
npm run build        # rebuilds assets/build/
```

Node.js 24.19.0 and npm 11.17.0 are development tools only. End-to-end tests (`npm run test:e2e`) need an isolated local WordPress site: set `SMC_E2E_BASE_URL`, `SMC_E2E_USER` and `SMC_E2E_PASSWORD`; they create and remove temporary folders and one attachment.

## Links

- Repository: <https://github.com/smcstylus/wp-plugin-media-manager>
- Changelog: [CHANGELOG.md](CHANGELOG.md)
- Issues: <https://github.com/smcstylus/wp-plugin-media-manager/issues>

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).

© Mihai Calin Simion · [simion.mihai.calin@gmail.com](mailto:simion.mihai.calin@gmail.com) · [smcstylus.com](https://smcstylus.com) · [github.com/smcstylus](https://github.com/smcstylus)
