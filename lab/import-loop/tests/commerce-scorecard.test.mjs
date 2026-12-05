import test from 'node:test';
import assert from 'node:assert/strict';
import { commerceScorecardFindings, severityOf } from '../checks.mjs';
import { amount, purchaseFlow, purchaseFlowFinding } from '../commerce.mjs';

// A finding packet as the plugin's projection writes it for a failing
// catalog_parity check (tests/smoke-commerce-scorecard.php).
const packet = { type: 'commerce_scorecard_check', owner: 'static-site-importer', observed: { reason_code: 'commerce_scorecard_catalog_parity', measured: { missing_count: 2, price_mismatch_count: 1, missing: ['pulsera-sol', 'collar-luna'] } }, expected: { pass_threshold: { missing_count_max: 0, price_mismatch_count_max: 0 } } };

test('each failing commerce scorecard check in the import report is an SSI commerce finding', () => {
  const findings = commerceScorecardFindings({ finding_packets: { packets: [packet, { type: 'block_theme_scorecard_check', observed: { reason_code: 'block_theme_scorecard_navigation' } }] } });
  assert.deepEqual(findings, [{
    stage: 'commerce', check: 'commerce_scorecard_catalog_parity', owner_repo: 'static-site-importer', subject: 'catalog_parity',
    // The excess past each `<measure>_max` is the measure: 2 missing + 1 mispriced past 0.
    evidence: { measured: packet.observed.measured, pass_threshold: packet.expected.pass_threshold, measure: { value: 3, limit: 0 } },
  }]);
  assert.deepEqual(commerceScorecardFindings({}), []);
});

test('commerce scorecard findings are blockers except operator readiness', () => {
  assert.equal(severityOf('commerce_scorecard_catalog_parity'), 'blocker');
  assert.equal(severityOf('commerce_scorecard_purchase_flow'), 'blocker');
  assert.equal(severityOf('commerce_scorecard_operator_readiness'), 'advisory');
});

test('a store without WooCommerce or products has no purchase flow to measure', async () => {
  assert.deepEqual(await purchaseFlow({ inventory: { woocommerce: false } }), { status: 'not_applicable', reason: 'woocommerce_inactive' });
  assert.deepEqual(await purchaseFlow({ inventory: { woocommerce: true, product: null } }), { status: 'not_applicable', reason: 'no_published_products' });
});

test('a failed purchase step is one finding naming the failed steps', () => {
  const steps = [{ step: 'product_page', pass: true }, { step: 'add_to_cart', pass: false }];
  const finding = purchaseFlowFinding({ status: 'fail', product: { id: 11 }, steps });
  assert.equal(finding.check, 'commerce_scorecard_purchase_flow');
  assert.deepEqual(finding.evidence.failed_steps, ['add_to_cart']);
  assert.deepEqual(finding.evidence.measure, { value: 1, limit: 0 });
  assert.equal(purchaseFlowFinding({ status: 'pass', steps: [] }), null);
});

test('rendered totals parse in either decimal convention', () => {
  assert.deepEqual(['€ 15,00', '$1,234.50', '1.234,5', '15', 'gratis'].map(amount), [15, 1234.5, 1234.5, 15, null]);
});
