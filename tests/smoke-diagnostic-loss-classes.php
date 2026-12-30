<?php
/**
 * Smoke coverage for product-facing diagnostic loss classes.
 *
 * Run from the repository root:
 * php tests/smoke-diagnostic-loss-classes.php
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $key ) { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.keyFound
		$key = strtolower( (string) $key );

		return preg_replace( '/[^a-z0-9_\-]/', '', $key );
	}
}

$static_site_importer_autoload = dirname( __DIR__ ) . '/vendor/autoload.php';
if ( is_readable( $static_site_importer_autoload ) ) {
	require_once $static_site_importer_autoload;
}

require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-diagnostic-projection.php';

$failures   = array();
$assertions = 0;
$assert     = static function ( bool $condition, string $label, string $detail = '' ) use ( &$assertions, &$failures ): void {
	++$assertions;
	if ( ! $condition ) {
		$failures[] = 'FAIL [' . $label . ']' . ( '' !== $detail ? ': ' . $detail : '' );
	}
};

$fixtures = array(
	'native'      => array(
		'diagnostic' => array(
			'type'        => 'document_metadata_routed',
			'source_path' => 'website/index.html',
		),
		'expected'   => 'native_conversion',
	),
	'editable'    => array(
		'diagnostic' => array(
			'type'       => 'core_html_block',
			'block_name' => 'core/html',
		),
		'expected'   => 'editable_approximation',
	),
	'runtime'     => array(
		'diagnostic' => array(
			'type'   => 'interaction_candidate',
			'reason' => 'native_conversion_report_interaction_candidate',
		),
		'expected'   => 'preserved_runtime_island',
	),
	'preserved-dom-markup' => array(
		'diagnostic' => array(
			'type'   => 'dom',
			'reason' => 'Runtime-dependent source markup was preserved as a bounded runtime island.',
		),
		'expected'   => 'editable_approximation',
	),
	'runtime-script-reason-phrase' => array(
		'diagnostic' => array(
			'type'     => 'dom',
			'selector' => 'script:nth-of-type(1)',
			'reason'   => 'Runtime-dependent source markup was preserved as a bounded runtime island.',
		),
		'expected'   => 'preserved_runtime_island',
	),
	'unsupported' => array(
		'diagnostic' => array(
			'type' => 'content_loss_abort',
		),
		'expected'   => 'unsupported_loss',
	),
	'importer'    => array(
		'diagnostic' => array(
			'type' => 'svg_materialization_failure',
		),
		'expected'   => 'importer_materialization_bug',
	),
);

foreach ( $fixtures as $label => $fixture ) {
	$assert(
		$fixture['expected'] === Static_Site_Importer_Diagnostic_Loss_Classes::classify( $fixture['diagnostic'] ),
		'loss-class-' . $label
	);
}

$counts = Static_Site_Importer_Diagnostic_Loss_Classes::counts( array_column( $fixtures, 'diagnostic' ) );
$assert( 1 === ( $counts['native_conversion'] ?? 0 ), 'counts-native' );
$assert( 2 === ( $counts['editable_approximation'] ?? 0 ), 'counts-editable' );
$assert( 2 === ( $counts['preserved_runtime_island'] ?? 0 ), 'counts-runtime' );
$assert( 1 === ( $counts['unsupported_loss'] ?? 0 ), 'counts-unsupported' );
$assert( 1 === ( $counts['importer_materialization_bug'] ?? 0 ), 'counts-importer' );

/*
 * Every fixture above is an importer-side row: raised by this plugin, carrying no
 * `code` / `diagnostic_code`, so it is not a transformer finding and is expected
 * to take the heuristic path. Assert that explicitly — it is the boundary that
 * keeps the heuristic scoped to importer diagnostics.
 */
foreach ( $fixtures as $label => $fixture ) {
	$provenance = Static_Site_Importer_Diagnostic_Loss_Classes::classify_with_provenance( $fixture['diagnostic'] );
	$assert(
		Static_Site_Importer_Diagnostic_Loss_Classes::SOURCE_HEURISTIC === $provenance['source'],
		'importer-row-uses-heuristic-' . $label,
		'got source: ' . $provenance['source']
	);
}

/*
 * Producer vocabulary: the php-transformer emits `runtime_island_preserved`
 * (see FallbackDiagnostic). That spelling is not in SSI's product classes, so
 * without aliasing it falls through to the contract. `html_form_fallback`
 * maps to `materialize_form_provider` → importer_materialization_bug — a
 * phantom materialization bug on an otherwise clean run.
 */
$transformer_runtime_island = array(
	'id'               => 'diag-027-import_diagnostic-html_form_fallback-websitecontactindexhtml',
	'code'             => 'html_form_fallback',
	'loss_class'       => 'runtime_island_preserved',
	'diagnostic_class' => 'runtime_island_preserved',
	'repair_bucket'    => 'materialize_form_provider',
	'acceptability'    => 'unacceptable_imported_output_defect',
	'source'           => 'Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer',
);
$aliased = Static_Site_Importer_Diagnostic_Loss_Classes::classify_with_provenance( $transformer_runtime_island );
$assert(
	'preserved_runtime_island' === $aliased['class'] && Static_Site_Importer_Diagnostic_Loss_Classes::SOURCE_EXPLICIT === $aliased['source'],
	'transformer-runtime-island-alias-is-canonical',
	'got: ' . $aliased['class'] . ' via ' . $aliased['source']
);
$assert(
	'preserved_runtime_island' === Static_Site_Importer_Diagnostic_Loss_Classes::canonicalize( 'runtime_island_preserved' ),
	'canonicalize-maps-transformer-runtime-island-spelling'
);
$stamped = Static_Site_Importer_Diagnostic_Loss_Classes::apply( $transformer_runtime_island );
$assert(
	'preserved_runtime_island' === ( $stamped['loss_class'] ?? '' ) && 'preserved_runtime_island' === ( $stamped['diagnostic_class'] ?? '' ),
	'apply-stamps-canonical-runtime-island'
);
$aliased_counts = Static_Site_Importer_Diagnostic_Loss_Classes::counts( array( $transformer_runtime_island ) );
$assert( 1 === ( $aliased_counts['preserved_runtime_island'] ?? 0 ), 'alias-counts-as-preserved-runtime-island' );
$assert( 0 === ( $aliased_counts['importer_materialization_bug'] ?? -1 ), 'alias-does-not-count-as-importer-bug' );

/*
 * Audit the installed producer source, including findings that the HTML corpus
 * never exercises. Scan Composer's runtime source roots, not the unused copy
 * of php-transformer bundled in the Figma release archive.
 */
$engine_roots = array(
	'automattic/blocks-engine-php-transformer'   => '/src',
	'automattic/blocks-engine-figma-transformer' => '/figma-transformer/src',
);
$loss_assignments = <<<'REGEX'
~['"]loss_class['"]\s*(?:=>|\]\s*=(?!=))\s*(?=([^;\r\n]+))~
REGEX;
$loss_literal = <<<'REGEX'
~^(['"])([^'"]*)\1\s*(?:[,;]|$)~
REGEX;
$producer_classes = array();
foreach ( $engine_roots as $package => $source_dir ) {
	$root = dirname( __DIR__ ) . '/vendor/' . $package . $source_dir;
	$assert( is_dir( $root ), 'installed-blocks-engine-source-' . $package, 'run composer install' );
	if ( ! is_dir( $root ) ) {
		continue;
	}
	$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
	foreach ( $files as $file ) {
		if ( 'php' !== $file->getExtension() ) {
			continue;
		}
		$source = file_get_contents( $file->getPathname() );
		if ( ! is_string( $source ) ) {
			$assert( false, 'read-blocks-engine-source-' . $file->getFilename() );
			continue;
		}
		preg_match_all( $loss_assignments, $source, $writes );
		foreach ( $writes[1] as $expression ) {
			if ( preg_match( $loss_literal, $expression, $literal ) ) {
				$producer_classes[ $literal[2] ] = true;
				continue;
			}
			// These projections copy an existing class or leave it empty.
			if ( in_array( trim( $expression ), array( '$fallback[\'loss_class\'] ?? null,', '$fallback[\'loss_class\'] ?? \'\',' ), true ) ) {
				continue;
			}
			if ( 'CapturedSelectableSetProjector.php' === $file->getFilename() && '$lossClass' === trim( $expression ) ) {
				// The fifth argument supplies the class; the omitted default is empty.
				// A recursive group keeps commas in nested context expressions out of the argument split.
				$diagnostic_calls = <<<'REGEX'
~\$this->diagnostic\((?:(?&arg),){4}(?<class>(?&arg)),?\)(?(DEFINE)(?<arg>(?:[^()\[\],'"]++|'(?:\\.|[^'\\])*'|"(?:\\.|[^"\\])*"|\((?:(?&arg)|,)*\)|\[(?:(?&arg)|,)*\])++))~
REGEX;
				$assert( preg_match_all( $diagnostic_calls, $source, $calls ) > 0, 'selectable-set-loss-class-arguments' );
				foreach ( $calls['class'] as $argument ) {
					$is_literal = preg_match( $loss_literal, trim( $argument ), $literal );
					$assert( 1 === $is_literal, 'selectable-set-loss-class-is-literal', $argument );
					if ( $is_literal ) {
						$producer_classes[ $literal[2] ] = true;
					}
				}
				continue;
			}
			$assert( false, 'unhandled-blocks-engine-loss-class-write-' . $file->getFilename(), $expression );
		}
	}
}
$assert( count( $producer_classes ) > 1, 'blocks-engine-loss-class-inventory-is-not-empty' );
foreach ( array_keys( $producer_classes ) as $producer_class ) {
	if ( '' !== $producer_class ) {
		$assert(
			in_array( Static_Site_Importer_Diagnostic_Loss_Classes::canonicalize( $producer_class ), Static_Site_Importer_Diagnostic_Loss_Classes::classes(), true ),
			'blocks-engine-loss-class-' . $producer_class
		);
	}
}

// The current custom-element fallback names both fields. Also cover the
// missing_functional_content spelling on its own, in either field.
$content_loss_findings = array(
	'site-plan'                    => array(
		'code'       => 'wordpress_site_plan_content_lost',
		'loss_class' => 'content_loss',
	),
	'dropped-html'                 => array(
		'code'       => 'html_content_dropped',
		'loss_class' => 'content_loss',
	),
	'custom-element'               => array(
		'code'             => 'html_custom_element_runtime_unproven',
		'loss_class'       => 'unsupported_element_loss',
		'diagnostic_class' => 'missing_functional_content',
	),
	'custom-element-loss-class'    => array(
		'code'       => 'html_custom_element_runtime_unproven',
		'loss_class' => 'missing_functional_content',
	),
	'custom-element-diagnostic'    => array(
		'code'             => 'html_custom_element_runtime_unproven',
		'diagnostic_class' => 'missing_functional_content',
	),
);
$normalized_losses   = array();
foreach ( $content_loss_findings as $label => $finding ) {
	$normalized = Static_Site_Importer_Diagnostic_Normalizer::with_canonical_finding_fields( Static_Site_Importer_Diagnostic_Loss_Classes::apply( $finding ) );
	$assert( 'unsupported_loss' === $normalized['loss_class'], 'content-loss-class-' . $label );
	$assert( 'unacceptable_imported_output_defect' === $normalized['acceptability'], 'content-loss-acceptability-' . $label );
	$normalized_losses[] = $normalized;
}
$loss_summary = Static_Site_Importer_Diagnostic_Projection::import_report_summary( array( 'diagnostics' => $normalized_losses ), array() );
$assert( count( $content_loss_findings ) === $loss_summary['loss_count'], 'content-loss-total-is-unchanged' );
$assert( $loss_summary['loss_count'] === ( $loss_summary['loss_counts']['unsupported_loss'] ?? 0 ), 'content-loss-total-is-in-unsupported-bucket' );

/*
 * An unrecognized explicit loss_class is vocabulary drift, not an importer
 * bug. A row that the heuristic would otherwise call importer_materialization_bug
 * must not be re-bucketed that way just because the producer token is unknown.
 */
Static_Site_Importer_Diagnostic_Loss_Classes::reset_unmapped_loss_classes();
$unknown_row = array(
	'type'       => 'svg_materialization_failure',
	'loss_class' => 'totally_unknown_bucket',
);
$unknown = Static_Site_Importer_Diagnostic_Loss_Classes::classify_with_provenance( $unknown_row );
$assert(
	Static_Site_Importer_Diagnostic_Loss_Classes::UNRECOGNIZED_LOSS_CLASS === $unknown['class'] && Static_Site_Importer_Diagnostic_Loss_Classes::SOURCE_UNRECOGNIZED === $unknown['source'],
	'unknown-explicit-loss-class-is-not-reclassified',
	'got: ' . $unknown['class'] . ' via ' . $unknown['source']
);
$assert(
	array( 'totally_unknown_bucket' => 1 ) === Static_Site_Importer_Diagnostic_Loss_Classes::unmapped_loss_classes(),
	'unknown-explicit-loss-class-is-recorded-as-drift'
);
$unknown_counts = Static_Site_Importer_Diagnostic_Loss_Classes::counts( array( $unknown_row ) );
$assert( 1 === ( $unknown_counts['unrecognized_loss_class'] ?? 0 ), 'unknown-token-counts-under-unrecognized' );
$assert( 0 === ( $unknown_counts['importer_materialization_bug'] ?? -1 ), 'unknown-token-does-not-fabricate-importer-bug' );
$assert( 0 === ( $unknown_counts['native_conversion'] ?? -1 ), 'unknown-token-does-not-fall-through-to-native' );
Static_Site_Importer_Diagnostic_Loss_Classes::reset_unmapped_loss_classes();

/*
 * Compiler file-drop rows are the documented exception to both paths above.
 * The transformer's artifact normalizer reports each drop as a warning carrying
 * a producer code like `file_limit_exceeded`, but no remediation lane, so the
 * contract files it under generic review -- still an acceptable bucket, even
 * though the omitted files are gone. That misclassification is issue #1547. The
 * drift guard below pins the raw behavior so a change on either side surfaces
 * here.
 */
$raw_drop_rows = array(
	'file_limit_exceeded'      => array(
		'code'      => 'file_limit_exceeded',
		'severity'  => 'warning',
		'source'    => 'artifact_normalization',
		'context'   => array( 'declared_limit' => 500 ),
	),
	'artifact_file_too_large'  => array(
		'code'      => 'artifact_file_too_large',
		'severity'  => 'warning',
		'source'    => 'artifact_normalization',
		'context'   => array( 'file_size' => 10485761 ),
	),
	'artifact_total_too_large' => array(
		'code'      => 'artifact_total_too_large',
		'severity'  => 'warning',
		'source'    => 'artifact_normalization',
		'context'   => array( 'total_size' => 104857601 ),
	),
);

$expected_drop_types = array(
	'file_limit_exceeded'      => 'omitted_artifact_files',
	'artifact_file_too_large'  => 'omitted_artifact_file',
	'artifact_total_too_large' => 'omitted_artifact_file',
);

// Mapping the producer code onto the importer-owned type is deterministic.
foreach ( $raw_drop_rows as $code => $row ) {
	$assert(
		$expected_drop_types[ $code ] === Static_Site_Importer_Diagnostic_Loss_Classes::compiler_file_drop_type( $row ),
		'compiler-drop-maps-' . $code
	);
}
$assert(
	'' === Static_Site_Importer_Diagnostic_Loss_Classes::compiler_file_drop_type( array( 'code' => 'conversion_warning' ) ),
	'compiler-drop-ignores-unrelated-codes'
);

// Left un-rewritten, a drop row is a contract finding (it carries a `code`) and
// lands in an acceptable product bucket even though the omitted files are gone.
// Pinning that drift here is the point: if upstream ever reclassifies these
// codes itself, this test flags it and the rewrite below can be revisited.
foreach ( $raw_drop_rows as $code => $row ) {
	$class = Static_Site_Importer_Diagnostic_Loss_Classes::classify( $row );
	$assert(
		in_array( $class, array( 'native_conversion', 'editable_approximation', 'preserved_runtime_island' ), true ),
		'raw-drop-row-classifies-acceptable-' . $code,
		'got: ' . $class
	);
}

// After the rewrite the row carries the importer-owned identity everywhere:
// machine type, producer code preserved for diagnosis, explicit loss class, and
// a materialization status that matches reality (the files are not in the import).
foreach ( $raw_drop_rows as $code => $row ) {
	$reowned = Static_Site_Importer_Diagnostic_Loss_Classes::reown_compiler_file_drop( $row );
	$assert(
		$expected_drop_types[ $code ] === ( $reowned['type'] ?? '' ) && $expected_drop_types[ $code ] === ( $reowned['code'] ?? '' ) && $expected_drop_types[ $code ] === ( $reowned['diagnostic_code'] ?? '' ) && $expected_drop_types[ $code ] === ( $reowned['kind'] ?? '' ),
		'reowned-drop-uses-importer-type-' . $code
	);
	$assert(
		$code === ( $reowned['original_code'] ?? '' ) && $code === ( $reowned['reason_code'] ?? '' ),
		'reowned-drop-preserves-producer-code-' . $code
	);
	// Omitted files are an accepted, reported loss: the rest of the site imports.
	$assert(
		'omitted_unit' === ( $reowned['loss_class'] ?? '' ) && 'accepted_reported_loss' === ( $reowned['acceptability'] ?? '' ) && 'file' === ( $reowned['unit'] ?? '' ) && 'blocks-engine' === ( $reowned['owning_layer'] ?? '' ) && 'not_materialized' === ( $reowned['materialization_status'] ?? '' ),
		'reowned-drop-stamps-omitted-unit-' . $code
	);
	$provenance = Static_Site_Importer_Diagnostic_Loss_Classes::classify_with_provenance( $reowned );
	$assert(
		'omitted_unit' === $provenance['class'] && Static_Site_Importer_Diagnostic_Loss_Classes::SOURCE_CODE === $provenance['source'],
		'reowned-drop-classifies-by-code-' . $code,
		'got: ' . $provenance['class'] . ' via ' . $provenance['source']
	);
}

// Non-drop rows pass through the reown helper untouched.
$untouched = array( 'type' => 'content_loss_abort', 'code' => 'content_loss_abort' );
$assert(
	$untouched === Static_Site_Importer_Diagnostic_Loss_Classes::reown_compiler_file_drop( $untouched ),
	'reown-leaves-non-drop-rows-untouched'
);

/*
 * Contract path, driven by real transformer output.
 *
 * Rather than asserting against hand-built finding stubs, run the vendored
 * php-transformer over this repo's own HTML fixtures and classify every finding
 * it actually emits. This is what proves the cross-repo coupling holds: if
 * upstream renames a remediation lane, real findings start landing in
 * `unmapped_repair_buckets()` and this test fails.
 */
$contract_class = 'Automattic\\BlocksEngine\\PhpTransformer\\Contract\\ConversionFindingContract';
$transformer_class = 'Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer';

if ( class_exists( $contract_class ) && class_exists( $transformer_class ) ) {
	Static_Site_Importer_Diagnostic_Loss_Classes::reset_unmapped_repair_buckets();
	Static_Site_Importer_Diagnostic_Loss_Classes::reset_unmapped_loss_classes();

	$html_fixtures = glob( __DIR__ . '/fixtures/*/*.html' ) ?: array();
	sort( $html_fixtures );

	$findings_seen   = 0;
	$heuristic_leaks = array();
	$observed_classes = array();

	foreach ( $html_fixtures as $html_fixture ) {
		$html = file_get_contents( $html_fixture );
		if ( ! is_string( $html ) || '' === trim( $html ) ) {
			continue;
		}

		try {
			$result = ( new $transformer_class() )->transform( $html );
		} catch ( Throwable $e ) {
			continue;
		}

		foreach ( array_merge( $result->fallbacks, $result->diagnostics ) as $finding ) {
			if ( ! is_array( $finding ) || ! $contract_class::isFinding( $finding ) ) {
				continue;
			}

			++$findings_seen;
			$provenance = Static_Site_Importer_Diagnostic_Loss_Classes::classify_with_provenance( $finding );
			$observed_classes[ $provenance['class'] ] = true;

			if ( Static_Site_Importer_Diagnostic_Loss_Classes::SOURCE_HEURISTIC === $provenance['source'] ) {
				$heuristic_leaks[ $contract_class::findingCode( $finding ) ] = $provenance['repair_bucket'];
			}
		}
	}

	$assert( $findings_seen > 0, 'contract-fixtures-produced-findings', 'no transformer findings emitted from tests/fixtures' );

	// A transformer finding must never be classified by string matching.
	$assert(
		array() === $heuristic_leaks,
		'no-producer-finding-falls-to-heuristic',
		'codes leaking to heuristic: ' . wp_json_encode_fallback( $heuristic_leaks )
	);

	// Upstream drift guard: an unrecognized remediation lane fails here.
	$unmapped = Static_Site_Importer_Diagnostic_Loss_Classes::unmapped_repair_buckets();
	$assert(
		array() === $unmapped,
		'no-unmapped-contract-repair-buckets',
		'unmapped lanes: ' . wp_json_encode_fallback( $unmapped )
	);

	$unmapped_classes = Static_Site_Importer_Diagnostic_Loss_Classes::unmapped_loss_classes();
	$assert(
		array() === $unmapped_classes,
		'no-unmapped-producer-loss-classes',
		'unmapped classes: ' . wp_json_encode_fallback( $unmapped_classes )
	);

	// The corpus must exercise more than a single product bucket, otherwise the
	// mapping is not actually being discriminated by this test.
	$assert(
		count( $observed_classes ) > 1,
		'contract-corpus-spans-multiple-classes',
		'observed: ' . wp_json_encode_fallback( array_keys( $observed_classes ) )
	);
}

/**
 * Minimal JSON encoder so failure detail works without WordPress loaded.
 *
 * @param mixed $value Value to encode.
 * @return string
 */
function wp_json_encode_fallback( $value ): string {
	$encoded = json_encode( $value );

	return is_string( $encoded ) ? $encoded : '';
}

if ( $failures ) {
	fwrite( STDERR, implode( "\n", $failures ) . "\n" );
	exit( 1 );
}

echo 'OK: diagnostic loss classes smoke passed (' . $assertions . " assertions)\n";
