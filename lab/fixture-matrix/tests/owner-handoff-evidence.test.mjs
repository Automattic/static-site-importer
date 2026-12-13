import assert from 'node:assert/strict';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import test from 'node:test';

import {
  OWNER_HANDOFF_EVIDENCE_SCHEMA,
  OWNER_TASK_IDS,
  consumeOwnerHandoffEvidence,
  emitFixtureMatrixOwnerHandoffs,
  produceOwnerHandoffEvidence,
  validateOwnerHandoffEvidence,
} from '../owner-handoff-evidence.mjs';

const ROUTES = JSON.parse(readFileSync(new URL('../../../tests/fixtures/owner-handoff-route-observations.json', import.meta.url), 'utf8')).routes;
const HASH = 'a'.repeat(64);
const PLAN = { schema: 'blocks-engine/wordpress-site-plan-identity/v1', hash: HASH };
function withRoutes(receipt, routes) {
  const pages = Object.fromEntries(routes.filter((row) => row.post_id > 0).map((row) => ['website/' + row.source_path, row.post_id]));
  const targets = routes.map(({ source_path, route, post_id }) => ({ source_path, route, post_id }));
  return {
    ...receipt, completed: { pages },
    route_content_evidence: { route_count: routes.length, targets, excluded_source_paths: [], routes },
  };
}

const RECEIPT = withRoutes({
  schema: 'static-site-importer/materialization-receipt/v2',
  status: 'completed',
  plan_identity: PLAN,
  rollback: { status: 'not_requested' },
}, [ROUTES.published, ROUTES.draft]);
const EDITOR_PRESENTATION = {
  schema: 'static-site-importer/editor-presentation-evidence/v3',
  provider_schema: 'wp-codebox/editor-presentation/v1',
  canvas_document_type: 'iframe',
  iframe_count: 1,
  expected_identity_count: 1,
  observed_identity_count: 1,
  expected_identities: [HASH],
  observed_identities: [HASH],
  missing_identities: [],
  expected_identities_complete: true,
  coverage_complete: true,
  idle_canvas: { schema: 'wp-codebox/editor-idle-canvas/v1', status: 'captured', onboarding_modal_count: 0 },
  matched_rendering: {
    schema: 'wp-codebox/editor-presentation-match/v1',
    status: 'passed',
    equivalent_canvas_widths: true,
    major_geometry_drift: false,
    unreadable_content: false,
    hidden_content: false,
    unresolved_asset_count: 0,
    frontend_screenshot: 'frontend.png',
    editor_screenshot: 'editor.png',
    diff_screenshot: 'diff.png',
  },
};
const EDITOR_INTERACTION = {
  schema: 'static-site-importer/editor-interaction-evidence/v1',
  provider_schema: 'wp-codebox/editor-actions/v1',
  selection: { status: 'ok' },
  text_mutation: { status: 'ok', mutation_status: 'applied' },
  block_movement: { status: 'ok', mutation_status: 'applied' },
  save: { schema: 'wp-codebox/editor-save/v1', status: 'saved', marker_present: true },
  reload: { status: 'ok' },
  post_save_validation: { schema: 'wp-codebox/editor-validity/v1', status: 'clean' },
};

function completeInput(overrides = {}) {
  return {
    planIdentity: PLAN,
    materializationReceipt: RECEIPT,
    dimensions: {
      visual_acceptance: { desktop: { status: 'passed' }, mobile: { status: 'passed' } },
      editability_shared_regions: { schema: 'static-site-importer/editability-report-admission/v1', status: 'passed' },
      editor_presentation_persistence: {
        ...structuredClone(EDITOR_PRESENTATION),
        interaction: structuredClone(EDITOR_INTERACTION),
        persistence: { persisted: true, reloaded: true },
      },
      media_library_ownership: { attachment_count: 3, replaceable_media_count: 3 },
      link_portability: { unresolved_internal_count: 0, external_inventory: ['https://example.com'] },
      provider_functionality: { receipts: [{ status: 'passed' }] },
      site_identity_metadata: { title: 'Nimbus Commute', placeholders: [] },
      accessibility: { schema: 'static-site-importer/accessibility-evidence/v1', status: 'passed' },
      frontend_performance: { schema: 'static-site-importer/frontend-performance-evidence/v1', status: 'passed' },
      deployment_rollback: { status: 'not_requested' },
      owner_tasks: Object.fromEntries(OWNER_TASK_IDS.map((id) => [id, { persisted: true, reloaded: true }])),
    },
    ...overrides,
  };
}

test('owner handoff accepts complete hash-bound evidence', () => {
  const document = produceOwnerHandoffEvidence(completeInput());
  assert.equal(document.schema, OWNER_HANDOFF_EVIDENCE_SCHEMA);
  assert.equal(document.disposition, 'passed');
  assert.equal(document.accepted_built_allowed, true);
  assert.equal(document.plan_identity.hash, HASH);
  assert.match(document.materialization_receipt_sha256, /^[a-f0-9]{64}$/);
  assert.deepEqual(consumeOwnerHandoffEvidence(document), {
    schema: OWNER_HANDOFF_EVIDENCE_SCHEMA,
    disposition: 'passed',
    accepted_built_allowed: true,
    reasons: [],
  });
  assert.match(document.report_card, /Accepted\/built allowed: yes/);
});

test('owner handoff replays persisted route mismatches and missing observations', () => {
  const cases = { wrong_status: 'hard_failure', wrong_route: 'hard_failure', missing: 'evidence_gap', missing_status: 'evidence_gap' };
  for (const [name, status] of Object.entries(cases)) {
    const input = completeInput();
    const row = ROUTES[name];
    input.materializationReceipt = withRoutes(RECEIPT, [ROUTES.published, row]);
    const document = produceOwnerHandoffEvidence(input);
    assert.equal(document.accepted_built_allowed, false);
    const finding = document.findings[0];
    assert.equal(finding.dimension, 'route_content_completeness');
    assert.equal(finding.status, status);
    assert.equal(finding.route, row.route);
    assert.equal(finding.component, row.source_path);
    assert.ok(finding.recommended_next_action.includes(row.reason));
  }
  const noPermalink = completeInput();
  noPermalink.materializationReceipt = {
    ...RECEIPT,
    route_content_evidence: { ...RECEIPT.route_content_evidence, routes: [{ ...ROUTES.published, permalink_path: null }, ROUTES.draft] },
  };
  assert.equal(produceOwnerHandoffEvidence(noPermalink).disposition, 'not_proven');

  const empty = completeInput();
  empty.materializationReceipt = {
    ...RECEIPT, completed: { pages: { 'website/shop/index.html': 11 } },
    route_content_evidence: { route_count: 0, targets: [], excluded_source_paths: [], routes: [] },
  };
  assert.equal(produceOwnerHandoffEvidence(empty).disposition, 'not_proven');
  const onlyHierarchy = completeInput();
  onlyHierarchy.materializationReceipt = {
    ...RECEIPT, completed: { pages: { 'website/hierarchy/index.html': 22 } },
    route_content_evidence: { route_count: 0, targets: [], excluded_source_paths: ['hierarchy/index.html'], routes: [] },
  };
  assert.equal(produceOwnerHandoffEvidence(onlyHierarchy).disposition, 'passed');

  const input = completeInput();
  input.materializationReceipt = { ...RECEIPT };
  delete input.materializationReceipt.route_content_evidence;
  assert.equal(produceOwnerHandoffEvidence(input).disposition, 'not_proven');
  input.materializationReceipt.route_content_evidence = { route_count: 2, routes: [ROUTES.published] };
  assert.equal(produceOwnerHandoffEvidence(input).disposition, 'not_proven');
});

test('owner handoff fails closed for major editor geometry drift', () => {
  const input = completeInput();
  input.dimensions.editor_presentation_persistence.matched_rendering.major_geometry_drift = true;
  const document = produceOwnerHandoffEvidence(input);
  assert.equal(document.dimensions.find((row) => row.id === 'editor_presentation_persistence').status, 'evidence_gap');
  assert.equal(document.accepted_built_allowed, false);
});

test('owner handoff records absent evidence without inferring a pass', () => {
  const document = produceOwnerHandoffEvidence({ planIdentity: PLAN, materializationReceipt: RECEIPT });
  assert.equal(document.disposition, 'not_proven');
  assert.equal(document.accepted_built_allowed, false);
  const gaps = document.dimensions.filter((row) => row.status === 'evidence_gap').map((row) => row.id);
  assert.deepEqual(gaps, [
    'visual_acceptance',
    'editability_shared_regions',
    'editor_presentation_persistence',
    'media_library_ownership',
    'link_portability',
    'provider_functionality',
    'site_identity_metadata',
    'accessibility',
    'frontend_performance',
    'owner_tasks',
  ]);
  for (const finding of document.findings) {
    assert.equal(typeof finding.route, 'string');
    assert.equal(typeof finding.component, 'string');
    assert.ok(finding.owning_repository);
    assert.ok(finding.recommended_next_action);
  }
});

test('owner-task text persistence does not fabricate remaining owner tasks', () => {
  const document = produceOwnerHandoffEvidence(completeInput({
    dimensions: {
      ...completeInput().dimensions,
      owner_tasks: { text_edit: { persisted: true, reloaded: true } },
    },
  }));
  assert.equal(document.disposition, 'not_proven');
  assert.deepEqual(document.owner_tasks.tasks.map((task) => task.id), [...OWNER_TASK_IDS]);
  assert.equal(document.owner_tasks.tasks.find((task) => task.id === 'text_edit').status, 'pass');
  assert.deepEqual(document.owner_tasks.tasks.filter((task) => task.id !== 'text_edit').map((task) => task.status), [
    'evidence_gap',
    'evidence_gap',
    'evidence_gap',
    'evidence_gap',
  ]);
});

test('owner decisions remain reviewable without blocking accepted/built handoff', () => {
  const document = produceOwnerHandoffEvidence(completeInput({
    dimensions: {
      ...completeInput().dimensions,
      site_identity_metadata: { title: 'Nimbus Commute', placeholders: ['{{PHONE}}'] },
    },
  }));
  assert.equal(document.disposition, 'owner_decisions_required');
  assert.equal(document.accepted_built_allowed, true);
  assert.equal(consumeOwnerHandoffEvidence(document).accepted_built_allowed, true);
});

test('hard failures block accepted/built handoff', () => {
  const document = produceOwnerHandoffEvidence(completeInput({
    materializationReceipt: { ...RECEIPT, status: 'failed' },
  }));
  assert.equal(document.disposition, 'failed');
  assert.equal(document.accepted_built_allowed, false);
  assert.equal(consumeOwnerHandoffEvidence(document).accepted_built_allowed, false);
});

test('desktop-only visual evidence stays an evidence gap', () => {
  const document = produceOwnerHandoffEvidence(completeInput({
    dimensions: { ...completeInput().dimensions, visual_acceptance: { desktop: { status: 'passed' } } },
  }));
  assert.equal(document.dimensions.find((row) => row.id === 'visual_acceptance').status, 'evidence_gap');
  assert.equal(document.accepted_built_allowed, false);
});

test('unbound hashes fail closed', () => {
  const document = produceOwnerHandoffEvidence({ dimensions: completeInput().dimensions });
  assert.equal(document.disposition, 'not_proven');
  assert.equal(document.accepted_built_allowed, false);
  assert.equal(validateOwnerHandoffEvidence(document).valid, false);
});

test('owner handoff writes the report card beside hash-bound evidence', () => {
  const directory = mkdtempSync(path.join(tmpdir(), 'ssi-owner-handoff-'));
  try {
    const document = produceOwnerHandoffEvidence(completeInput({ outputDirectory: directory }));
    assert.equal(JSON.parse(readFileSync(path.join(directory, 'owner-handoff-evidence.json'), 'utf8')).disposition, 'passed');
    assert.match(readFileSync(path.join(directory, 'owner-handoff-report-card.md'), 'utf8'), /Owner handoff report card/);
    assert.equal(document.accepted_built_allowed, true);
  } finally {
    rmSync(directory, { recursive: true, force: true });
  }
});

test('fixture matrix emission consumes existing receipts and leaves typed gaps', () => {
  const directory = mkdtempSync(path.join(tmpdir(), 'ssi-owner-handoff-matrix-'));
  try {
    const emitted = emitFixtureMatrixOwnerHandoffs({
      outputDirectory: directory,
      result: {
        fixtures: [{
          fixture_id: 'nimbus-commute',
          matrix_evidence: {
            materialization_receipt: { ...RECEIPT, plan_hash: HASH },
          },
        }],
      },
    });
    assert.equal(emitted.handoffs[0].accepted_built_allowed, false);
    assert.equal(emitted.handoffs[0].disposition, 'not_proven');
    const document = JSON.parse(readFileSync(path.join(directory, emitted.handoffs[0].path), 'utf8'));
    assert.equal(document.schema, OWNER_HANDOFF_EVIDENCE_SCHEMA);
    assert.ok(document.findings.every((finding) => finding.status !== 'pass'));
  } finally {
    rmSync(directory, { recursive: true, force: true });
  }
});

test('matrix replays the matching import receipt behind a compact materialization receipt', () => {
  const directory = mkdtempSync(path.join(tmpdir(), 'ssi-handoff-routes-'));
  try {
    const compact = { schema: RECEIPT.schema, status: RECEIPT.status, plan_identity: PLAN, receipt_instance_id: HASH };
    const reportReceipt = withRoutes({ ...RECEIPT, receipt_instance_id: HASH }, [ROUTES.wrong_route]);
    const fixture = { fixture_id: 'synthetic', matrix_evidence: { materialization_receipt: compact }, import_report: { materialization_receipt: reportReceipt } };
    const emitted = emitFixtureMatrixOwnerHandoffs({ outputDirectory: directory, result: { fixtures: [fixture] } });
    assert.equal(emitted.handoffs[0].disposition, 'failed');
    const report = JSON.parse(readFileSync(path.join(directory, emitted.handoffs[0].path), 'utf8'));
    assert.ok(report.findings.some((finding) => finding.route === ROUTES.wrong_route.route && finding.status === 'hard_failure'));
    reportReceipt.receipt_instance_id = 'b'.repeat(64);
    assert.equal(emitFixtureMatrixOwnerHandoffs({ outputDirectory: directory, result: { fixtures: [fixture] } }).handoffs[0].disposition, 'not_proven');
    delete compact.receipt_instance_id;
    assert.equal(emitFixtureMatrixOwnerHandoffs({ outputDirectory: directory, result: { fixtures: [fixture] } }).handoffs[0].disposition, 'not_proven');
    compact.receipt_instance_id = HASH;
    reportReceipt.receipt_instance_id = HASH;
    reportReceipt.plan_identity = { ...PLAN, hash: 'b'.repeat(64) };
    assert.equal(emitFixtureMatrixOwnerHandoffs({ outputDirectory: directory, result: { fixtures: [fixture] } }).handoffs[0].disposition, 'not_proven');
  } finally {
    rmSync(directory, { recursive: true, force: true });
  }
});
