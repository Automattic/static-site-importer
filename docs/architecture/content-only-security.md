# Content-only security boundary

Every import input is treated as untrusted static content. This page is the single description of what SSI admits, drops or rejects, and how it detects server code.

## Admission

All HTML, folders, ZIPs, URLs, and website artifact objects are untrusted static content. SSI accepts only explicit static asset extensions and excludes files that match its server-code checks. A server-page extension segment anywhere after the first dot in the basename is disallowed, even if the final extension is static. Other dotted basenames are allowed. One decision, `Static_Site_Importer_Content_Policy::admit_artifact()`, runs once per import where the artifact is frozen for compilation, whatever the intake (REST files or ZIP, staged ZIP, CLI request bundle, URL collection, provided artifact):

- a non-static asset is skipped with a `static_site_importer_non_static_file_skipped` finding;
- a non-entry page that is not static content (a server page, or HTML carrying server code) is dropped with a `static_site_importer_non_static_page_dropped` finding, and the remaining pages import;
- the entrypoint (the declared one, or a root `index`/`default`/`home` document; beside an HTML one, a root feed such as `index.xml` or a server page such as `index.php` is left out like any other file) and the root `_redirects` manifest fail closed with `static_site_importer_executable_source_rejected`. Compiler-produced companion payloads are independently revalidated before any generated plugin file is written or activated. Companion block renders accept static HTML only; SSI emits its own fixed PHP wrapper to output that markup, so source PHP cannot be preserved or executed. Existing payloads that relied on PHP render templates or PHP companion assets must migrate their behavior to blocks, data bindings, or client-side JavaScript.

A URL import admits each collected batch through the same decision, with the site entry URL's page as the entrypoint. Its fetch guards stay its own: a private or reserved address, a disallowed scheme, embedded credentials, a TLS failure, a deadline, or a failure to fetch the site entry fails the import. A non-entry route that cannot be fetched (an HTTP error status, an oversize or empty response, a timeout, a client-rendered shell) is left out with a `static_site_importer_url_route_omitted` finding, and an asset that cannot be fetched keeps its source URL.

When a generated artifact contains full-document HTML, Static Site Importer routes document metadata, head content, styles, scripts, and page body fragments to the right WordPress destinations before calling the conversion stack. A `core/html` block in imported page content is therefore a materialization/conversion quality issue to fix in this stack, not a product-layer workaround to hide upstream.

## Detecting server code

`Static_Site_Importer_Content_Policy::path_contains_server_code()` decides whether a file carries server-side source markers. The rules are deliberately narrow so documentation and tutorials that *show* code still import, while anything that could run is caught:

- Only HTML (`.html`, `.htm`) honours inert markup. SVG, JS, CSS and other textual formats are scanned raw: any marker counts.
- Binary assets reject a delimited `<?php` opener anywhere and a short opener at the start (after optional whitespace). A bounded, printable short tag elsewhere is also rejected unless the image header matches its PNG, JPEG, GIF, WebP or AVIF extension, since those bytes can occur in compressed image data. The server-page extension check still applies.
- HTML is tokenized with the WordPress core HTML API (`WP_HTML_Tag_Processor`), never with regular expressions. Completed tag syntax, including quoted and unquoted attribute values, is inert, so a `data-code="<?php …"` example is accepted.
- Actual HTML comments (including abruptly closed ones) are inert. Bogus comments, processing instructions (core 7.1 exposes `<?php` as `#processing-instruction`; its target is scanned as part of the original opener), document text and raw-text bodies such as `SCRIPT` and `STYLE` are scanned.
- Encoded examples are never promoted to raw markers by decoding: `&lt;?php` stays text.
- A marker in incomplete markup cannot establish an inert context and fails closed.
- When the core HTML API is unavailable, any marker fails closed.

## Payload references

Canonical normalization, direct freeze and compilation policy receive the owning payload reader, so the policy scans the same verified bytes that are frozen:

- A scanned payload reference must carry a valid digest and a mandatory integer byte count. Text uses the compiler's per-file limit, binary assets use the media per-file limit, and `_redirects` and declared reports have their own limits. Mismatched size or digest is an error.
- When a reference and inline content disagree, the reference is authoritative; an inline decoy is not scanned in its place.
- Malformed declarations stay visible to the policy instead of disappearing during normalization.
- An unavailable reference for the optional theme preview is omitted before compilation and reported as unavailable. Its bytes are never admitted without verification.

`php tests/smoke-content-only-policy.php` holds these rules with neutral fixtures, exercised through real inline, filesystem, ZIP extraction and ZIP-reference readers. Run it against the WordPress core fixture described in [CONTRIBUTING.md](../../CONTRIBUTING.md#wordpress-core-fixture).

Script handling after admission is a separate decision: see [Client script policy](client-script-policy.md).
