<?php
/**
 * 取り込みの準備（確認画面に出す内容の計算）と実行。画面から切り離してあるため、テストからも同じ処理を呼べる。
 *
 * @package EA_Weekly_Importer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EAWI_Importer {

	const MODE_AUTO          = 'auto';          // 月号へ取り込む（本番）
	const MODE_TEST_EXISTING = 'test_existing'; // 指定した非公開・下書きの試験記事へ取り込む
	const MODE_TEST_CREATE   = 'test_create';   // 試験用の月号（非公開、slug YYYYMM-eawi-test）を作る・使う

	/** 試験モードで書き込んでよい記事の状態 */
	const TEST_STATUSES = array( 'draft', 'private', 'pending' );

	/**
	 * 取り込みの準備。記事はまだ一切変えない。
	 *
	 * @param string $week         月曜日（YYYY-MM-DD）。
	 * @param string $mode         MODE_*。
	 * @param int    $test_post_id MODE_TEST_EXISTING のときの記事ID。
	 * @return array ok/error と確認画面に出す内容。importable=false のときは実行できない。
	 */
	public static function prepare( $week, $mode, $test_post_id = 0 ) {
		$r = array(
			'ok'         => false,
			'importable' => false,
			'week'       => $week,
			'mode'       => $mode,
			'warnings'   => array(),
		);
		if ( ! in_array( $mode, array( self::MODE_AUTO, self::MODE_TEST_EXISTING, self::MODE_TEST_CREATE ), true ) ) {
			$r['error'] = '取り込み先の指定が正しくありません';
			return $r;
		}

		$src = EAWI_Source::load_week( $week );
		if ( isset( $src['ledger'] ) ) {
			$r['ledger'] = $src['ledger'];
		}
		if ( ! $src['ok'] ) {
			$r['error']     = $src['error'];
			$r['code']      = isset( $src['code'] ) ? (string) $src['code'] : 'unknown';
			$r['not_found'] = ! empty( $src['not_found'] );
			return $r;
		}
		$r['ok']          = true;
		$r['block']       = $src['block'];
		$r['html_sha256'] = $src['html_sha256'];
		$r['html_bytes']  = strlen( $src['block'] );
		$ymd              = str_replace( '-', '', $week );

		$blocking = array();
		if ( ! $src['ledger']['importable'] ) {
			$blocking[] = sprintf( '台帳の判定が PUBLISH_READY ではありません（%s）。取り込みません', '' === $src['ledger']['outcome'] ? '不明' : $src['ledger']['outcome'] );
		}
		if ( ! current_user_can( 'unfiltered_html' ) ) {
			$blocking[] = 'このユーザーには「HTMLをそのまま保存する権限（unfiltered_html）」がありません。保存時にHTMLが書き換えられる恐れがあるため取り込みません';
		}

		// 取り込み先
		$month_slug = EAWI_Month::slug_for_week( $week );
		$target     = null;
		$create     = null;
		if ( self::MODE_TEST_EXISTING === $mode ) {
			$p = get_post( (int) $test_post_id );
			if ( ! $p || EAWI_POST_TYPE !== $p->post_type ) {
				$blocking[] = sprintf( '試験記事（ID %d）が見つからないか、投稿タイプが %s ではありません', (int) $test_post_id, EAWI_POST_TYPE );
			} elseif ( ! in_array( $p->post_status, self::TEST_STATUSES, true ) ) {
				$blocking[] = sprintf( '試験記事（ID %d）は「%s」です。試験では非公開・下書きの記事だけを使えます', (int) $p->ID, $p->post_status );
			} else {
				$target = $p;
			}
		} else {
			$slug  = self::MODE_TEST_CREATE === $mode ? $month_slug . '-eawi-test' : $month_slug;
			$found = EAWI_Month::find_by_slug( $slug );
			if ( ! $found['ok'] ) {
				$blocking[] = $found['error'];
			} elseif ( $found['post'] ) {
				if ( self::MODE_TEST_CREATE === $mode && ! in_array( $found['post']->post_status, self::TEST_STATUSES, true ) ) {
					$blocking[] = sprintf( '試験用の月号（ID %d、slug %s）が「%s」になっています。試験では非公開・下書きの記事だけを使えます', (int) $found['post']->ID, $slug, $found['post']->post_status );
				} else {
					$target = $found['post'];
				}
			} else {
				$term = EAWI_Month::group_term();
				if ( ! $term['ok'] ) {
					$blocking[] = $term['error'];
				}
				$prev_slug = EAWI_Month::previous_slug( $month_slug );
				$prev      = EAWI_Month::find_by_slug( $prev_slug );
				$prev_post = ( $prev['ok'] && $prev['post'] ) ? $prev['post'] : null;
				$thumb     = $prev_post ? (int) get_post_thumbnail_id( $prev_post ) : 0;
				$create    = array(
					'slug'         => $slug,
					'title'        => ( self::MODE_TEST_CREATE === $mode ? '【試験】' : '' ) . EAWI_Month::title_for_slug( $month_slug ),
					'author'       => $prev_post ? (int) $prev_post->post_author : get_current_user_id(),
					'thumbnail_id' => $thumb,
					'prev_post_id' => $prev_post ? (int) $prev_post->ID : 0,
					'term_id'      => EAWI_GROUP_TERM_ID,
				);
				if ( ! post_type_supports( EAWI_POST_TYPE, 'revisions' ) ) {
					$r['warnings'][] = 'この投稿タイプではリビジョンが残らない設定です。月号は作れますが、次の週からの取り込みは止まります（取り込み前の内容に戻せなくなるため）';
				} elseif ( $prev_post ) {
					$prev_keep = wp_revisions_enabled( $prev_post ) ? (int) wp_revisions_to_keep( $prev_post ) : 0;
					if ( 0 <= $prev_keep && $prev_keep < 2 ) {
						$r['warnings'][] = sprintf( 'リビジョンの保存数の上限（前月号で確認: %d件）が小さいため、月号は作れますが、次の週からの取り込みは止まる恐れがあります', $prev_keep );
					}
				}
				if ( ! $prev_post ) {
					$r['warnings'][] = sprintf( '前月号（slug %s）が見つからないため、見出し画像は設定せず、作成者は現在のユーザーにします', $prev_slug );
				} elseif ( ! $thumb ) {
					$r['warnings'][] = sprintf( '前月号（ID %d）に見出し画像が無いため、見出し画像は設定しません', (int) $prev_post->ID );
				}
			}
		}
		$r['month_slug'] = $month_slug;

		if ( $target ) {
			$rev_info = self::revision_info( $target );
			$tpl      = self::template_problem( $target );
			if ( null !== $tpl ) {
				$blocking[] = $tpl;
			}
			$sep  = EAWI_Month::find_separator( $month_slug, $target );
			$plan = EAWI_Splicer::plan( $target->post_content, $src['block'], $ymd, $sep['separator'] );
			if ( ! $rev_info['supported'] && ! ( $plan['ok'] && 'noop' === $plan['action'] ) ) {
				// 変更しない（noop）ときは保存しないので、リビジョンの設定は関係ない
				$blocking[] = $rev_info['problem'];
			}
			if ( ! $plan['ok'] ) {
				$blocking[] = $plan['error'];
			} else {
				$r['plan'] = array(
					'action'           => $plan['action'],
					'position'         => $plan['position'],
					'weeks_before'     => self::ids( $plan['blocks_before'] ),
					'weeks_after'      => isset( $plan['blocks_after'] ) ? self::ids( $plan['blocks_after'] ) : self::ids( $plan['blocks_before'] ),
					'separator'        => $plan['separator'] ?? null,
					'separator_source' => $sep['source_post_id'],
					'new_sha256'       => hash( 'sha256', $plan['new_content'] ),
				);
			}
			$r['target'] = array(
				'post_id'     => (int) $target->ID,
				'title'       => $target->post_title,
				'slug'        => $target->post_name,
				'status'      => $target->post_status,
				'content_md5' => md5( $target->post_content ),
				'revisions'   => $rev_info,
			);
		} elseif ( $create ) {
			$r['create'] = $create;
			$r['plan']   = array(
				'action'      => 'create',
				'weeks_after' => array( 'ea-weekly-' . $ymd ),
			);
		}

		$r['cache_plugin'] = function_exists( 'wpfc_clear_post_cache_by_id' ) ? 'WP Fastest Cache（wpfc_clear_post_cache_by_id）' : null;
		if ( ! $r['cache_plugin'] ) {
			$r['warnings'][] = 'WP Fastest Cache の関数 wpfc_clear_post_cache_by_id が見つからないため、取り込み後のキャッシュ削除は行いません';
		}
		$r['blocking']   = $blocking;
		$r['importable'] = empty( $blocking ) && isset( $r['plan'] );
		return $r;
	}

	/**
	 * 取り込みの実行。prepare() の結果（確認画面で見せた内容）を受け取り、その時点から記事が
	 * 変わっていないことを確かめてから保存する。
	 *
	 * @param array  $prepared prepare() の戻り値。
	 * @param string $status   新しく作る月号の状態（draft|publish）。試験用の作成は常に private。
	 * @param string $by       誰の操作か（manual: 管理画面の「取り込む」、auto: 自動取り込み）。取り込みの記録に残す。
	 * @return array ok/error と結果。
	 */
	public static function execute( array $prepared, $status = 'draft', $by = 'manual' ) {
		if ( empty( $prepared['importable'] ) ) {
			return array( 'ok' => false, 'error' => '取り込める状態ではありません' );
		}
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'unfiltered_html' ) ) {
			return array( 'ok' => false, 'error' => '権限がありません' );
		}
		$block = $prepared['block'];
		if ( hash( 'sha256', $block ) !== $prepared['html_sha256'] ) {
			return array( 'ok' => false, 'error' => '確認した内容と取り込む内容が一致しません' );
		}

		if ( 'create' === $prepared['plan']['action'] ) {
			$res = self::execute_create( $prepared, $status, $by );
			if ( $res['ok'] ) {
				self::remember( $prepared, (int) $res['post_id'], $by );
			}
			return $res;
		}

		$post_id = (int) $prepared['target']['post_id'];
		clean_post_cache( $post_id );
		$post = get_post( $post_id );
		if ( ! $post || md5( $post->post_content ) !== $prepared['target']['content_md5'] ) {
			return array( 'ok' => false, 'error' => '確認画面を出した後に記事が更新されています。もう一度確認画面からやり直してください' );
		}
		if ( self::MODE_AUTO !== $prepared['mode'] && ( EAWI_POST_TYPE !== $post->post_type || ! in_array( $post->post_status, self::TEST_STATUSES, true ) ) ) {
			return array( 'ok' => false, 'error' => sprintf( '試験記事（ID %d）が「%s」になっています。試験では非公開・下書きの記事だけを使えます', $post_id, $post->post_status ) );
		}
		$ymd  = str_replace( '-', '', $prepared['week'] );
		$plan = EAWI_Splicer::plan( $post->post_content, $block, $ymd, $prepared['plan']['separator'] );
		if ( ! $plan['ok'] || $plan['action'] !== $prepared['plan']['action'] || hash( 'sha256', $plan['new_content'] ) !== $prepared['plan']['new_sha256'] ) {
			return array( 'ok' => false, 'error' => '確認した取り込み内容を再現できませんでした。もう一度確認画面からやり直してください' );
		}
		if ( 'noop' === $plan['action'] ) {
			self::remember( $prepared, $post_id, $by );
			return array( 'ok' => true, 'action' => 'noop', 'post_id' => $post_id, 'warnings' => array( '同じ内容の週がすでにあるため、記事は変更していません' ) );
		}

		$original = $post->post_content;
		$id       = 'ea-weekly-' . $ymd;
		$before   = self::revision_count( $post_id );

		// 取り込み前の内容を、リビジョンとして確実に残してから保存する
		$snap = self::snapshot_revision( $post );
		if ( ! $snap['ok'] ) {
			return array( 'ok' => false, 'error' => $snap['error'], 'post_id' => $post_id );
		}

		$warnings = array();
		$saved    = wp_update_post( wp_slash( array( 'ID' => $post_id, 'post_content' => $plan['new_content'] ) ), true );
		if ( is_wp_error( $saved ) ) {
			clean_post_cache( $post_id );
			$now = get_post( $post_id );
			if ( ! $now || $now->post_content === $original ) {
				return array( 'ok' => false, 'error' => '保存に失敗しました（記事は変わっていません）: ' . $saved->get_error_message(), 'post_id' => $post_id );
			}
			// WordPress は本文を書き込んだ後にエラーを返すことがある（テンプレートの確認など）。本文の確認へ進む
			$warnings[] = 'WordPress が保存の途中でエラーを返しました（' . $saved->get_error_message() . '）。本文は書き込まれていますが、この保存のリビジョンは作られていない可能性があります';
		}

		$check = self::verify_saved( $post_id, $original, $plan, $id );
		if ( ! $check['ok'] ) {
			$back_res = wp_update_post( wp_slash( array( 'ID' => $post_id, 'post_content' => $original ) ), true );
			clean_post_cache( $post_id );
			$back     = get_post( $post_id );
			$restored = ( $back && $back->post_content === $original );
			$cache    = self::clear_cache( $post_id );
			$snap_ok  = self::revision_holds( $snap['revision_id'], $post_id, $original );
			if ( $restored ) {
				$msg = $check['error'] . '。記事は取り込み前の内容に戻しました';
			} elseif ( $snap_ok ) {
				$msg = sprintf( '%s。【要確認】取り込み前の内容に戻せませんでした%s。リビジョン（ID %d）から戻してください', $check['error'], is_wp_error( $back_res ) ? '（' . $back_res->get_error_message() . '）' : '', $snap['revision_id'] );
			} else {
				$msg = sprintf( '%s。【要確認】取り込み前の内容に戻せませんでした%s。取り込み前の内容のリビジョン（ID %d）も見つかりません。編集画面の「リビジョン」で、残っている版を確かめてください', $check['error'], is_wp_error( $back_res ) ? '（' . $back_res->get_error_message() . '）' : '', $snap['revision_id'] );
			}
			// written: 記事に一度書き込んだ（自動取り込みは、この週の自動の書き込みを止めて知らせる）
			return array( 'ok' => false, 'error' => $msg, 'post_id' => $post_id, 'cache' => $cache, 'written' => true, 'restored' => $restored );
		}

		self::remember( $prepared, $post_id, $by );

		// 取り込み前の内容のリビジョンが、保存の後も残っていること（リビジョン数の上限で消されていないか）
		$kept = self::revision_holds( $snap['revision_id'], $post_id, $original );
		if ( ! $kept ) {
			$warnings[] = sprintf( '【要確認】取り込み前の内容のリビジョン（ID %d）が、保存の後に見つかりません（リビジョン数の上限で削除された可能性）。取り込み前の内容はリビジョンから戻せません', $snap['revision_id'] );
		}
		return array(
			'ok'        => true,
			'action'    => $plan['action'],
			'post_id'   => $post_id,
			'revisions' => array( 'before' => $before, 'after' => self::revision_count( $post_id ), 'pre_import_id' => $kept ? $snap['revision_id'] : 0 ),
			'warnings'  => array_merge( $warnings, $check['warnings'] ),
			'cache'     => self::clear_cache( $post_id ),
		);
	}

	/**
	 * 月号（本番の取り込み先）への取り込みを記録する（自動取り込みが、手で直された週を上書きしないための判断に使う）。
	 * 試験の取り込み先は記録しない。
	 */
	private static function remember( array $prepared, $post_id, $by ) {
		if ( self::MODE_AUTO === $prepared['mode'] && class_exists( 'EAWI_Auto' ) ) {
			EAWI_Auto::remember_import( $prepared['week'], (int) $post_id, (string) $prepared['html_sha256'], (string) $by, isset( $prepared['ledger'] ) ? $prepared['ledger'] : null );
		}
	}

	private static function execute_create( array $prepared, $status, $by = 'manual' ) {
		$c    = $prepared['create'];
		$test = ( self::MODE_TEST_CREATE === $prepared['mode'] );
		if ( ! $test && ! in_array( $status, array( 'draft', 'publish' ), true ) ) {
			return array( 'ok' => false, 'error' => '作成後の状態の指定が正しくありません' );
		}
		$final_status = $test ? 'private' : $status;

		$exists = EAWI_Month::find_by_slug( $c['slug'] );
		if ( ! $exists['ok'] || $exists['post'] ) {
			return array( 'ok' => false, 'error' => '確認画面を出した後に同じ slug の記事が作られています。もう一度確認画面からやり直してください' );
		}
		$term = EAWI_Month::group_term();
		if ( ! $term['ok'] ) {
			return array( 'ok' => false, 'error' => $term['error'] );
		}

		// まず下書きで作り、ターム・見出し画像を付けてから、選んだ状態にする（公開した瞬間に画像やタームが欠けないように）
		$post_id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => EAWI_POST_TYPE,
					'post_title'   => $c['title'],
					'post_name'    => $c['slug'],
					'post_status'  => 'draft',
					'post_author'  => (int) $c['author'],
					'post_content' => $prepared['block'],
				)
			),
			true
		);
		if ( is_wp_error( $post_id ) ) {
			return array( 'ok' => false, 'error' => '記事を作成できませんでした: ' . $post_id->get_error_message() );
		}
		$warnings = array();
		$dup      = EAWI_Month::find_by_slug( $c['slug'] );
		if ( ! $dup['ok'] ) {
			$warnings[] = sprintf( 'slug「%s」の記事が2件になりました（同時に取り込みが行われた可能性）。どちらかをゴミ箱へ入れてください', $c['slug'] );
		}
		$set      = wp_set_object_terms( $post_id, array( (int) $c['term_id'] ), EAWI_TAXONOMY, false );
		if ( is_wp_error( $set ) ) {
			$warnings[] = 'タームを設定できませんでした: ' . $set->get_error_message();
		}
		if ( $c['thumbnail_id'] && ! set_post_thumbnail( $post_id, (int) $c['thumbnail_id'] ) ) {
			$warnings[] = '見出し画像を設定できませんでした';
		}
		if ( 'draft' !== $final_status && 'auto' === $by ) {
			// 自動取り込みでは、保存された本文が週報と1バイトでも違えば公開しない（下書きのまま知らせる）
			clean_post_cache( $post_id );
			$draft = get_post( $post_id );
			if ( ! $draft || $draft->post_content !== $prepared['block'] ) {
				$final_status = 'draft';
				$warnings[]   = '保存された本文が取り込んだHTMLと完全には一致しないため、公開せずに下書きのままにしました。内容を確かめてから公開してください';
			}
		}
		if ( 'draft' !== $final_status ) {
			$st = wp_update_post( array( 'ID' => $post_id, 'post_status' => $final_status ), true );
			if ( is_wp_error( $st ) ) {
				$warnings[] = '状態を変更できませんでした（下書きのままです）: ' . $st->get_error_message();
			}
		}
		clean_post_cache( $post_id );
		$p = get_post( $post_id );
		if ( $p->post_name !== $c['slug'] ) {
			$warnings[] = sprintf( 'slug が「%s」になりました（想定は「%s」）', $p->post_name, $c['slug'] );
		}
		if ( $p->post_content !== $prepared['block'] ) {
			$warnings[] = '保存された本文が取り込んだHTMLと完全には一致しません（WordPressの保存時の処理によるもの）';
		}
		return array(
			'ok'       => true,
			'action'   => 'create',
			'post_id'  => $post_id,
			'status'   => $p->post_status,
			'warnings' => $warnings,
			'cache'    => self::clear_cache( $post_id ),
		);
	}

	/**
	 * 保存後の本文を読み直して確かめる。計画どおりなら OK。違う場合は、取り込んだ週以外
	 * （ほかの週・週と週の間・先頭・末尾）が1バイトでも変わっていれば失敗とする
	 * （EAWI_Splicer::check_structure の戻し確認）。取り込んだ週の中身だけが保存時の処理で
	 * 変わった場合は、警告として知らせる。
	 */
	private static function verify_saved( $post_id, $original, array $plan, $id ) {
		clean_post_cache( $post_id );
		$saved = get_post( $post_id );
		if ( ! $saved ) {
			return array( 'ok' => false, 'error' => '保存後の記事を読み直せませんでした' );
		}
		if ( $saved->post_content === $plan['new_content'] ) {
			return array( 'ok' => true, 'warnings' => array() );
		}
		$chk = EAWI_Splicer::check_structure( $original, $saved->post_content, $plan['blocks_before'], $plan['action'], $plan['position'], $id, $plan['separator'] );
		if ( ! $chk['ok'] ) {
			return array( 'ok' => false, 'error' => '保存後に、取り込んだ週以外の部分が変わっていました（' . $chk['error'] . '）' );
		}
		return array( 'ok' => true, 'warnings' => array( '取り込んだ週の中身が、保存時のWordPressの処理で一部変わりました（ほかの週・週と週の間・先頭・末尾は変わっていません）' ) );
	}

	/**
	 * 取り込み前の内容をリビジョンとして残す。最新のリビジョンが今の本文と同じならそれを使い、
	 * 違う（または無い）ときだけ新しく作る。残せなければ失敗（取り込まない）。
	 *
	 * @return array{ok:bool, revision_id?:int, error?:string}
	 */
	private static function snapshot_revision( WP_Post $post ) {
		$info = self::revision_info( $post );
		if ( ! $info['supported'] ) {
			return array( 'ok' => false, 'error' => $info['problem'] . '（記事は変えていません）' );
		}
		$latest = self::latest_revision( $post->ID );
		if ( ! $latest || $latest->post_content !== $post->post_content ) {
			// WordPress は空白の違いだけのときは新しいリビジョンを作らないため、ここでは必ず作らせる
			$force = static function () {
				return true;
			};
			add_filter( 'wp_save_post_revision_post_has_changed', $force, PHP_INT_MAX );
			wp_save_post_revision( $post->ID );
			remove_filter( 'wp_save_post_revision_post_has_changed', $force, PHP_INT_MAX );
			$latest = self::latest_revision( $post->ID );
		}
		if ( ! $latest || $latest->post_content !== $post->post_content ) {
			return array( 'ok' => false, 'error' => '取り込み前の内容をリビジョンに残せなかったため、取り込みを止めました（記事は変えていません）' );
		}
		return array( 'ok' => true, 'revision_id' => (int) $latest->ID );
	}

	/** リビジョン $rev_id が記事 $post_id のもので、本文が $content のまま残っているか */
	private static function revision_holds( $rev_id, $post_id, $content ) {
		$rev = get_post( (int) $rev_id );
		return ( $rev && 'revision' === $rev->post_type && (int) $rev->post_parent === (int) $post_id && $rev->post_content === $content );
	}

	/** 最新のリビジョン（自動保存は除く） */
	private static function latest_revision( $post_id ) {
		$revs = wp_get_post_revisions( $post_id, array( 'posts_per_page' => 10 ) );
		foreach ( $revs as $rev ) {
			if ( ! wp_is_post_autosave( $rev ) ) {
				return $rev;
			}
		}
		return null;
	}

	/**
	 * 記事に設定されたテンプレートがテーマに無いと、WordPress は本文を書き込んだ後にエラーを返す。
	 * その状態を事前に見つける。
	 *
	 * @return string|null 問題があれば説明。
	 */
	private static function template_problem( WP_Post $post ) {
		$tpl = get_post_meta( $post->ID, '_wp_page_template', true );
		if ( '' === $tpl || 'default' === $tpl ) {
			return null;
		}
		$templates = wp_get_theme()->get_page_templates( $post );
		if ( isset( $templates[ $tpl ] ) ) {
			return null;
		}
		return sprintf( 'この記事に設定されているテンプレート（%s）が今のテーマに見つかりません。保存時にエラーになるため取り込みません（編集画面でテンプレートを確認してください）', $tpl );
	}

	private static function clear_cache( $post_id ) {
		if ( function_exists( 'wpfc_clear_post_cache_by_id' ) ) {
			wpfc_clear_post_cache_by_id( $post_id );
			return array( 'cleared' => true, 'by' => 'wpfc_clear_post_cache_by_id' );
		}
		return array( 'cleared' => false, 'by' => null );
	}

	private static function ids( array $blocks ) {
		$out = array();
		foreach ( $blocks as $b ) {
			$out[] = $b['id'];
		}
		return $out;
	}

	private static function revision_count( $post_id ) {
		return count( wp_get_post_revisions( $post_id, array( 'fields' => 'ids' ) ) );
	}

	/**
	 * リビジョンが取り込み前の内容を残せる設定かを調べる。
	 * WordPress は保存のたびに新しいリビジョンを作り、保存数の上限（wp_revisions_to_keep）を超えた分を、
	 * 古い順（post_date・ID の順）に消す。自動保存も数に入るが、自動保存は消されない。
	 * 取り込み前のリビジョン P（今の本文と同じ最新のリビジョン、または取り込みの直前に作るもの）が
	 * 取り込みの保存の後も残るには、上限が「2＋P より後に並ぶ自動保存の数」以上（または無制限）であればよい。
	 * P の日付は、使い回すならそのリビジョンの post_date、新しく作るなら記事の post_modified になる。
	 *
	 * @return array{supported:bool, count:int, keep:int, problem?:string}
	 */
	private static function revision_info( WP_Post $post ) {
		$count = self::revision_count( $post->ID );
		if ( ! post_type_supports( $post->post_type, 'revisions' ) || ! wp_revisions_enabled( $post ) ) {
			return array( 'supported' => false, 'count' => $count, 'keep' => 0, 'problem' => 'この記事ではリビジョンが残らない設定のため、取り込みません（取り込み前の内容に戻せなくなるため）' );
		}
		$keep = (int) wp_revisions_to_keep( $post );
		if ( $keep >= 0 ) {
			$revs   = wp_get_post_revisions( $post->ID );
			$latest = null;
			foreach ( $revs as $rev ) {
				if ( ! wp_is_post_autosave( $rev ) ) {
					$latest = $rev;
					break;
				}
			}
			$reuse    = ( $latest && $latest->post_content === $post->post_content );
			$ref_date = $reuse ? $latest->post_date : $post->post_modified;
			$ref_id   = $reuse ? (int) $latest->ID : PHP_INT_MAX;
			$after    = 0;
			foreach ( $revs as $rev ) {
				if ( wp_is_post_autosave( $rev ) && ( $rev->post_date > $ref_date || ( $rev->post_date === $ref_date && (int) $rev->ID > $ref_id ) ) ) {
					$after++;
				}
			}
			if ( $keep < 2 + $after ) {
				return array( 'supported' => false, 'count' => $count, 'keep' => $keep, 'problem' => sprintf( 'リビジョンの保存数の上限（%d件）が小さいため、取り込み前の内容のリビジョンが、取り込みの保存の時に消えてしまいます（%d件以上が必要）。取り込みません', $keep, 2 + $after ) );
			}
		}
		return array( 'supported' => true, 'count' => $count, 'keep' => $keep );
	}
}
