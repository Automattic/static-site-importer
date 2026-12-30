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

$style = '<style>label{font-weight:700}.hint{color:#6b7280;font-weight:400}.all{color:#123456}label b span{font-weight:400}</style>';
$html  = '<!doctype html><html><head>' . $style . '</head><body><form method="post">'
	. '<label for="n">Name (<a href="/help/?a=1&amp;b=2">help</a>)</label><input id="n" name="n">'
	. '<label><input type="checkbox" name="terms" value="1" required> I accept the <a class="x" href="/terms/" target="_blank" onclick="go()">terms &amp; rules</a> and <a href="/privacy/">privacy</a> *</label>'
	. '<label><input type="checkbox" name="news" value="1"> Send me <a href="java&#10;script:go()">news</a></label>'
	. '<label for="p">What\'s your phone? <span class="hint">(optional)</span></label><input id="p" name="p">'
	. '<label>Notes &amp; more <span class="hint">(see <a href="/tips/">tips</a> &lt;here&gt;)</span><textarea name="t"></textarea></label>'
	. '<label for="e">Email <span class="hint">(work)</span> <span class="hint">*</span></label><input id="e" name="e" required>'
	. '<label for="c"><span class="all">City</span></label><input id="c" name="c">'
	. '<label for="z">Postcode <span>(plain)</span></label><input id="z" name="z">'
	. '<label for="s">Street <span class="hint">(home)</span> <span aria-hidden="true">*</span></label><input id="s" name="s">'
	. '<label for="t">Town <em>or city</em></label><input id="t" name="t">'
	. '<label for="k">Kind <b><span>(any)</span></b></label><input id="k" name="k">'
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
	'What\'s your phone? <mark>(optional)</mark>',
	'Notes &amp; more <mark>(see <a href="/tips/">tips</a> &lt;here&gt;)</mark>',
	'Email <mark>(work)</mark>',
	'City',
	'Postcode (plain)',
	'Street <mark>(home)</mark> <span class="grunion-label-required" aria-hidden="true">*</span>',
	'Town <em>or city</em>',
	'Kind <b><mark style="font-weight:400;background-color:transparent;color:inherit">(any)</mark></b>',
);
// Each styled run is a native inline colour format that states the source paint.
$labels = preg_replace_callback(
	'/<mark style="([^"]*)" class="hint has-inline-color">/',
	static fn( array $mark ): string => str_contains( $mark[1], 'color:#6b7280' ) && str_contains( $mark[1], 'font-weight:400' ) ? '<mark>' : $mark[0],
	$labels
);
foreach ( $expected as $index => $label ) {
	if ( rtrim( $labels[ $index ] ?? '', ' *' ) !== $label ) {
		fwrite( STDERR, 'FAIL expected ' . $label . "\ngot " . json_encode( $labels, JSON_UNESCAPED_SLASHES ) . "\n" );
		exit( 1 );
	}
}
echo "PASS form label markup\n";
