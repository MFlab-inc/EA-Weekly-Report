<?php
/**
 * 台帳ファイル群の要約（PHP版）をJSONで出力する（test/wp-importer.test.js がJS版と照合する）。
 * 使い方: php tests/print-ledger-summaries.php <ledger.json> [...]
 */
define( 'EAWI_STANDALONE', true );
require __DIR__ . '/../includes/class-eawi-ledger.php';
$out = array();
foreach ( array_slice( $argv, 1 ) as $p ) {
	preg_match( '/(\d{4}-\d{2}-\d{2})\.json$/', $p, $m );
	$out[ basename( $p ) ] = EAWI_Ledger::summarize( file_get_contents( $p ), $m[1] );
}
echo json_encode( $out );
