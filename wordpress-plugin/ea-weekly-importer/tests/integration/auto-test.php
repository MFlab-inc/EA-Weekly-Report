<?php
/**
 * 自動取り込み（1.1.0〜）の結合テスト。実際の WordPress・WP Fastest Cache・MySQL の上で、
 * raw.githubusercontent.com の実ファイルを取得して確かめる（本番サイトには一切アクセスしない）。
 *
 * 3段階に分けて `wp eval-file auto-test.php <a|b|c> --user=admin` で実行し、段階の間でワークフローが
 * `wp cron event run eawi_auto_check`（ログインしたユーザーがいない、本物の予約実行の経路）を実行する。
 *   a: 設定・予約・OFF・時間帯の外・お知らせだけ → 「自動で取り込む」にして、土曜 12/5 に時刻を合わせる
 *   （予約実行 1回目は wp cron event run: 12月号が無いので、12/7週で12月号を作る）
 *   b: 12月号の作成を確かめ、12月号を公開して、土曜 12/12 に時刻を合わせる
 *   （ワークフローが12月号の公開ページを開いてキャッシュを作る → 予約実行 2回目は本物の wp-cron.php への HTTP の
 *    リクエスト: 12/14週を先頭に追加。この環境はページ表示をきっかけにした予約実行を止めてある＝DISABLE_WP_CRON）
 *   c: 追加・キャッシュ削除・同じ内容・作り直し・手で直した週・記録の無い週・消された週・HOLD・権限・ロック・
 *      生成前の週と日曜18時の知らせ・管理画面・削除時の後片付け
 * 前提（ワークフローで用意）: setup.php（ターム295・見出し画像・11月号）、/tmp/eawi-fixtures の実ファイル
 * （ea-weekly-20261207.html、ea-weekly-20261214.html、ledger-2026-12-14.json）。
 */

$GLOBALS['eawi_results']      = array();
$GLOBALS['eawi_failed']       = 0;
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
function info( $text ) {
	fwrite( STDOUT, "INFO $text\n" );
}
function by_slug( $slug ) {
	$p = get_posts( array( 'post_type' => 'report', 'name' => $slug, 'post_status' => array( 'publish', 'draft', 'private', 'pending' ), 'numberposts' => 1, 'suppress_filters' => true ) );
	return $p ? $p[0] : null;
}
function fresh( $id ) {
	clean_post_cache( $id );
	return get_post( $id );
}
function mails() {
	wp_cache_delete( 'eawi_test_mails', 'options' );
	wp_cache_delete( 'alloptions', 'options' );
	$m = get_option( 'eawi_test_mails', array() );
	return is_array( $m ) ? $m : array();
}
function clear_mails() {
	update_option( 'eawi_test_mails', array(), false );
}
function set_now( $t ) {
	update_option( 'eawi_test_now', $t );
}
function fixture_block( $ymd, $from = null, $to = null ) {
	$html = file_get_contents( "/tmp/eawi-fixtures/ea-weekly-$ymd.html" );
	if ( null !== $from ) {
		$html = str_replace( $from, $to, $html );
	}
	$n = EAWI_Splicer::normalize_incoming( $html, $ymd );
	return $n['ok'] ? $n['block'] : null;
}
function block_in( $content, $ymd ) {
	$f = EAWI_Splicer::find_blocks( $content );
	foreach ( $f['blocks'] as $b ) {
		if ( 'ea-weekly-' . $ymd === $b['id'] ) {
			return substr( $content, $b['start'], $b['end'] - $b['start'] );
		}
	}
	return null;
}
function block_ids( $content ) {
	$f = EAWI_Splicer::find_blocks( $content );
	return array_map( function ( $b ) { return $b['id']; }, $f['blocks'] );
}
function auto_user() {
	$u = get_user_by( 'login', 'autoadmin' );
	return $u ? $u : null;
}
function last_log() {
	$l = EAWI_Auto::log_entries();
	return $l ? $l[0] : array();
}
function finish( $min ) {
	t( 0 === count( $GLOBALS['eawi_php_warnings'] ), '全体: プラグインのPHPの警告・注意が0件', implode( ' | ', array_slice( $GLOBALS['eawi_php_warnings'], 0, 5 ) ) );
	$n = count( $GLOBALS['eawi_results'] );
	if ( $n < $min ) {
		fwrite( STDOUT, "FAILED: 確認の件数が少なすぎます（{$n}件）。テストが途中で止まった可能性\n" );
		exit( 1 );
	}
	fwrite( STDOUT, $GLOBALS['eawi_failed'] ? "FAILED: {$GLOBALS['eawi_failed']} / $n\n" : "ALL PASSED ($n)\n" );
	if ( $GLOBALS['eawi_failed'] ) {
		exit( 1 );
	}
}

$phase = isset( $args[0] ) ? $args[0] : '';
wp_set_current_user( 1 );
$cache_file_dec = WP_CONTENT_DIR . '/cache/all/report/202612/index.html';

if ( 'a' === $phase ) {
	// 自動取り込みを実行するユーザー（管理者）と、権限の無いユーザー
	$uid = wp_insert_user( array( 'user_login' => 'autoadmin', 'user_pass' => wp_generate_password( 24 ), 'user_email' => 'autoadmin@example.invalid', 'role' => 'administrator', 'display_name' => '自動取り込み担当' ) );
	$eid = wp_insert_user( array( 'user_login' => 'editor1', 'user_pass' => wp_generate_password( 24 ), 'user_email' => 'editor1@example.invalid', 'role' => 'editor' ) );
	t( ! is_wp_error( $uid ) && ! is_wp_error( $eid ), '前提: 管理者 autoadmin と編集者 editor1 を作った' );
	clear_mails();

	// A0 設定と予約
	$s = EAWI_Auto::settings();
	t( 'off' === $s['mode'] && false === wp_next_scheduled( EAWI_Auto::HOOK ), 'A0 初期状態は OFF で、予約も無い' );
	t( false !== has_action( 'init', array( 'EAWI_Auto', 'ensure_schedule' ) ) && false !== has_action( EAWI_Auto::HOOK, array( 'EAWI_Auto', 'cron' ) ), 'A0 init で予約を確かめ、予約の処理が登録されている' );
	$r = EAWI_Auto::save_settings( 'notify', 'draft', '', $uid );
	$s = EAWI_Auto::settings();
	t( $r['ok'] && 'notify' === $s['mode'] && (int) $uid === (int) $s['user_id'] && 'autoadmin@example.invalid' === $s['email'] && false !== wp_next_scheduled( EAWI_Auto::HOOK ), 'A0 「お知らせだけ」で保存 → 予約される（通知先は空欄なら保存したユーザーのアドレス）', wp_json_encode( $r ) );
	$ev = wp_get_scheduled_event( EAWI_Auto::HOOK );
	t( $ev && 'hourly' === $ev->schedule, 'A0 予約は1時間ごと' );
	$r = EAWI_Auto::save_settings( 'off', 'draft', '', $uid );
	t( $r['ok'] && false === wp_next_scheduled( EAWI_Auto::HOOK ), 'A0 OFF で保存 → 予約が消える' );
	$r1 = EAWI_Auto::save_settings( 'bogus', 'draft', '', $uid );
	$r2 = EAWI_Auto::save_settings( 'notify', 'private', '', $uid );
	$r3 = EAWI_Auto::save_settings( 'notify', 'draft', 'not-an-email', $uid );
	$r4 = EAWI_Auto::save_settings( 'notify', 'draft', '', $eid );
	t( ! $r1['ok'] && ! $r2['ok'] && ! $r3['ok'] && ! $r4['ok'] && 'off' === EAWI_Auto::settings()['mode'], 'A0 正しくない設定・メール・権限の無いユーザーでは保存しない' );
	EAWI_Auto::save_settings( 'notify', 'draft', '', $uid );
	deactivate_plugins( 'ea-weekly-importer/ea-weekly-importer.php' );
	t( false === wp_next_scheduled( EAWI_Auto::HOOK ) && 'notify' === EAWI_Auto::settings()['mode'], 'A0 プラグインを無効化 → 予約が消える（設定はそのまま）' );
	activate_plugin( 'ea-weekly-importer/ea-weekly-importer.php' );
	EAWI_Auto::ensure_schedule();
	t( false !== wp_next_scheduled( EAWI_Auto::HOOK ) && 'notify' === EAWI_Auto::settings()['mode'], 'A0 有効化し直すと、予約し直して元どおり動く' );
	// HTMLをそのまま保存する権限が無くなっても、OFF にはできる（ほかの設定には権限が要る）
	$deny = function ( $caps, $cap ) {
		return 'unfiltered_html' === $cap ? array( 'do_not_allow' ) : $caps;
	};
	add_filter( 'map_meta_cap', $deny, 10, 2 );
	$r_off = EAWI_Auto::save_settings( 'off', 'draft', '', $uid );
	$r_on  = EAWI_Auto::save_settings( 'notify', 'draft', '', $uid );
	remove_filter( 'map_meta_cap', $deny, 10 );
	t( $r_off['ok'] && ! $r_on['ok'] && 'off' === EAWI_Auto::settings()['mode'] && false === wp_next_scheduled( EAWI_Auto::HOOK ), 'A0 unfiltered_html が無くても OFF にはできる（お知らせだけ・自動にはできない）' );
	EAWI_Auto::save_settings( 'notify', 'draft', '', $uid );
	wp_clear_scheduled_hook( EAWI_Auto::HOOK );
	EAWI_Auto::ensure_schedule();
	t( false !== wp_next_scheduled( EAWI_Auto::HOOK ), 'A0 予約が消えていても（zipで入れ替えた後など）、init の確認で予約し直す' );

	// A1 OFF では何もしない（GitHub への取得もしない）
	EAWI_Auto::save_settings( 'off', 'draft', '', $uid );
	set_now( '2026-12-05 10:00' );
	$GLOBALS['eawi_test_http'] = 0;
	$r                         = EAWI_Auto::run( 'cron' );
	t( 'skipped' === $r['result'] && 0 === $GLOBALS['eawi_test_http'] && ! mails(), 'A1 OFF → 何もしない（取得もメールもしない）' );

	// A11 時間帯の外（月曜6時以降・平日）では取り込まない
	EAWI_Auto::save_settings( 'notify', 'draft', '', $uid );
	set_now( '2026-12-07 06:00' );
	clear_mails();
	$r = EAWI_Auto::run( 'cron' );
	$m = mails();
	t( 'skipped' === $r['result'] && null === by_slug( '202612' ) && 1 === count( $m ) && false !== strpos( $m[0]['subject'], '12/7週がまだ記事に入っていません' ), 'A11 月曜6:00 → 時間帯の外（取り込まない。記事に無いので期限の知らせだけ送る）', $m ? $m[0]['subject'] : '' );
	// 水曜: 作り直しの確認（3時間に1回）だけ行う。期限の知らせは月曜に送ったので、もう送らない
	set_now( '2026-12-09 12:00' );
	clear_mails();
	$r = EAWI_Auto::run( 'cron' );
	t( 'skipped' === $r['result'] && null === by_slug( '202612' ) && ! mails(), 'A11 水曜 → 取り込まない（記事も作らない・メールもしない）' );
	set_now( '2026-12-09 13:00' );
	$GLOBALS['eawi_test_http'] = 0;
	$r                         = EAWI_Auto::run( 'cron' );
	t( 'skipped' === $r['result'] && 0 === $GLOBALS['eawi_test_http'], 'A11 水曜・前の確認から3時間以内 → GitHub には取りに行かない' );

	// A2 お知らせだけ（土曜 12/5 → 12/7週。12月号が無いので作ることになる）
	set_now( '2026-12-05 10:00' );
	clear_mails();
	$r  = EAWI_Auto::run( 'cron' );
	$m  = mails();
	$m0 = $m ? $m[0] : array( 'subject' => '', 'message' => '', 'to' => '' );
	t( 'would_import' === $r['result'] && '2026-12-07' === $r['week'] && $r['notified'], 'A2 お知らせだけ → 取り込める状態として知らせた', wp_json_encode( $r, JSON_UNESCAPED_UNICODE ) );
	t( 1 === count( $m ) && 'autoadmin@example.invalid' === $m0['to'] && false !== strpos( $m0['subject'], '12/7週' ) && false !== strpos( $m0['message'], '新しく作ります' ) && false !== strpos( $m0['message'], '「お知らせだけ」' ) && false !== strpos( $m0['message'], 'PUBLISH_READY' ), 'A2 メールの中身（週・月号を作ること・お知らせだけであること・判定）', $m0['subject'] );
	t( null === by_slug( '202612' ), 'A2 記事は作っていない' );
	$r = EAWI_Auto::run( 'cron' );
	t( 'would_import' === $r['result'] && ! $r['notified'] && 1 === count( mails() ), 'A2 2回目 → 同じ知らせは送らない' );
	$st = EAWI_Auto::states();
	t( isset( $st['2026-12-07']['last_result'] ) && 'would_import' === $st['2026-12-07']['last_result'], 'A2 週ごとの記録が残る' );
	$ll = last_log();
	t( isset( $ll['result'], $ll['count'] ) && 'would_import' === $ll['result'] && 2 === (int) $ll['count'], 'A2 記録は同じ結果を1行にまとめる', wp_json_encode( $ll, JSON_UNESCAPED_UNICODE ) );

	// 「自動で取り込む」にして、予約実行（ワークフロー側）に渡す
	$r = EAWI_Auto::save_settings( 'import', 'draft', '', $uid );
	t( $r['ok'] && 'import' === EAWI_Auto::settings()['mode'] && false !== wp_next_scheduled( EAWI_Auto::HOOK ), 'A2 「自動で取り込む」にした' );
	clear_mails();
	finish( 20 );
} elseif ( 'b' === $phase ) {
	// 予約実行 1回目（ログインしたユーザーがいない）の結果: 12/7週で12月号を作った
	$u   = auto_user();
	$m   = mails();
	$m0  = $m ? $m[0] : array( 'subject' => '', 'message' => '' );
	$dec = by_slug( '202612' );
	$nov = by_slug( '202611' );
	t( 1 === count( $m ) && false !== strpos( $m0['subject'], '取り込みました' ) && false !== strpos( $m0['message'], 'まだ公開されていません' ), 'B1 予約実行で取り込み、メールで知らせた（下書きの月号なので公開を促す）', $m0['subject'] );
	t( $dec && 'draft' === $dec->post_status && '2026年12月｜指標・要人発言' === $dec->post_title, 'B1 12月号を下書きで作った（設定どおり）' );
	$expected = fixture_block( '20261207' );
	t( $dec && $expected && $dec->post_content === $expected, 'B1 本文は週報HTMLと1バイトも違わない（予約実行でも保存時にHTMLを削られない）' );
	t( $dec && array( 295 ) === array_map( 'intval', wp_get_object_terms( $dec->ID, 'group', array( 'fields' => 'ids' ) ) ) && (int) get_post_thumbnail_id( $dec ) === (int) get_post_thumbnail_id( $nov ) && (int) $dec->post_author === (int) $nov->post_author, 'B1 グループ（ターム295）・見出し画像・作成者は前月号どおり' );
	$rec = EAWI_Auto::imported();
	t( $dec && isset( $rec['2026-12-07'] ) && (int) $dec->ID === (int) $rec['2026-12-07']['post_id'] && 'auto' === $rec['2026-12-07']['by'] && hash( 'sha256', $expected ) === $rec['2026-12-07']['saved_sha'], 'B1 取り込みの記録が残る（自動・保存後の内容）' );
	$ll = last_log();
	t( isset( $ll['result'] ) && 'imported' === $ll['result'] && 'cron' === $ll['context'] && ! empty( $ll['notified'] ), 'B1 管理画面の記録（予約実行・取り込み・メール送信）' );
	$ac = get_option( 'eawi_test_after_cron' );
	t( is_array( $ac ) && 0 === (int) $ac['user'] && true === $ac['kses'] && 'wp-cli' === $ac['via'], 'B1 予約の処理の後は、ユーザーが元（0）に戻り、HTMLを削る処理も元に戻っている（wp cron event run）', wp_json_encode( $ac ) );
	t( (int) get_option( EAWI_Auto::OPT_TICK ) > 0, 'B1 予約の処理が動いた時刻を記録した' );
	// 参考: ログインしたユーザーがいない状態で同じHTMLを保存すると WordPress が削るか（この結合テストの確認が意味を持つか）
	wp_set_current_user( 0 );
	$probe = wp_insert_post( array( 'post_type' => 'report', 'post_status' => 'private', 'post_title' => 'kses probe', 'post_content' => wp_slash( $expected ) ) );
	wp_set_current_user( 1 );
	$probe_post = $probe ? get_post( $probe ) : null;
	info( 'ログインしたユーザーがいない状態で保存すると、本文は ' . ( $probe_post && $probe_post->post_content === $expected ? '変わらない（この環境では削られない）' : '削られる・変わる（＝自動取り込みが管理者として保存している意味がある）' ) );
	if ( $probe ) {
		wp_delete_post( $probe, true );
	}

	// 12月号を公開する（しょうさんの操作を模す）→ 土曜 12/12 に時刻を合わせる
	wp_update_post( array( 'ID' => $dec->ID, 'post_status' => 'publish' ) );
	t( 'publish' === fresh( $dec->ID )->post_status, 'B2 12月号を公開した' );
	set_now( '2026-12-12 10:00' );
	clear_mails();
	update_option( 'eawi_test_rev_count_dec', count( wp_get_post_revisions( $dec->ID ) ) );
	finish( 8 );
} elseif ( 'c' === $phase ) {
	$u        = auto_user();
	$dec      = by_slug( '202612' );
	$b1214    = fixture_block( '20261214' );
	$b1207    = fixture_block( '20261207' );
	$m        = mails();
	$m0       = $m ? $m[0] : array( 'subject' => '', 'message' => '' );
	$content  = fresh( $dec->ID )->post_content;
	$rev_prev = (int) get_option( 'eawi_test_rev_count_dec' );

	// C1 予約実行 2回目: 12/14週を先頭に追加
	t( 1 === count( $m ) && '[EA週報 自動取り込み] 12/14週：取り込みました' === $m0['subject'] && false !== strpos( $m0['message'], '取り込み前の内容: リビジョン' ), 'C1 予約実行で12/14週を取り込み、メールで知らせた（取り込み前のリビジョンの案内つき）', $m0['subject'] );
	t( array( 'ea-weekly-20261214', 'ea-weekly-20261207' ) === block_ids( $content ), 'C1 12/14週を先頭に追加した', implode( ',', block_ids( $content ) ) );
	t( block_in( $content, '20261214' ) === $b1214 && block_in( $content, '20261207' ) === $b1207, 'C1 追加した週も既存の週も、週報HTMLと1バイトも違わない' );
	t( count( wp_get_post_revisions( $dec->ID ) ) >= $rev_prev + 1, 'C1 リビジョンが増えた（取り込み前の内容が残る）', sprintf( '%d → %d', $rev_prev, count( wp_get_post_revisions( $dec->ID ) ) ) );
	clearstatcache();
	t( ! file_exists( $cache_file_dec ), 'C1 12月号のキャッシュファイル（WP Fastest Cache）を削除した' );
	$rec = EAWI_Auto::imported();
	t( isset( $rec['2026-12-14'] ) && 'auto' === $rec['2026-12-14']['by'] && hash( 'sha256', $b1214 ) === $rec['2026-12-14']['source_sha'], 'C1 取り込みの記録' );
	$ac = get_option( 'eawi_test_after_cron' );
	t( is_array( $ac ) && 0 === (int) $ac['user'] && true === $ac['kses'] && 'wp-cron.php' === $ac['via'], 'C1 本物の wp-cron.php で動き、処理の後はユーザー（0）とHTMLを削る処理が元に戻っている', wp_json_encode( $ac ) );
	t( false === get_option( EAWI_Auto::OPT_LOCK ), 'C1 ロックは残っていない' );

	// C2 もう一度 → 同じ内容なので何もしない・知らせない
	clear_mails();
	$r = EAWI_Auto::run( 'cron' );
	t( 'noop' === $r['result'] && ! mails() && fresh( $dec->ID )->post_content === $content, 'C2 同じ内容 → 変更なし・メールなし' );

	// C3 週報が作り直された → 前回のままの週なので差し替える
	update_option( 'eawi_test_html_patch', array( 'week' => '2026-12-14', 'from' => '作成日：', 'to' => '作成日（作り直し1）：' ) );
	$b_v1 = fixture_block( '20261214', '作成日：', '作成日（作り直し1）：' );
	t( $b_v1 && $b_v1 !== $b1214, '前提: 作り直しを模した週報（作成日の表示だけが違う）' );
	clear_mails();
	$r       = EAWI_Auto::run( 'cron' );
	$content = fresh( $dec->ID )->post_content;
	$m       = mails();
	t( 'imported' === $r['result'] && block_in( $content, '20261214' ) === $b_v1 && block_in( $content, '20261207' ) === $b1207 && 1 === count( $m ) && false !== strpos( $m[0]['message'], '同じ週を差し替え' ), 'C3 作り直し → その週だけ差し替え、メールで知らせた', wp_json_encode( $r, JSON_UNESCAPED_UNICODE ) );

	// C4 記事の中の週を手で直した後に、週報がまた作り直された → 上書きしない・知らせる
	$hand    = str_replace( '作成日（作り直し1）：', '作成日（手で直した）：', $content );
	wp_update_post( wp_slash( array( 'ID' => $dec->ID, 'post_content' => $hand ) ) );
	update_option( 'eawi_test_html_patch', array( 'week' => '2026-12-14', 'from' => '作成日：', 'to' => '作成日（作り直し2）：' ) );
	clear_mails();
	$r = EAWI_Auto::run( 'cron' );
	$m = mails();
	t( 'manual_needed' === $r['result'] && fresh( $dec->ID )->post_content === $hand && 1 === count( $m ) && false !== strpos( $m[0]['message'], '手で直されています' ), 'C4 手で直した週は上書きせず、メールで知らせた', wp_json_encode( $r, JSON_UNESCAPED_UNICODE ) );
	$r = EAWI_Auto::run( 'cron' );
	t( 'manual_needed' === $r['result'] && 1 === count( mails() ), 'C4 2回目 → 同じ知らせは送らない' );

	// C5 週報は前回取り込んだときのまま（作り直し1）・記事の中だけ手で直した → そのまま（知らせない）
	update_option( 'eawi_test_html_patch', array( 'week' => '2026-12-14', 'from' => '作成日：', 'to' => '作成日（作り直し1）：' ) );
	clear_mails();
	$r = EAWI_Auto::run( 'cron' );
	t( 'kept_hand_edit' === $r['result'] && ! mails() && fresh( $dec->ID )->post_content === $hand, 'C5 手で直しただけ → そのまま・メールなし' );

	// C6 管理画面の「取り込む」で入れ替える → 記録が更新され、次からは自動で扱える
	update_option( 'eawi_test_html_patch', array( 'week' => '2026-12-14', 'from' => '作成日：', 'to' => '作成日（作り直し2）：' ) );
	$b_v2 = fixture_block( '20261214', '作成日：', '作成日（作り直し2）：' );
	$p    = EAWI_Importer::prepare( '2026-12-14', EAWI_Importer::MODE_AUTO );
	$x    = EAWI_Importer::execute( $p );
	$rec  = EAWI_Auto::imported();
	t( $x['ok'] && 'replace' === $x['action'] && 'manual' === $rec['2026-12-14']['by'] && hash( 'sha256', $b_v2 ) === $rec['2026-12-14']['source_sha'], 'C6 手動の取り込みも記録に残る', wp_json_encode( $x['action'] ?? $x, JSON_UNESCAPED_UNICODE ) );
	clear_mails();
	$r = EAWI_Auto::run( 'cron' );
	t( 'noop' === $r['result'] && ! mails(), 'C6 その後の確認 → 変更なし' );

	// C7 取り込みの記録が無い週（1.0.x で取り込んだ週など）が作り直された → 上書きしない・知らせる
	$recs = EAWI_Auto::imported();
	unset( $recs['2026-12-14'] );
	update_option( EAWI_Auto::OPT_IMPORTED, $recs, false );
	update_option( 'eawi_test_html_patch', array( 'week' => '2026-12-14', 'from' => '作成日：', 'to' => '作成日（作り直し3）：' ) );
	$before = fresh( $dec->ID )->post_content;
	clear_mails();
	$r = EAWI_Auto::run( 'cron' );
	$m = mails();
	t( 'manual_needed' === $r['result'] && fresh( $dec->ID )->post_content === $before && 1 === count( $m ) && false !== strpos( $m[0]['message'], '記録がありません' ), 'C7 記録の無い週は上書きせず、メールで知らせた' );

	// C8 同じ週報を取り込んだ後に、記事からその週が消された → 入れ直さない・知らせる
	update_option( 'eawi_test_html_patch', array( 'week' => '2026-12-14', 'from' => '作成日：', 'to' => '作成日（作り直し4）：' ) );
	$p = EAWI_Importer::prepare( '2026-12-14', EAWI_Importer::MODE_AUTO );
	$x = EAWI_Importer::execute( $p );
	t( $x['ok'], '前提: 作り直し4 を手動で取り込んだ' );
	wp_update_post( wp_slash( array( 'ID' => $dec->ID, 'post_content' => $b1207 ) ) );
	clear_mails();
	$r = EAWI_Auto::run( 'cron' );
	$m = mails();
	t( 'manual_needed' === $r['result'] && fresh( $dec->ID )->post_content === $b1207 && 1 === count( $m ) && false !== strpos( $m[0]['message'], '消された' ), 'C8 消された週は入れ直さず、メールで知らせた' );
	update_option( 'eawi_test_html_patch', array( 'week' => '2026-12-14', 'from' => '作成日：', 'to' => '作成日（作り直し4b）：' ) );
	clear_mails();
	$r = EAWI_Auto::run( 'cron' );
	t( 'manual_needed' === $r['result'] && fresh( $dec->ID )->post_content === $b1207 && 1 === count( mails() ), 'C8 消された週は、週報が作り直されても入れ直さない（知らせる）', wp_json_encode( $r, JSON_UNESCAPED_UNICODE ) );

	// C8b 月号を編集画面で開いている人がいる → 今回は見送る（知らせない）。閉じたら取り込む
	update_option( 'eawi_test_html_patch', array( 'week' => '2026-12-14', 'from' => '作成日：', 'to' => '作成日（作り直し5a）：' ) );
	$x = EAWI_Importer::execute( EAWI_Importer::prepare( '2026-12-14', EAWI_Importer::MODE_AUTO ) );
	t( $x['ok'] && 'insert' === $x['action'], '前提: 消された週を手で取り込み直した', wp_json_encode( $x['action'] ?? $x ) );
	update_option( 'eawi_test_html_patch', array( 'week' => '2026-12-14', 'from' => '作成日：', 'to' => '作成日（作り直し5）：' ) );
	$b_before_lock = fresh( $dec->ID )->post_content;
	update_post_meta( $dec->ID, '_edit_lock', time() . ':1' );
	clear_mails();
	$r = EAWI_Auto::run( 'cron' );
	t( 'editing' === $r['result'] && fresh( $dec->ID )->post_content === $b_before_lock && ! mails(), 'C8b 編集画面で開いている → 書き込まず、メールもしない', wp_json_encode( $r, JSON_UNESCAPED_UNICODE ) );
	update_post_meta( $dec->ID, '_edit_lock', ( time() - 600 ) . ':1' );
	$r = EAWI_Auto::run( 'cron' );
	$b_v5 = fixture_block( '20261214', '作成日：', '作成日（作り直し5）：' );
	t( 'imported' === $r['result'] && block_in( fresh( $dec->ID )->post_content, '20261214' ) === $b_v5, 'C8b 編集画面を閉じた（ロックが古い）→ 取り込む', wp_json_encode( $r, JSON_UNESCAPED_UNICODE ) );

	// C8c 取り込んだ後の確認で、ほかの週が保存時に変わっていた → 取り込み前に戻し、すぐ知らせ、この週の自動の書き込みを止める
	$before_fail = fresh( $dec->ID )->post_content;
	update_option( 'eawi_test_html_patch', array( 'week' => '2026-12-14', 'from' => '作成日：', 'to' => '作成日（作り直し6）：' ) );
	update_option( 'eawi_test_alter_once', array( 'from' => '作成日：', 'to' => '作成日（保存時に変化）：' ) ); // 12/7週だけにある文字列
	clear_mails();
	$r = EAWI_Auto::run( 'cron' );
	$m = mails();
	t( 'failed' === $r['result'] && fresh( $dec->ID )->post_content === $before_fail && 1 === count( $m ) && false !== strpos( $m[0]['subject'], '取り込みを止めました' ), 'C8c 書き込んだ後の確認で失敗 → 元に戻し、すぐメールで知らせた', wp_json_encode( $r, JSON_UNESCAPED_UNICODE ) );
	$r = EAWI_Auto::run( 'cron' );
	$m = mails();
	t( 'halted' === $r['result'] && fresh( $dec->ID )->post_content === $before_fail && 2 === count( $m ), 'C8c 次の確認 → この週の自動の書き込みは止めたまま（1回だけ知らせる）', wp_json_encode( $r, JSON_UNESCAPED_UNICODE ) );
	$r = EAWI_Auto::run( 'cron' );
	t( 'halted' === $r['result'] && 2 === count( mails() ), 'C8c 止めたまま・同じ知らせは送らない' );
	$p = EAWI_Importer::prepare( '2026-12-14', EAWI_Importer::MODE_AUTO );
	$x = EAWI_Importer::execute( $p );
	$r = EAWI_Auto::run( 'cron' );
	t( $x['ok'] && 'noop' === $r['result'], 'C8c 管理画面から手で取り込むと、自動の取り込みも再開する', wp_json_encode( $r, JSON_UNESCAPED_UNICODE ) );

	// C8d 月号を新しく作る週で、同じ月号がゴミ箱にある → 新しく作らない
	$trashed = wp_insert_post( array( 'post_type' => 'report', 'post_status' => 'publish', 'post_name' => '202610', 'post_title' => '2026年10月｜指標・要人発言', 'post_content' => 'x' ) );
	wp_trash_post( $trashed );
	set_now( '2026-10-24 10:00' );
	clear_mails();
	$r = EAWI_Auto::run( 'cron' );
	$m = mails();
	t( 'manual_needed' === $r['result'] && '2026-10-26' === $r['week'] && null === by_slug( '202610' ) && 1 === count( $m ) && false !== strpos( $m[0]['message'], 'ゴミ箱' ), 'C8d ゴミ箱に同じ月号 → 新しく作らず、メールで知らせた', wp_json_encode( $r, JSON_UNESCAPED_UNICODE ) );
	wp_delete_post( $trashed, true );

	// C8e slug は違うが同じタイトルの月号らしき記事がある → 新しく作らない
	$look = wp_insert_post( array( 'post_type' => 'report', 'post_status' => 'draft', 'post_name' => 'oct-report', 'post_title' => '2026年10月｜指標・要人発言', 'post_content' => 'x' ) );
	clear_mails();
	$r = EAWI_Auto::run( 'cron' );
	$m = mails();
	t( 'manual_needed' === $r['result'] && null === by_slug( '202610' ) && 1 === count( $m ) && false !== strpos( $m[0]['message'], '同じタイトル' ), 'C8e 同じタイトルの記事がある → 新しく作らず、メールで知らせた', wp_json_encode( $r, JSON_UNESCAPED_UNICODE ) );
	wp_delete_post( $look, true );

	// C8f 「公開で作る」設定でも、月号を作るときの注意（前月号が無い 等）があれば下書きで作る
	EAWI_Auto::save_settings( 'import', 'publish', '', $u->ID );
	clear_mails();
	$r   = EAWI_Auto::run( 'cron' );
	$oct = by_slug( '202610' );
	$m   = mails();
	t( 'imported' === $r['result'] && $oct && 'draft' === $oct->post_status && 1 === count( $m ) && false !== strpos( $m[0]['message'], 'まだ公開されていません' ) && false !== strpos( $m[0]['message'], '前月号' ), 'C8f 注意がある月号は公開せず下書きで作り、注意をメールに書いた', wp_json_encode( $r, JSON_UNESCAPED_UNICODE ) );
	if ( $oct ) {
		wp_delete_post( $oct->ID, true );
	}
	EAWI_Auto::save_settings( 'import', 'draft', '', $u->ID );

	// C8g サイトのURLが設定したときと違う（複製した先）→ 何もしない
	$sv         = get_option( EAWI_Auto::OPT_SETTINGS );
	$sv['site'] = 'https://copy.example.invalid/';
	update_option( EAWI_Auto::OPT_SETTINGS, $sv );
	$GLOBALS['eawi_test_http'] = 0;
	clear_mails();
	$r = EAWI_Auto::run( 'cron' );
	$m = mails();
	t( 'skipped' === $r['result'] && 0 === $GLOBALS['eawi_test_http'] && 1 === count( $m ) && false !== strpos( $m[0]['subject'], 'サイトのアドレス' ) && false !== strpos( $r['message'], '複製' ), 'C8g 複製した先のサイト（アドレスが違う）では取り込まず、止めていることを知らせる', $m ? $m[0]['subject'] : '' );
	EAWI_Auto::run( 'cron' );
	t( 1 === count( mails() ), 'C8g 止めている知らせは1週に1回だけ' );
	EAWI_Auto::save_settings( 'import', 'draft', '', $u->ID );
	set_now( '2026-12-12 10:00' );

	// C9 台帳の判定が HOLD → 取り込まない・知らせる（1回だけ）
	delete_option( 'eawi_test_html_patch' );
	update_option( 'eawi_test_hold_week', '2026-12-14' );
	$before = fresh( $dec->ID )->post_content;
	clear_mails();
	$r = EAWI_Auto::run( 'cron' );
	$m = mails();
	t( 'blocked' === $r['result'] && fresh( $dec->ID )->post_content === $before && 1 === count( $m ) && false !== strpos( $m[0]['message'], 'HOLD' ), 'C9 HOLD → 取り込まず、メールで知らせた' );
	$r = EAWI_Auto::run( 'cron' );
	t( 'blocked' === $r['result'] && 1 === count( mails() ), 'C9 2回目 → 同じ知らせは送らない' );
	delete_option( 'eawi_test_hold_week' );

	// C10 実行するユーザーが管理者でなくなった → 取り込まない・知らせる
	$u->set_role( 'editor' );
	clean_user_cache( $u->ID );
	clear_mails();
	$r = EAWI_Auto::run( 'cron' );
	$m = mails();
	t( 'blocked' === $r['result'] && fresh( $dec->ID )->post_content === $before && 1 === count( $m ) && false !== strpos( $m[0]['message'], '権限' ), 'C10 実行するユーザーの権限が無い → 取り込まず、メールで知らせた' );
	$u->set_role( 'administrator' );
	clean_user_cache( $u->ID );
	t( 1 === get_current_user_id(), 'C10 実行の後は元のユーザーに戻る' );

	// C11 ロック: 別の確認が実行中なら何もしない。古いロック（10分超）は残りとみなして進む
	add_option( EAWI_Auto::OPT_LOCK, time(), '', 'no' );
	$GLOBALS['eawi_test_http'] = 0;
	$r                         = EAWI_Auto::run( 'cron' );
	t( 'skipped' === $r['result'] && 0 === $GLOBALS['eawi_test_http'], 'C11 実行中のロックがあれば何もしない' );
	update_option( EAWI_Auto::OPT_LOCK, time() - 700, 'no' );
	clear_mails();
	$r = EAWI_Auto::run( 'cron' );
	t( 'skipped' !== $r['result'] && false === get_option( EAWI_Auto::OPT_LOCK ), 'C11 古いロックは無視して確認し、終わったらロックを消す', wp_json_encode( $r, JSON_UNESCAPED_UNICODE ) );
	// （週報は前回の取り込み（作り直し6）と違う実ファイル。記事の中の週は前回のままなので差し替える）
	t( 'imported' === $r['result'] && array( 'ea-weekly-20261214', 'ea-weekly-20261207' ) === block_ids( fresh( $dec->ID )->post_content ) && block_in( fresh( $dec->ID )->post_content, '20261214' ) === $b1214, 'C11 新しい週報は取り込む', wp_json_encode( $r, JSON_UNESCAPED_UNICODE ) );

	// C12a 期限の知らせは記事そのもので判断する: 取り込めた後に確認がエラー・HOLD になっても、記事に入っていれば知らせない
	set_now( '2026-12-13 18:30' );
	update_option( 'eawi_test_hold_week', '2026-12-14' );
	clear_mails();
	$r = EAWI_Auto::run( 'cron' );
	t( 'blocked' === $r['result'] && ! mails(), 'C12a 記事に入っている週は、日曜18時過ぎに確認がHOLDでも期限の知らせを送らない' );
	delete_option( 'eawi_test_hold_week' );
	// C12b 月号が下書き（読者に見えない）なら、週が入っていても期限の知らせを送る
	$upd = wp_update_post( array( 'ID' => $dec->ID, 'post_status' => 'draft' ), true );
	$as  = EAWI_Auto::article_status( '2026-12-14' );
	$st0 = EAWI_Auto::states();
	clear_mails();
	$r = EAWI_Auto::run( 'cron' );
	$m = mails();
	t( 'noop' === $r['result'] && 1 === count( $m ) && false !== strpos( $m[0]['subject'], '12/14週がまだ記事に入っていません' ) && false !== strpos( $m[0]['message'], '読者には見えません' ), 'C12b 下書きの月号 → 期限の知らせ（読者に見えない）', $m ? $m[0]['subject'] : wp_json_encode( array( 'r' => $r, 'upd' => is_wp_error( $upd ) ? $upd->get_error_message() : $upd, 'status' => fresh( $dec->ID )->post_status, 'article' => $as, 'state' => $st0['2026-12-14'] ?? null, 'now' => EAWI_Auto::now()->format( 'c' ) ), JSON_UNESCAPED_UNICODE ) );
	wp_update_post( array( 'ID' => $dec->ID, 'post_status' => 'publish' ) );

	// C12 生成前の週（2027/6/7週は GitHub にまだ無い＝本物の HTTP 404）→ 知らせない。日曜18時を過ぎたら1回だけ知らせる
	set_now( '2027-06-05 10:00' );
	clear_mails();
	$GLOBALS['eawi_test_http'] = 0;
	$r                         = EAWI_Auto::run( 'cron' );
	t( 'not_found' === $r['result'] && '2027-06-07' === $r['week'] && ! mails() && $GLOBALS['eawi_test_http'] > 0, 'C12 生成前の週 → メールなし', wp_json_encode( $r, JSON_UNESCAPED_UNICODE ) );
	set_now( '2027-06-06 17:59' );
	EAWI_Auto::run( 'cron' );
	t( ! mails(), 'C12 日曜17:59 → まだ知らせない' );
	set_now( '2027-06-06 18:30' );
	EAWI_Auto::run( 'cron' );
	$m = mails();
	t( 1 === count( $m ) && false !== strpos( $m[0]['subject'], '6/7週がまだ記事に入っていません' ), 'C12 日曜18時過ぎ → 知らせた', $m ? $m[0]['subject'] : '' );
	t( 1 === count( $m ) && false !== strpos( $m[0]['message'], 'HOLD' ), 'C12 GitHub にまだ無い週の期限の知らせには、生成が止まっている可能性を書く' );
	set_now( '2027-06-07 03:00' );
	EAWI_Auto::run( 'cron' );
	t( 1 === count( mails() ), 'C12 期限の知らせは1回だけ' );
	// C12d 日曜18時〜月曜6時に予約の処理が1回も動かなかった → 月曜6時以降の最初の予約の処理で、記事を読むだけで知らせる
	set_now( '2027-06-14 07:00' );
	clear_mails();
	$GLOBALS['eawi_test_http'] = 0;
	$r                         = EAWI_Auto::run( 'cron' );
	$m                         = mails();
	t( 'skipped' === $r['result'] && null === by_slug( '202706' ) && 1 === count( $m ) && false !== strpos( $m[0]['subject'], '6/14週がまだ記事に入っていません' ) && false !== strpos( $m[0]['message'], '確認の記録がありません' ), 'C12d 時間帯の外でも、期限を過ぎて記事に無ければ1回だけ知らせる（取り込みはしない）', $m ? $m[0]['subject'] : '' );
	set_now( '2027-06-15 07:00' );
	EAWI_Auto::run( 'cron' );
	t( 1 === count( mails() ), 'C12d 2回目は送らない' );

	// C12e0 日曜の夜に作り直された週報（手で直した週なので知らせ済み）を、月曜の作り直しの確認でもう一度知らせない
	set_now( '2026-12-13 20:00' );
	$cur   = fresh( $dec->ID )->post_content;
	$blk   = block_in( $cur, '20261214' );
	$hand2 = str_replace( $blk, str_replace( '作成日：', '作成日（手直しX）：', $blk ), $cur );
	wp_update_post( wp_slash( array( 'ID' => $dec->ID, 'post_content' => $hand2 ) ) );
	update_option( 'eawi_test_html_patch', array( 'week' => '2026-12-14', 'from' => '作成日：', 'to' => '作成日（日曜の作り直し）：' ) );
	clear_mails();
	$r = EAWI_Auto::run( 'cron' );
	t( 'manual_needed' === $r['result'] && 1 === count( mails() ), 'C12e0 日曜: 手で直した週の作り直し → 知らせた', wp_json_encode( $r, JSON_UNESCAPED_UNICODE ) );
	set_now( '2026-12-14 07:00' );
	clear_mails();
	EAWI_Auto::run( 'cron' );
	t( ! mails(), 'C12e0 月曜: 土日に見た版と同じなので「作り直されています」は送らない' );
	delete_option( 'eawi_test_html_patch' );
	$x = EAWI_Importer::execute( EAWI_Importer::prepare( '2026-12-14', EAWI_Importer::MODE_AUTO ) );
	t( $x['ok'] && block_in( fresh( $dec->ID )->post_content, '20261214' ) === $b1214, '前提: 手で取り込み直して、記事の週を GitHub の週報に戻した' );

	// C12e 月曜6時〜金曜: この週の週報が作り直されたら、記事は書き換えずに1回だけ知らせる（3時間に1回だけ確かめる）
	$before = fresh( $dec->ID )->post_content;
	update_option( 'eawi_test_html_patch', array( 'week' => '2026-12-14', 'from' => '作成日：', 'to' => '作成日（水曜の作り直し）：' ) );
	set_now( '2026-12-16 10:00' );
	clear_mails();
	$GLOBALS['eawi_test_http'] = 0;
	$r                         = EAWI_Auto::run( 'cron' );
	$m                         = mails();
	t( 'skipped' === $r['result'] && $GLOBALS['eawi_test_http'] > 0 && fresh( $dec->ID )->post_content === $before && 1 === count( $m ) && false !== strpos( $m[0]['subject'], '週報が作り直されています' ), 'C12e 平日に週報が作り直された → 記事は変えず、メールで知らせた', $m ? $m[0]['subject'] : '' );
	set_now( '2026-12-16 12:00' );
	$GLOBALS['eawi_test_http'] = 0;
	EAWI_Auto::run( 'cron' );
	t( 0 === $GLOBALS['eawi_test_http'] && 1 === count( mails() ), 'C12e 3時間以内はもう一度は確かめない' );
	set_now( '2026-12-16 14:00' );
	EAWI_Auto::run( 'cron' );
	t( 1 === count( mails() ) && fresh( $dec->ID )->post_content === $before, 'C12e 同じ作り直しは1回だけ知らせる' );
	delete_option( 'eawi_test_html_patch' );

	// C12e1 土日の最後の確認で、作り直された週報を見たが取り込めなかった（編集中）→ 平日の確認で知らせる
	update_option( 'eawi_test_html_patch', array( 'week' => '2026-12-14', 'from' => '作成日：', 'to' => '作成日（日曜深夜の作り直し）：' ) );
	set_now( '2026-12-13 22:00' );
	update_post_meta( $dec->ID, '_edit_lock', time() . ':' . $u->ID );
	clear_mails();
	$r = EAWI_Auto::run( 'cron' );
	t( 'editing' === $r['result'] && ! mails(), 'C12e1 日曜の夜: 編集中のため見送り（まだ知らせない）' );
	set_now( '2026-12-14 11:00' );
	$r = EAWI_Auto::run( 'cron' );
	$m = mails();
	t( 1 === count( $m ) && false !== strpos( $m[0]['subject'], '週報が作り直されています' ), 'C12e1 月曜: 記事に入っていない新しい版を知らせた', $m ? $m[0]['subject'] : '' );
	delete_post_meta( $dec->ID, '_edit_lock' );
	set_now( '2026-12-13 23:00' );
	$r = EAWI_Auto::run( 'cron' );
	t( 'imported' === $r['result'], '前提: 編集画面を閉じた後の確認で取り込んだ', wp_json_encode( $r, JSON_UNESCAPED_UNICODE ) );
	delete_option( 'eawi_test_html_patch' );

	// C12f 編集画面が開いたまま → 3回続いたら1回だけ知らせる
	update_option( 'eawi_test_html_patch', array( 'week' => '2026-12-14', 'from' => '作成日：', 'to' => '作成日（作り直し7）：' ) );
	set_now( '2026-12-12 11:00' );
	update_post_meta( $dec->ID, '_edit_lock', time() . ':' . $u->ID );
	clear_mails();
	EAWI_Auto::run( 'cron' );
	EAWI_Auto::run( 'cron' );
	t( ! mails(), 'C12f 編集中が2回 → まだ知らせない' );
	$r = EAWI_Auto::run( 'cron' );
	$m = mails();
	t( 'editing' === $r['result'] && 1 === count( $m ) && false !== strpos( $m[0]['message'], '自動取り込み担当' ), 'C12f 3回続いた → 1回だけ知らせる（ユーザーの表示名つき）', wp_json_encode( $r, JSON_UNESCAPED_UNICODE ) );
	EAWI_Auto::run( 'cron' );
	t( 1 === count( mails() ), 'C12f 4回目は送らない' );
	delete_post_meta( $dec->ID, '_edit_lock' );
	$r = EAWI_Auto::run( 'cron' );
	t( 'imported' === $r['result'], 'C12f 編集画面を閉じたら取り込む', wp_json_encode( $r, JSON_UNESCAPED_UNICODE ) );
	delete_option( 'eawi_test_html_patch' );

	// C12g 前回の確認が途中で止まっていた（サーバーの時間制限など）→ 1回だけ知らせる
	$st                                = EAWI_Auto::states();
	$st['2026-12-14']['running_since'] = time() - 3600;
	update_option( EAWI_Auto::OPT_STATE, $st, false );
	clear_mails();
	$r  = EAWI_Auto::run( 'cron' );
	$m  = mails();
	$sj = array_map( function ( $x ) { return $x['subject']; }, $m );
	t( in_array( '[EA週報 自動取り込み] 12/14週：前回の確認が途中で止まりました', $sj, true ), 'C12g 途中で止まった確認があれば知らせる', implode( ' / ', $sj ) );
	$st = EAWI_Auto::states();
	t( ! isset( $st['2026-12-14']['running_since'] ) && ! empty( $st['2026-12-14']['tick_hours'] ), 'C12g 確認が終われば「実行中」の印は消える。予約の処理が動いた時間を記録している' );
	$st                                = EAWI_Auto::states();
	$st['2026-12-07']['running_since'] = time() - 3600;
	update_option( EAWI_Auto::OPT_STATE, $st, false );
	set_now( '2026-12-16 16:00' );
	clear_mails();
	EAWI_Auto::run( 'cron' );
	$sj = array_map( function ( $x ) { return $x['subject']; }, mails() );
	t( in_array( '[EA週報 自動取り込み] 12/7週：前回の確認が途中で止まりました', $sj, true ), 'C12g 月曜の朝に止まった確認も、平日の予約の処理で知らせる', implode( ' / ', $sj ) );
	set_now( '2026-12-12 11:00' );

	// C12h メールを送れなかった「取り込みました」は、次の確認で送る
	update_option( 'eawi_test_html_patch', array( 'week' => '2026-12-14', 'from' => '作成日：', 'to' => '作成日（作り直し8）：' ) );
	update_option( 'eawi_test_mail_fail', 1 );
	clear_mails();
	$r = EAWI_Auto::run( 'cron' );
	t( 'imported' === $r['result'] && ! $r['notified'] && false !== strpos( $r['message'], 'メールを送れませんでした' ), 'C12h メールを送れなかった（記録に残す）', wp_json_encode( $r, JSON_UNESCAPED_UNICODE ) );
	delete_option( 'eawi_test_mail_fail' );
	$r = EAWI_Auto::run( 'cron' );
	$m = mails();
	t( 'noop' === $r['result'] && 1 === count( $m ) && false !== strpos( $m[0]['subject'], '12/14週：取り込みました' ), 'C12h 次の確認（変更なし）で、送れなかった「取り込みました」を送った', $m ? $m[0]['subject'] : '' );
	EAWI_Auto::run( 'cron' );
	t( 1 === count( mails() ), 'C12h 送れた知らせは、もう送らない' );
	delete_option( 'eawi_test_html_patch' );
	$r = EAWI_Auto::run( 'cron' );
	t( 'imported' === $r['result'] && block_in( fresh( $dec->ID )->post_content, '20261214' ) === $b1214, '前提: 週報を元に戻し、記事も元に戻った', wp_json_encode( $r, JSON_UNESCAPED_UNICODE ) );

	// C12j 送れなかった「手で取り込んで」は、その後に手で取り込んだら、もう送らない
	$cur = fresh( $dec->ID )->post_content;
	$blk = block_in( $cur, '20261214' );
	wp_update_post( wp_slash( array( 'ID' => $dec->ID, 'post_content' => str_replace( $blk, str_replace( '作成日：', '作成日（手直しJ）：', $blk ), $cur ) ) ) );
	update_option( 'eawi_test_html_patch', array( 'week' => '2026-12-14', 'from' => '作成日：', 'to' => '作成日（作り直しJ）：' ) );
	update_option( 'eawi_test_mail_fail', 1 );
	clear_mails();
	$r = EAWI_Auto::run( 'cron' );
	delete_option( 'eawi_test_mail_fail' );
	t( 'manual_needed' === $r['result'] && ! $r['notified'], 'C12j 「手で取り込んで」のメールを送れなかった' );
	$x = EAWI_Importer::execute( EAWI_Importer::prepare( '2026-12-14', EAWI_Importer::MODE_AUTO ) );
	$r = EAWI_Auto::run( 'cron' );
	$ll = EAWI_Auto::log_entries();
	$dropped = false;
	foreach ( array_slice( $ll, 0, 5 ) as $e ) {
		$dropped = $dropped || ( 'resent' === $e['result'] && false !== strpos( $e['message'], '送りません' ) );
	}
	t( $x['ok'] && 'noop' === $r['result'] && ! mails() && $dropped, 'C12j 手で取り込んだ後は、送れなかった「手で取り込んで」を送らない（記録に残す）' );
	delete_option( 'eawi_test_html_patch' );
	$r = EAWI_Auto::run( 'cron' );
	t( 'imported' === $r['result'] && block_in( fresh( $dec->ID )->post_content, '20261214' ) === $b1214, '前提: 週報を元に戻し、記事も元に戻った（C12j）', wp_json_encode( $r, JSON_UNESCAPED_UNICODE ) );

	// C12i 記事の中が、前に取り込んだ古い版に戻った（編集画面を開いたまま「更新」など）→ 書き換えずに知らせる
	$rec8 = EAWI_Auto::imported()['2026-12-14'];
	$v8   = fixture_block( '20261214', '作成日：', '作成日（作り直し8）：' );
	wp_update_post( wp_slash( array( 'ID' => $dec->ID, 'post_content' => str_replace( $b1214, $v8, fresh( $dec->ID )->post_content ) ) ) );
	clear_mails();
	$r = EAWI_Auto::run( 'cron' );
	$m = mails();
	t( in_array( hash( 'sha256', $v8 ), (array) $rec8['history'], true ) && 'manual_needed' === $r['result'] && block_in( fresh( $dec->ID )->post_content, '20261214' ) === $v8 && 1 === count( $m ) && false !== strpos( $m[0]['message'], '古い版' ), 'C12i 古い版に戻った週は書き換えず、1回だけ知らせる', wp_json_encode( $r, JSON_UNESCAPED_UNICODE ) );
	$x = EAWI_Importer::execute( EAWI_Importer::prepare( '2026-12-14', EAWI_Importer::MODE_AUTO ) );
	t( $x['ok'] && block_in( fresh( $dec->ID )->post_content, '20261214' ) === $b1214, '前提: 手で取り込み直した' );

	// C13 「今すぐ確認する」は時間帯の外でも確認する（水曜 → その週の月曜）
	set_now( '2026-12-16 12:00' );
	$r = EAWI_Auto::run( 'cron' );
	t( 'skipped' === $r['result'], 'C13 水曜の予約実行 → 何もしない' );
	$r = EAWI_Auto::run( 'manual' );
	t( 'noop' === $r['result'] && '2026-12-14' === $r['week'], 'C13 水曜の「今すぐ確認する」→ その週（12/14週）を確かめる', wp_json_encode( $r, JSON_UNESCAPED_UNICODE ) );
	update_option( 'eawi_test_html_patch', array( 'week' => '2026-12-14', 'from' => '作成日：', 'to' => '作成日（作り直し9）：' ) );
	$before = fresh( $dec->ID )->post_content;
	clear_mails();
	$r = EAWI_Auto::run( 'manual' );
	t( 'would_import' === $r['result'] && fresh( $dec->ID )->post_content === $before && ! mails() && false !== strpos( $r['message'], '確かめただけ' ), 'C13 平日の「今すぐ確認する」は、作り直された週報があっても記事を変えず、メールも送らない（画面に出すだけ）', wp_json_encode( $r, JSON_UNESCAPED_UNICODE ) );
	set_now( '2026-12-16 16:00' );
	EAWI_Auto::run( 'cron' );
	$m = mails();
	t( 1 === count( $m ) && false !== strpos( $m[0]['subject'], '週報が作り直されています' ), 'C13 「今すぐ確認する」で見た版も、平日の予約の処理ではきちんと知らせる', $m ? $m[0]['subject'] : '' );
	delete_option( 'eawi_test_html_patch' );

	// C14 管理画面（自動取り込みの欄・保存・今すぐ確認する）
	require_once WP_PLUGIN_DIR . '/ea-weekly-importer/includes/class-eawi-admin.php';
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_POST                     = $_REQUEST = array();
	$w0                        = count( $GLOBALS['eawi_php_warnings'] );
	ob_start();
	EAWI_Admin::render();
	$html = ob_get_clean();
	t( false !== strpos( $html, '<h2>自動取り込み</h2>' ) && false !== strpos( $html, 'value="import" checked' ) && false !== strpos( $html, '今すぐ確認する' ) && false !== strpos( $html, '取り込みました' ) && count( $GLOBALS['eawi_php_warnings'] ) === $w0, 'C14 管理画面に設定・記録が出る（PHPの警告なし）' );
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_POST                     = $_REQUEST = array( 'eawi_step' => 'auto_run', '_wpnonce' => wp_create_nonce( 'eawi_auto_run' ) );
	ob_start();
	EAWI_Admin::render();
	$html = ob_get_clean();
	t( false !== strpos( $html, '12/14週：変更なし' ), 'C14 「今すぐ確認する」の結果が出る' );
	clear_mails();
	$_POST = $_REQUEST = array( 'eawi_step' => 'auto_test_mail', '_wpnonce' => wp_create_nonce( 'eawi_auto_test_mail' ) );
	ob_start();
	EAWI_Admin::render();
	$html = ob_get_clean();
	$m    = mails();
	t( false !== strpos( $html, 'テストメールを送りました' ) && 1 === count( $m ) && 'autoadmin@example.invalid' === $m[0]['to'], 'C14 「テストメールを送る」→ 通知先へ送った' );
	// 手動の「取り込む」は、自動取り込みのロック中は止める（確認画面のトークンは使わない）
	add_option( EAWI_Auto::OPT_LOCK, time(), '', 'no' );
	set_transient( 'eawi_prep_locktest', array( 'user' => 1, 'prep' => array( 'importable' => false ) ), 600 );
	$_POST = $_REQUEST = array( 'eawi_step' => 'execute', '_wpnonce' => wp_create_nonce( 'eawi_execute' ), 'eawi_token' => 'locktest' );
	ob_start();
	EAWI_Admin::render();
	$html = ob_get_clean();
	t( false !== strpos( $html, '実行中です' ) && false !== get_transient( 'eawi_prep_locktest' ), 'C14 ロック中の手動の取り込み → 止めて、確認画面のトークンは残す' );
	EAWI_Auto::unlock();
	delete_transient( 'eawi_prep_locktest' );
	$_POST = $_REQUEST = array( 'eawi_step' => 'auto_save', '_wpnonce' => wp_create_nonce( 'eawi_auto_save' ), 'eawi_auto_mode' => 'off', 'eawi_auto_create_status' => 'publish', 'eawi_auto_email' => 'owner@example.invalid' );
	ob_start();
	EAWI_Admin::render();
	$html = ob_get_clean();
	$s    = EAWI_Auto::settings();
	t( 'off' === $s['mode'] && 'publish' === $s['create_status'] && 'owner@example.invalid' === $s['email'] && false === wp_next_scheduled( EAWI_Auto::HOOK ), 'C14 管理画面から保存（OFF にすると予約が消える。通知先・新しい月号の設定も保存する）', wp_json_encode( $s ) );
	$_POST = $_REQUEST = array( 'eawi_step' => 'auto_save', '_wpnonce' => wp_create_nonce( 'eawi_auto_save' ), 'eawi_auto_mode' => 'notify', 'eawi_auto_create_status' => 'draft', 'eawi_auto_email' => '' );
	ob_start();
	EAWI_Admin::render();
	ob_end_clean();
	$s = EAWI_Auto::settings();
	t( 'notify' === $s['mode'] && 1 === (int) $s['user_id'] && false !== wp_next_scheduled( EAWI_Auto::HOOK ), 'C14 管理画面から「お知らせだけ」に保存 → 実行するユーザーは保存した管理者、予約される', wp_json_encode( $s ) );
	$_POST = $_REQUEST = array( 'eawi_step' => 'auto_save', '_wpnonce' => wp_create_nonce( 'eawi_auto_save' ), 'eawi_auto_mode' => 'off', 'eawi_auto_create_status' => 'draft', 'eawi_auto_email' => '' );
	ob_start();
	EAWI_Admin::render();
	ob_end_clean();
	$bad_nonce = false;
	$_POST     = $_REQUEST = array( 'eawi_step' => 'auto_save', '_wpnonce' => 'bad', 'eawi_auto_mode' => 'import' );
	add_filter( 'wp_die_handler', function () { return function () { throw new Exception( 'die' ); }; } );
	try {
		ob_start();
		EAWI_Admin::render();
	} catch ( Exception $e ) {
		$bad_nonce = true;
	}
	ob_end_clean();
	t( $bad_nonce && 'off' === EAWI_Auto::settings()['mode'], 'C14 nonce が正しくなければ保存しない' );
	$_POST = $_REQUEST = array();

	// C15 プラグインを削除したときの後片付け
	EAWI_Auto::save_settings( 'notify', 'draft', '', 1 );
	define( 'WP_UNINSTALL_PLUGIN', 'ea-weekly-importer/ea-weekly-importer.php' );
	include WP_PLUGIN_DIR . '/ea-weekly-importer/uninstall.php';
	t( false === get_option( EAWI_Auto::OPT_SETTINGS ) && false === get_option( EAWI_Auto::OPT_LOG ) && false === get_option( EAWI_Auto::OPT_IMPORTED ) && false === get_option( EAWI_Auto::OPT_STATE ) && false === get_option( EAWI_Auto::OPT_TICK ) && false === wp_next_scheduled( EAWI_Auto::HOOK ), 'C15 削除時に設定・記録・予約を消す（記事は残る）' );
	t( (bool) by_slug( '202612' ), 'C15 記事は消さない' );
	finish( 30 );
} else {
	fwrite( STDOUT, "usage: wp eval-file auto-test.php <a|b|c>\n" );
	exit( 1 );
}
