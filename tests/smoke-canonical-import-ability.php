<?php
/** Canonical import ability contract coverage. */
require __DIR__ . '/fixtures/canonical-import-ability-harness.inc';
$assert_service = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
};
$assert_service( class_exists( Static_Site_Importer_Canonical_Import_Service::class ), 'canonical import service must load with direct Ability callers' );
$service_source = file_get_contents( ( new ReflectionClass( Static_Site_Importer_Canonical_Import_Service::class ) )->getFileName() );
$assert_service( is_string( $service_source ) && ! str_contains( $service_source, 'static_site_importer_ability_' ), 'canonical service must not depend on Ability-named helpers' );
$files = array(
	array(
		'path'    => 'website/index.html',
		'content' => '<h1>Files</h1>',
	),
);
$plan  = static_site_importer_ability_import(
	array(
		'operation' => 'plan',
		'source'    => array(
			'type' => 'html',
			'html' => '<h1>HTML</h1>',
		),
	)
);
if ( empty( $plan['success'] ) || 'blocks-engine/wordpress-site-plan/v2' !== ( $plan['plan']['schema'] ?? '' ) || 1 !== Static_Site_Importer_Compilation_Preparation::$compiled || 0 !== Static_Site_Importer_Theme_Generator::$applied ) {
	throw new RuntimeException( 'pasted HTML planning must compile exactly once without materializing' ); }
if ( 'normalizer_limit_warning' !== ( $plan['diagnostics'][1]['code'] ?? '' ) || 4096 <= strlen( (string) wp_json_encode( $plan ) ) ) {
	throw new RuntimeException( 'normal-sized compiler warning must remain visible in the bounded canonical plan result' ); }
Static_Site_Importer_Compilation_Preparation::$compiler_diagnostics = array();
for ( $index = 0; $index < 80; ++$index ) {
	Static_Site_Importer_Compilation_Preparation::$compiler_diagnostics[] = array(
		'code'     => 'compiler-' . $index,
		'severity' => 0 === $index % 7 ? 'error' : 'warning',
		'message'  => str_repeat( 'message-', 200 ),
		'context'  => array( 'nested' => array( 'again' => array( 'payload' => str_repeat( 'context-', 1000 ), 'extra' => array( 'discard' => true ) ) ) ),
	);
}
$compiler_duplicate = Static_Site_Importer_Compilation_Preparation::$compiler_diagnostics[ 79 ];
Static_Site_Importer_Compilation_Preparation::$compiler_diagnostics[] = $compiler_duplicate;
$adversarial_plan = static_site_importer_ability_import(
	array(
		'operation' => 'plan',
		'source'    => array( 'type' => 'html', 'html' => '<h1>Adversarial</h1>' ),
	)
);
$compiler_aggregate = $adversarial_plan['diagnostics'][1] ?? array();
$compiler_aggregate_context_json = json_encode( $compiler_aggregate['context'] ?? array() );
if ( 2 !== count( $adversarial_plan['diagnostics'] ?? array() ) || 'compiler_diagnostics_aggregated' !== ( $compiler_aggregate['code'] ?? '' ) || 81 !== ( $compiler_aggregate['context']['diagnostic_count'] ?? 0 ) || 12 !== ( $compiler_aggregate['context']['diagnostic_by_severity']['error'] ?? 0 ) || 69 !== ( $compiler_aggregate['context']['diagnostic_by_severity']['warning'] ?? 0 ) || 61 !== ( $compiler_aggregate['context']['code_occurrences_omitted'] ?? 0 ) || isset( $compiler_aggregate['context']['codes_omitted'] ) || 20 !== count( $compiler_aggregate['context']['diagnostic_by_code'] ?? array() ) || 76 !== ( $compiler_aggregate['context']['samples_omitted'] ?? -1 ) || ! is_string( $compiler_aggregate_context_json ) || 4096 < strlen( $compiler_aggregate_context_json ) ) {
	throw new RuntimeException( 'canonical plan must retain truthful compiler counts in one bounded aggregate' ); }
Static_Site_Importer_Compilation_Preparation::$compiler_diagnostics = array();
$service_plan = Static_Site_Importer_Canonical_Import_Service::import(
	array(
		'operation' => 'plan',
		'source'    => array(
			'type' => 'html',
			'html' => '<h1>HTML</h1>',
		),
	)
);
if ( $plan !== $service_plan || 3 !== Static_Site_Importer_Compilation_Preparation::$compiled ) {
	throw new RuntimeException( 'Ability and canonical service planning must have identical envelopes' ); }
$wrapper_error = static_site_importer_ability_error( 'canonical-wrapper', 'wrapper' );
$service_error = Static_Site_Importer_Canonical_Import_Service::error( 'canonical-wrapper', 'wrapper' );
if ( $wrapper_error !== $service_error ) {
	throw new RuntimeException( 'Ability helper wrappers must preserve canonical error envelopes' ); }
$files_plan = static_site_importer_ability_import(
	array(
		'operation' => 'plan',
		'source'    => array(
			'type'       => 'files',
			'entrypoint' => 'website/index.html',
			'files'      => $files,
		),
	)
);
if ( empty( $files_plan['success'] ) || $files !== ( $GLOBALS['ssi_runtime_sources'][3]['files'] ?? null ) ) {
	throw new RuntimeException( 'file sources must use the canonical source normalizer' ); }
$figma_plan = static_site_importer_ability_import(
	array(
		'operation'       => 'plan',
		'artifact_bundle' => array(
			'root'       => 'website',
			'entrypoint' => 'website/index.html',
			'files'      => array( array( 'path' => 'website/index.html', 'content' => '<h1>Figma</h1>' ) ),
		),
		'source'          => array( 'type' => 'figma' ),
	)
);
if ( empty( $figma_plan['success'] ) || 'figma' !== ( $figma_plan['source']['type'] ?? '' ) || 'website/index.html' !== ( Static_Site_Importer_Compilation_Preparation::$last_artifact['entrypoint'] ?? '' ) ) {
	throw new RuntimeException( 'Figma sources must normalize and plan through the canonical import service' ); }
$rejected_staged_figma = static_site_importer_ability_import(
	array(
		'operation' => 'plan',
		'source'    => array(
			'type'       => 'figma',
			'figma_file' => array( 'name' => 'design.fig', 'staged_path' => '/tmp/caller-path.fig' ),
		),
	)
);
if ( 'static_site_importer_staged_figma_forbidden' !== ( $rejected_staged_figma['error']['code'] ?? '' ) ) {
	throw new RuntimeException( 'direct staged Figma paths must be rejected before source normalization' ); }
$portable_html = '<h1>Portable</h1>';
$portable_css  = 'h1{color:green}';
$portable_manifest = json_encode(
	array(
		'schema'     => Static_Site_Importer_Portable_Source_Manifest::SCHEMA,
		'root'       => 'website',
		'entrypoint' => 'index.html',
		'files'      => array(
			array( 'path' => 'index.html', 'sha256' => hash( 'sha256', $portable_html ) ),
			array( 'path' => 'css/site.css', 'sha256' => hash( 'sha256', $portable_css ) ),
		),
	)
);
$portable_plan = static_site_importer_ability_import(
	array(
		'operation' => 'plan',
		'source'    => array(
			'type'  => 'files',
			'files' => array(
				array( 'path' => Static_Site_Importer_Portable_Source_Manifest::FILENAME, 'content' => $portable_manifest ),
				array( 'path' => 'website/index.html', 'content' => $portable_html ),
				array( 'path' => 'website/css/site.css', 'content' => $portable_css ),
				array( 'path' => 'fixture.json', 'content' => '{}' ),
			),
		),
	)
);
if ( empty( $portable_plan['success'] ) || 'index.html' !== ( Static_Site_Importer_Compilation_Preparation::$last_artifact['entrypoint'] ?? '' ) || array( 'index.html', 'css/site.css' ) !== array_column( Static_Site_Importer_Compilation_Preparation::$last_artifact['files'] ?? array(), 'path' ) ) {
	throw new RuntimeException( 'canonical imports must project portable source manifests before compilation' ); }
$rejected = static_site_importer_ability_import(
	array(
		'operation' => 'plan',
		'source'    => array(
			'type' => 'zip',
			'ref'  => '/tmp/caller-path.zip',
		),
	)
);
if ( 'static_site_importer_source_reference_unresolved' !== ( $rejected['error']['code'] ?? '' ) ) {
	throw new RuntimeException( 'caller paths must not be accepted without an opaque reference resolver' ); }
$rejected_staged_path = static_site_importer_ability_import(
	array(
		'operation' => 'plan',
		'source'    => array(
			'type' => 'zip',
			'zip'  => array( 'name' => 'website.zip', 'staged_path' => '/tmp/caller-path.zip' ),
		),
	)
);
if ( 'static_site_importer_staged_archive_forbidden' !== ( $rejected_staged_path['error']['code'] ?? '' ) ) {
	throw new RuntimeException( 'direct staged archive paths must be rejected before source normalization' ); }
$GLOBALS['ssi_filters']['static_site_importer_resolve_source_reference'] = static function ( $value, $reference, $type ) {
	return 'opaque-zip-1' === $reference && 'zip' === $type ? array(
		'source'     => array(
			'zip' => array(
				'name'           => 'website.zip',
				'content_base64' => 'UEs=',
			),
		),
		'provenance' => array( 'owner' => 'server' ),
	) : $value;
};
$zip = static_site_importer_ability_import(
	array(
		'operation' => 'plan',
		'source'    => array(
			'type' => 'zip',
			'ref'  => 'opaque-zip-1',
		),
	)
);
if ( empty( $zip['success'] ) || 'server' !== ( $zip['source']['provenance']['owner'] ?? '' ) ) {
	throw new RuntimeException( 'opaque references must resolve the declared source type' ); }
$reference_reader = new class() {
	public function read( array $reference ): string {
		return '<h1>Referenced</h1>'; }
};
$GLOBALS['ssi_filters']['static_site_importer_resolve_source_reference'] = static function ( $value, $reference, $type ) use ( $reference_reader ) {
	return 'opaque-files-1' === $reference && 'files' === $type ? array(
		'source'         => array(
			'metadata' => array(
				'compiler_limits' => array(
					'max_files'       => 501,
					'max_file_bytes'  => 10485760,
					'max_total_bytes' => 335544320,
				),
			),
			'files' => array(
				array(
					'path'              => 'website/index.html',
					'payload_reference' => array(
						'schema' => 'blocks-engine/payload-reference/v1',
						'id'     => 'request-bundle-file:index.html',
						'bytes'  => 19,
						'sha256' => hash( 'sha256', '<h1>Referenced</h1>' ),
					),
				),
			),
		),
		'payload_reader' => $reference_reader,
	) : $value;
};
$referenced_files = static_site_importer_ability_import(
	array(
		'operation' => 'plan',
		'source'    => array( 'type' => 'files', 'ref' => 'opaque-files-1' ),
	)
);
if ( empty( $referenced_files['success'] ) || $reference_reader !== ( Static_Site_Importer_Compilation_Preparation::$last_args['_static_site_importer_payload_reader'] ?? null ) || 501 !== ( Static_Site_Importer_Compilation_Preparation::$last_artifact['compiler_limits']['max_files'] ?? null ) ) {
	throw new RuntimeException( 'opaque file references must preserve their server-owned payload reader and compiler limits through normalization' ); }
$GLOBALS['ssi_filters']['static_site_importer_resolve_source_reference'] = static function ( $value, $reference, $type ) {
	return 'staged-zip-1' === $reference && 'zip' === $type ? array(
		'source'     => array(
			'zip' => array(
				'name'        => 'website.zip',
				'staged_path' => '/srv/private/website.zip',
			),
		),
		'provenance' => array( 'owner' => 'server' ),
	) : $value;
};
$staged_zip = static_site_importer_ability_import(
	array(
		'operation' => 'plan',
		'source'    => array(
			'type' => 'zip',
			'ref'  => 'staged-zip-1',
		),
	)
);
if ( empty( $staged_zip['success'] ) || '/srv/private/website.zip' !== ( $GLOBALS['ssi_staged_archives'][0]['staged_path'] ?? '' ) || isset( $GLOBALS['ssi_runtime_sources'][ array_key_last( $GLOBALS['ssi_runtime_sources'] ) ]['archive'] ) ) {
	throw new RuntimeException( 'resolved staged archives must normalize through files without inline archive bytes' ); }
if ( static_site_importer_staged_archive_compiler_limits() !== ( Static_Site_Importer_Compilation_Preparation::$last_artifact['compiler_limits'] ?? null ) ) {
	throw new RuntimeException( 'staged ZIP artifacts must declare the compiler contract their payload references were verified against' ); }
$GLOBALS['ssi_filters']['static_site_importer_resolve_source_reference'] = static function ( $value, $reference, $type ) {
	return 'staged-mixed-zip' === $reference && 'zip' === $type ? array(
		'source' => array(
			'zip' => array(
				'name'        => 'mixed.zip',
				'staged_path' => '/srv/private/mixed.zip',
			),
		),
	) : $value;
};
$mixed_staged_zip = static_site_importer_ability_import(
	array(
		'operation' => 'plan',
		'source'    => array(
			'type' => 'zip',
			'ref'  => 'staged-mixed-zip',
		),
	)
);
if ( empty( $mixed_staged_zip['success'] ) || 'website/assets/style.php' !== ( Static_Site_Importer_Compilation_Preparation::$last_args['source_metadata']['intake_findings'][0]['source_path'] ?? '' ) ) {
	throw new RuntimeException( 'a staged ZIP whose intake skipped a non-static asset must import and carry the finding into the import args' ); }
$GLOBALS['ssi_filters']['static_site_importer_resolve_source_reference'] = static function ( $value, $reference, $type ) {
	return 'staged-zip-2' === $reference && 'zip' === $type ? array(
		'source' => array(
			'metadata' => array( 'compiler_limits' => array( 'max_files' => 7 ) ),
			'zip'      => array(
				'name'        => 'website.zip',
				'staged_path' => '/srv/private/website.zip',
			),
		),
	) : $value;
};
$declared_staged_zip = static_site_importer_ability_import(
	array(
		'operation' => 'plan',
		'source'    => array(
			'type' => 'zip',
			'ref'  => 'staged-zip-2',
		),
	)
);
if ( empty( $declared_staged_zip['success'] ) || array( 'max_files' => 7 ) !== ( Static_Site_Importer_Compilation_Preparation::$last_artifact['compiler_limits'] ?? null ) ) {
	throw new RuntimeException( 'a resolver that declares its own compiler contract must keep it' ); }
$GLOBALS['ssi_filters']['static_site_importer_resolve_source_reference'] = static function ( $value, $reference, $type ) {
	return 'staged-zip-1' === $reference && 'zip' === $type ? array(
		'source'     => array(
			'zip' => array(
				'name'        => 'website.zip',
				'staged_path' => '/srv/private/website.zip',
			),
		),
		'provenance' => array( 'owner' => 'server' ),
	) : $value;
};
$approved_staged_zip = static_site_importer_ability_import(
	array(
		'operation' => 'apply',
		'plan'      => $plan,
		'source'    => array( 'type' => 'zip', 'ref' => 'staged-zip-1' ),
	)
);
if ( empty( $approved_staged_zip['success'] ) || '/srv/private/website.zip' !== ( $GLOBALS['ssi_staged_reader_archives'][0]['staged_path'] ?? '' ) || ! is_object( Static_Site_Importer_Site_Plan_Persistence::$plans[0]['args']['_static_site_importer_payload_reader'] ?? null ) ) {
	throw new RuntimeException( 'approved staged ZIP plans must reacquire a transient payload reader through the opaque resolver' ); }
$url = static_site_importer_ability_import(
	array(
		'operation' => 'plan',
		'source'    => array(
			'type' => 'url',
			'url'  => 'https://example.com/',
		),
	)
);
if ( empty( $url['success'] ) || 'blocks-engine/wordpress-site-plan/v2' !== ( $url['plan']['schema'] ?? '' ) ) {
	throw new RuntimeException( 'URL sources must produce a canonical plan' ); }
$apply = static_site_importer_ability_import(
	array(
		'source' => array(
			'type'       => 'files',
			'entrypoint' => 'website/index.html',
			'files'      => $files,
		),
	)
);
if ( empty( $apply['success'] ) || 1 !== Static_Site_Importer_Theme_Generator::$applied ) {
	throw new RuntimeException( 'apply must delegate to the canonical materializer path' ); }
$resumed = static_site_importer_ability_import(
	array(
		'runtime_lifecycle_phase'      => 'resume',
		'runtime_lifecycle_request_id' => 'prepared-request',
		'source'                       => array(
			'type'       => 'files',
			'import_id'  => str_repeat( 'a', 64 ),
		),
	)
);
if ( empty( $resumed['success'] ) || 'resume' !== ( Static_Site_Importer_Theme_Generator::$last_args['runtime_lifecycle_phase'] ?? '' ) || 'prepared-request' !== ( Static_Site_Importer_Theme_Generator::$last_args['runtime_lifecycle_request_id'] ?? '' ) || '00000000-0000-4000-8000-000000000001' !== ( Static_Site_Importer_Theme_Generator::$last_args['runtime_lifecycle_invocation_id'] ?? '' ) ) {
	throw new RuntimeException( 'canonical imports must preserve the lifecycle handoff while assigning a server-owned invocation identity' ); }
$approved       = $plan['plan'];
$approved_apply = static_site_importer_ability_import(
	array(
		'operation' => 'apply',
		'plan'      => $plan,
		'slug'      => 'approved-plan',
	)
);
if ( empty( $approved_apply['success'] ) || $approved !== ( Static_Site_Importer_Site_Plan_Persistence::$plans[1]['plan'] ?? null ) || 2 !== Static_Site_Importer_Theme_Generator::$applied ) {
	throw new RuntimeException( 'approved plan apply must delegate the exact plan without recompiling' ); }
$classic_plan  = static_site_importer_ability_import(
	array(
		'operation'             => 'plan',
		'theme_materialization' => 'classic',
		'source'                => array(
			'type'       => 'files',
			'entrypoint' => 'website/index.html',
			'files'      => $files,
		),
	)
);
$classic_apply = static_site_importer_ability_import(
	array(
		'operation' => 'apply',
		'plan'      => $classic_plan,
	)
);
if ( empty( $classic_plan['classic_materialization']['artifact_hash'] ) || empty( $classic_plan['classic_materialization']['projection_hash'] ) || empty( $classic_apply['success'] ) || 3 !== Static_Site_Importer_Theme_Generator::$applied ) {
	throw new RuntimeException( 'classic plan apply must verify its immutable artifact/projection bundle and use the full artifact materialization lifecycle' ); }
Static_Site_Importer_Theme_Generator::$drift = true;
$writes_before_drift                         = Static_Site_Importer_Theme_Generator::$applied;
$drift                                       = static_site_importer_ability_import(
	array(
		'operation' => 'apply',
		'plan'      => $classic_plan,
	)
);
if ( 'static_site_importer_approved_classic_plan_changed' !== ( $drift['error']['code'] ?? '' ) || $writes_before_drift !== Static_Site_Importer_Theme_Generator::$applied ) {
	throw new RuntimeException( 'compiler drift rejects the approved classic plan before materialization writes or entity lifecycle work' ); }
Static_Site_Importer_URL_Import_Runtime::$summary = array( 'fail_import' => true, 'failure_reasons' => array( 'form_submission_setup_required' ) );
$choice_url = Static_Site_Importer_Canonical_Import_Service::import_url_operation( array( 'operation' => 'apply' ), array( 'url' => 'https://example.com/' ) );
$assert_service( true === $choice_url['success'] && ! isset( $choice_url['error'] ), 'URL completion succeeds with a missing form handler finding' );
$choice_diagnostics = array( array(
	'type'                  => 'unsupported_html_fallback',
	'code'                  => 'preserved_runtime_island',
	'loss_class'            => 'runtime_island_preserved',
	'acceptability'         => 'acceptable_preservation',
	'kind'                  => 'form',
	'form_intent'           => 'choice_submission',
	'source_path'           => 'question.html',
	'selector'              => 'main > form:nth-of-type(1)',
	'preservation_strategy' => 'fallback_metadata_with_readable_blocks',
	'runtime_requirement'   => 'server_or_client_form_handler',
) );
$plan_fixture = static function ( array $diagnostics ): array {
	Static_Site_Importer_Compilation_Preparation::$plan_diagnostics = $diagnostics;
	return static_site_importer_ability_import( array( 'operation' => 'plan', 'source' => array( 'type' => 'html', 'html' => '<h1>Choices</h1>' ) ) );
};
$choice_plan = $plan_fixture( $choice_diagnostics );
Static_Site_Importer_Site_Plan_Persistence::$completed = array( 'pages' => array( 'question.html' => 42 ) );
foreach ( array( array(), array( 'fail_on_quality' => false, 'max_fallbacks' => 100 ) ) as $options ) {
	$GLOBALS['ssi_actions'] = array();
	$choice_apply = static_site_importer_ability_import( $options + array( 'operation' => 'apply', 'plan' => $choice_plan ) );
	if ( true !== $choice_apply['success'] || isset( $choice_apply['error'] ) || 1 !== ( $choice_apply['result']['quality']['choice_submission_form_count'] ?? null ) || ! empty( $choice_apply['result']['import_validation_result']['fail_import'] ) || 'completed' !== ( $choice_apply['result']['import_report_summary']['status'] ?? '' ) ) {
		throw new RuntimeException( 'approved block plans complete successfully while reporting submission setup' );
	}
	if ( $choice_plan['plan'] !== $choice_apply['plan'] || 42 !== ( $choice_apply['result']['completed']['pages']['question.html'] ?? null ) || in_array( 'static_site_importer_import_completed', $GLOBALS['ssi_actions'], true ) ) {
		throw new RuntimeException( 'approved-plan response retains the plan and imported pages' );
	}
}
$choice_diagnostics[0]['form_intent'] = 'preference';
$preference_plan = $plan_fixture( $choice_diagnostics );
$preference_apply = static_site_importer_ability_import( array( 'operation' => 'apply', 'plan' => $preference_plan ) );
if ( empty( $preference_apply['success'] ) || 0 !== $preference_apply['result']['quality']['choice_submission_form_count'] || in_array( 'static_site_importer_import_completed', $GLOBALS['ssi_actions'], true ) ) {
	throw new RuntimeException( 'non-submitting preferences must retain successful approved-plan behavior' );
}
Static_Site_Importer_Site_Plan_Persistence::$completed['runtime_declarations']['entity_bindings'] = array( array(
	'status' => 'completed', 'source_path' => 'question.html', 'superseded_runtime_selectors' => array( 'main > form:nth-of-type(1)' ),
) );
$resolved_apply = static_site_importer_ability_import( array( 'operation' => 'apply', 'plan' => $choice_plan ) );
if ( empty( $resolved_apply['success'] ) || 0 !== $resolved_apply['result']['quality']['choice_submission_form_count'] ) {
	throw new RuntimeException( 'completed replacement bindings must supersede the original form warning' );
}
Static_Site_Importer_Site_Plan_Persistence::$status = 'failed';
$failed_apply = static_site_importer_ability_import( array( 'operation' => 'apply', 'plan' => $plan ) );
if ( false !== $failed_apply['success'] || 'static_site_importer_materialization_failed' !== $failed_apply['error']['code'] ) {
	throw new RuntimeException( 'materialization failures must preserve their original error' );
}
Static_Site_Importer_Theme_Generator::$drift = false;
Static_Site_Importer_Theme_Generator::$quality = array( 'pass' => false, 'fail_import' => true, 'failure_reasons' => array( 'form_submission_setup_required' ), 'choice_submission_form_count' => 1 );
$GLOBALS['ssi_actions'] = array();
$classic_choice_apply = static_site_importer_ability_import( array( 'operation' => 'apply', 'plan' => $classic_plan ) );
if ( true !== $classic_choice_apply['success'] || isset( $classic_choice_apply['error'] ) || $classic_plan['plan']['plan_identity'] !== $classic_choice_apply['applied_plan_identity'] ) {
	throw new RuntimeException( 'approved classic plans preserve identity and succeed with setup findings' );
}
echo "Canonical import ability smoke passed.\n";
