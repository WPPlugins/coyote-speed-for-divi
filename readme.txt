=== Coyote Speed for Divi ===
Contributors: wiredcoyotedigital
Tags: cache, performance, page speed, divi, webp
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.8.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A lean speed plugin for Divi 5 sites. Page caching, bloat removal and image and font optimisation, without the settings maze.

== Description ==

Most speed plugins try to be everything to everyone. Coyote Speed for Divi does the essentials for Divi 5 brochure sites, blogs and business sites, and nothing else.

It works alongside Divi's own performance features instead of fighting them. Divi already handles critical CSS and only loads the CSS and JavaScript each page needs, so this plugin never touches Divi's CSS.

= Not affiliated with Divi or Elegant Themes =

Coyote Speed for Divi is an independent plugin made by Wiredcoyote Digital. It is not affiliated with, endorsed by or sponsored by Elegant Themes, Inc. or the Divi theme. Divi and Elegant Themes are trademarks of Elegant Themes, Inc., used here only to describe which theme this plugin works with.

= What it does =

* **Page caching.** Each page is saved as a ready-made file. On Apache and LiteSpeed servers it's sent straight from disk without loading WordPress at all.
* **Divi-aware cache clearing.** The cache clears itself when you save pages, posts or menus, or change Divi presets, design variables, Theme Builder templates or theme options.
* **Never caches what it shouldn't.** Logged-in users, the Divi Visual Builder, previews, searches and 404 pages always get the live site.
* **Understands Divi's Conditions.** Date and time conditions refresh the page at the exact moment they change, not on a timer, and a one-off rule that has passed caches normally. For cookie, page visit and cart conditions, visitors without the cookie get the cached page and those with it get the live page. Pages using number of views, browser or operating system conditions aren't cached. Logged-in, user role and URL parameter conditions work as normal.
* **Form-safe caching.** Pages with forms, such as Divi contact forms and Divi Form Builder, are cached too. They're refreshed every 6 hours, so the form's security code never expires before a visitor sends it. That means one-page sites with a contact form get cached as well.
* **Browser caching and compression.** Divi's generated CSS is always re-checked, so design changes show up straight away.
* **Removes WordPress extras most Divi sites never use:** emoji scripts, embeds, XML-RPC, header clutter, Dashicons for visitors, block-editor CSS on Divi-built pages and self-pingbacks. It also calms the Heartbeat and limits revisions.
* **Optional extras, off until you switch them on:** defer JavaScript (jQuery is left alone so Divi keeps working), remove jQuery Migrate, preconnect and preload hints, local Google Fonts (with the main font files preloaded, so text doesn't jump when the font arrives) and WebP images.
* **Delay until the visitor interacts.** List heavy third-party scripts, such as review, chat or social widgets, and they load on the visitor's first scroll, tap, click or key press instead of slowing the first view of the page.
* **Database tidy-up:** old revisions, spam, expired temporary data and orphaned data, on demand or weekly.

= What it deliberately leaves out =

Critical CSS, unused-CSS removal and CSS/JS combining (Divi handles CSS itself), CDN rewriting, lazy loading (WordPress does this natively), dashboards and reports.

= Built-in safeguards =

Page caching steps aside automatically, while every other feature keeps working, when:

* your host already caches pages and doesn't allow caching plugins (WP Engine, Kinsta, Pantheon, Flywheel, Pressable, WordPress.com, GoDaddy Managed WordPress),
* your host runs its own page cache in front of WordPress (detected from your site's response headers, for example on Hostinger or SiteGround, or Cloudflare set to cache whole pages),
* another page-caching plugin is active,
* WooCommerce or Easy Digital Downloads is active. Shops need cart-, checkout- and stock-aware caching, which this plugin leaves out to stay lean,
* BuddyPress, Ultimate Member or s2Member is active,
* the site is part of a multisite network (not yet tested).

Caching switches itself back on if the situation changes.

= Coyote Speed for Divi Pro =

Everything above is free, with no locked features or upgrade nags. For shops, managed hosts and Cloudflare, there's an optional paid add-on, [Coyote Speed for Divi Pro](https://wiredcoyotedigital.com/coyote-speed-for-divi/). It uses the same settings page and adds:

* **Shop-safe WooCommerce caching.** Shop, product and category pages are cached for browsing visitors. Anyone with something in their basket gets the live site, basket, checkout and account pages are never cached, and a product's page refreshes when its stock changes.
* **Host cache clearing.** On SiteGround, WP Engine, Kinsta, Pantheon, LiteSpeed and Cloudways, the host's own page cache is cleared automatically whenever this plugin clears its cache.
* **Cloudflare cache clearing**, for one page or the whole site.
* **Preloading.** After the cache is cleared, and once a day, every page in your sitemap is visited in the background, so the first real visitor gets a cached page.
* **Settings export and import**, to set up your next site in two clicks.

Pro is sold yearly for 1 site, 5 sites or unlimited sites. [See Pro pricing](https://wiredcoyotedigital.com/coyote-speed-for-divi/#pricing).


== Installation ==

1. Deactivate any other caching or optimisation plugin.
2. Install and activate Coyote Speed for Divi.
3. Go to Settings > Coyote Speed for Divi. The safe options are already on.
4. Open your site in a private window and check it. Then switch on the optional extras one at a time, checking menus, sliders and forms after each.

== Frequently Asked Questions ==

= Does it work with Divi's Conditions (show or hide a module by date, cookie and so on)? =

Yes, whether this plugin or your host does the caching. Divi decides who sees a module with conditions when it builds the page, so the plugin checks each page's conditions before caching it:

* **Date and time:** the page is kept until the next moment the condition could change (the date and time you set, midnight, or the "from" and "until" times), then rebuilt. A rule such as "show after 9am on Friday" is cached until exactly 9am on Friday, then cached normally from then on.
* **Cookie, page or post visit, cart contents:** Divi decides these from a cookie. Visitors without that cookie, which is most of them, get the cached page. Visitors with it get the live page, and their version is never saved.
* **Number of views, browser, operating system:** the page isn't cached. Divi updates its view counter with a cookie on every visit, and browser or system checks would need a separate copy per device.
* **Logged-in status, user role, URL parameter, product purchased and the rest:** cached as normal.

Pages Divi tracks visits on, for a "has visited" condition elsewhere on the site, aren't cached either, so that Divi can record the visit. Conditions set in a Divi preset are included. Developers can change how any condition is treated with the `csfd_condition_cache_level` filter.

When your host (SiteGround, for example), Cloudflare or another caching plugin does the caching instead, that cache gives every visitor the same copy and knows nothing about Divi's rules. So pages with any of the date, cookie, visit, cart, views, browser or operating system conditions above are sent with a "don't keep this page" instruction, the same one Divi uses when it rebuilds its CSS. Those pages load live; every other page is cached as normal.

= How do I know caching is working? =

Open a page in a private browser window and view the page source. A cached page ends with a line like `<!-- Cached by Coyote Speed ... -->`. In your browser's developer tools (Network tab), the page's response headers include `X-Coyote-Cache: HIT`.

= Which Divi settings should I use? =

Leave Divi's dynamic CSS, dynamic modules, dynamic icons, dynamic JavaScript and critical CSS on. If you switch on Defer JavaScript in this plugin, switch off Divi's "Defer Additional Third Party Scripts". If you switch on local Google Fonts, switch off Divi's "Improve Google Fonts Loading" if your version has it. The settings page tells you if either clash is switched on.

It also warns, on the Dashboard and in Divi's Theme Options, when your custom CSS has a { without its }. One missing brace makes browsers ignore the styles after it, which is a common reason a Divi header or menu suddenly breaks.

= My host already caches pages. Is this plugin still useful? =

Yes. The plugin spots the host's cache, steps its own page cache aside and says so on the settings page. Everything else still applies to the pages the host saves. Pages whose Divi Conditions the host's cache can't follow, such as cookie or date rules, are sent with a "don't keep this page" instruction, so visitors always see the right version. Remember to clear the host's cache from your hosting control panel after changing pages or settings, otherwise visitors keep getting the old saved copy.

= Does it work with LiteSpeed Cache, WP Rocket or Autoptimize? =

Yes. On a LiteSpeed server, LiteSpeed Cache is the better page cache, so this plugin spots it and steps its own page cache aside. Everything else keeps working, and pages whose Divi Conditions LiteSpeed Cache can't follow are kept out of its cache.

Some settings in these plugins do the same job as this plugin's, or can trouble Divi. When one of them is active, the settings page lists the ones switched on, with the change to make for each: deferring or delaying JavaScript in both plugins, combining CSS or JavaScript, unused-CSS and asynchronous CSS, Google Fonts and WebP. WP Rocket caches pages too, so this plugin's page cache steps aside for it in the same way. Autoptimize doesn't cache pages, so this plugin keeps caching them, with Autoptimize's changes included.

= Which scripts should I delay? =

Third-party widgets that don't need to appear the instant the page opens: review badges, chat bubbles, social feeds and booking widgets. Avoid delaying anything the page needs to look right, such as sliders and menus. Delayed scripts don't run for visitors who leave without touching the page, so delaying analytics means those visits aren't counted.

= Does it work on multisite networks? =

Not yet. On a multisite network, page caching stays switched off for safety; every other feature works.

= Does it work on Nginx? =

Yes, with two differences. Cached pages are sent by PHP instead of directly by the web server: still fast, but not as fast as on Apache. Browser caching, compression and WebP serving need adding to your server's own configuration, because Nginx ignores .htaccess files.

= Does it work with WooCommerce? =

The plugin is safe to use on a shop, but it pauses page caching there. Every other feature still works.

Coyote Speed for Divi Pro, a paid add-on, adds page caching built for WooCommerce shops: baskets and checkouts are never cached, and product pages refresh when their stock changes. Details at https://wiredcoyotedigital.com/coyote-speed-for-divi/

= Are pages with contact forms cached? =

Yes. Many forms include a hidden security code that WordPress expires after 12-24 hours, so a normal cached copy would eventually stop accepting submissions. Coyote Speed for Divi spots these pages, caches them separately and refreshes them every 6 hours. It checks their age on every visit, so a visitor always has at least 6 hours to send the form. These pages are sent by PHP instead of directly by the web server: a little slower than other cached pages, but much faster than building the page each time.

= Does it work with membership and course plugins? =

Yes, with plugins that use the normal WordPress login, such as MemberPress, Paid Memberships Pro, Restrict Content Pro, LearnDash, LifterLMS and Tutor LMS. Logged-in members always see live pages. Logged-out visitors all see the same public pages, so those are cached. If a public page shows live information, such as places left on a course, add it to "Never cache these pages".

= A page looks different to visitors than in the Visual Builder =

Click "Purge page cache and Divi's CSS" in the Coyote Speed for Divi menu on the admin bar. It does the same as Divi's own Clear CSS Cache button and clears the page cache in one go. Divi rebuilds each page's CSS on its next visit.

= What happens when I deactivate it? =

The cached pages and the plugin's .htaccess rules are removed straight away, and your settings are kept. Deleting the plugin also removes its settings and downloaded fonts. WebP copies of images are left in place, since they're harmless.

== External services ==

This plugin uses one outside service, Google Fonts, and only if you switch on "Host Google Fonts on this server".

* **What it is and why:** Google Fonts (fonts.googleapis.com and fonts.gstatic.com) supplies the fonts your Divi design already uses. The plugin downloads them so your own server can serve them instead.
* **What is sent and when:** the first time a page needs a font that hasn't been downloaded yet, your server requests that font's stylesheet and files from Google, once per font. Only the font addresses are requested. No data about your visitors or your site's content is sent. After that, visitors load the fonts from your own server and nothing is sent to Google.
* **Provider:** Google LLC. Terms of service: https://policies.google.com/terms. Privacy policy: https://policies.google.com/privacy

Apart from this, the plugin only sends requests to your own site: to warm up the cache for your home page after it has been cleared, and to check whether your host already caches pages. These requests never leave your site.

The scripts listed in the settings page's "Delay until the visitor interacts" box are only matched against scripts your site already loads. The plugin never contacts them itself.

== Screenshots ==

1. Status panel and page caching settings.
2. Removing WordPress extras and the block editor CSS options.
3. JavaScript, fonts and image settings.
4. Database clean-up and recommended Divi settings.

== Changelog ==

= 1.8.0 =
* New: "Purge page cache and Divi's CSS" in the admin bar menu and on the settings page. It does what Divi's Clear CSS Cache button does and purges the page cache, in one click.
* New: the settings page points out Divi, WP Rocket and Autoptimize settings that clash with this plugin's, with the change to make for each, as it already did for LiteSpeed Cache.
* New: a warning on the Dashboard, Divi's Theme Options and the settings page when your custom CSS has a { without its } (or a } without its {), with the line number.
* Improved: the admin bar menu now also appears when the host caches pages, for clearing Divi's CSS and, with Pro, the host's cache.

= 1.7.2 =
* New: when LiteSpeed Cache is active, the settings page lists its settings that overlap with this plugin or can trouble Divi, with the change to make for each.

= 1.7.1 =
* Fixed: when the host (SiteGround, for example), Cloudflare or another caching plugin caches pages, pages with Divi date, cookie, visit, cart, views, browser or operating system conditions are no longer kept by that cache, so visitors always see the right version. The plugin sends the same "don't keep this page" instruction Divi uses when it rebuilds its CSS.

= 1.7.0 =
* Improved: pages with Divi date and time conditions are refreshed at the exact moment a condition changes, instead of every 15 minutes. One-off rules that have passed cache normally.
* Improved: pages with cookie, page visit, post visit and cart conditions are cached for visitors without the cookie. Visitors with it get the live page.
* Fixed: pages Divi tracks visits on (for a "has visited" condition elsewhere) are no longer cached, so Divi can record the visit.
* Product purchased conditions now cache normally, because they never apply to logged-out visitors.

= 1.6.2 =
* New: pages that use Divi's Conditions are cached safely. Cookie, browser, operating system and visit conditions: never cached. Date and time conditions: refreshed every 15 minutes.

= 1.6.1 =
* New: warns when SiteGround Speed Optimizer's "Combine CSS Files" is on, which can break Divi 5 layouts for logged-out visitors.
* New: where page caching is paused for a shop or a host cache, a one-line note says what the optional Pro add-on does about it.
* Readme: describes the Pro add-on.

= 1.6.0 =
* First public release.
