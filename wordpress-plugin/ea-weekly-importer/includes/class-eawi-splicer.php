<?php
/**
 * 週報ブロックの検出・差し替え・追加（WordPressに依存しない純粋なPHP）。
 *
 * 月号の本文（post_content）は、週ごとの <div data-ea-report-meta="ea-weekly-YYYYMMDD" ...>…</div>
 * が新しい週を上にして並び、週の間は区切り（例: &nbsp; の行）で区切られている。
 * このクラスは、その並びを壊さないように 1 週分だけを差し替える・追加するための処理と、
 * 処理後に「他の週には一切触れていない」ことの検証を担う。
 *
 * @package EA_Weekly_Importer
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'EAWI_STANDALONE' ) ) {
	exit;
}

class EAWI_Splicer {

	/** 週ブロックの開始タグ（属性の順番・引用符の違いに耐える。TinyMCEで整形された古い週にも対応） */
	const START_TAG_RE = '/<div\b[^>]*?\sdata-ea-report-meta\s*=\s*(["\'])(ea-weekly-(\d{8}))\1[^>]*>/i';

	/**
	 * 本文中の週ブロックを、本文に現れる順に返す。
	 *
	 * @param string $content 本文。
	 * @return array{ok:bool, blocks?:array, error?:string} blocks は [ ['id'=>'ea-weekly-YYYYMMDD','ymd'=>'YYYYMMDD','start'=>int,'end'=>int], ... ]
	 */
	public static function find_blocks( $content ) {
		$blocks = array();
		$offset = 0;
		$len    = strlen( $content );
		while ( $offset < $len ) {
			$r = preg_match( self::START_TAG_RE, $content, $m, PREG_OFFSET_CAPTURE, $offset );
			if ( false === $r ) {
				return array( 'ok' => false, 'error' => '本文を読み取れませんでした（正規表現の処理でエラー）' );
			}
			if ( 0 === $r ) {
				break;
			}
			$start = $m[0][1];
			// 週と週の間にあるコメント（<!-- … -->）の中は週として扱わない
			$c = strpos( $content, '<!--', $offset );
			if ( false !== $c && $c < $start ) {
				$close = strpos( $content, '-->', $c + 4 );
				if ( false === $close ) {
					return array( 'ok' => false, 'error' => '本文に閉じていないコメント（<!--）があります。本文の構造が想定と違います' );
				}
				$offset = $close + 3;
				continue;
			}
			$end = self::find_matching_div_end( $content, $start );
			if ( false === $end ) {
				return array( 'ok' => false, 'error' => sprintf( '週ブロック %s の終わり（対応する </div>）が見つかりません。本文の構造が想定と違います', $m[2][0] ) );
			}
			$blocks[] = array(
				'id'    => strtolower( $m[2][0] ),
				'ymd'   => $m[3][0],
				'start' => $start,
				'end'   => $end,
			);
			$offset = $end;
		}
		$seen = array();
		foreach ( $blocks as $b ) {
			if ( isset( $seen[ $b['id'] ] ) ) {
				return array( 'ok' => false, 'error' => sprintf( '同じ週（%s）のブロックが本文に2つあります。手で整理してから取り込んでください', $b['id'] ) );
			}
			$seen[ $b['id'] ] = true;
		}
		// 週の目印は、読み取れた週ブロックの数と同じだけ現れるはず（コメントの中・形の違うタグ・入れ子などを見逃さない）
		$marks = preg_match_all( '/data-ea-report-meta/i', $content );
		if ( false === $marks ) {
			return array( 'ok' => false, 'error' => '本文を読み取れませんでした（正規表現の処理でエラー）' );
		}
		if ( $marks !== count( $blocks ) ) {
			return array( 'ok' => false, 'error' => sprintf( '本文に週の目印（data-ea-report-meta）が %d 個ありますが、週ブロックとして読み取れたのは %d 個です（コメントの中・形の違うタグ・入れ子など）。本文の構造が想定と違うため止めました', $marks, count( $blocks ) ) );
		}
		return array( 'ok' => true, 'blocks' => $blocks );
	}

	/**
	 * $start にある <div ...> に対応する </div> の直後の位置を返す（入れ子の div を数える。コメントは読み飛ばす）。
	 * ブラウザと同じく、<div ... /> も開きタグとして数える（div は / で閉じられない）。
	 *
	 * @return int|false
	 */
	public static function find_matching_div_end( $content, $start ) {
		$depth = 0;
		$pos   = $start;
		$len   = strlen( $content );
		while ( $pos < $len ) {
			if ( ! preg_match( '/<!--|<div\b[^>]*>|<\/div\s*>/i', $content, $m, PREG_OFFSET_CAPTURE, $pos ) ) {
				return false;
			}
			$tag = $m[0][0];
			$at  = $m[0][1];
			if ( '<!--' === $tag ) {
				$close = strpos( $content, '-->', $at + 4 );
				if ( false === $close ) {
					return false;
				}
				$pos = $close + 3;
				continue;
			}
			if ( '/' === $tag[1] ) {
				$depth--;
				$pos = $at + strlen( $tag );
				if ( 0 === $depth ) {
					return $pos;
				}
				if ( $depth < 0 ) {
					return false;
				}
			} else {
				$depth++;
				$pos = $at + strlen( $tag );
			}
		}
		return false;
	}

	/**
	 * 取り込むHTMLが「週ブロック1つだけ」であることを確かめ、前後の空白を除いたブロックを返す。
	 *
	 * @return array{ok:bool, block?:string, id?:string, ymd?:string, error?:string}
	 */
	public static function normalize_incoming( $html, $expected_ymd ) {
		$html  = trim( $html );
		$found = self::find_blocks( $html );
		if ( ! $found['ok'] ) {
			return $found;
		}
		if ( 1 !== count( $found['blocks'] ) ) {
			return array( 'ok' => false, 'error' => sprintf( '取り込むHTMLに週ブロックが %d 個あります（1個のはず）', count( $found['blocks'] ) ) );
		}
		$b = $found['blocks'][0];
		if ( 0 !== $b['start'] || strlen( $html ) !== $b['end'] ) {
			return array( 'ok' => false, 'error' => '取り込むHTMLに、週ブロックの外側の内容が含まれています' );
		}
		if ( $b['ymd'] !== $expected_ymd ) {
			return array( 'ok' => false, 'error' => sprintf( '取り込むHTMLの週（%s）が、選んだ週（%s）と一致しません', $b['ymd'], $expected_ymd ) );
		}
		return array( 'ok' => true, 'block' => $html, 'id' => $b['id'], 'ymd' => $b['ymd'] );
	}

	/** 区切りとして認める文字列（空白・&nbsp;・<p>&nbsp;</p>・<br>だけで、&nbsp; を1つ以上含む） */
	public static function is_separator_like( $sep ) {
		$tokens = '(?:\s|&nbsp;|&#160;|&#xA0;|\x{00A0}|<p>(?:\s|&nbsp;|&#160;|\x{00A0})*<\/p>|<br\s*\/?>)';
		if ( ! preg_match( '/^' . $tokens . '+$/u', $sep ) ) {
			return false;
		}
		return (bool) preg_match( '/&nbsp;|&#160;|&#xA0;|\x{00A0}/u', $sep );
	}

	/**
	 * 本文の一番上の2週の間にある区切りを返す（無い・区切りらしくない場合は null）。
	 * 一番上を使うのは、最も新しく取り込まれた並び（TinyMCEで整形される前の形）に合わせるため。
	 */
	public static function learn_separator( $content ) {
		$found = self::find_blocks( $content );
		if ( ! $found['ok'] || count( $found['blocks'] ) < 2 ) {
			return null;
		}
		$b0  = $found['blocks'][0];
		$b1  = $found['blocks'][1];
		$sep = substr( $content, $b0['end'], $b1['start'] - $b0['end'] );
		return self::is_separator_like( $sep ) ? $sep : null;
	}

	/**
	 * 取り込みの計画を立てる（本文はまだ変えない）。
	 *
	 * @param string      $content   現在の本文。
	 * @param string      $block     取り込む週ブロック（normalize_incoming 済み）。
	 * @param string      $ymd       取り込む週（YYYYMMDD）。
	 * @param string|null $separator 追加時に使う区切り（置換だけなら null でよい）。
	 * @return array ok/error と、action（replace|insert|noop|init）・new_content・説明
	 */
	public static function plan( $content, $block, $ymd, $separator ) {
		$found = self::find_blocks( $content );
		if ( ! $found['ok'] ) {
			return $found;
		}
		$blocks = $found['blocks'];
		$id     = 'ea-weekly-' . $ymd;

		// 既存の並びの確認: 新しい週が上（日付の降順）で、週と週の間はすべて区切り（&nbsp; の行など）だけであること。
		// 想定と違う本文（手で入れた内容・読み違えた週の残りなど）のときは、何もせずに止める。
		$n = count( $blocks );
		for ( $i = 1; $i < $n; $i++ ) {
			if ( strcmp( $blocks[ $i - 1 ]['ymd'], $blocks[ $i ]['ymd'] ) <= 0 ) {
				return array( 'ok' => false, 'error' => sprintf( '記事の週の並びが新しい順になっていません（%s の次に %s）。手で整理してから取り込んでください', $blocks[ $i - 1 ]['id'], $blocks[ $i ]['id'] ) );
			}
			$gap = substr( $content, $blocks[ $i - 1 ]['end'], $blocks[ $i ]['start'] - $blocks[ $i - 1 ]['end'] );
			if ( ! self::is_separator_like( $gap ) ) {
				if ( '' === trim( $gap ) ) {
					return array( 'ok' => false, 'error' => sprintf( '%s と %s の間に、区切り（&nbsp; の行）がありません（%s）。本文の構造が想定と違うため止めました', $blocks[ $i - 1 ]['id'], $blocks[ $i ]['id'], self::preview( $gap ) ) );
				}
				return array( 'ok' => false, 'error' => sprintf( '%s と %s の間に、区切り（&nbsp; の行）以外の内容があります（%s）。本文の構造が想定と違うため止めました', $blocks[ $i - 1 ]['id'], $blocks[ $i ]['id'], self::preview( $gap ) ) );
			}
		}
		// 最初の週より前と最後の週より後を続けて数え、対応する開きタグの無い </div> が無いこと
		// （週の終わりを読み違えた残りを見逃さない。週全体を囲む <div>…</div> は対応しているので通す）
		if ( $n > 0 ) {
			$head = self::div_scan( substr( $content, 0, $blocks[0]['start'] ), 0 );
			$tail = null === $head ? null : self::div_scan( substr( $content, $blocks[ $n - 1 ]['end'] ), $head['depth'] );
			if ( null === $head || null === $tail || $head['min'] < 0 || $tail['min'] < 0 ) {
				return array( 'ok' => false, 'error' => sprintf( '本文の%sに、対応する開きタグの無い </div> があります。週の終わりを正しく読み取れていない恐れがあるため止めました', ( null !== $head && $head['min'] < 0 ) ? '最初の週より前' : '最後の週より後' ) );
			}
		}

		foreach ( $blocks as $i => $b ) {
			if ( $b['id'] === $id ) {
				$old = substr( $content, $b['start'], $b['end'] - $b['start'] );
				if ( $old === $block ) {
					return array( 'ok' => true, 'action' => 'noop', 'new_content' => $content, 'position' => $i, 'separator' => null, 'blocks_before' => $blocks, 'blocks_after' => $blocks );
				}
				$new = substr( $content, 0, $b['start'] ) . $block . substr( $content, $b['end'] );
				return self::verified( $content, $new, $blocks, 'replace', $i, $block, $ymd, null );
			}
		}

		// 追加の前に: 取り込む週の目印・対象週の属性が、週ブロック以外の形で本文に残っていないこと（二重に入るのを防ぐ）
		$week_attr = 'data-ea-target-start="' . substr( $ymd, 0, 4 ) . '-' . substr( $ymd, 4, 2 ) . '-' . substr( $ymd, 6, 2 ) . '"';
		foreach ( array( $id, $week_attr ) as $needle ) {
			if ( false !== stripos( $content, $needle ) ) {
				return array( 'ok' => false, 'error' => sprintf( '本文に「%s」という文字列がありますが、週ブロックとしては読み取れません（目印の無い同じ週のコピーなど）。二重に入るのを防ぐため止めました', $needle ) );
			}
		}

		if ( empty( $blocks ) ) {
			if ( '' !== trim( $content ) ) {
				return array( 'ok' => false, 'error' => '本文に週ブロックが1つも無く、ほかの内容があります。想定外の本文のため取り込みを止めました' );
			}
			return self::verified( $content, $block, $blocks, 'init', 0, $block, $ymd, null );
		}

		if ( null === $separator || ! self::is_separator_like( $separator ) ) {
			return array( 'ok' => false, 'error' => '週の区切り（&nbsp; の行）を既存の記事から読み取れなかったため、追加を止めました' );
		}

		// 新しい週を上にした並びを保つ位置（通常は先頭）。
		$pos = count( $blocks );
		foreach ( $blocks as $i => $b ) {
			if ( strcmp( $ymd, $b['ymd'] ) > 0 ) {
				$pos = $i;
				break;
			}
		}
		if ( $pos < count( $blocks ) ) {
			$at  = $blocks[ $pos ]['start'];
			$new = substr( $content, 0, $at ) . $block . $separator . substr( $content, $at );
		} else {
			$at  = $blocks[ count( $blocks ) - 1 ]['end'];
			$new = substr( $content, 0, $at ) . $separator . $block . substr( $content, $at );
		}
		return self::verified( $content, $new, $blocks, 'insert', $pos, $block, $ymd, $separator );
	}

	/**
	 * 計画した新しい本文を検証する: 構造の確認（check_structure）に加えて、取り込んだ週が取得したHTMLと
	 * 1バイトも違わないこと。
	 */
	private static function verified( $old_content, $new_content, $old_blocks, $action, $pos, $block, $ymd, $separator ) {
		$id    = 'ea-weekly-' . $ymd;
		$check = self::check_structure( $old_content, $new_content, $old_blocks, $action, $pos, $id, $separator );
		if ( ! $check['ok'] ) {
			return $check;
		}
		$nb = $check['new_block'];
		if ( substr( $new_content, $nb['start'], $nb['end'] - $nb['start'] ) !== $block ) {
			return array( 'ok' => false, 'error' => '取り込んだ週の内容が、取得したHTMLと一致しません' );
		}
		return array(
			'ok'            => true,
			'action'        => $action,
			'new_content'   => $new_content,
			'position'      => $pos,
			'separator'     => $separator,
			'blocks_before' => $old_blocks,
			'blocks_after'  => $check['blocks'],
		);
	}

	/**
	 * 新しい本文が「元の本文の、取り込む週の部分だけを変えたもの」であることを確かめる。
	 * 計画の確認と、保存後の確認（保存時の処理で本文が変わった場合）の両方で使う。
	 * - 週の並び（ID順）が期待どおり
	 * - 取り込む週以外の各週・週と週の間・先頭・末尾が、元の本文と同一（compare_untouched）
	 * - 新しい本文から取り込んだ週（と追加した区切り1つ）を取り除く、または元の週に戻すと、
	 *   元の本文に1バイトも違わず戻る
	 *
	 * @param string      $old_content 元の本文。
	 * @param string      $new_content 新しい本文。
	 * @param array       $old_blocks  元の本文の週ブロック（find_blocks の結果）。
	 * @param string      $action      replace|insert|init。
	 * @param int         $pos         取り込む週の位置（0 が先頭）。
	 * @param string      $id          取り込む週（ea-weekly-YYYYMMDD）。
	 * @param string|null $separator   追加したときの区切り。
	 * @return array{ok:bool, error?:string, blocks?:array, new_block?:array}
	 */
	public static function check_structure( $old_content, $new_content, array $old_blocks, $action, $pos, $id, $separator ) {
		$expected = array();
		foreach ( $old_blocks as $b ) {
			$expected[] = $b['id'];
		}
		if ( 'insert' === $action || 'init' === $action ) {
			array_splice( $expected, $pos, 0, array( $id ) );
		}
		$check = self::find_blocks( $new_content );
		if ( ! $check['ok'] ) {
			return $check;
		}
		$actual = array();
		$nb     = null;
		foreach ( $check['blocks'] as $b ) {
			$actual[] = $b['id'];
			if ( $b['id'] === $id ) {
				$nb = $b;
			}
		}
		if ( $actual !== $expected || null === $nb ) {
			return array( 'ok' => false, 'error' => '週の並びが想定と違います（' . implode( ',', $actual ) . '）' );
		}
		$diff = self::compare_untouched( $old_content, $new_content, $id );
		if ( true !== $diff ) {
			return array( 'ok' => false, 'error' => '取り込む週以外の部分が変わっています: ' . $diff );
		}
		if ( 'replace' === $action ) {
			if ( ! isset( $old_blocks[ $pos ] ) || $old_blocks[ $pos ]['id'] !== $id ) {
				return array( 'ok' => false, 'error' => '差し替える週の位置が想定と違います' );
			}
			$ob       = $old_blocks[ $pos ];
			$restored = substr( $new_content, 0, $nb['start'] ) . substr( $old_content, $ob['start'], $ob['end'] - $ob['start'] ) . substr( $new_content, $nb['end'] );
			$same     = ( $restored === $old_content );
		} elseif ( 'insert' === $action ) {
			$sl      = strlen( (string) $separator );
			$is_last = ( $pos === count( $old_blocks ) );
			if ( $is_last ) {
				$ok_sep   = ( $nb['start'] >= $sl && substr( $new_content, $nb['start'] - $sl, $sl ) === $separator );
				$restored = substr( $new_content, 0, $nb['start'] - $sl ) . substr( $new_content, $nb['end'] );
			} else {
				$ok_sep   = ( substr( $new_content, $nb['end'], $sl ) === $separator );
				$restored = substr( $new_content, 0, $nb['start'] ) . substr( $new_content, $nb['end'] + $sl );
			}
			$same = ( $sl > 0 && $ok_sep && $restored === $old_content );
		} elseif ( 'init' === $action ) {
			$restored = substr( $new_content, 0, $nb['start'] ) . substr( $new_content, $nb['end'] );
			$same     = ( '' === trim( $restored ) && '' === trim( $old_content ) );
		} else {
			$same = false;
		}
		if ( ! $same ) {
			return array( 'ok' => false, 'error' => '取り込んだ週を取り除いても元の本文に戻らないため止めました（他の部分が変わる恐れ）' );
		}
		return array( 'ok' => true, 'blocks' => $check['blocks'], 'new_block' => $nb );
	}

	/**
	 * $id 以外の週ブロック、最初の週より前の内容、最後の週より後の内容、そして $id 以外の
	 * 隣り合う2週の間（両方の本文にある組だけ）が、2つの本文で同一かを調べる。
	 *
	 * @return true|string 同一なら true、違えば説明。
	 */
	public static function compare_untouched( $a, $b, $id ) {
		$fa = self::find_blocks( $a );
		$fb = self::find_blocks( $b );
		if ( ! $fa['ok'] || ! $fb['ok'] ) {
			return '週ブロックを読み取れません';
		}
		$pa = self::pieces_without( $a, $fa['blocks'], $id );
		$pb = self::pieces_without( $b, $fb['blocks'], $id );
		foreach ( $pa['blocks'] as $bid => $text ) {
			if ( ! isset( $pb['blocks'][ $bid ] ) ) {
				return sprintf( '週 %s が無くなっています', $bid );
			}
			if ( $pb['blocks'][ $bid ] !== $text ) {
				return sprintf( '週 %s の内容が変わっています', $bid );
			}
		}
		foreach ( $pa['gaps'] as $pair => $text ) {
			if ( isset( $pb['gaps'][ $pair ] ) && $pb['gaps'][ $pair ] !== $text ) {
				return sprintf( '週と週の間（%s）が変わっています', str_replace( '|', ' と ', $pair ) );
			}
		}
		if ( ! empty( $fa['blocks'] ) ) {
			if ( $pa['head'] !== $pb['head'] ) {
				return '本文の先頭部分（最初の週より前）が変わっています';
			}
			if ( $pa['tail'] !== $pb['tail'] ) {
				return '本文の末尾部分（最後の週より後）が変わっています';
			}
		}
		return true;
	}

	private static function pieces_without( $content, $blocks, $skip_id ) {
		$out  = array();
		$gaps = array();
		$n    = count( $blocks );
		foreach ( $blocks as $i => $bl ) {
			if ( $i > 0 && $blocks[ $i - 1 ]['id'] !== $skip_id && $bl['id'] !== $skip_id ) {
				$gaps[ $blocks[ $i - 1 ]['id'] . '|' . $bl['id'] ] = substr( $content, $blocks[ $i - 1 ]['end'], $bl['start'] - $blocks[ $i - 1 ]['end'] );
			}
			if ( $bl['id'] === $skip_id ) {
				continue;
			}
			$out[ $bl['id'] ] = substr( $content, $bl['start'], $bl['end'] - $bl['start'] );
		}
		$head = 0 === $n ? $content : substr( $content, 0, $blocks[0]['start'] );
		$tail = 0 === $n ? '' : substr( $content, $blocks[ $n - 1 ]['end'] );
		return array( 'blocks' => $out, 'gaps' => $gaps, 'head' => $head, 'tail' => $tail );
	}

	/**
	 * 文字列の中の <div と </div> を順に数える（コメントは読み飛ばす）。$depth から始めて、
	 * 終わりの深さ（depth）と途中の最小値（min）を返す。読み取れなければ null。
	 */
	private static function div_scan( $text, $depth ) {
		$text = preg_replace( '/<!--.*?(?:-->|$)/s', '', $text );
		if ( null === $text || false === preg_match_all( '/<div\b|<\/div\s*>/i', $text, $m ) ) {
			return null;
		}
		$min = $depth;
		foreach ( $m[0] as $tag ) {
			$depth += ( '/' === $tag[1] ) ? -1 : 1;
			$min    = min( $min, $depth );
		}
		return array( 'depth' => $depth, 'min' => $min );
	}

	/** エラー表示用に、短く切った文字列（改行などは見える形にする） */
	private static function preview( $text ) {
		$t = (string) json_encode( substr( $text, 0, 80 ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );
		return strlen( $text ) > 80 ? $t . '…' : $t;
	}

	/** 取り込むHTMLで使ってよいタグ（実行できる要素・外部の読み込みをする要素は含めない） */
	const ALLOWED_TAGS = array( 'a', 'b', 'br', 'div', 'em', 'h2', 'h3', 'h4', 'hr', 'i', 'li', 'ol', 'p', 'small', 'span', 'strong', 'sub', 'sup', 'table', 'tbody', 'td', 'th', 'thead', 'tr', 'ul' );

	/** 閉じタグを持たないタグ */
	const VOID_TAGS = array( 'br', 'hr' );

	/** 使ってよい属性（このほかに data-ea-*）。週報の描画が使うものだけ */
	const ALLOWED_ATTRS = array( 'class', 'style', 'href', 'rel', 'target' );

	/** style の中で使ってよいCSSの関数（外部の画像などを読み込むもの url・image-set などは含めない） */
	const ALLOWED_CSS_FUNCTIONS = array( 'linear-gradient', 'radial-gradient', 'rgb', 'rgba', 'hsl', 'hsla', 'translate', 'translatex', 'translatey', 'rotate', 'scale', 'clamp', 'calc', 'min', 'max' );

	/**
	 * 取り込むHTMLの安全確認（自分たちのリポジトリの内容だが、念のため確認する）。
	 * 「使ってよいもの」だけを認める方式: 決まった形のタグ・属性・コメント以外が1つでもあれば拒否する。
	 * - 文字コードが正しい UTF-8 であること
	 * - NUL 文字を含まないこと
	 * - タグは ALLOWED_TAGS だけ、属性は ALLOWED_ATTRS と data-ea-* だけで、値は必ず "…" で囲む
	 *   （イベント属性 on… や、src を持つ要素はそもそも認めない）
	 * - リンク（href）は、文字参照を戻し、空白・制御文字を除いたうえで https://（ホスト名つき）で始まること。
	 *   rel は noopener・noreferrer・nofollow だけ、target は _blank・_self だけ
	 * - style で使うCSSの関数は ALLOWED_CSS_FUNCTIONS だけ。expression・javascript・@import・
	 *   position:fixed・バックスラッシュ・CSSコメントを含まないこと
	 * - タグの開き・閉じが対応していること。コメントは週報の見出しの形（<!-- ▼ … -->）だけ
	 *   （WordPress が解釈するコメント <!-- wp:… -->・<!--more-->・<!--nextpage--> などを入れない）
	 * - WordPress がショートコードとして読む形（[ の直後に名前の文字）を含まないこと（表示のたびに実行されるため）
	 * - 読者向けに使わない語（「JST」「仮想通貨」）を、HTMLの文字列にも、表示される文字（タグを除き文字参照を戻したもの）にも含まないこと
	 *
	 * @return true|string
	 */
	public static function safety_check( $block ) {
		if ( 1 !== preg_match( '//u', $block ) ) {
			return '取り込むHTMLの文字コードが UTF-8 として正しくありません';
		}
		if ( false !== strpos( $block, "\0" ) ) {
			return '取り込むHTMLに NUL 文字が含まれています';
		}
		$ws    = '[ \t\n\r\f]';
		$open  = '/\G<([A-Za-z][A-Za-z0-9]*)((?:' . $ws . '+[A-Za-z][A-Za-z0-9-]*="[^"<>]*")*)' . $ws . '*(\/?)>/';
		$close = '/\G<\/([A-Za-z][A-Za-z0-9]*)' . $ws . '*>/';
		$len   = strlen( $block );
		$pos   = 0;
		$stack = array();
		while ( $pos < $len ) {
			$lt = strpos( $block, '<', $pos );
			if ( false === $lt ) {
				break;
			}
			$pos = $lt;
			if ( '<!--' === substr( $block, $pos, 4 ) ) {
				$end = strpos( $block, '-->', $pos + 4 );
				if ( false === $end ) {
					return '取り込むHTMLに、閉じていないコメントがあります';
				}
				$body = substr( $block, $pos + 4, $end - $pos - 4 );
				if ( ! preg_match( '/^ ▼ [^<>\[\]{}\-!]+ $/u', $body ) ) {
					return sprintf( '取り込むHTMLに、想定外の形のコメント（%s）があります', self::preview( '<!--' . $body . '-->' ) );
				}
				$pos = $end + 3;
				continue;
			}
			if ( preg_match( $close, $block, $m, 0, $pos ) ) {
				$name = strtolower( $m[1] );
				if ( ! in_array( $name, self::ALLOWED_TAGS, true ) || in_array( $name, self::VOID_TAGS, true ) ) {
					return sprintf( '取り込むHTMLに、使えないタグ </%s> が含まれています', $name );
				}
				if ( empty( $stack ) || array_pop( $stack ) !== $name ) {
					return sprintf( '取り込むHTMLのタグの開き・閉じが対応していません（</%s>）', $name );
				}
				$pos += strlen( $m[0] );
				continue;
			}
			if ( ! preg_match( $open, $block, $m, 0, $pos ) ) {
				return sprintf( '取り込むHTMLに、解釈できないタグがあります（%s）', self::preview( substr( $block, $pos, 40 ) ) );
			}
			$name = strtolower( $m[1] );
			if ( ! in_array( $name, self::ALLOWED_TAGS, true ) ) {
				return sprintf( '取り込むHTMLに、使えないタグ <%s> が含まれています', $name );
			}
			if ( '' !== $m[3] && ! in_array( $name, self::VOID_TAGS, true ) ) {
				return sprintf( '取り込むHTMLに、/> で閉じた <%s> があります', $name );
			}
			if ( false === preg_match_all( '/' . $ws . '+([A-Za-z][A-Za-z0-9-]*)="([^"<>]*)"/', $m[2], $attrs, PREG_SET_ORDER ) ) {
				return '取り込むHTMLの属性を読み取れません';
			}
			foreach ( $attrs as $a ) {
				$bad = self::attribute_problem( strtolower( $a[1] ), $a[2] );
				if ( null !== $bad ) {
					return sprintf( '取り込むHTMLの <%s> に、%s', $name, $bad );
				}
			}
			if ( ! in_array( $name, self::VOID_TAGS, true ) ) {
				$stack[] = $name;
			}
			$pos += strlen( $m[0] );
		}
		if ( ! empty( $stack ) ) {
			return sprintf( '取り込むHTMLに、閉じていないタグ <%s> があります', end( $stack ) );
		}
		// WordPress（do_shortcode）は「[」または「[/」の直後の、< > & / [ ] = 空白・制御文字 以外の文字の並びを名前として読む
		$sc = preg_match( '/\[\/?[^<>&\/\[\]\x00-\x20=]/u', $block, $m );
		if ( false === $sc ) {
			return '取り込むHTMLを確認できませんでした（正規表現の処理でエラー）';
		}
		if ( $sc ) {
			return sprintf( '取り込むHTMLに、ショートコードの形の文字列（%s）が含まれています', $m[0] );
		}
		$visible = preg_replace( '/<!--.*?-->|<[^>]*>/s', '', $block );
		$visible = null === $visible ? null : html_entity_decode( $visible, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		foreach ( array( $block, $visible ) as $text ) {
			$w = null === $text ? false : preg_match( '/JST|仮想通貨/u', $text, $m );
			if ( false === $w ) {
				return '取り込むHTMLを確認できませんでした（正規表現の処理でエラー）';
			}
			if ( $w ) {
				return sprintf( '取り込むHTMLに読者向けに使わない語（%s）が含まれています', $m[0] );
			}
		}
		return true;
	}

	/** 属性1つの確認。問題があれば説明、無ければ null */
	private static function attribute_problem( $attr, $raw ) {
		if ( ! in_array( $attr, self::ALLOWED_ATTRS, true ) && ! preg_match( '/^data-ea-[a-z0-9-]+$/', $attr ) ) {
			return sprintf( '使えない属性 %s があります', $attr );
		}
		$value = html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		switch ( $attr ) {
			case 'href':
				$url = preg_replace( '/[\x00-\x20\x7F]+/', '', $value );
				if ( null === $url || ! preg_match( '#^https://[A-Za-z0-9][A-Za-z0-9.-]*(?::\d+)?(?:[/?\#]|$)#', $url ) ) {
					return sprintf( 'https:// 以外のリンク（%s）があります', self::preview( $raw ) );
				}
				return null;
			case 'style':
				if ( preg_match( '/expression|url\s*\(|javascript|vbscript|@import|behavior|binding|\\\\|\/\*|[<>]|position\s*:\s*fixed/i', $value ) ) {
					return sprintf( '想定外の style（%s）があります', self::preview( $raw ) );
				}
				if ( false === preg_match_all( '/([A-Za-z_-][A-Za-z0-9_-]*)\s*\(/', $value, $fn ) ) {
					return 'style を読み取れません';
				}
				foreach ( $fn[1] as $f ) {
					if ( ! in_array( strtolower( $f ), self::ALLOWED_CSS_FUNCTIONS, true ) ) {
						return sprintf( 'style に使えないCSSの関数 %s( があります', $f );
					}
				}
				if ( preg_match( '/(?<![A-Za-z0-9_-])\(/', $value ) ) {
					return sprintf( '想定外の style（%s）があります', self::preview( $raw ) );
				}
				return null;
			case 'target':
				return in_array( $value, array( '_blank', '_self' ), true ) ? null : sprintf( '想定外の target（%s）があります', self::preview( $raw ) );
			case 'rel':
				return preg_match( '/^(?:noopener|noreferrer|nofollow)(?: (?:noopener|noreferrer|nofollow))*$/', $value ) ? null : sprintf( '想定外の rel（%s）があります', self::preview( $raw ) );
			case 'class':
				return preg_match( '/^[A-Za-z0-9_ -]*$/', $value ) ? null : sprintf( '想定外の class（%s）があります', self::preview( $raw ) );
		}
		return null;
	}
}
