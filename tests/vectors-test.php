<?php
// php tests/vectors-test.php  : checks the plugin's allowlist against tests/vectors.json. No WordPress needed.
if ( ! function_exists( 'seo_ap_parse' ) ) {
	require __DIR__ . '/../seo-autopilot-connector/allowlist.php';
}
$v    = json_decode( isset( $SEO_AP_VECTORS ) ? $SEO_AP_VECTORS : file_get_contents( __DIR__ . '/vectors.json' ), true );
$fail = 0;
foreach ( $v['ok'] as $a ) {
	if ( null === seo_ap_parse( $a, $v['allowed_options'], $v['posts_table'] ) ) {
		$fail++;
		echo 'SHOULD ALLOW: ' . json_encode( $a ) . "\n";
	}
}
foreach ( $v['bad'] as $a ) {
	if ( null !== seo_ap_parse( $a, $v['allowed_options'], $v['posts_table'] ) ) {
		$fail++;
		echo 'SHOULD REFUSE: ' . json_encode( $a ) . "\n";
	}
}
echo $fail ? "FAILED $fail\n" : 'OK ' . count( $v['ok'] ) . ' allowed, ' . count( $v['bad'] ) . " refused\n";
exit( $fail ? 1 : 0 );
