# Changelog

All notable changes to Vale are documented here.
Format follows [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).
Versions follow [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.93.0] - 2026-12-27

More feature fixes and security patches.

### Added
- enroll subscribers in manual automations from the admin panel

### Fixed
- resolve regressions in imports, payments, redirects, invoices and admin forms
- close remaining deferred audit findings with regression tests
- require password for 2FA disable, scope post slugs by language, align membership cancellation
- correct checkout, payment, admin and infrastructure defects
- save emptied menus and refuse coupons with invalid dates
- link reply mails to the public address and limit edited comments
- store purchase filters and week delays of automation steps
- keep posts and media when a user is deleted
- fire subscriber.created for every new subscriber
- refund PayPal subscription payments from the admin panel
- keep omitted post fields on API updates
- correct content, shop, newsletter, cache and update handling
- correct e-invoice totals and withdrawal deadlines
- repair third-party comments and enforce comment rules
- exclude expired content from sitemap, feeds and public pages

### Security
- harden login, SSO, API tokens, payments and role permissions
- close deferred SSRF, mail header and pagination overflow defects
- keep 2FA secrets out of the user list and stop privilege escalation
- harden login, sessions, permissions and API access
- verify amount, currency and order on every payment
- patch Slim XML DoS advisory and refresh dependencies

### Performance
- load less JavaScript and CSS on front end and admin

### Changed
- rename 2FA setup session key constant flagged by the secret scan
- update npm and composer dependencies

### Documentation
- update AGENTS.md to the current code
- correct the agent skills against the current code

## [0.90.2] - 2026-12-19

Minor improvements and bug fixes on compliance and upcoming e-invoices.

### Added
- show product ID next to slug heading in edit mode
- warn when content slug shadows a manual alias
- add consent-aware ad fallback and comment embed gating
- KoSIT validator script and optional CI job
- issue invoices through the ledger with XRechnung and ZUGFeRD output
- add the invoice ledger and EN 16931 document builders

### Fixed
- add dark mode border to product form submit button
- sync all product form values in preview draft
- add spacing above final URL block
- clear sale price in product preview draft and API
- allow trusted internal webhook hosts and fix dark mode webhook form
- use Publish label for publish block and quick-publish action
- inject alias conflict resolver into content controllers
- inject e-invoice builders into the admin order controller
- keep optional consent categories unticked before a decision
- make generated XRechnung XML pass the KoSIT Schematron rules
- keep order numbers unique when a random candidate collides

### Changed
- rename lpPreviewDraft to vlPreviewDraft
- update composer and npm dependencies
- move the e-invoice settings card to Compliance

### Documentation
- document TRUSTED_OUTBOUND_HOSTS webhook allowlist in skill and agent guide
- add TRUSTED_OUTBOUND_HOSTS to env generator and installer
- ask webhook purpose and map it to real Vale events
- ask for product or ID in vale-webhook skill

## [0.90.1] - 2026-12-06

Minor regression fixes following the security overhaul and expanded testing.

### Fixed
- close the admin sidebar when tapping outside on mobile
- make order status badges readable in dark mode
- report the applied version in the update success message
- announce new orders to admins in the order email
- improve the order admin screen in dark mode and on mobile
- apply CSP nonce to shortcode-generated inline scripts

### Changed
- add translations for order and update messages

## [0.90.0] - 2026-12-05

Getting closer to the first version. This version brings lots of compliance features which helps you be compliant with the rules by selecting a profile from the settings. Also, we made a huge scan of hardcoded strings and added multiple admin and site languages. Enjoy!

### Added
- add a page template skill for admin-only theme editing
- select cart items with checkboxes and remove them together
- merge IP privacy into the Privacy & Data Rights tab
- gate provider captchas behind cookie consent and move privacy tabs to Legal
- close PayPal agreements before a scheduled plan change can charge
- add a resizable admin sidebar with an icon rail
- email the subscriber when a scheduled plan change is due
- schedule PayPal plan changes for the next billing period
- offer plan switching on the membership page
- let Stripe subscribers switch plans with proration
- email the customer when a free trial starts
- record a zero-amount order when a free trial starts
- flag orders with a withdrawal declaration in the admin list
- show withdrawal declarations on the order detail page
- add an online cancellation button for subscriptions
- add central data retention settings with a manual sweep
- add shop-wide, per-product and per-variation warranty
- return to the caret position after saving a post
- add warranty and guarantee information to the compliance checklist
- pasting markdown text automatically formats the contents
- treat status-derived delivery dates as estimates, not proof of delivery
- record the delivery date when an order is completed
- start the withdrawal period from the delivery date
- surface business orders in the admin order list
- flag business orders on the admin order page
- adapt the business tax field to the billing country
- normalize VAT number inputs as they are typed
- add age gates and review anchors to product pages
- hide out-of-stock products by default in shop listings
- complete B2B checkout validation and digital delivery rules
- add B2B checkout with VIES validation and reverse charge
- add compliance tooling for legal, products and orders
- include the withdrawal page in the legal footer
- create the legal footer menu from the compliance screen
- add verified review compliance item and return shipping disclosure
- add online withdrawal function
- add per-variation product documents
- per-variation unit price and 30-day lowest price
- label each manual document and show them on order pages
- support several manual links, unit price, 30-day lowest price and checkout waiver
- add product compliance fields, digital waiver and product page tabs
- add legal compliance profile, dashboard advisories and footer legal links
- add cookie consent banner with gated scripts, comments and embeds
- logo and sitename as default header to all mail templates
- toggle the dashboard cards from their headers
- translate the CPT label in the sidebar and permission groups
- translate the renamed sidebar entries
- translate the role, permission and group labels
- add a compact admin density setting
- remember the editor fullscreen mode across reloads
- compare a revision with any other revision
- show who saved a post or page last and when
- recover unsaved collaboration edits after a reload or a closed tab
- bulk-select every matching post, page and product
- add progressive web app support
- open editor links in a new tab with Ctrl/Cmd+Click
- render URL-less menu items as headings and footer columns

### Fixed
- show one rail toggle on mobile and placeholder campaign sender
- keep guest reviews open while verified buyers only binds logged-in users
- accept late withdrawal statements and use the EU button wording
- require the consumer's name on the online withdrawal statement
- stack cart columns into a card row and clamp checkout fields on mobile
- keep the shop search box and variation fields inside their column
- keep dark-mode primary buttons visible and rename sequences to automations
- keep settings links and the sidebar resize tooltip in place
- show a tooltip when an admin quick action label is truncated
- enforce verified buyer reviews without requiring an account
- roll back a plan change when Stripe cannot collect the proration invoice
- separate the scheduled plan notice from the cancel button
- make terminate end trials and start billing on paid plans
- keep a failed PayPal termination visible as cancelling
- re-ask the age gate after a 24-hour confirmation window
- label trial and past-due rows in the subscriber list
- show the running trial subscription in the subscriber list
- fall back to a fresh Stripe price for archived products
- make Stripe plan changes work with archived products
- raise the secondary text contrast on the subscriber list
- add breathing room above the subscribe button
- list each newsletter subscriber once despite multiple subscriptions
- harmonise the subscription card typography across themes
- terminate cancels the Stripe agreement immediately
- keep the newsletter subscribers page readable in dark mode
- handle Stripe invoice.paid and expose the subscription endpoint
- roll the membership period forward when a trial converts
- hydrate subscribers whose email or token is NULL
- translate the membership status shown to customers
- allow the Checkout.com sandbox page in form-action
- fail the membership signup log without an order, not the signup
- drop the trailing colon from the Turkish reply-to label
- allow the Stripe Checkout handoff in form-action
- tolerate comments without an author email
- never confirm a cancellation the gateway refused
- accept any age restriction from 1 to 99 instead of only 16 and 18
- issue invoices in the store's default frontend language
- escape translated captcha toggle labels used in Alpine
- insert pasted markdown even when a node is unsupported
- gate the VAT check on the business fields and animate it
- reuse the order button's spinner for the VAT check
- require the business details and tidy the VAT check button
- make the checkout order step and order emails compliance-ready
- fit the B2B checkout fields on one row
- correct outdated next steps in the installer
- translate the theme metadata labels
- keep the Nova preview bar below the fixed header
- reduce excess top spacing on content and account pages
- tighten blog and page spacing across themes
- keep out-of-stock products visible by default in shop listings
- refine legal settings layout and refund defaults
- use the default content language in admin pickers
- prevent duplicate withdrawal submissions
- keep the footer menu action outside the settings form
- render admin flash messages once and honour the admin density
- keep content language separate from the admin interface language
- unregister service worker and clear PWA caches when disabled
- hardcoded strings now fully translateable
- apply the admin density on screens with their own settings array
- expire theme previews and keep shop search on one line
- put the shop page size number into the translated string
- translate the coupon count and type labels
- translate the coupon create and edit dialogs
- center the empty category rows
- translate the save shortcut tooltips
- translate post status badges
- translate product status badges
- translate the form builder's required label
- use the shared copy button in the form builder
- translate the form builder field types and empty state
- translate the remaining admin input placeholders
- translate the content type URL placeholders
- translate the custom field builder and support flags
- name the user search fields in its hint
- align the admin search hints with what each list matches
- translate the product form title and submit button
- translate the product shipping labels and size the mode pickers
- translate the order detail screen
- translate the date presets and order screen labels
- widen the role search hint
- translate the post list titles and type names
- stop the admin panel from being served stale
- translate the quick action labels
- give the roles search box its own translated placeholder
- translate the media select-all counter
- translate the media sort direction options
- translate the last hardcoded editor labels
- translate the shared table headers and search boxes
- translate the editor toolbar and picker strings
- register every editor string in window.VL_I18N
- keep sentence parts in one translatable string
- compose "Edit/Create <type>" titles through one placeholder
- translate the table pagination bar
- translate the webhook event labels
- rewrite the Turkish webhook payload copy
- correct the Turkish REST API description
- size the country dropdown in Country Tax Rates to its label
- describe webhooks as HTTP hooks for every event
- localize the dashboard system notices
- centre the panel reorder arrows on their card heading
- keep the collaboration strip on screen while the toolbar is pinned
- list every translation file in the default language dropdown
- show the save state beside the status select in the rail bar
- keep the collaboration strip inside the editor toolbar
- send the mail logo and links as absolute URLs
- serialise the rate limiter counter under a file lock
- follow collaborators inside composite blocks and between tabs
- merge a user's tabs into one collaboration presence entry
- remove doubled top padding above pages with a flash message
- stop staff from deleting their own account on the storefront
- let the media bulk bar select every file in the listing
- keep hover state on initially active settings tabs
- center footer columns regardless of their count
- center the footer menu columns

### Security
- neutralise CSV formula injection in every export
- require the current password before enabling or rotating 2FA
- harden login, email change and API token auth
- replace inline script allowance with a per-request CSP nonce

### Changed
- give every admin link one shared colour style
- sync missing translation keys across locales
- update dependency versions
- align the withdrawals list with the comments screen
- translate the legal compliance additions
- developers can change the position of the tooltip arrow
- localization overhaul
- translate the remaining hardcoded admin labels
- pass every table macro label through __()
- complete the Turkish translations
- bump twig/twig to 3.31.0 and chart.js to 4.6.2
- group routine dependabot updates per ecosystem
- sync the translation catalog
- rename the plugin kill switch env var to DISABLE_PLUGINS
- update npm and composer dependencies

### Documentation
- teach the translations skill about the editor dictionary

### Testing
- cover a withdrawal declaration that arrives after the long stop
- cover scheduled PayPal plan changes end to end
- pin subscriber pagination and totals with the subscription join
- cover the Stripe and PayPal membership return paths
- keep the expiry and sale-date tests independent of today
- align hide-title spacing expectations with compact page layouts

### Removed
- combine unreleased migration files and use single one

## [0.79.0] - 2026-11-23

This version adds profile pages, new field types on custom contents and forms, new interface languages, and fixes some issues on cron, email sending, and editor.

### Added
- add media picker uploads and improve media-text controls
- export form submissions as CSV or JSON
- suggest tags in automation rule inputs
- add a date field to the form builder
- add required and phone options to custom content type fields
- add H2-only and H3-only options to table of contents
- default mail templates add site logo
- rename the admin Publish label to Publish Now
- complete Turkish interface translation
- complete German interface translation
- German, French, Spanish and Italian interface translation files
- add public author pages with bios, display names and profile SEO
- add user profile pictures across account, posts and admin
- commit release metadata and push master before tagging
- local version bump script for version.php, README badge and CHANGELOG
- email the admin a digest of cron-published content

### Fixed
- render mail buttons with theme-driven text color
- require explicit schedule before unlisted content goes public
- let ProseMirror track selections inside contentDOM blocks
- default invalid media thumbnails to an empty array
- keep media+text selection and lists in the nested editor
- bust cached media thumbnails after replacing a file
- render custom fields in content feeds
- show admin dates in the current language
- show field labels in the submission preview
- delete a form's submissions with the form
- keep the pinned editor toolbar below the rail bar
- use the navigation icons for system content types
- render the content preview with a real post entity
- suffix generated content type slugs when the path is taken
- keep the README badge alt text in sync during release builds
- report the real app version from version.php in the health endpoint
- use a neutral gray for editor focus and selection rings
- drop leftover blue hover state on settings sub-tabs
- remove stray quote from mail template editor buttons

### Changed
- update environment generator languages
- derive supported locales from resources/lang files
- update dependencies
- bump version

### Added
- plugin drop-in system: `content/plugins/<slug>/plugin.php` manifests and always-on `content/mu-plugins/*.php`, loaded after the container and before routes
- `php vale plugin:list`, `plugin:install`, `plugin:check-updates`, `plugin:update`, `plugin:enable` and `plugin:disable` commands
- `/admin/plugins` screen (System → Plugins, `system.plugins`) with activation toggle, version requirements and last recorded error
- global plugin switch on `/admin/plugins` (`plugins_enabled` setting, on by default): off skips every plugin and mu-plugin, 404s their assets, hides the sidebar entry and keeps per-plugin activation state; the screen stays reachable from Settings → Features with an Off badge and warning
- `/plugin-assets/{slug}/{path}` route serving enabled plugins' `assets/` through a default-deny extension whitelist with path containment
- plugin-to-plugin dependencies: `requires_plugin` in `plugin.php` (`['acme-core' => '^1.0']`) — enabling requires the dependency to be installed, enabled and version-compatible, and the loader re-checks it against the plugins it actually loaded
- plugin manifest metadata: `description`, `license` and `homepage` (http/https only, shown under the plugin name) plus `requires_ext` alongside `requires_vale` / `requires_php` — an unmet extension now skips the plugin instead of failing at runtime
- `plugin_asset_url()` helper for plugin-owned styles, scripts and fonts
- plugin-owned migrations (`content/plugins/<slug>/migrations/`) with applied tracking in the `plugin_migrations` setting
- `php vale plugin:migrate [slug] [--dry-run]`
- Plugins card (with a "Manage plugins" link) on Settings → General → Features, shown to users with `system.plugins`
- plugin list shows pending migration count per plugin and the outcome of the last migration run (applied/reverted count or failure message)
- plugin ZIP installation from `/admin/plugins` and `php vale plugin:install`: safe extraction, manifest validation, slug derivation and disabled install; existing plugin directories are never overwritten, and must-use drop-ins are clearly filesystem-only
- plugin update feeds: an optional `updates` URL in `plugin.php` plus `/admin/plugins` **Check for plugin updates** / per-plugin **Update** actions, with SHA-256 verification, Vale/PHP/plugin requirement checks, automatic backup and migration; applying an update is explicit
- automatic plugin update checks through cron (at most once every 24 h, gated by the software-update settings) and a dashboard **Plugin updates** status notice; plugin updates are never auto-applied
- `front_page_title` filter for plugins that change the front-end document title
- optional `'settings' => '/admin/...'` manifest link shown as a Settings button and clickable plugin title on the plugin list, plus a **Website** button when `homepage` is declared
- plugin list search and pagination, following `CLIENT_SIDE_SEARCH_FETCH_LIMIT` for browser-side filtering/paging and falling back to server-side slicing for larger lists
- must-use drop-ins are listed as **Must-Use** rows in the same plugin table (search/pagination included) with a disabled Delete action instead of a separate card
- optional header metadata for must-use drop-ins (`Plugin Name`, `Version`, `Description`, `License`, `Website`) fills the same columns as regular plugins
- license and website labels on the plugin list and a `Vale Version:` badge, with inline CLI examples
- install and last-update dates under the migrations column, recorded in the `plugin_lifecycle` setting and falling back to file timestamps for existing plugins
- column visibility picker on the plugin list, with the plugin name column locked and the bulk-select column hidden
- **Delete** action on the plugin list: removes the plugin files only, or with **Include settings and data** rolls back applied migrations and removes `plugin:<slug>:*` settings, activation, failure, update cache and migration records
- reversible plugin migrations: optional `down` callable plus `php vale plugin:migrate --rollback [--all] <slug>` (newest first, dry-run supported)
- `admin_nav_groups` filter so plugins can add their own sidebar entries
- declarative admin sidebar entry in `plugin.php` (`admin` block: label, href, group, permission, icon), injected automatically while the plugin is enabled; top-level entries are drag-sortable and their position is kept in `admin_nav_order`
- theme template editor warns when a bundled theme (`default`, `dark`, `nova`, `vivid`) is edited, since updates replace its files — use a child theme instead

### Changed
- enabling or disabling a plugin flushes the full-page cache, so guest pages never keep rendering a plugin that was just switched off
- upgrades add the `system.plugins` permission and grant it to `super_admin`/`admin`, so plugin management works on existing installations without a manual role edit
- plugin migrations run automatically on activation (CLI + admin toggle) and on every cron run, so new schema arrives without a request executing DDL
- updates treat `content/` as a protected path; plugin code, activation and migration records survive every release
- Docker images create and mount `content/` (`vale-content` volume) and the installer checks both plugin directories
- bundled themes stay release-owned: user themes are never in the update package, customizations belong in a child theme

### Security
- plugin assets are never served for disabled plugins, blocked by an extension whitelist (no PHP/HTML), and protected against traversal, dotfiles and symlink escapes
- plugin load failures are isolated and rate-limited in the `plugin_failures` setting, with a `.disabled` / `VL_DISABLE_PLUGINS` kill switch checked before any plugin file is included

### Documentation
- developer and admin guides for plugins, the `vale-plugin` agent skill, and `plugin:*` CLI reference

## [0.60.584] - 2026-09-02

### Added
- demo release build entry

## [0.10.4] - 2026-08-21

Updated release notes

### Added
- commit message convention to AGENTS.md and pre-commit hook
- multi-language fallback content notice with Nova theme popup
- multi-language fallback content notice system
- fix card builder layout and responsive multi-column stacking
- add flexible multi-column field layout support to forms and CPTs
- add PostgreSQL support and Docker Compose database profiles
- add PostgreSQL database support and dynamic version requirement checks
- add PostgreSQL database support and version requirement checks
- add PostgreSQL database support
- remove hardcoded fallbacks and enforce strict requirements config
- enhance EOL audit script to check configured DB minimum versions in CI/CD without active connection
- include SQLite in EOL audit tool and support modern database LTS
- update database requirements to MySQL 8.4 and MariaDB 11.8 with validation & EOL audit
- update database requirements to MySQL 8.4 & MariaDB 11.8 with EOL audit tool
- completely unify and secure WordPress, Shopify, Etsy, eBay, and Amazon importers
- secure Shopify, Etsy, eBay, and Amazon product importers
- robust Shopify, Etsy, eBay, and Amazon product importers
- Add multi-language translation and fallback support for Forms
- support importing products from Shopify, Etsy, eBay, and Amazon
- add shopify, etsy, ebay, and amazon product importers
- upgrade system requirements to PHP 8.3 and centralize PHP extensions config
- implement cookies-less bounce/staytime, entry/exit, UTM analytics, and subscription coupons
- implement bounce/staytime analytics and coupons for membership plans
- add WordPress Polylang import support and flexible combinable CLI switches
- add WordPress Polylang import support and modular CLI filters
- add custom Link Button editor block and shortcode rendering
- make feature card title areas fully clickable for expansion
- add light mode toggle and collapsible feature cards in wizard
- move migrate-urls to vale cli and improve logic
- add image carousel to Tiptap editor and shortcode processor
- implement comprehensive multi-language (i18n) support
- finalize Tiptap 3 migration with advanced Table Bubble Menu
- complete Tiptap 3 migration and dark mode UI optimization
- migrate Tiptap to version 3 and implement local build system
- implement dynamic routing prefixes and automatic 301 redirects
- enhance SEO system with global toggle, social previews, and media picker
- add automatic 301 redirects for slug changes
- exhaustive versioned documentation and rebranding
- exhaustive modular documentation system for Vale
- exhaustive and modular versioned documentation system
- add comprehensive and modular documentation system
- comprehensive documentation system for Vale
- complete and modular documentation system for Vale
- finalize comprehensive and modular documentation system
- add modular and highly detailed documentation system
- add comprehensive versioned documentation system
- refine documentation with detailed guides and user-friendly installation
- add versioned, multi-language documentation system
- add versioned documentation system and fix ESM error
- add versioned documentation system using VitePress
- add product sorting and stock filtering to shop storefront

### Fixed
- retain wizard admin account during sample data seeding
- add missing SettingsRepositoryInterface imports
- support reverse proxy https detection in installer
- resolve bubble menu visibility and editor stats dark mode issues
- resolve Tiptap 3 duplicate extensions and dark mode UI issues
- resolve cpt permissions, access control, and ui refinements
- resolve cpt permissions, access control, and ui inconsistencies
- enhance cpt access control and sidebar visibility
- ensure cpt permissions are registered and respected
- correctly detect changed files in GHA pull requests
- improve page cache invalidation for product sold counts
- enable table dragging and resolve CI failures
- enable table dragging by preventing fixed-width overrides

### Security
- harden flash messages, redirects, and password hashing

### Changed
- Reduce vale-env volume size to 100Ki
- Update captain-definition for CapRover persistent volumes
- normalize line endings to LF via .gitattributes
- switch settings to domain interface, add archive noindex

### Added

### Fixed

### Security

### Changed

<!-- manual entries below -->
First automated release
<!-- MANUAL NOTE: This release requires PHP 8.3+ -->
> **Important:** Before updating, please ensure your server meets the minimum PHP 8.3 requirement.
<!-- end manual note -->

## [0.10.2] - 2026-05-17

### Security
- Hardened path traversal protection in static file serving (`index.php`)
- Fixed PHP object injection vulnerability in `FileCache` — `unserialize` now uses `allowed_classes: false`
- Upload MIME type is now verified via `finfo_open` instead of trusting the client-supplied `$_FILES['type']`
- SVG uploads: content sniffed to confirm real SVG before accepting `image/svg+xml`

### Added
- Auto-update pipeline: `UpdateService`, `BackupService`, `MaintenanceMode`, `SignatureVerifier`, `PreUpdateChecker`
- Cron-based update checks via `CronService`
- Settings UI: auto-check / auto-apply controls with dependency warning
- Release signing with Ed25519 via `scripts/prepare-release.php --generate-key`
- Pre-commit hook to block accidental secret commits (`.githooks/pre-commit`)
- Manual release workflow (`release-manual.yml`) with `workflow_dispatch`
