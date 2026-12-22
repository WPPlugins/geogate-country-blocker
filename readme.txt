=== GeoGate - Country Blocker ===
Contributors: devoptixtech
Tags: country, blocking, security, geolocation, ip blocking
Requires at least: 5.0
Tested up to: 7.1
Stable tag: 1.0.0
Requires PHP: 7.2
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Block visitors by country with GeoGate: allow or block lists, block logs, analytics, a real-time monitor and an optional CAPTCHA challenge.

== Description ==

**GeoGate** helps you secure your WordPress site by restricting access based on the visitor's geolocation (country) or IP address. Upon activation, the plugin detects the activating admin's country and automatically sets that as the only allowed country. All other visitors from different countries are blocked, unless they use a secret key parameter to temporarily whitelist their IP. Country detection uses a fully offline MaxMind GeoLite2 (or compatible) database file by default: lookups happen on your own server and no visitor data is sent anywhere. You can switch to the ip-api.com service instead, in that mode each visitor's IP address is sent to ip-api.com to determine its country. See the External services and Privacy sections below.

**Key Features:**

* **Automatically allows the admin's country** on plugin activation.
* **Flexible IP-to-country lookups** – fully offline lookups from a MaxMind GeoLite2 Country (or compatible) `.mmdb` database file by default, with an optional ip-api.com integration you can switch on.
* **Allowlist or blacklist mode** – choose whether the country list acts as an allowlist or blocklist without re-entering countries.
* **Temporary access** via a customizable secret URL parameter (e.g., `?MySecretKey=1`).
* **CAPTCHA Challenge** – allow blocked visitors to solve a CAPTCHA to gain temporary access (supports Google reCAPTCHA v2/v3, hCaptcha, Cloudflare Turnstile).
* **Real-Time Activity Monitor** – live dashboard showing active visitors, recent blocks, and traffic statistics.
* **Analytics Dashboard** – comprehensive charts and statistics about blocked attempts.
* **Manual blacklisting and safelisting of IPs** for added security and to accommodate uptime monitors.
* **Optional email alerts** when new visitors are blocked.
* **Admin bypass** so logged-in admins can always access the site (toggleable in the code).
* **Detailed logging** of blocked attempts in a custom database table, displayed in the WP admin.
* **Custom response controls** – personalise the block page title/message, choose the HTTP status (403, 410, 451) or redirect to any URL.
* **Automatic log cleanup** with configurable retention plus a one-click "Clear Logs" button.

Use the plugin settings page (**GeoGate** menu in WP admin) to configure the list of allowed countries, blacklisted countries, blacklisted IPs, and whether email alerts are enabled.

== Installation ==

1. **Upload the plugin folder** to the `/wp-content/plugins/` directory, or install via the WordPress "Add Plugin" feature.
2. **Download the GeoLite2 Country database** (or another compatible MaxMind DB format country database) from [MaxMind](https://dev.maxmind.com/geoip/geolite2-free-geolocation-data) and upload the `.mmdb` file in **GeoGate** → **Settings** (or place it somewhere on your server where PHP can read it and enter its path) (needed for the default offline lookups; you can also switch to the remote API in Settings instead).
3. **Activate the plugin** through the "Plugins" menu in WordPress.
4. Upon activation, the plugin will:
   * Detect the activating admin's IP.
   * Determine the corresponding country using your lookup method (the local database when one is configured; without one, the fallback country is used until you upload a database or enable the remote API in Settings).
   * Set that country as the **only** allowed country in the plugin settings.
5. Go to **GeoGate** → **Settings** in your WordPress admin menu to adjust configurations (e.g., secret key, blacklisted countries, blacklisted IPs, etc.), choose the IP lookup method, and (optionally) provide the absolute path to your `.mmdb` file for offline lookups.

== Frequently Asked Questions ==

= Where do I get the GeoIP database file? =
You can download the free [GeoLite2 Country database](https://dev.maxmind.com/geoip/geolite2-free-geolocation-data) from MaxMind (requires a free account). Upload the `.mmdb` file to a readable location on your server (for example, inside `wp-content/uploads/`) and paste the absolute file path into the **GeoIP Database Path** field on the plugin settings page.

= My IP geolocation is incorrect. How do I fix it? =
Local GeoIP databases occasionally have outdated entries. MaxMind updates GeoLite2 weekly, so download the latest release when you notice inaccuracies. You can also manually add or remove countries on the settings page to adjust who is allowed or blocked.

= What if I accidentally block myself? =
You can add your IP manually to the temporary whitelist by using the URL parameter (`?YourSecretKey=1`), solve the CAPTCHA challenge if enabled, or log in as an admin (if admin bypass is enabled). Alternatively, you can deactivate the plugin via FTP or your hosting control panel and adjust settings.

= Does this plugin store any visitor data? =
The plugin stores IP addresses and (optionally) country codes in a custom log table when visitors are blocked. This is purely for security and administrative review. Remove or adjust this functionality as needed to comply with privacy regulations.

= Can I bypass the plugin if I'm an administrator? =
Yes, by default, if you are logged in with `manage_options` capability. You can change or remove this bypass in the plugin code.

= Can I customise the block page or send visitors somewhere else? =
Yes. The settings page lets you change the block page title/message (with placeholders for `{ip}`, `{country_code}`, and `{reason}`), choose the HTTP status code to send (403, 410, or 451) or redirect visitors to a custom URL with the status code of your choice.

= How do I only block a handful of countries? =
Stay in the default allowlist mode when you want to permit just the countries you list. Switch to "Use Blacklist Mode" to list only the countries you want to block, everything else will be allowed automatically.

= How can I clear or trim the log table? =
Use the "Clear Logs" button on the Block Logs screen to wipe all entries instantly. You can also configure automatic log cleanup from the settings page, set the retention to `0` days to keep everything indefinitely.

= What CAPTCHA providers are supported? =
The plugin supports Google reCAPTCHA v2 (checkbox), Google reCAPTCHA v3 (invisible), hCaptcha, and Cloudflare Turnstile. You can configure your preferred provider in the settings page.

= How does the Real-Time Monitor work? =
The Live Monitor shows real-time visitor activity including active visitors, recent blocks, and traffic statistics. Data updates automatically every 3 seconds and is stored temporarily.

== Screenshots ==

1. **Settings Page** – Configure allowed/blacklisted countries, IPs, CAPTCHA, and email alerts.
2. **Blocked Attempts Log** – View a list of recently blocked visitors.
3. **Analytics Dashboard** – Visual charts and statistics about blocked traffic.
4. **Live Monitor** – Real-time view of active visitors and recent blocks.

== External services ==

This plugin uses the following external services. Each one is used only in the situation described, and only after the site administrator has chosen or configured it as described.

**ip-api.com** (country lookup, API mode)
Only when the administrator explicitly selects Remote API mode in Settings, the plugin sends the visitor's IP address to ip-api.com to determine the visitor's country, for every visit that is not already cached. The default is Local Database mode, which performs lookups on the server itself and sends nothing to any external service.
Service: https://ip-api.com/
Terms of use: https://ip-api.com/docs/legal
Privacy policy: https://ip-api.com/docs/legal

**Google reCAPTCHA** (optional, only if the administrator enables the CAPTCHA challenge and selects Google reCAPTCHA)
When enabled, the challenge page loads Google's reCAPTCHA script and the plugin sends the visitor's CAPTCHA response token to Google's verification endpoint to confirm the visitor is human.
Service: https://www.google.com/recaptcha/
Terms of use: https://policies.google.com/terms
Privacy policy: https://policies.google.com/privacy

**hCaptcha** (optional, only if the administrator enables the CAPTCHA challenge and selects hCaptcha)
When enabled, the challenge page loads the hCaptcha script and the plugin sends the visitor's CAPTCHA response token to hCaptcha's verification endpoint.
Service: https://www.hcaptcha.com/
Terms of use: https://www.hcaptcha.com/terms
Privacy policy: https://www.hcaptcha.com/privacy

**Cloudflare Turnstile** (optional, only if the administrator enables the CAPTCHA challenge and selects Turnstile)
When enabled, the challenge page loads the Turnstile script and the plugin sends the visitor's CAPTCHA response token to Cloudflare's verification endpoint.
Service: https://www.cloudflare.com/products/turnstile/
Terms of use: https://www.cloudflare.com/website-terms/
Privacy policy: https://www.cloudflare.com/privacypolicy/

**MaxMind** (optional, administrator initiated only)
The plugin never contacts MaxMind on its own. If the administrator downloads or updates the offline database, they obtain the GeoLite2 Country database from MaxMind themselves (a free MaxMind account is required) and either upload the file or provide a direct download URL in the plugin settings.
Service: https://www.maxmind.com/
Terms of use: https://www.maxmind.com/en/geolite/eula
Privacy policy: https://www.maxmind.com/en/privacy_policy

== Privacy ==

GeoGate records blocked visits (IP address, country, page and time) in the site's own database so the administrator can review them in the Block Logs, Analytics and Live Monitor pages; this data stays on the site's server and is removed automatically according to the log retention setting, or immediately with the Clear Logs button.
Only if the administrator selects Remote API mode, visitor IP addresses are sent to ip-api.com as described in the External services section. Local Database mode, the default, performs all lookups on the server and sends no visitor data to any external service.
GeoGate does not track administrators, does not phone home, and contains no advertising or analytics of its own.

== Credits ==

GeoGate includes these third-party libraries, both GPL-compatible:

* MaxMind DB Reader for PHP (Apache License 2.0, Copyright MaxMind, Inc.), in `includes/MaxMind/`, reads .mmdb database files. Source: https://github.com/maxmind/MaxMind-DB-Reader-php
* Chart.js 4.6.1 (MIT License), in `assets/js/chart.umd.js`, draws the Analytics charts. This file is the unmodified official minified build; the human-readable source is at https://github.com/chartjs/Chart.js (tag v4.6.1) and is built with `npm run build`.

Country data in Local Database mode comes from the administrator's own GeoLite2 Country database file, provided by MaxMind.

== Changelog ==


= 1.0.0 =
* Uploaded and downloaded GeoIP databases are now validated and stored with WordPress' own upload handlers in `uploads/geogate-country-blocker`; uninstall cleanup added; Analytics, Live Monitor and CAPTCHA screens now show their translated text correctly.
* Upgrading now carries a validated GeoIP database from the old storage folder into the new protected folder, so lookups keep working after the upgrade; a database file that fails validation is rejected instead of crashing the check.
* First release of GeoGate - Country Blocker by DevOptix Technologies.
* Allow or block visitors by country, with a plain Allow-only / Block list choice; registration blocking by country; IP blacklist and trusted IPs; secret-key bypass; CAPTCHA challenge for blocked visitors.
* Block Logs, an Analytics dashboard and a Real-Time Activity Monitor that all show the same recorded blocks, newest first.
* GeoIP by API or by an offline MaxMind database you download or upload in Settings.
* Sites upgrading from the plugin's previous release keep everything: settings, block logs and any GeoIP database are carried over automatically on activation.
* Review fixes: activation now creates all database tables cleanly, lookups default to the offline local database (the remote API is opt-in only), all scripts and styles are enqueued, Chart.js updated to 4.6.1, and the MaxMind terms link corrected.

== Upgrade Notice ==

= 1.0.0 =
First release of GeoGate - Country Blocker by DevOptix Technologies. If you are coming from the plugin's previous release, your settings, logs and GeoIP database move over automatically, nothing to reconfigure.
