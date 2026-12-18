# Autoload Cleaner & Analyzer - User Guide & FAQ

## Hosting Recommendation

**We recommend hosting the full, detailed version of this documentation on your official website (<www.zetozone.com>).**

* **Why?** It allows for better formatting, the inclusion of screenshots/videos, and improves SEO for your domain. It also establishes a dedicated support hub.
* **For the WP Repository:** Use a brief "Quick Start" section and a "Common Questions" FAQ, with a prominent link: *"For the complete user guide and advanced tutorials, visit our [Official Documentation](https://www.zetozone.com/autoload-cleaner-docs)."*

---

# User Guide

## Introduction

**Autoload Cleaner & Analyzer** helps you optimize your WordPress database by identifying and managing "autoloaded" options. Reducing the size of autoloaded data can significantly improve your site's speed and time-to-first-byte (TTFB).

## Installation

1. **Upload:** Upload the plugin files to the `/wp-content/plugins/siby-autoload-cleaner-analyser` directory, or install directly via the WordPress 'Add New' plugin screen.
2. **Activate:** Activate the plugin through the 'Plugins' screen in WordPress.
3. **Start:** Navigate to **Tools > Autoload Cleaner** to start analyzing your database.

## Dashboard Overview

Upon opening the plugin, you are presented with a health snapshot of your database options.

* **Top 5 Memory Hogs**: Instantly see which options are consuming the most memory on every page load.
* **Cleanup Potential**: Displays the total size of "orphaned" options (data left behind by deleted plugins/themes) that can likely be safely removed.
* **System Health**: Checks for critical requirements (PHP 7.4+, WP 6.0+) and the status of the signature file.

## Key Features

### 1. Analysis & Cleaning

* **Run Analysis**: Scans your `wp_options` table using our **Smart Analysis Engine** to categorize data.
* **The "Transient Killer"**: Safely remove thousands of temporary cache files (`_transient_`) that clutter your DB with one click.
* **Top Suspects**:
  * **Critical Only**: Shows the most likely candidates for removal.
  * **Deep Clean Mode**: A more aggressive scan for thorough optimization.

### 2. Filtering & Sorting

Easily find specific data using the advanced filters:

* **Size**: Filter by Large (>50kb), Medium, or Small options.
* **Status**:
  * *Orphaned*: Options from deleted plugins/themes.
  * *Active*: Options in use by current plugins.
  * *Core*: WordPress system options.
* **Autoload Status**: View only Enabled or Disabled options.
* **Text Search**: Find options containing specific keywords.

### 3. Safety First

* **Database Backup**: Before making changes, you can create a backup of your current options. The plugin allows you to **Restore** if anything goes wrong.
* **Forensic Trash System**: Deleted items are moved to a safety table provided by the plugin ("Trash Page"), allowing you to **Undo/Restore** mistakes instantly.
* **Signature File**:
  * Download your current configuration as a JSON file.
  * Upload/Restore a signature file to apply known safe configurations.
  * *Note: Our analysis engine uses a crowdsourced signature database to identify option owners.*

## Managing Options (The Table View)

* **External Search**: Unsure what an option does? Click the **Magnifying Glass** icon. It searches the WP Repository to see if it belongs to a known plugin, or searches Google for more context.
* **Toggle Autoload**: Switch an option's autoload status between "Yes" and "No". Disabling autoload for large, rarely used options can improve performance without deleting the data.
* **Global Bulk Actions**: Select multiple items to Bulk Delete or Bulk Toggle their status.

## Exporting Data

Need to analyze data offline or migrate settings?

* **Export to CSV**: Great for spreadsheet analysis.
* **Export to JSON**: Useful for backups or developer inspection.

---

# Frequently Asked Questions (FAQ)

**Q: Is it safe to delete "Orphaned" options?**
A: Generally, yes. Orphaned options are usually leftovers from plugins you have already deleted. However, we always recommend capturing a **Backup** using the plugin's backup feature before performing bulk deletions.

**Q: Is it safe to delete "Unknown" options?**
A: "Unknown" simply means our database doesn't recognize the prefix yet. Use the "Value Preview" tooltip or the external search (magnifying glass) to inspect the data. If it looks like it belongs to an old plugin you no longer use, it is likely safe to delete. **Always make a full backup first.**

**Q: What does "Toggle Autoload" do?**
A: It keeps the data in your database but stops WordPress from loading it on *every single page visit*. This is perfect for large options that are only needed occasionally (like plugin settings pages), saving memory on your front-end.

**Q: I deleted something by mistake! Can I get it back?**
A: Yes! Go to the **Trash** tab (if you just deleted it) to restore it. If you performed a bulk clean after making a backup, use the **Restore** feature in the dashboard.

**Q: What is the "Signature File"?**
A: A signature file contains a snapshot of known option states. You can use it to re-apply optimization settings to this site or replicate your safe configuration to another website.

**Q: How do I contribute new signatures?**
A: We love contributors! If you find a plugin prefix that isn't in our database, please verify it and submit a Pull Request to our GitHub repository. This helps the analysis engine get smarter for everyone.

**Q: How do I know which options are "Memory Hogs"?**
A: The dashboard highlights the top 5 largest autoloaded options. Focus on these first, as optimizing them yields the biggest performance gains.
