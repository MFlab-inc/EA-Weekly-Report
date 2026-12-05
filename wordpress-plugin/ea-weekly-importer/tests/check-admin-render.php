<?php
/**
 * 管理画面の確認画面（render_summary）と結果画面（handle_execute の表示）を、主な分岐すべてについて
 * PHPの全警告を出す設定（E_ALL）で描画し、警告・注意が0件であることを確かめる（WordPress不要）。
 * WordPress の関数は、描画に必要な最小限の代わりを用意する。test/wp-importer.test.js から呼ぶ。
 * 使い方: php tests/check-admin-render.php [プラグインのフォルダ]
 */
error_reporting( E_ALL );
$GLOBALS['warn'] = array();
set_error_handler( function ( $no, $str, $file, $line ) { $GLOBALS['warn'][] = basename( $file ) . ":$line $str"; return true; } );
define( 'ABSPATH', '/x/' );
define( 'EAWI_GROUP_TERM_SLUG', 'indi-state' );
define( 'EAWI_RAW_BASE', 'https://raw.githubusercontent.com/MFlab-inc/EA-Weekly-Report/main/' );
function esc_html( $s ) { return htmlspecialchars( (string) $s ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s ); }
function esc_url( $s ) { return (string) $s; }
function esc_html__( $s ) { return $s; }
function admin_url( $p = '' ) { return '/wp-admin/' . $p; }
function get_userdata( $id ) { return (object) array( 'display_name' => 'user' . $id ); }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function current_user_can( $c ) { return true; }
function wp_unslash( $v ) { return $v; }
function sanitize_key( $v ) { return is_string( $v ) ? strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', $v ) ) : ''; }
function check_admin_referer( $a ) { return true; }
function get_transient( $k ) { return $GLOBALS['tr'][ $k ] ?? false; }
function delete_transient( $k ) { $had = isset( $GLOBALS['tr'][ $k ] ); unset( $GLOBALS['tr'][ $k ] ); return $had; }
function get_current_user_id() { return 1; }
function get_post( $id ) { return (object) array( 'ID' => $id, 'post_title' => 'T', 'post_status' => 'private' ); }
function get_edit_post_link( $id, $c = '' ) { return '/edit/' . $id; }
function get_permalink( $p ) { return '/p/' . $p->ID; }
class EAWI_Importer {
	const MODE_AUTO = 'auto'; const MODE_TEST_EXISTING = 'test_existing'; const MODE_TEST_CREATE = 'test_create';
	public static $res;
	public static function execute( $p, $s ) { return self::$res; }
}
class EAWI_Source { public static function is_valid_week( $w ) { return (bool) preg_match( '/^\d{4}-\d{2}-\d{2}$/', $w ); } }
require ( isset( $argv[1] ) ? rtrim( $argv[1], '/' ) : dirname( __DIR__ ) ) . '/includes/class-eawi-admin.php';
$rs = new ReflectionMethod( 'EAWI_Admin', 'render_summary' ); $rs->setAccessible( true );
$he = new ReflectionMethod( 'EAWI_Admin', 'handle_execute' ); $he->setAccessible( true );
$led = array( 'importable' => true, 'outcome' => 'PUBLISH_READY', 'generated_at' => 'x', 'star3' => 1, 'windows' => 1, 'events' => 1, 'html_star3' => 1, 'html_windows' => 1 );
$tgt = array( 'post_id' => 1, 'title' => 't', 'slug' => 's', 'status' => 'private', 'content_md5' => 'm', 'revisions' => array( 'supported' => true, 'count' => 1, 'keep' => -1 ) );
$crt = array( 'slug' => '202701', 'title' => 'x', 'author' => 1, 'thumbnail_id' => 5, 'prev_post_id' => 3, 'term_id' => 295 );
$plan_t = array( 'weeks_before' => array( 'ea-weekly-20261130' ), 'weeks_after' => array( 'ea-weekly-20261207', 'ea-weekly-20261130' ), 'separator' => "\r\n&nbsp;\r\n", 'separator_source' => 1, 'new_sha256' => 'h' );
$cases = array(
	'create auto'    => array( 'week' => '2027-01-04', 'mode' => 'auto', 'ledger' => $led, 'create' => $crt, 'plan' => array( 'action' => 'create', 'weeks_after' => array( 'ea-weekly-20270104' ) ), 'cache_plugin' => 'W', 'warnings' => array(), 'blocking' => array() ),
	'create test'    => array( 'week' => '2027-01-04', 'mode' => 'test_create', 'ledger' => $led, 'create' => array( 'prev_post_id' => 0, 'thumbnail_id' => 0 ) + $crt, 'plan' => array( 'action' => 'create', 'weeks_after' => array( 'ea-weekly-20270104' ) ), 'cache_plugin' => null, 'warnings' => array( 'w' ), 'blocking' => array() ),
	'replace'        => array( 'week' => '2026-11-30', 'mode' => 'test_existing', 'ledger' => $led, 'target' => $tgt, 'plan' => array( 'action' => 'replace', 'position' => 1 ) + $plan_t, 'cache_plugin' => 'W', 'warnings' => array(), 'blocking' => array() ),
	'insert top'     => array( 'week' => '2026-12-07', 'mode' => 'auto', 'ledger' => $led, 'target' => $tgt, 'plan' => array( 'action' => 'insert', 'position' => 0 ) + $plan_t, 'cache_plugin' => 'W', 'warnings' => array(), 'blocking' => array() ),
	'insert middle'  => array( 'week' => '2026-12-07', 'mode' => 'auto', 'ledger' => $led, 'target' => $tgt, 'plan' => array( 'action' => 'insert', 'position' => 2 ) + $plan_t, 'cache_plugin' => 'W', 'warnings' => array(), 'blocking' => array() ),
	'noop'           => array( 'week' => '2026-12-07', 'mode' => 'auto', 'ledger' => $led, 'target' => array( 'revisions' => array( 'supported' => false, 'count' => 0, 'keep' => 0 ) ) + $tgt, 'plan' => array( 'action' => 'noop', 'position' => 0, 'separator' => null ) + $plan_t, 'cache_plugin' => 'W', 'warnings' => array(), 'blocking' => array() ),
	'init'           => array( 'week' => '2026-12-07', 'mode' => 'auto', 'ledger' => $led, 'target' => $tgt, 'plan' => array( 'action' => 'init', 'position' => 0, 'separator' => null, 'weeks_before' => array(), 'weeks_after' => array( 'ea-weekly-20261207' ), 'separator_source' => null, 'new_sha256' => 'h' ), 'cache_plugin' => 'W', 'warnings' => array(), 'blocking' => array() ),
	'fetch error'    => array( 'week' => '2026-12-07', 'mode' => 'auto', 'error' => 'e', 'warnings' => array() ),
	'ledger no html' => array( 'week' => '2026-12-07', 'mode' => 'auto', 'ledger' => array( 'html_star3' => null ) + $led, 'error' => 'e', 'warnings' => array() ),
	'ledger only'    => array( 'week' => '2026-12-07', 'mode' => 'auto', 'ledger' => array_diff_key( $led, array( 'html_star3' => 1, 'html_windows' => 1 ) ), 'error' => 'e', 'warnings' => array() ),
	'blocked hold'   => array( 'week' => '2026-12-07', 'mode' => 'auto', 'ledger' => array( 'importable' => false, 'outcome' => 'HOLD' ) + $led, 'target' => $tgt, 'blocking' => array( 'b' ), 'cache_plugin' => 'W', 'warnings' => array() ),
	'bad week'       => array( 'week' => 'abc', 'mode' => 'auto', 'error' => 'e', 'warnings' => array() ),
);
$total = 0;
$bad   = 0;
foreach ( $cases as $name => $p ) {
	$GLOBALS['warn'] = array();
	ob_start(); $rs->invoke( null, $p ); ob_end_clean();
	$total++; $bad += $GLOBALS['warn'] ? 1 : 0;
	printf( "summary %-15s %s\n", $name, $GLOBALS['warn'] ? implode( ' | ', $GLOBALS['warn'] ) : 'OK' );
}
$results = array(
	'create ok'   => array( 'ok' => true, 'action' => 'create', 'post_id' => 9, 'status' => 'draft', 'warnings' => array(), 'cache' => array( 'cleared' => true ) ),
	'replace ok'  => array( 'ok' => true, 'action' => 'replace', 'post_id' => 9, 'revisions' => array( 'before' => 1, 'after' => 2, 'pre_import_id' => 5 ), 'warnings' => array(), 'cache' => array( 'cleared' => true ) ),
	'replace lost'=> array( 'ok' => true, 'action' => 'replace', 'post_id' => 9, 'revisions' => array( 'before' => 1, 'after' => 2, 'pre_import_id' => 0 ), 'warnings' => array( 'w' ), 'cache' => array( 'cleared' => false ) ),
	'noop ok'     => array( 'ok' => true, 'action' => 'noop', 'post_id' => 9, 'warnings' => array( 'w' ) ),
	'fail'        => array( 'ok' => false, 'error' => 'e' ),
	'fail rb'     => array( 'ok' => false, 'error' => 'e', 'post_id' => 9, 'cache' => array( 'cleared' => true ) ),
);
foreach ( $results as $name => $res ) {
	$GLOBALS['warn'] = array();
	EAWI_Importer::$res = $res;
	$GLOBALS['tr'] = array( 'eawi_prep_tok' => array( 'user' => 1, 'prep' => array() ) );
	$_POST = array( 'eawi_token' => 'tok', 'eawi_status' => 'draft' );
	ob_start(); $he->invoke( null ); ob_end_clean();
	$total++; $bad += $GLOBALS['warn'] ? 1 : 0;
	printf( "result  %-15s %s\n", $name, $GLOBALS['warn'] ? implode( ' | ', $GLOBALS['warn'] ) : 'OK' );
}
foreach ( array( 'no token' => array(), 'array token' => array( 'eawi_token' => array( 'x' ) ), 'used token' => array( 'eawi_token' => 'gone' ) ) as $name => $post ) {
	$GLOBALS['warn'] = array(); $GLOBALS['tr'] = array(); $_POST = $post;
	ob_start(); $he->invoke( null ); ob_end_clean();
	$total++; $bad += $GLOBALS['warn'] ? 1 : 0;
	printf( "result  %-15s %s\n", $name, $GLOBALS['warn'] ? implode( ' | ', $GLOBALS['warn'] ) : 'OK' );
}
echo "rendered=$total with_warnings=$bad\n";
exit( $bad ? 1 : 0 );
