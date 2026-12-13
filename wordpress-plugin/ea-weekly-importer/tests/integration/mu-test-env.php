<?php
/**
 * 結合テスト専用の mu-plugin（本番には入れない）。本番サイトの投稿タイプ report・タクソノミー group を模し、
 * 指定した週の台帳だけを「判定 HOLD」に差し替えて返す（WordPress標準の pre_http_request フィルター）。
 */
add_action(
	'init',
	function () {
		register_post_type( 'report', array( 'public' => true, 'label' => 'Report', 'show_in_rest' => true, 'rest_base' => 'report', 'supports' => array( 'title', 'editor', 'author', 'thumbnail', 'revisions', 'excerpt' ), 'rewrite' => array( 'slug' => 'report' ), 'has_archive' => true ) );
		register_taxonomy( 'group', array( 'report' ), array( 'public' => true, 'label' => 'Group', 'show_in_rest' => true, 'hierarchical' => true ) );
	}
);
add_filter(
	'pre_http_request',
	function ( $pre, $args, $url ) {
		$week = get_option( 'eawi_test_hold_week' );
		if ( $week && 'https://raw.githubusercontent.com/MFlab-inc/EA-Weekly-Report/main/data/ledger/' . $week . '.json' === $url ) {
			$d                    = json_decode( file_get_contents( '/tmp/eawi-fixtures/ledger-' . $week . '.json' ), true );
			$d['meta']['outcome'] = 'HOLD';
			return array( 'headers' => array(), 'body' => json_encode( $d ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
		}
		return $pre;
	},
	10,
	3
);

/*
 * 自動取り込み（1.1.0〜）の結合テスト用（auto-test.php）。
 * - eawi_test_now: 自動取り込みの「今の時刻」（日本時間 'Y-m-d H:i'）
 * - メールは送らずに eawi_test_mails に記録する（WordPress標準の pre_wp_mail フィルター）
 * - eawi_test_html_patch: array( week, from, to ) … その週の週報HTMLを、取得した実ファイル（/tmp/eawi-fixtures）の
 *   文字列を置き換えたものとして返す（週報の作り直しを模す）
 * - GitHub への取得の回数を数える（$GLOBALS['eawi_test_http']）
 */
add_filter(
	'eawi_auto_now',
	function ( $now ) {
		$t = get_option( 'eawi_test_now' );
		return $t ? new DateTimeImmutable( $t, new DateTimeZone( 'Asia/Tokyo' ) ) : $now;
	}
);
add_filter(
	'pre_wp_mail',
	function ( $return, $atts ) {
		if ( get_option( 'eawi_test_mail_fail' ) ) {
			return false; // メールの送信の失敗を模す
		}
		$mails   = get_option( 'eawi_test_mails', array() );
		$mails[] = array( 'to' => $atts['to'], 'subject' => $atts['subject'], 'message' => $atts['message'] );
		update_option( 'eawi_test_mails', $mails, false );
		return true;
	},
	10,
	2
);
add_filter(
	'pre_http_request',
	function ( $pre, $args, $url ) {
		if ( 0 === strpos( $url, 'https://raw.githubusercontent.com/MFlab-inc/EA-Weekly-Report/' ) ) {
			$GLOBALS['eawi_test_http'] = ( $GLOBALS['eawi_test_http'] ?? 0 ) + 1;
		}
		$patch = get_option( 'eawi_test_html_patch' );
		if ( is_array( $patch ) && false === $pre ) {
			$ymd = str_replace( '-', '', $patch['week'] );
			if ( 'https://raw.githubusercontent.com/MFlab-inc/EA-Weekly-Report/main/output/ea-weekly-' . $ymd . '.html' === $url ) {
				$body = str_replace( $patch['from'], $patch['to'], file_get_contents( '/tmp/eawi-fixtures/ea-weekly-' . $ymd . '.html' ) );
				return array( 'headers' => array(), 'body' => $body, 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
			}
		}
		return $pre;
	},
	20,
	3
);
// 予約の処理（eawi_auto_check）の後に、ユーザーが元（ログインしていない 0）に戻り、HTMLを削る処理（kses）も戻っているかを記録する
add_action(
	'eawi_auto_check',
	function () {
		update_option(
			'eawi_test_after_cron',
			array(
				'user' => get_current_user_id(),
				'kses' => false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' ),
				'via'  => defined( 'WP_CLI' ) && WP_CLI ? 'wp-cli' : ( wp_doing_cron() ? 'wp-cron.php' : 'other' ),
				'at'   => time(),
			),
			false
		);
	},
	99
);
// 保存のときに、ほかの週の中身を1回だけ変えるフィルター（取り込みの後の確認で失敗させる場面を作る）
add_filter(
	'content_save_pre',
	function ( $content ) {
		$alter = get_option( 'eawi_test_alter_once' );
		if ( is_array( $alter ) && false !== strpos( $content, $alter['from'] ) ) {
			delete_option( 'eawi_test_alter_once' );
			return str_replace( $alter['from'], $alter['to'], $content );
		}
		return $content;
	},
	5
);

