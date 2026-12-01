#!/usr/bin/env bash
# Serve a WordPress site directory (a bare-wp.sh copy whose home and siteurl
# are http://127.0.0.1:<port>) from `php -S`, as every gate site is served.
# Writes <site>/.router.php and <site>/.serve.sh, then runs .serve.sh; exits
# non-zero when the site does not answer. Stop the server with
# `kill -- -$(cat <site>/.server.pid)`.
#
# Usage: serve.sh <site dir> <port>
set -euo pipefail
site=$(cd "$1" && pwd); port=$2
url="http://127.0.0.1:$port"
cat > "$site/.router.php" <<'PHP'
<?php
$file = __DIR__ . parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
if ( is_file( $file ) ) return false;
// A server error reaches a check only as its status (a nav link answering
// 503). Log the response's head beside the request line in .server.log, so
// the cause (the Maintenance screen, an SQLite error) survives the site.
ob_start();
register_shutdown_function( static function () {
	$body = (string) ob_get_contents();
	$status = http_response_code();
	if ( $status >= 500 ) error_log( sprintf( 'gate-site %d %s: %s', $status, $_SERVER['REQUEST_URI'], substr( trim( preg_replace( '/\\s+/', ' ', strip_tags( preg_replace( '#<(style|script)\\b.*?</\\1>#is', '', $body ) ) ) ), 0, 400 ) ) );
} );
require __DIR__ . '/index.php';
PHP
# The block editor fires dozens of parallel requests; one worker serializes them.
# The server leads its own process group, so its owner stops it with its
# workers (`kill -- -<pid>`): setsid(1) where it exists (Linux), otherwise
# perl's POSIX::setsid (macOS has no setsid(1)). Retention stops it once the
# pass is scored; the deadline (coreutils timeout, or gtimeout from Homebrew
# coreutils on macOS) bounds a server whose owner died before that. Without
# either, the server runs until it is stopped. A runner restart stops it too,
# so later steps run <site>/.serve.sh to serve the site again at the same URL;
# while the site answers, the script does nothing.
cat > "$site/.serve.sh" <<SERVE
#!/usr/bin/env bash
curl -fs -m 30 -o /dev/null "$url/" && exit 0
if command -v setsid > /dev/null; then lead=(setsid); else lead=(perl -MPOSIX -e 'POSIX::setsid(); exec @ARGV or die'); fi
deadline=(); for t in timeout gtimeout; do command -v \$t > /dev/null && { deadline=(\$t -k 30 "\${IMPORT_LOOP_SERVER_TTL:-24h}"); break; }; done
PHP_CLI_SERVER_WORKERS=8 "\${lead[@]}" \${deadline[@]+"\${deadline[@]}"} php -S "127.0.0.1:$port" -t "$site" "$site/.router.php" >> "$site/.server.log" 2>&1 < /dev/null &
echo \$! > "$site/.server.pid"
for _ in \$(seq 50); do curl -fs -o /dev/null "$url/" && exit 0; sleep 0.2; done
echo "site_unreachable: $url did not answer after serving $site" >&2; exit 1
SERVE
bash "$site/.serve.sh"
