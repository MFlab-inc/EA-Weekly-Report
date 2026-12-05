<?php
/**
 * 実際のWordPress上での結合テスト（GitHub Actions の一時ワークフローから `wp eval-file` で実行する）。
 * 取得先は本番と同じ raw.githubusercontent.com の固定パス（実ファイル）。HOLD の判定だけは
 * WordPress標準の pre_http_request フィルター（テスト用mu-plugin）で台帳を差し替えて試す。
 *
 * 前提（ワークフロー側で用意）: 投稿タイプ report・タクソノミー group、ターム ID 295（slug indi-state）、
 * 公開の月号 202611（11月号の再現。古い2週はTinyMCE風に整形）、その非公開コピー 202611-copy、見出し画像。
 */

// wp eval-file はファイルを関数の中で実行するため、結果は $GLOBALS に明示的に持つ
$GLOBALS['eawi_results'] = array();
$GLOBALS['eawi_failed']  = 0;
function t( $ok, $name, $detail = '' ) {
	$GLOBALS['eawi_results'][] = ( $ok ? 'OK   ' : 'NG   ' ) . $name . ( $detail ? ' — ' . $detail : '' );
	if ( ! $ok ) {
		$GLOBALS['eawi_failed']++;
	}
	fwrite( STDOUT, end( $GLOBALS['eawi_results'] ) . "\n" );
}
function by_slug( $slug ) {
	$p = get_posts( array( 'post_type' => 'report', 'name' => $slug, 'post_status' => array( 'publish', 'draft', 'private', 'pending' ), 'numberposts' => 1 ) );
	return $p ? $p[0] : null;
}
function blocks_text( $content ) {
	$f   = EAWI_Splicer::find_blocks( $content );
	$out = array();
	foreach ( $f['blocks'] as $b ) {
		$out[ $b['id'] ] = substr( $content, $b['start'], $b['end'] - $b['start'] );
	}
	return $out;
}
function rendered_blocks( $post_id ) {
	global $post;
	$post = get_post( $post_id );
	setup_postdata( $post );
	$html = apply_filters( 'the_content', $post->post_content );
	wp_reset_postdata();
	return blocks_text( $html );
}
function fresh( $id ) {
	clean_post_cache( $id );
	return get_post( $id );
}

wp_set_current_user( 1 );
$copy = by_slug( '202611-copy' );
$nov  = by_slug( '202611' );
t( (bool) $copy && (bool) $nov, '前提: 11月号と非公開コピーがある' );

// S1: 同じ内容の週 → 変更なし
$p = EAWI_Importer::prepare( '2026-11-30', EAWI_Importer::MODE_TEST_EXISTING, $copy->ID );
t( $p['importable'] && 'noop' === $p['plan']['action'], 'S1 prepare: 11/30週は同じ内容なので変更なし', json_encode( $p['blocking'] ?? array(), JSON_UNESCAPED_UNICODE ) );
t( 'PUBLISH_READY' === $p['ledger']['outcome'] && $p['ledger']['star3'] > 0 && $p['ledger']['windows'] > 0, 'S1 確認画面の材料（判定・★★★・発表枠）', sprintf( '★★★%d 発表枠%d 生成%s', $p['ledger']['star3'], $p['ledger']['windows'], $p['ledger']['generated_at'] ) );
$r = EAWI_Importer::execute( $p );
t( $r['ok'] && 'noop' === $r['action'] && fresh( $copy->ID )->post_content === $copy->post_content, 'S1 execute: 記事は変わらない' );

// S2: 古い内容の週 → その週だけ差し替え
$before        = fresh( $copy->ID )->post_content;
$old_blocks    = blocks_text( $before );
$stale         = str_replace( '作成日：', '作成日（古い版）：', $old_blocks['ea-weekly-20261123'] );
$tampered      = str_replace( $old_blocks['ea-weekly-20261123'], $stale, $before );
wp_update_post( wp_slash( array( 'ID' => $copy->ID, 'post_content' => $tampered ) ) );
$rendered_pre  = rendered_blocks( $copy->ID );
$rev_before    = count( wp_get_post_revisions( $copy->ID ) );
$p             = EAWI_Importer::prepare( '2026-11-23', EAWI_Importer::MODE_TEST_EXISTING, $copy->ID );
t( $p['importable'] && 'replace' === $p['plan']['action'] && 1 === $p['plan']['position'], 'S2 prepare: 11/23週（2番目）を差し替え' );
$r             = EAWI_Importer::execute( $p );
$after         = fresh( $copy->ID )->post_content;
t( $r['ok'] && 'replace' === $r['action'], 'S2 execute: 差し替え成功', json_encode( $r, JSON_UNESCAPED_UNICODE ) );
t( $after === $before, 'S2 結果: 差し替え後の本文は元の（正しい）本文と1バイトも違わない' );
t( count( wp_get_post_revisions( $copy->ID ) ) === $rev_before + 1, 'S2 リビジョンが1件増えた', sprintf( '%d→%d', $rev_before, count( wp_get_post_revisions( $copy->ID ) ) ) );
$rendered_post = rendered_blocks( $copy->ID );
foreach ( array( 'ea-weekly-20261130', 'ea-weekly-20261116', 'ea-weekly-20261109', 'ea-weekly-20261102' ) as $id ) {
	t( isset( $rendered_pre[ $id ], $rendered_post[ $id ] ) && $rendered_pre[ $id ] === $rendered_post[ $id ], "S2 表示: 触れていない週（{$id}）の表示HTMLは変わらない" );
}

// S3: 無い週（新しい週）→ 先頭に追加
$before = fresh( $copy->ID )->post_content;
$rpre   = rendered_blocks( $copy->ID );
$p      = EAWI_Importer::prepare( '2026-12-07', EAWI_Importer::MODE_TEST_EXISTING, $copy->ID );
t( $p['importable'] && 'insert' === $p['plan']['action'] && 0 === $p['plan']['position'] && "\n&nbsp;\n" === $p['plan']['separator'], 'S3 prepare: 先頭に追加（区切りは既存の並びから読み取り）', json_encode( $p['plan'] ?? $p['blocking'], JSON_UNESCAPED_UNICODE ) );
$r      = EAWI_Importer::execute( $p );
$after  = fresh( $copy->ID )->post_content;
t( $r['ok'] && $after === $p['block'] . "\n&nbsp;\n" . $before, 'S3 結果: 先頭に「週＋区切り」を足しただけ' );
$rpost  = rendered_blocks( $copy->ID );
$same   = true;
foreach ( $rpre as $id => $html ) {
	$same = $same && isset( $rpost[ $id ] ) && $rpost[ $id ] === $html;
}
t( $same && isset( $rpost['ea-weekly-20261207'] ), 'S3 表示: 既存の5週の表示HTMLはすべて変わらず、新しい週が表示される' );

// S4: 本番モード・同じ内容 → 公開中の11月号は変わらない
$nov_before = fresh( $nov->ID )->post_content;
$p          = EAWI_Importer::prepare( '2026-11-30', EAWI_Importer::MODE_AUTO );
t( $p['importable'] && 'noop' === $p['plan']['action'] && (int) $p['target']['post_id'] === (int) $nov->ID, 'S4 prepare: 11/30週→11月号（週の月曜日の月）、同じ内容なので変更なし' );

// S5: 本番モード・月号が無い → 12月号を作成（下書き）
$p = EAWI_Importer::prepare( '2026-12-07', EAWI_Importer::MODE_AUTO );
t( $p['importable'] && 'create' === $p['plan']['action'], 'S5 prepare: 12月号を新規作成', json_encode( $p['blocking'] ?? array(), JSON_UNESCAPED_UNICODE ) );
t( '2026年12月｜指標・要人発言' === $p['create']['title'] && '202612' === $p['create']['slug'] && (int) get_post_thumbnail_id( $nov ) === (int) $p['create']['thumbnail_id'] && (int) $nov->post_author === (int) $p['create']['author'], 'S5 確認画面: タイトル・slug・見出し画像・作成者が前月号どおり' );
$r   = EAWI_Importer::execute( $p, 'draft' );
$dec = $r['ok'] ? fresh( $r['post_id'] ) : null;
t( $r['ok'] && $dec && 'draft' === $dec->post_status && '202612' === $dec->post_name && $dec->post_content === $p['block'], 'S5 結果: 下書きの12月号、本文は12/7週だけ', json_encode( $r, JSON_UNESCAPED_UNICODE ) );
$terms = $dec ? wp_get_object_terms( $dec->ID, 'group', array( 'fields' => 'ids' ) ) : array();
t( array( 295 ) === array_map( 'intval', $terms ), 'S5 結果: グループはターム295だけ' );
t( $dec && (int) get_post_thumbnail_id( $dec ) === (int) get_post_thumbnail_id( $nov ), 'S5 結果: 見出し画像は前月号と同じ' );

// S6: もう一度 → 変更なし
$p = EAWI_Importer::prepare( '2026-12-07', EAWI_Importer::MODE_AUTO );
t( $p['importable'] && 'noop' === $p['plan']['action'], 'S6 prepare: 12月号に同じ週があるので変更なし' );

// S7: 台帳が PUBLISH_READY 以外 → 取り込まない
update_option( 'eawi_test_hold_week', '2026-11-23' );
delete_transient( 'eawi_available_weeks' );
$p = EAWI_Importer::prepare( '2026-11-23', EAWI_Importer::MODE_TEST_EXISTING, $copy->ID );
t( ! $p['importable'] && 'HOLD' === $p['ledger']['outcome'], 'S7 HOLDの週は取り込めない', json_encode( $p['blocking'] ?? array(), JSON_UNESCAPED_UNICODE ) );
$r = EAWI_Importer::execute( $p );
t( ! $r['ok'], 'S7 execute も拒否する' );
delete_option( 'eawi_test_hold_week' );

// S8: 確認後に記事が変わった → 実行しない
$p = EAWI_Importer::prepare( '2026-11-16', EAWI_Importer::MODE_TEST_EXISTING, $copy->ID );
wp_update_post( wp_slash( array( 'ID' => $copy->ID, 'post_content' => fresh( $copy->ID )->post_content . "\n" ) ) );
$r = EAWI_Importer::execute( $p );
t( ! $r['ok'] && false !== strpos( $r['error'], '更新されています' ), 'S8 確認後に記事が更新されていたら実行しない' );

// S9: 公開中の記事は試験モードの対象にできない
$p = EAWI_Importer::prepare( '2026-11-30', EAWI_Importer::MODE_TEST_EXISTING, $nov->ID );
t( ! $p['importable'], 'S9 試験モードでは公開中の記事を使えない' );

// S10: unfiltered_html の無いユーザー（投稿者）は取り込めない
$author_id = wp_insert_user( array( 'user_login' => 'eawi_author', 'user_pass' => wp_generate_password(), 'role' => 'author', 'user_email' => 'author@example.invalid' ) );
wp_set_current_user( $author_id );
$p = EAWI_Importer::prepare( '2026-11-30', EAWI_Importer::MODE_TEST_EXISTING, $copy->ID );
t( ! $p['importable'], 'S10 権限の無いユーザーは取り込めない' );
wp_set_current_user( 1 );

// S11: 試験用の月号を作る（非公開）
$p = EAWI_Importer::prepare( '2026-12-07', EAWI_Importer::MODE_TEST_CREATE );
$r = EAWI_Importer::execute( $p, 'publish' );
$tp = $r['ok'] ? fresh( $r['post_id'] ) : null;
t( $r['ok'] && $tp && 'private' === $tp->post_status && '202612-eawi-test' === $tp->post_name && 0 === strpos( $tp->post_title, '【試験】' ), 'S11 試験用の月号は「公開」を選んでも非公開で作られる', json_encode( $r, JSON_UNESCAPED_UNICODE ) );

// S12: WP Fastest Cache（実物）: 公開中の11月号のキャッシュを作り、差し替え後に消えることを確かめる
$cache_file = WP_CONTENT_DIR . '/cache/all/report/202611/index.html';
// 直前に匿名で閲覧してキャッシュを作る（それまでの手順のキャッシュ削除で消えている場合があるため）
for ( $i = 0; $i < 2 && ! file_exists( $cache_file ); $i++ ) {
	wp_remote_get( 'http://127.0.0.1:8080/report/202611/', array( 'timeout' => 20 ) );
	clearstatcache();
}
t( file_exists( $cache_file ), 'S12 前提: 11月号のキャッシュファイルがある（匿名で閲覧して作成）', $cache_file );
$nb    = blocks_text( fresh( $nov->ID )->post_content );
$stale = str_replace( '作成日：', '作成日（古い版）：', $nb['ea-weekly-20261130'] );
global $wpdb;
$wpdb->update( $wpdb->posts, array( 'post_content' => str_replace( $nb['ea-weekly-20261130'], $stale, fresh( $nov->ID )->post_content ) ), array( 'ID' => $nov->ID ) );
clean_post_cache( $nov->ID );
$p = EAWI_Importer::prepare( '2026-11-30', EAWI_Importer::MODE_AUTO );
$r = EAWI_Importer::execute( $p );
t( $r['ok'] && 'replace' === $r['action'] && ! empty( $r['cache']['cleared'] ), 'S12 差し替えて wpfc_clear_post_cache_by_id を呼んだ', json_encode( $r['cache'] ?? null ) );
clearstatcache();
t( ! file_exists( $cache_file ), 'S12 11月号のキャッシュファイルが削除された' );
t( fresh( $nov->ID )->post_content === $nov_before, 'S12 11月号は正しい内容に戻り、ほかの週は1バイトも変わらない' );

// S13: 管理画面（nonce・1回限りのトークン）
require_once WP_PLUGIN_DIR . '/ea-weekly-importer/includes/class-eawi-admin.php';
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = $_REQUEST = array( 'eawi_step' => 'prepare', '_wpnonce' => wp_create_nonce( 'eawi_prepare' ), 'eawi_week' => '2026-11-30', 'eawi_mode' => 'test_existing', 'eawi_test_post_id' => $copy->ID );
ob_start();
EAWI_Admin::render();
$html = ob_get_clean();
t( false !== strpos( $html, 'PUBLISH_READY（取り込めます）' ) && false !== strpos( $html, '発表枠' ) && preg_match( '/name="eawi_token" value="([A-Za-z0-9]+)"/', $html, $m ), 'S13 確認画面を表示（判定・発表枠・実行用トークン）' );
$token = $m[1] ?? '';
$_POST = $_REQUEST = array( 'eawi_step' => 'execute', '_wpnonce' => wp_create_nonce( 'eawi_execute' ), 'eawi_token' => $token );
ob_start();
EAWI_Admin::render();
$html2 = ob_get_clean();
t( false !== strpos( $html2, '同じ内容のため変更しませんでした' ) || false !== strpos( $html2, '差し替えました' ) || false !== strpos( $html2, '取り込みを止めました' ), 'S13 実行画面', strip_tags( substr( $html2, 0, 300 ) ) );
ob_start();
EAWI_Admin::render(); // 同じトークンで2回目
$html3 = ob_get_clean();
t( false !== strpos( $html3, 'すでに実行済み' ), 'S13 同じトークンは2回使えない' );
$_POST = $_REQUEST = array( 'eawi_step' => 'execute', '_wpnonce' => 'invalid', 'eawi_token' => 'x' );
add_filter( 'wp_die_handler', function () { return function ( $msg ) { throw new Exception( 'wp_die' ); }; } );
try {
	ob_start();
	EAWI_Admin::render();
	ob_end_clean();
	t( false, 'S13 不正なnonceは拒否される' );
} catch ( Exception $e ) {
	ob_end_clean();
	t( true, 'S13 不正なnonceは拒否される' );
}
wp_set_current_user( $author_id );
$_POST = $_REQUEST = array();
try {
	ob_start();
	EAWI_Admin::render();
	ob_end_clean();
	t( false, 'S13 管理者以外は画面を使えない' );
} catch ( Exception $e ) {
	ob_end_clean();
	t( true, 'S13 管理者以外は画面を使えない' );
}

$n = count( $GLOBALS['eawi_results'] );
if ( $n < 30 ) {
	fwrite( STDOUT, "FAILED: 確認の件数が少なすぎます（{$n}件）。テストが途中で止まった可能性\n" );
	exit( 1 );
}
fwrite( STDOUT, $GLOBALS['eawi_failed'] ? "FAILED: {$GLOBALS['eawi_failed']} / $n\n" : "ALL PASSED ($n)\n" );
if ( $GLOBALS['eawi_failed'] ) {
	exit( 1 );
}
