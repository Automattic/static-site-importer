<?php
/** Adversarial coverage for the static artifact content-only boundary. */
require_once __DIR__ . '/fixtures/core-html-api.php';

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public function __construct( private string $code, private string $message = '', private mixed $data = null ) {}
		public function get_error_code(): string { return $this->code; }
		public function get_error_message(): string { return $this->message; }
		public function get_error_data(): mixed { return $this->data; }
	}
}
if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
}

require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-content-policy.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-redirects-manifest.php';

$failures = array();
$assert = static function ( bool $condition, string $label ) use ( &$failures ): void {
	if ( ! $condition ) {
		$failures[] = $label;
	}
};
$artifact = static function ( string $path, string $content, bool $encoded = false ): array {
	return array(
		'schema' => 'blocks-engine/php-transformer/site-artifact/v1',
		'entrypoint' => 'website/index.html',
		'files' => array( $encoded ? array( 'path' => $path, 'content_base64' => base64_encode( $content ) ) : array( 'path' => $path, 'content' => $content ) ),
	);
};

$admit = static fn ( array $candidate, ?object $reader = null ) => Static_Site_Importer_Content_Policy::admit_artifact( $candidate, $reader );
// Fully admitted: every file kept, nothing reported.
$admitted = static fn ( $result ): bool => is_array( $result ) && array() === $result['findings'];
// Left out with one finding: the import continues without the file.
$left_out = static fn ( $result, string $code, string $reason = '' ): bool => is_array( $result ) && array() === $result['artifact']['files'] && 1 === count( $result['findings'] ) && $code === ( $result['findings'][0]['code'] ?? '' ) && ( '' === $reason || $reason === ( $result['findings'][0]['reason_code'] ?? '' ) );
// Fails closed: the site cannot be imported without the file.
$rejected = static fn ( $result ): bool => is_wp_error( $result ) && 'static_site_importer_executable_source_rejected' === $result->get_error_code();
$skipped  = Static_Site_Importer_Content_Policy::FILE_SKIPPED;
$dropped  = Static_Site_Importer_Content_Policy::PAGE_DROPPED;

$assert( $admitted( $admit( $artifact( 'website/index.html', '<main>Safe</main>' ) ) ), 'html-source-accepted' );
$assert( $admitted( $admit( $artifact( 'website/assets/pointer.CUR', file_get_contents( __DIR__ . '/fixtures/cursor.cur' ), true ) ) ), 'binary-cursor-source-accepted' );
$word_bytes = "PK\x03\x04\x00\x00\x00\x00word/document.xml\x00\xFF";
$assert( $admitted( $admit( $artifact( 'website/_files/ugd/guide.docx', $word_bytes, true ) ) ), 'binary-word-source-accepted' );
$assert( false === Static_Site_Importer_Content_Policy::is_textual_path( 'website/_files/ugd/guide.docx' ), 'word-document-is-not-page-source' );
$assert( false === Static_Site_Importer_Content_Policy::is_companion_asset_path( 'website/_files/ugd/guide.docx' ), 'word-document-is-not-companion-code' );
$assert( false === Static_Site_Importer_Content_Policy::is_static_path( 'website/.config.ts' ), 'dotfile-typescript-rejected-with-pathinfo-semantics' );
$assert( true === Static_Site_Importer_Content_Policy::is_static_path( 'website/.mjs' ), 'dotfile-mjs-accepted-with-pathinfo-semantics' );
// A non-entry server page is dropped with a page finding; the rest imports.
foreach ( array( 'website/shell.php', 'website/shell.phtml', 'website/shell.jsp', 'website/shell.cgi', 'website/pointer.cur.php', 'website/blog/index.php' ) as $path ) {
	$assert( $left_out( $admit( $artifact( $path, 'payload' ) ), $dropped, 'non_static_extension' ), 'non-entry-server-page-dropped:' . $path );
}
// Any other non-static file is an asset: skipped with a file finding. Matrix
// collection may omit build sources; a TypeScript file from any caller is skipped.
$assert( $left_out( $admit( $artifact( 'website/quartz.config.ts', 'export default {};' ) ), $skipped, 'non_static_extension' ), 'typescript-source-skipped' );
$assert( $rejected( $admit( $artifact( 'website/index.html', '<?php system("id");', true ) ) ), 'base64-server-code-entrypoint-rejected' );
$assert( $left_out( $admit( $artifact( 'website/site.js', '<?php system("id");' ) ), $skipped, 'server_side_code' ), 'server-code-marker-in-static-asset-skipped' );
$assert( $left_out( $admit( $artifact( 'website/logo.svg', '<svg><?php system("id");</svg>', true ) ), $skipped, 'server_side_code' ), 'textual-svg-server-code-skipped' );
$assert( $left_out( $admit( $artifact( 'website/_files/ugd/guide.docx.php', $word_bytes, true ) ), $dropped ), 'executable-word-suffix-dropped' );
$assert( $left_out( $admit( $artifact( 'website/about.html', '<main><?php echo 1; ?></main>' ) ), $dropped, 'server_side_code' ), 'non-entry-page-with-server-code-dropped' );
// The entrypoint fails closed: the declared one, or a root entry document.
$assert( $rejected( $admit( $artifact( 'website/index.php', 'payload' ) ) ), 'root-entry-document-rejected' );
$assert( $rejected( $admit( $artifact( 'website/home.asp', 'payload' ) ) ), 'root-home-document-rejected' );
$declared_entry               = $artifact( 'website/start.html', '<main><?php echo 1; ?></main>' );
$declared_entry['entrypoint'] = 'website/start.html';
$assert( $rejected( $admit( $declared_entry ) ), 'declared-entrypoint-with-server-code-rejected' );
// One decision over a mixed artifact: the clean files stay, each loss is reported once.
$mixed  = array(
	'entrypoint' => 'website/index.html',
	'files'      => array(
		array( 'path' => 'website/index.html', 'content' => '<main>Home</main>' ),
		array( 'path' => 'website/about.php', 'content' => '<?php echo 1;' ),
		array( 'path' => 'website/assets/app.ts', 'content' => 'export {}' ),
		array( 'path' => 'website/assets/site.css', 'content' => 'body{color:red}' ),
	),
);
$result = $admit( $mixed );
$assert( is_array( $result ) && array( 'website/index.html', 'website/assets/site.css' ) === array_column( $result['artifact']['files'], 'path' ), 'mixed-artifact-keeps-static-files' );
$assert( is_array( $result ) && array( $dropped, $skipped ) === array_column( $result['findings'], 'code' ) && array( 'website/about.php', 'website/assets/app.ts' ) === array_column( $result['findings'], 'source_path' ), 'mixed-artifact-reports-each-loss-once' );
$assert( is_array( $result ) && $admitted( $admit( $result['artifact'] ) ), 'admission-is-idempotent-on-its-own-output' );
$args = Static_Site_Importer_Content_Policy::with_intake_findings( array( 'source_metadata' => array( 'intake_findings' => array( array( 'code' => 'earlier' ) ) ) ), is_array( $result ) ? $result['findings'] : array() );
$assert( array( 'earlier', $dropped, $skipped ) === array_column( $args['source_metadata']['intake_findings'], 'code' ), 'admission-findings-append-to-intake-findings' );
// Extensionless downloads keep a portable extension inferred from the fetched
// static content type; unknown or executable types infer none and stay rejected.
$assert( 'jpg' === Static_Site_Importer_Content_Policy::portable_extension( 'image/jpeg' ), 'extensionless-jpeg-download-infers-portable-jpg' );
$assert( 'css' === Static_Site_Importer_Content_Policy::portable_extension( 'text/css; charset=utf-8' ), 'extensionless-css-download-infers-portable-css-past-parameters' );
$assert( 'svg' === Static_Site_Importer_Content_Policy::portable_extension( 'Image/SVG+XML' ), 'extensionless-svg-download-infers-portable-svg-case-insensitively' );
$assert( 'woff2' === Static_Site_Importer_Content_Policy::portable_extension( 'font/woff2' ), 'extensionless-woff2-download-infers-portable-woff2' );
$assert( 'mp4' === Static_Site_Importer_Content_Policy::portable_extension( 'video/mp4' ), 'extensionless-github-video-infers-portable-mp4' );
$assert( 'docx' === Static_Site_Importer_Content_Policy::portable_extension( 'Application/Vnd.Openxmlformats-Officedocument.Wordprocessingml.Document; charset=binary' ), 'extensionless-word-download-infers-portable-docx' );
$assert( '' === Static_Site_Importer_Content_Policy::portable_extension( 'application/octet-stream' ), 'opaque-download-type-infers-no-portable-extension' );
$assert( '' === Static_Site_Importer_Content_Policy::portable_extension( 'application/x-httpd-php' ), 'server-code-download-type-infers-no-portable-extension' );
$assert( Static_Site_Importer_Content_Policy::is_static_path( 'website/_external/images.unsplash.com/photo-1535713875002-d1d0cf377fde-32b524cf.' . Static_Site_Importer_Content_Policy::portable_extension( 'image/jpeg' ) ), 'inferred-portable-extension-passes-the-static-boundary' );
$assert( true === Static_Site_Importer_Content_Policy::is_static_path( '_redirects' ), 'root-redirects-manifest-is-static' );
$assert( true === Static_Site_Importer_Content_Policy::is_static_path( 'website/_redirects' ), 'website-root-redirects-manifest-is-static' );
$assert( true === Static_Site_Importer_Content_Policy::is_textual_path( '_redirects' ), 'root-redirects-manifest-is-textual' );
$assert( $admitted( $admit( $artifact( 'website/_redirects', "/blog.html  /blog/index.html  301\n" ) ) ), 'root-redirects-manifest-accepted' );
$assert( false === Static_Site_Importer_Content_Policy::is_static_path( 'evil' ), 'extensionless-evil-rejected' );
$assert( false === Static_Site_Importer_Content_Policy::is_static_path( 'website/blog/_redirects' ), 'nested-redirects-manifest-rejected' );
$assert( $left_out( $admit( $artifact( 'evil', 'payload' ) ), $skipped ), 'extensionless-evil-artifact-skipped' );
$assert( $left_out( $admit( $artifact( 'website/blog/_redirects', "/a /b 301\n" ) ), $skipped ), 'nested-redirects-artifact-skipped' );
// The root redirects manifest fails closed.
$assert( $rejected( $admit( $artifact( 'website/_redirects', '<?php system("id");' ) ) ), 'redirects-manifest-server-code-rejected' );
// A manifest sized for thousands of rules (a large tagged blog) is admitted and every rule is honored.
$rule_lines = '';
$targets    = array();
for ( $i = 1; $i <= 3000; ++$i ) {
	$rule_lines .= sprintf( "/blog/tag/topic-%1$04d/  /blog/topics/topic-%1$04d/index.html  301\n", $i );
	$targets[]   = sprintf( 'website/blog/topics/topic-%04d/index.html', $i );
}
$large_manifest = $admit( $artifact( 'website/_redirects', $rule_lines ) );
$assert( strlen( $rule_lines ) > 65536 && $admitted( $large_manifest ) && 1 === count( $large_manifest['artifact']['files'] ?? array() ), 'thousands-of-rules-redirects-manifest-admitted' );
$extracted = is_array( $large_manifest ) ? Static_Site_Importer_Redirects_Manifest::extract( $large_manifest['artifact'] ) : null;
$aliases   = is_array( $extracted ) ? Static_Site_Importer_Redirects_Manifest::aliases_for_source_paths( $extracted['aliases'], $targets ) : array();
$assert( 3000 === count( $aliases ) && array( 'blog/tag/topic-3000' ) === ( $aliases['website/blog/topics/topic-3000/index.html'] ?? null ), 'thousands-of-rules-redirects-manifest-honored' );
// Over the bound, the manifest fails with its real reason, size and limit.
$over_limit = str_pad( '', Static_Site_Importer_Content_Policy::REDIRECTS_MANIFEST_MAX_BYTES + 1, "/a /b 301\n" );
$too_large  = $admit( $artifact( 'website/_redirects', $over_limit ) );
$assert(
	is_wp_error( $too_large )
		&& 'static_site_importer_redirects_manifest_too_large' === $too_large->get_error_code()
		&& ! str_contains( $too_large->get_error_message(), 'not static content' )
		&& 'redirects_manifest_too_large' === ( $too_large->get_error_data()['reason_code'] ?? null )
		&& strlen( $over_limit ) === ( $too_large->get_error_data()['bytes'] ?? null )
		&& Static_Site_Importer_Content_Policy::REDIRECTS_MANIFEST_MAX_BYTES === ( $too_large->get_error_data()['max_bytes'] ?? null ),
	'oversized-redirects-manifest-reports-size-and-limit'
);
$assert( $rejected( $admit( array( 'files' => array( array( 'path' => 'website/_redirects' ) ) ) ) ), 'unreadable-redirects-manifest-rejected' );

// Neutral source examples exercise core tokenization, not a parser shape stub.
$html_cases = array(
	'double-quoted-tutorial' => array( '<span data-code="<?php echo 1; ?>">Copy</span>', true ),
	'single-quoted-tutorial' => array( "<span data-code='<?php echo 1; ?>'>Copy</span>", true ),
	'comment' => array( '<!-- <?php echo 1; ?> -->', true ),
	'core-comment-close' => array( '<!-- <?php echo 1; ?> --!>', true ),
	'completed-tag-residue' => array( '<span data-code=<?php echo 1; ?>>Copy</span>', true ),
	'encoded-text' => array( '<pre>&lt;?php echo 1; ?&gt;</pre>', true ),
	'encoded-text-and-inert-marker' => array( '<i data-code="<?php ?>">&lt;?php echo 1;</i>', true ),
	'xml-declaration' => array( '<?xml version="1.0"?><p>Text</p>', true ),
	'bogus-comment' => array( '<!example <?php echo 1; ?>>', false ),
	'xml-with-marker' => array( '<?xml <?php echo 1; ?>', false ),
	'outside-php' => array( '<main><?php echo 1; ?></main>', false ),
	'outside-uppercase-php' => array( '<main><?PHP echo 1; ?></main>', false ),
	'outside-php-processing-target' => array( '<main><?phpx echo 1; ?></main>', false ),
	'outside-short-echo' => array( '<main><?= 1 ?></main>', false ),
	'outside-short-open' => array( '<? echo 1; ?>', false ),
	'script-tag-looking-example' => array( '<script>const example = "<span data-code=\'<?php echo 1; ?>\'>";</script>', false ),
	'style-tag-looking-example' => array( '<style>p::before { content: "<span data-code=\'<?php echo 1; ?>\'>"; }</style>', false ),
	'script-comment-looking-example' => array( '<script><!-- <?php echo 1; ?> --></script>', false ),
	'unterminated-script' => array( '<script>"<?php echo 1; ?>"', false ),
	'unterminated-style' => array( '<style>"<?php echo 1; ?>"', false ),
	'unterminated-double-quote' => array( '<span data-code="<?php echo 1; ?>', false ),
	'unterminated-single-quote' => array( "<span data-code='<?php echo 1; ?>", false ),
	'unterminated-comment' => array( '<!-- <?php echo 1; ?>', false ),
	'inert-then-active' => array( '<span data-code="<?php ?>"></span><?php echo 1; ?>', false ),
);
foreach ( $html_cases as $label => list( $html, $accepted ) ) {
	$result = $admit( $artifact( 'website/index.html', $html ) );
	$assert( $accepted ? $admitted( $result ) : $rejected( $result ), 'core-tokenizer:' . $label );
}
foreach ( array( 'js', 'css', 'svg', 'xml', 'txt' ) as $extension ) {
	$assert( $left_out( $admit( $artifact( 'website/example.' . $extension, '<!-- <?php echo 1; ?> -->' ) ), $skipped, 'server_side_code' ), 'non-html-raw:' . $extension );
}

// A filesystem reader makes corruption/unavailability checks inspect real bytes.
$payload_path = tempnam( sys_get_temp_dir(), 'ssi-policy-payload-' );
$payload = '<main>Reference-backed content</main>';
file_put_contents( $payload_path, $payload );
$reader = new class( $payload_path ) {
	public int $reads = 0;
	public function __construct( private string $path ) {}
	public function read( array $reference ): string {
		++$this->reads;
		if ( ! is_readable( $this->path ) ) {
			throw new RuntimeException( 'Missing test payload.' );
		}
		return file_get_contents( $this->path );
	}
};
$reference = array( 'schema' => 'blocks-engine/payload-reference/v1', 'id' => 'source/index.html', 'bytes' => strlen( $payload ), 'sha256' => hash( 'sha256', $payload ) );
$referenced = array( 'files' => array( array( 'path' => 'website/index.html', 'payload_reference' => $reference ) ) );
$assert( $admitted( $admit( $referenced, $reader ) ), 'reference-filesystem-accepted' );
$alias = array( 'files' => array( array( 'path' => 'website/index.html', 'payload' => array( 'reference' => $reference ) ) ) );
$assert( $admitted( $admit( $alias, $reader ) ), 'reference-canonical-alias-accepted' );
$error_code = static function ( $result ): string { return is_wp_error( $result ) ? $result->get_error_code() : ''; };
$assert( 'static_site_importer_payload_reader_missing' === $error_code( Static_Site_Importer_Content_Policy::admit_artifact( $referenced ) ), 'reference-missing-reader-rejected' );
$assert( 'static_site_importer_payload_reader_missing' === $error_code( Static_Site_Importer_Content_Policy::admit_artifact( $referenced, new stdClass() ) ), 'reference-non-reader-rejected' );
foreach ( array( 'string-reference', array_diff_key( $reference, array( 'bytes' => true ) ), array_diff_key( $reference, array( 'sha256' => true ) ), array_diff_key( $reference, array( 'id' => true ) ), array_replace( $reference, array( 'bytes' => -1 ) ), array_replace( $reference, array( 'bytes' => '36' ) ) ) as $invalid ) {
	$bad = $referenced;
	$bad['files'][0]['payload_reference'] = $invalid;
	$before = $reader->reads;
	$assert( 'static_site_importer_payload_reference_invalid' === $error_code( Static_Site_Importer_Content_Policy::admit_artifact( $bad, $reader ) ) && $before === $reader->reads, 'reference-invalid-before-read:' . json_encode( $invalid ) );
}
$bad = $referenced;
$bad['files'][0]['payload_reference']['sha256'] = str_repeat( '0', 64 );
$assert( 'static_site_importer_payload_reference_hash_mismatch' === $error_code( Static_Site_Importer_Content_Policy::admit_artifact( $bad, $reader ) ), 'reference-hash-mismatch' );
$bad = $referenced;
++$bad['files'][0]['payload_reference']['bytes'];
$assert( 'static_site_importer_payload_reference_hash_mismatch' === $error_code( Static_Site_Importer_Content_Policy::admit_artifact( $bad, $reader ) ), 'reference-size-mismatch' );
$active = '<?php echo 1; ?>';
file_put_contents( $payload_path, $active );
$bad = $referenced;
$bad['files'][0]['content'] = '<main>Inline decoy</main>';
$bad['files'][0]['payload_reference']['bytes'] = strlen( $active );
$bad['files'][0]['payload_reference']['sha256'] = hash( 'sha256', $active );
$assert( 'static_site_importer_executable_source_rejected' === $error_code( Static_Site_Importer_Content_Policy::admit_artifact( $bad, $reader ) ), 'reference-authoritative-over-inline-decoy' );
$media = $bad;
$media['files'][0]['path'] = 'website/preview.png';
$assert( $left_out( $admit( $media, $reader ), $skipped, 'server_side_code' ), 'binary-reference-authoritative-over-inline-decoy' );
unlink( $payload_path );
$assert( 'static_site_importer_payload_reference_unavailable' === $error_code( $admit( $media, $reader ) ), 'binary-reference-unreadable-rejected' );
$preview = $media;
$preview['entrypoint'] = 'website/index.html';
$preview['files'][0]['path'] = 'website/site-preview.png';
$omitted_preview = $admit( $preview, $reader );
$assert( is_array( $omitted_preview ) && array() === $omitted_preview['artifact']['files'] && 'unavailable' === $omitted_preview['preview_evidence']['status'], 'optional-preview-reference-unavailable-omitted' );
file_put_contents( $payload_path, $active );
$assert( $left_out( $admit( $preview, $reader ), $skipped, 'server_side_code' ), 'optional-preview-reference-still-scanned' );
$preview['files'][0]['payload_reference']['sha256'] = str_repeat( '0', 64 );
$assert( 'static_site_importer_payload_reference_hash_mismatch' === $error_code( $admit( $preview, $reader ) ), 'optional-preview-reference-still-verified' );
unlink( $payload_path );
$assert( 'static_site_importer_payload_reference_unavailable' === $error_code( Static_Site_Importer_Content_Policy::admit_artifact( $referenced, $reader ) ), 'reference-unreadable-rejected' );

if ( $failures ) {
	fwrite( STDERR, implode( "\n", $failures ) . "\n" );
	exit( 1 );
}
echo "OK: content-only policy smoke passed\n";
