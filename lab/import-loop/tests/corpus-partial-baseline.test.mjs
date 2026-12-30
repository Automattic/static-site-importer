// SSI#4122: a baseline some corpus sites were lost from. A site lost to a setup
// failure is recorded again on the next run, one trunk cannot measure is not,
// and the commit status names every site that was not measured.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { corpusCheck, corpusStatus } from '../corpus-check.mjs';

const SITES = ['agency', 'bizcasual', 'bolt-lumen', 'sdnunca'];
const LOST = SITES.slice(1);
const INSTALL = 'capture_client_install_failed: https://example.test/client.tgz (/runs/install.log): spawnSync npm ETIMEDOUT; import_instructions_per_page: no baseline measurement: the import recorded no instruction count';
const all = (reason, sites = LOST) => Object.fromEntries(sites.map((site) => [site, reason]));
const PARTIAL = 'no regression on 1 of 4 corpus sites; not measured: bizcasual, bolt-lumen, sdnunca';
const FULL = 'no regression on 4 corpus sites';

// Each entry of `runs` is one corpus check: `lost` is why each site the
// recording was asked for wrote no baseline, `crash` a recording that died
// after its measured sites, without a report. `records` is the sites each
// check's recording was asked for ('all': the first), null for none.
for (const { name, runs, sites, records, says, regressions = {}, state = 'success' } of [
  { name: 'a client install failure is recorded again', runs: [{ lost: all(INSTALL) }, {}, {}], records: ['all', LOST, null], says: [PARTIAL, FULL, FULL] },
  { name: 'it is retried until it records', runs: [{ lost: all(INSTALL) }, { lost: all(INSTALL) }, {}], records: ['all', LOST, LOST], says: [PARTIAL, PARTIAL, FULL] },
  { name: 'a missing browser is recorded again', runs: [{ lost: { sdnunca: 'playwright_browser_unavailable: exit 1' } }, {}], records: ['all', ['sdnunca']], says: ['no regression on 3 of 4 corpus sites; not measured: sdnunca', FULL] },
  { name: 'a recording that died part-way is finished', runs: [{ lost: all('killed'), crash: true }, { lost: all('killed'), crash: true }, {}], records: ['all', LOST, LOST], says: [PARTIAL, PARTIAL, FULL] },
  { name: 'only selected sites are retried and named', sites: 'agency,sdnunca', runs: [{ lost: all(INSTALL, ['sdnunca']) }, {}], records: [['agency', 'sdnunca'], ['sdnunca']], says: ['no regression on 1 of 2 corpus sites; not measured: sdnunca', 'no regression on 2 corpus sites'] },
  { name: 'a failed head names them too', runs: [{ lost: all(INSTALL) }], regressions: { agency: ['/@390'] }, state: 'failure', records: ['all'], says: ['worse on agency (1); not measured: bizcasual, bolt-lumen, sdnunca'] },
  // Unchanged: what trunk itself cannot measure is not tried again.
  { name: 'a site trunk cannot measure is not recorded again', runs: [{ lost: all('no measured cells') }, {}], records: ['all', null], says: [PARTIAL, PARTIAL] },
  { name: 'only the setup failure of the two is recorded again', runs: [{ lost: { bizcasual: INSTALL, sdnunca: 'capture_producer_missing: no producer' } }, {}], records: ['all', ['bizcasual']], says: ['no regression on 2 of 4 corpus sites; not measured: bizcasual, sdnunca', 'no regression on 3 of 4 corpus sites; not measured: sdnunca'] },
  { name: 'a recording that measured no site is recorded again in full', runs: [{ lost: all(INSTALL, SITES) }, {}], state: ['error', 'success'], records: ['all', 'all'], says: [`the corpus has no measured baseline at ${'t'.repeat(12)}-v1.0.0`, FULL] },
  { name: 'a complete baseline is recorded once', runs: [{}, {}], records: ['all', null], says: [FULL, FULL] },
]) {
  test(`partial corpus baseline: ${name}`, async (t) => {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'ssi-corpus-partial-'));
    t.after(() => fs.rmSync(root, { recursive: true, force: true }));
    for (const site of SITES) fs.mkdirSync(path.join(root, site, 'capture'), { recursive: true });
    const triage = { trunk: 't'.repeat(40), bases: { 'static-site-importer': 'v1.0.0' }, transformer: '/trunk', reimport: { ssi_zip: '' } };
    for (const [i, { lost = {}, crash }] of runs.entries()) {
      const recorded = [];
      const runCorpus = (mode, args) => {
        const flag = (key) => (args.includes(key) ? args[args.indexOf(key) + 1] : null);
        const on = flag('--sites')?.split(',') ?? SITES;
        if (mode === 'replay') return { sites: on.map((site) => ({ site, regressions: (flag('--blocks-engine') === '/head' && regressions[site]) || [] })) };
        recorded.push(flag('--sites') ? on : 'all');
        fs.mkdirSync(flag('--baseline'), { recursive: true });
        for (const site of on) if (!lost[site]) fs.writeFileSync(path.join(flag('--baseline'), `${site}.json`), '{}');
        return crash ? { sites: [], unmeasured: ['corpus.mjs exit null: '] } : { sites: on.map((site) => ({ site, unmeasured: lost[site] ? [lost[site]] : [] })) };
      };
      const verdict = { failing: [], reasons: [] };
      const { summary } = await corpusCheck({ corpus: root, sites, triage, here: '/x', log: () => {}, runCorpus, heads: [{ verdict, key: 'pr', transformer: '/head' }] });
      assert.deepEqual(recorded, records[i] ? [records[i]] : [], `run ${i + 1} records`);
      assert.deepEqual(corpusStatus(verdict, summary.sites), { state: Array.isArray(state) ? state[i] : state, description: says[i] }, `run ${i + 1} status`);
    }
  });
}

test('the status keeps unmeasured site names whole within 140 characters, ahead of its notes', () => {
  const flaky = [{ site: 'agency', cells: Array(12).fill('/@390') }, { site: 'squarespace-bedford', cells: ['/@390'] }];
  const status = (unbaselined) => corpusStatus({ failing: [], reasons: [], flaky, unbaselined }, ['agency']).description;
  const fits = status(LOST);
  assert.ok(fits.startsWith(`${PARTIAL} (13 flaky: agency`), fits);
  assert.ok(fits.length <= 140);
  const names = Array.from({ length: 12 }, (_, i) => `corpus-site-${String(i).padStart(2, '0')}`);
  const long = status(names);
  assert.ok(long.length <= 140, long);
  const [, listed, more] = long.match(/^no regression on 1 of 13 corpus sites; not measured: (.*), \+(\d+) more/);
  assert.deepEqual(listed.split(', '), names.slice(0, 12 - Number(more)));
});
