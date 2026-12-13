<?php
/**
 * 自動取り込みの判断（WordPressに依存しない純粋なPHP。単体テストから直接呼ぶ）。
 *
 * - いつ確認するか（土曜0時〜月曜6時・日本時間）と、どの週を確認するか
 * - 確認の結果（EAWI_Importer::prepare() の戻り値）を、何もしない／知らせる／取り込む に振り分ける
 * - 同じ知らせを何度も送らないための判断
 *
 * @package EA_Weekly_Importer
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'EAWI_STANDALONE' ) ) {
	exit;
}

class EAWI_Auto_Logic {

	const MODE_OFF    = 'off';    // 自動では何もしない
	const MODE_NOTIFY = 'notify'; // 取り込む内容をメールで知らせるだけ（記事は変えない）
	const MODE_IMPORT = 'import'; // 自動で取り込む

	/** 月曜は何時まで確認を続けるか（日曜の夜遅くの作り直しを拾うため） */
	const MONDAY_END_HOUR = 6;

	/** この時刻（日曜・日本時間）を過ぎても来週分が入っていなければ知らせる */
	const DEADLINE_HOUR = 18;

	/** 同じ取得エラーが何回続いたら知らせるか（GitHubの配信の切り替わり中の一時的な食い違いは知らせない） */
	const ERROR_REPEAT = 2;

	/* 確認の結果 */
	const R_NOT_FOUND = 'not_found';     // GitHubにまだ無い（生成前）
	const R_ERROR     = 'error';         // 取得・照合のエラー
	const R_BLOCKED   = 'blocked';       // 取り込めない理由がある（判定がPUBLISH_READYでない など）
	const R_NOOP      = 'noop';          // 記事に同じ内容がすでにある
	const R_MANUAL    = 'manual_needed'; // 記事の中のこの週が、前回の取り込みの後に変わっている（手で取り込む）
	const R_WOULD     = 'would_import';  // お知らせだけのモードで、取り込める状態
	const R_IMPORTED  = 'imported';      // 取り込んだ
	const R_FAILED    = 'failed';        // 取り込みを途中で止めた（記事は取り込み前の内容）
	const R_KEPT      = 'kept_hand_edit'; // 記事の中のこの週が手で直されていて、GitHubの週報は前回のまま（そのままにする）
	const R_EDITING   = 'editing';       // 月号を編集画面で開いている人がいる（次の確認で取り込む）
	const R_HALTED    = 'halted';        // 前回の自動取り込みで記事に書き込んだ後に問題が起きたため、この週の自動の書き込みを止めている

	/*
	 * 記事に書き込む前の確認（前回このプラグインが取り込んだ記録 eawi_imported との突き合わせ）
	 * 差し替え（replace）のとき:
	 */
	const GUARD_PRISTINE    = 'pristine';    // 記事の中のこの週は、前回保存・確認した内容のまま → 差し替えてよい
	const GUARD_SAME_SOURCE = 'same_source'; // GitHubの週報は前回取り込んだときのまま（記事の中だけが違う＝手で直した等）→ そのまま
	const GUARD_CONFLICT    = 'conflict';    // 記事の中が前回の後に変わり、GitHubの週報も変わった → 手で取り込む
	const GUARD_NO_RECORD   = 'no_record';   // 取り込みの記録が無い → 手で取り込む
	const GUARD_REVERTED    = 'reverted';    // 週報は前回のままだが、記事の中が前に取り込んだ古い版に戻っている → 知らせる（リビジョンで戻した可能性もあるので書き換えない）
	/* 追加・月号の作成（insert / init / create）のとき: */
	const GUARD_FRESH   = 'fresh';   // まだ取り込んでいない週報 → 追加してよい
	const GUARD_REMOVED = 'removed'; // 前に取り込んだ週が、記事に無い（消された・リビジョンで戻された・月号が無くなった）→ 入れ直さない
	const GUARD_TRASHED   = 'trashed';   // 月号を作るときに、同じ月号がゴミ箱にある → 新しく作らない
	const GUARD_LOOKALIKE = 'lookalike'; // 月号を作るときに、slug は違うが同じタイトルの記事がある → 新しく作らない

	/** 内容そのものの問題（時間をおいても変わらない）→ 2回続くのを待たずに知らせる */
	const DETERMINISTIC_CODES = array( 'ledger_parse', 'html_normalize', 'html_safety', 'bad_week', 'ledger_bad_url', 'html_bad_url', 'ledger_too_large', 'html_too_large' );

	public static function modes() {
		return array( self::MODE_OFF, self::MODE_NOTIFY, self::MODE_IMPORT );
	}

	public static function tz() {
		return new DateTimeZone( 'Asia/Tokyo' );
	}

	/** 確認する時間帯か（土曜0:00〜月曜5:59、日本時間） */
	public static function in_window( DateTimeImmutable $now ) {
		$now = $now->setTimezone( self::tz() );
		$dow = (int) $now->format( 'N' ); // 1=月 … 6=土 7=日
		return 6 === $dow || 7 === $dow || ( 1 === $dow && (int) $now->format( 'G' ) < self::MONDAY_END_HOUR );
	}

	/**
	 * 確認する週（月曜日、YYYY-MM-DD）。週報の生成（scripts/lib/dates.js の getTargetWeek: 土日は次の月曜）と同じ週。
	 * 土曜→2日後の月曜、日曜→翌日の月曜、月〜金→その週の月曜（時間帯の外で「今すぐ確認する」を押したとき用）。
	 */
	public static function target_week( DateTimeImmutable $now ) {
		$now = $now->setTimezone( self::tz() );
		$day = new DateTimeImmutable( $now->format( 'Y-m-d' ), self::tz() );
		$dow = (int) $day->format( 'N' );
		if ( 6 === $dow ) {
			return $day->modify( '+2 day' )->format( 'Y-m-d' );
		}
		if ( 7 === $dow ) {
			return $day->modify( '+1 day' )->format( 'Y-m-d' );
		}
		return $day->modify( '-' . ( $dow - 1 ) . ' day' )->format( 'Y-m-d' );
	}

	/** 週（月曜）の前日（日曜）の DEADLINE_HOUR 時を過ぎたか */
	public static function deadline_passed( DateTimeImmutable $now, $week ) {
		$monday = DateTime::createFromFormat( '!Y-m-d', (string) $week, self::tz() );
		if ( ! $monday ) {
			return false;
		}
		$deadline = ( clone $monday )->modify( '-1 day' )->setTime( self::DEADLINE_HOUR, 0, 0 );
		return $now->getTimestamp() >= $deadline->getTimestamp();
	}

	/**
	 * prepare() の結果を振り分ける。
	 *
	 * @param array     $prep           EAWI_Importer::prepare() の戻り値。
	 * @param string    $mode           MODE_NOTIFY | MODE_IMPORT。
	 * @param string|null $guard 書き込む前の確認の結果（GUARD_*）。replace は PRISTINE/SAME_SOURCE/CONFLICT/NO_RECORD、
	 *                           insert/init/create は FRESH/REMOVED。書き込まない結果のときは null。
	 * @return array{result:string, execute:bool, key:string|null, message:string}
	 *               key は知らせるときの重複防止の目印（null は知らせない）。
	 */
	public static function classify( array $prep, $mode, $guard ) {
		if ( empty( $prep['ok'] ) ) {
			if ( ! empty( $prep['not_found'] ) ) {
				return self::out( self::R_NOT_FOUND, false, null, 'GitHubにまだこの週の週報がありません（生成前）' );
			}
			$err = isset( $prep['error'] ) ? (string) $prep['error'] : '不明なエラー';
			// 「同じエラーが続いたか」は失敗の種類（code）で比べる（通信エラーの文面には毎回変わる数字が入るため）
			$kind = ( isset( $prep['code'] ) && '' !== (string) $prep['code'] ) ? (string) $prep['code'] : md5( $err );
			if ( in_array( $kind, self::DETERMINISTIC_CODES, true ) ) {
				return self::out( self::R_BLOCKED, false, 'blocked:' . $kind . ':' . md5( $err ), $err );
			}
			return self::out( self::R_ERROR, false, 'error:' . $kind, $err );
		}
		if ( empty( $prep['importable'] ) ) {
			$reasons = array();
			if ( ! empty( $prep['blocking'] ) && is_array( $prep['blocking'] ) ) {
				$reasons = array_values( array_map( 'strval', $prep['blocking'] ) );
			}
			if ( ! $reasons ) {
				$reasons[] = '取り込める状態ではありません';
			}
			$sha = isset( $prep['html_sha256'] ) ? (string) $prep['html_sha256'] : '';
			return self::out( self::R_BLOCKED, false, 'blocked:' . md5( implode( "\n", $reasons ) . '|' . $sha ), implode( ' ／ ', $reasons ) );
		}
		$action = isset( $prep['plan']['action'] ) ? (string) $prep['plan']['action'] : '';
		$sha    = isset( $prep['html_sha256'] ) ? (string) $prep['html_sha256'] : '';
		if ( 'noop' === $action ) {
			return self::out( self::R_NOOP, false, null, '記事に同じ内容の週がすでにあります' );
		}
		if ( ! in_array( $action, array( 'insert', 'init', 'replace', 'create' ), true ) ) {
			return self::out( self::R_BLOCKED, false, 'blocked:' . md5( 'action:' . $action . '|' . $sha ), '想定していない処理（' . $action . '）のため取り込みません' );
		}
		if ( 'replace' === $action && self::GUARD_PRISTINE !== $guard ) {
			if ( self::GUARD_SAME_SOURCE === $guard ) {
				// GitHubの週報は前回取り込んだときのまま。記事の中だけが違う（手で直した、保存時に整えられた等）→ そのままにする
				return self::out( self::R_KEPT, false, null, 'GitHubの週報は前回取り込んだときから変わっていません。記事の中のこの週は、その後に手で直されたなどで違っていますが、そのままにしました' );
			}
			if ( self::GUARD_REVERTED === $guard ) {
				return self::out( self::R_MANUAL, false, 'manual:reverted:' . $sha, '記事の中のこの週が、前に取り込んだ古い版に戻っています。リビジョンで戻した場合は、そのままで構いません。編集画面を開いたまま「更新」して古い版で上書きした場合は、管理画面から手で取り込んでください（自動では書き換えません）' );
			}
			if ( self::GUARD_CONFLICT === $guard ) {
				$msg = '週報が作り直されましたが、記事の中のこの週は前回の取り込みの後に手で直されています。手で直した内容を上書きしないため、自動では差し替えません。新しい週報に入れ替えるときは、管理画面から手で取り込んでください';
			} else {
				$msg = 'この週は記事にありますが、このプラグインで取り込んだ記録がありません（1.0.x で取り込んだ週、または手で貼った週）。手で直した内容を上書きしないため、自動では差し替えません。新しい週報に入れ替えるときは、管理画面から手で取り込んでください';
			}
			return self::out( self::R_MANUAL, false, 'manual:' . $guard . ':' . $sha, $msg );
		}
		if ( 'replace' !== $action && self::GUARD_REMOVED === $guard ) {
			return self::out( self::R_MANUAL, false, 'manual:removed:' . $sha, '前に取り込んだこの週が、記事にありません（消された、リビジョンで戻された、または月号が無くなった可能性）。自動では入れ直しません。入れ直すときは、管理画面から手で取り込んでください' );
		}
		if ( 'create' === $action && self::GUARD_TRASHED === $guard ) {
			return self::out( self::R_MANUAL, false, 'manual:trashed:' . $sha, 'この月の月号がゴミ箱にあります。自動では新しい月号を作りません。ゴミ箱から戻すか、管理画面から手で取り込んでください' );
		}
		if ( 'create' === $action && self::GUARD_LOOKALIKE === $guard ) {
			return self::out( self::R_MANUAL, false, 'manual:lookalike:' . $sha, '同じタイトルの月号らしき記事があります（slug が YYYYMM の形ではない）。二重に作らないため、自動では新しい月号を作りません。その記事の slug を YYYYMM（例: 202701）にするか、管理画面から手で取り込んでください' );
		}
		if ( self::MODE_IMPORT === $mode ) {
			return self::out( self::R_IMPORTED, true, 'imported:' . $action . ':' . $sha, self::action_label( $action ) );
		}
		return self::out( self::R_WOULD, false, 'would:' . $action . ':' . $sha, self::action_label( $action ) );
	}

	/**
	 * 書き込む前の確認（GUARD_*）。
	 *
	 * @param string      $action            prepare() の処理（insert|init|replace|create|noop）。
	 * @param array|null  $record            前回の取り込みの記録（post_id, saved_sha: 保存後の記事の中のこの週の SHA-256,
	 *                                       source_sha: 取り込んだ週報の SHA-256, history: それより前に保存した版の SHA-256）。無ければ null。
	 * @param string|null $current_block_sha 今の記事の中のこの週の SHA-256（無ければ null）。
	 * @param string      $html_sha          今回 GitHub から取得した週報の SHA-256。
	 * @param int         $post_id           取り込み先の記事 ID（月号を作るときは 0）。
	 * @return string|null 書き込む処理でなければ null。
	 */
	public static function guard( $action, $record, $current_block_sha, $html_sha, $post_id ) {
		$has = is_array( $record ) && isset( $record['post_id'], $record['saved_sha'], $record['source_sha'] );
		if ( 'replace' === $action ) {
			if ( ! $has || (int) $record['post_id'] !== (int) $post_id ) {
				return self::GUARD_NO_RECORD;
			}
			if ( (string) $record['source_sha'] === (string) $html_sha ) {
				$history = isset( $record['history'] ) && is_array( $record['history'] ) ? $record['history'] : array();
				if ( null !== $current_block_sha && (string) $current_block_sha !== (string) $record['saved_sha'] && in_array( (string) $current_block_sha, $history, true ) ) {
					return self::GUARD_REVERTED;
				}
				return self::GUARD_SAME_SOURCE;
			}
			if ( null !== $current_block_sha && (string) $current_block_sha === (string) $record['saved_sha'] ) {
				return self::GUARD_PRISTINE;
			}
			return self::GUARD_CONFLICT;
		}
		if ( in_array( $action, array( 'insert', 'init' ), true ) ) {
			// この記事に前に取り込んだ週が無い → 誰かが消した（週報が作り直されていても、入れ直さない）
			return ( $has && (int) $record['post_id'] === (int) $post_id ) ? self::GUARD_REMOVED : self::GUARD_FRESH;
		}
		if ( 'create' === $action ) {
			// 前に取り込んだ週の月号が無い → 月号が消された（新しく作らない）
			return $has ? self::GUARD_REMOVED : self::GUARD_FRESH;
		}
		return null;
	}

	/**
	 * 取り込みを実行した後の結果（execute() の戻り値から）。
	 * 記事への書き込み（取り込んだ・書き込んだ後に止めた）は、そのたびに必ず知らせる（目印に $event_id を付けて、
	 * 同じ内容の書き込みが後でもう一度あっても知らせる）。
	 */
	public static function after_execute( array $res, array $classified, $event_id ) {
		if ( ! empty( $res['ok'] ) ) {
			$action = isset( $res['action'] ) ? (string) $res['action'] : '';
			if ( 'noop' === $action ) {
				return self::out( self::R_NOOP, false, null, '記事に同じ内容の週がすでにあります' );
			}
			return self::out( self::R_IMPORTED, false, $classified['key'] . ':' . $event_id, self::action_label( $action ) );
		}
		$err = isset( $res['error'] ) ? (string) $res['error'] : '不明なエラー';
		if ( empty( $res['written'] ) ) {
			// 記事に書き込む前に止まった（確認の後に記事が更新された等）→ 次の確認でやり直す。続いたら知らせる
			return self::out( self::R_ERROR, false, 'error:execute:' . md5( $err ), $err );
		}
		// 記事に書き込んだ後に問題が見つかった → すぐ知らせ、この週の自動の書き込みを止める
		return self::out( self::R_FAILED, false, 'failed:' . md5( $err ) . ':' . $event_id, $err );
	}

	/**
	 * 知らせるか。$week_state は週ごとの記録（notified: 送った key の一覧、errors: 同じエラーが続いた回数）。
	 */
	public static function should_notify( array $classified, array $week_state ) {
		$key = $classified['key'];
		if ( null === $key ) {
			return false;
		}
		$sent = isset( $week_state['notified'] ) && is_array( $week_state['notified'] ) ? $week_state['notified'] : array();
		if ( in_array( $key, $sent, true ) ) {
			return false;
		}
		if ( self::R_ERROR === $classified['result'] ) {
			$streak = ( isset( $week_state['error_key'], $week_state['error_count'] ) && $week_state['error_key'] === $key ) ? (int) $week_state['error_count'] : 0;
			return $streak >= self::ERROR_REPEAT;
		}
		return true;
	}

	/** 今回の結果を週の記録に反映する（知らせた key の記録は呼び出し側が送信の後で行う） */
	public static function update_week_state( array $week_state, array $classified, $now_ts ) {
		$week_state['last_check']   = (int) $now_ts;
		$week_state['last_result']  = $classified['result'];
		$week_state['last_message'] = $classified['message'];
		if ( self::R_ERROR === $classified['result'] ) {
			$same                      = isset( $week_state['error_key'] ) && $week_state['error_key'] === $classified['key'];
			$week_state['error_key']   = $classified['key'];
			$week_state['error_count'] = $same ? (int) $week_state['error_count'] + 1 : 1;
		} else {
			unset( $week_state['error_key'], $week_state['error_count'] );
		}
		if ( in_array( $classified['result'], array( self::R_IMPORTED, self::R_NOOP, self::R_KEPT ), true ) ) {
			$week_state['ok_at'] = (int) $now_ts;
		}
		return $week_state;
	}

	/** 週の記録に「知らせた」ことを残す */
	public static function mark_notified( array $week_state, $key ) {
		$sent   = isset( $week_state['notified'] ) && is_array( $week_state['notified'] ) ? $week_state['notified'] : array();
		$sent[] = (string) $key;
		// 古いものから捨てる（1週あたり20件まで）
		$week_state['notified'] = array_slice( array_values( array_unique( $sent ) ), -20 );
		return $week_state;
	}

	/**
	 * 期限（日曜18時）を過ぎてもまだ記事に入っていないことを知らせるか（1週に1回）。
	 * 「記事に入っているか」は、最後の確認の結果ではなく、そのときの記事で判断する（$article_ok: 月号が公開されていて、
	 * その週がある）。お知らせだけの設定でも、手で取り込み忘れていれば知らせる。
	 */
	public static function deadline_alert_due( DateTimeImmutable $now, $week, array $week_state, $article_ok ) {
		if ( $article_ok || ! self::deadline_passed( $now, $week ) ) {
			return false;
		}
		$sent = isset( $week_state['notified'] ) && is_array( $week_state['notified'] ) ? $week_state['notified'] : array();
		return ! in_array( 'deadline', $sent, true );
	}

	/**
	 * 取り込みの記録（前回の台帳の要約）と今回の台帳の要約から、変わったイベントを数える（差し替えのメールに書く）。
	 *
	 * @param array $old_facts event_id => array(name, time, importance)
	 * @param array $new_facts 同上
	 * @return array{added:string[], removed:string[], changed:string[]} イベント名（時刻）の一覧
	 */
	public static function diff_events( array $old_facts, array $new_facts ) {
		$label = static function ( $f ) {
			$name = isset( $f['name'] ) ? (string) $f['name'] : '';
			$time = isset( $f['time'] ) && null !== $f['time'] ? (string) $f['time'] : '時刻未定';
			$imp  = isset( $f['importance'] ) ? (int) $f['importance'] : 0;
			return sprintf( '%s（%s%s）', $name, $time, 3 === $imp ? '・★★★' : '' );
		};
		$out = array( 'added' => array(), 'removed' => array(), 'changed' => array() );
		foreach ( $new_facts as $id => $f ) {
			if ( ! isset( $old_facts[ $id ] ) ) {
				$out['added'][] = $label( $f );
			} elseif ( $old_facts[ $id ] != $f ) { // phpcs:ignore -- 配列の中身の比較
				$out['changed'][] = $label( $old_facts[ $id ] ) . ' → ' . $label( $f );
			}
		}
		foreach ( $old_facts as $id => $f ) {
			if ( ! isset( $new_facts[ $id ] ) ) {
				$out['removed'][] = $label( $f );
			}
		}
		return $out;
	}

	/** 週ごとの記録を、新しい週から $keep 週分だけ残す */
	public static function prune_weeks( array $by_week, $keep ) {
		krsort( $by_week, SORT_STRING );
		return array_slice( $by_week, 0, (int) $keep, true );
	}

	/** 管理画面の記録（新しいものが先頭）。直前と同じ週・同じ結果・同じ内容なら回数を増やすだけにする */
	public static function append_log( array $log, array $entry, $max = 50 ) {
		if ( $log ) {
			$first = $log[0];
			if ( isset( $first['week'], $first['result'], $first['message'] ) && $first['week'] === $entry['week'] && $first['result'] === $entry['result'] && $first['message'] === $entry['message'] && empty( $entry['notified'] ) ) {
				$log[0]['time']  = $entry['time'];
				$log[0]['count'] = ( isset( $first['count'] ) ? (int) $first['count'] : 1 ) + 1;
				return $log;
			}
		}
		$entry['count'] = 1;
		array_unshift( $log, $entry );
		return array_slice( $log, 0, (int) $max );
	}

	public static function action_label( $action ) {
		$labels = array(
			'insert'  => '週を追加',
			'init'    => '週を追加（本文が空の記事）',
			'replace' => '同じ週を差し替え',
			'create'  => '月号を新しく作って週を追加',
			'noop'    => '変更なし（同じ内容）',
		);
		return isset( $labels[ $action ] ) ? $labels[ $action ] : (string) $action;
	}

	public static function result_label( $result ) {
		$labels = array(
			self::R_NOT_FOUND => 'GitHubにまだありません',
			self::R_ERROR     => '取得・照合のエラー',
			self::R_BLOCKED   => '取り込めない理由があります',
			self::R_NOOP      => '変更なし（同じ内容）',
			self::R_MANUAL    => '手で取り込んでください',
			self::R_WOULD     => '取り込める状態です（お知らせだけ）',
			self::R_IMPORTED  => '取り込みました',
			self::R_FAILED    => '取り込みを止めました',
			self::R_KEPT      => '手で直した内容のまま（変更なし）',
			self::R_EDITING   => '編集中のため見送り',
			self::R_HALTED    => '自動の取り込みを止めています',
			'deadline'        => '期限を過ぎても入っていません',
			'corrected'       => '週報が作り直されています（差し替えは手で）',
			'interrupted'     => '前回の確認が途中で止まりました',
			'skipped'         => '実行しませんでした',
		);
		return isset( $labels[ $result ] ) ? $labels[ $result ] : (string) $result;
	}

	private static function out( $result, $execute, $key, $message ) {
		return array( 'result' => $result, 'execute' => (bool) $execute, 'key' => $key, 'message' => (string) $message );
	}
}
