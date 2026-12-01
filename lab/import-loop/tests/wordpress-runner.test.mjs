import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { wordpressRunner } from '../wordpress.mjs';

// The editor, authoring-parity and owner-metadata checks parse WP-CLI's stdout
// as JSON. The loop's WP-CLI is `php <bare-wp>/wp-cli.phar`, and WP-CLI 2.12
// on PHP 8.5 displays a deprecation notice; when PHP displays errors on stdout,
// every one of those checks reports a false blocker ("Unexpected token 'D'").
test('wordpressRunner keeps PHP notices out of a php WP-CLI command\'s stdout', (t) => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'wordpress-runner-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  // A host php.ini that displays every error, as a development PHP does.
  fs.writeFileSync(path.join(root, 'php.ini'), 'display_errors=1\nerror_reporting=-1\nlog_errors=0\nhtml_errors=0\n');
  const phar = path.join(root, 'wp-cli.php');
  fs.writeFileSync(phar, '<?php trigger_error( "fixture deprecation", E_USER_DEPRECATED ); echo json_encode( array_slice( $argv, 1 ) );');
  const previous = process.env.PHPRC;
  process.env.PHPRC = root;
  t.after(() => { if (previous === undefined) delete process.env.PHPRC; else process.env.PHPRC = previous; });

  const wp = wordpressRunner('/srv/site', `php ${phar}`);
  assert.deepEqual(JSON.parse(wp('post', 'list', '--format=json')), ['--path=/srv/site', 'post', 'list', '--format=json']);
});
