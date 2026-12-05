<?php
/**
 * Plugin Name:       EA週報 取り込み
 * Description:       GitHub（MFlab-inc/EA-Weekly-Report）で公開している週報HTMLを、管理画面のボタン操作で月ごとの記事（投稿タイプ report）へ取り込みます。取得先は raw.githubusercontent.com の固定パスだけです。
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            MFlab
 * License:           GPL-2.0-or-later
 * Text Domain:       ea-weekly-importer
 *
 * @package EA_Weekly_Importer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'EAWI_VERSION', '1.0.0' );

/** 取得先（固定）。週の日付以外は変えられない。 */
define( 'EAWI_RAW_BASE', 'https://raw.githubusercontent.com/MFlab-inc/EA-Weekly-Report/main/' );

/** 月号の投稿タイプ・タクソノミー・ターム（2026-12-05 しょうさん確認済みの値） */
define( 'EAWI_POST_TYPE', 'report' );
define( 'EAWI_TAXONOMY', 'group' );
define( 'EAWI_GROUP_TERM_ID', 295 );
define( 'EAWI_GROUP_TERM_SLUG', 'indi-state' );

require_once __DIR__ . '/includes/class-eawi-splicer.php';
require_once __DIR__ . '/includes/class-eawi-ledger.php';
require_once __DIR__ . '/includes/class-eawi-source.php';
require_once __DIR__ . '/includes/class-eawi-month.php';
require_once __DIR__ . '/includes/class-eawi-importer.php';

if ( is_admin() ) {
	require_once __DIR__ . '/includes/class-eawi-admin.php';
	EAWI_Admin::init();
}
