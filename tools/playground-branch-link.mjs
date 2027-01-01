/**
 * Prints a Playground link that takes the importer, Blocks Engine, the demo and
 * its sample designs straight from public GitHub branches. The blueprint is in
 * the link itself, so nothing has to be built or hosted.
 */
import { readFile } from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { DEMO, PLUGIN, SAMPLES } from './build-playground-test-link.mjs';

const root = path.resolve(import.meta.dirname, '..');
const PLUGINS = '/wordpress/wp-content/plugins';

const USAGE = `Usage: npm run playground:branch-link -- [options]

  --importer-branch <name>       Branch of the importer and its demo (default main)
  --blocks-engine-branch <name>  Branch of Blocks Engine and the samples (default trunk)
  --importer-repo <url>          Default https://github.com/Automattic/static-site-importer
  --blocks-engine-repo <url>     Default https://github.com/Automattic/blocks-engine`;

export function parseArguments(argv) {
  const options = {
    importerBranch: 'main',
    blocksEngineBranch: 'trunk',
    importerRepo: 'https://github.com/Automattic/static-site-importer',
    blocksEngineRepo: 'https://github.com/Automattic/blocks-engine',
  };
  const names = { '--importer-branch': 'importerBranch', '--blocks-engine-branch': 'blocksEngineBranch', '--importer-repo': 'importerRepo', '--blocks-engine-repo': 'blocksEngineRepo' };
  for (let index = 0; index < argv.length; index += 1) {
    if (argv[index] === '--help') return { ...options, help: true };
    const name = names[argv[index]];
    if (!name) throw new Error(`Unknown argument: ${argv[index]}`);
    const value = argv[++index];
    if (!value || value.startsWith('--')) throw new Error(`${argv[index - 1]} requires a value`);
    options[name] = value;
  }
  return options;
}

/**
 * @param {string} template The release blueprint.
 * @param {object} options  Repositories and branches, from parseArguments().
 * @param {{samples: {id: string}[], svgSanitizer: {url: string, reference: string}}} sources
 */
export function branchBlueprint(template, options, { samples, svgSanitizer }) {
  const branch = (url, ref, folder) => ({ resource: 'git:directory', url, ref, refType: 'branch', path: folder });
  const write = (folder, filesTree) => ({ step: 'writeFiles', writeToPath: `${PLUGINS}/${folder}`, filesTree });
  const make = (folder) => ({ step: 'mkdir', path: `${PLUGINS}/${folder}` });
  const blueprint = JSON.parse(template);
  // What is left without the release's packages: signing in, the host policy and the importer page.
  const own = blueprint.steps.filter((step) => !JSON.stringify(step).includes('{{'));
  blueprint.landingPage = '/import/?conversion=original_html';
  blueprint.steps = [
    ...own.slice(0, -1),
    write(PLUGIN, branch(options.importerRepo, options.importerBranch, '/')),
    // The parts of vendor/ that the html-site-import package has. The rest is for Figma and Markdown.
    ...['vendor', 'vendor/automattic', 'vendor/enshrined'].map((folder) => make(`${PLUGIN}/${folder}`)),
    write(`${PLUGIN}/vendor/automattic/blocks-engine-php-transformer`, branch(options.blocksEngineRepo, options.blocksEngineBranch, 'php-transformer')),
    write(`${PLUGIN}/vendor/enshrined/svg-sanitize`, { resource: 'git:directory', url: svgSanitizer.url, ref: svgSanitizer.reference, refType: 'commit', path: '/' }),
    write(DEMO, branch(options.importerRepo, options.importerBranch, 'demos/playground-importer')),
    make(`${DEMO}/samples`),
    ...samples.map(({ id }) => write(`${DEMO}/samples/${id}`, branch(options.blocksEngineRepo, options.blocksEngineBranch, `${SAMPLES}/${id}`))),
    {
      step: 'runPHP',
      // The demo imports a sample the way it imports an upload: as a ZIP.
      code: `<?php foreach ( glob( '${PLUGINS}/${DEMO}/samples/*', GLOB_ONLYDIR ) as $site ) { $zip = new ZipArchive(); if ( true !== $zip->open( $site . '.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) { throw new RuntimeException( 'A sample design could not be packed.' ); } foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $site, FilesystemIterator::SKIP_DOTS ) ) as $file ) { $zip->addFile( $file->getPathname(), substr( $file->getPathname(), strlen( $site ) + 1 ) ); } $zip->close(); }`,
    },
    { step: 'activatePlugin', pluginPath: `${PLUGIN}/${PLUGIN}.php` },
    { step: 'activatePlugin', pluginPath: `${DEMO}/${DEMO}.php` },
    own.at(-1),
  ];
  return blueprint;
}

export async function loadSources() {
  const lock = JSON.parse(await readFile(path.join(root, 'composer.lock'), 'utf8'));
  return {
    samples: JSON.parse(await readFile(path.join(root, 'demos/playground-importer/samples.json'), 'utf8')),
    svgSanitizer: lock.packages.find((item) => item.name === 'enshrined/svg-sanitize').source,
  };
}

export function branchLink(blueprint) {
  return `https://playground.wordpress.net/#${Buffer.from(JSON.stringify(blueprint)).toString('base64')}`;
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  try {
    const options = parseArguments(process.argv.slice(2));
    if (options.help) console.log(USAGE);
    else console.log(branchLink(branchBlueprint(await readFile(path.join(root, 'docs/playground/blueprint.json'), 'utf8'), options, await loadSources())));
  } catch (error) {
    console.error(error.message);
    process.exitCode = 1;
  }
}
