# REST API and abilities

SSI is an infrastructure plugin: its runtime surfaces are WordPress abilities, WP-CLI commands, REST endpoints and PHP consumer APIs. It registers no admin screen and ships no end-user block; the [Playground demo](playground-demo.md) is a separate plugin that consumes the REST contract.

## The `static-site-importer/import` ability

The canonical ability takes `source.type` (`html`, `files`, `zip`, `url` or `figma`) and `operation` (`plan` or `apply`). It is exposed through the Abilities REST API (`show_in_rest`) and is the same contract the [CLI](cli.md) `--request` file uses.

- Planning returns the canonical WordPress site plan, diagnostics, quality evidence and source provenance. It can fetch and store data, and Figma validation can write to the destination. Both `plan` and `apply` require `switch_themes` by default. Hosts can adjust access with `static_site_importer_can_plan_imports` and `static_site_importer_can_manage_imports`, respectively. WP-CLI imports are operator-authorized.
- Route conflicts report that a route is occupied. Occupant details are included only if the current user can `read_post` for that post.
- Figma sources accept a raw `figma_file`, scenegraph or artifact bundle and normalize through the Blocks Engine Figma transformer before canonical materialization.
- Reference-backed sources use opaque `source.ref` values resolved only by the server-side `static_site_importer_resolve_source_reference` filter; ability callers never provide filesystem paths.
- All source HTML is preserved: SSI has no provider or platform axis and offers no option to strip source markup.

Other abilities:

| Ability | Purpose |
|---|---|
| `static-site-importer/media` | Import deferred capture media in batches ([Deferred media](deferred-media.md)). |
| `static-site-importer/export-theme` | Export an imported or active block theme as a website artifact ([Export](export.md)). |
| `static-site-importer/materialize-wordpress-site-plan` | Materialize a canonical Blocks Engine plan ([Stack](../architecture/stack.md#canonical-site-plans)). |
| `static-site-importer/validate-artifact` | Validate an artifact in the current runtime ([Product handoff](../architecture/product-handoff-contract.md#current-runtime-validation)). |
| `static-site-importer/get-runtime-package-manifest` | Return the runtime package composition contract ([Stack](../architecture/stack.md#runtime-package-profiles)). |

## REST routes

The import routes live under `static-site-importer/v1` and require `switch_themes` (`import-figma` also admits an allowed local Figma runner).

| Route | Purpose |
|---|---|
| `POST /wp-json/static-site-importer/v1/imports` | Normalize `source` (`url`, `html`, `files`, `archive` or `artifact`) and execute the `static-site-importer/import` ability in the installed runtime. |
| `POST /wp-json/static-site-importer/v1/import-figma` | Figma runner import; `OPTIONS` answers the cross-origin preflight. |
| `POST /wp-json/static-site-importer/v1/import-figma-file` | Import an uploaded Figma file. |

Current-site REST imports always use the `inert` [client script policy](../architecture/client-script-policy.md). Product-specific interfaces and disposable preview orchestration belong in their owning product layers and consume the same ability contract.

## URL imports

- Every built-in URL import collects the bounded site through the resumable batch engine. It reads the origin's `/sitemap.xml`, follows same-origin HTML links, and collects directly referenced page assets and nested CSS assets.
- SSI owns collection, batch, deadline, asset, byte, pacing, and script-policy defaults. Hosts can adjust this policy with the `static_site_importer_url_batch_import_args` filter.
- `static-site-importer/import` accepts `{ source: { type: "url", url, import_id? }, operation }`. The first URL apply returns an opaque `import_id`; continuation supplies that ID in the same source envelope. SSI resolves the server-owned workspace and validates the URL, import options, and current user; no filesystem path is accepted or returned.
- URL collection uses the frozen static artifact policy: executable and data scripts are omitted with reason-coded provenance because the server-rendered output does not require them.
- All source HTML is preserved. On the block-theme path SSI does not classify a subtree as non-authored chrome; deciding what content is in scope belongs to the capture adapter and the Blocks Engine plan. Classic projection still extracts header/footer/background fragments from source HTML.
- External assets must be directly referenced by fetched HTML or CSS and pass the same public-IP and redirect validation as page URLs.
- Only `http` and `https` URLs are accepted.
- Localhost, loopback, link-local, private, and otherwise reserved IP targets are rejected before connecting.
- Address classification is owned by SSI and behaves identically on every supported PHP version. Addresses are compared as packed bytes against an explicit RFC 6890 block table, IPv4-in-IPv6 encodings such as `::ffff:127.0.0.1` are unmapped so the classified address is the address the transport connects to, and shared address space (`100.64.0.0/10`) is treated as non-public.
- Redirect targets are revalidated with the same policy and capped.
- Requests use a timeout and maximum response size, require an HTML-like content type, and do not forward cookies, authorization headers, or embedded URL credentials.
- Import reports include source URL, final URL, status code, content type, fetch timestamps, response size, and redirect history.

## ZIP and local source imports

- A root-level `index.html` wins when present.
- If there is no root-level `index.html`, the ZIP may contain exactly one nested `index.html`, such as `site-export/index.html`.
- If there are multiple nested `index.html` files and no root `index.html`, the import fails so the entry point is not guessed.
- A ZIP of a capture root (`capture-receipt.json` with schema `blocks-engine-capture/capture-receipt/v1` at the ZIP root) keeps the `reports` its receipt declares at their declared paths instead of moving them under `website/`, and declares them as `source.metadata.reports` unless the request already does. Any other ZIP is one website tree.
- Archive entries with absolute paths or `../` traversal segments are normalized before extraction. Entries that are not static content follow the [content-only decision](../architecture/content-only-security.md).
- The entry-count and total-uncompressed-size limits reject the archive. An entry over a per-entry limit (uncompressed size or compression ratio) is skipped unread with a `static_site_importer_archive_entry_skipped` finding, unless it is the entrypoint or the redirects manifest, which fail closed.
- `.md` and `.markdown` files under the selected source tree are imported as pages. `.mdx` files are not executed or parsed as Markdown; they are skipped and listed in `import-report.json` diagnostics.
- Local source imports discover sibling `*.html` files beside the selected entry file and recursive Markdown content documents under the source tree. Local source intake does not independently crawl missing assets.
- MDX, Astro, Eleventy, Hugo and other runtime/build orchestration are out of scope. Build those projects to static HTML first, or provide plain `.md` / `.markdown` content alongside the HTML shell.

Every intake path then passes through the [content-only security boundary](../architecture/content-only-security.md).
