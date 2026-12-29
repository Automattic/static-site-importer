<?php
/**
 * A provider field label keeps the links and styled words of its source label.
 *
 * @package StaticSiteImporter
 */

// phpcs:ignoreFile -- Standalone CLI regression.
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';
require_once dirname( __DIR__ ) . '/vendor/automattic/blocks-engine-php-transformer/php-transformer.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$html = '<!doctype html><html><head><style>:root{--quiet:#567}label{font-weight:700}label span{font-weight:400;color:var(--quiet)}</style></head><body><form method="post">'
	. '<label for="n">Name (<a href="/help/?a=1&amp;b=2">help</a>)</label><input id="n" name="n">'
	. '<label><input type="checkbox" name="terms" value="1" required> I accept the <a class="x" href="/terms/" target="_blank" onclick="go()">terms &amp; rules</a> and <a href="/privacy/">privacy</a> *</label>'
	. '<label><input type="checkbox" name="news" value="1"> Send me <a href="java&#10;script:go()">news</a></label>'
	. '<label for="p">Phone <span>(optional)</span></label><input id="p" name="p">'
	. '<label for="c">City <em>or town</em></label><input id="c" name="c">'
	. '<label for="z">Zip <em>code</em> <span class="req" aria-hidden="true">*</span></label><input id="z" name="z">'
	. '<button type="submit">Send</button></form></body></html>';

$compiled  = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray();
$fallback  = array_values( array_filter( $compiled['fallbacks'], static fn( array $row ): bool => ! empty( $row['controls'] ) ) )[0];
$validated = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => array( $fallback ) ) );
$markup    = Static_Site_Importer_Form_Seeder::seed( array( 'forms' => $validated['forms'] ) )['forms'][0]['block_markup'];

preg_match_all( '/<!-- wp:jetpack\/(?:label|option) (\{.*?\}) \/?-->/s', $markup, $matches );
$labels   = array_map( static fn( string $json ): string => trim( (string) json_decode( $json, true )['label'] ), $matches[1] );
$expected = array(
	'Name (<a href="/help/?a=1&amp;b=2">help</a>)',
	'I accept the <a href="/terms/" target="_blank">terms &amp; rules</a> and <a href="/privacy/">privacy</a>',
	'Send me news',
	'Phone <span style="font-weight:400;color:var(--quiet)">(optional)</span>',
	'City <em>or town</em>',
	'Zip <em>code</em> <span class="grunion-label-required" aria-hidden="true">*</span>',
);
foreach ( $expected as $index => $label ) {
	if ( rtrim( $labels[ $index ] ?? '', ' *' ) !== $label ) {
		fwrite( STDERR, 'FAIL expected ' . $label . "\ngot " . json_encode( $labels, JSON_UNESCAPED_SLASHES ) . "\n" );
		exit( 1 );
	}
}
echo "PASS form label links\n";
