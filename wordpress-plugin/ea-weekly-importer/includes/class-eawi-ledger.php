<?php
/**
 * 台帳（data/ledger/YYYY-MM-DD.json）の要約（WordPressに依存しない純粋なPHP）。
 *
 * 確認画面に出す「判定・生成日時・★★★件数・発表枠」を台帳から計算する。
 * 数え方は、週報の冒頭に印字される「最重要（★★★）N件 ／ 発表枠 M」と同じ
 * （scripts/render/build-report-data.js の star3Total と releaseWindowCount）:
 * - 対象は、月〜金（date_jst）のイベントと、土曜（date_jst）で is_weekend_spillover のイベント。
 * - ★★★件数: 対象のうち importance 3 の件数。
 * - 発表枠: 対象のうち importance 3 のイベントを「日付（date_jst）｜時刻（datetime_jst の HH:MM、
 *   無ければ null）」でまとめた数（同じ日・同じ時刻の複数の発表は1枠）。
 * この一致はリポジトリのテスト（test/wp-importer.test.js）で、全台帳について週報の描画処理と
 * 突き合わせて確認している。
 *
 * @package EA_Weekly_Importer
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'EAWI_STANDALONE' ) ) {
	exit;
}

class EAWI_Ledger {

	/**
	 * @param string $json         台帳JSONの文字列。
	 * @param string $expected_ymd 選んだ週の月曜（YYYY-MM-DD）。
	 * @return array{ok:bool, error?:string, outcome?:string, importable?:bool, generated_at?:string,
	 *               target_week_start?:string, target_week_end?:string, events?:int, star3?:int,
	 *               windows?:int, event_ids?:string[], event_facts?:array, holds?:array}
	 */
	public static function summarize( $json, $expected_ymd ) {
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) || ! isset( $data['meta'] ) || ! is_array( $data['meta'] ) || ! isset( $data['events'] ) || ! is_array( $data['events'] ) ) {
			return array( 'ok' => false, 'error' => '台帳を読み取れません（JSONの形が想定と違います）' );
		}
		$meta  = $data['meta'];
		$start = isset( $meta['target_week_start'] ) ? (string) $meta['target_week_start'] : '';
		if ( $start !== $expected_ymd ) {
			return array( 'ok' => false, 'error' => sprintf( '台帳の対象週（%s）が、選んだ週（%s）と一致しません', $start, $expected_ymd ) );
		}
		$outcome = isset( $meta['outcome'] ) ? (string) $meta['outcome'] : '';

		$in_week = self::events_in_week( $data['events'], $start );
		if ( null === $in_week ) {
			return array( 'ok' => false, 'error' => '台帳の対象週の日付を読み取れません' );
		}
		$star3     = 0;
		$windows   = array();
		$event_ids = array();
		$facts     = array();
		foreach ( $in_week as $ev ) {
			$time = ( isset( $ev['datetime_jst'] ) && is_string( $ev['datetime_jst'] ) && '' !== $ev['datetime_jst'] ) ? substr( $ev['datetime_jst'], 11, 5 ) : null;
			if ( isset( $ev['event_id'] ) ) {
				$event_ids[]                         = (string) $ev['event_id'];
				$facts[ (string) $ev['event_id'] ] = array(
					'importance' => isset( $ev['importance'] ) ? (int) $ev['importance'] : null,
					'time'       => $time,
					'name'       => isset( $ev['name_ja'] ) ? (string) $ev['name_ja'] : '',
				);
			}
			if ( ! isset( $ev['importance'] ) || 3 !== (int) $ev['importance'] ) {
				continue;
			}
			$star3++;
			$windows[ (string) $ev['date_jst'] . '|' . ( null === $time ? 'null' : $time ) ] = true;
		}
		sort( $event_ids );

		return array(
			'ok'                => true,
			'outcome'           => $outcome,
			'importable'        => ( 'PUBLISH_READY' === $outcome ),
			'generated_at'      => isset( $meta['generated_at'] ) ? (string) $meta['generated_at'] : '',
			'target_week_start' => $start,
			'target_week_end'   => isset( $meta['target_week_end'] ) ? (string) $meta['target_week_end'] : '',
			'events'            => count( $in_week ),
			'star3'             => $star3,
			'windows'           => count( $windows ),
			'event_ids'         => $event_ids,
			'event_facts'       => $facts,
			'holds'             => isset( $meta['holds'] ) && is_array( $meta['holds'] ) ? $meta['holds'] : array(),
		);
	}

	/**
	 * 週報に載る対象のイベント（月〜金の各日と、土曜の週末スピルオーバー）。
	 * 週報の描画（ledger-to-week-input.js の buildDays）と同じ選び方。
	 *
	 * @return array|null 日付を読み取れなければ null。
	 */
	public static function events_in_week( array $events, $week_start ) {
		$base = DateTime::createFromFormat( '!Y-m-d', (string) $week_start, new DateTimeZone( 'UTC' ) );
		if ( ! $base || $base->format( 'Y-m-d' ) !== $week_start ) {
			return null;
		}
		$days = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$d      = clone $base;
			$days[] = $d->modify( '+' . $i . ' day' )->format( 'Y-m-d' );
		}
		$sat      = clone $base;
		$saturday = $sat->modify( '+5 day' )->format( 'Y-m-d' );
		$out      = array();
		foreach ( $events as $ev ) {
			if ( ! is_array( $ev ) || ! isset( $ev['date_jst'] ) ) {
				continue;
			}
			$date = (string) $ev['date_jst'];
			if ( in_array( $date, $days, true ) || ( $date === $saturday && ! empty( $ev['is_weekend_spillover'] ) ) ) {
				$out[] = $ev;
			}
		}
		return $out;
	}

	/**
	 * 週報HTMLと台帳の中身が食い違っていないかを確かめる（GitHubの配信は台帳とHTMLを別々に
	 * キャッシュするため、再生成の直後は古い版と新しい版が混ざって届くことがある）。
	 * - HTMLに載っているイベントID（data-ea-event-id）の集合が、台帳の対象イベントと一致すること
	 * - 各イベントの重要度（data-ea-event-importance）が台帳と一致し、そのイベントの表示の中に
	 *   台帳の時刻（HH:MM）とイベント名が含まれること
	 * - HTMLの「最重要（★★★）N件 ／ 発表枠 M」が、台帳から数えた値と一致すること
	 * 生成日時そのものはHTMLに書かれていないため照合できない（イベントの表示に出ない項目だけを
	 * 直した再生成は見分けられない）。
	 *
	 * @param array  $summary summarize() の戻り値。
	 * @param string $block   週ブロックのHTML。
	 * @return array{ok:bool, error?:string, html_star3?:int|null, html_windows?:int|null}
	 */
	public static function cross_check( array $summary, $block ) {
		$retry = '（GitHubの配信が新しい版へ切り替わる途中の可能性があります。数分おいてから、もう一度確認画面を出してください）';
		if ( false === preg_match_all( '/\sdata-ea-event-id="([^"]*)"/', $block, $m ) ) {
			return array( 'ok' => false, 'error' => '週報HTMLのイベントIDを読み取れません' );
		}
		$html_ids = $m[1];
		if ( count( $html_ids ) !== count( array_unique( $html_ids ) ) ) {
			return array( 'ok' => false, 'error' => '週報HTMLに同じイベントIDが2回以上あります' );
		}
		sort( $html_ids );
		if ( $html_ids !== $summary['event_ids'] ) {
			$only_l = array_values( array_diff( $summary['event_ids'], $html_ids ) );
			$only_h = array_values( array_diff( $html_ids, $summary['event_ids'] ) );
			return array(
				'ok'    => false,
				'error' => sprintf(
					'台帳と週報HTMLの掲載イベントが一致しません（台帳だけ: %s ／ HTMLだけ: %s）%s',
					$only_l ? implode( ', ', array_slice( $only_l, 0, 5 ) ) : 'なし',
					$only_h ? implode( ', ', array_slice( $only_h, 0, 5 ) ) : 'なし',
					$retry
				),
			);
		}
		// イベントごとの照合（HTMLの中で、そのイベントIDから次のイベントIDまでをそのイベントの表示とみなす）
		if ( false === preg_match_all( '/\sdata-ea-event-id="([^"]*)"/', $block, $pm, PREG_OFFSET_CAPTURE ) ) {
			return array( 'ok' => false, 'error' => '週報HTMLのイベントIDを読み取れません' );
		}
		$facts = isset( $summary['event_facts'] ) && is_array( $summary['event_facts'] ) ? $summary['event_facts'] : array();
		$count = count( $pm[1] );
		for ( $i = 0; $i < $count; $i++ ) {
			$id   = $pm[1][ $i ][0];
			$from = $pm[1][ $i ][1];
			$to   = $i + 1 < $count ? $pm[1][ $i + 1 ][1] : strlen( $block );
			$seg  = substr( $block, $from, $to - $from );
			if ( ! isset( $facts[ $id ] ) ) {
				return array( 'ok' => false, 'error' => sprintf( '台帳にイベント %s の内容がありません', $id ) );
			}
			$f    = $facts[ $id ];
			$imp  = preg_match( '/^[^>]*\sdata-ea-event-importance="(\d+)"/', $seg, $im ) ? (int) $im[1] : null;
			$name = str_replace( array( '&', '<', '>' ), array( '&amp;', '&lt;', '&gt;' ), $f['name'] );
			$diff = array();
			if ( $imp !== $f['importance'] ) {
				$diff[] = '重要度';
			}
			if ( null !== $f['time'] && false === strpos( $seg, $f['time'] ) ) {
				$diff[] = '時刻';
			}
			if ( '' === $f['name'] || false === strpos( $seg, $name ) ) {
				$diff[] = 'イベント名';
			}
			if ( $diff ) {
				return array( 'ok' => false, 'error' => sprintf( '台帳と週報HTMLで、イベント %s の%sが一致しません%s', $id, implode( '・', $diff ), $retry ) );
			}
		}

		$html_star3   = null;
		$html_windows = null;
		if ( preg_match( '/最重要（★★★）(\d+)件 ／ 発表枠 (\d+)/u', $block, $h ) ) {
			$html_star3   = (int) $h[1];
			$html_windows = (int) $h[2];
			if ( $html_star3 !== $summary['star3'] || $html_windows !== $summary['windows'] ) {
				return array(
					'ok'    => false,
					'error' => sprintf( '台帳から数えた値（★★★ %d件・発表枠 %d）と、週報HTMLに印字された値（★★★ %d件・発表枠 %d）が一致しません%s', $summary['star3'], $summary['windows'], $html_star3, $html_windows, $retry ),
				);
			}
		}
		return array( 'ok' => true, 'html_star3' => $html_star3, 'html_windows' => $html_windows );
	}
}
