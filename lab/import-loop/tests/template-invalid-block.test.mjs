import test from 'node:test';
import assert from 'node:assert/strict';
import { findingSignature } from '../lib.mjs';
import { templateInvalidBlockFindings } from '../checks.mjs';

// Pages as editor.mjs returns them: each page's own blocks are valid, but the
// header part both pages show holds an invalid generated link block, as the
// page editor's template preview and the Site Editor show it ("Attempt
// recovery"). `templateBlocks` is templateDocumentBlocks' walk.
const header = [
  { document: 'parts/header.html', name: 'core/group', valid: true },
  { document: 'parts/header.html', name: 'ssi-site/accessible-link', valid: false },
  { document: 'parts/header.html', name: 'core/navigation', valid: true },
];
const pages = [
  { route: '/', blocks: [{ name: 'core/paragraph', valid: true }], templateBlocks: [{ document: 'templates/front-page.html', name: 'core/template-part', valid: true }, ...header, { document: 'templates/front-page.html', name: 'core/post-content', valid: true }] },
  { route: '/about/', blocks: [{ name: 'core/paragraph', valid: true }], templateBlocks: [{ document: 'templates/page.html', name: 'core/template-part', valid: true }, ...header] },
];

test('an invalid block in a template part is an editor_invalid_block naming its part once', () => {
  const found = templateInvalidBlockFindings(pages);
  assert.equal(found.length, 1, 'the part both routes show is one occurrence');
  const [finding] = found;
  assert.equal(finding.check, 'editor_invalid_block');
  assert.equal(finding.subject, 'ssi-site/accessible-link');
  assert.equal(finding.route, undefined, 'no route: the part is the document');
  assert.deepEqual(finding.evidence, { count: 1, document: 'parts/header.html', routes: ['/', '/about/'] });
  // The same signature as an invalid block of that name in post content.
  assert.equal(findingSignature(finding.stage, finding.check, finding.owner_repo, finding.subject), findingSignature('editability', 'editor_invalid_block', 'blocks-engine', 'ssi-site/accessible-link'));
});

test('valid template documents and pages without template blocks report nothing', () => {
  assert.deepEqual(templateInvalidBlockFindings([{ route: '/', blocks: [] }, { route: '/x/', blocks: [], templateBlocks: header.map((b) => ({ ...b, valid: true })) }]), []);
});
