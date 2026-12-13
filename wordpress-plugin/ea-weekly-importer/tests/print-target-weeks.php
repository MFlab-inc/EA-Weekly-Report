<?php
/**
 * 自動取り込みの「確認する週」と「確認する時間帯」を、渡した時刻ごとに JSON で出す（test/wp-importer.test.js から呼び、
 * 週報の生成側の getTargetWeek と突き合わせる）。
 * 使い方: php tests/print-target-weeks.php 2026-12-11T15:00:00Z ...
 */
define( 'EAWI_STANDALONE', true );
require __DIR__ . '/../includes/class-eawi-auto-logic.php';
$out = array();
foreach ( array_slice( $argv, 1 ) as $ts ) {
	$now        = new DateTimeImmutable( $ts );
	$out[ $ts ] = array( 'week' => EAWI_Auto_Logic::target_week( $now ), 'in_window' => EAWI_Auto_Logic::in_window( $now ) );
}
echo json_encode( $out );
