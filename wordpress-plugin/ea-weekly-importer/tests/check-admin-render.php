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
function get_userdata( $id ) { return (object) array( 'ID' => $id, 'display_name' => 'user' . $id ); }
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
// 自動取り込みの欄（1.1.0〜）の描画に使う代わり
function wp_next_scheduled( $h ) { return $GLOBALS['next'] ?? false; }
function wp_date( $f, $ts, $tz = null ) { return gmdate( $f, (int) $ts ); }
function checked( $a, $b, $echo = true ) { return (string) $a === (string) $b ? ' checked="checked"' : ''; }
function wp_nonce_field( $a ) { echo '<input type="hidden" name="_wpnonce" value="n">'; }
function submit_button( $t, $c = '', $n = '', $w = true ) { echo '<button type="submit">' . htmlspecialchars( $t ) . '</button>'; }
function sanitize_email( $e ) { return preg_match( '/^[^@\s]+@[^@\s]+\.[^@\s]+$/', (string) $e ) ? (string) $e : ''; } // WordPress と同じく、ドメインに . が無いものは空にする
function is_email( $e ) { return (bool) filter_var( $e, FILTER_VALIDATE_EMAIL ); }
function get_option( $k, $d = false ) { return $GLOBALS['opt'][ $k ] ?? $d; }
function site_url( $p = '' ) { return 'https://example.invalid/' . $p; }
function wp_get_current_user() { return (object) array( 'ID' => 1, 'user_email' => 'u@example.invalid' ); }
define( 'HOUR_IN_SECONDS', 3600 );
require ( isset( $argv[1] ) ? rtrim( $argv[1], '/' ) : dirname( __DIR__ ) ) . '/includes/class-eawi-auto-logic.php';
class EAWI_Auto {
	const HOOK = 'eawi_auto_check'; const LOG_MAX = 50; const OPT_TICK = 'eawi_auto_tick'; const OPT_SCHEDULED = 'eawi_auto_scheduled';
	public static $settings; public static $states = array(); public static $log = array(); public static $run; public static $save; public static $mail; public static $locked = false;
	public static function lock() { return ! self::$locked; }
	public static function site_moved( $s ) { return ! empty( $s['site'] ) && 'https://example.invalid/' !== $s['site']; }
	public static function unlock() {}
	public static function send_test_mail( $to ) { return self::$mail + array( 'to' => $to ); }
	public static function settings() { return self::$settings; }
	public static function states() { return self::$states; }
	public static function log_entries() { return self::$log; }
	public static function run( $c ) { return self::$run; }
	public static $save_calls = array();
	public static function save_settings( $m, $s, $e, $u ) { self::$save_calls[] = array( $m, $s, $e ); return self::$save; }
	public static function mode_label( $m ) { return (string) $m; }
	public static function week_short( $w ) { return (string) $w; }
}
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
// 自動取り込みの欄
$ra   = new ReflectionMethod( 'EAWI_Admin', 'render_auto_section' ); $ra->setAccessible( true );
$har  = new ReflectionMethod( 'EAWI_Admin', 'handle_auto_run' ); $har->setAccessible( true );
$has  = new ReflectionMethod( 'EAWI_Admin', 'handle_auto_save' ); $has->setAccessible( true );
$sets = array( 'mode' => 'off', 'user_id' => 0, 'email' => '', 'create_status' => 'draft', 'updated_at' => 0, 'updated_by' => 0 );
$log  = array(
	array( 'time' => 100, 'week' => '2026-12-21', 'result' => 'imported', 'message' => 'm', 'notified' => true, 'context' => 'cron', 'count' => 1 ),
	array( 'time' => 90, 'week' => '2026-12-21', 'result' => 'not_found', 'message' => 'm', 'notified' => false, 'context' => 'manual', 'count' => 3 ),
	array( 'time' => 80, 'week' => '', 'result' => 'settings', 'message' => 'm', 'notified' => false, 'context' => '' ),
	array( 'result' => 'deadline' ),
	array(),
);
$auto_cases = array(
	'auto off empty'   => array( $sets, array(), array(), false ),
	'auto notify'      => array( array( 'mode' => 'notify', 'user_id' => 1, 'email' => 'a@example.invalid' ) + $sets, array( '2026-12-21' => array( 'last_check' => 100, 'last_result' => 'would_import' ), '2026-12-14' => array( 'last_check' => 50 ) ), $log, 1700000000 ),
	'auto import'      => array( array( 'mode' => 'import', 'user_id' => 1, 'email' => 'a@example.invalid', 'create_status' => 'publish' ) + $sets, array( '2026-12-21' => array( 'last_check' => 100 ) ), $log, 1700000000 ),
	'auto no schedule' => array( array( 'mode' => 'import', 'user_id' => 0 ) + $sets, array( '2026-12-21' => 'broken' ), $log, false ),
	'auto stale tick'  => array( array( 'mode' => 'import', 'user_id' => 1, 'updated_at' => 1 ) + $sets, array(), $log, 1700000000, 1000 ),
	'auto never tick'  => array( array( 'mode' => 'notify', 'user_id' => 1, 'updated_at' => 1 ) + $sets, array(), array(), 1700000000, 0 ),
	'auto site moved'  => array( array( 'mode' => 'import', 'user_id' => 1, 'site' => 'https://other.invalid/' ) + $sets, array(), array(), 1700000000 ),
);
foreach ( $auto_cases as $name => $c ) {
	$GLOBALS['warn'] = array();
	EAWI_Auto::$settings = $c[0]; EAWI_Auto::$states = $c[1]; EAWI_Auto::$log = $c[2]; $GLOBALS['next'] = $c[3];
	$GLOBALS['opt'] = isset( $c[4] ) ? array( 'eawi_auto_tick' => $c[4] ) : array( 'eawi_auto_tick' => time() );
	ob_start(); $ra->invoke( null ); $html = ob_get_clean();
	$total++; $bad += $GLOBALS['warn'] ? 1 : 0;
	if ( isset( $c[4] ) && false === strpos( $html, '3時間以上動いていません' ) ) {
		$bad++;
		$GLOBALS['warn'][] = '予約の処理が止まっている注意が出ない';
	}
	if ( ! isset( $c[4] ) && false !== strpos( $html, '3時間以上動いていません' ) ) {
		$bad++;
		$GLOBALS['warn'][] = '予約の処理が動いているのに注意が出た';
	}
	$mode_ok = false !== strpos( $html, 'value="' . $c[0]['mode'] . '" checked="checked"' );
	$run_btn = false !== strpos( $html, '今すぐ確認する' );
	if ( ! $mode_ok || $run_btn !== ( 'off' !== $c[0]['mode'] ) ) {
		$bad++;
		$GLOBALS['warn'][] = '表示の内容が想定と違う（今の設定の選択・「今すぐ確認する」の有無）';
	}
	printf( "auto    %-15s %s\n", $name, $GLOBALS['warn'] ? implode( ' | ', $GLOBALS['warn'] ) : 'OK' );
}
define( 'DISABLE_WP_CRON', true );
$GLOBALS['warn'] = array();
ob_start(); $ra->invoke( null ); $html = ob_get_clean();
$total++; $bad += ( $GLOBALS['warn'] || false === strpos( $html, 'DISABLE_WP_CRON' ) ) ? 1 : 0;
printf( "auto    %-15s %s\n", 'wp-cron off', false === strpos( $html, 'DISABLE_WP_CRON' ) ? 'NG: 予約実行が止められている注意が出ない' : ( $GLOBALS['warn'] ? implode( ' | ', $GLOBALS['warn'] ) : 'OK' ) );
foreach ( array(
	'run skipped'  => array( 'result' => 'skipped', 'message' => 'm' ),
	'run imported' => array( 'result' => 'imported', 'week' => '2026-12-21', 'message' => 'm', 'notified' => true ),
	'run error'    => array( 'result' => 'error', 'week' => '2026-12-21', 'message' => 'm', 'notified' => false ),
) as $name => $r ) {
	$GLOBALS['warn'] = array(); EAWI_Auto::$run = $r;
	ob_start(); $har->invoke( null ); ob_end_clean();
	$total++; $bad += $GLOBALS['warn'] ? 1 : 0;
	printf( "auto    %-15s %s\n", $name, $GLOBALS['warn'] ? implode( ' | ', $GLOBALS['warn'] ) : 'OK' );
}
$htm = new ReflectionMethod( 'EAWI_Admin', 'handle_auto_test_mail' ); $htm->setAccessible( true );
foreach ( array( 'mail ok' => array( 'ok' => true ), 'mail error' => array( 'ok' => false, 'error' => 'e' ) ) as $name => $m ) {
	$GLOBALS['warn'] = array(); EAWI_Auto::$mail = $m; EAWI_Auto::$settings = $sets;
	ob_start(); $htm->invoke( null ); ob_end_clean();
	$total++; $bad += $GLOBALS['warn'] ? 1 : 0;
	printf( "auto    %-15s %s\n", $name, $GLOBALS['warn'] ? implode( ' | ', $GLOBALS['warn'] ) : 'OK' );
}
// 手動の「取り込む」: 自動取り込みのロックが取れないときは、トークンを使わずに止める
$GLOBALS['warn'] = array(); EAWI_Auto::$locked = true;
$GLOBALS['tr']   = array( 'eawi_prep_tok' => array( 'user' => 1, 'prep' => array() ) );
$_POST           = array( 'eawi_token' => 'tok' );
ob_start(); $he->invoke( null ); $html = ob_get_clean();
$total++;
$lock_ok = false !== strpos( $html, '実行中です' ) && isset( $GLOBALS['tr']['eawi_prep_tok'] );
$bad    += ( $GLOBALS['warn'] || ! $lock_ok ) ? 1 : 0;
printf( "result  %-15s %s\n", 'locked', $lock_ok ? ( $GLOBALS['warn'] ? implode( ' | ', $GLOBALS['warn'] ) : 'OK' ) : 'NG: ロック中なのにトークンを使った、または知らせが出ない' );
EAWI_Auto::$locked = false;
foreach ( array(
	'save ok'    => array( array( 'ok' => true ), array( 'eawi_auto_mode' => 'notify', 'eawi_auto_create_status' => 'draft', 'eawi_auto_email' => '' ) ),
	'save error' => array( array( 'ok' => false, 'error' => 'e' ), array() ),
	'save bad email' => array( array( 'ok' => true ), array( 'eawi_auto_mode' => 'notify', 'eawi_auto_email' => 'alerts@mflab' ), 'reject' ),
	'off bad email'  => array( array( 'ok' => true ), array( 'eawi_auto_mode' => 'off', 'eawi_auto_email' => 'alerts@mflab' ), 'off' ),
) as $name => $c ) {
	$GLOBALS['warn'] = array(); EAWI_Auto::$save = $c[0]; $_POST = $c[1]; EAWI_Auto::$save_calls = array();
	ob_start(); $has->invoke( null ); $html = ob_get_clean();
	$total++; $bad += $GLOBALS['warn'] ? 1 : 0;
	$expect = isset( $c[2] ) ? $c[2] : '';
	if ( 'reject' === $expect && ( EAWI_Auto::$save_calls || false === strpos( $html, 'メールアドレスが正しくありません' ) ) ) {
		$bad++;
		$GLOBALS['warn'][] = '正しくないメールアドレスで保存した、または知らせが出ない';
	}
	if ( 'off' === $expect && ( 1 !== count( EAWI_Auto::$save_calls ) || 'off' !== EAWI_Auto::$save_calls[0][0] || '' !== EAWI_Auto::$save_calls[0][2] ) ) {
		$bad++;
		$GLOBALS['warn'][] = 'OFF にするときに、正しくないメールアドレスで止められなかった（または通知先を変えた）';
	}
	printf( "auto    %-15s %s\n", $name, $GLOBALS['warn'] ? implode( ' | ', $GLOBALS['warn'] ) : 'OK' );
}
echo "rendered=$total with_warnings=$bad\n";
exit( $bad ? 1 : 0 );
