/**
 * Builds everything a Playground test link needs from unreleased code: the plugin
 * ZIP with a chosen Blocks Engine commit in it, the demo ZIP with the sample
 * designs, and the blueprint that installs both. It publishes nothing.
 *
 * With --serve it also opens the result in a local Playground.
 */
import { spawn } from 'node:child_process';
import { createHash } from 'node:crypto';
import { cp, mkdir, mkdtemp, readFile, readdir, rm, stat, utimes, writeFile } from 'node:fs/promises';
import { createServer } from 'node:http';
import { connect } from 'node:net';
import { networkInterfaces, tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { buildDevelopmentPackage, runCommand } from './build-dev-package.mjs';
import { buildHostAcceptance } from './build-host-acceptance.mjs';

const root = path.resolve(import.meta.dirname, '..');
export const PLUGIN = 'static-site-importer';
export const DEMO = 'static-site-importer-playground-demo';
const PROFILE = 'website-artifact-import';
export const SAMPLES = 'fixtures/generated-sites';
const PLAYGROUND_CLI = '@wp-playground/cli@3.1.72';
// Packages with the same files get the same checksum, whenever they are built.
const ZIP_DATE = new Date('2000-01-01T00:00:00Z');

const USAGE = `Usage: npm run build:playground-test-link -- [options]

  --blocks-engine-path <path>  Blocks Engine checkout (default ../blocks-engine)
  --blocks-engine-ref <ref>    Commit to package (default HEAD of that checkout)
  --base-url <url>             Where the built files will be hosted
  --output-dir <path>          Default build/playground-test-link
  --serve [port]               Open it in a local Playground (default 9100; the files use the next port)`;

export function parseArguments(argv, cwd = process.cwd()) {
  const options = {
    blocksEnginePath: path.resolve(cwd, '../blocks-engine'),
    blocksEngineRef: 'HEAD',
    outputDir: path.resolve(cwd, 'build/playground-test-link'),
    baseUrl: null,
    serve: null,
  };
  for (let index = 0; index < argv.length; index += 1) {
    const flag = argv[index];
    const value = () => {
      const next = argv[++index];
      if (!next || next.startsWith('--')) throw new Error(`${flag} requires a value`);
      return next;
    };
    if (flag === '--blocks-engine-path') options.blocksEnginePath = path.resolve(cwd, value());
    else if (flag === '--blocks-engine-ref') options.blocksEngineRef = value();
    else if (flag === '--output-dir') options.outputDir = path.resolve(cwd, value());
    else if (flag === '--base-url') options.baseUrl = value().replace(/\/+$/, '');
    else if (flag === '--serve') options.serve = /^\d+$/.test(argv[index + 1] ?? '') ? Number(argv[++index]) : 9100;
    else if (flag === '--help') options.help = true;
    else throw new Error(`Unknown argument: ${flag}`);
  }
  if (options.baseUrl && options.serve) throw new Error('Use either --base-url or --serve: a blueprint names one place for its files.');
  if (options.baseUrl && !/^https?:\/\//.test(options.baseUrl)) throw new Error('--base-url must be an http(s) address');
  options.baseUrl ??= `http://127.0.0.1:${(options.serve ?? 9100) + 1}`;
  return options;
}

/** The files a declared runtime profile ships, or an error naming what is missing. */
export function profileFiles(profile, files) {
  const chosen = files.filter((file) => profile.selectors.some((selector) => (selector.type === 'file' ? file === selector.path : file.startsWith(selector.path))));
  const missing = profile.required_files.filter((file) => !chosen.includes(file));
  if (missing.length) throw new Error(`The plugin package misses required files: ${missing.join(', ')}`);
  return chosen;
}

/** The release blueprint, pointed at these packages and opened in the mode under test. */
export function testLinkBlueprint(template, { baseUrl, packageSha256, demoSha256 }) {
  const blueprint = JSON.parse(template);
  // Moving the result to WordPress.com is no part of this test, and its package is only made for a release.
  blueprint.steps = blueprint.steps.filter((step) => !JSON.stringify(step).includes('{{MIGRATION_PACKAGE_SHA256}}'));
  for (const step of blueprint.steps) {
    if (step.data?.url) step.data.url = `${baseUrl}/${step.data.url.split('/').pop()}`;
  }
  blueprint.landingPage = '/import/?conversion=original_html';
  const filled = JSON.stringify(blueprint, null, 2).replaceAll('{{PACKAGE_SHA256}}', packageSha256).replaceAll('{{DEMO_PACKAGE_SHA256}}', demoSha256);
  const left = filled.match(/\{\{[A-Z0-9_]+\}\}/);
  if (left) throw new Error(`The blueprint template has a value this build does not know: ${left[0]}`);
  return `${filled}\n`;
}

export function playgroundLink(blueprintUrl) {
  return `https://playground.wordpress.net/?php=8.5&blueprint-url=${encodeURIComponent(blueprintUrl)}`;
}

async function listFiles(directory) {
  const entries = await readdir(directory, { recursive: true, withFileTypes: true });
  return entries
    .filter((entry) => entry.isFile() && entry.name !== '.DS_Store')
    .map((entry) => path.relative(directory, path.join(entry.parentPath, entry.name)).replaceAll(path.sep, '/'))
    .sort();
}

/** Zip files under one folder name, in a fixed order and with a fixed date. */
async function zipFiles(source, files, output, folder = '') {
  const staging = await mkdtemp(path.join(tmpdir(), 'ssi-test-link-zip-'));
  try {
    for (const file of files) {
      const target = path.join(staging, folder, file);
      await mkdir(path.dirname(target), { recursive: true });
      await cp(path.join(source, file), target);
      await utimes(target, ZIP_DATE, ZIP_DATE);
    }
    await mkdir(path.dirname(output), { recursive: true });
    await rm(output, { force: true });
    runCommand('zip', ['-q', '-X', '-D', output, '-@'], { cwd: staging, env: { ...process.env, TZ: 'UTC' }, input: Buffer.from(files.map((file) => path.posix.join(folder, file)).join('\n')) });
  } finally {
    await rm(staging, { recursive: true, force: true });
  }
}

const digest = async (file) => createHash('sha256').update(await readFile(file)).digest('hex');

/** Stands in for the Homeboy build, which makes the same package for a release. */
async function packageSnapshot(snapshot) {
  await buildHostAcceptance({ outputDirectory: path.join(snapshot, 'assets/host-acceptance') });
  // Composer wrote down the temporary folder it took the transformer from.
  const temporary = path.dirname(snapshot);
  for (const file of ['composer.json', 'composer.lock', 'vendor/composer/installed.json']) {
    const text = await readFile(path.join(snapshot, file), 'utf8');
    await writeFile(path.join(snapshot, file), text.replaceAll(temporary, '..').replaceAll(temporary.replaceAll('/', '\\/'), '..'));
  }
  const manifest = JSON.parse(await readFile(path.join(snapshot, 'runtime-package-manifest.json'), 'utf8'));
  await zipFiles(snapshot, profileFiles(manifest.profiles[PROFILE], await listFiles(snapshot)), path.join(snapshot, 'build', `${PLUGIN}.zip`), PLUGIN);
}

async function buildPlugin(options, output) {
  const packages = await mkdtemp(path.join(tmpdir(), 'ssi-test-link-plugin-'));
  const run = (command, args, settings) => {
    if (command !== 'homeboy') return runCommand(command, args, settings);
    return args[0] === '--version' ? Buffer.from('') : packageSnapshot(settings.cwd);
  };
  try {
    const { zip, receipt } = await buildDevelopmentPackage({ ...options, outputDir: packages, runtimeProfile: PROFILE }, { run });
    await cp(zip, output);
    return receipt;
  } finally {
    await rm(packages, { recursive: true, force: true });
  }
}

async function buildDemo(options, engineSha, output) {
  const staging = await mkdtemp(path.join(tmpdir(), 'ssi-test-link-demo-'));
  try {
    const demo = path.join(staging, DEMO);
    await cp(path.join(root, 'demos/playground-importer'), demo, { recursive: true });
    for (const { id } of JSON.parse(await readFile(path.join(demo, 'samples.json'), 'utf8'))) {
      const site = path.join(staging, 'sites', id);
      await mkdir(site, { recursive: true });
      const archive = path.join(staging, `${id}.tar`);
      // Naming the folder as the tree keeps the repository's export-ignore rules out of it.
      runCommand('git', ['archive', '--format=tar', `--output=${archive}`, `${engineSha}:${SAMPLES}/${id}`], { cwd: options.blocksEnginePath });
      runCommand('tar', ['-xf', archive, '-C', site], { cwd: staging });
      await zipFiles(site, await listFiles(site), path.join(demo, 'samples', `${id}.zip`));
    }
    await zipFiles(demo, await listFiles(demo), output, DEMO);
  } finally {
    await rm(staging, { recursive: true, force: true });
  }
}

export async function buildTestLink(options) {
  await mkdir(options.outputDir, { recursive: true });
  const plugin = path.join(options.outputDir, `${PLUGIN}.zip`);
  const demo = path.join(options.outputDir, `${DEMO}.zip`);
  const receipt = await buildPlugin(options, plugin);
  await buildDemo(options, receipt.blocks_engine.sha, demo);

  const build = {
    static_site_importer: receipt.static_site_importer,
    blocks_engine: receipt.blocks_engine,
    base_url: options.baseUrl,
    packages: {
      [path.basename(plugin)]: { sha256: await digest(plugin), bytes: (await stat(plugin)).size },
      [path.basename(demo)]: { sha256: await digest(demo), bytes: (await stat(demo)).size },
    },
  };
  await writeFile(path.join(options.outputDir, 'build.json'), `${JSON.stringify(build, null, 2)}\n`);
  await writeFile(path.join(options.outputDir, 'blueprint.json'), await blueprintAt(options.outputDir, options.baseUrl));
  return build;
}

/** The blueprint for files already built, as if they were hosted somewhere else. */
export async function blueprintAt(directory, baseUrl) {
  const { packages } = JSON.parse(await readFile(path.join(directory, 'build.json'), 'utf8'));
  return testLinkBlueprint(await readFile(path.join(root, 'docs/playground/blueprint.json'), 'utf8'), {
    baseUrl,
    packageSha256: packages[`${PLUGIN}.zip`].sha256,
    demoSha256: packages[`${DEMO}.zip`].sha256,
  });
}

/** Serve the built files to a local Playground, from this computer only. */
export function serveFiles(directory, port) {
  const server = createServer(async (request, response) => {
    const name = path.basename(new URL(request.url, 'http://localhost').pathname);
    try {
      const body = await readFile(path.join(directory, name));
      response.writeHead(200, { 'access-control-allow-origin': '*', 'content-type': name.endsWith('.json') ? 'application/json' : 'application/zip' }).end(body);
    } catch {
      response.writeHead(404).end();
    }
  });
  return new Promise((resolve, reject) => server.once('error', reject).listen(port, '127.0.0.1', () => resolve(server)));
}

/** This computer's network addresses that answer on a port, where another computer would get in too. */
export async function openToNetwork(port) {
  const addresses = Object.values(networkInterfaces()).flat().filter((item) => !item.internal && !item.address.startsWith('fe80:')).map((item) => item.address);
  const answers = await Promise.all(addresses.map((host) => new Promise((resolve) => {
    const socket = connect({ host, port, timeout: 2000 });
    const end = (answered) => {
      socket.destroy();
      resolve(answered);
    };
    socket.once('connect', () => end(true)).once('error', () => end(false)).once('timeout', () => end(false));
  })));
  return addresses.filter((_address, index) => answers[index]);
}

/** Start a local Playground on the built files, and wait until it answers. */
export async function startTestLink(directory, port) {
  const files = await serveFiles(directory, port + 1);
  const local = await mkdtemp(path.join(tmpdir(), 'ssi-test-link-blueprint-'));
  const blueprint = path.join(local, 'blueprint.json');
  await writeFile(blueprint, await blueprintAt(directory, `http://127.0.0.1:${port + 1}`));
  // Its own process group: npx starts Playground as a child, and both must stop.
  const playground = spawn('npx', ['--yes', PLAYGROUND_CLI, 'server', `--port=${port}`, '--php=8.5', `--blueprint=${blueprint}`], {
    detached: true,
    stdio: ['ignore', 'pipe', 'pipe'],
    env: { ...process.env, NODE_OPTIONS: `${process.env.NODE_OPTIONS ?? ''} --require "${path.join(root, 'tools/listen-on-this-computer.cjs')}"` },
  });
  let output = '';
  const exited = new Promise((resolve) => playground.once('exit', resolve));
  const stop = async () => {
    files.close();
    if (playground.exitCode === null) process.kill(-playground.pid, 'SIGTERM');
    await exited;
    await rm(local, { recursive: true, force: true });
  };
  for (const signal of ['SIGINT', 'SIGTERM']) process.once(signal, () => stop().then(() => process.exit()));
  const ready = new Promise((resolve) => {
    for (const stream of [playground.stdout, playground.stderr]) {
      stream.on('data', (data) => {
        output += data;
        if (output.includes('Ready!')) resolve(true);
      });
    }
  });
  const limit = new Promise((resolve) => setTimeout(resolve, 300_000, false).unref());
  if (await Promise.race([ready, limit, exited.then(() => false)])) {
    const open = [...await openToNetwork(port), ...await openToNetwork(port + 1)];
    if (!open.length) return { stop };
    await stop();
    throw new Error(`Playground could be opened from other computers, at ${open.join(', ')}, so it was stopped.`);
  }
  await stop();
  throw new Error(`Playground did not start:\n${output.slice(-4000)}`);
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  try {
    const options = parseArguments(process.argv.slice(2), root);
    if (options.help) {
      console.log(USAGE);
    } else {
      const build = await buildTestLink(options);
      console.log(`Built ${options.outputDir}\n${JSON.stringify(build, null, 2)}`);
      if (options.serve) {
        await startTestLink(options.outputDir, options.serve);
        console.log(`Open http://127.0.0.1:${options.serve}/import/?conversion=original_html (Control-C stops it)`);
      } else {
        console.log(`Once these files are at ${options.baseUrl}, the link is:\n${playgroundLink(`${options.baseUrl}/blueprint.json`)}`);
      }
    }
  } catch (error) {
    console.error(`Playground test link build failed: ${error.message}`);
    process.exitCode = 1;
  }
}
