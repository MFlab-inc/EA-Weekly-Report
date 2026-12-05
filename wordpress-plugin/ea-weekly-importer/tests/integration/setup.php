<?php
/**
 * 結合テストの下準備（wp eval-file で実行）。ターム ID 295（slug indi-state）、見出し画像、
 * 11月号の再現（公開、slug 202611。古い2週はTinyMCE風に整形）と、その非公開コピー（slug 202611-copy）を作る。
 * 週報HTMLは raw.githubusercontent.com から取得した実ファイル（/tmp/eawi-fixtures）を使う。
 */
global $wpdb;
$wpdb->insert( $wpdb->terms, array( 'term_id' => 295, 'name' => '重要指標と発言', 'slug' => 'indi-state', 'term_group' => 0 ) );
$wpdb->insert( $wpdb->term_taxonomy, array( 'term_id' => 295, 'taxonomy' => 'group', 'description' => '', 'parent' => 0, 'count' => 0 ) );
clean_term_cache( 295, 'group' );

$png = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==' );
$up  = wp_upload_bits( 'eawi-thumb.png', null, $png );
$att = wp_insert_attachment( array( 'post_mime_type' => 'image/png', 'post_title' => 'thumb', 'post_status' => 'inherit' ), $up['file'] );

function tinymce_like( $block ) {
	$block = preg_replace_callback( '/^<div\b([^>]*)>/', function ( $m ) {
		preg_match_all( '/\s([a-z-]+)="([^"]*)"/', $m[1], $attrs, PREG_SET_ORDER );
		$out = '<div';
		foreach ( array_reverse( $attrs ) as $a ) {
			$out .= ' ' . $a[1] . '="' . $a[2] . '"';
		}
		return $out . '>';
	}, $block );
	return preg_replace( '/>\n\s+</', ">\n<", $block );
}
$parts = array();
foreach ( array( '20261130', '20261123', '20261116', '20261109', '20261102' ) as $i => $w ) {
	$b       = trim( file_get_contents( "/tmp/eawi-fixtures/ea-weekly-$w.html" ) );
	$parts[] = $i >= 3 ? tinymce_like( $b ) : $b;
}
$content = implode( "\n&nbsp;\n", $parts );

foreach ( array( array( '202611', 'publish', '2026年11月｜指標・要人発言' ), array( '202611-copy', 'private', '【試験コピー】2026年11月｜指標・要人発言' ) ) as $def ) {
	$id = wp_insert_post( wp_slash( array( 'post_type' => 'report', 'post_name' => $def[0], 'post_status' => $def[1], 'post_title' => $def[2], 'post_author' => 1, 'post_content' => $content ) ), true );
	if ( is_wp_error( $id ) ) {
		WP_CLI::error( $id->get_error_message() );
	}
	wp_set_object_terms( $id, array( 295 ), 'group' );
	set_post_thumbnail( $id, $att );
	WP_CLI::log( "created {$def[0]} id=$id bytes=" . strlen( get_post( $id )->post_content ) . ' identical=' . ( get_post( $id )->post_content === $content ? 'yes' : 'NO' ) );
}
flush_rewrite_rules();
