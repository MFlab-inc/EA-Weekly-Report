<?php
/**
 * 台帳（data/ledger/YYYY-MM-DD.json）の要約（WordPressに依存しない純粋なPHP）。
 *
 * 確認画面に出す「判定・生成日時・★★★件数・発表枠」を台帳から計算する。
 * 発表枠の数え方は、週報の描画（scripts/render/ledger-to-week-input.js の windowGroupsForDay と
 * buildDays）と同じ: 月〜金の各日について、時刻のある★★★イベントを bundle_id（無ければ単独）で
 * まとめた数。週末スピルオーバー（金曜の市場クローズ前に入る土曜分）も同じ数え方で加える。
 * この一致はリポジトリのテスト（test/wp-importer.test.js）で全台帳について確認している。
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
	 *               windows?:int, holds?:array}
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

		$star3 = 0;
		foreach ( $data['events'] as $ev ) {
			if ( isset( $ev['importance'] ) && 3 === (int) $ev['importance'] ) {
				$star3++;
			}
		}

		return array(
			'ok'                => true,
			'outcome'           => $outcome,
			'importable'        => ( 'PUBLISH_READY' === $outcome ),
			'generated_at'      => isset( $meta['generated_at'] ) ? (string) $meta['generated_at'] : '',
			'target_week_start' => $start,
			'target_week_end'   => isset( $meta['target_week_end'] ) ? (string) $meta['target_week_end'] : '',
			'events'            => count( $data['events'] ),
			'star3'             => $star3,
			'windows'           => self::count_windows( $data['events'], $start ),
			'holds'             => isset( $meta['holds'] ) && is_array( $meta['holds'] ) ? $meta['holds'] : array(),
		);
	}

	/** 発表枠の数（ledger-to-week-input.js と同じ数え方） */
	public static function count_windows( array $events, $week_start ) {
		$days = array();
		$base = DateTime::createFromFormat( '!Y-m-d', $week_start, new DateTimeZone( 'UTC' ) );
		if ( ! $base ) {
			return 0;
		}
		for ( $i = 0; $i < 5; $i++ ) {
			$d      = clone $base;
			$days[] = $d->modify( '+' . $i . ' day' )->format( 'Y-m-d' );
		}
		$sat      = clone $base;
		$saturday = $sat->modify( '+5 day' )->format( 'Y-m-d' );
		$keys     = array();
		foreach ( $events as $ev ) {
			if ( ! isset( $ev['importance'] ) || 3 !== (int) $ev['importance'] || empty( $ev['datetime_jst'] ) || empty( $ev['date_jst'] ) ) {
				continue;
			}
			$date = (string) $ev['date_jst'];
			if ( in_array( $date, $days, true ) ) {
				// 平日カード: その日のイベントすべてが対象
			} elseif ( $date === $saturday && ! empty( $ev['is_weekend_spillover'] ) ) {
				// 金曜カードに載る週末スピルオーバー
			} else {
				continue;
			}
			$bundle = ! empty( $ev['bundle_id'] ) ? 'b:' . $ev['bundle_id'] : 'solo:' . ( isset( $ev['event_id'] ) ? $ev['event_id'] : md5( json_encode( $ev ) ) );
			$keys[ $date . '|' . $bundle ] = true;
		}
		return count( $keys );
	}
}
