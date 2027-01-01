# Changelog

All notable changes to `capell-app/site-discovery` will be documented in this file.

## Unreleased

- A page without a title is not named on the Sitemap page; the pages below it stay. Its internal name was shown.
- The Sitemap page and the XML sitemap of a large site need much less memory: they no longer read the text of every page. With 600 pages, the Sitemap page could not be made by a server that gives PHP 128 MB.
- The Sitemap page follows a page that is published, unpublished or deleted at the next visit, also where no queue worker runs. It needs an HTML Cache that takes pages away without a worker, too.
- Saving many pages at once, as an import does, no longer leaves failed sitemap jobs behind, and the last change always reaches the sitemap. A build that found another one still running gave up, so a page saved in the meantime could stay out until the next save. A sitemap that cannot be built still shows as a failed job.
- The sitemap leaves out a page that names another page as its main version, and keeps the pages below it. The copy is listed again as soon as its main page is unpublished, closed or deleted.
- The XML sitemap follows a page that opens or closes at its planned time. It kept its old list until somebody saved another page of the site.
- The change at the planned time of a widget is finished on a site that treats a missing value as an error. It stopped at the list of pages for the sitemap.
- The XML sitemap no longer starts a session or sets cookies. Each request of a crawler left a stored session behind. A closed site stays closed.
- The XML sitemap no longer says how often a page changes. It said `always` for nearly every page, or repeated the page's cache time, so `never` could tell a crawler not to come back. An entry's date now moves when only the page's words were edited.
- The Sitemap page leaves out a page as soon as it is unpublished, deleted, closed or reaches its planned end. Its stored copy kept naming the page until it was next cleared.
- The XML sitemap goes with its site. There is none while a site is switched off or after it is deleted, and a site that takes over an address has its own sitemap there.
- A page with a **Priority** no longer stops the sitemap being generated or makes the visitor Sitemap page answer 500. An odd or blank priority or cache time counts as not set.
- On PostgreSQL and MySQL the sitemap lists every public page again. A page was left out when neither it nor its page type had ever had a **hidden** setting, which on a new site was every page, the home page included. Discovery Foundation makes the list, so everything else that reads it is put right too.
- With HTML Cache installed, the visitor Sitemap page is now served from its stored copy to signed-out visitors who already have a session, at whatever address the site gives it. Nothing needs configuring.
- Declared Site Discovery cacheable. The visitor Sitemap page lists the same public pages for everyone and is already stored by the shared HTML cache; the manifest now says so.
- `capell:xml-sitemap` skips a site without a domain, and builds the other sites when one fails. It stopped at the first of them. It still ends with an error when a site failed.
- On an inline queue the debounced sitemap regeneration now runs once as the request, command or job ends. It used an after-response dispatch, which stayed registered on the application and ran again whenever the application terminated.
- Serve the XML sitemap at the standard `/sitemap.xml` by default, read every sitemap path from `capell.sitemap.xml_path` (page alias, sitemap index chunks, loader, health check), and permanently redirect the previous `/sitemap-xml` path, including path-prefixed and `?p=N` chunk requests, so existing installs keep working. Re-running sitemap page setup moves a stored `sitemap-xml` page alias to the configured path.
- Added typed sitemap extension payloads for hreflang alternates, image, video, and news metadata.
- Changed chunked XML sitemap writing to avoid duplicating the full URL list with `array_chunk`.
- The Public URL Registry shows a long list in parts and names the site of each address. A page that HTML Cache has not stored yet no longer counts as work: the first visitor stores it.
- Retired the obsolete unauthenticated Google/Bing sitemap ping roadmap item in favour of the supported IndexNow notifier path.
- Aligned manifest and docs copy with the outcome-led marketplace listing and committed sitemap/registry screenshot gallery.
- Prepared package metadata and documentation for ongoing Capell 0.0.x package work.
- Building the sitemap of a site with several domains reads the public addresses once, not once for each domain.

## 2026-06-03

- Improved marketplace and Composer package copy for the Site Discovery listing.
- Added diagnostics-style health checks for public URL contributors, sitemap storage, incremental state, and HTML sitemap wiring.
