<?php
/**
 * 自動取り込み（WordPress の予約実行 WP-Cron で1時間ごとに確認する）。
 *
 * - 初期状態は OFF。管理画面で「お知らせだけ」または「自動で取り込む」を選んだ管理者のユーザーとして実行する。
 * - 確認するのは土曜0時〜月曜6時（日本時間）だけ。対象は週報の生成と同じ週（土日は次の月曜の週）。
 * - 取り込みは手動の「取り込む」と同じ処理（EAWI_Importer::prepare → execute）。判定が PUBLISH_READY でない、
 *   確認画面なら止まる理由がある、手で直した週を上書きする恐れがある、などのときは書き込まずにメールで知らせる。
 * - 判断は EAWI_Auto_Logic（WordPress に依存しない）にまとめ、ここでは記録・メール・予約・ユーザーの切り替えだけを行う。
 *
 * @package EA_Weekly_Importer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EAWI_Auto {

	const HOOK          = 'eawi_auto_check';
	const OPT_SETTINGS  = 'eawi_auto_settings';
	const OPT_STATE     = 'eawi_auto_state';
	const OPT_LOG       = 'eawi_auto_log';
	const OPT_IMPORTED  = 'eawi_imported';
	const OPT_LOCK      = 'eawi_auto_lock';
	const OPT_TICK      = 'eawi_auto_tick'; // 予約の処理が最後に動いた時刻（動いていないことに気づくため）
	const OPT_MOVED     = 'eawi_auto_moved'; // サイトのアドレスが違うため止めていることを知らせた「サイト|週」
	const OPT_SCHEDULED = 'eawi_auto_scheduled'; // 予約を作った時刻（有効化し直した直後に「動いていない」と注意しないため）
	const PENDING_TTL   = 172800; // 送れなかった知らせを送り直す期限（48時間）
	const LOCK_STALE    = 600; // 秒。これより古いロックは、途中で止まった実行の残りとみなす
	const KEEP_WEEKS    = 8;
	const KEEP_IMPORTED = 16;
	const LOG_MAX       = 100;

	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'cron' ) );
		// zipで新しい版に入れ替えたときは有効化の処理が動かないため、予約の有無を毎回確かめる（設定が OFF なら何もしない）
		add_action( 'init', array( __CLASS__, 'ensure_schedule' ) );
	}

	/* ---------- 設定 ---------- */

	public static function defaults() {
		return array(
			'mode'          => EAWI_Auto_Logic::MODE_OFF,
			'user_id'       => 0,
			'email'         => '',
			'create_status' => 'draft',
			'updated_at'    => 0,
			'updated_by'    => 0,
			'site'          => '',
		);
	}

	public static function settings() {
		$s = get_option( self::OPT_SETTINGS );
		$s = is_array( $s ) ? array_merge( self::defaults(), $s ) : self::defaults();
		if ( ! in_array( $s['mode'], EAWI_Auto_Logic::modes(), true ) ) {
			$s['mode'] = EAWI_Auto_Logic::MODE_OFF;
		}
		if ( ! in_array( $s['create_status'], array( 'draft', 'publish' ), true ) ) {
			$s['create_status'] = 'draft';
		}
		return $s;
	}

	/**
	 * 設定を保存する（管理画面から）。実行するユーザーは、保存した管理者。
	 *
	 * @return array{ok:bool, error?:string}
	 */
	public static function save_settings( $mode, $create_status, $email, $user_id ) {
		if ( ! in_array( $mode, EAWI_Auto_Logic::modes(), true ) ) {
			return array( 'ok' => false, 'error' => '自動取り込みの設定が正しくありません' );
		}
		if ( ! in_array( $create_status, array( 'draft', 'publish' ), true ) ) {
			return array( 'ok' => false, 'error' => '新しい月号の状態の指定が正しくありません' );
		}
		$user = get_userdata( (int) $user_id );
		if ( EAWI_Auto_Logic::MODE_OFF === $mode ) {
			// OFF にするだけなら、管理者であればよい（HTMLをそのまま保存する権限が無くなった後でも止められるように）
			if ( ! $user || ! user_can( $user, 'manage_options' ) ) {
				return array( 'ok' => false, 'error' => 'このユーザーには、自動取り込みを設定する権限（管理者）がありません' );
			}
			$cur                  = self::settings();
			$cur['mode']          = EAWI_Auto_Logic::MODE_OFF;
			$cur['create_status'] = $create_status;
			$email                = trim( (string) $email );
			if ( '' !== $email ) {
				if ( ! is_email( $email ) ) {
					return array( 'ok' => false, 'error' => '通知先のメールアドレスが正しくありません' );
				}
				$cur['email'] = $email;
			}
			$cur['updated_at'] = time();
			$cur['updated_by'] = (int) $user->ID;
			update_option( self::OPT_SETTINGS, $cur );
			self::ensure_schedule();
			self::log( array( 'result' => 'settings', 'message' => sprintf( '設定を「OFF」にしました（%s）', $user->display_name ) ) );
			return array( 'ok' => true );
		}
		if ( ! $user || ! user_can( $user, 'manage_options' ) || ! user_can( $user, 'unfiltered_html' ) ) {
			return array( 'ok' => false, 'error' => 'このユーザーには、自動取り込みを設定する権限（管理者、かつHTMLをそのまま保存する権限 unfiltered_html）がありません' );
		}
		$email = trim( (string) $email );
		if ( '' === $email ) {
			$email = (string) $user->user_email;
		}
		if ( ! is_email( $email ) ) {
			return array( 'ok' => false, 'error' => '通知先のメールアドレスが正しくありません' );
		}
		$new = array(
			'mode'          => $mode,
			'user_id'       => (int) $user->ID,
			'email'         => $email,
			'create_status' => $create_status,
			'updated_at'    => time(),
			'updated_by'    => (int) $user->ID,
			// サイトを複製した先（テスト環境など）で、本番と同じように動いてメールを送らないよう、設定したサイトのURLを覚える
			'site'          => self::site_key(),
		);
		update_option( self::OPT_SETTINGS, $new );
		self::ensure_schedule();
		self::log(
			array(
				'week'    => '',
				'result'  => 'settings',
				'message' => sprintf( '設定を「%s」にしました（実行するユーザー: %s、通知先: %s、新しい月号: %s）', self::mode_label( $mode ), $user->display_name, $email, 'publish' === $create_status ? '公開' : '下書き' ),
			)
		);
		return array( 'ok' => true );
	}

	/**
	 * サイトの目印（「サイトアドレス」の設定のホスト名とパス。http/https・末尾の / の違いは区別しない。
	 * 予約実行はリクエストによって https かどうかが変わるため、URL全体では比べない）
	 */
	public static function site_key() {
		$home = (string) get_option( 'home' );
		$host = (string) wp_parse_url( $home, PHP_URL_HOST );
		$path = (string) wp_parse_url( $home, PHP_URL_PATH );
		return strtolower( $host . rtrim( $path, '/' ) );
	}

	/** 設定したサイトと、今のサイトが違う（複製された先で動いている）か */
	public static function site_moved( array $s ) {
		return '' !== (string) $s['site'] && self::site_key() !== (string) $s['site'];
	}

	public static function mode_label( $mode ) {
		$labels = array(
			EAWI_Auto_Logic::MODE_OFF    => 'OFF',
			EAWI_Auto_Logic::MODE_NOTIFY => 'お知らせだけ',
			EAWI_Auto_Logic::MODE_IMPORT => '自動で取り込む',
		);
		return isset( $labels[ $mode ] ) ? $labels[ $mode ] : (string) $mode;
	}

	/* ---------- 予約 ---------- */

	public static function ensure_schedule() {
		$on   = EAWI_Auto_Logic::MODE_OFF !== self::settings()['mode'];
		$next = wp_next_scheduled( self::HOOK );
		if ( $on && ! $next ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'hourly', self::HOOK );
			update_option( self::OPT_SCHEDULED, time(), false );
		} elseif ( ! $on && $next ) {
			wp_clear_scheduled_hook( self::HOOK );
		}
	}

	/**
	 * プラグインの無効化のとき。予約とロックを消す。設定はそのまま（有効化し直すと、init の確認で予約し直し、元どおり動く）。
	 * 止めるときは、管理画面で OFF を選ぶ。
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::HOOK );
		delete_option( self::OPT_LOCK );
	}

	/** 今の時刻（日本時間）。結合テストでは eawi_auto_now フィルターで時刻を指定する */
	public static function now() {
		$now      = new DateTimeImmutable( 'now', EAWI_Auto_Logic::tz() );
		$filtered = apply_filters( 'eawi_auto_now', $now );
		return ( $filtered instanceof DateTimeImmutable ) ? $filtered->setTimezone( EAWI_Auto_Logic::tz() ) : $now;
	}

	/* ---------- 実行 ---------- */

	public static function cron() {
		if ( EAWI_Auto_Logic::MODE_OFF === self::settings()['mode'] ) {
			return;
		}
		update_option( self::OPT_TICK, time(), false );
		if ( function_exists( 'set_time_limit' ) ) {
			// 予約の処理は、ほかの予約の処理と同じリクエストで動く。取得（最大20秒×2）と保存の途中で止まらないよう、時間に余裕を持たせる
			@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		self::run( 'cron' );
	}

	/**
	 * 確認して、必要なら取り込む・知らせる。
	 *
	 * @param string $context cron（予約実行）| manual（管理画面の「今すぐ確認する」）。
	 *                        予約実行は、土曜0時〜月曜6時だけ取り込み、それ以外の時間は期限と作り直しの確認だけを行う。
	 *                        「今すぐ確認する」は、土曜0時〜月曜6時は予約実行と同じ。それ以外の時間（公開中の週）は、
	 *                        確かめて画面に出すだけで、記事もメールも変えない。
	 * @return array{result:string, week?:string, message:string, notified?:bool}
	 */
	public static function run( $context ) {
		$s = self::settings();
		if ( EAWI_Auto_Logic::MODE_OFF === $s['mode'] ) {
			return array( 'result' => 'skipped', 'message' => '自動取り込みは OFF です' );
		}
		$now  = self::now();
		$week = EAWI_Auto_Logic::target_week( $now );
		if ( self::site_moved( $s ) ) {
			$out = array( 'result' => 'skipped', 'message' => sprintf( 'このサイト（%s）が、自動取り込みを設定したとき（%s）と違うため、何もしません（複製したサイトでは動かさない）。このサイトで使うときは、設定を保存し直してください', self::site_key(), $s['site'] ) );
			self::log( $out + array( 'context' => $context ) ); // 同じ記録が続くときは1行にまとめて回数を数える
			if ( 'cron' === $context ) {
				self::notify_site_moved( $s, $week );
			}
			return $out;
		}
		$in_window = EAWI_Auto_Logic::in_window( $now );
		if ( 'cron' === $context && ! $in_window ) {
			self::outside_window( $s, $now, $week );
			return array( 'result' => 'skipped', 'message' => '確認する時間帯（土曜0時〜月曜6時）の外です' );
		}
		if ( ! self::lock() ) {
			$out = array( 'result' => 'skipped', 'week' => $week, 'message' => '別の確認が実行中のため、今回は行いませんでした' );
			self::log( $out + array( 'context' => $context ) );
			return $out;
		}
		$prev_user = get_current_user_id();
		try {
			self::housekeeping( $s, $context );
			// 時間帯の外の「今すぐ確認する」は、確かめるだけ（公開中の週の記事は自動では書き換えない）
			return self::run_locked( $s, $now, $week, $context, ! $in_window );
		} finally {
			if ( get_current_user_id() !== $prev_user ) {
				wp_set_current_user( $prev_user );
			}
			self::unlock();
		}
	}

	/**
	 * @param bool $check_only 確かめるだけ（記事に書き込まず、メールも送らない）。
	 */
	private static function run_locked( array $s, DateTimeImmutable $now, $week, $context, $check_only ) {
		$prep        = null;
		$res         = null;
		$guard       = null;
		$prev_record = null;
		$mode        = $check_only ? EAWI_Auto_Logic::MODE_NOTIFY : $s['mode'];
		// 今回の開始を記録しておく（途中で止まったら、次の確認で知らせる。housekeeping）
		$states               = self::states_fresh();
		$ws0                  = isset( $states[ $week ] ) && is_array( $states[ $week ] ) ? $states[ $week ] : array();
		$ws0['running_since'] = time();
		$states[ $week ]      = $ws0;
		update_option( self::OPT_STATE, $states, false );

		$user = get_userdata( (int) $s['user_id'] );
		if ( ! $user || ! user_can( $user, 'manage_options' ) || ! user_can( $user, 'unfiltered_html' ) ) {
			$msg = sprintf( '自動取り込みを実行するユーザー（ID %d）が見つからないか、管理者の権限（または unfiltered_html）がありません。管理画面で設定を保存し直してください', (int) $s['user_id'] );
			$c   = array( 'result' => EAWI_Auto_Logic::R_BLOCKED, 'execute' => false, 'key' => 'blocked:' . md5( 'user|' . $msg ), 'message' => $msg );
		} else {
			// 予約実行にはログインしたユーザーがいない（その場合 WordPress は保存するHTMLを削る）。設定した管理者として実行する
			wp_set_current_user( (int) $user->ID );
			$prep = EAWI_Importer::prepare( $week, EAWI_Importer::MODE_AUTO );
			if ( ! empty( $prep['importable'] ) ) {
				$guard = self::guard_for( $week, $prep );
			}
			$c      = EAWI_Auto_Logic::classify( $prep, $mode, $guard );
			$halted = self::halted( $week );
			if ( $c['execute'] && null !== $halted ) {
				$c = array( 'result' => EAWI_Auto_Logic::R_HALTED, 'execute' => false, 'key' => 'halted:' . $halted['at'], 'message' => '前回の自動取り込みで、記事に書き込んだ後に問題が見つかったため、この週の自動の書き込みを止めています（' . $halted['message'] . '）。記事を確かめてから、管理画面の「取り込む」で手で取り込むと、自動の取り込みも再開します' );
			}
			$editor = ( $c['execute'] && isset( $prep['target']['post_id'] ) ) ? self::editing_user( (int) $prep['target']['post_id'] ) : 0;
			if ( $editor ) {
				// 編集画面で開いたままの月号に書き込むと、その画面で「更新」したときに取り込みが消えるため、今回は見送る。
				// 3回続いたら（開いたままの画面がある）1回だけ知らせる
				$eu     = get_userdata( $editor );
				$streak = ( isset( $ws0['editing_count'] ) ? (int) $ws0['editing_count'] : 0 ) + 1;
				$c      = array( 'result' => EAWI_Auto_Logic::R_EDITING, 'execute' => false, 'key' => $streak >= 3 ? 'editing:' . $week : null, 'message' => sprintf( 'この月号の編集画面を%sが開いているため、今回は取り込みませんでした（次の確認で取り込みます。開いたままの編集画面があれば閉じてください）', $eu ? '「' . $eu->display_name . '」' : sprintf( 'ユーザー（ID %d）', $editor ) ) );
			}
			if ( $c['execute'] ) {
				$records     = self::imported();
				$prev_record = isset( $records[ $week ] ) ? $records[ $week ] : null;
				$status      = $s['create_status'];
				if ( 'create' === $prep['plan']['action'] && 'publish' === $status && self::create_warnings( $prep ) ) {
					// 月号を作るときの注意（前月号が無い・見出し画像が無い 等）があれば、公開せず下書きで作る
					$status = 'draft';
				}
				$res = EAWI_Importer::execute( $prep, $status, 'auto' );
				$c   = EAWI_Auto_Logic::after_execute( $res, $c, (string) time() );
				if ( EAWI_Auto_Logic::R_FAILED === $c['result'] ) {
					self::set_halted( $week, $c['message'] );
				}
			} elseif ( EAWI_Auto_Logic::R_NOOP === $c['result'] && isset( $prep['target']['post_id'] ) && null === $halted ) {
				// 記事の中のこの週が GitHub の週報と同じ → 手を加えられていない状態として記録する（次の差し替えの判断に使う）
				self::remember_import( $week, (int) $prep['target']['post_id'], (string) $prep['html_sha256'], 'check', isset( $prep['ledger'] ) ? $prep['ledger'] : null );
			}
		}
		if ( $check_only && EAWI_Auto_Logic::R_WOULD === $c['result'] ) {
			$c['message'] .= '（平日のため確かめただけです。記事は変えていません。取り込むときは、上の「取り込む」を使ってください）';
		}

		$states = self::states_fresh();
		$ws     = isset( $states[ $week ] ) && is_array( $states[ $week ] ) ? $states[ $week ] : array();
		$ws     = EAWI_Auto_Logic::update_week_state( $ws, $c, $now->getTimestamp() );
		unset( $ws['running_since'] );
		if ( EAWI_Auto_Logic::R_EDITING === $c['result'] ) {
			$ws['editing_count'] = ( isset( $ws['editing_count'] ) ? (int) $ws['editing_count'] : 0 ) + 1;
		} else {
			unset( $ws['editing_count'] );
		}
		if ( 'cron' === $context ) {
			// 土曜0時〜月曜6時（54時間）のうち、予約の処理が動いた時間（管理画面で「動いた回数」を出す）
			$hours            = isset( $ws['tick_hours'] ) && is_array( $ws['tick_hours'] ) ? $ws['tick_hours'] : array();
			$hours[]          = $now->format( 'YmdH' );
			$ws['tick_hours'] = array_slice( array_values( array_unique( $hours ) ), -60 );
		}
		$sent   = false;
		$mail_e = '';
		if ( ! $check_only && EAWI_Auto_Logic::should_notify( $c, $ws ) ) {
			try {
				$subject = self::subject( $week, $c, $res );
				$body    = self::body( $week, $c, $prep, $res, $s, $prev_record );
			} catch ( Throwable $e ) {
				$subject = sprintf( '[EA週報 自動取り込み] %s週：%s', self::week_short( $week ), EAWI_Auto_Logic::result_label( $c['result'] ) );
				$body    = $c['message'] . "\n（メールの本文を作る途中でエラーになりました: " . $e->getMessage() . '）';
			}
			$sent = self::notify( $ws, $c['key'], $subject, $body, $s );
			if ( ! $sent ) {
				// 送れなかった知らせは、次の確認でもう一度送る（housekeeping）
				$mail_e = '（メールを送れませんでした' . ( '' !== self::$mail_error ? ': ' . self::$mail_error : '' ) . '。次の確認でもう一度送ります）';
			}
		}
		// 期限（日曜18時）を過ぎてもまだ記事に入っていない（記事そのもので判断する）
		if ( ! $check_only ) {
			$ws = self::deadline_alert( $s, $now, $week, $ws, $c, $context );
		}
		$states[ $week ] = $ws;
		update_option( self::OPT_STATE, EAWI_Auto_Logic::prune_weeks( $states, self::KEEP_WEEKS ), false );

		$entry = array(
			'week'     => $week,
			'result'   => $c['result'],
			'message'  => $c['message'] . $mail_e,
			'notified' => $sent,
			'context'  => $context,
		);
		if ( $res && ! empty( $res['post_id'] ) ) {
			$entry['post_id'] = (int) $res['post_id'];
		}
		self::log( $entry );
		return array(
			'result'   => $c['result'],
			'week'     => $week,
			'message'  => $c['message'] . $mail_e,
			'notified' => $sent,
		);
	}

	/**
	 * 知らせる。送れたら「送った」に記録し、送れなければ週の記録に残して、次の確認でもう一度送る（housekeeping）。
	 * $ws（週の記録）を書き換える。
	 */
	private static function notify( array &$ws, $key, $subject, $body, array $s ) {
		$sent = isset( $ws['notified'] ) && is_array( $ws['notified'] ) ? $ws['notified'] : array();
		if ( in_array( (string) $key, $sent, true ) ) {
			return false;
		}
		if ( self::mail( $subject, $body, $s['email'] ) ) {
			$ws = EAWI_Auto_Logic::mark_notified( $ws, $key );
			unset( $ws['pending'][ $key ] );
			return true;
		}
		$pending         = isset( $ws['pending'] ) && is_array( $ws['pending'] ) ? $ws['pending'] : array();
		$pending[ $key ] = array( 'subject' => (string) $subject, 'body' => (string) $body, 'at' => time() );
		$ws['pending']   = array_slice( $pending, -10, null, true );
		return false;
	}

	/**
	 * ロックを取った後に毎回行う後片付け:
	 * - 途中で止まった確認（running_since が残っている）を知らせる
	 * - 前に送れなかった知らせを、もう一度送る
	 */
	private static function housekeeping( array $s, $context ) {
		$states  = self::states_fresh();
		$changed = false;
		foreach ( $states as $w => $ws ) {
			if ( ! is_array( $ws ) ) {
				continue;
			}
			if ( ! empty( $ws['running_since'] ) ) {
				$since = (int) $ws['running_since'];
				unset( $ws['running_since'] );
				$note = sprintf( '前回の確認（%s 開始）が途中で止まっていました（サーバーの時間制限などの可能性）。記事が正しいかを確かめてください', wp_date( 'n/j H:i', $since, EAWI_Auto_Logic::tz() ) );
				$ic   = array( 'result' => 'interrupted', 'execute' => false, 'key' => 'interrupted:' . $since, 'message' => $note );
				$ok   = self::notify( $ws, $ic['key'], sprintf( '[EA週報 自動取り込み] %s週：前回の確認が途中で止まりました', self::week_short( $w ) ), self::body( $w, $ic, null, null, $s ), $s );
				self::log( array( 'week' => $w, 'result' => 'interrupted', 'message' => $note . ( $ok ? '' : '（メールを送れませんでした。次の確認でもう一度送ります）' ), 'notified' => $ok, 'context' => $context ) );
				$changed = true;
			}
			if ( ! empty( $ws['pending'] ) && is_array( $ws['pending'] ) ) {
				foreach ( $ws['pending'] as $key => $p ) {
					$key  = (string) $key;
					$done = isset( $ws['notified'] ) && is_array( $ws['notified'] ) && in_array( $key, $ws['notified'], true );
					$drop = self::pending_obsolete( $key, (array) $p, $w, $ws );
					if ( ! $done && null !== $drop ) {
						self::log( array( 'week' => $w, 'result' => 'resent', 'message' => '前に送れなかった知らせ（' . $p['subject'] . '）は、' . $drop . 'ため送りません', 'context' => $context ) );
						$done = true;
					}
					if ( ! $done ) {
						$when = sprintf( '（%s の知らせです。そのときメールを送れなかったため、あらためて送ります）', wp_date( 'n/j H:i', (int) $p['at'], EAWI_Auto_Logic::tz() ) );
						if ( self::mail( (string) $p['subject'], $when . "\n\n" . (string) $p['body'], $s['email'] ) ) {
							$ws = EAWI_Auto_Logic::mark_notified( $ws, $key );
							self::log( array( 'week' => $w, 'result' => 'resent', 'message' => '前に送れなかった知らせを送りました: ' . $p['subject'], 'notified' => true, 'context' => $context ) );
							$done = true;
						}
					}
					if ( $done ) {
						unset( $ws['pending'][ $key ] );
					}
				}
				$changed = true;
			}
			$states[ $w ] = $ws;
		}
		if ( $changed ) {
			update_option( self::OPT_STATE, $states, false );
		}
	}

	/**
	 * 送れなかった知らせを、今も送るべきか。送らないなら理由、送るなら null。
	 * - 48時間より前のもの → 送らない
	 * - 期限の知らせ → 今の記事で確かめ直し、記事に入っていれば送らない
	 * - 取り込めない・手で取り込んで・お知らせだけ・作り直されています 等 → その後の確認で記事に入った（取り込んだ・変更なし・
	 *   手で直したまま）なら送らない
	 * - 記事への書き込み（取り込みました・止めました）や、途中で止まった確認は、起きたことの知らせなので送る
	 */
	private static function pending_obsolete( $key, array $p, $week, array $ws ) {
		if ( time() - (int) $p['at'] > self::PENDING_TTL ) {
			return '48時間より前の知らせの';
		}
		if ( 'deadline' === $key ) {
			list( $ok ) = self::article_status( $week );
			return $ok ? 'その後に記事に入った' : null;
		}
		foreach ( array( 'imported:', 'failed:', 'halted:', 'interrupted:' ) as $prefix ) {
			if ( 0 === strpos( $key, $prefix ) ) {
				return null;
			}
		}
		$records = self::imported();
		if ( isset( $records[ $week ]['at'] ) && (int) $records[ $week ]['at'] >= (int) $p['at'] ) {
			return 'その後に取り込んだ（または記事が週報と同じことを確かめた）';
		}
		$last  = isset( $ws['last_result'] ) ? (string) $ws['last_result'] : '';
		$ok_at = isset( $ws['ok_at'] ) ? (int) $ws['ok_at'] : 0;
		if ( $ok_at > (int) $p['at'] && in_array( $last, array( EAWI_Auto_Logic::R_IMPORTED, EAWI_Auto_Logic::R_NOOP, EAWI_Auto_Logic::R_KEPT ), true ) ) {
			return 'その後の確認で記事に入っていることを確かめた';
		}
		return null;
	}

	/**
	 * 時間帯の外の予約の処理（月曜6時〜金曜）。記事には書き込まない。
	 * - 後片付け（途中で止まった確認・送れなかった知らせ）
	 * - 期限の知らせ: 日曜18時〜月曜6時に予約の処理が1回も動かなかったときのため、この週が記事に入っているかを確かめる（記事を読むだけ）
	 * - 作り直しの確認: この週の週報が、土日に見た版より後に作り直されていないかを3時間に1回だけ確かめ、作り直されていれば知らせる
	 */
	private static function outside_window( array $s, DateTimeImmutable $now, $week ) {
		if ( ! self::lock() ) {
			return;
		}
		$prev_user = get_current_user_id();
		try {
			self::housekeeping( $s, 'cron' );
			$states = self::states_fresh();
			$ws     = isset( $states[ $week ] ) && is_array( $states[ $week ] ) ? $states[ $week ] : array();
			$ws     = self::deadline_alert( $s, $now, $week, $ws, null, 'cron' );
			$ws     = self::correction_check( $s, $now, $week, $ws );
			$states = self::states_fresh();
			$states[ $week ] = $ws;
			update_option( self::OPT_STATE, EAWI_Auto_Logic::prune_weeks( $states, self::KEEP_WEEKS ), false );
		} finally {
			if ( get_current_user_id() !== $prev_user ) {
				wp_set_current_user( $prev_user );
			}
			self::unlock();
		}
	}

	/** サイトのアドレスが設定したときと違うため止めていることを、1週に1回だけ知らせる */
	private static function notify_site_moved( array $s, $week ) {
		$mark = self::site_key() . '|' . $week;
		if ( get_option( self::OPT_MOVED ) === $mark ) {
			return;
		}
		$body = implode(
			"\n",
			array(
				'EA週報の自動取り込みからのお知らせです。',
				'',
				sprintf( 'このサイト（%s）のアドレスが、自動取り込みを設定したとき（%s）と違うため、自動取り込みを止めています。記事は変えていません。', self::site_key(), $s['site'] ),
				'・サイトを複製した先（テスト環境など）なら、このままで構いません（必要なら、このサイトの管理画面で「OFF」にしてください）。',
				'・本番のサイトのアドレスを変えた場合は、管理画面（ツール ＞ EA週報を取り込む）で、自動取り込みの設定を保存し直してください。',
				'設定・記録: ' . admin_url( 'tools.php?page=ea-weekly-importer' ),
				'（このメールは、EA週報 取り込みプラグインが自動で送っています。同じ知らせは1週に1回までです）',
			)
		);
		if ( self::mail( '[EA週報 自動取り込み] サイトのアドレスが設定したときと違うため、止めています', $body, $s['email'] ) ) {
			update_option( self::OPT_MOVED, $mark, false );
		}
	}

	/** 書き込む前の確認（前回の取り込みの記録との突き合わせ） */
	private static function guard_for( $week, array $prep ) {
		$action  = isset( $prep['plan']['action'] ) ? $prep['plan']['action'] : '';
		$records = self::imported();
		$record  = isset( $records[ $week ] ) ? $records[ $week ] : null;
		$post_id = isset( $prep['target']['post_id'] ) ? (int) $prep['target']['post_id'] : 0;
		$current = null;
		if ( 'replace' === $action && $post_id ) {
			clean_post_cache( $post_id );
			$post    = get_post( $post_id );
			$current = $post ? self::block_sha( $post->post_content, $week ) : null;
		}
		$guard = EAWI_Auto_Logic::guard( $action, $record, $current, (string) $prep['html_sha256'], $post_id );
		if ( 'create' === $action && EAWI_Auto_Logic::GUARD_FRESH === $guard && isset( $prep['create']['slug'] ) ) {
			$slug = (string) $prep['create']['slug'];
			if ( self::month_in_trash( $slug ) ) {
				$guard = EAWI_Auto_Logic::GUARD_TRASHED;
			} elseif ( self::month_lookalike( EAWI_Month::title_for_slug( $slug ) ) ) {
				$guard = EAWI_Auto_Logic::GUARD_LOOKALIKE;
			}
		}
		return $guard;
	}

	/** slug は違うが、同じタイトル（YYYY年M月｜指標・要人発言）の report 記事があるか（ゴミ箱も含む） */
	private static function month_lookalike( $title ) {
		$found = get_posts(
			array(
				'post_type'        => EAWI_POST_TYPE,
				'post_status'      => array( 'publish', 'draft', 'pending', 'private', 'future', 'trash' ),
				'title'            => $title,
				'numberposts'      => 1,
				'fields'           => 'ids',
				'suppress_filters' => true,
			)
		);
		return ! empty( $found );
	}

	/** 月号を作るときの注意（WP Fastest Cache が無い、の注意は除く） */
	private static function create_warnings( array $prep ) {
		$out = array();
		foreach ( isset( $prep['warnings'] ) ? (array) $prep['warnings'] : array() as $w ) {
			if ( false === strpos( (string) $w, 'WP Fastest Cache' ) ) {
				$out[] = (string) $w;
			}
		}
		return $out;
	}

	/**
	 * その週が記事に入っているか（読者に見える状態か）。GitHub には取りに行かない。
	 *
	 * @return array{0:bool, 1:string} 入っていれば true。入っていなければ false と理由。
	 */
	public static function article_status( $week ) {
		$slug  = EAWI_Month::slug_for_week( $week );
		$found = EAWI_Month::find_by_slug( $slug );
		if ( ! $found['ok'] ) {
			return array( false, $found['error'] );
		}
		if ( ! $found['post'] ) {
			return array( false, sprintf( '月号（slug %s）がありません', $slug ) );
		}
		$p = $found['post'];
		if ( null === self::block_sha( $p->post_content, $week ) ) {
			return array( false, sprintf( '月号「%s」（ID %d）にこの週がありません', $p->post_title, (int) $p->ID ) );
		}
		if ( 'publish' !== $p->post_status ) {
			return array( false, sprintf( '月号「%s」（ID %d）にこの週はありますが、月号が「%s」のため読者には見えません', $p->post_title, (int) $p->ID, self::status_label( $p->post_status ) ) );
		}
		return array( true, '' );
	}

	/** 期限（日曜18時）を過ぎてもまだ記事に入っていなければ、1回だけ知らせる。週の記録を返す */
	private static function deadline_alert( array $s, DateTimeImmutable $now, $week, array $ws, $c, $context ) {
		if ( ! EAWI_Auto_Logic::deadline_passed( $now, $week ) ) {
			return $ws;
		}
		list( $ok, $why ) = self::article_status( $week );
		if ( ! EAWI_Auto_Logic::deadline_alert_due( $now, $week, $ws, $ok ) ) {
			return $ws;
		}
		$subject = sprintf( '[EA週報 自動取り込み] %s週がまだ記事に入っていません', self::week_short( $week ) );
		$sent    = self::notify( $ws, 'deadline', $subject, self::deadline_body( $week, $why, $ws, $c, $s ), $s );
		self::log( array( 'week' => $week, 'result' => 'deadline', 'message' => $sent ? '日曜18時を過ぎてもまだ記事に入っていないことを知らせました（' . $why . '）' : '日曜18時を過ぎてもまだ記事に入っていないことを知らせようとしましたが、メールを送れませんでした（次の確認でもう一度送ります）', 'notified' => $sent, 'context' => $context ) );
		return $ws;
	}

	/** 同じ slug の月号がゴミ箱にあるか（ゴミ箱に入れると slug の後ろに __trashed が付く） */
	private static function month_in_trash( $slug ) {
		$found = get_posts(
			array(
				'post_type'        => EAWI_POST_TYPE,
				'post_status'      => 'trash',
				'post_name__in'    => array( $slug, $slug . '__trashed' ),
				'numberposts'      => 1,
				'fields'           => 'ids',
				'suppress_filters' => true,
			)
		);
		return ! empty( $found );
	}

	/**
	 * 記事を編集画面で開いているユーザー（WordPress の編集ロック _edit_lock。開いている間は約15秒ごとに更新される）。
	 * 開いていなければ 0。
	 */
	private static function editing_user( $post_id ) {
		$lock = (string) get_post_meta( (int) $post_id, '_edit_lock', true );
		if ( '' === $lock ) {
			return 0;
		}
		$parts  = explode( ':', $lock );
		$time   = isset( $parts[0] ) ? (int) $parts[0] : 0;
		$user   = isset( $parts[1] ) ? (int) $parts[1] : 0;
		$window = (int) apply_filters( 'wp_check_post_lock_window', 150 );
		return ( $user && $time && $time > time() - $window ) ? $user : 0;
	}

	/**
	 * 月曜6時〜金曜（時間帯の外、ロックを取った後）: この週の週報が、記事の中の週（前に取り込んだ版）と違っていないかを
	 * 3時間に1回だけ確かめる（GitHub への取得は2件）。違っていて、その版をまだ知らせていなければ、1回だけ知らせる。
	 * 記事の中の週が、前に取り込んだ古い版に戻っていれば、それも知らせる。公開中の週の記事は、自動では書き換えない。
	 * 週の記録 $ws を返す。
	 */
	private static function correction_check( array $s, DateTimeImmutable $now, $week, array $ws ) {
		$last = isset( $ws['correction_checked'] ) ? (int) $ws['correction_checked'] : 0;
		if ( abs( $now->getTimestamp() - $last ) < 3 * HOUR_IN_SECONDS ) {
			return $ws;
		}
		$user = get_userdata( (int) $s['user_id'] );
		if ( ! $user || ! user_can( $user, 'manage_options' ) || ! user_can( $user, 'unfiltered_html' ) ) {
			return $ws;
		}
		$ws['correction_checked'] = $now->getTimestamp();
		wp_set_current_user( (int) $user->ID );
		$prep = EAWI_Importer::prepare( $week, EAWI_Importer::MODE_AUTO );
		if ( empty( $prep['ok'] ) || empty( $prep['importable'] ) || ! isset( $prep['html_sha256'] ) ) {
			return $ws; // 取得できない・取り込めない週報（HOLD 等）は、ここでは知らせない（取り込むよう勧めない）
		}
		$action = isset( $prep['plan']['action'] ) ? (string) $prep['plan']['action'] : '';
		if ( 'replace' !== $action || null !== self::halted( $week ) ) {
			return $ws; // 記事が週報と同じ・週が無い（期限の知らせで分かる）・止めている週（知らせ済み）は、知らせない
		}
		$sha   = (string) $prep['html_sha256'];
		$guard = self::guard_for( $week, $prep );
		if ( EAWI_Auto_Logic::GUARD_SAME_SOURCE === $guard ) {
			return $ws; // 週報は前に取り込んだまま。記事の中だけを手で直した
		}
		if ( EAWI_Auto_Logic::GUARD_REVERTED === $guard ) {
			$c = EAWI_Auto_Logic::classify( $prep, EAWI_Auto_Logic::MODE_NOTIFY, $guard );
			$subject = sprintf( '[EA週報 自動取り込み] %s週：記事の中の週が古い版に戻っています', self::week_short( $week ) );
		} else {
			// 平日に最後に知らせた版と同じなら、もう知らせない。平日にまだ知らせていなければ、土日に知らせた版
			// （「手で取り込んで」「お知らせだけ」など）と同じなら知らせない。別の版に変わるたびに知らせる（元の版に戻ったときも）
			if ( isset( $ws['last_reported_sha'] ) ) {
				if ( $sha === (string) $ws['last_reported_sha'] ) {
					return $ws;
				}
			} else {
				$sent_keys = isset( $ws['notified'] ) && is_array( $ws['notified'] ) ? $ws['notified'] : array();
				foreach ( $sent_keys as $k ) {
					if ( ':' . $sha === substr( (string) $k, -strlen( ':' . $sha ) ) ) {
						$ws['last_reported_sha'] = $sha;
						return $ws;
					}
				}
			}
			$msgs = array(
				EAWI_Auto_Logic::GUARD_PRISTINE  => 'この週の週報が作り直されました（記事の中の週は、前に取り込んだ版のままです）。公開中の週は自動では書き換えません。差し替えるときは、管理画面の「取り込む」で手で取り込んでください',
				EAWI_Auto_Logic::GUARD_CONFLICT  => 'この週の週報が作り直されました。記事の中のこの週は、取り込んだ後に手で直されています。管理画面の「取り込む」で取り込むと、手で直した内容は新しい週報で上書きされます（自動では書き換えません）',
				EAWI_Auto_Logic::GUARD_NO_RECORD => 'この週の週報が、記事の中の週と違います（このプラグインで取り込んだ記録が無い週のため、手で直した内容かもしれません）。管理画面の「取り込む」で取り込むと、記事の中のこの週は新しい週報で上書きされます（自動では書き換えません）',
			);
			$c       = array( 'result' => 'corrected', 'execute' => false, 'key' => 'corrected:' . $sha . ':' . $now->getTimestamp(), 'message' => isset( $msgs[ $guard ] ) ? $msgs[ $guard ] : $msgs[ EAWI_Auto_Logic::GUARD_PRISTINE ] );
			$subject = sprintf( '[EA週報 自動取り込み] %s週：週報が作り直されています（差し替えは手で）', self::week_short( $week ) );
			$ws['last_reported_sha'] = $sha;
		}
		if ( ! EAWI_Auto_Logic::should_notify( $c, $ws ) ) {
			return $ws;
		}
		$sent = self::notify( $ws, $c['key'], $subject, self::body( $week, $c, $prep, null, $s ), $s );
		self::log( array( 'week' => $week, 'result' => $c['result'], 'message' => $c['message'] . ( $sent ? '' : '（メールを送れませんでした。次の確認でもう一度送ります）' ), 'notified' => $sent, 'context' => 'cron' ) );
		return $ws;
	}

	/**
	 * この週の自動の書き込みを止めている理由（止めていなければ null）。
	 *
	 * @return array{message:string, at:int}|null
	 */
	private static function halted( $week ) {
		$states = self::states_fresh();
		if ( empty( $states[ $week ]['halted'] ) ) {
			return null;
		}
		$h = $states[ $week ]['halted'];
		return is_array( $h ) ? array( 'message' => (string) $h['message'], 'at' => (int) $h['at'] ) : array( 'message' => (string) $h, 'at' => 0 );
	}

	private static function set_halted( $week, $message ) {
		$states                    = self::states_fresh();
		$states[ $week ]           = isset( $states[ $week ] ) && is_array( $states[ $week ] ) ? $states[ $week ] : array();
		$states[ $week ]['halted'] = array( 'message' => (string) $message, 'at' => time() );
		update_option( self::OPT_STATE, $states, false );
	}

	/** 記事の本文の中の、その週の部分の SHA-256（無ければ null） */
	public static function block_sha( $content, $week ) {
		$id    = 'ea-weekly-' . str_replace( '-', '', $week );
		$found = EAWI_Splicer::find_blocks( (string) $content );
		if ( empty( $found['ok'] ) || empty( $found['blocks'] ) ) {
			return null;
		}
		foreach ( $found['blocks'] as $b ) {
			if ( $b['id'] === $id ) {
				return hash( 'sha256', substr( $content, $b['start'], $b['end'] - $b['start'] ) );
			}
		}
		return null;
	}

	/**
	 * 取り込み（または同じ内容の確認）の記録。月号（本番の取り込み先）への取り込みだけを記録する。
	 * 手動の「取り込む」からも呼ぶ（EAWI_Importer::execute）。
	 */
	public static function remember_import( $week, $post_id, $source_sha, $by, $ledger = null ) {
		clean_post_cache( (int) $post_id );
		$post = get_post( (int) $post_id );
		if ( ! $post ) {
			return;
		}
		$saved = self::block_sha( $post->post_content, $week );
		if ( null === $saved ) {
			return;
		}
		$records = self::imported();
		$history = array();
		if ( isset( $records[ $week ] ) && is_array( $records[ $week ] ) && (int) $records[ $week ]['post_id'] === (int) $post_id ) {
			// それより前に保存した版（記事の中が古い版に戻ったことに気づくため。最大5件）
			$history = isset( $records[ $week ]['history'] ) && is_array( $records[ $week ]['history'] ) ? $records[ $week ]['history'] : array();
			if ( (string) $records[ $week ]['saved_sha'] !== $saved ) {
				$history[] = (string) $records[ $week ]['saved_sha'];
			}
			$history = array_slice( array_values( array_unique( array_diff( $history, array( $saved ) ) ) ), -5 );
		}
		$records[ $week ] = array(
			'post_id'    => (int) $post_id,
			'saved_sha'  => $saved,
			'source_sha' => (string) $source_sha,
			'history'    => $history,
			'at'         => time(),
			'by'         => (string) $by,
		);
		if ( is_array( $ledger ) && isset( $ledger['event_facts'] ) ) {
			// 次に作り直された週報を差し替えたとき、メールに「何が変わったか」を書くための要約
			$records[ $week ]['ledger'] = array(
				'generated_at' => isset( $ledger['generated_at'] ) ? (string) $ledger['generated_at'] : '',
				'events'       => isset( $ledger['events'] ) ? (int) $ledger['events'] : 0,
				'star3'        => isset( $ledger['star3'] ) ? (int) $ledger['star3'] : 0,
				'windows'      => isset( $ledger['windows'] ) ? (int) $ledger['windows'] : 0,
				'facts'        => (array) $ledger['event_facts'],
			);
		}
		update_option( self::OPT_IMPORTED, EAWI_Auto_Logic::prune_weeks( $records, self::KEEP_IMPORTED ), false );
		if ( 'manual' === $by && null !== self::halted( $week ) ) {
			// 管理画面から手で取り込んだ → この週の自動の書き込みを再開する
			$states = self::states_fresh();
			unset( $states[ $week ]['halted'] );
			update_option( self::OPT_STATE, $states, false );
			self::log( array( 'week' => $week, 'result' => 'settings', 'message' => '手で取り込んだため、この週の自動の取り込みを再開しました' ) );
		}
	}

	public static function imported() {
		$r = get_option( self::OPT_IMPORTED );
		return is_array( $r ) ? $r : array();
	}

	public static function states() {
		$r = get_option( self::OPT_STATE );
		return is_array( $r ) ? $r : array();
	}

	/** データベースから読み直した週ごとの記録（ロックを取った後に、ほかの実行が書いた内容を読み落とさないため） */
	private static function states_fresh() {
		wp_cache_delete( self::OPT_STATE, 'options' );
		return self::states();
	}

	public static function log_entries() {
		$r = get_option( self::OPT_LOG );
		return is_array( $r ) ? $r : array();
	}

	private static function log( array $entry ) {
		$entry += array( 'week' => '', 'result' => '', 'message' => '', 'notified' => false, 'context' => '' );
		$entry['time'] = time();
		update_option( self::OPT_LOG, EAWI_Auto_Logic::append_log( self::log_entries(), $entry, self::LOG_MAX ), false );
	}

	/* ---------- ロック（同時に2つの確認・取り込みが走らないように。手動の「取り込む」でも使う） ---------- */

	/**
	 * ロックを取る。データベースの1行の INSERT IGNORE（入れられたのが1つだけ）で決めるので、同時に呼ばれても1つしか取れない
	 * （WordPress 本体の更新のロック WP_Upgrader::create_lock と同じ方法）。10分より古いロックは、途中で止まった実行の残り
	 * とみなし、読んだ値のままのときだけ置き換える（同時に置き換えようとしても1つしか成功しない）。
	 */
	/** 取ったロックの目印（時刻:乱数）。外すときは、自分の目印のままのときだけ外す */
	private static $lock_token = '';

	public static function lock() {
		global $wpdb;
		$now   = time();
		$token = $now . ':' . wp_generate_password( 12, false );
		$ins   = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO `{$wpdb->options}` ( `option_name`, `option_value`, `autoload` ) VALUES ( %s, %s, 'no' )", self::OPT_LOCK, $token ) );
		if ( 1 === $ins ) {
			self::$lock_token = $token;
			self::forget_lock_cache();
			return true;
		}
		$old = $wpdb->get_var( $wpdb->prepare( "SELECT `option_value` FROM `{$wpdb->options}` WHERE `option_name` = %s", self::OPT_LOCK ) );
		if ( null !== $old && $now - (int) $old > self::LOCK_STALE ) {
			$upd = $wpdb->query( $wpdb->prepare( "UPDATE `{$wpdb->options}` SET `option_value` = %s WHERE `option_name` = %s AND `option_value` = %s", $token, self::OPT_LOCK, $old ) );
			if ( 1 === $upd ) {
				self::$lock_token = $token;
				self::forget_lock_cache();
				return true;
			}
		}
		return false;
	}

	public static function unlock() {
		global $wpdb;
		if ( '' !== self::$lock_token ) {
			$wpdb->delete( $wpdb->options, array( 'option_name' => self::OPT_LOCK, 'option_value' => self::$lock_token ) );
			self::$lock_token = '';
		}
		self::forget_lock_cache();
	}

	private static function forget_lock_cache() {
		wp_cache_delete( self::OPT_LOCK, 'options' );
		$notoptions = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $notoptions ) && isset( $notoptions[ self::OPT_LOCK ] ) ) {
			unset( $notoptions[ self::OPT_LOCK ] );
			wp_cache_set( 'notoptions', $notoptions, 'options' );
		}
	}

	/* ---------- メール ---------- */

	/** 直前のメール送信の失敗の理由 */
	private static $mail_error = '';

	private static function mail( $subject, $body, $to ) {
		self::$mail_error = '';
		if ( ! is_email( $to ) ) {
			self::$mail_error = '通知先のメールアドレスが正しくありません';
			return false;
		}
		$capture = static function ( $error ) {
			if ( is_wp_error( $error ) ) {
				self::$mail_error = $error->get_error_message();
			}
		};
		add_action( 'wp_mail_failed', $capture );
		$ok = (bool) wp_mail( $to, $subject, $body );
		remove_action( 'wp_mail_failed', $capture );
		if ( ! $ok && '' === self::$mail_error ) {
			self::$mail_error = 'wp_mail が失敗しました';
		}
		return $ok;
	}

	/**
	 * テストメール（管理画面の「テストメールを送る」）。
	 *
	 * @return array{ok:bool, to:string, error?:string}
	 */
	public static function send_test_mail( $to ) {
		$body = implode(
			"\n",
			array(
				'EA週報 取り込みプラグインのテストメールです。',
				'このメールが届いていれば、自動取り込みのお知らせも同じアドレスに届きます。',
				'',
				'サイト: ' . home_url( '/' ),
				'設定・記録: ' . admin_url( 'tools.php?page=ea-weekly-importer' ),
			)
		);
		$ok = self::mail( '[EA週報 自動取り込み] テストメール', $body, (string) $to );
		return $ok ? array( 'ok' => true, 'to' => (string) $to ) : array( 'ok' => false, 'to' => (string) $to, 'error' => self::$mail_error );
	}

	public static function week_short( $week ) {
		$d = DateTime::createFromFormat( '!Y-m-d', (string) $week, EAWI_Auto_Logic::tz() );
		return $d ? sprintf( '%d/%d', (int) $d->format( 'n' ), (int) $d->format( 'j' ) ) : (string) $week;
	}

	public static function week_label( $week ) {
		$d = DateTime::createFromFormat( '!Y-m-d', (string) $week, EAWI_Auto_Logic::tz() );
		if ( ! $d ) {
			return (string) $week;
		}
		$e = ( clone $d )->modify( '+4 day' );
		return sprintf( '%d/%d（月）〜%d/%d（金）', (int) $d->format( 'n' ), (int) $d->format( 'j' ), (int) $e->format( 'n' ), (int) $e->format( 'j' ) );
	}

	private static function subject( $week, array $c, $res ) {
		$note = ( EAWI_Auto_Logic::R_IMPORTED === $c['result'] && is_array( $res ) && ! empty( $res['warnings'] ) ) ? '（注意あり）' : '';
		if ( EAWI_Auto_Logic::R_IMPORTED === $c['result'] && is_array( $res ) && ! empty( $res['post_id'] ) ) {
			$p = get_post( (int) $res['post_id'] );
			if ( $p && 'publish' !== $p->post_status ) {
				$note .= '（' . self::status_label( $p->post_status ) . '・公開が必要）';
			}
		}
		return sprintf( '[EA週報 自動取り込み] %s週：%s%s', self::week_short( $week ), EAWI_Auto_Logic::result_label( $c['result'] ), $note );
	}

	private static function body( $week, array $c, $prep, $res, array $s, $prev_record = null ) {
		$l   = array();
		$l[] = 'EA週報の自動取り込みからのお知らせです。';
		$l[] = '';
		$l[] = 'サイト: ' . home_url( '/' );
		$l[] = '週: ' . self::week_label( $week );
		$l[] = '結果: ' . EAWI_Auto_Logic::result_label( $c['result'] );
		$l[] = '内容: ' . $c['message'];
		if ( is_array( $prep ) && isset( $prep['ledger'] ) && is_array( $prep['ledger'] ) ) {
			$led = $prep['ledger'];
			$l[] = '';
			$l[] = '台帳の判定: ' . ( '' === (string) $led['outcome'] ? '不明' : $led['outcome'] );
			if ( isset( $led['generated_at'] ) && '' !== (string) $led['generated_at'] ) {
				$l[]  = '生成日時: ' . $led['generated_at'];
				$gen  = strtotime( (string) $led['generated_at'] );
				$lag  = $gen ? time() - $gen : -1;
				if ( $lag >= 0 && in_array( $c['result'], array( EAWI_Auto_Logic::R_IMPORTED, EAWI_Auto_Logic::R_WOULD ), true ) ) {
					$l[] = sprintf( '週報の生成から、この確認まで: %d時間%d分', intdiv( $lag, 3600 ), intdiv( $lag % 3600, 60 ) );
				}
			}
			if ( isset( $led['events'], $led['star3'], $led['windows'] ) ) {
				$l[] = sprintf( '掲載イベント: %d件（★★★ %d件、発表枠 %d）', (int) $led['events'], (int) $led['star3'], (int) $led['windows'] );
			}
			// 作り直された週報で差し替えたとき: 前に取り込んだ版から何が変わったか
			if ( is_array( $prev_record ) && isset( $prev_record['ledger']['facts'], $led['event_facts'] ) && is_array( $res ) && isset( $res['action'] ) && 'replace' === $res['action'] ) {
				$pl  = $prev_record['ledger'];
				$l[] = sprintf( '前に取り込んだ版: 生成 %s、掲載イベント %d件（★★★ %d件、発表枠 %d）', $pl['generated_at'], (int) $pl['events'], (int) $pl['star3'], (int) $pl['windows'] );
				$d   = EAWI_Auto_Logic::diff_events( (array) $pl['facts'], (array) $led['event_facts'] );
				$any = false;
				foreach ( array( 'added' => '追加', 'removed' => '削除', 'changed' => '変更' ) as $k => $label ) {
					if ( $d[ $k ] ) {
						$any = true;
						$l[] = sprintf( '%s（%d件）:', $label, count( $d[ $k ] ) );
						foreach ( array_slice( $d[ $k ], 0, 15 ) as $line ) {
							$l[] = '・' . $line;
						}
						if ( count( $d[ $k ] ) > 15 ) {
							$l[] = sprintf( '・ほか %d件', count( $d[ $k ] ) - 15 );
						}
					}
				}
				if ( ! $any ) {
					$l[] = 'イベント（名前・時刻・重要度）の変更はありません（表示の文面などだけの変更）';
				}
			}
		}
		$post_id = 0;
		if ( is_array( $res ) && ! empty( $res['post_id'] ) ) {
			$post_id = (int) $res['post_id'];
		} elseif ( is_array( $prep ) && isset( $prep['target']['post_id'] ) ) {
			$post_id = (int) $prep['target']['post_id'];
		}
		if ( $post_id ) {
			clean_post_cache( $post_id );
			$post = get_post( $post_id );
			if ( $post ) {
				$l[] = '';
				$l[] = sprintf( '記事: %s（ID %d、状態 %s）', $post->post_title, $post_id, self::status_label( $post->post_status ) );
				$l[] = '表示: ' . get_permalink( $post );
				$l[] = '編集画面: ' . admin_url( 'post.php?post=' . $post_id . '&action=edit' );
				if ( 'publish' !== $post->post_status ) {
					$l[] = '※ この月号はまだ公開されていません。内容を確かめて、編集画面から公開してください。';
				}
			}
		} elseif ( is_array( $prep ) && isset( $prep['create'] ) ) {
			$l[] = '';
			if ( EAWI_Auto_Logic::R_WOULD === $c['result'] ) {
				$l[] = sprintf( '月号: %s（slug %s）を新しく作ります（自動で取り込む設定のときの状態: %s）', $prep['create']['title'], $prep['create']['slug'], 'publish' === $s['create_status'] && ! self::create_warnings( $prep ) ? '公開' : '下書き' );
			} else {
				$l[] = sprintf( '月号: %s（slug %s）は、まだありません', $prep['create']['title'], $prep['create']['slug'] );
			}
		}
		if ( is_array( $res ) && ! empty( $res['revisions']['pre_import_id'] ) ) {
			$l[] = sprintf( '取り込み前の内容: リビジョン（ID %d） %s', (int) $res['revisions']['pre_import_id'], admin_url( 'revision.php?revision=' . (int) $res['revisions']['pre_import_id'] ) );
		}
		$warnings = array();
		if ( is_array( $prep ) && ! empty( $prep['warnings'] ) ) {
			$warnings = array_merge( $warnings, $prep['warnings'] );
		}
		if ( is_array( $res ) && ! empty( $res['warnings'] ) ) {
			$warnings = array_merge( $warnings, $res['warnings'] );
		}
		if ( $warnings ) {
			$l[] = '';
			$l[] = '注意:';
			foreach ( array_unique( $warnings ) as $w ) {
				$l[] = '・' . $w;
			}
		}
		$l[] = '';
		if ( EAWI_Auto_Logic::MODE_NOTIFY === $s['mode'] && EAWI_Auto_Logic::R_WOULD === $c['result'] ) {
			$l[] = '今は「お知らせだけ」の設定のため、記事は変えていません。この週は、これまでどおり管理画面（ツール ＞ EA週報を取り込む）の「取り込む」で取り込んでください（取り込んだ後の確認は「変更なし」になり、メールは来ません）。';
		}
		$l[] = '設定・記録: ' . admin_url( 'tools.php?page=ea-weekly-importer' );
		$l[] = '自動取り込みを止めるには: ツール ＞ EA週報を取り込む ＞ 自動取り込み で「OFF」を選んで保存（記事はそのまま残ります）。取り込み前に戻すには、記事の編集画面の「リビジョン」で取り込み前の版を復元します。';
		$l[] = '（このメールは、EA週報 取り込みプラグインが自動で送っています）';
		return implode( "\n", $l );
	}

	private static function deadline_body( $week, $why, array $ws, $c, array $s ) {
		$l   = array();
		$l[] = 'EA週報の自動取り込みからのお知らせです。';
		$l[] = '';
		$l[] = 'サイト: ' . home_url( '/' );
		$l[] = sprintf( '日曜18時を過ぎましたが、%s の週報がまだ記事に入っていません（読者に見える状態ではありません）。', self::week_label( $week ) );
		$l[] = '記事の状態: ' . $why;
		$last = is_array( $c ) ? $c['result'] : ( isset( $ws['last_result'] ) ? $ws['last_result'] : '' );
		$msg  = is_array( $c ) ? $c['message'] : ( isset( $ws['last_message'] ) ? $ws['last_message'] : '' );
		if ( '' !== $last ) {
			$l[] = '最後の確認の結果: ' . EAWI_Auto_Logic::result_label( $last ) . ( '' !== $msg ? '（' . $msg . '）' : '' );
		} else {
			$l[] = '最後の確認の結果: この週の確認の記録がありません（土日に予約の処理が動いていない可能性があります）';
		}
		$l[] = '';
		if ( EAWI_Auto_Logic::R_NOT_FOUND === $last ) {
			$l[] = 'GitHub にこの週の週報がまだありません。週報の生成が止まっている（HOLD・要確認）可能性があります。GitHub の Issue や、GitHub Actions からのメールを確認してください。';
		}
		if ( EAWI_Auto_Logic::MODE_NOTIFY === $s['mode'] ) {
			$l[] = '今は「お知らせだけ」の設定のため、自動では取り込みません。管理画面から手で取り込んでください。';
		}
		$l[] = '設定・記録: ' . admin_url( 'tools.php?page=ea-weekly-importer' );
		$l[] = '自動取り込みを止めるには: ツール ＞ EA週報を取り込む ＞ 自動取り込み で「OFF」を選んで保存。';
		$l[] = '（このメールは、EA週報 取り込みプラグインが自動で送っています）';
		return implode( "\n", $l );
	}

	public static function status_label( $status ) {
		$labels = array( 'publish' => '公開', 'draft' => '下書き', 'private' => '非公開', 'pending' => 'レビュー待ち', 'future' => '予約' );
		return isset( $labels[ $status ] ) ? $labels[ $status ] : (string) $status;
	}
}
