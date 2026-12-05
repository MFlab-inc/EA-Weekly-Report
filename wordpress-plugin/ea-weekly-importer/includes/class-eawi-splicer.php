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
		while ( $offset < $len && preg_match( self::START_TAG_RE, $content, $m, PREG_OFFSET_CAPTURE, $offset ) ) {
			$start = $m[0][1];
			$end   = self::find_matching_div_end( $content, $start );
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
		return array( 'ok' => true, 'blocks' => $blocks );
	}

	/**
	 * $start にある <div ...> に対応する </div> の直後の位置を返す（入れ子の div を数える。コメントは読み飛ばす）。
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
				if ( '/>' !== substr( $tag, -2 ) ) {
					$depth++;
				}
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

		foreach ( $blocks as $i => $b ) {
			if ( $b['id'] === $id ) {
				$old = substr( $content, $b['start'], $b['end'] - $b['start'] );
				if ( $old === $block ) {
					return array( 'ok' => true, 'action' => 'noop', 'new_content' => $content, 'position' => $i, 'blocks_before' => $blocks );
				}
				$new = substr( $content, 0, $b['start'] ) . $block . substr( $content, $b['end'] );
				return self::verified( $content, $new, $blocks, 'replace', $i, $block, $ymd, null );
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
	 * 計画した新しい本文を検証する: 週の並び（ID順）が期待どおりで、取り込んだ週以外の各ブロック・
	 * 先頭と末尾の内容が、元の本文と1バイトも違わないこと。
	 */
	private static function verified( $old_content, $new_content, $old_blocks, $action, $pos, $block, $ymd, $separator ) {
		$id       = 'ea-weekly-' . $ymd;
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
		foreach ( $check['blocks'] as $b ) {
			$actual[] = $b['id'];
		}
		if ( $actual !== $expected ) {
			return array( 'ok' => false, 'error' => '取り込み後の週の並びが想定と違うため止めました（' . implode( ',', $actual ) . '）' );
		}
		$diff = self::compare_untouched( $old_content, $new_content, $id );
		if ( true !== $diff ) {
			return array( 'ok' => false, 'error' => '取り込む週以外の部分が変わってしまうため止めました: ' . $diff );
		}
		// さらに強い確認: 新しい本文から「取り込んだ週（と追加した区切り1つ）」を取り除くと、元の本文に
		// 1バイトも違わず戻ること（置換の場合は、取り込んだ週を元の週に戻すと元の本文に戻ること）。
		$nb = null;
		foreach ( $check['blocks'] as $b ) {
			if ( $b['id'] === $id ) {
				$nb = $b;
			}
		}
		if ( null === $nb || substr( $new_content, $nb['start'], $nb['end'] - $nb['start'] ) !== $block ) {
			return array( 'ok' => false, 'error' => '取り込んだ週の内容が、取得したHTMLと一致しません' );
		}
		if ( 'replace' === $action ) {
			$ob       = $old_blocks[ $pos ];
			$restored = substr( $new_content, 0, $nb['start'] ) . substr( $old_content, $ob['start'], $ob['end'] - $ob['start'] ) . substr( $new_content, $nb['end'] );
		} elseif ( 'insert' === $action ) {
			$sl       = strlen( $separator );
			$is_last  = ( $pos === count( $old_blocks ) );
			$restored = $is_last
				? substr( $new_content, 0, $nb['start'] - $sl ) . substr( $new_content, $nb['end'] )
				: substr( $new_content, 0, $nb['start'] ) . substr( $new_content, $nb['end'] + $sl );
		} else {
			$restored = substr( $new_content, 0, $nb['start'] ) . substr( $new_content, $nb['end'] );
		}
		if ( 'init' === $action ? ( '' !== trim( $restored ) || '' !== trim( $old_content ) ) : ( $restored !== $old_content ) ) {
			return array( 'ok' => false, 'error' => '取り込んだ週を取り除いても元の本文に戻らないため止めました（他の部分が変わる恐れ）' );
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
	 * $id 以外の週ブロック、最初の週より前の内容、最後の週より後の内容が、2つの本文で同一かを調べる。
	 * 区切り（週と週の間）は、追加した週の前後を除いて同一であること。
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
		$out   = array();
		$first = null;
		foreach ( $blocks as $bl ) {
			if ( $bl['id'] === $skip_id ) {
				continue;
			}
			$out[ $bl['id'] ] = substr( $content, $bl['start'], $bl['end'] - $bl['start'] );
		}
		$head = empty( $blocks ) ? $content : substr( $content, 0, $blocks[0]['start'] );
		$tail = empty( $blocks ) ? '' : substr( $content, $blocks[ count( $blocks ) - 1 ]['end'] );
		if ( ! empty( $blocks ) ) {
			$first = $blocks[0]['id'];
		}
		return array( 'blocks' => $out, 'head' => $head, 'tail' => $tail, 'first' => $first );
	}

	/**
	 * 取り込むHTMLの安全確認（自分たちのリポジトリの内容だが、念のため実行可能な要素を拒否する）。
	 *
	 * @return true|string
	 */
	public static function safety_check( $block ) {
		if ( preg_match( '/<\s*(script|iframe|object|embed|form|input|button|textarea|select|link|meta|base|style)\b/i', $block, $m ) ) {
			return sprintf( '取り込むHTMLに <%s> が含まれています', strtolower( $m[1] ) );
		}
		if ( preg_match( '/\son[a-z]+\s*=/i', $block ) ) {
			return '取り込むHTMLにイベント属性（on…=）が含まれています';
		}
		if ( preg_match( '/(?:href|src)\s*=\s*["\']?\s*(?:javascript|data|vbscript):/i', $block ) ) {
			return '取り込むHTMLに javascript: などのURLが含まれています';
		}
		if ( preg_match( '/JST|仮想通貨/u', $block, $m ) ) {
			return sprintf( '取り込むHTMLに読者向けに使わない語（%s）が含まれています', $m[0] );
		}
		return true;
	}
}
