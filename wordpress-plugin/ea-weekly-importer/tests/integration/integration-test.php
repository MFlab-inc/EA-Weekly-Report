<?php
/**
 * 実際のWordPress上での結合テスト（GitHub Actions の一時ワークフローから `wp eval-file` で実行する）。
 * 取得先は本番と同じ raw.githubusercontent.com の固定パス（実ファイル）。HOLD の判定だけは
 * WordPress標準の pre_http_request フィルター（テスト用mu-plugin）で台帳を差し替えて試す。
 *
 * 前提（ワークフロー側で用意）: 投稿タイプ report・タクソノミー group、ターム ID 295（slug indi-state）、
 * 公開の月号 202611（伺った11月号の形を、実際の週報ファイルで模したもの。区切りは "\n&nbsp;\n" と仮定し、
 * 古い2週はTinyMCE風に整形）、その非公開コピー 202611-copy、見出し画像。
 */

// wp eval-file はファイルを関数の中で実行するため、結果は $GLOBALS に明示的に持つ
$GLOBALS['eawi_results'] = array();
$GLOBALS['eawi_failed']  = 0;
// プラグインのファイルで出たPHPの警告・注意をすべて記録する（最後に0件であることを確かめる）
$GLOBALS['eawi_php_warnings'] = array();
error_reporting( E_ALL );
set_error_handler(
	function ( $no, $str, $file, $line ) {
		if ( false !== strpos( $file, '/plugins/ea-weekly-importer/' ) ) {
			$GLOBALS['eawi_php_warnings'][] = basename( $file ) . ":$line $str";
		}
		return false;
	}
);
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
t( 'PUBLISH_READY' === $p['ledger']['outcome'] && $p['ledger']['star3'] > 0 && $p['ledger']['windows'] > 0 && $p['ledger']['star3'] === $p['ledger']['html_star3'] && $p['ledger']['windows'] === $p['ledger']['html_windows'], 'S1 確認画面の材料（判定・★★★・発表枠が週報HTMLの印字と一致）', sprintf( '★★★%d 発表枠%d（印字 ★★★%s 発表枠%s） 生成%s', $p['ledger']['star3'], $p['ledger']['windows'], var_export( $p['ledger']['html_star3'], true ), var_export( $p['ledger']['html_windows'], true ), $p['ledger']['generated_at'] ) );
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

// S12: WP Fastest Cache（実物）
function cache_files() {
	$out  = array();
	$root = WP_CONTENT_DIR . '/cache/all';
	if ( ! is_dir( $root ) ) {
		return $out;
	}
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
	foreach ( $it as $f ) {
		$out[] = substr( $f->getPathname(), strlen( $root ) );
	}
	sort( $out );
	return $out;
}
function warm( array $paths ) {
	foreach ( $paths as $path ) {
		for ( $i = 0; $i < 2; $i++ ) {
			wp_remote_get( 'http://127.0.0.1:8080' . $path, array( 'timeout' => 20 ) );
		}
	}
	clearstatcache();
}
$cache_file = WP_CONTENT_DIR . '/cache/all/report/202611/index.html';
// S12a: wpfc_clear_post_cache_by_id() だけを呼ぶ（本文の更新なし）→ その記事のキャッシュが消える。ほかに何が消えるかも記録する
warm( array( '/report/202611/', '/report/202611-copy/', '/' ) );
t( file_exists( $cache_file ), 'S12a 前提: 11月号のキャッシュファイルがある（匿名で閲覧して作成）', $cache_file );
$c_before = cache_files();
wpfc_clear_post_cache_by_id( $nov->ID );
clearstatcache();
$c_after = cache_files();
t( ! file_exists( $cache_file ), 'S12a wpfc_clear_post_cache_by_id だけで、11月号のキャッシュが消える', '消えたファイル: ' . implode( ', ', array_diff( $c_before, $c_after ) ) . ' ／ 残ったファイル: ' . implode( ', ', $c_after ) );
// S12b: 取り込み（差し替え）の後に、11月号のキャッシュが無いこと
warm( array( '/report/202611/' ) );
t( file_exists( $cache_file ), 'S12b 前提: 11月号のキャッシュファイルがある' );
$nb    = blocks_text( fresh( $nov->ID )->post_content );
$stale = str_replace( '作成日：', '作成日（古い版）：', $nb['ea-weekly-20261130'] );
global $wpdb;
$stale_content = str_replace( $nb['ea-weekly-20261130'], $stale, fresh( $nov->ID )->post_content );
// まず通常の更新でリビジョンを1件作る（最新のリビジョン＝今の本文）
wp_update_post( wp_slash( array( 'ID' => $nov->ID, 'post_content' => fresh( $nov->ID )->post_content ) ) );
t( count( wp_get_post_revisions( $nov->ID ) ) >= 1, 'S12b 前提: 11月号にリビジョンがある' );
// そのうえで、リビジョンを作らずに本文を変える（「最新のリビジョンと今の本文が違う」状態）
$wpdb->update( $wpdb->posts, array( 'post_content' => $stale_content ), array( 'ID' => $nov->ID ) );
clean_post_cache( $nov->ID );
$rev_n0 = count( wp_get_post_revisions( $nov->ID ) );
$p      = EAWI_Importer::prepare( '2026-11-30', EAWI_Importer::MODE_AUTO );
$r      = EAWI_Importer::execute( $p );
t( $r['ok'] && 'replace' === $r['action'] && ! empty( $r['cache']['cleared'] ), 'S12b 差し替えて wpfc_clear_post_cache_by_id を呼んだ', json_encode( $r['cache'] ?? $r, JSON_UNESCAPED_UNICODE ) );
clearstatcache();
t( ! file_exists( $cache_file ), 'S12b 11月号のキャッシュファイルが無い' );
t( fresh( $nov->ID )->post_content === $nov_before, 'S12b 11月号は正しい内容に戻り、ほかの週は1バイトも変わらない' );
$pre_rev = ! empty( $r['revisions']['pre_import_id'] ) ? get_post( $r['revisions']['pre_import_id'] ) : null;
t( $pre_rev && $pre_rev->post_content === $stale_content && count( wp_get_post_revisions( $nov->ID ) ) === $rev_n0 + 2, 'S12b リビジョンに無かった取り込み前の内容も、リビジョンとして残した（取り込み前と取り込み後の2件）', sprintf( '%d→%d', $rev_n0, count( wp_get_post_revisions( $nov->ID ) ) ) );

// S13: 管理画面（nonce・1回限りのトークン）
require_once WP_PLUGIN_DIR . '/ea-weekly-importer/includes/class-eawi-admin.php';
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = $_REQUEST = array( 'eawi_step' => 'prepare', '_wpnonce' => wp_create_nonce( 'eawi_prepare' ), 'eawi_week' => '2026-11-30', 'eawi_mode' => 'test_existing', 'eawi_test_post_id' => $copy->ID );
ob_start();
EAWI_Admin::render();
$html = ob_get_clean();
t( false !== strpos( $html, 'PUBLISH_READY（取り込めます）' ) && false !== strpos( $html, '週報HTMLに印字された値と一致' ) && preg_match( '/name="eawi_token" value="([A-Za-z0-9]+)"/', $html, $m ), 'S13 確認画面を表示（判定・発表枠と印字の一致・実行用トークン）' );
$token = $m[1] ?? '';
$_POST = $_REQUEST = array( 'eawi_step' => 'execute', '_wpnonce' => wp_create_nonce( 'eawi_execute' ), 'eawi_token' => $token );
ob_start();
EAWI_Admin::render();
$html2 = ob_get_clean();
t( false !== strpos( $html2, '同じ内容のため変更しませんでした' ) && false === strpos( $html2, 'notice-error' ), 'S13 実行画面（11/30週は同じ内容なので変更なし）', strip_tags( substr( $html2, 0, 300 ) ) );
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

wp_set_current_user( 1 );

// S14: リビジョンが1件も無い記事（wp_insert_post で作っただけ）→ 取り込み前の内容をリビジョンに残してから更新する
$two  = blocks_text( fresh( $copy->ID )->post_content );
$orig = $two['ea-weekly-20261130'] . "\n&nbsp;\n" . $two['ea-weekly-20261123'];
$np   = wp_insert_post( wp_slash( array( 'post_type' => 'report', 'post_status' => 'private', 'post_title' => '【試験】リビジョン無し', 'post_name' => 'eawi-norev', 'post_content' => $orig ) ), true );
t( ! is_wp_error( $np ) && 0 === count( wp_get_post_revisions( $np ) ), 'S14 前提: リビジョンが0件の記事' );
$p       = EAWI_Importer::prepare( '2026-12-07', EAWI_Importer::MODE_TEST_EXISTING, $np );
$r       = EAWI_Importer::execute( $p );
$pre_rev = ! empty( $r['revisions']['pre_import_id'] ) ? get_post( $r['revisions']['pre_import_id'] ) : null;
t( $r['ok'] && 'insert' === $r['action'] && $pre_rev && $pre_rev->post_content === $orig && 0 === $r['revisions']['before'] && 2 === $r['revisions']['after'], 'S14 取り込み前の内容がリビジョンに残る（0件→2件）', json_encode( $r['revisions'] ?? $r, JSON_UNESCAPED_UNICODE ) );
t( fresh( $np )->post_content === $p['block'] . "\n&nbsp;\n" . $orig, 'S14 本文は先頭に「週＋区切り」を足しただけ' );

// S14b: 最新のリビジョンと今の本文が「空白だけ」違う（WordPressは同じとみなして新しいリビジョンを作らない）→ それでも取り込み前の内容を残す
$y      = fresh( $np )->post_content;
$yb     = blocks_text( $y );
$y2     = str_replace( $yb['ea-weekly-20261130'] . "\n&nbsp;\n", $yb['ea-weekly-20261130'] . "\n\n&nbsp;\n", $y );
$wpdb->update( $wpdb->posts, array( 'post_content' => $y2 ), array( 'ID' => $np ) );
clean_post_cache( $np );
$n0      = count( wp_get_post_revisions( $np ) );
$p       = EAWI_Importer::prepare( '2026-11-16', EAWI_Importer::MODE_TEST_EXISTING, $np );
$r       = EAWI_Importer::execute( $p );
$pre_rev = ! empty( $r['revisions']['pre_import_id'] ) ? get_post( $r['revisions']['pre_import_id'] ) : null;
t( $y2 !== $y && $r['ok'] && 'insert' === $r['action'] && $pre_rev && $pre_rev->post_content === $y2 && count( wp_get_post_revisions( $np ) ) === $n0 + 2, 'S14b 空白だけの違いでも、取り込み前の内容をそのままリビジョンに残す', json_encode( $r['revisions'] ?? $r, JSON_UNESCAPED_UNICODE ) );

// S14c: 試験モードで確認画面を出した後に、試験記事が公開された → 実行しない
$p = EAWI_Importer::prepare( '2026-11-09', EAWI_Importer::MODE_TEST_EXISTING, $np );
wp_update_post( array( 'ID' => $np, 'post_status' => 'publish' ) );
$before_c = fresh( $np )->post_content;
$r        = EAWI_Importer::execute( $p );
t( $p['importable'] && ! $r['ok'] && false !== strpos( $r['error'], '試験では' ) && fresh( $np )->post_content === $before_c, 'S14c 実行の時点で試験記事が公開になっていたら書き込まない', $r['error'] ?? '' );
wp_update_post( array( 'ID' => $np, 'post_status' => 'private' ) );

// S15: 保存時の処理（ほかのプラグインのフィルターなどを想定）が、触れていない週と週の間を変えた → 失敗として取り込み前に戻す
$tamper_from = fresh( $copy->ID )->post_content;
$cb          = blocks_text( $tamper_from );
$stale1130   = str_replace( '作成日：', '作成日（古い版）：', $cb['ea-weekly-20261130'] );
wp_update_post( wp_slash( array( 'ID' => $copy->ID, 'post_content' => str_replace( $cb['ea-weekly-20261130'], $stale1130, $tamper_from ) ) ) );
$pre15                = fresh( $copy->ID )->post_content;
$p                    = EAWI_Importer::prepare( '2026-11-30', EAWI_Importer::MODE_TEST_EXISTING, $copy->ID );
$GLOBALS['eawi_once'] = true;
$gap_filter           = function ( $content ) {
	if ( empty( $GLOBALS['eawi_once'] ) ) {
		return $content;
	}
	$GLOBALS['eawi_once'] = false;
	$c                    = wp_unslash( $content );
	$f                    = EAWI_Splicer::find_blocks( $c );
	foreach ( $f['blocks'] as $i => $b ) {
		if ( 'ea-weekly-20261109' === $b['id'] && $i > 0 ) {
			$prev = $f['blocks'][ $i - 1 ];
			$c    = substr( $c, 0, $prev['end'] ) . "\n<p>&nbsp;</p>\n" . substr( $c, $b['start'] );
		}
	}
	return wp_slash( $c );
};
add_filter( 'content_save_pre', $gap_filter, 999 );
$r = EAWI_Importer::execute( $p );
remove_filter( 'content_save_pre', $gap_filter, 999 );
t( $p['importable'] && ! $r['ok'] && false !== strpos( $r['error'], '週と週の間' ) && false !== strpos( $r['error'], '戻しました' ), 'S15 触れていない週の間が保存時に変わったら、失敗として取り込み前に戻す', $r['error'] ?? json_encode( $r, JSON_UNESCAPED_UNICODE ) );
t( fresh( $copy->ID )->post_content === $pre15, 'S15 記事は取り込み前の内容に戻っている' );

// S16: リビジョンが残らない設定 → 取り込まない
remove_post_type_support( 'report', 'revisions' );
$p = EAWI_Importer::prepare( '2026-11-30', EAWI_Importer::MODE_TEST_EXISTING, $copy->ID );
t( ! $p['importable'] && false !== strpos( implode( ' ', $p['blocking'] ), 'リビジョンが残らない' ), 'S16 リビジョンが残らない設定なら取り込まない', json_encode( $p['blocking'], JSON_UNESCAPED_UNICODE ) );
$p = EAWI_Importer::prepare( '2026-12-07', EAWI_Importer::MODE_TEST_EXISTING, $copy->ID );
t( $p['importable'] && 'noop' === $p['plan']['action'], 'S16 同じ内容で記事を変えないときは、リビジョンの設定に関係なく「変更しません」', json_encode( $p['blocking'] ?? array(), JSON_UNESCAPED_UNICODE ) );
add_post_type_support( 'report', 'revisions' );

// S16b: リビジョンの保存数の上限が小さい（1件）→ 取り込み前のリビジョンが保存の時に消えるため、取り込まない
$keep1 = function () {
	return 1;
};
add_filter( 'wp_revisions_to_keep', $keep1 );
$p = EAWI_Importer::prepare( '2026-11-30', EAWI_Importer::MODE_TEST_EXISTING, $copy->ID );
remove_filter( 'wp_revisions_to_keep', $keep1 );
t( ! $p['importable'] && false !== strpos( implode( ' ', $p['blocking'] ), '上限' ), 'S16b リビジョンの保存数の上限が1件なら取り込まない', json_encode( $p['blocking'], JSON_UNESCAPED_UNICODE ) );
$keep2 = function () {
	return 2;
};
add_filter( 'wp_revisions_to_keep', $keep2 );
$p  = EAWI_Importer::prepare( '2026-11-30', EAWI_Importer::MODE_TEST_EXISTING, $copy->ID );
$r  = EAWI_Importer::execute( $p );
$pr = ! empty( $r['revisions']['pre_import_id'] ) ? get_post( $r['revisions']['pre_import_id'] ) : null;
remove_filter( 'wp_revisions_to_keep', $keep2 );
t( $p['importable'] && $r['ok'] && 'replace' === $r['action'] && $pr && $pr->post_content === $pre15, 'S16b 上限が2件なら取り込み、取り込み前のリビジョンも残る', json_encode( $r['revisions'] ?? $r, JSON_UNESCAPED_UNICODE ) );

// S17: 本番モードで月号を「公開」で作る（前月号が無い月: 10月号）
$p = EAWI_Importer::prepare( '2026-10-26', EAWI_Importer::MODE_AUTO );
t( $p['importable'] && 'create' === $p['plan']['action'] && 0 === $p['create']['prev_post_id'] && 0 === $p['create']['thumbnail_id'], 'S17 prepare: 10月号を新規作成（前月号が無いので見出し画像なし・作成者は現在のユーザー）', json_encode( $p['blocking'] ?? array(), JSON_UNESCAPED_UNICODE ) );
$r     = EAWI_Importer::execute( $p, 'publish' );
$oct   = $r['ok'] ? fresh( $r['post_id'] ) : null;
$terms = $oct ? array_map( 'intval', wp_get_object_terms( $oct->ID, 'group', array( 'fields' => 'ids' ) ) ) : array();
t( $r['ok'] && $oct && 'publish' === $oct->post_status && '202610' === $oct->post_name && '2026年10月｜指標・要人発言' === $oct->post_title && $oct->post_content === $p['block'] && array( 295 ) === $terms && 1 === (int) $oct->post_author, 'S17 結果: 公開の10月号（タイトル・slug・本文・ターム295・作成者）', json_encode( $r, JSON_UNESCAPED_UNICODE ) );
t( $oct && count( wp_get_post_revisions( $oct->ID ) ) >= 1 && ! empty( $r['cache']['cleared'] ), 'S17 公開にした時点でリビジョンがあり、キャッシュ削除を呼んだ' );
$resp = wp_remote_get( 'http://127.0.0.1:8080/report/202610/', array( 'timeout' => 20 ) );
t( ! is_wp_error( $resp ) && 200 === (int) wp_remote_retrieve_response_code( $resp ) && false !== strpos( wp_remote_retrieve_body( $resp ), 'data-ea-report-meta="ea-weekly-20261026"' ), 'S17 公開ページに10/26週が表示される' );

// S18: 週の一覧（GitHubに台帳がある週を新しい順。初期値は最新の週）
$weeks  = EAWI_Source::available_weeks( true );
$sorted = $weeks;
rsort( $sorted );
t( $weeks && $weeks === $sorted && in_array( '2026-12-07', $weeks, true ) && $weeks[0] >= '2026-12-07', 'S18 週の一覧は新しい順で、12/7週を含む', implode( ',', $weeks ) );
$_POST                     = array();
$_REQUEST                  = array();
$_SERVER['REQUEST_METHOD'] = 'GET';
ob_start();
EAWI_Admin::render();
$form = ob_get_clean();
t( $weeks && preg_match( '/<option value="([0-9-]+)"([^>]*)>([^<]*)<\/option>/u', $form, $om ) && $om[1] === $weeks[0] && false !== strpos( $om[2], 'selected' ) && false !== strpos( $om[3], '（最新）' ), 'S18 最初の画面: 最新の週が初期値で「（最新）」と表示される', $om[0] ?? '' );

// S19: 本番モードで月号を新しく作るときの確認画面（前月号が無い9月号）を管理画面として描画する
wp_set_current_user( 1 );
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST                     = array( 'eawi_step' => 'prepare', '_wpnonce' => wp_create_nonce( 'eawi_prepare' ), 'eawi_week' => '2026-09-28', 'eawi_mode' => 'auto' );
$_REQUEST                  = $_POST;
$w0                        = count( $GLOBALS['eawi_php_warnings'] );
ob_start();
EAWI_Admin::render();
$html19 = ob_get_clean();
t( false !== strpos( $html19, '新しい月号の本文をこの週にします' ) && false !== strpos( $html19, 'name="eawi_status" value="publish"' ) && false === stripos( $html19, 'Undefined' ) && count( $GLOBALS['eawi_php_warnings'] ) === $w0, 'S19 月号を作るときの確認画面（下書き／公開の選択）を、PHPの警告なしで表示する', implode( ' | ', array_slice( $GLOBALS['eawi_php_warnings'], $w0 ) ) );
$_POST = $_REQUEST = array();

t( 0 === count( $GLOBALS['eawi_php_warnings'] ), '全体: プラグインのPHPの警告・注意が0件', implode( ' | ', array_slice( $GLOBALS['eawi_php_warnings'], 0, 5 ) ) );

$n = count( $GLOBALS['eawi_results'] );
if ( $n < 50 ) {
	fwrite( STDOUT, "FAILED: 確認の件数が少なすぎます（{$n}件）。テストが途中で止まった可能性\n" );
	exit( 1 );
}
fwrite( STDOUT, $GLOBALS['eawi_failed'] ? "FAILED: {$GLOBALS['eawi_failed']} / $n\n" : "ALL PASSED ($n)\n" );
if ( $GLOBALS['eawi_failed'] ) {
	exit( 1 );
}
