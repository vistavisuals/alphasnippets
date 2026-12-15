=== Alpha Snippets ===
Contributors: alphatechies
Tags: code snippets, php snippets, css, javascript, conditional logic
Requires at least: 6.0
Tested up to: 7.2
Stable tag: 1.0
Requires PHP: 7.4
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Lightweight PHP, PHP + HTML, CSS, and JavaScript code snippets with OPcache atomic storage, Tags, Advanced Conditional Logic, and zero paywalls.

== Description ==

Alpha Snippets is a fast, modern, production-grade code snippet manager for WordPress. Add custom PHP, HTML + PHP, CSS, and JavaScript snippets directly from a clean dark-mode interface without editing theme files, paying for paywalled features, or adding database bloat.

= Key Features =

* **Zero Database Bloat:** Snippets and metadata are stored as OPcache-accelerated flat files inside a protected uploads directory (`wp-content/uploads/alphasnippets/`), eliminating extra database queries on every page load.
* **Tags:** Organize snippets across multiple reusable tags (e.g., `#WooCommerce`, `#SEO`, `#Seasonal`), filter instantly, and enable, disable, or clean up entire tags in one click.
* **Advanced Conditional Logic (Free — No Paywall):**
  * **Rule Groups:** Combine rules with `AND` inside a group and `OR` across groups, with **Include** and **Exclude** operators on every rule.
  * **Date & Time Rules:** Schedule snippets by **Date Range**, **Time Range** (including overnight ranges), or **Day of the Week** using your WordPress site timezone.
  * **Page Targeting:** Searchable AJAX selector supporting **Homepage / Front Page**, **Blog / Posts Page**, and any published WordPress Page.
  * **Smart PHP Deferral:** PHP snippets with Page rules automatically defer to the `wp` hook so WordPress conditional tags work accurately.
* **Four Snippet Types:**
  * **PHP:** Run Everywhere, Frontend Only, or Admin Only.
  * **HTML + PHP:** Insert via Shortcode (`[alpha_snippet id="..."]`), Site Wide Header, Body Open, Footer, Before Content, or After Content.
  * **CSS:** Enqueued cleanly via WordPress inline styles (Everywhere, Frontend Only, or Admin Only).
  * **JavaScript:** Enqueued cleanly via WordPress inline scripts (Site Wide Header, Site Wide Footer, Admin Header, or Admin Footer).
* **Production Hardening:**
  * Exclusive file locking on manifest writes to prevent race conditions under concurrent requests.
  * Atomic file writes with OPcache and stat-cache invalidation.
  * PHP syntax validation (`TOKEN_PARSE`) before saving or activating.
  * **Fatal Error Auto-Recovery:** Automatically deactivates a crashing PHP snippet on shutdown so you are never locked out of WordPress.
  * Built-in Safe Mode (`?alphasnippets_safe_mode=1` or `define( 'ALPHA_SNIPPETS_SAFE_MODE', true );`).
  * Clean zero-footprint uninstall across single-site and multisite installations.

== Contribute ==

Alpha Snippets is open-source under GPLv3 or later, built by Vista Visuals. Contributions, bug reports, and pull requests are welcome on GitHub:

* Repository: https://github.com/vistavisuals/alphasnippets
* Organization: https://github.com/vistavisuals/

== Installation ==

1. Download the `alphasnippets.zip` file.
2. In your WordPress admin dashboard, go to **Plugins > Add New > Upload Plugin**.
3. Choose `alphasnippets.zip`, click **Install Now**, and then **Activate Plugin**.
4. Open **Alpha Snippets** from the WordPress admin sidebar to create and manage your snippets.

== Frequently Asked Questions ==

= How do I recover if a PHP snippet causes an issue? =

Alpha Snippets automatically deactivates a PHP snippet if it triggers an uncatchable fatal error. You can also append `?alphasnippets_safe_mode=1` to any WordPress admin URL while logged in as an administrator, or add `define( 'ALPHA_SNIPPETS_SAFE_MODE', true );` to `wp-config.php`.

= Where are snippets stored? =

Snippets are stored in `wp-content/uploads/alphasnippets/` protected by `.htaccess`, `web.config`, `index.php`, and `index.html` to block direct HTTP access.

= How does Advanced Conditional Logic work? =

Toggle **Advanced Conditional Logic** inside the snippet editor. Add rules using **Page** (Homepage, Blog Page, or searchable WP Pages) or **Date & Time** (Date Range, Time Range, or Day of the Week), set each rule to **Include** or **Exclude**, combine multiple rules with **AND**, and add additional **OR** groups as needed.

== Changelog ==

= 1.0 =
* Initial production release of Alpha Snippets.
* Lightweight PHP, HTML + PHP, CSS, and JavaScript snippet manager with OPcache-accelerated atomic flat-file storage in `wp-content/uploads/alphasnippets/`.
* Tags with editor chip input, list filtering, search by tag, and one-click AJAX Enable All / Disable All / Remove Tag actions.
* Advanced Conditional Logic (`AND`/`OR` Rule Groups, Include/Exclude) supporting Date Range, Time Range (with overnight support), Day of the Week, and searchable AJAX Page targeting.
* Automatic `wp` hook deferral for PHP snippets with Page conditions.
* Built-in Safe Mode (`ALPHA_SNIPPETS_SAFE_MODE` constant and `?alphasnippets_safe_mode=1`), PHP syntax validation (`TOKEN_PARSE`), exclusive manifest file locking, fatal-error shutdown auto-deactivation, and clean uninstall.
