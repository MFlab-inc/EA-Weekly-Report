<?php
/**
 * 管理画面「ツール ＞ EA週報を取り込む」（管理者のみ）。
 * 手順: ①週と取り込み先を選ぶ → ②確認画面（判定・生成日時・★★★・発表枠・処理内容）→ ③取り込む
 *
 * @package EA_Weekly_Importer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EAWI_Admin {

	const SLUG        = 'ea-weekly-importer';
	const CAPABILITY  = 'manage_options';
	const TOKEN_TTL   = 900; // 確認画面の有効時間（秒）
	const TOKEN_PREFIX = 'eawi_prep_';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
	}

	public static function menu() {
		add_management_page( 'EA週報を取り込む', 'EA週報を取り込む', self::CAPABILITY, self::SLUG, array( __CLASS__, 'render' ) );
	}

	private static function page_url() {
		return admin_url( 'tools.php?page=' . self::SLUG );
	}

	public static function render() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'この画面を使う権限がありません。', 'ea-weekly-importer' ), 403 );
		}
		$step = isset( $_POST['eawi_step'] ) ? sanitize_key( wp_unslash( $_POST['eawi_step'] ) ) : '';

		echo '<div class="wrap"><h1>EA週報を取り込む</h1>';
		if ( 'prepare' === $step ) {
			check_admin_referer( 'eawi_prepare' );
			self::handle_prepare();
		} elseif ( 'execute' === $step ) {
			check_admin_referer( 'eawi_execute' );
			self::handle_execute();
		} else {
			$refresh = false;
			if ( 'refresh' === $step ) {
				check_admin_referer( 'eawi_refresh' );
				$refresh = true;
			}
			self::render_form( $refresh );
		}
		echo '</div>';
	}

	/* ① 週と取り込み先を選ぶ */
	private static function render_form( $refresh ) {
		$weeks = EAWI_Source::available_weeks( $refresh );
		echo '<p>GitHub（MFlab-inc/EA-Weekly-Report の main）で公開している週報を、月ごとの記事へ取り込みます。取得先は <code>' . esc_html( EAWI_RAW_BASE ) . '</code> の固定のファイルだけです。</p>';
		echo '<form method="post" action="' . esc_url( self::page_url() ) . '">';
		wp_nonce_field( 'eawi_prepare' );
		echo '<input type="hidden" name="eawi_step" value="prepare">';
		echo '<table class="form-table" role="presentation"><tbody>';

		echo '<tr><th scope="row"><label for="eawi_week">取り込む週</label></th><td>';
		if ( $weeks ) {
			echo '<select id="eawi_week" name="eawi_week">';
			foreach ( $weeks as $i => $w ) {
				echo '<option value="' . esc_attr( $w ) . '"' . selected( 0, $i, false ) . '>' . esc_html( self::week_label( $w ) ) . ( 0 === $i ? '（最新）' : '' ) . '</option>';
			}
			echo '</select>';
		} else {
			echo '<p>直近8週の週報がGitHubで見つかりませんでした（GitHubへ接続できない可能性があります）。下の欄に週を入力してください。</p>';
		}
		echo '<p><label>一覧に無い週を指定: <input type="text" name="eawi_week_manual" placeholder="YYYY-MM-DD（月曜日）" pattern="\d{4}-\d{2}-\d{2}" class="regular-text"></label></p>';
		echo '</td></tr>';

		echo '<tr><th scope="row">取り込み先</th><td><fieldset>';
		echo '<p><label><input type="radio" name="eawi_mode" value="' . esc_attr( EAWI_Importer::MODE_AUTO ) . '" checked> 月号（週の月曜日の月。例: 11/30週は11月号）</label></p>';
		echo '<p><label><input type="radio" name="eawi_mode" value="' . esc_attr( EAWI_Importer::MODE_TEST_EXISTING ) . '"> 試験: 非公開・下書きの記事へ取り込む（記事ID: <input type="number" name="eawi_test_post_id" min="1" class="small-text">）</label></p>';
		echo '<p><label><input type="radio" name="eawi_mode" value="' . esc_attr( EAWI_Importer::MODE_TEST_CREATE ) . '"> 試験: 試験用の月号（非公開、slug は「YYYYMM-eawi-test」）を作る・使う</label></p>';
		echo '</fieldset></td></tr>';
		echo '</tbody></table>';
		submit_button( '確認画面へ', 'primary', 'submit', false );
		echo '</form>';

		echo '<form method="post" action="' . esc_url( self::page_url() ) . '" style="margin-top:1em">';
		wp_nonce_field( 'eawi_refresh' );
		echo '<input type="hidden" name="eawi_step" value="refresh">';
		submit_button( '週の一覧をGitHubから読み直す', 'secondary', 'submit', false );
		echo '</form>';
	}

	/* ② 確認画面 */
	private static function handle_prepare() {
		$manual = isset( $_POST['eawi_week_manual'] ) ? sanitize_text_field( wp_unslash( $_POST['eawi_week_manual'] ) ) : '';
		$week   = '' !== $manual ? $manual : ( isset( $_POST['eawi_week'] ) ? sanitize_text_field( wp_unslash( $_POST['eawi_week'] ) ) : '' );
		$mode   = isset( $_POST['eawi_mode'] ) ? sanitize_key( wp_unslash( $_POST['eawi_mode'] ) ) : '';
		$test   = isset( $_POST['eawi_test_post_id'] ) ? absint( $_POST['eawi_test_post_id'] ) : 0;

		$prep = EAWI_Importer::prepare( $week, $mode, $test );
		self::render_summary( $prep );

		if ( ! $prep['importable'] ) {
			echo '<p><strong>取り込めません。</strong>上の理由を確認してください。</p>';
			echo '<p><a class="button" href="' . esc_url( self::page_url() ) . '">最初に戻る</a></p>';
			return;
		}

		$token = wp_generate_password( 24, false );
		if ( ! set_transient( self::TOKEN_PREFIX . $token, array( 'user' => get_current_user_id(), 'prep' => $prep ), self::TOKEN_TTL ) ) {
			echo '<div class="notice notice-error inline"><p>確認画面の内容を一時保存できませんでした。もう一度やり直してください。</p></div>';
			echo '<p><a class="button" href="' . esc_url( self::page_url() ) . '">最初に戻る</a></p>';
			return;
		}

		// 二度押しで同じ取り込みが2回送られないよう、押したらボタンを無効にする
		echo '<form method="post" action="' . esc_url( self::page_url() ) . '" onsubmit="var b=this.querySelector(\'[type=submit]\');if(b){b.disabled=true;}">';
		wp_nonce_field( 'eawi_execute' );
		echo '<input type="hidden" name="eawi_step" value="execute">';
		echo '<input type="hidden" name="eawi_token" value="' . esc_attr( $token ) . '">';
		if ( 'create' === $prep['plan']['action'] && EAWI_Importer::MODE_AUTO === $prep['mode'] ) {
			echo '<p><strong>新しく作る月号の状態:</strong> ';
			echo '<label><input type="radio" name="eawi_status" value="draft" checked> 下書き</label>　';
			echo '<label><input type="radio" name="eawi_status" value="publish"> 公開</label></p>';
		}
		submit_button( '取り込む', 'primary', 'submit', false );
		echo ' <a class="button" href="' . esc_url( self::page_url() ) . '">やめる</a>';
		echo '<p class="description">この確認画面の有効時間は15分です。</p>';
		echo '</form>';
	}

	/* ③ 取り込む */
	private static function handle_execute() {
		$raw    = ( isset( $_POST['eawi_token'] ) && is_string( $_POST['eawi_token'] ) ) ? wp_unslash( $_POST['eawi_token'] ) : '';
		$token  = (string) preg_replace( '/[^A-Za-z0-9]/', '', $raw );
		$stored = '' !== $token ? get_transient( self::TOKEN_PREFIX . $token ) : false;
		// 1回限り: 削除できた（＝まだ使われていなかった）リクエストだけが先へ進む。同時に2回送られても、削除できるのは1回だけ
		$claimed = ( '' !== $token && false !== $stored ) ? delete_transient( self::TOKEN_PREFIX . $token ) : false;
		if ( ! $claimed || ! is_array( $stored ) || ! isset( $stored['user'], $stored['prep'] ) || (int) $stored['user'] !== get_current_user_id() ) {
			echo '<div class="notice notice-error"><p>確認画面の有効時間が切れたか、すでに実行済みです。最初からやり直してください。</p></div>';
			echo '<p><a class="button" href="' . esc_url( self::page_url() ) . '">最初に戻る</a></p>';
			return;
		}
		$status = isset( $_POST['eawi_status'] ) ? sanitize_key( wp_unslash( $_POST['eawi_status'] ) ) : 'draft';
		$res    = EAWI_Importer::execute( $stored['prep'], $status );

		if ( ! $res['ok'] ) {
			echo '<div class="notice notice-error"><p><strong>取り込みを止めました:</strong> ' . esc_html( $res['error'] ) . '</p></div>';
			if ( ! empty( $res['cache']['cleared'] ) ) {
				echo '<p>WP Fastest Cache で、この記事のキャッシュを削除しました。</p>';
			}
		} else {
			$labels = array( 'replace' => '同じ週を差し替えました', 'insert' => '週を追加しました', 'init' => '週を追加しました', 'noop' => '同じ内容のため変更しませんでした', 'create' => '月号を作成して週を追加しました' );
			echo '<div class="notice notice-success"><p><strong>' . esc_html( $labels[ $res['action'] ] ?? $res['action'] ) . '</strong></p></div>';
			$post = get_post( $res['post_id'] );
			echo '<ul>';
			echo '<li>記事: ' . esc_html( $post ? $post->post_title : '' ) . '（ID ' . (int) $res['post_id'] . '、状態 ' . esc_html( $post ? $post->post_status : '' ) . '）';
			echo ' <a href="' . esc_url( get_edit_post_link( $res['post_id'], 'raw' ) ) . '">編集画面</a>';
			if ( $post ) {
				echo ' ／ <a href="' . esc_url( get_permalink( $post ) ) . '" target="_blank" rel="noopener">表示</a>';
			}
			echo '</li>';
			if ( isset( $res['revisions'] ) ) {
				$rid = (int) $res['revisions']['pre_import_id'];
				echo '<li>リビジョン: ' . (int) $res['revisions']['before'] . ' 件 → ' . (int) $res['revisions']['after'] . ' 件。';
				if ( $rid ) {
					echo '取り込み前の内容はリビジョン（ID ' . $rid . '）に残っています <a href="' . esc_url( admin_url( 'revision.php?revision=' . $rid ) ) . '">リビジョンを見る</a>';
				} else {
					echo '【要確認】取り込み前の内容のリビジョンが見つかりません（下の警告を確認してください）';
				}
				echo '</li>';
			}
			if ( isset( $res['cache'] ) ) {
				echo '<li>キャッシュ: ' . ( $res['cache']['cleared'] ? 'WP Fastest Cache でこの記事のキャッシュを削除しました' : 'WP Fastest Cache が見つからないため削除していません' ) . '</li>';
			}
			echo '</ul>';
		}
		if ( ! empty( $res['warnings'] ) ) {
			echo '<div class="notice notice-warning"><ul>';
			foreach ( $res['warnings'] as $w ) {
				echo '<li>' . esc_html( $w ) . '</li>';
			}
			echo '</ul></div>';
		}
		echo '<p><a class="button" href="' . esc_url( self::page_url() ) . '">最初に戻る</a></p>';
	}

	private static function render_summary( array $p ) {
		$led = isset( $p['ledger'] ) ? $p['ledger'] : null;
		echo '<h2>確認</h2><table class="widefat striped" style="max-width:900px"><tbody>';
		self::row( '対象週', self::week_label( $p['week'] ) );
		if ( $led ) {
			self::row( '台帳の判定', $led['importable'] ? 'PUBLISH_READY（取り込めます）' : ( '' === $led['outcome'] ? '不明' : $led['outcome'] ) . '（取り込みません）' );
			self::row( '生成日時', $led['generated_at'] );
			$printed = isset( $led['html_star3'] );
			$note    = $printed ? '（週報HTMLに印字された値と一致）' : ( array_key_exists( 'html_star3', $led ) ? '（週報HTMLに印字が見つからないため、照合していません）' : '' );
			self::row( '★★★の件数', $led['star3'] . $note );
			self::row( '発表枠', $led['windows'] . $note );
			self::row( '掲載イベント数', (string) $led['events'] );
		}
		if ( ! empty( $p['html_sha256'] ) ) {
			self::row( '週報HTML', number_format( (int) $p['html_bytes'] ) . ' バイト（SHA-256 ' . substr( $p['html_sha256'], 0, 12 ) . '…）' );
		}
		if ( isset( $p['target'] ) ) {
			$t = $p['target'];
			self::row( '取り込み先', sprintf( '%s（ID %d、slug %s、状態 %s）', $t['title'], $t['post_id'], $t['slug'], $t['status'] ) );
			self::row( 'リビジョン', $t['revisions']['supported'] ? sprintf( '残ります（現在 %d 件%s）。更新の直前に、取り込み前の内容をリビジョンとして保存します', $t['revisions']['count'], $t['revisions']['keep'] >= 0 ? sprintf( '、保存数の上限 %d 件', $t['revisions']['keep'] ) : '' ) : '取り込み前の内容を残せない設定です（記事を変える取り込みは行いません）' );
		}
		if ( isset( $p['create'] ) ) {
			$c     = $p['create'];
			$thumb = $c['thumbnail_id'] ? sprintf( '前月号（ID %d）と同じ画像（ID %d）', $c['prev_post_id'], $c['thumbnail_id'] ) : 'なし';
			$user  = get_userdata( $c['author'] );
			self::row( '取り込み先', '新しく作成します' . ( EAWI_Importer::MODE_TEST_CREATE === $p['mode'] ? '（試験用・非公開）' : '' ) );
			self::row( 'タイトル', $c['title'] );
			self::row( 'slug', $c['slug'] );
			self::row( 'グループ', sprintf( '%s（ターム ID %d）', EAWI_GROUP_TERM_SLUG, $c['term_id'] ) );
			self::row( '見出し画像', $thumb );
			self::row( '作成者', ( $user ? $user->display_name : '' ) . ( $c['prev_post_id'] ? sprintf( '（ユーザー ID %d、前月号と同じ）', $c['author'] ) : sprintf( '（ユーザー ID %d、前月号が見つからないため現在のユーザー）', $c['author'] ) ) );
		}
		if ( isset( $p['plan'] ) ) {
			$pl      = $p['plan'];
			$pos     = isset( $pl['position'] ) ? (int) $pl['position'] : 0; // 月号を作る計画（create）には位置が無い
			$actions = array(
				'replace' => sprintf( '同じ週（%d 番目）だけを差し替えます。ほかの週には触れません', $pos + 1 ),
				'insert'  => 0 === $pos ? '先頭に追加します（区切りを含む）' : sprintf( '%d 番目に追加します（新しい週が上の並びを保つ位置）', $pos + 1 ),
				'noop'    => '同じ内容の週がすでにあるため、変更しません',
				'init'    => '本文が空のため、この週だけにします',
				'create'  => '新しい月号の本文をこの週にします',
			);
			self::row( '処理', isset( $actions[ $pl['action'] ] ) ? $actions[ $pl['action'] ] : (string) $pl['action'] );
			if ( isset( $pl['weeks_before'] ) ) {
				self::row( '週の並び（前）', implode( ' / ', array_map( array( __CLASS__, 'short' ), $pl['weeks_before'] ) ) );
			}
			self::row( '週の並び（後）', implode( ' / ', array_map( array( __CLASS__, 'short' ), $pl['weeks_after'] ) ) );
			if ( 'insert' === $pl['action'] ) {
				self::row( '区切り', wp_json_encode( $pl['separator'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . sprintf( '（記事 ID %d の並びから読み取り）', $pl['separator_source'] ) );
			}
		}
		self::row( 'キャッシュ', ! empty( $p['cache_plugin'] ) ? '取り込み後に ' . $p['cache_plugin'] . ' で、この記事のキャッシュを削除します' : '削除しません' );
		echo '</tbody></table>';

		$errors = array();
		if ( ! empty( $p['error'] ) ) {
			$errors[] = $p['error'];
		}
		if ( ! empty( $p['blocking'] ) ) {
			$errors = array_merge( $errors, $p['blocking'] );
		}
		if ( $errors ) {
			echo '<div class="notice notice-error inline"><ul>';
			foreach ( $errors as $e ) {
				echo '<li>' . esc_html( $e ) . '</li>';
			}
			echo '</ul></div>';
		}
		if ( ! empty( $p['warnings'] ) ) {
			echo '<div class="notice notice-warning inline"><ul>';
			foreach ( $p['warnings'] as $w ) {
				echo '<li>' . esc_html( $w ) . '</li>';
			}
			echo '</ul></div>';
		}
	}

	private static function row( $label, $value ) {
		echo '<tr><th style="width:12em">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
	}

	private static function week_label( $week ) {
		if ( ! EAWI_Source::is_valid_week( $week ) ) {
			return (string) $week;
		}
		$d = DateTime::createFromFormat( '!Y-m-d', $week, new DateTimeZone( 'Asia/Tokyo' ) );
		$e = ( clone $d )->modify( '+4 day' );
		return sprintf( '%d/%d（月）〜%d/%d（金）', (int) $d->format( 'n' ), (int) $d->format( 'j' ), (int) $e->format( 'n' ), (int) $e->format( 'j' ) );
	}

	public static function short( $id ) {
		return preg_match( '/^ea-weekly-(\d{4})(\d{2})(\d{2})$/', $id, $m ) ? sprintf( '%d/%d週', (int) $m[2], (int) $m[3] ) : $id;
	}
}
