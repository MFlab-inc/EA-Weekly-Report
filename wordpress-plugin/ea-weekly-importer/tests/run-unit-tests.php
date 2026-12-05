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

// 12) 安全確認（使ってよいタグ・属性だけを認める）
$bad_list = array(
	'<script>x</script>', '<img src=x onerror="a()">', '<a href="javascript:alert(1)">x</a>', '<iframe src="x"></iframe>', 'JST', '仮想通貨',
	'<img src="x"onerror=alert(1)>', '<span/onclick="x">t</span>', '<svg/onload=alert(1)>', '<a href="&#106;avascript:alert(1)">x</a>',
	'<a href="javascript&colon;alert(1)">x</a>', "<a href=\"java\tscript:alert(1)\">x</a>", "<a href=\"\x01javascript:alert(1)\">x</a>",
	'<span onmouseover="x">t</span>', '<span style="background:url(javascript:x)">t</span>', '<span style="x:expr&#x65;ssion(1)">t</span>',
	'[embed]https://example.invalid/[/embed]', '[gallery ids="1"]', '<div/>', '<div><span>t</div></span>', '<span>t', '<!-- a -- b -->', '<!--> x -->',
	'a < b', '<a href="http://x.example/">x</a>', '<a href="//evil.example/">x</a>', '<a href="https://ok.example/" target="_top">x</a>',
	"<span\x0Bonclick=\"x\">t</span>", "<span>\xff</span>", '<span class=a>t</span>', "<span class='a'>t</span>", '<math><mi>x</mi></math>',
	'<style>p{}</style>', '<form></form>', '<span title="x" srcdoc="y">t</span>',
);
foreach ( $bad_list as $bad ) {
	$h = '<div data-ea-report-meta="ea-weekly-20261207">' . $bad . '</div>';
	check( true !== EAWI_Splicer::safety_check( $h ), 'safety_check rejects: ' . json_encode( $bad, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE ) );
}
foreach ( array( '<p>ok</p><br>', '<span data-ea-x="1" class="a b" style="color:#fff;">t</span>', '<a href="https://example.com/x?y=1" target="_blank" rel="noopener">x</a>', '<!-- ▼ 見出し -->', '<br/>' ) as $good ) {
	$h = '<div data-ea-report-meta="ea-weekly-20261207">' . $good . '</div>';
	check( true === EAWI_Splicer::safety_check( $h ), 'safety_check accepts: ' . $good );
}

// 13) 台帳の要約
$led = file_get_contents( "$root/data/ledger/2026-12-07.json" );
$s   = EAWI_Ledger::summarize( $led, '2026-12-07' );
check( $s['ok'] && 'PUBLISH_READY' === $s['outcome'] && true === $s['importable'], 'ledger: 12/7週はPUBLISH_READY' );
check( $s['ok'] && 16 === $s['star3'] && 14 === $s['windows'] && 23 === $s['events'], 'ledger: 12/7週の★★★16・発表枠14・23件（週報の印字と同じ）' );
check( ! EAWI_Ledger::summarize( $led, '2026-11-30' )['ok'], 'ledger: 週が一致しなければ止める' );
$hold                    = json_decode( $led, true );
$hold['meta']['outcome'] = 'HOLD';
$sh                      = EAWI_Ledger::summarize( json_encode( $hold ), '2026-12-07' );
check( $sh['ok'] && false === $sh['importable'], 'ledger: PUBLISH_READY以外は取り込み不可' );
check( ! EAWI_Ledger::summarize( '{"x":1}', '2026-12-07' )['ok'], 'ledger: 形の違うJSONは止める' );


// 14) 台帳とHTMLの照合（GitHubの配信が切り替わる途中に、別の生成の版が混ざった場合を止める）
$s1207 = EAWI_Ledger::summarize( file_get_contents( "$root/data/ledger/2026-12-07.json" ), '2026-12-07' );
$cc    = EAWI_Ledger::cross_check( $s1207, $b1207 );
check( $cc['ok'] && 16 === $cc['html_star3'] && 14 === $cc['html_windows'], 'cross_check: 12/7週の台帳とHTMLは一致' );
$s_drop              = $s1207;
$s_drop['event_ids'] = array_slice( $s1207['event_ids'], 1 );
check( ! EAWI_Ledger::cross_check( $s_drop, $b1207 )['ok'], 'cross_check: イベントIDが食い違えば止める' );
$s_num          = $s1207;
$s_num['star3'] = 15;
check( ! EAWI_Ledger::cross_check( $s_num, $b1207 )['ok'], 'cross_check: ★★★の件数が印字と違えば止める' );
check( ! EAWI_Ledger::cross_check( EAWI_Ledger::summarize( file_get_contents( "$root/data/ledger/2026-11-30.json" ), '2026-11-30' ), $b1207 )['ok'], 'cross_check: 別の週のHTMLは止める' );

// 15) 本文の構造が想定と違う場合は止める
$c_cmt = '<!-- ' . substr( $parts[0], 0, 120 ) . ' -->' . "\n" . $nov;
check( ! EAWI_Splicer::find_blocks( $c_cmt )['ok'], 'find_blocks: コメントの中に週の目印があれば止める' );
check( ! EAWI_Splicer::find_blocks( '<!-- ' . $nov )['ok'], 'find_blocks: 閉じていないコメントの後の週は止める' );
check( ! EAWI_Splicer::normalize_incoming( str_replace( '</div>' . "\n" . '</div>', '<div data-ea-report-meta="ea-weekly-20261130">x</div></div>' . "\n" . '</div>', $b1207 ), '20261207' )['ok'], 'normalize_incoming: 入れ子の週の目印があれば止める' );
$bad_gap = $parts[0] . $sep . $parts[1] . "\n<p>手書きの文</p>\n" . $parts[2];
check( ! EAWI_Splicer::plan( $bad_gap, $b1207, '20261207', $sep )['ok'], 'plan: 週と週の間に区切り以外があれば止める' );
check( ! EAWI_Splicer::plan( $parts[1] . $sep . $parts[0], $b1207, '20261207', $sep )['ok'], 'plan: 新しい順に並んでいなければ止める' );
$mention = $parts[0] . $sep . str_replace( '作成日：', '作成日：ea-weekly-20261207', $parts[1] );
check( ! EAWI_Splicer::plan( $mention, $b1207, '20261207', $sep )['ok'], 'plan: 追加する週の目印が本文のどこかにあれば止める' );
// 正規表現の処理のエラーは「週が無い」と扱わず止める
$long = '<div data-ea-report-meta="ea-weekly-20261130">a</div>' . $sep . '<div style="' . str_repeat( 'a', 20000 ) . '" data-ea-report-meta="ea-weekly-20261123">b</div>';
$old_limit = ini_get( 'pcre.backtrack_limit' );
$old_jit   = ini_get( 'pcre.jit' );
ini_set( 'pcre.backtrack_limit', '100' );
ini_set( 'pcre.jit', '0' );
$fl = EAWI_Splicer::find_blocks( $long );
ini_set( 'pcre.backtrack_limit', $old_limit );
ini_set( 'pcre.jit', $old_jit );
check( ! $fl['ok'], 'find_blocks: 正規表現の処理がエラーなら止める' );
check( EAWI_Splicer::find_blocks( $long )['ok'], 'find_blocks: 通常の設定では読める（前提確認）' );

// 16) 保存後の確認（check_structure）: 取り込んだ週以外が変わっていれば失敗
$pi    = EAWI_Splicer::plan( $nov, $b1207, '20261207', $sep );
$after = $pi['new_content'];
check( EAWI_Splicer::check_structure( $nov, $after, $pi['blocks_before'], 'insert', 0, 'ea-weekly-20261207', $sep )['ok'], 'check_structure: 計画どおりなら OK' );
$gap_changed = substr( $after, 0, strlen( $b1207 ) + strlen( $sep ) ) . str_replace( $parts[1] . $sep . $parts[2], $parts[1] . "\n<p>&nbsp;</p>\n" . $parts[2], substr( $after, strlen( $b1207 ) + strlen( $sep ) ) );
check( $gap_changed !== $after && ! EAWI_Splicer::check_structure( $nov, $gap_changed, $pi['blocks_before'], 'insert', 0, 'ea-weekly-20261207', $sep )['ok'], 'check_structure: ほかの週の間の区切りが変われば失敗' );
$sep_gone = $b1207 . $nov;
check( ! EAWI_Splicer::check_structure( $nov, $sep_gone, $pi['blocks_before'], 'insert', 0, 'ea-weekly-20261207', $sep )['ok'], 'check_structure: 追加した区切りが消えれば失敗' );
$inner = str_replace( '作成日：', '作成日： ', $b1207 ) . $sep . $nov;
check( EAWI_Splicer::check_structure( $nov, $inner, $pi['blocks_before'], 'insert', 0, 'ea-weekly-20261207', $sep )['ok'], 'check_structure: 取り込んだ週の中身だけが変わった場合は OK（警告扱い）' );
$pr  = EAWI_Splicer::plan( $nov, $new1123, '20261123', null );
$prg = str_replace( $parts[2] . $sep . $parts[3], $parts[2] . $sep . $sep . $parts[3], $pr['new_content'] );
check( ! EAWI_Splicer::check_structure( $nov, $prg, $pr['blocks_before'], 'replace', 1, 'ea-weekly-20261123', null )['ok'], 'check_structure: 差し替えでも、ほかの週の間が変われば失敗' );
check( true !== EAWI_Splicer::compare_untouched( $nov, str_replace( $parts[3] . $sep . $parts[4], $parts[3] . "\n\n" . $parts[4], $nov ), 'ea-weekly-20261207' ), 'compare_untouched: 週と週の間の違いも見つける' );

echo "pass=$pass fail=$fail\n";
exit( $fail ? 1 : 0 );
