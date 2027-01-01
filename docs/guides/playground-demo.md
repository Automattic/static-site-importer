# Browser Playground demo

Open the separate demo interface in a disposable WordPress Playground site:

[![Try Static Site Importer in WordPress Playground](https://img.shields.io/badge/Try_Static_Site_Importer_in-WordPress_Playground-3858e9?style=for-the-badge&logo=wordpress&logoColor=white)](https://playground.wordpress.net/?php=8.5&blueprint-url=https%3A%2F%2Fautomattic.github.io%2Fstatic-site-importer%2Fplayground%2Flatest%2Fblueprint.json&storage=temp)

The release blueprint installs the infrastructure-only Static Site Importer package and a separate demo plugin built from `demos/playground-importer/`. The demo plugin owns the `static-site-importer/importer` block and consumes SSI's public REST contract to import into the disposable Playground site. The SSI plugin and its runtime package contain no demo UI or demo registration.

Testers choose between the normal conversion and [keeping the original HTML](original-html.md), when the packaged Blocks Engine has that mode. They can enter one public URL, upload static site files, choose a folder, upload a ZIP, or paste HTML. Keeping the HTML works with files, a ZIP or pasted HTML. Figma upload is enabled only when the Playground runtime provides the optional zstd extension; all other source types remain available without it. Tagged blueprints and demo packages are published through the [Playground publication contract](../playground/publication-contract.md), while the root README uses the browser-verified `playground/latest/blueprint.json` alias.

URL imports collect a complete canonical plan before applying it once to the existing Playground site. The demo's PHP.wasm-only network adapter resolves public A/AAAA records through Google's DNS-over-HTTPS endpoint and uses WordPress HTTP over Playground's browser/proxy transport. SSI retains public-address classification, redirect validation, response limits, and the inert script policy. Native WordPress installations continue to use SSI's IP-pinned transport. After successful materialization, the demo links to the imported site and to its home page in the editor, and says what does not work in Playground. **Import another design** in the toolbar leads back to the `/import/` page, and the **Move to WordPress.com** toolbar remains available. Failed imports stay on the importer with their error.

The blueprint lives at [`docs/playground/blueprint.json`](../playground/blueprint.json). `npm run test:playground-launch` (`tools/verify-playground-launch.mjs`) checks that the first Playground link in the root README launches; keep that badge link first.

## A test link for unreleased code

`tools/build-playground-test-link.mjs` builds the plugin ZIP with a chosen Blocks Engine commit in it, the demo ZIP with four sample designs, and a blueprint that installs both. It needs Composer, Node, Git and `zip`, and publishes nothing. Run it again after each change.

```bash
# Build it and open it in a local Playground at http://127.0.0.1:9100/import/
npm run build:playground-test-link -- --blocks-engine-path ../blocks-engine --serve

# Build it for the address the files will be hosted at, and print the link
npm run build:playground-test-link -- --blocks-engine-path ../blocks-engine --base-url https://example.com/playground/test

# Use what was built as a tester would: import, look at every page, edit and save
npm run test:playground-test-link             # local Playground
npm run test:playground-test-link -- --hosted # playground.wordpress.net, with the files kept in the test browser
```

- The result is in `build/playground-test-link/`. `build.json` names both commits and the checksum of each ZIP. Each build has its own plugin checksum, so publish the ZIPs and the blueprint together.
- The blueprint comes from `docs/playground/blueprint.json`, without the **Move to WordPress.com** plugin. The form opens with the original HTML choice selected.
- The samples are listed in `demos/playground-importer/samples.json` and come from `fixtures/generated-sites` in Blocks Engine. A demo package without their ZIPs shows no samples.
- Jetpack is installed from WordPress.org when a design has a form. Messages are stored under **Jetpack → Forms**. Playground does not send email, and the demo says so.
- Next to its links the demo lists the report's open points (rows with `advice`).
- The local Playground can be opened from this computer only.

### From public branches, with nothing to host

Once both branches are on GitHub, this prints a link that loads the importer, Blocks Engine, the demo and the samples straight from them. It follows the branches: whoever opens it gets their newest commit.

```bash
npm run playground:branch-link -- --importer-branch <branch> --blocks-engine-branch <branch>
```

`--importer-repo` and `--blocks-engine-repo` name a fork. Without options the link uses `main` and `trunk`. Composer does not run in Playground, so Figma files and Markdown do not work there.
