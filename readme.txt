=== SMCStylus Media Manager ===
Contributors: smcstylus
Tags: media, folders, webp, svg, thumbnails
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 1.5.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Physical media folders, safe moves and rollback, upload conversion, SVG support, reconciliation and persistent thumbnail regeneration.

== Description ==

SMCStylus Media Manager adds physical folder management to the WordPress Media Library. It supports list and grid views, Media Modal filtering, upload routing, journaled moves and rollback, reconciliation reports, image conversion, sanitized SVG uploads and persistent thumbnail regeneration.

The plugin does not migrate existing media automatically. Library migration remains an explicit administrator operation.

Old URLs keep working through 301 redirects, and references in content and serialized data are rewritten safely. WP-CLI commands (`wp smcstylus-media-manager`) and a REST API cover every operation.

== Installation ==

1. Place the plugin in `wp-content/plugins/smcstylus-media-manager`.
2. Run `composer install --no-dev --optimize-autoloader` inside the plugin folder (not needed for a prebuilt release ZIP that already contains `vendor/`).
3. Activate SMCStylus Media Manager.
4. Open Media > Media Manager Settings and review the defaults.
5. Use Scan Library to build or refresh the folder index.

== Changelog ==

= 1.5.3 =
* Changed: author identity and contact details (name Mihai-Călin SIMION, smcstylus@gmail.com, www.smcstylus.com); single author. No change in behaviour.

= 1.5.2 =
* Licence changed from MIT to GPLv2 or later, the licence of WordPress. No change in behaviour.

= 1.5.1 =
* Security: an SVG file added without the normal upload path is sanitised when either its MIME type or its file extension says SVG.

= 1.5.0 =
* Security: stricter SVG sanitising (case and CSS-escape tricks, CDATA, SVG added through wp_upload_bits); a thumbnail selection that cannot be regenerated no longer turns into a whole-library run; WP-CLI refuses a --to-folder that is not a number.
* Fixed: Scan Library stopped with "stalled" on libraries with more than about 1000 files; the Download CSV link never worked; moves, renames and rollbacks now respect each other's locks; a copy cut short is resumed safely; a worker killed by one image no longer loops the thumbnail queue; serialised-in-serialised and \uXXXX-escaped references are rewritten; EXIF orientation is kept and animated images are left alone when converting; redirects no longer fill the options table and are cached for a day at most; reconciliation memory no longer grows with the folder size.
* Changed: database version 3 (two new keys); a deleted network site drops the plugin tables.

= 1.4.0 =
* Security: rolling back a folder rename refuses first when the old name is taken again; rolling back a move refuses when the attachment has moved on; a crash after the database update no longer lets the retry delete the live copies; registering unregistered files needs upload_files and skips other plugins' folders; the run route has a time budget limit; the reference rewrite writes with compare-and-swap.
* Fixed: the Regenerate Thumbnails screen did not load its script translations; a copy that failed midway left a partial file that blocked retries; redirects encode file names containing # ? % or spaces.
* Added: complete Romanian translation (PHP and JavaScript strings).

= 1.3.4 =
* Security: cancelling the thumbnail queue needs an administrator when the queue was privileged (whole library or delete unregistered) or started by someone else; the starter of an ordinary queue can still cancel it.

= 1.3.3 =
* Security: CSV reports written by the WP-CLI commands neutralise spreadsheet formulas (values starting with = + - @ TAB or CR get a leading quote), the same as the admin download; one shared helper now does this everywhere.

= 1.3.2 =
* Fixed: users who may move files but not read the log can follow and finish a cancellation (new light `/operations/{id}/status` route).
* Fixed: for big images (WordPress `-scaled`) the kept pre-conversion `-original` copy is now recorded (`smc_original_source`), moved with the image and deleted with it; it used to be left behind as an unregistered file.
* Removed: a hook on `wp_handle_sideload`, which WordPress never fires (sideloaded SVG files were already sanitised through `wp_handle_upload`).

= 1.3.1 =
* Security: renaming a non-empty folder requires manage_options (it changes the URL of every file inside).
* Security: a user who only holds the plugin's settings capability can no longer change the role/capability matrix, the uninstall mode, the retention settings, the SVG switch or the delete-unregistered switch; those need manage_options.

= 1.3.0 =
* Security: new folder names are restricted to a safe character set, and mappings with unsafe characters are never written into content.
* Security: moving files and regenerating thumbnails check permission on each attachment; operations belong to the user who started them.
* Fixed: scans, reconciliation and rewrite passes use bounded memory and time on large libraries and resume from a cursor.
* Fixed: the thumbnail queue resumes after a crash and skips folders that are being moved.
* Fixed: users with only the plugin settings capability can save the settings.
* Fixed: activation, deactivation and uninstall reach every site of a large network.
* Changed: finished operations older than 90 days (setting) are deleted nightly; extra ignored upload folders via the `smc__media_manager_extra_ignored_dirs` option.

= 1.2.0 =
* Security: SVG files that are sideloaded or registered from the uploads folder are sanitised like regular uploads; unsafe ones are refused.
* Fixed: reference rewriting only replaces whole upload paths, so moving `logo.png` no longer changes `/2023/01/logo.png` or `site-logo.png`.
* Fixed: reference rewriting writes the exact stored value (no filters, revisions or modified-date change) and rollback restores it byte for byte.
* Fixed: every URL mapping is rewritten across successive passes, not only the first 50.
* Fixed: renaming a non-empty folder syncs it first and refuses, changing nothing, when it holds files that are not Media Library attachments.
* Fixed: a folder rename cannot be rolled back while attachments added afterwards would be left behind.
* Fixed: moving an attachment no longer touches a differently registered attachment with a similar file name.
* Fixed: claiming work items no longer relies on a statement MySQL rejects.
* Changed: the main site of a multisite network ignores the `sites/` upload folder; the ignore list is shared.

= 1.1.0 =
* Added persistent server-side thumbnail queue and WP-CLI controls.
* Added per-role plugin capability settings.
* Added explicit registration of unregistered image files.
* Added Playwright E2E, WPCS and PHPStan quality gates.
* Licence changed to MIT.

= 1.0.0 =
* Added image conversion, sanitized SVG uploads, thumbnail regeneration and settings.
