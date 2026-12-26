---
name: vale-page-template
description: "Builds a Vale front-end template from a design or an existing HTML page by asking questions (page, post, custom content type or shop product; static markup or dynamic content; which parts stay editable in admin; admin-only delivery or child-theme ZIP) and generating the Twig file: templates/page-templates/<name>.twig for pages, templates/<type>.twig for a CPT, post.twig / shop/product.twig overrides — including converting pasted HTML into Twig with __(), url(), get_media_url() and shortcodes. USE FOR: create page template without source code, convert HTML to Twig, custom landing page, CPT single template, redesign a product page. DO NOT USE FOR: scaffolding a whole theme (use vale-theme), admin panel UI, editor blocks (use vale-editor-block), plugin code (use vale-plugin)."
license: AGPL-3.0
metadata:
  project: vale/vale
  reference: vale-docs/en/latest/developer/themes.md
---

# Build a Vale Front-End Template

This skill works **without a Vale source checkout**. Everything it produces can be delivered through the admin panel (System → Themes → Edit Templates) or as a child-theme ZIP, so a user with only panel access can still add a template.

## Context map (verified paths and behaviour)

Twig loader stack, most specific first: `themes/<active>/templates/` → `themes/<parent>/templates/` → `resources/views/` (`ThemeManager::buildTemplatePaths()`).

| Surface | File | Rendered by |
|---|---|---|
| Page | `themes/<theme>/templates/page-templates/<name>.twig` | `resources/views/page.twig` via `{% include 'page-templates/' ~ page.pageTemplate ~ '.twig' %}` |
| Post | `themes/<theme>/templates/post.twig` | `PostController` → `post.twig` (`{% extends "layout.twig" %}`) |
| Custom content type (CPT) | `themes/<theme>/templates/<type-slug>.twig` | tried first for `/<type-slug>/<slug>`, falls back to `post.twig` on `LoaderError` |
| Shop product | `themes/<theme>/templates/shop/product.twig` | `ShopController` → `shop/product.twig` |
| Shop archive | `themes/<theme>/templates/shop/index.twig` | `ShopController` → `shop/index.twig` |

Rules that decide the shape of every file:

- **A page template is included inside `page.twig`, which already extends the site layout.** It must NOT contain `{% extends %}`, `<html>`, `<head>` or `<body>`; it renders inside `<main>` and keeps the site header/footer. The only exception is a page whose body already holds a full HTML document (`page_template` = `none`, rendered by `layout_bare.twig`).
- **A page template must start with a description comment** — the admin dropdown reads it, so the display name comes first:
  `{# DESCRIPTION: Sign-Up - registers a new user through the account API. #}`.
  Format: `{# DESCRIPTION: <Display name> - <one-line purpose>. #}`. Without it the dropdown falls back to the file name with dashes turned into spaces. File slug = display name in kebab-case, `^[a-z0-9_-]+$`, at most 50 characters (`Post::MAX_PAGE_TEMPLATE_LENGTH`).
- **A page template renders inside `page.twig`**, which already extends the layout. For a page that must NOT show the site header/footer, the theme's `page.twig` maps the template slug (or `none`) to `layout_bare.twig` — see 3.1b.
- **Do not put a page template at the theme root.** `themes/<theme>/page-templates/` is never loaded; it must be under `templates/`.
- **Post / CPT / shop templates are real views**: `{% extends "layout.twig" %}` plus `{% block content %}…{% endblock %}`. Never wrap them in another `<html>`.
- `placeholder` for page template selector lives on the page edit screen: right-rail **Publish → Template** dropdown (`page_template`), options come from `ThemeManager::discoverPageTemplates()`.
- The admin theme editor only lists files that physically exist under `themes/<theme>/templates/`, and only creates **page templates** ("New Page Template") and **CPT templates** ("New Template for <type>"). Post/shop overrides therefore need a child theme (ZIP) when the user has no filesystem access.
- Save is validated server-side: `ThemeController::saveTemplate()` tokenizes + parses the Twig and answers `422` with the parse error, so the admin editor is a real syntax gate. It also invalidates only that template's compiled cache and flushes the page cache.
- Templates created in a **bundled** theme (`default`, `dark`, `nova`, `vivid`) usually survive an update, but a future release shipping the same filename overwrites them. Custom page templates are not in the package, so they are left alone; a `post.twig` override is not — use a child theme for whole-file overrides.

## Phase 1 — Ask (required before writing any file)

Ask these in order and wait for answers:

1. **Template name.** Ask for the display name the editor should show (e.g. `About Us`) and derive the kebab-case file slug (`about-us`). The name is not optional: it becomes the first line, `{# DESCRIPTION: <Display name> - <one-line purpose>. #}`, and the admin Template dropdown shows exactly that text. Confirm the purpose sentence with the user in the same question.
2. **Which surface?** Page, post, custom content type (which slug?), shop product, or shop archive (product listing)?
3. **Static or dynamic?**
   - *Static* — the design is fixed; the copy lives in the template and the user pastes/attaches the HTML.
   - *Dynamic* — text and body come from the CMS (page body, post body, CPT fields), so the template has editable regions.
   - If dynamic, which parts stay editable: full body, hero title/subtitle, a set of custom fields, media images?
4. **Do you have the HTML?** If static, request the complete markup (and its images/CSS/JS references). If the design is a screenshot only, say so — the template will be rebuilt from scratch, not converted 1:1.
5. **Site chrome:** should the page keep the site header/footer (embedded), or is it a standalone page with its own nav and footer (bare layout)? For standalone pages, ask whether several pages will share that design — that decides between a reusable page template and a one-off `None` page body (3.1b).
6. **Links and CTAs** — for each button/teaser: internal page slug, existing route, or external URL?
7. **Images** — are they already in the Media library (id needed for `get_media_url()`), or will the user upload files to `public/` (path needed for `asset()`)?
8. **Multi-language site?** If yes, every user-facing string is written in English inside `__()` so it can be translated.
9. **Delivery** — admin editor only (no source access), child-theme ZIP, or filesystem access? Default to admin editor for pages/CPTs and child-theme ZIP for post/shop overrides.
10. **Scope limits** — any JS behaviour required (tabs, slider, accordion), and may it use Alpine.js (already loaded on the front end) or must it be framework-free?

Do not generate a template before the surface and the static/dynamic answer are known — the same HTML becomes a different file for each combination.

## Phase 2 — Convert HTML to Twig

Apply every rule; list what was changed in the final report.

| In the pasted HTML | In the template |
|---|---|
| `<!DOCTYPE html>`, `<html>`, `<head>`, `<body>` | Remove for page templates (they are included). For post/CPT/shop keep only `{% extends "layout.twig" %}` + `{% block content %}` |
| Visible copy | `{{ __('Get started') }}` — English source string, placeholders as `:name` / `%d` |
| `href="https://…"` | unchanged |
| `href="/contact"`, `href="contact"` | `{{ url('/contact') }}` (locale/base-path aware; a route name works too: `{{ url('shop.index') }}`) |
| `href="#"` used as a button | `<button type="button" …>` unless a real destination exists |
| `<img src="/uploads/x.jpg">` | Media library: `{{ get_media_url(123) }}`; file under `public/`: `{{ asset('images/x.jpg') }}` (cache-busted) |
| Nav/footer/hero repeated on several standalone pages | Move it to `themes/<theme>/templates/partials/_site_nav.twig` / `_site_footer.twig`, then `{% include 'partials/_site_nav.twig' %}` |
| `<script src="https://cdn.example.com/…">` | Keep the tag but add `nonce="{{ csp_nonce }}"` — a matching nonce is what lets an external script through Vale's CSP |
| `fetch('https://api.example.com/…')` inside inline JS | Allowed: CSP `connect-src` includes `https:`; the surrounding `<script>` still needs the nonce |
| `<link href="https://fonts.googleapis.com/…">` | Keep it (CSP allows `https:` styles and fonts) or self-host when the site must not call third parties |
| `&copy; 2024` | `&copy; {{ "now"|date("Y") }}` |
| Inline colour/background | Prefer the theme's `var(--theme-*)` tokens or Tailwind utilities; any hard-coded colour needs its `dark:` variant |
| Repeated identical cards | Keep literal when the content is static; use `{% for %}` only when a dynamic list was requested |
| `<script>…</script>` | `<script nonce="{{ csp_nonce }}">…</script>` — a nonce is mandatory, CSP drops scripts without it |
| Text passed into JS | `{{ __('Label')|e('js') }}` |
| `<form>` | Add `{{ csrf_field() }}` and post to a real route |
| Member-only area | Wrap in `{% if has_access %}…{% else %}` using the existing membership block from `page.twig` |
| HTML inside the CMS body | `{{ page.body|shortcodes(page)|raw }}` (pages) or `{{ post.body|shortcodes(post)|raw }}` (posts/CPTs) |

Never add `|raw` to text that comes from a form field; only trusted rendered bodies use it. Do not duplicate the SEO head, breadcrumb, preview banner or fallback-notice markup — the core views already emit those.

## Phase 3 — Generate

### 3.1 Page template — `templates/page-templates/<name>.twig`

Variables in scope: `page` (`title`, `excerpt`, `body`, `hideTitle`, `pageTemplate`, `publishedAt`, `featuredImageId`, `getMetaValue('key', '')`), `seo`, `has_access`, `access_tags`, `is_preview`, `admin_edit_url`, plus the site globals (`site_name`, `site_url`, `menu_<location>`).

Dynamic shell with an editable body:

```twig
{# DESCRIPTION: Two-column offer page; body stays editable in the page editor. #}
<div class="mx-auto max-w-6xl px-4 py-12 sm:px-6 lg:px-8">
    <header class="mb-10">
        <h1 class="text-4xl font-bold tracking-tight text-gray-900 dark:text-white">{{ page.title }}</h1>
        {% if page.excerpt %}
        <p class="mt-3 text-lg text-gray-600 dark:text-gray-300">{{ page.excerpt }}</p>
        {% endif %}
    </header>

    <div class="grid gap-10 lg:grid-cols-3">
        <div class="prose max-w-none lg:col-span-2 dark:prose-invert">
            {{ page.body|shortcodes(page)|raw }}
        </div>
        <aside class="rounded-2xl border border-gray-200 bg-white p-6 dark:border-gray-700 dark:bg-gray-900">
            <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('Need help?') }}</p>
            <a href="{{ url('/contact') }}" class="mt-4 inline-block rounded-lg btn-primary px-4 py-2 text-sm font-medium">
                {{ __('Contact us') }}
            </a>
        </aside>
    </div>
</div>
```

Static design converted from HTML (keep the provided markup below the description comment, apply the Phase 2 table, and use `{{ page.title }}` where the H1 should stay editable). If the user wants **nothing** editable, put the markup in the page body with the `None` template instead of hard-coding it here — a template with no CMS fields is only right when the design must never change from the editor. A design with its own nav/footer follows 3.1b instead.

Optional custom fields on a page:

```twig
{% set hero = page.getMetaValue('hero_image', '') %}
{% if hero %}<img src="{{ hero matches '/^\\d+$/' ? get_media_url(hero) : hero }}" alt="">{% endif %}
```

### 3.1b Standalone static page (own nav/footer, no site chrome)

When the design is a complete marketing page that must not show the Vale header/footer, there are two shapes:

**One-off (no template file):** paste the HTML into the page body and set **Publish → Template = None**. `page.twig` then extends `layout_bare.twig` and prints the body raw (`{{ page.body|shortcodes(page)|raw }}`). No Twig edit, but the markup lives in the page record and every `None` page shares the same shell.

**Reusable static template (when several pages share the design):**

1. Create `templates/page-templates/<slug>.twig` with the description line, inline `<style>` (or a CDN link), its own nav/footer, and no `{% extends %}` / `<html>` — it is included inside the bare layout's `<body>`.
2. Extract anything repeated to `templates/partials/_site_nav.twig` and `_site_footer.twig`, then include them in every standalone template.
3. Register the slug in the theme's `page.twig` so that template renders on the bare layout:

```twig
{% extends (page.pageTemplate == 'none' or page.pageTemplate in ['home', 'about-us', 'pricing']) ? 'layout_bare.twig' : 'layout.twig' %}
```

`themes/<theme>/templates/page.twig` is a theme override of the core view — put it in a child theme when the active theme is bundled, otherwise the next Vale update replaces it (the admin editor shows the same warning). Copy the whole core `resources/views/page.twig` and change only its first line. The admin editor cannot create `page.twig`; `default` and `dark` do not ship one, so there this shape needs a child-theme ZIP, or use the one-off `None` body.

Skeleton matching this convention:

```twig
{# DESCRIPTION: About Us - standalone marketing page with its own nav and footer (bare layout, no Vale header/footer). #}
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;800&display=swap" rel="stylesheet">
<style>
    :root { --brand: #2b0b3a; --accent: #8b5cf6; --ink: #f8fafc; }
    body { margin: 0; font-family: 'Inter', sans-serif; background: var(--brand); color: var(--ink); }
    .hero { padding: 6rem 5%; text-align: center; }
</style>

{% include 'partials/_site_nav.twig' %}

<main>
    <section class="hero">
        <h1>Built for makers</h1>
        <p>Hardware, firmware and software under one roof.</p>
        <a href="{{ url('/contact') }}" class="btn-primary">{{ __('Talk to us') }}</a>
    </section>
</main>

{% include 'partials/_site_footer.twig' %}

<script nonce="{{ csp_nonce }}">
    document.documentElement.classList.add('js');
</script>
```

The bare layout loads neither Tailwind, Alpine nor the theme CSS: bring your own styles for every class you use (including `.btn-primary`) and use plain JS.

Rules for this shape: no `<!DOCTYPE>`/`<html>`/`<head>` (the bare layout owns them), `<style>` stays inline, every `<script>` carries the nonce, shared chrome lives in partials, and links go through `{{ url() }}` unless they point at another host. Content linked from the static page (`/terms-and-conditions`, `/privacy-policy`, …) should use the page's real slug so a future slug change is a single edit.

### 3.2 Post override — `templates/post.twig`

Full view. Keep these blocks when overriding: `title`, `meta_description`, `meta_robots`, `canonical_url`, `og_title`, `og_description`, `og_type` (`article`), `content`.

```twig
{% extends "layout.twig" %}

{% block title %}{{ post.metaTitle|default(post.title) }}{{ seo_title_separator }}{{ site_name }}{% endblock %}
{% block meta_description %}{{ post|meta_teaser(160) }}{% endblock %}

{% block content %}
<article class="mx-auto max-w-3xl px-4 py-12">
    <h1 class="text-4xl font-bold tracking-tight text-gray-900 dark:text-white">{{ post.title }}</h1>
    {% if post.publishedAt %}
    <p class="mt-2 text-sm text-gray-500">
        {% include 'partials/_vtime.twig' with {value: post.publishedAt, style: 'long'} %}
    </p>
    {% endif %}
    <div class="prose mt-8 max-w-none dark:prose-invert">
        {{ post.body|shortcodes(post)|raw }}
    </div>
</article>
{% endblock %}
```

Other available data: `post.excerpt`, `post.metaTitle`, `post.metaDescription`, `post.getMetaValue('key', '')`, `authors[post.authorId]`, `seo`, `has_access`, `related_posts`, `comments`. Body/SEO/meta blocks are supplied by the core template and by `partials/`; copy the needed parts from the shipped `resources/views/post.twig` rather than inventing globals.

### 3.3 Custom content type — `templates/<type-slug>.twig`

The admin "New Template for <type>" box creates this file. Prefer `{% extends "post.twig" %}` and override only the blocks you change; if the type's layout differs completely, copy `post.twig` and adapt it. Available: `post`, `type` (`name`, `slug`, `routePrefix`, `supports`), and each schema field through `{{ post.getMetaValue('field_name', '') }}` (the admin editor also accepts the bare `{{ field_name }}` shortcut and expands it on save). To print every field at once:

```twig
{% include 'partials/custom_fields.twig' with { type: type, post: post } %}
```

### 3.4 Shop product — `templates/shop/product.twig`

The product view owns gallery, variations, add-to-cart form and price JS. **Do not rebuild that logic from a design.** Start from the shipped `resources/views/shop/product.twig`, restyle the wrappers (hero, gallery column, buy box placement) and keep the form, variation attributes and `x-data` handlers intact. Main data: `product` (`name`, `slug`, `shortDescription`, `description`, `price`, `compareAtPrice`, `minAge`, `featuredImageId`), `featured_image`, `gallery_images`, plus the cart/price globals the core view uses. A shop archive design is `templates/shop/index.twig` instead.

## Phase 4 — Deliver without a source checkout

### Option A — Admin theme editor (pages and CPTs)

1. **System → Themes**, then **Edit Templates** on the active theme (`/admin/themes/<slug>/edit`).
2. Pages: in the **Page Templates** box, type the name (lowercase-hyphen, e.g. `about-us`) → **Add**. CPTs: **New Template for** → pick the type → **Add** (keep *Extend post.twig* checked unless the design replaces the whole view).
3. Paste the generated Twig into the editor → **Save**. A syntax error comes back as a red `Twig Syntax Error` toast and nothing is written; a successful save reloads the template list and clears the compiled/page cache for it.
4. Pages: edit the page → right rail **Publish → Template** → pick the new template (the dropdown description is the `DESCRIPTION` comment, so the display name must lead it) → Save. CPTs need no assignment: `<type-slug>.twig` is picked up automatically.
5. Standalone design: also add the slug to the `page.twig` bare-layout list (3.1b). Without that step the template still renders — but inside the normal site header/footer.
6. If the theme is bundled, repeat the update warning to the user: new files normally survive, edited shipped files (`post.twig`, `shop/product.twig`) do not.

### Option B — Child-theme ZIP (post and shop overrides, bulk delivery)

```
<child-slug>/
├── theme.json                     # {"name": "...", "version": "1.0.0", "parent": "<active-theme-slug>"}
└── templates/
    ├── post.twig                  # only the files you actually change
    ├── <type-slug>.twig
    └── shop/product.twig
```

`theme.json` must sit at the ZIP root or in a single top-level folder, and a `templates/` directory must exist — `ThemeController::store()` rejects the upload otherwise. **System → Themes → Upload Theme** → choose the ZIP → after extraction, **Activate** it. A child theme inherits every file it does not define from `parent`, so shipping one file is valid. Uploading never activates automatically, and an existing folder is not touched unless *Overwrite* is ticked — which deletes the whole old folder first, including templates created in the admin editor.

### Option C — Filesystem / repository access

Write the same files directly under `themes/<theme>/templates/`. The file layout is identical to Option B; run `php vale cache:clear` afterwards because direct writes bypass the editor's targeted cache invalidation.

## Phase 5 — Verify

1. **Syntax**: Option A already parses on save. Local/CI check with stub callbacks (custom functions and filters are unknown to a bare Twig environment):

```php
require 'vendor/autoload.php';

use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Source;

$twig = new Environment(new ArrayLoader(['_' => '']));
$twig->registerUndefinedFunctionCallback(fn (string $n) => new \Twig\TwigFunction($n, fn () => ''));
$twig->registerUndefinedFilterCallback(fn (string $n) => new \Twig\TwigFilter($n, fn () => ''));

$file = 'themes/<theme>/templates/page-templates/<name>.twig';
$twig->parse($twig->tokenize(new Source(file_get_contents($file), $file))); // throws on syntax error
```

2. **Discovery (pages)**: the new template appears in Pages → Publish → Template with the `DESCRIPTION` text, and the page renders it without a Twig error.
3. **Assignment (CPTs)**: the detail URL renders `<type-slug>.twig` (temporarily add a marker comment, then remove it).
4. **Content**: body/fields render, links resolve through `url()`, images load, forms submit with CSRF, member-only block behaves for a guest and a logged-in subscriber.
5. **Visual**: check mobile width and dark mode (`prefers-color-scheme` or the theme's `html.dark` class); verify every raw colour has its dark counterpart.
6. **Standalone layout**: the page renders without the Vale header/footer, shared partials appear on every page that includes them, and the browser console shows no CSP violation for fonts, CDN scripts or API calls.
7. **Cache**: hard-reload a cached guest URL; if a stale layout appears in production, `php vale cache:clear pages`.

## Phase 6 — Hand off to the user

End every run with the click path in the user's own language, filled in with the real name and file. Do not point at the admin panel in general terms; the user may never have opened the theme editor.

Template for the message:

> 1. **Admin → System → Themes**, then press **Edit Templates** on the active theme.
> 2. Under **Page Templates**, enter the name **`<name>`** and press **Add**. (For a custom content type use **New Template for `<Type>`** instead.)
> 3. The editor opens the new file — paste the whole content of `<file>` and press **Save**. A red Twig error means the paste was incomplete; nothing was saved, so paste again.
> 4. Open **Pages**, edit the page, expand **Publish** in the right rail, choose **`<Display name>`** under **Template**, then **Save**.
> 5. Open the page on the site and check it (mobile width too).

Add these only when they apply:

- **Standalone design:** before step 4, add `'<slug>'` to the slug list on the first line of the theme's `page.twig` — otherwise the page keeps the site header/footer (3.1b).
- **Child-theme ZIP delivery:** replace steps 1–3 with **System → Themes → Upload Theme** → choose the ZIP → **Activate** the new theme.
- **Custom content type:** no assignment step — saving the file is enough; skip step 4.
- **Bundled theme:** add the update warning once (edits to shipped files can be replaced by an update; new files normally survive).

## Checklist

- [ ] Phase 1 answered: display name + slug, surface, static/dynamic, site chrome, editable regions, links, images, delivery
- [ ] First line is `{# DESCRIPTION: <Display name> - <purpose>. #}` and the file slug is the kebab-case name
- [ ] Page template: under `templates/page-templates/`, first line `{# DESCRIPTION: … #}`, no `{% extends %}` / no `<html>`
- [ ] Post/CPT/shop: `{% extends "layout.twig" %}` + `{% block content %}`, SEO/OG blocks preserved where overridden
- [ ] CPT file named `<type-slug>.twig`; fields via `getMetaValue()` (or the bare shortcut)
- [ ] Shop product keeps the shipped add-to-cart form, variation and gallery JS intact
- [ ] HTML conversion: `__()` for copy, `url()` for links, `get_media_url()`/`asset()` for images, `nonce="{{ csp_nonce }}"` on scripts, `csrf_field()` in forms
- [ ] `|raw` only on trusted CMS bodies; translated JS strings use `|e('js')`
- [ ] Dark-mode variant for any hard-coded colour; responsive layout checked
- [ ] Static standalone page: slug added to the `page.twig` bare list (or the `None` template used), chrome in partials, CDN scripts nonced
- [ ] Delivered through the admin editor or a valid child-theme ZIP (`theme.json` + `templates/`), with the update warning repeated for bundled themes
- [ ] Verification steps 1–7 done, and the user knows where to assign the template
