import { spawnSync } from 'node:child_process';
import { existsSync, readFileSync, statSync } from 'node:fs';
import { createRequire } from 'node:module';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('../../', import.meta.url));
const readJson = (path) => JSON.parse(readFileSync(join(root, path), 'utf8'));
const { engines = {} } = readJson('package.json');
const { require: requirements = {} } = readJson('composer.json');

function run(command, args) {
  return spawnSync(command, args, { cwd: root, encoding: 'utf8', timeout: 10000 });
}

const versionPattern = /\bv?(\d+\.\d+(?:\.\d+)?(?:-[\w.-]+)?(?:\+[\w.-]+)?)/;

function toolVersion(command, args = ['--version']) {
  const result = run(command, args);
  if (result.status !== 0) return null;
  return `${result.stdout}\n${result.stderr}`.match(versionPattern)?.[1] ?? null;
}

// This is a floor check, not a range check: e.g. Composer's ^8.3 sets an 8.3 floor.
function floor(constraint) {
  return constraint?.match(/\d+(?:\.\d+){0,2}/)?.[0];
}

function atLeast(found, minimum) {
  const [release, prerelease] = found.split('+')[0].split('-');
  const parts = release.split('.').map(Number);
  const required = minimum.split('.').map(Number);
  for (let i = 0; i < 3; i++) {
    const difference = (parts[i] ?? 0) - (required[i] ?? 0);
    if (difference !== 0) return difference > 0;
  }
  return !prerelease;
}

function report(name, ok, found, required, fix) {
  console.log(`${ok ? 'ok' : 'missing'} ${name}: found ${found ?? 'none'}; required ${required}${ok ? '' : `; fix: ${fix}`}`);
  return ok;
}

function reportTool(name, found, fix, minimum) {
  return report(name, Boolean(found && (!minimum || atLeast(found, minimum))), found, minimum ? `>=${minimum}` : 'installed (any version)', fix);
}

function checkChromium() {
  const install = 'npx playwright install chromium';
  let required = "this checkout's Playwright Chromium";
  try {
    // Do not resolve an ancestor checkout's Playwright when npm ci has not run here.
    const { version } = readJson('node_modules/playwright/package.json');
    required = `Chromium for Playwright ${version}`;
    const { chromium } = createRequire(join(root, 'package.json'))('playwright');
    const installed = existsSync(chromium.executablePath());
    return report('Playwright Chromium', installed, installed ? required : null, required, install);
  } catch {
    return report('Playwright Chromium', false, null, required, `npm ci && ${install}`);
  }
}

// The loop never runs a global `studio`: ask studio.sh, which resolves the
// loop's Studio CLI (IMPORT_LOOP_STUDIO, else <checkout>/.studio-cli) and names
// the remedy when it is absent.
function checkStudio() {
  // --json suppresses Studio's networked update notifier, even for --version.
  const result = run('bash', [join(root, 'lab/import-loop/studio.sh'), '--version', '--json', '--avoid-telemetry']);
  const found = result.status === 0 ? `${result.stdout}\n${result.stderr}`.match(versionPattern)?.[1] ?? null : null;
  const stderr = result.stderr?.trim() || result.error?.message || 'install bash';
  return reportTool('studio', found, stderr.match(/^studio_missing: [^;]*; (.*)$/m)?.[1] ?? stderr, '2.4.0');
}

console.log('Required (measure and file findings)');
const nodeFloor = floor(engines.node) ?? '24';
const npmVersion = toolVersion('npm');
const ghVersion = toolVersion('gh');
const ghAuthenticated = ghVersion && run('gh', ['auth', 'status', '--hostname', 'github.com']).status === 0;
const npmInstalled = statSync(join(root, 'node_modules'), { throwIfNoEntry: false })?.isDirectory();
const composerInstalled = existsSync(join(root, 'vendor/autoload.php'));
const required = [
  checkStudio(),
  reportTool('php', toolVersion('php'), 'brew install php', floor(requirements.php)),
  reportTool('composer', toolVersion('composer', ['--version', '--no-plugins']), 'brew install composer', floor(engines.composer)),
  reportTool('node', process.versions.node, `nvm install ${nodeFloor}`, nodeFloor),
  reportTool('npm', npmVersion, npmVersion ? 'npm install -g npm' : `nvm install ${nodeFloor} --latest-npm`, floor(engines.npm)),
  reportTool('git', toolVersion('git'), 'brew install git', floor(engines.git)),
  reportTool('jq', toolVersion('jq'), 'brew install jq', floor(engines.jq)),
  report('gh auth', ghAuthenticated, ghVersion ? `gh ${ghVersion} (${ghAuthenticated ? 'authenticated' : 'not authenticated'})` : null,
    'authenticated on github.com', ghVersion ? 'gh auth login' : 'brew install gh && gh auth login'),
  report('node_modules', npmInstalled, npmInstalled ? 'node_modules/' : null, 'npm dependencies in this checkout', 'npm ci'),
  report('vendor', composerInstalled, composerInstalled ? 'vendor/autoload.php' : null, 'Composer dependencies in this checkout', 'composer install'),
  checkChromium(),
];

console.log('Optional (build candidate packages before release)');
reportTool('homeboy', toolVersion('homeboy'), 'brew install homeboy', floor(engines.homeboy));
const extension = run('homeboy', ['extension', 'show', 'wordpress']);
const extensionVersion = extension.status === 0
  ? extension.stdout.match(/"version"\s*:\s*"([\w.+-]+)"/)?.[1] ?? 'installed'
  : null;
report('homeboy WordPress extension', extension.status === 0, extensionVersion, 'installed (any version)',
  'homeboy extension install https://github.com/Extra-Chill/homeboy --id wordpress --replace');
// The empty prefix confirms Git didn't just discover a parent checkout.
const engine = run('git', ['-C', '../blocks-engine', 'rev-parse', '--show-prefix', 'HEAD']);
const engineCommit = engine.status === 0 && existsSync(join(root, '../blocks-engine/php-transformer/composer.json'))
  ? engine.stdout.match(/^\r?\n([a-f\d]{40,64})\s*$/)?.[1]
  : null;
report('../blocks-engine', Boolean(engineCommit), engineCommit?.slice(0, 12), 'Git checkout (any revision)',
  'git clone https://github.com/Automattic/blocks-engine ../blocks-engine');

process.exitCode = required.every(Boolean) ? 0 : 1;
