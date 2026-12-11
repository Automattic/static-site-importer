<?php
/**
 * Verify plain-text fields at the provider and comment storage boundaries.
 *
 * @package StaticSiteImporter
 */

$mode = $argv[1] ?? '';
if ( '' === $mode ) {
	// These standalone harnesses define incompatible WordPress stubs.
	foreach ( array( 'woo', 'woo-fallback', 'comments', 'tec' ) as $seeder ) {
		passthru( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' ' . escapeshellarg( $seeder ), $status ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_passthru -- CLI smoke isolation.
		if ( 0 !== $status ) {
			exit( $status );
		}
	}
	echo "Seeder plain-text fields smoke passed.\n";
	return;
}

$tag = '<img src="fixture.png" alt="">';
if ( 'woo' === $mode || 'woo-fallback' === $mode ) {
	if ( 'woo' === $mode ) {
		/** Record which SKUs are passed through WooCommerce's text cleaner. */
		function wc_clean( string $text ): string {
			$GLOBALS['ssi_cleaned_skus'][] = $text;
			return sanitize_text_field( $text );
		}
	}
	require __DIR__ . '/smoke-woo-variable-product.php';
	foreach ( array( '', $tag ) as $suffix ) {
		$reset();
		$GLOBALS['ssi_cleaned_skus'] = array();
		$row['name'] = 'Shirt' . $suffix;
		$row['sku'] = 'SHIRT-1' . $suffix;
		$row['variants'][0]['sku'] = 'SHIRT-S' . $suffix;
		$report = Static_Site_Importer_Woo_Product_Seeder::seed( $validate( $row ), array( 'resolved_product_images' => $resolved ) );
		$assert( 1 === $report['counts']['created'], 'Product is seeded.', $report );
		$parent = $GLOBALS['saved_products'][ $report['products'][0]['id'] ];
		$variant = $GLOBALS['saved_products'][ $report['rollback']['created_variations'][0] ];
		$assert( 'Shirt' === $parent->data['set_name'], 'Product name is plain text.' );
		$assert( 'SHIRT-1' === $parent->data['set_sku'], 'Product SKU is plain text.' );
		$assert( 'SHIRT-S' === $variant->data['set_sku'], 'Variant SKU is plain text.' );
		$assert( 'Shirt' === $GLOBALS['products'][ $parent->data['set_image_id'] ]['post_title'], 'Attachment title is plain text.' );
		if ( 'woo' === $mode ) {
			$assert( array( $row['sku'], $row['variants'][0]['sku'], $row['variants'][1]['sku'] ) === $GLOBALS['ssi_cleaned_skus'], 'WooCommerce cleans parent and variant SKUs.' );
		}
	}
	$reset();
	$row['name'] = $tag;
	$report = Static_Site_Importer_Woo_Product_Seeder::seed( $validate( $row ) );
	$assert( 1 === $report['counts']['error'] && ! empty( $report['products'][0]['error'] ) && empty( $GLOBALS['products'] ), 'An empty cleaned product name prevents writes and records a diagnostic.', $report );
} elseif ( 'comments' === $mode ) {
	require __DIR__ . '/smoke-comment-entities.php';
	$entity = array( 'source_id' => 'plain-text-author' ) + $top;
	$author_ids = array();
	foreach ( array( 'Captured Author' . $tag => 'Captured Author', 'Updated Author' . $tag => 'Updated Author', 'Captured Author' => 'Captured Author' ) as $input => $expected ) {
		$entity['author_name'] = $input;
		$comment_plan['comment_entities'] = array( $entity );
		$comment_plan['plan_identity'] = \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan::planIdentity( $comment_plan );
		$receipt = Static_Site_Importer_Site_Plan_Persistence::materialize( $comment_plan, array( 'slug' => 'comment-entities', 'overwrite' => true ) );
		$assert( 'completed' === $receipt['status'], 'Comment materialization completes.' );
		$id = $receipt['applied']['comment_entities'][0]['comment_id'];
		$assert( $expected === $GLOBALS['ssi_comments'][ $id ]['comment_author'], 'Inserted and updated comment authors are plain text.' );
		$author_ids[] = $id;
	}
	$assert( 1 === count( array_unique( $author_ids ) ), 'Overwrite re-import updates the same comment.' );
} elseif ( 'tec' === $mode ) {
	require __DIR__ . '/smoke-tec-single-event-template.php';
	$event = $manifest['events'][0];
	$address = array( 'streetAddress' => '1 Main St', 'addressLocality' => 'Portland', 'addressRegion' => 'OR', 'postalCode' => '97201', 'addressCountry' => 'US' );
	foreach ( array( array( '', false ), array( $tag, false ), array( '', true ), array( $tag, true ) ) as list( $suffix, $structured ) ) {
		$event['name'] = 'Launch' . $suffix;
		$event['venue'] = array(
			'name'    => 'Hall' . $suffix,
			'address' => $structured ? array_map( static fn( string $part ): string => $part . $suffix, $address ) : $address['streetAddress'] . $suffix,
		);
		$report = Static_Site_Importer_TEC_Event_Seeder::seed( array( 'events' => array( $event ) ), $args );
		$assert( 1 === $report['counts']['created'], 'Event is seeded.' );
		$venue_id = $report['created_venues'][0];
		$assert( 'Launch' === get_post_field( 'post_title', $report['events'][0]['id'] ), 'Event title is plain text.' );
		$assert( 'Hall' === get_post_field( 'post_title', $venue_id ), 'Venue title is plain text.' );
		$fields = array( 'streetAddress' => 'Address' );
		if ( $structured ) {
			$fields += array( 'addressLocality' => 'City', 'addressRegion' => 'State', 'postalCode' => 'Zip', 'addressCountry' => 'Country' );
		}
		foreach ( $fields as $source => $field ) {
			$assert( $address[ $source ] === get_post_meta( $venue_id, '_Venue' . $field, true ), 'Venue ' . $field . ' is plain text.' );
		}
	}
	$event['name'] = $tag;
	$post_count = count( $GLOBALS['posts'] );
	$report = Static_Site_Importer_TEC_Event_Seeder::seed( array( 'events' => array( $event ) ), $args );
	$assert( 1 === $report['counts']['skipped'] && 'event_name_empty_after_sanitization' === $report['events'][0]['reason'] && $post_count === count( $GLOBALS['posts'] ), 'An empty cleaned event name prevents event and venue writes and records a diagnostic.' );
} else {
	throw new RuntimeException( 'Unknown seeder smoke mode.' );
}
