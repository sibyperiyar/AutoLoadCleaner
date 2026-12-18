=== Autoload Cleaner & Analyser ===
Contributors: sibyperiyargmailcom
Tags: database, performance, optimize, autoload, cleaner
Requires at least: 6.0
Tested up to: 6.9
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: http://www.gnu.org/licenses/gpl-2.0.html

Professional database analyzer. Detect hidden memory hogs, clean the wp_options table, and boost site performance safely.

== Description ==

**Is your website loading slowly?** The culprit is often a bloated `wp_options` table.

Every time a visitor opens **any page** on your site, WordPress automatically loads "Autoload" data from your database. If this data is bloated with leftovers from old plugins, it slows down your entire site and hurts your SEO.

Autoload Cleaner & Analyser is a professional diagnostic platform that helps you visualize, analyze, and clean up this hidden data.

Unlike simple cleanup scripts, it uses a **crowdsourced signature database** to identify which plugin owns which option—even if that plugin was deleted years ago.

### 🚀 Key Features

* **Visual Command Center:** Instantly see your "Top 5 Memory Hogs" and total "Cleanup Potential".
* **Smart Analysis Engine:** Automatically identifies **780+ signatures** (plugins, themes, and core options) so you know exactly what you are deleting.
* **The "Transient Killer":** One-click cleanup for thousands of temporary cache files (`_transient_`) that clutter your DB.
* **Forensic Trash System:** Deleted items are moved to a separate "Trash" table, allowing you to **Undo/Restore** mistakes instantly.
* **Global Bulk Actions:** Select and modify thousands of rows across multiple pages with a single click.
* **Developer Console:** A hidden tool for power users to inspect raw data, toggle "Deep Clean" mode, and manage the JSON signature database.

### 🛡️ Safety First
We believe performance tools should be safe.
1.  **Trash, don't Delete:** We move options to a safety table first.
2.  **Core Protection:** Critical WordPress options are locked and cannot be deleted.
3.  **Backup Awareness:** The system warns you if you haven't backed up recently (via the Developer Console).

== Installation ==

1.  Upload the plugin files to the `/wp-content/plugins/siby-autoload-cleaner-analyser` directory, or install the plugin through the WordPress plugins screen directly.
2.  Activate the plugin through the 'Plugins' screen in WordPress.
3.  Navigate to **Tools > Autoload Cleaner** to start analyzing your database.

== Frequently Asked Questions ==

= Is it safe to delete "Unknown" options? =
"Unknown" simply means our database doesn't recognize the prefix yet. You should use the "Value Preview" tooltip to inspect the data. If it looks like it belongs to an old plugin you no longer use, it is likely safe to delete. **Always make a full database backup before running bulk operations.**

= Can I restore deleted items? =
Yes! Items are moved to the "Trash" tab first. You can restore them with one click. If you "Delete Permanently" from the Trash, they are gone forever.

= How do I contribute new signatures? =
We love contributors! If you find a plugin prefix that isn't in our database, please verify it and submit a Pull Request to our GitHub repository.

== Screenshots ==

1. **Dashboard View:** The main interface showing health status, memory hogs, and the filterable options grid.
2. **Developer Console:** The advanced panel for inspecting raw data, managing signatures, and restoring backups.
3. **Advanced Filtering:** Powerful tools to filter by size, status, or autoload state, plus export options.
4. **External Search:** The built-in tool to identify unknown options using the WordPress.org API.

== Changelog ==

= 1.0.0 =
* Initial release.
* Added "Smart Sort" for accurate Yes/No column sorting.
* Added "Transient Killer" for bulk cache cleanup.
* Introduced JSON-based signature analysis engine.