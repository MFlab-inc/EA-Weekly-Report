<?php
/**
 * EA週報取り込みプラグインの単体テスト（WordPress不要）。
 * 使い方: php tests/run-unit-tests.php [リポジトリのルート]
 * リポジトリの実際の週報HTML（output/）と台帳（data/ledger/）を材料にする。
 */
define( 'EAWI_STANDALONE', true );
require __DIR__ . '/../includes/class-eawi-splicer.php';
require __DIR__ . '/../includes/class-eawi-ledger.php';

$root = isset( $argv[1] ) ? rtrim( $argv[1], '/' ) : realpath( __DIR__ . '/../../..' );
$fail = 0;
$pass = 0;
function check( $cond, $name ) {
	global $fail, $pass;
	if ( $cond ) {
		$pass++;
	} else {
		$fail++;
		fwrite( STDERR, "NG: $name\n" );
	}
}
function week_html( $root, $ymd ) {
	$p = "$root/output/ea-weekly-$ymd.html";
	if ( ! is_file( $p ) ) {
		fwrite( STDERR, "fixture missing: $p\n" );
		exit( 2 );
	}
	return file_get_contents( $p );
}
function block_of( $root, $ymd ) {
	$n = EAWI_Splicer::normalize_incoming( week_html( $root, $ymd ), $ymd );
	if ( ! $n['ok'] ) {
		fwrite( STDERR, "normalize failed $ymd: {$n['error']}\n" );
		exit( 2 );
	}
	return $n['block'];
}
// TinyMCEが古い週を整形したときの形を模す: 開始タグの属性の順番を入れ替え、タグの間の改行・字下げを変える
function tinymce_like( $block ) {
	$block = preg_replace_callback( '/^<div\b([^>]*)>/', function ( $m ) {
		preg_match_all( '/\s([a-z-]+)="([^"]*)"/', $m[1], $attrs, PREG_SET_ORDER );
		$attrs = array_reverse( $attrs );
		$out   = '<div';
		foreach ( $attrs as $a ) {
			$out .= ' ' . $a[1] . '="' . $a[2] . '"';
		}
		return $out . '>';
	}, $block );
	return preg_replace( '/>\n\s+</', ">\n<", $block );
}

$weeks = array( '20261130', '20261123', '20261116', '20261109', '20261102' ); // 11月号（新しい週が上）
$sep   = "\n&nbsp;\n";

// 1) 実際の週報HTMLはどれも「週ブロック1つだけ」として読める
foreach ( glob( "$root/output/ea-weekly-*.html" ) as $f ) {
	preg_match( '/ea-weekly-(\d{8})\.html$/', $f, $m );
	$n = EAWI_Splicer::normalize_incoming( file_get_contents( $f ), $m[1] );
	check( $n['ok'] && 'ea-weekly-' . $m[1] === $n['id'], "normalize_incoming: $f" );
	check( true === EAWI_Splicer::safety_check( $n['block'] ), "safety_check passes real report: $f" );
}

// 11月号の形を再現（古い2週はTinyMCE風に整形）
$parts = array();
foreach ( $weeks as $i => $w ) {
	$b       = block_of( $root, $w );
	$parts[] = $i >= 3 ? tinymce_like( $b ) : $b;
}
$nov = implode( $sep, $parts );

// 2) 週ブロックの検出（整形された古い週も含む）
$f = EAWI_Splicer::find_blocks( $nov );
check( $f['ok'] && 5 === count( $f['blocks'] ), 'find_blocks: 11月号の5週を検出' );
check( array_map( function ( $b ) { return $b['ymd']; }, $f['blocks'] ) === $weeks, 'find_blocks: 本文の順（新しい週が上）' );
check( 0 === strpos( tinymce_like( block_of( $root, '20261102' ) ), '<div style=' ), 'tinymce_like: 属性の順番が入れ替わっている（前提確認）' );

// 3) 区切りの読み取り
check( $sep === EAWI_Splicer::learn_separator( $nov ), 'learn_separator: 一番上の2週の間の区切り' );
check( null === EAWI_Splicer::learn_separator( block_of( $root, '20261130' ) ), 'learn_separator: 1週だけなら null' );
check( null === EAWI_Splicer::learn_separator( block_of( $root, '20261130' ) . "\n<p>本文</p>\n" . block_of( $root, '20261123' ) ), 'learn_separator: 区切りらしくない内容なら null' );
foreach ( array( "\n&nbsp;\n", "<p>&nbsp;</p>", "\r\n&nbsp;\r\n", "\n\n&nbsp;\n\n", "&nbsp;" ) as $s ) {
	check( EAWI_Splicer::is_separator_like( $s ), 'is_separator_like: ' . json_encode( $s ) );
}
foreach ( array( "\n\n", "<p>x</p>", "\n&nbsp;<div></div>\n", '' ) as $s ) {
	check( ! EAWI_Splicer::is_separator_like( $s ), 'is_separator_like rejects: ' . json_encode( $s ) );
}

// 4) 同じ週がある → その週だけ差し替え（他の週・区切りは1バイトも変わらない）
$new1123 = str_replace( '作成日：', '作成日（差し替えテスト）：', block_of( $root, '20261123' ) );
$p       = EAWI_Splicer::plan( $nov, $new1123, '20261123', null );
check( $p['ok'] && 'replace' === $p['action'] && 1 === $p['position'], 'plan replace: 11/23週を差し替え' );
$expect  = $parts[0] . $sep . $new1123 . $sep . $parts[2] . $sep . $parts[3] . $sep . $parts[4];
check( $p['ok'] && $expect === $p['new_content'], 'plan replace: 期待どおりの本文' );
// 整形された古い週（TinyMCE風）も差し替えられる
$p2 = EAWI_Splicer::plan( $nov, block_of( $root, '20261102' ), '20261102', null );
check( $p2['ok'] && 'replace' === $p2['action'] && 4 === $p2['position'], 'plan replace: 整形済みの古い週も差し替え' );
check( $p2['ok'] && substr( $p2['new_content'], 0, strlen( $nov ) - strlen( $parts[4] ) ) === substr( $nov, 0, strlen( $nov ) - strlen( $parts[4] ) ), 'plan replace: 他の週は不変' );

// 5) 同じ内容なら何もしない
$p3 = EAWI_Splicer::plan( $nov, block_of( $root, '20261130' ), '20261130', null );
check( $p3['ok'] && 'noop' === $p3['action'] && $nov === $p3['new_content'], 'plan noop: 同じ内容なら変更なし' );

// 6) 無い週（新しい週）→ 先頭に区切りごと追加
$b1207 = block_of( $root, '20261207' );
$p4    = EAWI_Splicer::plan( $nov, $b1207, '20261207', EAWI_Splicer::learn_separator( $nov ) );
check( $p4['ok'] && 'insert' === $p4['action'] && 0 === $p4['position'], 'plan insert: 新しい週は先頭' );
check( $p4['ok'] && $b1207 . $sep . $nov === $p4['new_content'], 'plan insert: 先頭に「週＋区切り」を足しただけ' );

// 7) 途中の週が抜けている場合は日付順の位置に入る（新しい週が上の並びを保つ）
$missing = $parts[0] . $sep . $parts[1] . $sep . $parts[3] . $sep . $parts[4]; // 11/16週が無い
$p5      = EAWI_Splicer::plan( $missing, $parts[2], '20261116', $sep );
check( $p5['ok'] && 'insert' === $p5['action'] && 2 === $p5['position'] && $nov === $p5['new_content'], 'plan insert: 抜けた週は日付順の位置に戻る' );
// 最も古い週の後ろ
$p6 = EAWI_Splicer::plan( implode( $sep, array_slice( $parts, 0, 4 ) ), $parts[4], '20261102', $sep );
check( $p6['ok'] && 4 === $p6['position'] && $nov === $p6['new_content'], 'plan insert: 最も古い週は末尾' );

// 8) 本文の前後に別の内容があっても、それは保たれる
$wrapped = "<p>前書き</p>\n" . $nov . "\n<p>後書き</p>";
$p7      = EAWI_Splicer::plan( $wrapped, $b1207, '20261207', $sep );
check( $p7['ok'] && "<p>前書き</p>\n" . $b1207 . $sep . $nov . "\n<p>後書き</p>" === $p7['new_content'], 'plan insert: 前書き・後書きは保たれる' );

// 9) 空の本文 → その週だけ
$p8 = EAWI_Splicer::plan( "  \n", $b1207, '20261207', null );
check( $p8['ok'] && 'init' === $p8['action'] && $b1207 === $p8['new_content'], 'plan init: 空の本文' );

// 10) 止めるべき場合
check( ! EAWI_Splicer::plan( '<p>関係ない本文</p>', $b1207, '20261207', $sep )['ok'], 'plan: 週ブロックが無くほかの内容がある本文は止める' );
check( ! EAWI_Splicer::plan( $nov, $b1207, '20261207', null )['ok'], 'plan: 区切りが分からなければ追加を止める' );
check( ! EAWI_Splicer::plan( $nov, $b1207, '20261207', "\n<p>x</p>\n" )['ok'], 'plan: 区切りらしくない区切りなら止める' );
check( ! EAWI_Splicer::find_blocks( $nov . $sep . $parts[1] )['ok'], 'find_blocks: 同じ週が2つあれば止める' );
check( ! EAWI_Splicer::find_blocks( substr( $nov, 0, -10 ) )['ok'], 'find_blocks: 閉じタグが欠けていれば止める' );
check( ! EAWI_Splicer::normalize_incoming( $b1207 . "\n<p>余分</p>", '20261207' )['ok'], 'normalize_incoming: 週ブロックの外側に内容があれば止める' );
check( ! EAWI_Splicer::normalize_incoming( $b1207, '20261130' )['ok'], 'normalize_incoming: 週が一致しなければ止める' );

// 11) コメントの中の <div は数えない
$cmt = '<div data-ea-report-meta="ea-weekly-20261207"><!-- <div> -->x</div>';
$fc  = EAWI_Splicer::find_blocks( $cmt );
check( $fc['ok'] && strlen( $cmt ) === $fc['blocks'][0]['end'], 'find_matching_div_end: コメント内のdivは無視' );

// 12) 安全確認
foreach ( array( '<script>x</script>', '<img src=x onerror="a()">', '<a href="javascript:alert(1)">', '<iframe src="x">', 'JST', '仮想通貨' ) as $bad ) {
	$h = '<div data-ea-report-meta="ea-weekly-20261207">' . $bad . '</div>';
	check( true !== EAWI_Splicer::safety_check( $h ), 'safety_check rejects: ' . $bad );
}

// 13) 台帳の要約
$led = file_get_contents( "$root/data/ledger/2026-12-07.json" );
$s   = EAWI_Ledger::summarize( $led, '2026-12-07' );
check( $s['ok'] && 'PUBLISH_READY' === $s['outcome'] && true === $s['importable'], 'ledger: 12/7週はPUBLISH_READY' );
check( $s['ok'] && 16 === $s['star3'] && 10 === $s['windows'] && 23 === $s['events'], 'ledger: 12/7週の★★★16・発表枠10・23件' );
check( ! EAWI_Ledger::summarize( $led, '2026-11-30' )['ok'], 'ledger: 週が一致しなければ止める' );
$hold                    = json_decode( $led, true );
$hold['meta']['outcome'] = 'HOLD';
$sh                      = EAWI_Ledger::summarize( json_encode( $hold ), '2026-12-07' );
check( $sh['ok'] && false === $sh['importable'], 'ledger: PUBLISH_READY以外は取り込み不可' );
check( ! EAWI_Ledger::summarize( '{"x":1}', '2026-12-07' )['ok'], 'ledger: 形の違うJSONは止める' );

echo "pass=$pass fail=$fail\n";
exit( $fail ? 1 : 0 );
