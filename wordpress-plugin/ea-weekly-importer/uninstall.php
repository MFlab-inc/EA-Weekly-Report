<?php
/**
 * プラグインを削除したときの後片付け（自動取り込みの設定・記録と予約を消す）。記事には触れない。
 *
 * @package EA_Weekly_Importer
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

wp_clear_scheduled_hook( 'eawi_auto_check' );
foreach ( array( 'eawi_auto_settings', 'eawi_auto_state', 'eawi_auto_log', 'eawi_imported', 'eawi_auto_lock', 'eawi_auto_tick', 'eawi_auto_moved', 'eawi_auto_scheduled' ) as $eawi_option ) {
	delete_option( $eawi_option );
}
delete_transient( 'eawi_available_weeks' );
