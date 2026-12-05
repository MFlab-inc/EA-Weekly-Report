<?php
/**
 * リポジトリにある全週の週報HTMLが、プラグインの確認（週ブロック1つ・安全確認・台帳との照合）を
 * 通ることを確かめる（test/wp-importer.test.js から呼ぶ）。
 * 使い方: php tests/check-all-weeks.php [リポジトリのルート]
 */
define( 'EAWI_STANDALONE', true );
require __DIR__ . '/../includes/class-eawi-splicer.php';
require __DIR__ . '/../includes/class-eawi-ledger.php';
$root    = isset( $argv[1] ) ? rtrim( $argv[1], '/' ) : realpath( __DIR__ . '/../../..' );
$checked = 0;
$failed  = 0;
foreach ( glob( "$root/data/ledger/*.json" ) as $lf ) {
	if ( ! preg_match( '/(\d{4})-(\d{2})-(\d{2})\.json$/', $lf, $m ) ) {
		continue;
	}
	$week = "$m[1]-$m[2]-$m[3]";
	$ymd  = "$m[1]$m[2]$m[3]";
	$hf   = "$root/output/ea-weekly-$ymd.html";
	if ( ! is_file( $hf ) ) {
		continue;
	}
	$checked++;
	$sum  = EAWI_Ledger::summarize( file_get_contents( $lf ), $week );
	$norm = EAWI_Splicer::normalize_incoming( file_get_contents( $hf ), $ymd );
	$err  = ! $sum['ok'] ? $sum['error'] : ( ! $norm['ok'] ? $norm['error'] : null );
	if ( null === $err ) {
		$safe = EAWI_Splicer::safety_check( $norm['block'] );
		$err  = true === $safe ? null : $safe;
	}
	if ( null === $err ) {
		$cross = EAWI_Ledger::cross_check( $sum, $norm['block'] );
		$err   = $cross['ok'] ? ( null === $cross['html_star3'] ? '印字が見つからない' : null ) : $cross['error'];
	}
	if ( null !== $err ) {
		$failed++;
		echo "NG $week: $err\n";
	}
}
echo "checked=$checked failed=$failed\n";
exit( $failed ? 1 : 0 );
