// The loop's tools: every file its measurement runs. `lab/import-loop` loads
// `lib/` (authoring-parity.mjs runs lib/authoring-parity-runtime.php in the
// measured site), so both are tools. repos.json declares them once, as the
// importer repository's `tools.paths`; tools-head classification (corpus-pr,
// confirm), the tools gate overlay, triage's merged tools pull requests and
// the supervisor's "loop tools changed" trigger all read this list. The
// importer's candidate paths stay disjoint from it.
import fs from 'node:fs';
import { TOOLS_LANE } from './decide.mjs';

const repos = JSON.parse(fs.readFileSync(new URL('./repos.json', import.meta.url), 'utf8'));
export const TOOLS_PATHS = Object.freeze([...repos[TOOLS_LANE.repo].tools.paths]);
export const underPath = (file, dir) => Boolean(file) && (file === dir || file.startsWith(`${dir}/`));
// Whether a repository path is one of the loop's tools.
export const isToolsPath = (file, paths = TOOLS_PATHS) => paths.some((dir) => underPath(file, dir));
