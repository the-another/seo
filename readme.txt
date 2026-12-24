=== The Another SEO ===
Contributors: theanother, ziontrooper
Tags: seo, open graph, schema, sitemap, breadcrumbs
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 1.13.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Performance-first SEO for WordPress at catalog scale: templated titles/meta, Open Graph, Twitter Cards, Schema.org JSON-LD, breadcrumbs, sitemaps.

== Description ==

The Another SEO is built for WordPress installs with very large content catalogs. Instead of computing SEO output on every request, it maintains an indexable table — one row per public post, page, or term — and serves titles, meta tags, and sitemaps from it.

* **Template-driven titles and descriptions** — per-post-type templates with tokens like `%%title%%`, `%%excerpt%%`, `%%sep%%`, and `%%sitename%%`, with per-post overrides in the editor.
* **Open Graph and Twitter Cards** — social tags emitted on every managed page; WooCommerce products upgrade `og:type` to `product` with price and availability.
* **Schema.org JSON-LD** — a connected graph (WebSite, WebPage, Article, Product, BreadcrumbList) emitted as a single `application/ld+json` block.
* **Breadcrumbs** — a `the-another/seo-breadcrumbs` block plus a PHP template tag, backed by Schema.org BreadcrumbList markup.
* **Sitemaps at catalog scale** — chunked XML sitemap files written to disk and served statically, with a live root index at `/sitemap.xml`; core's `/wp-sitemap.xml` is disabled while the plugin serves its own tree.
* **Site verification** — Google Search Console, Bing, Yandex, Yahoo, and Meta domain verification by meta tag, plus virtually-served verification files for Google, Bing, and Yandex (no FTP, nothing written to disk).
* **Tracking snippets** — GA4, Google Tag Manager, and Meta Pixel, with filters for per-page secondary properties and consent gating.

The initial index backfill runs in background batches via Action Scheduler, so activation stays instant even on sites with millions of objects.

== Installation ==

1. Upload the plugin files to the `/wp-content/plugins/the-another-seo` directory, or install the plugin through the WordPress plugins screen directly.
2. Activate the plugin through the 'Plugins' screen in WordPress.
3. Review templates and enabled post types under Settings → The Another SEO. The initial background index builds automatically after activation.

== External services ==

This plugin can load third-party scripts, but only when you configure them. With no IDs entered, the plugin contacts no external service.

**Google Analytics (GA4), Google Tag Manager and Google Ads**

Loaded only when you enter a GA4 Measurement ID, a Tag Manager Container ID, or a Google Ads Conversion ID on the Webmaster Tools settings tab. These scripts are served from `googletagmanager.com` (`/gtag/js`, `/gtm.js`, `/ns.html`) and send your visitors' IP address, user agent, and the URL being viewed to Google. GA4 and Tag Manager use this for analytics measurement; Google Ads uses it for conversion measurement and remarketing — a different purpose, which is why the plugin treats a Google Ads ID as a marketing tag rather than an analytics one when honouring your visitors' consent choices.

Terms of service: https://policies.google.com/terms — Privacy policy: https://policies.google.com/privacy

**Meta Pixel**

Loaded only when you enter a Meta Pixel ID on the Webmaster Tools settings tab. The script is served from `connect.facebook.net` and sends your visitors' IP address, user agent, the URL being viewed, and any Meta cookies already present in the browser to Meta, which uses them for advertising measurement and ad targeting. A tracking image is also requested from `facebook.com/tr`.

Terms of service: https://www.facebook.com/legal/terms/businesstools — Privacy policy: https://www.facebook.com/privacy/policy/

**Bing UET (Microsoft Advertising)**

Loaded only when you enter a Bing UET Tag ID on the Webmaster Tools settings tab. The script is served from `bat.bing.com` (`/bat.js`) and sends your visitors' IP address, user agent, and the URL being viewed to Microsoft, which uses them for conversion tracking and remarketing.

Terms of service: https://about.ads.microsoft.com/en-us/resources/policies/microsoft-advertising-agreement — Privacy policy: https://privacy.microsoft.com/en-us/privacystatement

Site verification meta tags and verification files contact no external service; a search engine fetches them from your site.

== Frequently Asked Questions ==

= Does this work alongside other SEO plugins? =

Running two SEO plugins that both emit titles, meta tags, and sitemaps is not recommended. Deactivate other SEO plugins first.

= Where do the sitemap files live? =

Chunked sitemap XML files are written to `wp-content/uploads/taseo-sitemaps/` and served statically; `/sitemap.xml` is the live root index.

= Does it require WooCommerce? =

No. WooCommerce is optional — when present, products get `og:type=product`, price/availability tags, and Product schema.

= What happens to my data when I delete the plugin? =

All of it is removed. Deleting the plugin drops the `taseo_indexables` and `taseo_sitemap_files` tables, deletes every `taseo_` option including your settings, and removes the `wp-content/uploads/taseo-sitemaps/` directory with all generated sitemap files. Nothing is left behind, and none of it is recoverable afterwards except from a database backup.

Deactivating is the reversible option: it stops the plugin and its scheduled jobs but keeps the tables, settings, and sitemap files exactly as they are, so reactivating costs nothing. On a multisite network the cleanup runs for every site.

Reinstalling after a delete works fine — activation recreates the tables and the index rebuilds in the background, the same as a first install.

== Changelog ==





= 1.13.1 - 2026-12-24 =
* Fix: wp taseo cleanup finishes on large sites, reports progress, and stops if a database lookup fails.

= 1.13.0 - 2026-12-24 =
* New: taseo_sitemap_excluded_post_ids filter leaves single posts out of the sitemaps while their pages stay up.
* New: taseo_sitemap_recheck_posts() re-evaluates posts whose answer changed.

= 1.12.0 - 2026-12-24 =
* New: taseo_social_product and taseo_breadcrumb_trail filters.
* Fix: the Organization schema has a url, and no empty Open Graph price tags are printed.

= 1.11.0 - 2026-12-24 =
* New: IndexNow submissions for published, changed and removed pages, off by default.
* New: taseo_price_currency filter for listings priced in other currencies.

= 1.10.1 - 2026-12-19 =
* Change: the sitemap index is cached for at most 1 hour, so new sitemap files are seen the same day.
* Fix: conditional sitemap requests are compared after the `taseo_sitemap_xml` filter, so domains sharing one stored file get different validators.

= 1.10.0 - 2026-12-19 =
* Add: `taseo_canonical_url`, `taseo_robots`, `taseo_settings_subtype`, `taseo_sitemap_include_subtype` and `taseo_sitemap_group` filters, for sites that show one install on several domains.
* Change: page 2 and later of a term archive or the posts page name themselves as canonical.
* Fix: SEO metabox values are saved only to the post or term being edited, under its own subtype.

= 1.9.0 - 2026-12-17 =
* Add: `taseo_sitemap_slugs` filter to give a sitemap family a different public file name, for example `auctioneer-sitemap-1.xml` instead of `vendor_store-sitemap-1.xml`. The family's settings and data keep their key.
* Tweak: A renamed family's old sitemap address redirects (301) to the new one on the same domain, and its old files are removed.
* Tweak: A sitemap file the index lists but that has not been written yet is built from the database instead of answering 404, cached for at most 5 minutes.

= 1.8.0 - 2026-12-17 =
* Tweak: A rescan now runs one job per post type and per taxonomy, a few at a time, instead of one job that did every post before any term. On a large site the terms (region pages, auctioneers) no longer wait days behind the posts. A plugin can split one post type further, for example auctions and lots, so they run side by side.
* Add: `wp taseo rescan --type=all|posts|terms`, `--include` and `--exclude` to rescan one post type, taxonomy or split; "Rescan posts" and "Rescan terms" buttons; and a progress line per job on the General tab.
* Add: `taseo_backfill_partitions` filter to split a post type's rescan by taxonomy terms, and `taseo_backfill_max_concurrent` to change how many jobs run at once (default 3).
* Tweak: A rescan already running when you upgrade carries on from where it was.

= 1.7.0 - 2026-12-17 =
* Add: An admin view of the sitemaps. When you are logged in as an administrator, /sitemap.xml and every sitemap file are never cached for you, and each sitemap file is built fresh from the database, so you see exactly what it will contain after the next update instead of an older copy. Add `?taseo_source=file` to a sitemap file's address to see the stored file search engines get. Response headers show when each file was last written and whether it is waiting to be updated. Visitors and search engines see no change.

= 1.6.1 - 2026-12-16 =
* Fix: A rescan no longer stops for good when the server running it is restarted or replaced partway through, for example during a deploy. The rescan now picks itself up again from where it stopped, within a few minutes. If the same step keeps failing, it gives up after 5 tries instead of retrying forever.
* Fix: Each step of a rescan now stops after 2 minutes and hands the rest to the next step, so a slow step can no longer be mistaken for a crashed one.
* Tweak: `wp taseo rescan` now continues an interrupted rescan of the same mode instead of starting over. Add `--restart` to start from the beginning. The "Rescan everything" button still always starts from the beginning.

= 1.6.0 - 2026-12-16 =
* Add: A GA4 cross-domain linker setting. List the domains that should share one Google Analytics session and the Google tag links visits across them. Developers can also change the list with the `taseo_ga4_linker_domains` filter. It is empty by default, so nothing changes until you set it.
* Tweak: Tested with WordPress 7.2, and the test pipeline now pins wp-cli 2.12.0.

= 1.5.0 - 2026-09-13 =
* Add: Google Ads and Bing UET tracking. Both have their own field on the Webmaster tab, they work per brand domain like the existing tracking IDs, and a blank field inherits the default domain's value. Google Ads shares the same Google tag the GA4 field uses, so if you also use GA4, switching it on adds a line to that same script rather than loading a second copy of it.
* Add: Other plugins and themes can now change the whole set of tracking tags for a single page view — swap in a different set of IDs, add one, or turn tracking off entirely for that request. This is what a site needs when one page belongs to a single partner, or spans several and should report to none of them. Only IDs can be supplied this way, never snippets or markup, and a visitor's consent choice still has the last word.
* Fix: The tracking ID fields and the tracking output now validate against exactly the same rules. They were separate copies of the same patterns before, so it was possible for a field to accept an ID the front end then refused to use, with nothing to tell you.
* Refactor: All five tracking tags are now emitted by one shared mechanism instead of two separate ones. Nothing changes on your site: the Google Analytics, Tag Manager and Meta Pixel snippets are byte-for-byte what they were, on the same page positions.

= 1.4.0 - 2026-09-12 =
* Add: Deleting the plugin now removes everything it created. The plugin had activation and deactivation handling but no uninstall handling, so removing it from the Plugins screen left its two database tables, all of its settings, and every generated sitemap file behind. The sitemap files were the part that mattered: once the plugin is gone the `/sitemap.xml` routes stop resolving, but the XML files themselves stay in `wp-content/uploads/taseo-sitemaps/` and the webserver keeps handing them out at their own addresses, so anything that recorded those URLs carried on being served sitemaps nothing could update or invalidate. Deleting now drops the `taseo_indexables` and `taseo_sitemap_files` tables, removes every `taseo_` option including your settings, and deletes the sitemap directory — on every site of a multisite network. Deactivating is unchanged and still keeps all of it, so deactivating and reactivating remains free, and reinstalling after a delete rebuilds the index in the background exactly like a first install. A new FAQ entry spells out what is removed.

= 1.3.0 - 2026-09-12 =
* Fix: Sitemap files are now packed append-only, so they settle instead of churning. A URL joins its type's newest sitemap file, or a fresh one after it, and never an earlier file that happens to have room. Previously a slot freed anywhere in the range — a post unpublished, a listing expired, an entry deleted — was reused by the next new URL, which meant the oldest files were rewritten whenever anything new arrived. That moved their `lastmod` in the sitemap index, which is the value a search engine reads to decide whether a file is worth fetching again, so unchanged files were being re-downloaded. It also meant no file could ever empty out: on a site whose content expires, an early file can now shrink to nothing, at which point it is removed and drops out of the index the way it was always meant to. Existing sitemap membership is left as it is; the new behaviour governs URLs indexed from here on.
* Fix: A re-sync that changes nothing no longer queues its sitemap file for rebuild. Integrations that re-push their content on a schedule were marking a file dirty for every row on every pass, and each of those rebuilds re-rendered a file to exactly the same bytes while advancing the `lastmod` a crawler uses to decide whether to fetch it again. The plugin now takes the answer from the write itself, so only a change a sitemap file actually renders — a permalink, a modification time, an image, or whether the URL belongs in the sitemap at all — causes a rebuild.
* Add: Sitemap responses send a `Cache-Control` header, defaulting to 24 hours, with a per-type override on the Sitemap settings tab for every post type, taxonomy and registered URL family. Leave a field empty to use the sitewide value, or set `0` to make caches revalidate every time. Without an explicit header a shared cache in front of WordPress is free to treat a sitemap as private and store nothing, which is expensive on installs where the files live in offloaded media storage and every miss costs a full page load.
* Add: Sitemap files now send `Last-Modified` and answer a conditional request with `304 Not Modified`, decided from the plugin's own records before the file is opened at all. A crawler revalidating a file it already holds costs a single indexed lookup, with no storage read and no response body — which matters most on installs whose uploads are offloaded, where reading a sitemap file is a network round trip. A sitemap file that was emptied still reports `410 Gone` rather than claiming to be unchanged.
* Add: `taseo_delete_post_indexable()`, for plugins that delete posts with direct database queries to skip WordPress and WooCommerce delete hooks — bulk importers retiring expired content, typically. WordPress's own deletion hook never fires for those, so this plugin could not see the deletion: the sitemap kept publishing a URL that had become a 404, and the file slot was never released. Call it before the delete, alongside the existing `taseo_sync_post()`.
* Chore: Tested against WordPress 7.1. The functional and Plugin Check suites provision the version this header names, so the two move together.

= 1.2.2 - 2026-08-17 =
* Fix: A product with no price no longer emits an Offer stating an empty one. WooCommerce reports no price for anything with neither a regular nor a sale price — catalogue-only listings, "call for price" items, external and quote-driven products — and the Product schema passed that empty value straight through as the offer price, beside a real currency and stock status. Search engines read a blank price as malformed rather than absent, and report the page for it, so the offer is now left out entirely: a currency and a stock status with nothing to buy at are not an offer either. Products with a price are unchanged.

= 1.2.1 - 2026-08-16 =
* Fix: On a site with a static front page, the home request resolved as a plain page instead of the Home Page system page — a static front page satisfies `is_singular()` as well as `is_front_page()`, and the singular branch ran first. The Home Page title and description templates were unreachable, so the home title silently rendered from the front page's own post title through the page fallback template. The front-page check now runs before the singular one, the same priority custom pages already have over it and for the same reason.

= 1.2.0 - 2026-08-16 =
* Add: `taseo_sitemap_xml` filter — every sitemap document served through PHP (the live root index and every chunk served through the WordPress fallback) passes through it just before echo, so a multi-domain plugin can transform the XML per request. The Another Multi-Brand Global Styles subscribes to rewrite canonical-host URLs to the Brand domain being browsed. With no subscribers, chunks keep streaming from disk exactly as before, and a subscriber returning a non-string is ignored rather than corrupting the document.
* Fix: Sitemap requests on a non-canonical host could be served the raw chunk file by the Apache static-serve rules, bypassing PHP — and therefore any `taseo_sitemap_xml` subscriber — entirely. The static block now only serves the canonical home host (www and apex forms, any port); every other domain the install answers on falls through to the WordPress fallback where the filter runs. Cross-host URLs in a sitemap violate the sitemaps.org same-host rule and are ignored by crawlers, so a Brand domain's sitemap was previously invisible to search engines.

= 1.1.0 - 2026-08-14 =
* Add: WP-CLI commands — `wp taseo rescan`, `wp taseo regenerate`, `wp taseo status`, and `wp taseo cleanup`. Rescan and regenerate dispatch the same background jobs the admin buttons do, and take `--wait` to drive the queue and block until it drains.
* Add: `wp taseo rescan --mode=permalink` runs the rebuild that fires `taseo_permalinks_rebuilt` when it finishes, which the admin button does not. That is the one that re-seeds integrations after a store base or permalink structure moves.
* Add: `wp taseo status` reports index progress and per-content-type sitemap file and link counts — the fastest way to see whether a content type is in the sitemap at all, and how much of it.
* Add: `wp taseo cleanup` removes indexable rows and sitemap files with nothing behind them: rows for deleted posts and terms, for post types and taxonomies no longer enabled, and for sitemap families no longer registered; objects indexed under two subtypes at once, which publishes one URL from two sitemap files; and XML files left by a removed or suspended chunk, which otherwise keep answering 200 forever. It deletes by default — `--dry-run` reports the same counts without touching anything, and `--only=<rows|duplicates|files>` scopes a run.
* Add: Cleanup refuses to run when a plugin that owns existing rows looks inactive — no sitemap families registered while pushed URLs exist, or no post subtypes registered while rows carry one. Either means a provider was deactivated, not that thousands of rows became garbage. Sitemap files written in the last 15 minutes are also left alone, since a chunk being rebuilt is briefly indistinguishable from a leftover.
* Add: `--wait` reports what actually finished. A job chain that stops early on a failure leaves the queue quiet but the work incomplete, so both commands warn with the remaining progress or dirty-file count instead of claiming success.
* Refactor: The rule for whether a sitemap file is live now has a single owner shared by the sitemap index and cleanup. The two had drifted into independently written opposites of the same rule, which could have left a stale file served indefinitely.
* Refactor: The `{type}-sitemap-{n}.xml` naming pattern is defined once and referenced by the URL rewrite, the Apache rules, and the file reader, instead of being spelled out in three places.

= 1.0.0 - 2026-08-13 =
* Add: Per-domain site verification and tracking — a multi-brand site whose brands live on separate domains holds its own Google Search Console, Bing Webmaster Tools, Yandex, Yahoo, and Meta codes, its own verification files, and its own GA4 / Tag Manager / Meta Pixel IDs for each domain. Previously one set of codes was emitted on every domain, so only one could be verified at all. The Webmaster Tools tab gains a domain switcher; the site's own host is always the default and always first.
* Add: `taseo_verification_domains` filter — push a host to give it its own codes. Values are normalised and de-duplicated, and the site's own host can be neither removed nor reordered. The Another Multi-Brand Global Styles pushes every host from its published Brands' URL rules; with no subscribers the list is the site's own host and behaviour is unchanged.
* Add: Verification method selection — Google, Bing, and Yandex each verify by either a meta tag or a file, chosen per service and per domain. Each service has one input instead of two: paste the code, the file name, or the whole meta tag, and the plugin stores the bare token and derives the file name from it. Yahoo and Meta are unchanged; neither publishes a file method.
* Add: A verification value that does not fit the selected method's shape is reported rather than silently discarded — the save names the service whose value was dropped instead of reporting success over an emptied field, and each input's placeholder shows which shape its method expects.
* Add: Tracking IDs inherit the default domain when left blank, so brands sharing one analytics property need it entered once. Verification codes and files never inherit: a property is verified on its own, and inheriting would guarantee a silently failed verification instead of an obviously empty field.
* Refactor: Verification settings collapsed from two keys per service to one token plus a method. A one-time migration converts existing settings, including every per-domain record, and runs before any output. Bing and Yandex are lossless — both keys held the same token. Google is the exception, because its file method issues a credential unrelated to its meta tag: a site that had both keeps the file and loses the meta code, so its meta tag stops printing after the upgrade. A dismissible notice names every service and domain this happened to; re-add a code from Search Console to switch back to the meta tag.
* Refactor: Requests arriving on an unrecognised host — a staging alias, a bare IP, a load balancer — resolve to the default domain, which is what every host received before. Single-domain sites need no migration and see no output change.

= 0.4.0 - 2026-08-11 =
* Add: Post subtypes — one post type can be split into several SEO subtypes via the `taseo_post_subtypes` and `taseo_post_subtype` filters, each with its own templates, schema type, and sitemap family. A store keeping auctions, catalogue items, and merchandise in a single `product` post type can now treat them as three things.
* Add: `taseo_schema_graph` filter over the finished JSON-LD `@graph`, applied last, for contributing images, extra nodes, or corrections.
* Add: `taseo_template_variable_values` filter, the counterpart to `taseo_template_variables` — declaring a `%%token%%` offered it, but nothing could supply its value outside custom pages.
* Add: `taseo_sync_post()` — a public entry point for importers that write posts with direct database queries and so never fire `save_post`.
* Add: Sitemap include/exclude toggles now cover post subtypes and taxonomies, not just external URL families. Excluding one keeps its rows and per-object overrides, so re-including restores the URLs.
* Fix: A post that changes subtype no longer leaves its old row behind. The row was keyed by subtype, so the stale one kept its sitemap slot and the URL was published from two files at once.
* Fix: WooCommerce's own JSON-LD is suppressed for nodes this plugin emits, ending duplicate `Product` and `BreadcrumbList` markup on product pages. Its copies survive when schema is switched off, rather than leaving the page with nothing.
* Fix: A subtype inherits its owning post type's schema-type default, so splitting `product` no longer silently downgrades its subtypes from `Product` to `WebPage`.
* Fix: JSON-LD values are no longer HTML-encoded — titles reached the graph as `Jack Daniel&#8217;s`, which consumers render literally. HTML output is unchanged.

= 0.3.0 - 2026-08-07 =
* Add: Public sitemap push API — other plugins register URL families via the `taseo_sitemap_families` filter and push URLs with `taseo_sitemap_sync_url()`, `taseo_sitemap_delete_url()`, and `taseo_sitemap_delete_family()`.
* Add: Per-family include/exclude toggles on the Sitemap settings tab, with safe disable (files removed, membership kept) and background re-enable reconciliation.
* Add: Image sitemap tags — featured images for posts by default, arbitrary images via the `taseo_sitemap_images` filter and the push API, rendered under the Google image namespace.
* Add: Emptied sitemap chunks are tombstoned — removed from the sitemap index and answering `410 Gone` on direct requests, while URLs that never existed keep answering 404. A tombstoned chunk is reused and resurrected when its subtype gains URLs again.
* Refactor: All sitemap file I/O flows through a single storage seam that resolves the uploads location per call, so stream-wrapper offloads (e.g. S3) relocate sitemap files transparently; Apache static-serve rules are suppressed when uploads are stream-wrapped.

= 0.2.0 - 2026-07-27 =
* Add: Site verification meta tags for Google Search Console, Bing Webmaster Tools, Yandex, Yahoo, and Meta domain verification, printed on the front page only.
* Add: Verification files (`google<token>.html`, `BingSiteAuth.xml`, `yandex_<token>.html`) served with byte-exact bodies and nothing written to disk.
* Add: GA4, Google Tag Manager, and Meta Pixel snippets, all configured on a new Webmaster Tools settings tab.
* Add: Titles & Templates now offers only the variables that actually resolve for each content type, as clickable pills and a `%%` autocomplete, and rejects a template using one that cannot resolve there.
* Add: Variables show as labelled chips inside the template fields instead of raw `%%token%%` text; the stored value is unchanged.
* Add: Image fields are chosen through the WordPress media library instead of a hand-typed attachment ID, each with an optional image URL that overrides the chosen attachment.
* Add: Other plugins can register pages of their own for templating, and claim the request those pages appear on, using `add_filter()`.
* Add: Section navigation across the Titles & Templates tab.
* Add: Filters for verification tags, tracking IDs, consent gates, template variables, and image overrides.
* Fix: Saving a title or meta description template containing %%date%% silently corrupted it, storing %te%% instead.
* Fix: Saving settings returned you to the General tab instead of the tab you were on.

= 0.1.0 =
* Initial release: indexable table with background backfill, templated titles/meta, Open Graph and Twitter Cards, Schema.org JSON-LD graph, breadcrumbs block, chunked static sitemaps with live root index.
