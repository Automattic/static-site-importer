<?php
/**
 * External Metrics runtime adapter (not copied into generated packages).
 *
 * @package StaticSiteImporter
 */

defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__, 2 ) . '/class-static-site-importer-external-metric-runtime.php';

final class Static_Site_Importer_External_Metrics_Runtime_Adapter {
	/** Describe the provider adapter. */
	public static function adapter(): array {
		return array(
			'id'                       => 'generic_external_metrics',
			'entity_type'              => 'external_metric',
			'entity_collection'        => Static_Site_Importer_External_Metric_Runtime::COLLECTION,
			'capability'               => Static_Site_Importer_External_Metric_Runtime::COLLECTION,
			'provider'                 => 'external_source',
			'label'                    => 'External metrics',
			'report_key'               => 'external_metrics',
			'runtime'                  => array(
				'class'     => Static_Site_Importer_External_Metric_Runtime::class,
				'phase'     => 'companion_only',
				'companion' => array(
					'feature'     => 'external_metrics',
					'payload_key' => 'external_metrics',
					'order'       => 40,
					'file_order'  => 25,
					'files'       => array(
						'includes/external-metric-runtime.php' => array(
							'source'   => dirname( __DIR__, 2 ) . '/class-static-site-importer-external-metric-runtime.php',
							'classes'  => array(
								Static_Site_Importer_External_Metric_Runtime::class => '_External_Metric_Runtime',
								Static_Site_Importer_URL_Fetcher::class => '_External_Metric_Runtime_URL_Fetcher',
							),
							'register' => '_External_Metric_Runtime',
							'config'   => 'external_metrics',
						),
						'includes/ip-classifier.php' => array(
							'source'  => dirname( __DIR__, 2 ) . '/class-static-site-importer-ip-classifier.php',
							'classes' => array( Static_Site_Importer_IP_Classifier::class => '_IP_Classifier' ),
						),
						'includes/class-static-site-importer-url-fetcher.php' => array(
							'source'        => dirname( __DIR__, 2 ) . '/class-static-site-importer-url-fetcher.php',
							'classes'       => array(
								Static_Site_Importer_URL_Fetcher::class => '_External_Metric_Runtime_URL_Fetcher',
								Static_Site_Importer_URL_Fetcher_Native_Handle::class => '_External_Metric_Runtime_URL_Fetcher_Native_Handle',
								Static_Site_Importer_IP_Classifier::class => '_IP_Classifier',
							),
							'include_paths' => array( "'/class-static-site-importer-ip-classifier.php'" => "'/ip-classifier.php'" ),
						),
						'includes/class-static-site-importer-url-fetcher-native-handle.php' => array(
							'source'  => dirname( __DIR__, 2 ) . '/class-static-site-importer-url-fetcher-native-handle.php',
							'classes' => array( Static_Site_Importer_URL_Fetcher_Native_Handle::class => '_External_Metric_Runtime_URL_Fetcher_Native_Handle' ),
						),
						'editor/external-metric-controls.js' => array(
							'content' => array( self::class, 'editor_script' ),
							'enqueue' => array( self::class, 'editor_enqueue' ),
						),
					),
				),
			),
			'validator'                => array( Static_Site_Importer_External_Metric_Runtime::class, 'validate_manifest' ),
			'materializer'             => array( Static_Site_Importer_External_Metric_Runtime::class, 'materialize' ),
			'rollback_callback'        => array( Static_Site_Importer_External_Metric_Runtime::class, 'rollback' ),
			'binding_callback'         => array( Static_Site_Importer_External_Metric_Runtime::class, 'binding_markup' ),
			'classic_binding_callback' => array( Static_Site_Importer_External_Metric_Runtime::class, 'classic_binding' ),
		);
	}

	/** Editor-side refresh and detach controls for native paragraph/heading bindings. */
	public static function editor_script(): string {
		return <<<'JS'
( function( wp ) {
	if ( ! wp || ! wp.hooks || ! wp.element || ! wp.components || ! wp.element.useState ) { return; }
	var el = wp.element.createElement;
	wp.hooks.addFilter( 'editor.BlockEdit', 'ssi/external-metric-controls', function( BlockEdit ) {
		return function( props ) {
			var statePair = wp.element.useState( null );
			var refreshState = statePair[0];
			var setRefreshState = statePair[1];
			var attrs = props && props.attributes ? props.attributes : {};
			var binding = attrs.metadata && attrs.metadata.bindings && attrs.metadata.bindings.content;
			if ( ! binding || binding.source !== 'ssi/external-metric' || ! binding.args || ! binding.args.metric_id ) { return el( BlockEdit, props ); }
			var id = String( binding.args.metric_id );
			var config = ( window.ssiExternalMetricConfig || [] ).filter( function( item ) { return item && item.id === id; } )[0] || {};
			function textAsRichText( value ) {
				var node = document.createElement( 'span' );
				node.textContent = value;
				return node.innerHTML;
			}
			function detach() {
				var metadata = Object.assign( {}, attrs.metadata || {} );
				var bindings = Object.assign( {}, metadata.bindings || {} );
				delete bindings.content;
				var hasRefreshedValue = refreshState && typeof refreshState.value === 'string';
				var content = hasRefreshedValue ? textAsRichText( refreshState.value ) : ( typeof attrs.content === 'string' ? attrs.content : '' );
				var nextAttributes = { content: content };
				if ( Object.keys( bindings ).length ) {
					metadata.bindings = bindings;
					nextAttributes.metadata = metadata;
				} else {
					delete metadata.bindings;
					nextAttributes.metadata = Object.keys( metadata ).length ? metadata : {};
				}
				props.setAttributes( nextAttributes );
			}
			function refresh() {
				if ( ! wp.apiFetch ) { return; }
				setRefreshState( { loading: true, status: 'loading', value: null, receipt: null, message: 'Refreshing the configured external source…' } );
				return wp.apiFetch( { path: '/ssi/v1/external-metrics/' + encodeURIComponent( id ) + '/refresh', method: 'POST' } ).then( function( response ) {
					var receipt = response && response.receipt ? response.receipt : {};
					setRefreshState( {
						loading: false,
						status: receipt.status || response.status || 'unresolved',
						value: typeof response.value === 'string' ? response.value : null,
						receipt: receipt,
						message: response.message || 'The metric refresh returned without freshness details.',
					} );
					return response;
				} ).catch( function( error ) {
					var data = error && error.data ? error.data : {};
					var receipt = data.receipt || {};
					setRefreshState( {
						loading: false,
						status: receipt.status || data.freshness || 'unresolved',
						value: typeof data.value === 'string' ? data.value : null,
						receipt: receipt,
						message: data.message || ( error && error.message ) || 'No current or captured value is available.',
					} );
					return null;
				} );
			}
			return el( wp.element.Fragment, null,
				el( wp.blockEditor.InspectorControls, null,
					el( wp.components.PanelBody, { title: 'External metric', initialOpen: false },
						el( 'p', null, 'Source: ' + ( config.source && config.source.id ? config.source.id : 'configured source' ) + ' · Metric: ' + config.metric ),
						refreshState && refreshState.loading ? el( 'p', { role: 'status' }, refreshState.message ) : null,
						refreshState && ! refreshState.loading ? el( 'p', { role: 'status' }, null !== refreshState.value ? 'Current value: ' + refreshState.value + ' · Freshness: ' + refreshState.status : 'Value unavailable · Freshness: ' + refreshState.status ) : null,
						refreshState && ! refreshState.loading ? el( 'p', { className: 'description' }, refreshState.message ) : null,
						refreshState && refreshState.receipt && refreshState.receipt.fetched_at ? el( 'p', { className: 'description' }, 'Fetched at: ' + refreshState.receipt.fetched_at ) : null,
						el( wp.components.Button, { variant: 'secondary', onClick: refresh, disabled: !! ( refreshState && refreshState.loading ) }, 'Refresh value' ),
						el( wp.components.Button, { variant: 'tertiary', isDestructive: true, onClick: detach }, 'Detach to static text' )
					)
				),
				el( BlockEdit, props )
			);
		};
	} );
} )( window.wp );
JS;
	}

	/**
	 * Emit the editor enqueue code for the metric controls.
	 *
	 * @param string $fn_prefix Generated function prefix.
	 * @return list<string>
	 */
	public static function editor_enqueue( string $fn_prefix ): array {
		$lines   = array();
		$lines[] = sprintf( "\tif ( ! empty( %s_config()['external_metrics'] ) ) {", $fn_prefix );
		$lines[] = sprintf( "\t\twp_enqueue_script( 'ssi-external-metric-controls', %s_asset_uri() . 'editor/external-metric-controls.js', array( 'wp-api-fetch', 'wp-block-editor', 'wp-element', 'wp-components', 'wp-hooks' ), '1', true );", $fn_prefix );
		$lines[] = sprintf( "\t\tif ( function_exists( 'wp_add_inline_script' ) ) { wp_add_inline_script( 'ssi-external-metric-controls', 'window.ssiExternalMetricConfig = ' . wp_json_encode( %s_config()['external_metrics'] ), 'before' ); }", $fn_prefix );
		$lines[] = "\t}";
		return $lines;
	}
}
