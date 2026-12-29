import fs from 'node:fs';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { acceptanceCells, evidenceArchive, routeDocument, stageGateTools } from './lib.mjs';
import { wordpressVersion } from './studio.mjs';
import { completedRun } from './performance.mjs';
import { leaveOutMedia, stageReplayRun } from './performance-replay.mjs';
import { routePages } from './compile-routes.mjs';
import { routeOf } from './changed-routes.mjs';

// Homeboy's limit on one evidence file (evidenceArchive in lib.mjs).
const EVIDENCE_LIMIT_BYTES = 64 * 10 ** 6;

export function quote(text) { return `'${String(text).replace(/'/g, "'\\''")}'`; }

const candidateTree = [
  'index="$scratch/index"; cp "$(git rev-parse --git-path index)" "$index"; GIT_INDEX_FILE="$index" git add -A || exit 1',
  // A staged merge (MERGE_HEAD, e.g. trunk merged to resolve a conflict) ships as a merge.
  'parents=(-p HEAD); merge_head=$(git rev-parse --git-path MERGE_HEAD); if [ -f "$merge_head" ]; then while read -r merged; do parents+=(-p "$merged"); done < "$merge_head"; fi',
  'candidate=$(GIT_AUTHOR_NAME=gate GIT_AUTHOR_EMAIL=gate@localhost GIT_COMMITTER_NAME=gate GIT_COMMITTER_EMAIL=gate@localhost git commit-tree "$(GIT_INDEX_FILE="$index" git write-tree)" "${parents[@]}" -m candidate) || exit 1',
];

const PAGE_BENCHMARK = 'php-transformer/tools/benchmarks/compile-page-steps.php';

/**
 * Write the engine measured by a pass, with the benchmark that times a
 * page_compile finding. Release archives leave the engine's tools out, so their
 * directory is named on its own (gates/merge-onto.sh).
 */
export function exportEngine(clone, commit, out, paths) {
  execFileSync('bash', [new URL('./gates/merge-onto.sh', import.meta.url).pathname, clone, commit, commit, out, ...paths, path.dirname(PAGE_BENCHMARK)]);
}

// Cook promotes only when, where the predicates run this repository's code,
// the defect is gone from every acceptance cell; CI runs the repository's own
// checks on the pull request. The gate runs from the root of Cook's worktree, on whichever
// runner Cook places it. Everything it reads beyond that worktree is a declared
// Cook gate input (Homeboy `--gate-input`): a content-addressed snapshot that
// Homeboy ships to the runner and names by environment variable, so the gate
// carries no machine-local path.
//   IMPORT_LOOP_GATE     this gate script
//   IMPORT_LOOP_TOOLS    lab/, tools/ and lib/ plus the Playwright packages its scripts import
//   IMPORT_LOOP_CAPTURE  the captured source site
//   IMPORT_LOOP_REPRO    the reduced page and predicate target, when available
//   IMPORT_LOOP_SSI_ZIP  the Static Site Importer release zip
//   IMPORT_LOOP_STUDIO_CLI  the Studio CLI install the pass pinned (tools.sh); the
//                        gate's sites are Studio sites (studio.sh)
//   IMPORT_LOOP_BASE     the pass's evaluation at trunk: acceptance's base side
//   IMPORT_LOOP_TRANSFORMER  the pass's trunk transformer
//   IMPORT_LOOP_BASE_PLUGINS the plugin versions the pass's import materialized,
//                        which every re-import pins (gates/reimport.sh)
export function cookGateEffects({ here, args, bases, reimport, result, studioInstall, trunkTransformer, evidenceLimit = EVIDENCE_LIMIT_BYTES }) {
  const gateTools = path.join(args.work, 'gate-tools');
  function stageTools() {
    stageGateTools(path.join(here, '..', '..'), gateTools);
  }

  // Cook lists every file of a directory's evidence in the provider prompt, and a
  // capture's hundreds of entries overflow the provider's argument. A directory
  // reaches the agent as one archive instead, built once per pass.
  const archives = new Map();
  function evidenceFile(source, id) {
    if (!fs.statSync(source).isDirectory()) return source;
    if (!archives.has(id)) archives.set(id, evidenceArchive(source, path.join(args.work, 'evidence', `${id}.tgz`)));
    return archives.get(id);
  }

  // What a Cook needs to see a pixel finding: the pass's own compare artifacts for
  // each of the finding's cells (the reference screenshot, the import's, and their
  // diff) with the route's exported source page. The whole capture is usually
  // over the evidence limit, which left Cooks with region coordinates alone.
  function pixelEvidence(item) {
    const report = path.join(path.dirname(path.resolve(args.findings)), 'parity-capture', 'compare', 'materialization', 'report.json');
    if (!item.cells.length || !fs.existsSync(report)) return null;
    const dir = path.join(args.work, 'pixel-evidence', item.signature);
    fs.rmSync(dir, { recursive: true, force: true });
    for (const score of JSON.parse(fs.readFileSync(report, 'utf8')).scores || []) {
      const route = new URL(score.route, result.url).pathname;
      const matching = item.cells.find((cell) => (cell.source_route ?? cell.route) === route && (cell.width == null || cell.width === score.viewport));
      if (!matching) continue;
      const diff = (score.notes || []).map((note) => String(note).match(/pixel evidence → (\S+)/)?.[1]).find((file) => file && fs.existsSync(file));
      if (!diff) continue;
      const cell = path.join(dir, `${route.replace(/^\/|\/$/g, '').replace(/\//g, '-') || 'home'}@${score.viewport}`, `${score.profile}-${score.state}`);
      fs.mkdirSync(cell, { recursive: true });
      for (const file of ['source.png', 'liberated.png', 'diff.png']) if (fs.existsSync(path.join(path.dirname(diff), file))) fs.copyFileSync(path.join(path.dirname(diff), file), path.join(cell, file));
      const page = routeDocument(path.join(reimport.capture, 'website'), matching);
      if (page) fs.copyFileSync(page, path.join(path.dirname(cell), 'source.html'));
    }
    return fs.existsSync(dir) ? dir : null;
  }

  // The pass's own import, for gates/compile-routes.sh: one archive for every
  // Blocks Engine Cook, or null when the import kept no replay or it is too large
  // even without its media, the largest of which a page compile does not normally read.
  let retained;
  function retainedReplay() {
    if (retained !== undefined) return retained;
    retained = null;
    const checkpoint = result.site && completedRun(result.site);
    if (!checkpoint) return retained;
    const dir = path.resolve(args.work, 'retained-replay');
    fs.rmSync(dir, { recursive: true, force: true });
    try {
      stageReplayRun(checkpoint.dir, path.join(dir, 'run'), { mode: 'compose' });
      routePages(path.join(dir, 'run'), []);
      let size, leftOut = 0;
      while ((size = fs.statSync(evidenceFile(dir, 'retained-replay')).size) > evidenceLimit) {
        const removed = leaveOutMedia(path.join(dir, 'run'), size - evidenceLimit);
        if (!removed) throw new Error(`its archive is ${Math.ceil(size / 2 ** 20)} MB`);
        leftOut += removed;
        archives.delete('retained-replay');
      }
      if (leftOut) console.error(`retained import handed to Cooks without its ${leftOut} largest media payloads, to fit the evidence limit`);
      retained = dir;
    } catch (error) { console.error(`retained import not handed to Cooks: ${error.message}`); }
    return retained;
  }

  function performanceGate(item, repo, target) {
    const checkpoint = result.site && completedRun(result.site);
    if (!checkpoint) throw new Error('No completed import to replay');
    const dir = path.resolve(args.work, `${item.signature}.replay`);
    const run = path.join(dir, 'run');
    fs.rmSync(dir, { recursive: true, force: true });
    stageReplayRun(checkpoint.dir, run, target);
    fs.writeFileSync(path.join(dir, 'target.json'), JSON.stringify(target));
    const gate = path.join(args.work, `${item.signature}.performance.sh`);
    const importer = repo.candidate.slot === 'importer';
    if (target.mode === 'page' && !fs.existsSync(path.join(trunkTransformer, PAGE_BENCHMARK))) {
      throw new Error('Measured engine does not include the page benchmark');
    }
    fs.writeFileSync(gate, [
      '#!/usr/bin/env bash',
      'set -eo pipefail',
      'tools="${IMPORT_LOOP_TOOLS:?}/lab/import-loop"; scratch=$(mktemp -d)',
      `trap 'chmod -R u+w "$scratch"; rm -rf "$scratch"' EXIT`,
      ...(target.mode === 'compose' ? [
        `export IMPORT_LOOP_WP_VERSION=${quote(reimport.wordpress || wordpressVersion())}`,
        'if [ -z "${IMPORT_LOOP_STUDIO:-}" ]; then cp -R "${IMPORT_LOOP_STUDIO_CLI:?}" "$scratch/studio-cli"; chmod -R u+w "$scratch/studio-cli"; export IMPORT_LOOP_STUDIO="$scratch/studio-cli/node_modules/wp-studio/dist/cli/main.mjs"; fi',
      ] : []),
      ...candidateTree,
      `IMPORT_LOOP_TRUNK_BRANCH=${quote(repo.branch)} IMPORT_LOOP_MERGED_TREE_FILE="$scratch/merged-tree" bash "$tools/gates/merge-onto.sh" . ${quote(bases[item.repo])} "$candidate" "$scratch/merged" ${repo.candidate.paths.map(quote).join(' ')}`,
      `if git diff --quiet ${quote(bases[item.repo])} "$(<"$scratch/merged-tree")" -- ${repo.candidate.paths.map(quote).join(' ')}; then export IMPORT_LOOP_UNCHANGED=1; else export IMPORT_LOOP_UNCHANGED=0; fi`,
      'base="$IMPORT_LOOP_TRANSFORMER/php-transformer"',
      `${importer ? 'SSI_CANDIDATE="$scratch/merged" ' : ''}SSI_ZIP="$IMPORT_LOOP_SSI_ZIP" node "$tools/gate-env.mjs" "$scratch" bash "$tools/gates/performance-replay.sh" "$IMPORT_LOOP_REPLAY/target.json" "$IMPORT_LOOP_REPLAY/run" "$base" ${importer ? '"$base"' : `"$scratch/merged/${repo.candidate.paths[0]}"`}`,
    ].join('\n') + '\n');
    const inputs = [
      { id: 'performance-gate', source: gate, env: 'IMPORT_LOOP_GATE' },
      { id: 'import-loop-tools', source: gateTools, env: 'IMPORT_LOOP_TOOLS' },
      { id: 'retained-replay', source: dir, env: 'IMPORT_LOOP_REPLAY' },
      { id: 'ssi-zip', source: reimport.ssi_zip, env: 'IMPORT_LOOP_SSI_ZIP' },
      { id: 'transformer', source: trunkTransformer, env: 'IMPORT_LOOP_TRANSFORMER' },
      ...(target.mode === 'compose' ? [{ id: 'studio-cli', source: studioInstall, env: 'IMPORT_LOOP_STUDIO_CLI' }] : []),
    ];
    return {
      // Recompose can be quiet for minutes. Keep Cook's no-output watchdog alive.
      acceptance: 'bash "$IMPORT_LOOP_GATE" & gate=$!; (while kill -0 "$gate" 2>/dev/null; do sleep 60 >/dev/null 2>&1; kill -0 "$gate" 2>/dev/null && echo "import-loop-performance: replay running"; done) & heartbeat=$!; status=0; wait "$gate" || status=$?; kill "$heartbeat" 2>/dev/null || true; exit "$status"',
      gate_inputs: inputs.map(JSON.stringify),
      provider_evidence: inputs.filter(({ id }) => id !== 'studio-cli').map(({ id, source }) => JSON.stringify({ id, source: evidenceFile(source, id === 'retained-replay' ? `${id}-${item.signature}` : id) })),
    };
  }

  function acceptanceGate(item, repo) {
    const gate = path.join(args.work, `${item.signature}.accept.sh`);
    const checked = repo.candidate && item.cells.length;
    const importer = repo.candidate?.slot === 'importer';
    const client = repo.candidate?.slot === 'client';
    const cacheArgs = checked ? ` --candidate-tree "$scratch/merged" --candidate-spec ${quote(JSON.stringify(repo.candidate))} --base-pin ${quote(bases[item.repo])}` : '';
    const verdictArgs = `--base-findings "$IMPORT_LOOP_BASE"${cacheArgs} --prepare-base-transformer "$IMPORT_LOOP_TRANSFORMER/php-transformer" --base-capture "$IMPORT_LOOP_CAPTURE" --url ${quote(result.url)} --signature ${quote(item.signature)} --cells ${quote(JSON.stringify(acceptanceCells(item.cells)))}`;
    const repro = checked && repo.candidate.slot === 'transformer' && item.repro;
    const reproArgs = repro ? ` --repro "$IMPORT_LOOP_REPRO/repro.json" --ssi-zip "$IMPORT_LOOP_SSI_ZIP" --base-transformer "$IMPORT_LOOP_TRANSFORMER/php-transformer" --candidate-transformer "$scratch/merged/${repo.candidate.paths[0]}"` : '';
    // Contracts CI runs that the repository's verify command does not.
    const contracts = repo.contracts ? `"$tools"/${quote(repo.contracts)}` : null;
    const reimportLine = (transformer, site) => `SSI_ZIP="$IMPORT_LOOP_SSI_ZIP" node "$tools/gate-env.mjs" "$scratch" bash "$tools/gates/reimport.sh" ${transformer} "$IMPORT_LOOP_CAPTURE" ${site}`;
    fs.writeFileSync(gate, [
      '#!/usr/bin/env bash',
      'tools="${IMPORT_LOOP_TOOLS:?}/lab/import-loop"; failed=0; scratch=$(mktemp -d); site="$scratch/site"; base_site="$scratch/base-site"',
      // Every site the gate makes runs the pass's WordPress version (studio.sh).
      `export IMPORT_LOOP_WP_VERSION=${quote(reimport.wordpress || wordpressVersion())}`,
      // The gate's sites are Studio sites, made with the Studio CLI the pass pinned.
      // Cook hands it over sealed read-only, and Studio copies its bundled SQLite
      // plugin into each site with the source's modes, then replaces that copy on
      // the next start or import: from a sealed install the replacement fails with
      // EACCES. The gate runs a writable copy of the install instead.
      ...(checked || contracts ? [
        'cp -R "${IMPORT_LOOP_STUDIO_CLI:?}" "$scratch/studio-cli" && chmod -R u+w "$scratch/studio-cli" || exit 1',
        'export IMPORT_LOOP_STUDIO="$scratch/studio-cli/node_modules/wp-studio/dist/cli/main.mjs"',
      ] : []),
      // Hydrated inputs arrive read-only and the site copies them with their modes:
      // cleanup makes the scratch writable first, so its errors never bury the
      // acceptance verdict at the end of the gate output (or leak the scratch).
      `trap 'for s in "$site" "$base_site"; do [ -d "$s" ] && bash "$tools/studio.sh" site delete --path "$s" --no-files >/dev/null 2>&1; done; chmod -R u+w "$scratch" 2>/dev/null; rm -rf "$scratch"' EXIT`,
      // One line per phase, so a gate report shows where its time went. The
      // Cook's acceptance command buffers the gate's output, so each line also
      // goes, as it happens, to fd 3 when the command opened it: a gate killed
      // at its budget still shows its completed phases.
      'phase() { local line="import-loop-gate phase=$1 seconds=$((SECONDS - mark))"; echo "$line"; { echo "$line" >&3; } 2>/dev/null; mark=$SECONDS; }; mark=$SECONDS',
      ...(contracts ? [`bash ${contracts} || exit 1; phase contracts`] : []),
      checked
        ? `# Acceptance for ${item.issue_url}: prove the ${item.check} fix with no regressions in scope.`
        : `# ${item.issue_url}: the predicates do not run ${item.repo} code; the next pass's import checks this fix.`,
      // The candidate's own change: Cook's worktree (committed or not, via a
      // private index) without trunk commits newer than the pass's trunk, on
      // that trunk (gates/merge-onto.sh), against that trunk's
      // evaluation (IMPORT_LOOP_BASE), measured once by the pass.
      ...(checked ? [
        ...candidateTree,
        // A candidate that ships the pass's trunk unchanged (Cook's repro check of
        // its base) is the import the pass already evaluated (IMPORT_LOOP_BASE):
        // acceptance compares it with itself and cannot pass. That verdict needs
        // no re-import, which costs every Cook about a quarter hour.
        `if git diff --quiet ${quote(bases[item.repo])} "$candidate" -- ${repo.candidate.paths.map(quote).join(' ')}; then echo "import-loop-gate: the candidate ships trunk ${bases[item.repo].slice(0, 8)} unchanged; its acceptance is this pass's evaluation of trunk, which still has the finding"; phase trunk_unchanged; exit 1; fi`,
        // Cook starts from the branch as it is now, often some commits past the
        // pass's trunk. A tree that is only that branch holds no fix to accept, so
        // the repro check of an advanced base skips the same re-import and checks.
        // A PR head is not on the branch and is still measured.
        ...(repo.branch ? [`if [ "\${#parents[@]}" -eq 2 ] && git diff --quiet HEAD "$candidate" && git merge-base --is-ancestor HEAD ${quote(`refs/remotes/origin/${repo.branch}`)} 2>/dev/null; then echo "import-loop-gate: the candidate is ${repo.branch} at $(git rev-parse --short=8 HEAD) with no change of its own, so there is no fix to accept; not measured: this pass found the finding on ${bases[item.repo].slice(0, 8)}"; phase no_candidate_change; exit 1; fi`] : []),
        `${client ? 'IMPORT_LOOP_OWN_TESTS_FILE="$scratch/merged-own-tests" ' : ''}IMPORT_LOOP_TRUNK_BRANCH=${quote(repo.branch)} bash "$tools/gates/merge-onto.sh" . ${quote(bases[item.repo])} "$candidate" "$scratch/merged" ${repo.candidate.paths.map(quote).join(' ')} || exit 1; phase merge_onto_base`,
        ...(client ? [`SSI_ZIP="$IMPORT_LOOP_SSI_ZIP" node "$tools/gates/accept.mjs" ${verdictArgs} --cache-only 1; cached=$?; [ "$cached" -eq 3 ] || exit "$cached"`] : []),
        client
          ? `url=$(SSI_ZIP="$IMPORT_LOOP_SSI_ZIP" node "$tools/gate-env.mjs" "$scratch" bash "$tools/gates/client-candidate.sh" "$scratch/merged" ${quote(result.url)} "$IMPORT_LOOP_CAPTURE" "$scratch/capture" "$IMPORT_LOOP_TRANSFORMER/php-transformer" "$site") || exit 1; url=$(tail -n1 <<<"$url"); phase capture_reimport`
          : importer
            ? `url=$(SSI_SOURCE="$scratch/merged" ${reimportLine('"$IMPORT_LOOP_TRANSFORMER/php-transformer"', '"$site"')}) || exit 1; url=$(tail -n1 <<<"$url"); phase reimport`
            : `url=$(${reimportLine(`"$scratch/merged/${repo.candidate.paths[0]}"`, '"$site"')}) || exit 1; url=$(tail -n1 <<<"$url"); phase reimport`,
        // Pixel scores compare only on one host (#3788). For a client, accept.mjs
        // prepares the release re-export lazily, regardless of the pass's host.
        ...(!client ? [`base=(); if ! node -e 'process.exit(JSON.parse(require("fs").readFileSync(process.argv[1], "utf8")).host === require("os").hostname() ? 0 : 1)' "$IMPORT_LOOP_BASE"; then base_url=$(${reimportLine('"$IMPORT_LOOP_TRANSFORMER/php-transformer"', '"$base_site"')}) || exit 1; base=(--base-site "$base_site" --base-url "$(tail -n1 <<<"$base_url")"); phase "base_reimport reason=other_host"; fi`] : []),
        `${client ? 'IMPORT_LOOP_CLIENT_PACKAGE="$scratch/capture/.client.tgz" ' : ''}IMPORT_LOOP_STREAM_PHASES=1 SSI_ZIP="$IMPORT_LOOP_SSI_ZIP" node "$tools/gates/accept.mjs" ${verdictArgs}${client ? ' --client-repo . --client-tests "$scratch/merged-own-tests"' : ' "${base[@]}"'} --prepare-base-site "$base_site"${reproArgs} --candidate-url "$url" --candidate-site "$site" --capture "${client ? '$scratch/capture' : '$IMPORT_LOOP_CAPTURE'}" --wp-cli "bash $tools/studio.sh wp" --out "\${IMPORT_LOOP_OUT:-$scratch/checks}" || failed=1; phase accept`,
      ] : []),
      'exit $failed',
    ].join('\n') + '\n');
    const inputs = [
      { id: 'acceptance-gate', source: gate, env: 'IMPORT_LOOP_GATE' },
      { id: 'import-loop-tools', source: gateTools, env: 'IMPORT_LOOP_TOOLS' },
      ...(checked || contracts ? [{ id: 'studio-cli', source: studioInstall, env: 'IMPORT_LOOP_STUDIO_CLI' }] : []),
      ...(checked ? [
        { id: 'capture', source: reimport.capture, env: 'IMPORT_LOOP_CAPTURE' },
        ...(repro ? [{ id: 'reduced-repro', source: path.dirname(repro), env: 'IMPORT_LOOP_REPRO' }] : []),
        { id: 'ssi-zip', source: reimport.ssi_zip, env: 'IMPORT_LOOP_SSI_ZIP' },
        { id: 'base', source: path.resolve(args.findings), env: 'IMPORT_LOOP_BASE' },
        { id: 'transformer', source: trunkTransformer, env: 'IMPORT_LOOP_TRANSFORMER' },
        ...(reimport.plugins ? [{ id: 'base-plugins', source: reimport.plugins, env: 'IMPORT_LOOP_BASE_PLUGINS' }] : []),
      ] : []),
    ];
    // Prompts stay free of machine-local paths. Cook's gates receive the inputs
    // as gate inputs; the agent receives the same files as provider evidence
    // under the same ids, so it can run the scoped check itself. The Studio
    // CLI install is over the evidence limit: the agent installs the same
    // release (the prompt names it).
    const pixels = checked ? pixelEvidence(item) : null;
    const replay = checked && repo.candidate.slot === 'transformer' ? retainedReplay() : null;
    // Page ids go into a command in the prompt: leave out what could end it.
    const pages = replay ? [...new Set(routePages(path.join(replay, 'run'), item.cells.map(routeOf).filter(Boolean)))].filter((page) => page && !/[`\p{Cc}]/u.test(page)) : [];
    const evidence = [...inputs.filter(({ id }) => id !== 'studio-cli'), ...(pixels ? [{ id: 'pixel-evidence', source: pixels }] : []), ...(pages.length ? [{ id: 'retained-replay', source: replay }] : [])]
      .map(({ id, source }) => ({ id, source: evidenceFile(source, ['pixel-evidence', 'reduced-repro'].includes(id) ? `${id}-${item.signature}` : id) }));
    return {
      // The gate is scoped acceptance alone. The repository's own suite is
      // GitHub CI's job: it runs on every pull request, triage refutes a head
      // whose CI fails, and the next Cook receives those failures. On the Lab it
      // took about half the CPU and caught 20 of 244 candidates, each of which
      // CI catches one pass later. A heartbeat runs for as long as acceptance
      // does, so a long acceptance never meets Cook's no-output limit. Triage
      // routes the command as repro or must-pass; neither excuses a red
      // candidate. Phase lines stream live on fd 3 (see phase() above).
      acceptance: `acceptance=$(mktemp); bash "$IMPORT_LOOP_GATE" 3>&1 >"$acceptance" 2>&1 & gate=$!; (while kill -0 $gate 2>/dev/null; do sleep 60; echo "import-loop-gate acceptance running"; done) & wait $gate; accept=$?; cat "$acceptance"; grep "^import-loop-gate phase=" "$acceptance"; rm -f "$acceptance"; echo "import-loop-gate acceptance_exit=$accept"; [ $accept -eq 0 ]`,
      gate_inputs: inputs.map((input) => JSON.stringify(input)),
      provider_evidence: evidence.map((input) => JSON.stringify(input)),
      // Only a runner that already sees the original pass evaluation can publish.
      ...(checked ? { gate_env: [`IMPORT_LOOP_ACCEPTANCE_FINDINGS=${path.resolve(args.findings)}`] } : {}),
      pixel_evidence: evidence.some((e) => e.id === 'pixel-evidence'),
      ...(pages.length ? { compile_routes: `SSI_ZIP="$IMPORT_LOOP_SSI_ZIP" bash "$IMPORT_LOOP_TOOLS/lab/import-loop/gates/compile-routes.sh" "$IMPORT_LOOP_REPLAY/run" ${quote(repo.candidate.paths[0])} "$TMPDIR/compiled-routes" ${pages.map(quote).join(' ')}` } : {}),
    };
  }
  return { stageTools, acceptanceGate, performanceGate };
}
