<?php
/**
 * GitHub（raw.githubusercontent.com）からの取得。取得先は固定のパスだけで、週の日付以外は変えられない。
 *
 * @package EA_Weekly_Importer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EAWI_Source {

	const MAX_HTML_BYTES   = 1048576; // 1MB
	const MAX_LEDGER_BYTES = 2097152; // 2MB
	const WEEKS_TRANSIENT  = 'eawi_available_weeks';

	/** 週（YYYY-MM-DD）が正しい月曜日か */
	public static function is_valid_week( $week ) {
		if ( ! is_string( $week ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $week ) ) {
			return false;
		}
		$d = DateTime::createFromFormat( '!Y-m-d', $week, new DateTimeZone( 'Asia/Tokyo' ) );
		return $d && $d->format( 'Y-m-d' ) === $week && '1' === $d->format( 'N' );
	}

	public static function ledger_url( $week ) {
		return EAWI_RAW_BASE . 'data/ledger/' . $week . '.json';
	}

	public static function html_url( $week ) {
		return EAWI_RAW_BASE . 'output/ea-weekly-' . str_replace( '-', '', $week ) . '.html';
	}

	private static function request_args( $method = 'GET' ) {
		return array(
			'method'              => $method,
			'timeout'             => 20,
			'redirection'         => 0, // 別のホストへ転送されない
			'limit_response_size' => self::MAX_LEDGER_BYTES + 1,
			'user-agent'          => 'EA-Weekly-Importer/' . EAWI_VERSION . ' (WordPress; +https://github.com/MFlab-inc/EA-Weekly-Report)',
		);
	}

	/**
	 * 固定URLを取得する。
	 *
	 * @return array{ok:bool, body?:string, error?:string}
	 */
	private static function fetch( $url, $max_bytes ) {
		if ( 0 !== strpos( $url, EAWI_RAW_BASE ) ) {
			return array( 'ok' => false, 'error' => '取得先が固定のパス以外になっています' );
		}
		$res = wp_safe_remote_get( $url, self::request_args() );
		if ( is_wp_error( $res ) ) {
			return array( 'ok' => false, 'error' => '取得できませんでした: ' . $res->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 200 !== $code ) {
			return array( 'ok' => false, 'error' => sprintf( '取得できませんでした（HTTP %d）: %s', $code, $url ) );
		}
		$body = (string) wp_remote_retrieve_body( $res );
		if ( strlen( $body ) > $max_bytes ) {
			return array( 'ok' => false, 'error' => '取得した内容が大きすぎます: ' . $url );
		}
		return array( 'ok' => true, 'body' => $body );
	}

	/**
	 * 週の台帳とHTMLを取得し、形・中身の確認（安全確認と、台帳とHTMLの中身が食い違っていないかの確認）までを行う。
	 *
	 * @return array{ok:bool, error?:string, ledger?:array, block?:string, html_sha256?:string}
	 */
	public static function load_week( $week ) {
		if ( ! self::is_valid_week( $week ) ) {
			return array( 'ok' => false, 'error' => '週の指定が正しくありません（月曜日の YYYY-MM-DD）' );
		}
		$led = self::fetch( self::ledger_url( $week ), self::MAX_LEDGER_BYTES );
		if ( ! $led['ok'] ) {
			return $led;
		}
		$summary = EAWI_Ledger::summarize( $led['body'], $week );
		if ( ! $summary['ok'] ) {
			return $summary;
		}
		$html = self::fetch( self::html_url( $week ), self::MAX_HTML_BYTES );
		if ( ! $html['ok'] ) {
			return array( 'ok' => false, 'error' => $html['error'], 'ledger' => $summary );
		}
		$ymd  = str_replace( '-', '', $week );
		$norm = EAWI_Splicer::normalize_incoming( $html['body'], $ymd );
		if ( ! $norm['ok'] ) {
			return array( 'ok' => false, 'error' => $norm['error'], 'ledger' => $summary );
		}
		$safe = EAWI_Splicer::safety_check( $norm['block'] );
		if ( true !== $safe ) {
			return array( 'ok' => false, 'error' => $safe, 'ledger' => $summary );
		}
		// 台帳とHTMLの中身が食い違っていないか（GitHubの配信は2つのファイルを別々に最大5分ほどキャッシュする）
		$cross = EAWI_Ledger::cross_check( $summary, $norm['block'] );
		if ( ! $cross['ok'] ) {
			return array( 'ok' => false, 'error' => $cross['error'], 'ledger' => $summary );
		}
		$summary['html_star3']   = $cross['html_star3'];
		$summary['html_windows'] = $cross['html_windows'];
		return array(
			'ok'          => true,
			'ledger'      => $summary,
			'block'       => $norm['block'],
			'html_sha256' => hash( 'sha256', $norm['block'] ),
		);
	}

	/**
	 * 取り込める週の候補（台帳がGitHubにある週）を新しい順に返す。10分間キャッシュする。
	 *
	 * @return string[] YYYY-MM-DD の配列
	 */
	public static function available_weeks( $refresh = false ) {
		if ( ! $refresh ) {
			$cached = get_transient( self::WEEKS_TRANSIENT );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		$today = new DateTimeImmutable( 'now', new DateTimeZone( 'Asia/Tokyo' ) );
		$next  = $today->modify( 'next monday' );
		$found = array();
		for ( $i = 0; $i < 8; $i++ ) {
			$week = $next->modify( '-' . ( 7 * $i ) . ' day' )->format( 'Y-m-d' );
			$res  = wp_safe_remote_head( self::ledger_url( $week ), self::request_args( 'HEAD' ) );
			if ( ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res ) ) {
				$found[] = $week;
			}
		}
		set_transient( self::WEEKS_TRANSIENT, $found, 10 * MINUTE_IN_SECONDS );
		return $found;
	}
}
