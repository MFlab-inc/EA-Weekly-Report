<?php
/**
 * 月号（投稿タイプ report、slug YYYYMM）の検索・作成に必要な情報。
 *
 * @package EA_Weekly_Importer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EAWI_Month {

	/** 取り込み先として扱う投稿ステータス（ゴミ箱は除く） */
	const STATUSES = array( 'publish', 'draft', 'pending', 'private', 'future' );

	/** 週の月曜日（YYYY-MM-DD）から月号の slug（YYYYMM）を決める（11/30週は11月号） */
	public static function slug_for_week( $week ) {
		return substr( $week, 0, 4 ) . substr( $week, 5, 2 );
	}

	/** slug（YYYYMM）から記事タイトル「YYYY年M月｜指標・要人発言」 */
	public static function title_for_slug( $slug ) {
		return sprintf( '%d年%d月｜指標・要人発言', (int) substr( $slug, 0, 4 ), (int) substr( $slug, 4, 2 ) );
	}

	/** 前月の slug */
	public static function previous_slug( $slug ) {
		$d = DateTime::createFromFormat( '!Ym', $slug, new DateTimeZone( 'Asia/Tokyo' ) );
		return $d->modify( '-1 month' )->format( 'Ym' );
	}

	/**
	 * slug で report 記事を探す。
	 *
	 * @return array{ok:bool, post?:WP_Post|null, error?:string}
	 */
	public static function find_by_slug( $slug ) {
		$posts = get_posts(
			array(
				'post_type'        => EAWI_POST_TYPE,
				'name'             => $slug,
				'post_status'      => self::STATUSES,
				'numberposts'      => 2,
				'suppress_filters' => true,
				'no_found_rows'    => true,
			)
		);
		if ( count( $posts ) > 1 ) {
			return array( 'ok' => false, 'error' => sprintf( 'slug「%s」の記事が2件以上あります。手で整理してから取り込んでください', $slug ) );
		}
		return array( 'ok' => true, 'post' => $posts ? $posts[0] : null );
	}

	/**
	 * 「重要指標と発言」タームを確かめる（IDとslugの両方が一致しなければ使わない）。
	 *
	 * @return array{ok:bool, term?:WP_Term, error?:string}
	 */
	public static function group_term() {
		if ( ! taxonomy_exists( EAWI_TAXONOMY ) ) {
			return array( 'ok' => false, 'error' => sprintf( 'タクソノミー「%s」が見つかりません', EAWI_TAXONOMY ) );
		}
		$term = get_term( EAWI_GROUP_TERM_ID, EAWI_TAXONOMY );
		if ( ! $term || is_wp_error( $term ) ) {
			return array( 'ok' => false, 'error' => sprintf( 'ターム（%s のID %d）が見つかりません', EAWI_TAXONOMY, EAWI_GROUP_TERM_ID ) );
		}
		if ( EAWI_GROUP_TERM_SLUG !== $term->slug ) {
			return array( 'ok' => false, 'error' => sprintf( 'ターム ID %d の slug が「%s」です（想定は「%s」）。取り違えを防ぐため止めました', EAWI_GROUP_TERM_ID, $term->slug, EAWI_GROUP_TERM_SLUG ) );
		}
		return array( 'ok' => true, 'term' => $term );
	}

	/**
	 * 追加時に使う区切りを探す: まず取り込み先の記事、無ければ前の月号を新しい順に最大12か月さかのぼる。
	 *
	 * @param string       $slug   取り込み先の月号の slug。
	 * @param WP_Post|null $target 取り込み先の記事（あれば）。
	 * @return array{separator:string|null, source_post_id:int|null}
	 */
	public static function find_separator( $slug, $target ) {
		if ( $target ) {
			$sep = EAWI_Splicer::learn_separator( $target->post_content );
			if ( null !== $sep ) {
				return array( 'separator' => $sep, 'source_post_id' => (int) $target->ID );
			}
		}
		$s = $slug;
		for ( $i = 0; $i < 12; $i++ ) {
			$s     = self::previous_slug( $s );
			$found = self::find_by_slug( $s );
			if ( $found['ok'] && $found['post'] ) {
				$sep = EAWI_Splicer::learn_separator( $found['post']->post_content );
				if ( null !== $sep ) {
					return array( 'separator' => $sep, 'source_post_id' => (int) $found['post']->ID );
				}
			}
		}
		return array( 'separator' => null, 'source_post_id' => null );
	}
}
