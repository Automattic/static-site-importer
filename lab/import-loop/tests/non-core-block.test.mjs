import test from 'node:test';
import assert from 'node:assert/strict';
import { nonCoreBlockFindings, severityOf } from '../checks.mjs';

// Blocks as editor.mjs's walk records them. Blocks Engine keeps
// `<ns>/authored-input` for controls no core block holds (blocks-engine#6168):
// those are advisory, while a text-like field that did not lower to core
// still blocks under the unchanged `non_core_block` / `authored-input` subject.
const input = (type) => ({ name: 'ssi-site/authored-input', valid: true, depth: 1, parent: -1, ...(type === undefined ? {} : { inputType: type }) });
const blocks = [
  ...['checkbox', 'checkbox', 'radio', 'date', 'time', 'datetime-local', 'month', 'week', 'color', 'range', 'file'].map(input),
  { name: 'core/paragraph', valid: true, depth: 1, parent: -1 },
];

test('authored-input controls with no core block are advisory, not non_core_block blockers', () => {
  const found = nonCoreBlockFindings(blocks);
  assert.equal(found.filter((f) => f.check === 'non_core_block').length, 0);
  const kept = found.find((f) => f.check === 'non_core_block_no_core_equivalent');
  assert.ok(kept, 'kept controls are still reported');
  assert.equal(severityOf(kept.check), 'advisory');
  assert.equal(kept.subject, 'authored-input');
  assert.equal(kept.evidence.count, 11);
  assert.deepEqual(kept.evidence.types, { checkbox: 2, radio: 1, date: 1, time: 1, 'datetime-local': 1, month: 1, week: 1, color: 1, range: 1, file: 1 });
});

test('text-like authored-input stays a non_core_block blocker with a stable subject', () => {
  for (const type of [undefined, '', 'text', 'email', 'search', 'tel', 'url', 'number', 'password', 'TEXT']) {
    const found = nonCoreBlockFindings([input(type), input('checkbox')]);
    const blocker = found.find((f) => f.check === 'non_core_block');
    assert.ok(blocker, `type ${type} blocks`);
    assert.equal(blocker.subject, 'authored-input');
    assert.equal(blocker.evidence.count, 1);
    assert.equal(severityOf(blocker.check), 'blocker');
  }
});

test('other generated blocks are non_core_block blockers; raw companion slugs are skipped', () => {
  const found = nonCoreBlockFindings([{ name: 'ssi-site/accessible-link', valid: true, depth: 1, parent: -1 }, { name: 'custom/raw', valid: true, depth: 1, parent: -1 }], new Set(['raw']));
  assert.deepEqual(found.map((f) => [f.check, f.subject, f.evidence.count]), [['non_core_block', 'accessible-link', 1]]);
});

test('a collection filter and the parts inside it are advisory; a part outside one still blocks', () => {
  const hash = 'a'.repeat(64);
  const part = (slug, parent) => ({ name: `ssi-site/${slug}-${hash}`, valid: true, depth: parent + 1, parent });
  const filter = [part('collection-filter', -1), { name: 'core/group', valid: true, depth: 1, parent: 0 }, part('collection-filter-choice', 1), part('collection-filter-choice', 1), part('collection-filter-empty', 0)];
  const found = nonCoreBlockFindings(filter);
  assert.deepEqual(found.map((f) => [f.check, f.subject]), [['non_core_block_no_core_equivalent', 'collection-filter']]);
  assert.equal(severityOf(found[0].check), 'advisory');
  assert.deepEqual(found[0].evidence, { count: 4, of: 5, parts: { 'collection-filter': 1, 'collection-filter-choice': 2, 'collection-filter-empty': 1 } });

  const stray = nonCoreBlockFindings([...filter, part('collection-filter-choice', -1)]);
  const blocker = stray.find((f) => f.check === 'non_core_block');
  assert.deepEqual([blocker.subject, blocker.evidence.count], ['collection-filter-choice', 1]);
});

test('a carousel a visitor can page is advisory; one that cannot page still blocks', () => {
  const carousel = (facts) => ({ name: 'ssi-site/authored-carousel', valid: true, depth: 1, parent: -1, ...(facts ? { carousel: facts } : {}) });
  const paged = [carousel({ slides: 10, visible: 1, operable: true }), carousel({ slides: 11, visible: 3, operable: true })];
  const found = nonCoreBlockFindings(paged);
  assert.deepEqual(found.map((f) => [f.check, f.subject, f.evidence.count, severityOf(f.check)]), [['non_core_block_no_core_equivalent', 'authored-carousel', 2, 'advisory']]);

  const inert = { 'one slide': { slides: 1, visible: 1, operable: true }, 'every slide shown': { slides: 3, visible: 4, operable: true }, 'nothing moves it': { slides: 5, visible: 1, operable: false }, 'not recorded': undefined };
  for (const [name, facts] of Object.entries(inert)) {
    const blocker = nonCoreBlockFindings([...paged, carousel(facts)]).find((f) => f.check === 'non_core_block');
    assert.deepEqual([blocker?.subject, blocker?.evidence.count, severityOf(blocker?.check)], ['authored-carousel', 1, 'blocker'], name);
  }
});

test('a select wired to a product listing is advisory; an unwired one still blocks', () => {
  const select = (listingParam) => ({ name: 'ssi-site/authored-select', valid: true, depth: 1, parent: -1, ...(listingParam === undefined ? {} : { listingParam }) });
  const found = nonCoreBlockFindings([select('orderby')]);
  assert.deepEqual(found.map((f) => [f.check, f.subject, severityOf(f.check), f.evidence]), [['non_core_block_no_core_equivalent', 'authored-select', 'advisory', { count: 1, of: 1, params: { orderby: 1 } }]]);

  const mixed = nonCoreBlockFindings([select('orderby'), select()]).find((f) => f.check === 'non_core_block');
  assert.deepEqual([mixed?.subject, mixed?.evidence.count, severityOf(mixed?.check)], ['authored-select', 1, 'blocker']);
});

test('a generated description list is advisory while no WordPress release has a core block for it', () => {
  const found = nonCoreBlockFindings([{ name: 'ssi-example/description-list' }, { name: 'ssi-example/description-card' }]);
  assert.deepEqual(found.map((f) => [f.subject, severityOf(f.check)]).sort(), [['description-card', 'blocker'], ['description-list', 'advisory']]);
});

test('an icon-only button with an action is advisory; a labelled, unknown or invalid one blocks', () => {
  const button = (facts) => ({ name: 'ssi-example/copy-to-clipboard', valid: true, depth: 1, parent: -1, ...facts });
  const kept = nonCoreBlockFindings([button({ iconAction: 'play-media' }), button({ iconAction: 'play-media' }), button({ iconAction: 'print' })]);
  assert.deepEqual(kept.map((f) => [f.check, severityOf(f.check), f.evidence.actions]), [['non_core_block_no_core_equivalent', 'advisory', { 'play-media': 2, print: 1 }]]);
  for (const facts of [{}, { iconAction: 'https://example.com/play-media' }, { iconAction: 'play-media', valid: false }]) {
    assert.deepEqual(nonCoreBlockFindings([button(facts)]).map((f) => severityOf(f.check)), ['blocker']);
  }
});
