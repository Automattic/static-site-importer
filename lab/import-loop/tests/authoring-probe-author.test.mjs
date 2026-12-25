import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';

const TOKEN = 'a'.repeat(32);

// The endpoint runs logged out, where WordPress stores author 0 for an entry
// that names none. A template's author block then prints nothing, which reads
// as a landmark new entries lose although the editor always records a writer.
test('the probe entry has an administrator as its author', async t => {
  const root = mkdtempSync(join(tmpdir(), 'ssi-probe-author-'));
  t.after(() => rmSync(root, { recursive: true, force: true }));
  const endpoint = readFileSync(new URL('../../../lib/authoring-parity-runtime.php', import.meta.url), 'utf8');
  writeFileSync(join(root, 'probe.php'), endpoint.replaceAll('SSI_AUTHORING_TOKEN', TOKEN));
  writeFileSync(join(root, 'wp-load.php'), `<?php
    function wp_unslash( $value ) { return $value; }
    function sanitize_text_field( $value ) { return $value; }
    function is_wp_error( $value ) { return false; }
    function esc_html( $value ) { return $value; }
    function get_users( $args ) { return 'administrator' === ( $args['role'] ?? '' ) && 'ID' === ( $args['fields'] ?? '' ) ? array( '7' ) : array(); }
    function get_post( $id ) { return (object) array( 'ID' => $id, 'post_type' => 'post', 'comment_status' => 'open' ); }
    function wp_insert_post( $post ) { throw new Exception( 'author ' . var_export( $post['post_author'] ?? 0, true ) ); }
    function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
  `);
  const port = await new Promise(resolve => {
    const server = createServer().listen(0, '127.0.0.1', () => { const { port } = server.address(); server.close(() => resolve(port)); });
  });
  const php = spawn('php', ['-S', `127.0.0.1:${port}`, '-t', root], { stdio: 'ignore' });
  t.after(() => php.kill());
  const url = `http://127.0.0.1:${port}/probe.php?token=${TOKEN}`;
  let response;
  for (let attempt = 0; !response && attempt < 100; attempt++) {
    response = await fetch(url, { method: 'POST', body: JSON.stringify({ operation: 'create', sibling: { id: 1, type: 'post' } }) })
      .catch(() => new Promise(resolve => setTimeout(resolve, 50)));
  }
  assert.equal((await response.json()).error, 'author 7');
});
