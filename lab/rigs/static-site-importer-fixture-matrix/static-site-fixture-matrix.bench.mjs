// Homeboy runs this file from a copy of lab/ (on a Lab runner) or from the
// registered checkout. The matrix itself always comes from the importer checkout
// under test, which has its lib/ and installed packages beside it.
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const NAME = 'SSI_FIXTURE_MATRIX_STATIC_SITE_IMPORTER_PATH';
const settings = JSON.parse(process.env.HOMEBOY_SETTINGS_JSON || '{}');
const importer = settings.bench_env?.[NAME] || process.env[NAME];
if (!importer) throw new Error(`${NAME} must name the importer checkout to test.`);
const matrix = await import(pathToFileURL(path.join(importer, 'lab/bench/static-site-fixture-matrix.bench.mjs')).href);

export default matrix.default;
