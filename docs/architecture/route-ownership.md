# Route and metadata ownership

Who owns an imported route, its title, description, social image and language, and how a provider such as The Events Calendar can take over a source page's route. Source URL continuity (old paths redirecting to native permalinks) is covered in [Redirection](../guides/redirection.md).

## Route metadata

At materialization, `post_title` stays the plan's route title: the name page lists,
menus and the editor show. The source document title (which usually carries a
brand suffix) is recorded in provenance and written to a registered SEO title
field, so core never renders a doubled site name. A plain meta description becomes `post_excerpt`,
with `og:description`, then `twitter:description` as fallbacks. An explicit plan
excerpt remains the fallback when no document description exists. Text is decoded
and stripped of markup before storage.

An authored social image becomes `_thumbnail_id` referencing a Media Library
attachment. Explicit provider/plan featured-image handoffs take precedence. Both
already-routed v3 attachments and older theme-asset plans use the existing media
materializer and compensation journal. A declared image that cannot be resolved
to imported media fails materialization rather than retaining a source-host URL.

Registered Jetpack/WordPress.com SEO fields `jetpack_seo_html_title` and
`advanced_seo_description` receive the authored values, not generated content
summaries. Registration is checked for both global and post-type-specific fields;
absent fields are not invented. Jetpack uses the native featured image. Unknown
SEO plugin storage is not guessed; additional owner adapters are follow-up work.
SEO writes are verified and journaled for rollback.

Every imported route serves its captured source `<title>` verbatim. The generated
route runtime (`Static_Site_Importer_Post_Source_Route_Runtime`, shipped in the
generated theme or companion plugin) filters `pre_get_document_title`: a route
backed by an imported post reads `document_title` from that post's provenance,
and archive and search views look up the home-relative request path (for
example, `/2026/12`, with no trailing slash or query string) in the
`static_site_importer_route_document_titles` option. Declared archive paths and
term aliases take precedence over paths derived from captured documents, so a
capture can supply a title even when core serves the route without an importer
rewrite. A route without a captured title keeps core's composed title. The
generated theme installs no source-head replay. SSI's fallback head projection
reads current native post title, excerpt, permalink and thumbnail, never source
provenance, and steps aside for existing SEO emitters. It is plugin code, not a
second copy embedded in every theme. Deactivating SSI leaves all
native fields intact; core alone does not emit social metadata.

Site identity keeps its existing option owners (`blogname`, `blogdescription`,
`site_icon`). The staged public CLI now retains explicit identity evidence before
source script policy removes JSON-LD. Identity application also reuses v3 Media
Library resolutions rather than looking for bytes in retired theme assets.

### Language ownership

The source document language becomes the site language owner. The entrypoint's
`<html lang>` (falling back to a `content-language` meta) resolves to a WordPress
locale — known bare tags map to their locale (`nl` → `nl_NL`), explicit regions
win (`pt-BR` → `pt_BR`), and an unresolvable tag is recorded, never applied. The
resolved locale installs through the core language-pack path
(`wp_download_language_pack`); a pack that cannot be installed keeps the site
default and records an owner-handoff decision with a reason — it never fails the
import. A language the site owner already set (`WPLANG`) is recorded as
preserved, never overwritten. The write is journaled for rollback.

Route-level languages that differ from the effective site language are recorded
on the route's own owner (post meta `_static_site_importer_route_language`) so a
later multilingual owner can claim them without re-parsing sources. Matching
routes stay unwritten.

For pages in the site's language, the composed theme runtime does not replay the
source `lang` attribute into `<html>`: the appended ownership section strips it
from the replayed document roots, so core's `language_attributes()` — fed by the
site language owner — emits it in core form (e.g. `nl-NL`) and follows a later
change of the option. WordPress has one site language, so a page whose primary
language differs from the language the site was imported with keeps its own
`lang`, on the front end and in the editor canvas. Regional variants (`en`,
`en-US`) do not differ. The imported language is written into the section and
never read from the option at runtime.

### Verification-only script retirement

The font-readiness probe is verification machinery, not site payload. Generated
themes enqueue it only when the request carries the verification signal
(`?static_site_importer_verify=font-readiness`); logged-out public routes never
render it. The fixture-matrix visual-parity candidate capture sends that signal
so parity evidence still waits on the readiness record, and the theme-switch
acceptance proves both worlds on real HTTP: public HTML without the probe, a
signal-requested capture with it.

### Theme-switch proof

Run `tools/run-route-ownership-acceptance.sh` with
`SSI_ROUTE_METADATA_EVIDENCE` pointing outside the checkout. It creates a disposable
Docker WordPress 7.1 site, imports a neutral three-route multilingual HTML/PNG
fixture (Dutch entrypoint, English and French routes) through the public CLI,
repeats the import after the site owner picks a different language, injects a
late rollback, and switches to the core Twenty Twenty-Five block theme. It
compares native content, routes, navigation posts, media hashes/URLs, featured
images, excerpts, registered SEO fields and site options. The first import
installs the source language through the core language-pack path; the owner's
language then survives reimport, rollback and the switch. Route languages that
differ from the site language persist on their post owners. Fresh anonymous HTTP
requests verify rendered content, singleton metadata, site icons, public media
and native alias redirects before and after switching, that each page has exactly
one `lang` (the core form, or the page's own second language while the imported
theme is active), and that the font-readiness probe
renders only on a verification-signal request, never on the public front end.
The platform-field fixture registers the actual Jetpack storage contract; it does
not simulate Jetpack's head emitter or claim full platform integration coverage.

**Recorded presentation-only decisions:** source CSS, layout, templates and
header/menu placement belong to the imported theme and intentionally change on
switch. `wp_navigation` posts and their core block rendering remain available;
new themes choose their own menu placement.

### Remaining slices

- Additional platform SEO adapters and full platform singleton-head coverage.
- Locale-aware output beyond the site language owner (route-level language
  rendering, hreflang/emitters for recorded route languages).
- Broader permalink/redirect and export/retirement coverage across source types.
- Global Styles/colour-scheme contrast ownership.

## Provider-owned source-page routes

### Implemented boundary

`Static_Site_Importer_Prepared_Plan_Application::materialize()` passes exact
resolved Gutenberg source documents to providers before page persistence.
`Static_Site_Importer_Whole_Page_Handoff` verifies canonical producer candidates
and the actual saved provider content. Page persistence then adopts the native
destination, journals source-page publication and route metadata, and uses the
destination for page IDs, links, provenance and native media binding. Fragment
bindings remain a separate contract.

The source-route runtime looks up published provider CPTs as well as pages and
posts. Accepted ownership makes an existing importer-owned source page
non-public, allowing GET/HEAD requests to redirect to the native permalink.
Unrelated occupied routes reject ownership. Page/media journals and provider
compensation restore their respective mutations after a later failure.

A provider result may set `document_destination: template` when its post keeps
its own content (for example, a product description). The importer then writes
the final resolved page document to the post's own single template,
`templates/single-{post_type}-{slug}.html` in WordPress's template hierarchy,
journals it, and verifies its exact bytes; fragment bindings in that document
complete against the template. Without the field, the post content itself must
already persist the exact document.

The Events Calendar implements this boundary; see
[native event migration](../guides/events-calendar.md) for source admission,
provider behavior and disposable runtime verification.

### Smallest contract needed before accepting ownership

The producer must declare a **whole-page ownership candidate** on the canonical
page and corresponding runtime entity. The canonical
`blocks-engine/whole-page-candidate/v1` fields are `source_path`, `source_route`,
`page_reconciliation_identity`, `declaration_reconciliation_identity`, and
`entity_id`; `source_route` must equal the page's `route.path`.
This is separate from a fragment binding or a date/slug classifier result. The
candidate must survive canonical validation, resolution, and checkpoint replay;
an unrecognized candidate cannot authorize suppression, and a mismatched
candidate must reject the handoff. A provider's materialization result may then
opt in with an exact `source_path` + route + destination post ID claim tied to
that candidate.
The provider's absence, decline, or skipped row is **not** an ownership claim.

Before suppressing the source page, the consumer must prove all of the following
against the refreshed prepared plan and the live destination:

1. Exactly one candidate and one successful provider result match the same
   source path, route, declaration, and row. No two pages or provider rows may
   claim either route or destination ID. A stale route, changed plan identity,
   skipped/waived result, missing CPT, or protected/unowned existing page fails
   closed. The importer must not accept a caller-supplied `skip_materialization`
   or a bare post ID as authority.
2. The destination is a published post of the declared provider type, with the
   compiled, resolved Gutenberg block document (including its image references)
   persisted and verified. The adapter owns any provider-specific image/featured
   image writes and must include them in its rollback receipt. SSI should pass
   the resolved source document to the adapter rather than reparse source HTML.
3. The canonical route resolves to that post, or an installed redirect handles
   GET/HEAD for both 404 and a previously occupied imported page route. Static
   source-file aliases also resolve unambiguously to the same destination. A
   redirect must not override unrelated public content or loop to itself.
4. A previously published importer-owned source page is journaled and made
   non-public; a first import does not create it. Route-link resolution and
   receipt IDs must use the provider destination. Front-page operations and
   parent-page dependencies need explicit handling or must reject the claim.
   Re-import must reconcile the same destination and remove stale ownership
   metadata without accumulating aliases.
5. Failure after any mutation restores the source page, route metadata, and
   provider post/image through their respective journals. Compensation must
   replay once, with an explicit mutation receipt even if a later validation
   fails; a failed or ambiguous claim must not silently publish two copies.

This contract can extend the existing entity result and canonical page/entity
declaration; it does not require an event-specific path rule in SSI. The provider
adapter opts in by supplying the declared document and rollback proof.
Keep the original imported page when the provider is absent
or declines, and do not interpret a successfully seeded entity as a route claim.

### Neutral acceptance fixture for the implementation

Use two unrelated source pages, `website/notes/one.html` at `/notes/one` and
`website/notes/two.html` at `/notes/two`, each with distinct compiled block
markup and image. A fake provider claims only `one` and persists that exact
document on a registered CPT; `two` stays a published page. Assert one public
owner per route, the original file route and canonical route reach the CPT,
its block/image bytes survive, and no `one` page is published. Repeat the run
with the same reconciliation identities, then inject a late failure and verify
both the provider compensation and page/route rollback. Repeat with an absent
provider and verify both original pages publish.

Negative cases: a result with `/notes/old-one` for `one`, a destination ID
belonging to `two`, two claims for `/notes/one`, a stale unpublished CPT, and a
canonical route occupied by an unrelated post. Each must reject ownership
before SSI page/route mutation and compensate any already seeded provider row;
none may pick the first matching meta row.
