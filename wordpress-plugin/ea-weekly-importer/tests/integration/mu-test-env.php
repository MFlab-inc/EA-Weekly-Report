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
