<?php
$metric_fallback = '12,000+';
$metric_fact     = array(
	'id'          => 'project-installs',
	'source'      => array(
		'schema'             => 'generic/external-metric-source/v1',
		'id'                 => 'wordpress.org.plugin-information',
		'intent'             => 'external_public_json',
		'request'            => array(
			'method'              => 'GET',
			'url_template'        => 'https://api.wordpress.org/plugins/info/1.2/',
			'query'               => array( 'action' => 'plugin_information' ),
			'query_variables'     => array( 'slug' ),
			'headers'             => array( 'Accept' => 'application/json' ),
			'response_media_type' => 'application/json',
			'max_response_bytes'  => 1048576,
			'timeout_seconds'     => 5,
		),
		'resource_variables' => array(
			'slug' => array(
				'location'           => 'query',
				'min_length'         => 1,
				'max_length'         => 100,
				'allowed_characters' => 'abcdefghijklmnopqrstuvwxyz0123456789-',
				'first_characters'   => 'abcdefghijklmnopqrstuvwxyz0123456789',
				'prohibited_values'  => array(),
			),
		),
		'resources'          => array( array( 'slug' => 'block-visibility' ) ),
		'freshness'          => array( 'max_age_seconds' => 3600 ),
	),
	'metric'      => 'active_installs',
	'extraction'  => array(
		'kind'       => 'json_pointer',
		'pointer'    => '/active_installs',
		'value_type' => 'nonnegative_integer',
	),
	'aggregation' => 'sum',
	'format'      => array(
		'locale'   => 'en-US',
		'grouping' => true,
		'prefix'   => '',
		'suffix'   => '+',
		'decimals' => 0,
	),
	'provenance'  => array(
		'kind'        => 'source_corroboration',
		'repository'  => 'ndiego/nickdiego.com',
		'revision'    => str_repeat( 'a', 40 ),
		'source_path' => 'src/components/wp-plugin-stat.tsx',
	),
	'fallback'    => array(
		'text' => $metric_fallback,
		'hash' => hash( 'sha256', $metric_fallback ),
	),
	'bindings'    => array(
		array(
			'schema'              => 'generic/block-binding/v1',
			'role'                => 'paragraph',
			'source_path'         => 'projects.html',
			'search_block_markup' => '<!-- wp:paragraph --><p>12,000+</p><!-- /wp:paragraph -->',
			'occurrence'          => 1,
			'leaf'                => array(
				'block'     => 'core/paragraph',
				'attribute' => 'content',
			),
		),
	),
);
return $metric_fact;
