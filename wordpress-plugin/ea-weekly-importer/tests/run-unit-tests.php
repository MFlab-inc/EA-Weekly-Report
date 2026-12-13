<?php
/**
 * EA週報取り込みプラグインの単体テスト（WordPress不要）。
 * 使い方: php tests/run-unit-tests.php [リポジトリのルート]
 * リポジトリの実際の週報HTML（output/）と台帳（data/ledger/）を材料にする。
 */
define( 'EAWI_STANDALONE', true );
require __DIR__ . '/../includes/class-eawi-splicer.php';
require __DIR__ . '/../includes/class-eawi-ledger.php';
require __DIR__ . '/../includes/class-eawi-auto-logic.php';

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
	'[gallery=1]', '[gallery&amp;]', '[gallery<br>]', "[gallery\x0B]", '[3dviewer]', '[my.code]', '[/gallery]',
	'<!-- wp:latest-posts /-->', '<!--more-->', '<!--nextpage-->', '<!-- wp:block {"ref":123} /-->', '<!-- 見出し -->',
	'<span style="background-image:image-set(\'https://x.example/p.png\' 1x)">t</span>', '<span style="background:-webkit-image-set(\'https://x\' 1x)">t</span>',
	'<span style="position:fixed;top:0">t</span>', '<span style="color:var(--x)">t</span>', '<span style="width:(1px)">t</span>',
	'<a href="https://ok.example/" rel="opener">x</a>', '<span id="wpadminbar">t</span>', '<span title="x">t</span>', '<span aria-label="x">t</span>',
	'JS&#84;', 'JS<span></span>T', '仮想&#36890;貨', "JS\0T", '<a href="https:/\\evil.example/">x</a>', '<a href="https:">x</a>',
);
foreach ( $bad_list as $bad ) {
	$h = '<div data-ea-report-meta="ea-weekly-20261207">' . $bad . '</div>';
	check( true !== EAWI_Splicer::safety_check( $h ), 'safety_check rejects: ' . json_encode( $bad, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE ) );
}
foreach ( array( '<p>ok</p><br>', '<span data-ea-x="1" class="a b" style="color:#fff;">t</span>', '<a href="https://example.com/x?y=1" target="_blank" rel="noopener">x</a>', '<!-- ▼ 見出し -->', '<br/>', '<span style="background:linear-gradient(135deg,rgba(0,0,0,0.1),#fff);transform:translateX(-50%);font-size:clamp(12px,2vw,14px);position:absolute">t</span>', '【注】 [ ] [&nbsp;]' ) as $good ) {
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

// 17) 台帳と週報HTMLの照合（イベントごと: 時刻・イベント名・重要度）
$L1207 = json_decode( file_get_contents( "$root/data/ledger/2026-12-07.json" ), true );
foreach ( array( array( 'datetime_jst', '2026-12-07T19:45:00+09:00', 'gb-official_speech-2026-12-07', '時刻' ), array( 'name_ja', '別の名前', 'gb-official_speech-2026-12-07', 'イベント名' ), array( 'importance', 1, 'jp-bond_auction-2026-12-08', '重要度' ) ) as $mut ) {
	$M = $L1207;
	foreach ( $M['events'] as &$ev ) {
		if ( $ev['event_id'] === $mut[2] ) {
			$ev[ $mut[0] ] = $mut[1];
		}
	}
	unset( $ev );
	$cm = EAWI_Ledger::cross_check( EAWI_Ledger::summarize( json_encode( $M ), '2026-12-07' ), $b1207 );
	check( ! $cm['ok'] && false !== strpos( $cm['error'], $mut[3] ), 'cross_check: イベントの' . $mut[3] . 'が食い違えば止める' );
}

// 18) 実際に公開された記事の形（reference/sample-report_20260808.html: 2週、CRLF、区切り "\r\n&nbsp;\r\n\r\n&nbsp;\r\n"、先頭に &nbsp; の行）
$real = file_get_contents( "$root/reference/sample-report_20260808.html" );
$rf   = EAWI_Splicer::find_blocks( $real );
check( $rf['ok'] && array( 'ea-weekly-20260810', 'ea-weekly-20260803' ) === array_map( function ( $b ) { return $b['id']; }, $rf['blocks'] ), '公開済みの記事: 2週を読み取れる' );
$rsep = EAWI_Splicer::learn_separator( $real );
check( "\r\n&nbsp;\r\n\r\n&nbsp;\r\n" === $rsep, '公開済みの記事: 区切りをそのまま読み取る（CRLF・&nbsp; 2行）' );
$rhead = substr( $real, 0, $rf['blocks'][0]['start'] );
$b0824 = block_of( $root, '20260824' );
$ri    = EAWI_Splicer::plan( $real, $b0824, '20260824', $rsep );
check( $ri['ok'] && 'insert' === $ri['action'] && 0 === $ri['position'] && $rhead . $b0824 . $rsep . substr( $real, strlen( $rhead ) ) === $ri['new_content'], '公開済みの記事: 先頭の &nbsp; の行の下に「週＋区切り」を追加し、ほかは1バイトも変えない' );
check( $ri['ok'] && $rsep === EAWI_Splicer::learn_separator( $ri['new_content'] ), '公開済みの記事: 追加の後も区切りは同じ形' );
$b0810 = block_of( $root, '20260810' );
$rr    = EAWI_Splicer::plan( $real, $b0810, '20260810', null );
$old0810 = substr( $real, $rf['blocks'][0]['start'], $rf['blocks'][0]['end'] - $rf['blocks'][0]['start'] );
check( $rr['ok'] && 'replace' === $rr['action'] && str_replace( $old0810, $b0810, $real ) === $rr['new_content'], '公開済みの記事: 古い形式の週を今の週報で差し替え（その週だけ）' );
$rn = EAWI_Splicer::plan( $real, $old0810, '20260810', null );
check( $rn['ok'] && 'noop' === $rn['action'], '公開済みの記事: 同じ内容なら変更なし' );

// 19) 週の終わりの読み違えの残り・目印の無い同じ週のコピー・区切りの無い週
$tail_bad = $parts[0] . $sep . str_replace( '作成日：', '<span class="x">作成日：</span></div>', $parts[1] );
$tb       = EAWI_Splicer::plan( $tail_bad, $b1207, '20261207', $sep );
check( ! $tb['ok'], '最後の週の後に余った </div> があれば止める' );
$div_self = $parts[0] . $sep . str_replace( '作成日：', '<div/>作成日：</div>', $parts[1] );
$ds       = EAWI_Splicer::plan( $div_self, $parts[1], '20261123', null );
check( $ds['ok'] && 'replace' === $ds['action'] && $parts[0] . $sep . $parts[1] === $ds['new_content'], '<div/> はブラウザと同じく開きタグとして数え、週の全体を差し替える（残りが出ない）' );
$copy_head = str_replace( 'data-ea-report-meta="ea-weekly-20261207"', '', $b1207 ) . $sep . $nov;
$ch        = EAWI_Splicer::plan( $copy_head, $b1207, '20261207', $sep );
check( ! $ch['ok'] && false !== strpos( $ch['error'], 'data-ea-target-start' ), '目印の無い同じ週のコピーが先頭にあれば、追加を止める' );
$wrapped_div = '<div class="entry-weeks">' . "\n" . $parts[0] . $sep . $parts[1] . "\n</div>";
$wd          = EAWI_Splicer::plan( $wrapped_div, $b1207, '20261207', $sep );
check( $wd['ok'] && 'insert' === $wd['action'], '週全体を囲む <div>…</div> がある記事でも追加できる' );
check( 'noop' === ( EAWI_Splicer::plan( $wrapped_div, $parts[0], '20261130', null )['action'] ?? '' ), '週全体を囲む <div>…</div> がある記事でも、同じ内容なら変更なし' );
check( ! EAWI_Splicer::plan( $wrapped_div . '</div>', $b1207, '20261207', $sep )['ok'], '囲みの </div> のほかに余った </div> があれば止める' );
$ng = EAWI_Splicer::plan( $parts[0] . "\n\n" . $parts[1], $b1207, '20261207', $sep );
check( ! $ng['ok'] && false !== strpos( $ng['error'], 'ありません' ), '週と週の間に区切りが無ければ「ありません」と知らせて止める' );

// 20) 自動取り込みの判断（EAWI_Auto_Logic）
function wp_json_encode_safe( $v ) {
	return json_encode( $v, JSON_UNESCAPED_UNICODE );
}
function jst( $s ) {
	return new DateTimeImmutable( $s, new DateTimeZone( 'Asia/Tokyo' ) );
}
$L = 'EAWI_Auto_Logic';
// 確認する時間帯: 土曜0:00〜月曜5:59（日本時間）
foreach ( array(
	'2026-12-11 23:59' => false, // 金
	'2026-12-12 00:00' => true,  // 土
	'2026-12-12 08:15' => true,
	'2026-12-13 23:59' => true,  // 日
	'2026-12-14 05:59' => true,  // 月
	'2026-12-14 06:00' => false,
	'2026-12-16 12:00' => false, // 水
) as $t => $want ) {
	check( $want === $L::in_window( jst( $t ) ), "in_window $t" );
}
check( $L::in_window( new DateTimeImmutable( '2026-12-11T15:00:00Z' ) ), 'in_window: UTCで渡しても日本時間で判断する（UTC 金15:00＝日本時間 土0:00）' );
check( ! $L::in_window( new DateTimeImmutable( '2026-12-11T14:59:59Z' ) ), 'in_window: UTC 金14:59:59＝日本時間 金23:59:59 は外' );
// 確認する週
foreach ( array(
	'2026-12-12 08:15' => '2026-12-14', // 土 → 2日後の月曜
	'2026-12-13 23:00' => '2026-12-14', // 日 → 翌日
	'2026-12-14 03:00' => '2026-12-14', // 月 → その日
	'2026-12-16 12:00' => '2026-12-14', // 水 → その週の月曜
	'2026-12-18 23:59' => '2026-12-14', // 金
	'2026-12-19 00:00' => '2026-12-21',
	'2026-12-26 08:15' => '2026-12-28', // 12/28週は12月号
	'2027-01-02 08:15' => '2027-01-04', // 年をまたぐ
	'2027-02-27 08:15' => '2027-03-01', // 月をまたぐ
) as $t => $want ) {
	check( $want === $L::target_week( jst( $t ) ), "target_week $t → $want" );
}
check( '2026-12-14' === $L::target_week( new DateTimeImmutable( '2026-12-11T15:00:00Z' ) ), 'target_week: UTCで渡しても日本時間の日付で決める' );
// 期限（日曜18時）
check( ! $L::deadline_passed( jst( '2026-12-20 17:59' ), '2026-12-21' ), 'deadline: 日曜17:59 はまだ' );
check( $L::deadline_passed( jst( '2026-12-20 18:00' ), '2026-12-21' ), 'deadline: 日曜18:00 から' );
check( $L::deadline_passed( jst( '2026-12-21 03:00' ), '2026-12-21' ), 'deadline: 月曜の朝も過ぎている' );
check( ! $L::deadline_passed( jst( '2026-12-19 09:00' ), '2026-12-21' ), 'deadline: 土曜はまだ' );

// 振り分け
$base = array( 'ok' => true, 'importable' => true, 'html_sha256' => 'H1', 'blocking' => array(), 'plan' => array( 'action' => 'insert' ) );
$c    = $L::classify( array( 'ok' => false, 'not_found' => true, 'error' => 'HTTP 404' ), 'import', null );
check( 'not_found' === $c['result'] && null === $c['key'] && ! $c['execute'], 'classify: 台帳が404 → まだ無い（知らせない）' );
$c = $L::classify( array( 'ok' => false, 'error' => '台帳と週報HTMLの掲載イベントが一致しません' ), 'import', null );
check( 'error' === $c['result'] && 0 === strpos( (string) $c['key'], 'error:' ) && ! $c['execute'], 'classify: 取得・照合のエラー' );
$c = $L::classify( array( 'ok' => true, 'importable' => false, 'html_sha256' => 'H1', 'blocking' => array( '台帳の判定が PUBLISH_READY ではありません（HOLD）。取り込みません' ) ), 'import', null );
check( 'blocked' === $c['result'] && ! $c['execute'] && false !== strpos( $c['message'], 'HOLD' ), 'classify: HOLD → 取り込まない' );
$c2 = $L::classify( array( 'ok' => true, 'importable' => false, 'html_sha256' => 'H1', 'blocking' => array( '別の理由' ) ), 'import', null );
check( $c['key'] !== $c2['key'], 'classify: 理由が違えば別の知らせ' );
$c = $L::classify( array( 'plan' => array( 'action' => 'noop' ) ) + $base, 'import', null );
check( 'noop' === $c['result'] && null === $c['key'] && ! $c['execute'], 'classify: 同じ内容 → 何もしない・知らせない' );
foreach ( array( 'insert', 'init', 'create' ) as $a ) {
	$c = $L::classify( array( 'plan' => array( 'action' => $a ) ) + $base, 'import', $L::GUARD_FRESH );
	check( 'imported' === $c['result'] && $c['execute'], "classify: {$a}・自動で取り込む → 取り込む" );
	$c = $L::classify( array( 'plan' => array( 'action' => $a ) ) + $base, 'notify', $L::GUARD_FRESH );
	check( 'would_import' === $c['result'] && ! $c['execute'] && null !== $c['key'], "classify: {$a}・お知らせだけ → 書き込まずに知らせる" );
	$c = $L::classify( array( 'plan' => array( 'action' => $a ) ) + $base, 'import', $L::GUARD_REMOVED );
	check( 'manual_needed' === $c['result'] && ! $c['execute'], "classify: {$a}・前回と同じ週報が記事から消されている → 入れ直さない" );
}
$c = $L::classify( array( 'plan' => array( 'action' => 'replace' ) ) + $base, 'import', $L::GUARD_PRISTINE );
check( 'imported' === $c['result'] && $c['execute'], 'classify: 差し替え・記事の中が前回のまま → 差し替える' );
$c = $L::classify( array( 'plan' => array( 'action' => 'replace' ) ) + $base, 'notify', $L::GUARD_PRISTINE );
check( 'would_import' === $c['result'] && ! $c['execute'], 'classify: 差し替え・お知らせだけ → 知らせるだけ' );
foreach ( array( $L::GUARD_CONFLICT, $L::GUARD_NO_RECORD ) as $g ) {
	$c = $L::classify( array( 'plan' => array( 'action' => 'replace' ) ) + $base, 'import', $g );
	check( 'manual_needed' === $c['result'] && ! $c['execute'] && null !== $c['key'], "classify: 差し替え・$g → 書き込まずに知らせる" );
}
$c = $L::classify( array( 'plan' => array( 'action' => 'replace' ) ) + $base, 'import', $L::GUARD_SAME_SOURCE );
check( 'kept_hand_edit' === $c['result'] && ! $c['execute'] && null === $c['key'], 'classify: 週報は前回のまま・記事の中だけ違う → そのまま（知らせない）' );
$c = $L::classify( array( 'plan' => array( 'action' => 'replace' ) ) + $base, 'import', null );
check( 'manual_needed' === $c['result'] && ! $c['execute'], 'classify: 差し替えで確認の結果が無ければ書き込まない' );
$c = $L::classify( array( 'plan' => array( 'action' => 'weird' ) ) + $base, 'import', null );
check( 'blocked' === $c['result'] && ! $c['execute'], 'classify: 想定外の処理 → 取り込まない' );

// 書き込む前の確認（前回の取り込みの記録との突き合わせ）
$rec = array( 'post_id' => 7, 'saved_sha' => 'S1', 'source_sha' => 'H0' );
check( $L::GUARD_NO_RECORD === $L::guard( 'replace', null, 'S1', 'H1', 7 ), 'guard: 記録なし' );
check( $L::GUARD_NO_RECORD === $L::guard( 'replace', $rec, 'S1', 'H1', 8 ), 'guard: 別の記事の記録' );
check( $L::GUARD_PRISTINE === $L::guard( 'replace', $rec, 'S1', 'H1', 7 ), 'guard: 記事の中が前回のまま・週報が新しい → 差し替えてよい' );
check( $L::GUARD_CONFLICT === $L::guard( 'replace', $rec, 'S2', 'H1', 7 ), 'guard: 記事の中が変わり・週報も新しい → 衝突' );
check( $L::GUARD_SAME_SOURCE === $L::guard( 'replace', $rec, 'S2', 'H0', 7 ), 'guard: 週報は前回のまま・記事の中だけ違う' );
check( $L::GUARD_SAME_SOURCE === $L::guard( 'replace', $rec, 'S1', 'H0', 7 ), 'guard: 週報は前回のままで記事も前回のまま（保存時に整えられた等）→ 取り込み直さない（繰り返し保存しない）' );
check( $L::GUARD_CONFLICT === $L::guard( 'replace', $rec, null, 'H1', 7 ), 'guard: 記事の中のこの週を読めない → 衝突扱い' );
check( $L::GUARD_FRESH === $L::guard( 'insert', null, null, 'H1', 7 ), 'guard: 追加・記録なし' );
check( $L::GUARD_REMOVED === $L::guard( 'insert', $rec, null, 'H1', 7 ), 'guard: 追加・この記事に前に取り込んだ週が無い → 消された（週報が作り直されていても入れ直さない）' );
check( $L::GUARD_REMOVED === $L::guard( 'insert', $rec, null, 'H0', 7 ), 'guard: 追加・前回と同じ週報 → 消された' );
check( $L::GUARD_FRESH === $L::guard( 'insert', $rec, null, 'H1', 8 ), 'guard: 追加・記録は別の記事のもの → 追加してよい' );
check( $L::GUARD_REMOVED === $L::guard( 'create', $rec, null, 'H0', 0 ), 'guard: 月号の作成・前に取り込んだ週の月号が無い → 作らない' );
check( $L::GUARD_REMOVED === $L::guard( 'create', $rec, null, 'H1', 0 ), 'guard: 月号の作成・週報が作り直されていても、前に取り込んだ週なら作らない' );
check( $L::GUARD_FRESH === $L::guard( 'create', null, null, 'H1', 0 ), 'guard: 月号の作成・記録なし → 作ってよい' );
$rec_h = array( 'post_id' => 7, 'saved_sha' => 'S2', 'source_sha' => 'H2', 'history' => array( 'S1' ) );
check( $L::GUARD_REVERTED === $L::guard( 'replace', $rec_h, 'S1', 'H2', 7 ), 'guard: 週報は前回のまま・記事の中が前に取り込んだ古い版 → 戻っている（知らせる）' );
check( $L::GUARD_SAME_SOURCE === $L::guard( 'replace', $rec_h, 'S9', 'H2', 7 ), 'guard: 週報は前回のまま・記事の中が手で直された（古い版ではない）→ そのまま' );
check( $L::GUARD_PRISTINE === $L::guard( 'replace', $rec_h, 'S2', 'H3', 7 ), 'guard: 記録に古い版があっても、記事の中が前回のままで週報が新しければ差し替えてよい' );
$c = $L::classify( array( 'plan' => array( 'action' => 'replace' ) ) + $base, 'import', $L::GUARD_REVERTED );
check( 'manual_needed' === $c['result'] && ! $c['execute'] && null !== $c['key'] && false !== strpos( $c['message'], '古い版' ), 'classify: 古い版に戻っている → 書き込まずに知らせる' );
check( null === $L::guard( 'noop', $rec, 'S1', 'H0', 7 ), 'guard: 書き込まない処理は null' );
$c = $L::classify( array( 'plan' => array( 'action' => 'create' ) ) + $base, 'import', $L::GUARD_TRASHED );
check( 'manual_needed' === $c['result'] && ! $c['execute'] && false !== strpos( $c['message'], 'ゴミ箱' ), 'classify: 月号がゴミ箱にある → 新しく作らない' );
$c = $L::classify( array( 'ok' => false, 'error' => 'Operation timed out after 20001 milliseconds', 'code' => 'ledger_network' ), 'import', null );
$c2 = $L::classify( array( 'ok' => false, 'error' => 'Operation timed out after 20004 milliseconds', 'code' => 'ledger_network' ), 'import', null );
check( 'error:ledger_network' === $c['key'] && $c['key'] === $c2['key'], 'classify: 同じ種類のエラーは、文面の数字が違っても同じエラーとして数える' );

// 知らせるかどうか（同じ知らせは1回、エラーは2回続いたら）
$imp = $L::classify( array( 'plan' => array( 'action' => 'insert' ) ) + $base, 'import', $L::GUARD_FRESH );
check( $L::should_notify( $imp, array() ), 'should_notify: 初めて → 知らせる' );
$ws = $L::mark_notified( array(), $imp['key'] );
check( ! $L::should_notify( $imp, $ws ), 'should_notify: 同じ知らせは2回送らない' );
$imp2 = $L::classify( array( 'plan' => array( 'action' => 'replace' ), 'html_sha256' => 'H2' ) + $base, 'import', $L::GUARD_PRISTINE );
check( $L::should_notify( $imp2, $ws ), 'should_notify: 作り直された週報の取り込みは別に知らせる' );
$err = $L::classify( array( 'ok' => false, 'error' => 'E1' ), 'import', null );
$ws  = $L::update_week_state( array(), $err, 100 );
check( ! $L::should_notify( $err, $ws ), 'should_notify: エラー1回目は知らせない（配信の切り替わり中の一時的な食い違い）' );
$ws = $L::update_week_state( $ws, $err, 200 );
check( $L::should_notify( $err, $ws ), 'should_notify: 同じエラーが2回続いたら知らせる' );
$ws = $L::mark_notified( $ws, $err['key'] );
$ws = $L::update_week_state( $ws, $err, 300 );
check( ! $L::should_notify( $err, $ws ), 'should_notify: 知らせたエラーは繰り返さない' );
$err2 = $L::classify( array( 'ok' => false, 'error' => 'E2' ), 'import', null );
$ws2  = $L::update_week_state( $L::update_week_state( array(), $err, 1 ), $err2, 2 );
check( 1 === $ws2['error_count'] && ! $L::should_notify( $err2, $ws2 ), 'update_week_state: 違うエラーなら数え直す' );
$ws3 = $L::update_week_state( $ws2, $imp, 3 );
check( ! isset( $ws3['error_count'] ) && 3 === $ws3['ok_at'] && 'imported' === $ws3['last_result'], 'update_week_state: 取り込めたらエラーの回数を消す' );
check( ! $L::should_notify( $L::classify( array( 'ok' => false, 'not_found' => true ), 'import', null ), array() ), 'should_notify: まだ無い週は知らせない' );

// 期限の知らせ（記事に入っているかは記事そのもので判断する）
$ws0 = array();
check( ! $L::deadline_alert_due( jst( '2026-12-20 17:00' ), '2026-12-21', $ws0, false ), 'deadline_alert_due: 期限前は知らせない' );
check( $L::deadline_alert_due( jst( '2026-12-20 18:05' ), '2026-12-21', $ws0, false ), 'deadline_alert_due: 期限後も記事に入っていない → 知らせる' );
check( ! $L::deadline_alert_due( jst( '2026-12-20 18:05' ), '2026-12-21', $ws0, true ), 'deadline_alert_due: 記事に入っていれば（最後の確認がエラーでも）知らせない' );
check( ! $L::deadline_alert_due( jst( '2026-12-20 19:05' ), '2026-12-21', $L::mark_notified( $ws0, 'deadline' ), false ), 'deadline_alert_due: 1週に1回だけ' );
check( $L::deadline_alert_due( jst( '2026-12-21 07:00' ), '2026-12-21', $ws0, false ), 'deadline_alert_due: 月曜の朝（時間帯の外）でも、まだ知らせていなければ知らせる' );

// 変わったイベント（作り直された週報の差し替えのメール）
$old = array( 'a' => array( 'importance' => 3, 'time' => '22:30', 'name' => 'CPI' ), 'b' => array( 'importance' => 2, 'time' => '10:00', 'name' => 'PMI' ), 'c' => array( 'importance' => 3, 'time' => null, 'name' => '総裁発言' ) );
$new = array( 'a' => array( 'importance' => 3, 'time' => '22:30', 'name' => 'CPI' ), 'b' => array( 'importance' => 2, 'time' => '10:30', 'name' => 'PMI' ), 'd' => array( 'importance' => 3, 'time' => '04:35', 'name' => 'マックレムBOC総裁の発言' ) );
$d   = $L::diff_events( $old, $new );
check( array( 'マックレムBOC総裁の発言（04:35・★★★）' ) === $d['added'] && array( '総裁発言（時刻未定・★★★）' ) === $d['removed'] && array( 'PMI（10:00） → PMI（10:30）' ) === $d['changed'], 'diff_events: 追加・削除・変更（時刻）を名前と時刻で出す', wp_json_encode_safe( $d ) );
$d = $L::diff_events( $old, $old );
check( ! $d['added'] && ! $d['removed'] && ! $d['changed'], 'diff_events: 変わらなければ空' );
$ed = $L::classify( array( 'ok' => false, 'error' => '台帳を読み取れません', 'code' => 'ledger_parse' ), 'import', null );
check( 'blocked' === $ed['result'] && $L::should_notify( $ed, array() ), 'classify: 内容そのものの問題（台帳が読めない等）は2回続くのを待たずに知らせる' );
$c = $L::classify( array( 'plan' => array( 'action' => 'create' ) ) + $base, 'import', $L::GUARD_LOOKALIKE );
check( 'manual_needed' === $c['result'] && ! $c['execute'] && false !== strpos( $c['message'], '同じタイトル' ), 'classify: 同じタイトルの月号らしき記事がある → 新しく作らない' );

// 実行の後
$ok = $L::after_execute( array( 'ok' => true, 'action' => 'insert', 'post_id' => 1 ), $imp, '100' );
check( 'imported' === $ok['result'] && $imp['key'] . ':100' === $ok['key'], 'after_execute: 成功 → 取り込みました（書き込みごとの目印）' );
$ok2 = $L::after_execute( array( 'ok' => true, 'action' => 'insert', 'post_id' => 1 ), $imp, '200' );
check( $L::should_notify( $ok2, $L::mark_notified( array(), $ok['key'] ) ), 'after_execute: 同じ内容をもう一度書き込んだときも知らせる（作り直し→戻し→作り直し）' );
$failed_r = $L::after_execute( array( 'ok' => false, 'error' => '確認した取り込み内容を再現できませんでした' ), $imp, '100' );
check( 'error' === $failed_r['result'] && 0 === strpos( (string) $failed_r['key'], 'error:execute:' ), 'after_execute: 書き込む前に止まった → エラー（次の確認でやり直し、続いたら知らせる）' );
$failed_w = $L::after_execute( array( 'ok' => false, 'error' => '保存後に、取り込んだ週以外の部分が変わっていました', 'written' => true, 'restored' => true ), $imp, '100' );
check( 'failed' === $failed_w['result'] && 0 === strpos( (string) $failed_w['key'], 'failed:' ) && $L::should_notify( $failed_w, array() ), 'after_execute: 書き込んだ後に問題 → 止めました（すぐ知らせる）' );
$failed_w2 = $L::after_execute( array( 'ok' => false, 'error' => '保存後に、取り込んだ週以外の部分が変わっていました', 'written' => true, 'restored' => true ), $imp, '200' );
check( $L::should_notify( $failed_w2, $L::mark_notified( array(), $failed_w['key'] ) ), 'after_execute: 同じ失敗がもう一度起きても、そのたびに知らせる' );
$nop = $L::after_execute( array( 'ok' => true, 'action' => 'noop', 'post_id' => 1 ), $imp, '100' );
check( 'noop' === $nop['result'] && null === $nop['key'], 'after_execute: 実行時に同じ内容 → 変更なし（知らせない）' );

// 記録・週の整理
$log = array();
$log = $L::append_log( $log, array( 'week' => '2026-12-21', 'result' => 'not_found', 'message' => 'm', 'time' => 1 ) );
$log = $L::append_log( $log, array( 'week' => '2026-12-21', 'result' => 'not_found', 'message' => 'm', 'time' => 2 ) );
check( 1 === count( $log ) && 2 === $log[0]['count'] && 2 === $log[0]['time'], 'append_log: 同じ結果が続けば1行にまとめる' );
$log = $L::append_log( $log, array( 'week' => '2026-12-21', 'result' => 'imported', 'message' => 'x', 'time' => 3, 'notified' => true ) );
$log = $L::append_log( $log, array( 'week' => '2026-12-21', 'result' => 'imported', 'message' => 'x', 'time' => 4, 'notified' => true ) );
check( 3 === count( $log ) && 'imported' === $log[0]['result'], 'append_log: 知らせた行はまとめない' );
$many = array();
for ( $i = 0; $i < 60; $i++ ) {
	$many = $L::append_log( $many, array( 'week' => 'w' . $i, 'result' => 'r', 'message' => 'm', 'time' => $i ), 50 );
}
check( 50 === count( $many ) && 'w59' === $many[0]['week'], 'append_log: 最大50件・新しい順' );
$pr = $L::prune_weeks( array( '2026-11-30' => 1, '2026-12-21' => 2, '2026-12-07' => 3, '2026-12-14' => 4 ), 2 );
check( array( '2026-12-21', '2026-12-14' ) === array_keys( $pr ), 'prune_weeks: 新しい週から残す' );

echo "pass=$pass fail=$fail\n";
exit( $fail ? 1 : 0 );
