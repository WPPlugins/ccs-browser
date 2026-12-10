=== CCSBrowser ===
Contributors: cottoncreativestudio
Tags: media library, media folders, file manager, media organizer, attachment management
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.9.16
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Browse WordPress media like files on your desktop, with nested folders, Grid, List and Column views, and recoverable Media Trash.

== Description ==

Find the right proof, photograph or download in a WordPress Media Library that works like a desktop file browser. Follow a folder path in Column view, scan images in Grid or use List view to compare filenames and details. CCSBrowser gives you a dedicated media workspace with a folder tree, a browser and an inspector.

= Organize and browse =

* **Build a library around your work.** Create unlimited nested virtual folders and drag existing attachments into collections. Folder assignments preserve attachment IDs, physical files and public URLs.
* **Find files by sight or by name.** Switch among Grid, List and Finder-style Column views. Search titles and filenames, sort attachments, and expand, resize or hide the navigation and inspector on desktop.
* **Work with the original.** Upload through WordPress, inspect individual attachments, edit supported metadata and download individual files.
* **Recover media when plans change.** Send eligible items to Media Trash, undo a move or restore a file later. Confirm permanent deletion after reviewing available reference warnings.
* **Bring your folder structure with you.** Administrators can preview supported migrations before importing folders and attachment assignments. The original organization remains available in the source plugin.
* **Use the library on smaller screens.** The layout adapts to touch. Choose Light, Dark or Follow system appearance.

= Free and Pro =

Free includes unlimited nested folders, all three browsing views, uploads, single-file metadata editing, supported migration and Media Trash. It requires no account or license.

CCSBrowser Pro is a separate add-on. It adds Gallery and Quick Look, tags, favorites and Smart Folders, bulk metadata tools, ZIP downloads, exact duplicate checks, reviewed replacement and physical rename, extended reference inspection and folder-aware media selection in compatible editors. Standalone Pro is $19.99 one time and includes three years of updates and support. CCSWorkspace Pro already includes Browser Pro.

[CCSBrowser product information](https://jacobcotton.com/index.php/ccs/browser/) | [User guides](https://jacobcotton.com/index.php/ccs/documentation/) | [Contact Cotton Creative Studio](mailto:support@cottoncreativestudio.com)

== Installation ==

1. In WordPress, go to **Plugins → Add Plugin** and search for **CCSBrowser**. To install from a ZIP, choose **Upload Plugin**.
2. Install and activate the plugin, then open **Media → CCSBrowser** in your administration menu.
3. Create a folder and drag an attachment into it. If you already use a supported folder plugin, open **Migrate folders** and review the preview first.
4. Keep WordPress cron available for background media size indexing. CCSBrowser uses InnoDB for its organization and migration tables.

== Frequently Asked Questions ==

= Do folders move my actual files or change their URLs? =

No. Folders organize WordPress attachments virtually. Moving an attachment between folders leaves its file and URL where WordPress put them. If you delete a virtual folder, its direct attachments return to Unorganized and its subfolders move to the parent.

= Can I still use the classic Media Library and image picker? =

Yes. The native Media Library and normal image selection remain available. CCSBrowser Pro adds folder-aware selection to compatible media frames.

= How does Trash work? =

Move eligible items to Media Trash with the toolbar trash button. Use Undo or open Media Trash and restore them later. Permanent deletion requires confirmation. Known references may require acknowledgement, and protections keep unsafe paths and shared physical files in Trash.

= Can I import folders from another media plugin? =

Open **Migrate folders** to see supported sources detected on your site. Preview the folder and assignment changes, then apply them when ready. Supported imports can be resumed or undone.

= Who can use CCSBrowser? =

Users need WordPress’s upload-files capability to open the workspace. Shared folder management also requires permission to edit other users’ posts. Attachment visibility and editing follow WordPress permissions.

= What happens to media and organization if I deactivate the plugin? =

WordPress media, folders and assignments stay available for reinstallation. Complete pending file operations before removal and include the plugin’s tables in your backups.

= Where can I get help? =

See the [CCS user guides](https://jacobcotton.com/index.php/ccs/documentation/) or contact [Cotton Creative Studio support](mailto:support@cottoncreativestudio.com).

== Privacy and external services ==

CCSBrowser Free uses your WordPress site and database for media and folder organization. Account-scoped layout preferences are saved in the current browser. Free has no telemetry, required external service or private updater. Optional local CCSCommander discovery uses permissions on the same WordPress site. Media already served by your site’s configured CDN continues to follow that configuration.

== Source and assets ==

The editable PHP, JavaScript and CSS are included and require no frontend build. Dashicons is supplied by WordPress. The Cotton Creative Studio mark included as assets/ccs-mark.png is copyright Jacob Cotton and is distributed under GPL-2.0-or-later. See LICENSE.txt. Cotton Creative Studio retains its trademark rights.

== Screenshots ==

1. A place for everything. Bring order to your WordPress media library.
2. Find a view that works for you. See the collection at a glance in Grid view.
3. Find it. Don’t hunt for it. Scan filenames and file details in List view.
4. Make room for creativity. Review files in Media Trash and restore what you need.
5. Organize without limits. Give every collection a home with unlimited nested folders.
6. Take your library anywhere. Browse the same collections in a layout made for touch.

== Changelog ==

= 0.9.16 =

* Moved CCSBrowser under Media in WordPress administration and kept existing workspace bookmarks working.
* Applied attachment permissions to media results, pagination and folder counts.

= 0.9.15 =
* Gives the separate folder-color extension its own color editing while preserving existing folder and media data.

= 0.9.13 =
* Added the standalone appearance control with Light, Dark and Follow system options.
* Updated phone navigation for the appearance panel and registered its script translations.

= 0.9.10 =
* Filled the WordPress administration viewport and gave the tree, collection and inspector independent scrolling.

= 0.9.6 =
* Added advisory reference acknowledgement for permanent deletion and Empty Media Trash while retaining filesystem safeguards.

= 0.9.5 =
* Added recoverable Media Trash with Undo, restore and confirmed permanent deletion.
