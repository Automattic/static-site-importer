<?php
/**
 * Pins the digests the JSON hash callers have always produced.
 *
 * Expected values come from the per-token streams this class replaced, one per
 * caller's flags: canonical and source-order checkpoint hashes, site plan
 * hashes, and lifecycle artifact hashes.
 *
 * Run: php tests/smoke-json-hash.php
 *
 * @package StaticSiteImporter
 */

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
require dirname( __DIR__ ) . '/includes/class-static-site-importer-json-hash.php';

$values = array(
	'scalars'  => array( 1.0, -0.0, 2, 'a/b', "é\u{2028}", null, true, array() ),
	'unsorted' => array(
		'z' => 1.5,
		'a' => array(
			'y' => '/',
			'b' => array(
				2 => 'x',
				0 => 'y',
			),
		),
		10  => 'k',
		2   => 'j',
	),
	// Objects whose sorted keys read 0..n-1 still hash as objects.
	'flip'     => array(
		'flip' => array(
			1 => 'a',
			0 => 'b',
		),
		'deep' => array(
			array(
				2 => 1,
				1 => 2,
				0 => 3,
			),
		),
	),
	'large'    => array(
		'big'  => str_repeat( 'é/"', 600000 ),
		'list' => array_fill(
			0,
			3000,
			array(
				'b' => array(
					'd' => 1,
					'c' => 2.0,
				),
				'a' => 0.0,
			),
		),
	),
);

// Canonical checkpoint, source-order checkpoint, site plan, lifecycle artifact.
$expected = array(
	'scalars'  => array( '2528e475c5239fe01ab48a028da89cacfa6edff895526dcfda47060ccd3a2634', '2528e475c5239fe01ab48a028da89cacfa6edff895526dcfda47060ccd3a2634', '5a5949bb549f0f12fab208bf9485a94dc82c3504418e8c109df656e1baf28600', '0f680e265e4abade5f8fbac80291d5f3f07dc9a102d9ee8ff827dd88818ea623' ),
	'unsorted' => array( '031d328e32d52ba0e856b0a406ae711510f43705fe14d2dcc7c988b4c767cda0', '03a1b99112e7aba6a5c0c2dddeb0696f78df142c2dde3c45e63975c6aa388831', 'e309f40a2217692d4782ba5394d7a578de36693693e523e93f99965030ef31a2', '03a1b99112e7aba6a5c0c2dddeb0696f78df142c2dde3c45e63975c6aa388831' ),
	'flip'     => array( '27126aaa3523573f15f88f957b2e176e78c63e297cf9b37bec287ed71b372915', '106a09f18c5e2a9e3f8824d85eb6fe9ba57100eb10022f8d0e703444222a6b32', '106a09f18c5e2a9e3f8824d85eb6fe9ba57100eb10022f8d0e703444222a6b32', '106a09f18c5e2a9e3f8824d85eb6fe9ba57100eb10022f8d0e703444222a6b32' ),
	'large'    => array( '4844343694126b38c3e968856be74f6fe9d39b2e182feca38a7fa3940068573a', '9d647416c53b898c2589ef04937db94134b4dd0e6c04fec080f2c8b93940ed89', 'ee912cb9354dd84e6bab9c79d5fa3748175418987665dd26aa0b94c42b7d52f3', 'dabe834e65c902fd9454d9d02e1ea1f5a43dd8423a1b8ad8731a4309f840282c' ),
);

$failures = array();
foreach ( $values as $name => $value ) {
	$actual = array(
		Static_Site_Importer_Json_Hash::sha256( $value, JSON_PRESERVE_ZERO_FRACTION, true ),
		Static_Site_Importer_Json_Hash::sha256( $value, JSON_PRESERVE_ZERO_FRACTION ),
		Static_Site_Importer_Json_Hash::sha256( $value, JSON_UNESCAPED_SLASHES ),
		Static_Site_Importer_Json_Hash::sha256( $value ),
	);
	foreach ( $actual as $index => $digest ) {
		if ( $expected[ $name ][ $index ] !== $digest ) {
			$failures[] = "{$name}#{$index}: {$digest}";
		}
	}
}

if ( $failures ) {
	fwrite( STDERR, "FAIL: JSON hash digests changed:\n" . implode( "\n", $failures ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI harness writes to STDERR.
	exit( 1 );
}

echo "JSON hash smoke passed.\n";
