import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { scorecardFindings, severityOf } from '../checks.mjs';

// An import report the plugin's projection wrote for a theme failing two
// scorecard checks: theme_metadata (routed to SSI) and template_economy
// (routed to Blocks Engine).
const report = JSON.parse(fs.readFileSync(new URL('./fixtures/scorecard-import-report.json', import.meta.url), 'utf8'));

test('each failing scorecard check in the import report is a theme finding owned by its routed layer', () => {
  const findings = scorecardFindings(report);
  assert.deepEqual(findings.map(({ stage, check, owner_repo, subject }) => ({ stage, check, owner_repo, subject })), [
    { stage: 'theme', check: 'theme_scorecard_theme_metadata', owner_repo: 'static-site-importer', subject: 'theme_metadata' },
    { stage: 'theme', check: 'theme_scorecard_template_economy', owner_repo: 'blocks-engine', subject: 'template_economy' },
  ]);
  const economy = findings.find((f) => f.subject === 'template_economy');
  assert.deepEqual(economy.evidence, { measured: report.block_theme_scorecard.checks.template_economy.measured, pass_threshold: report.block_theme_scorecard.checks.template_economy.pass_threshold });
  assert.ok(economy.evidence.measured.repeated_block_markup_bytes > 0);
});

test('scorecard findings are blockers except the provisional, noisy checks', () => {
  assert.equal(severityOf('theme_scorecard_template_economy'), 'blocker');
  assert.equal(severityOf('theme_scorecard_theme_metadata'), 'blocker');
  assert.equal(severityOf('theme_scorecard_content_quality'), 'advisory');
  assert.equal(severityOf('theme_scorecard_proportionate_assets'), 'advisory');
});

test('a report without scorecard findings reports none', () => {
  assert.deepEqual(scorecardFindings({ finding_packets: { packets: [{ type: 'core_html_block' }] } }), []);
  assert.deepEqual(scorecardFindings({}), []);
});
