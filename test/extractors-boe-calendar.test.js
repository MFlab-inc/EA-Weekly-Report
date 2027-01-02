'use strict';
// BOE事前公表カレンダー抽出（scripts/checkers/extractors/boe-calendar.js、しょうさん指示
// 2026-09-26）のテスト。fixtureはBOE公式イベントページ（https://www.bankofengland.co.uk/
// events/upcoming-events）の実測構造（2026-09-26、live fetch）をそのまま収録している
// （<title>の宣言ウィンドウ・2週分の全予定・<br /><br />同居行・装飾<p><span>見出し・
// 時刻併記で曖昧な行を含む）。
const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const {
  extractBoeCalendar,
  parseDeclaredWindow,
  parseBoeCalendarTime,
  buildWindowDates,
} = require('../scripts/checkers/extractors/boe-calendar');
const { resolveOfficialBySurname } = require('../scripts/lib/naming');

const fx = () => readFileSync(join(__dirname, 'fixtures', 'official-sources', 'gb_boe_calendar', 'upcoming-events.html'), 'utf8');
const officials = JSON.parse(readFileSync(join(__dirname, '..', 'config', 'officials.json'), 'utf8')).officials;

test('extractBoeCalendar: 2週間分（w/b 9/28・10/5）の全予定（実測14件）から曖昧な時刻併記の1件を除いた13件を抽出する（タイムゾーン表記が無い項目も時刻未確定として件数には含まれる）', () => {
  const r = extractBoeCalendar(fx(), { targetWeek: { targetWeekStart: '2026-09-28' } });
  assert.equal(r.ok, true);
  // 実測14件のうち、Sasha Millsの10/7分（"Speech at 9.40am, Panel at 10am"で時刻が一意に
  // 決まらない）は掲載しない設計のため13件
  assert.equal(r.items.length, 13);
});

// 2026-10-11追記（しょうさん指摘で3段階判定に修正）: このfixture（2026-09-26実測）の項目は
// いずれもタイムゾーン表記こそ無いが、説明文に「London」「Bank of England」等の英国内の
// 手がかりがあるため、ルール2（英国内と判断できる→Europe/London確定）に当たり時刻確定になる
test('extractBoeCalendar: 通常の<h3>見出し配下の1件（ダブス・ラムズデン理事、9/28 11am）は説明文に「Bank of England, London」とあるため時刻確定として抽出する', () => {
  const r = extractBoeCalendar(fx(), { targetWeek: { targetWeekStart: '2026-09-28' } });
  const ramsden = r.items.find((i) => i.speakerLastName === 'Dave Ramsden');
  assert.ok(ramsden, JSON.stringify(r.items));
  assert.equal(ramsden.date, '2026-09-28');
  assert.equal(ramsden.localTime, '11:00');
  assert.equal(ramsden.timeAmbiguous, undefined);
});

test('extractBoeCalendar: 装飾<p><span>形式の日付見出し（Tuesday 29 September、<h3>ではない）配下の予定も正しい日付に紐づける（Catherine L Mannの説明文にはLondon等の手がかりが無いため時刻未確定）', () => {
  const r = extractBoeCalendar(fx(), { targetWeek: { targetWeekStart: '2026-09-28' } });
  const mann = r.items.find((i) => i.speakerLastName === 'Catherine L Mann' && i.ambiguousTimeRaw === '4pm');
  assert.ok(mann, JSON.stringify(r.items));
  assert.equal(mann.date, '2026-09-29');
  assert.equal(mann.localTime, null);
  assert.equal(mann.timeAmbiguous, true);
});

test('extractBoeCalendar: 1つの<p>に<br /><br />で同居する2人分（Catherine L Mann・Alan Taylor）を別々の予定として抽出する（Alan Taylorの説明文は「NIESR...London」のため時刻確定）', () => {
  const r = extractBoeCalendar(fx(), { targetWeek: { targetWeekStart: '2026-09-28' } });
  const taylor = r.items.find((i) => i.speakerLastName === 'Alan Taylor');
  assert.ok(taylor, JSON.stringify(r.items));
  assert.equal(taylor.date, '2026-09-29');
  assert.equal(taylor.localTime, '16:30');
  assert.equal(taylor.timeAmbiguous, undefined);
});

test('extractBoeCalendar: 説明文後半の無関係な時刻表記（"text to be released on Thursday 1 October at 10am"の10am）を誤って拾わず、最初の括弧内の時刻（11.25am）のみを採用する（説明文に「ISDA...London」とあるため時刻確定）', () => {
  const r = extractBoeCalendar(fx(), { targetWeek: { targetWeekStart: '2026-09-28' } });
  const benjamin = r.items.find((i) => i.speakerLastName === 'Nathanael Benjamin');
  assert.ok(benjamin, JSON.stringify(r.items));
  assert.equal(benjamin.date, '2026-09-30');
  assert.equal(benjamin.localTime, '11:25'); // 後半の無関係な"10am"ではなく最初の括弧内の時刻
  assert.equal(benjamin.timeAmbiguous, undefined);
});

// 2026-10-11新設: ルール2（タイムゾーン明記は無いが説明文に英国内の手がかりがある）を
// 明示的に検証する合成テスト
test('extractBoeCalendar: タイムゾーン表記は無いが説明文に「London」とあれば英国時間として確定する（ルール2）', () => {
  const html = [
    '<title>Upcoming events - w/b 12 October 2026 and 19 October 2026</title>',
    '<div class="page-content">',
    '<h3>Tuesday 20 October</h3>',
    '<p>Megan Greene: <a href="/speech">Speech at LSE Economics Society, London</a> (6pm)</p>',
    '</div>',
    '<h2>Upcoming key publications</h2>',
  ].join('\n');
  const r = extractBoeCalendar(html, { targetWeek: { targetWeekStart: '2026-10-19' } });
  assert.equal(r.ok, true);
  const greene = r.items.find((i) => i.speakerLastName === 'Megan Greene');
  assert.ok(greene, JSON.stringify(r.items));
  assert.equal(greene.localTime, '18:00');
  assert.equal(greene.timeAmbiguous, undefined);
});

// 2026-10-11新設: タイムゾーン表記も英国内の手がかりも無い海外会場（本文に地名はあるが
// 英国外）はルール3（時刻未確定）になることを明示的に検証する
test('extractBoeCalendar: タイムゾーン表記が無く、説明文の地名も英国外（Bangkok等）の場合は時刻未確定にする（ルール3）', () => {
  const html = [
    '<title>Upcoming events - w/b 12 October 2026 and 19 October 2026</title>',
    '<div class="page-content">',
    '<h3>Monday 12 October</h3>',
    '<p>Someone Else: <a href="/speech">Panel at IMF meetings, Bangkok</a> (3pm)</p>',
    '</div>',
    '<h2>Upcoming key publications</h2>',
  ].join('\n');
  const r = extractBoeCalendar(html, { targetWeek: { targetWeekStart: '2026-10-12' } });
  assert.equal(r.ok, true);
  const item = r.items.find((i) => i.speakerLastName === 'Someone Else');
  assert.ok(item, JSON.stringify(r.items));
  assert.equal(item.localTime, null);
  assert.equal(item.timeAmbiguous, true);
  assert.equal(item.ambiguousTimeRaw, '3pm');
});

// 2026-10-11新設（しょうさん指摘フォローアップ）: 地名ではなく「Bank of England」等のBOE
// 関連語のみを根拠に英国時間と判定した場合は、情報用WARN向けのフラグ(ukHintInstitutionalOnly)
// を立てる。地名（London）も併記されている場合は立てない（Dave Ramsdenの実例と同型）
test('extractBoeCalendar: 地名が無く「Bank of England」のみが根拠の場合はukHintInstitutionalOnly:trueを立てる', () => {
  const html = [
    '<title>Upcoming events - w/b 12 October 2026 and 19 October 2026</title>',
    '<div class="page-content">',
    '<h3>Monday 12 October</h3>',
    '<p>Someone Else: <a href="/speech">Speech co-hosted with the Bank of England</a> (3pm)</p>',
    '</div>',
    '<h2>Upcoming key publications</h2>',
  ].join('\n');
  const r = extractBoeCalendar(html, { targetWeek: { targetWeekStart: '2026-10-12' } });
  assert.equal(r.ok, true);
  const item = r.items.find((i) => i.speakerLastName === 'Someone Else');
  assert.ok(item, JSON.stringify(r.items));
  assert.equal(item.localTime, '15:00');
  assert.equal(item.timeAmbiguous, undefined);
  assert.equal(item.ukHintInstitutionalOnly, true);
});

test('extractBoeCalendar: 「Bank of England」と地名（London）が両方ある場合はukHintInstitutionalOnlyを立てない（Dave Ramsdenの実例と同型）', () => {
  const r = extractBoeCalendar(fx(), { targetWeek: { targetWeekStart: '2026-09-28' } });
  const ramsden = r.items.find((i) => i.speakerLastName === 'Dave Ramsden');
  assert.ok(ramsden, JSON.stringify(r.items));
  assert.equal(ramsden.ukHintInstitutionalOnly, undefined);
});

// 2026-10-10追加（しょうさん指摘: BOEの予定ページで、海外会場での発言にBST等のタイムゾーンを
// 明記する運用が確認できた一方、明記が無い項目はロンドン時間として推測変換されていた）
test('extractBoeCalendar: 括弧内に「BST」の明記がある項目は時刻確定として扱う（バンコクIMF年次総会関連の実例と同型）', () => {
  const html = [
    '<title>Upcoming events - w/b 12 October 2026 and 19 October 2026</title>',
    '<div class="page-content">',
    '<h3>Monday 12 October</h3>',
    '<p>Sarah Breeden: <a href="/speech">Panel on tokenization</a> (10.30am BST)</p>',
    '<p>Catherine L Mann: <a href="/speech">Panellist at the 68th NABE Annual Meeting</a>, (1.50pm)</p>',
    '</div>',
    '<h2>Upcoming key publications</h2>',
  ].join('\n');
  const r = extractBoeCalendar(html, { targetWeek: { targetWeekStart: '2026-10-12' } });
  assert.equal(r.ok, true);

  const breeden = r.items.find((i) => i.speakerLastName === 'Sarah Breeden');
  assert.ok(breeden, JSON.stringify(r.items));
  assert.equal(breeden.localTime, '10:30');
  assert.equal(breeden.timeAmbiguous, undefined);

  // Catherine L Mann（NABE年次総会＝米クリーブランド）はBST等の明記が無いため時刻未確定
  const mann = r.items.find((i) => i.speakerLastName === 'Catherine L Mann');
  assert.ok(mann, JSON.stringify(r.items));
  assert.equal(mann.localTime, null);
  assert.equal(mann.timeAmbiguous, true);
  assert.equal(mann.ambiguousTimeRaw, '1.50pm');
});

test('extractBoeCalendar: 括弧内の「GMT」の明記も時刻確定として扱う（冬時間の場合の表記想定）', () => {
  const html = [
    '<title>Upcoming events - w/b 12 October 2026 and 19 October 2026</title>',
    '<div class="page-content">',
    '<h3>Monday 12 October</h3>',
    '<p>Huw Pill: <a href="/speech">Citi Roundtable at IMF</a> (7am GMT)</p>',
    '</div>',
    '<h2>Upcoming key publications</h2>',
  ].join('\n');
  const r = extractBoeCalendar(html, { targetWeek: { targetWeekStart: '2026-10-12' } });
  assert.equal(r.ok, true);
  const pill = r.items.find((i) => i.speakerLastName === 'Huw Pill');
  assert.ok(pill, JSON.stringify(r.items));
  assert.equal(pill.localTime, '07:00');
  assert.equal(pill.timeAmbiguous, undefined);
});

test('extractBoeCalendar: 1件の予定に時刻が2つ併記され一意に決まらない行（Sasha Mills「Speech at 9.40am, Panel at 10am」）は推測で補わず掲載しない', () => {
  const r = extractBoeCalendar(fx(), { targetWeek: { targetWeekStart: '2026-09-28' } });
  const oct7 = r.items.filter((i) => i.date === '2026-10-07');
  assert.deepEqual(oct7, []);
});

test('extractBoeCalendar: 話者名を伴わない告知行（Financial Policy Committee Recordへのリンクのみ）は掲載対象外', () => {
  const r = extractBoeCalendar(fx(), { targetWeek: { targetWeekStart: '2026-09-28' } });
  assert.ok(!r.items.some((i) => /Financial Policy Committee Record/.test(i.title)));
});

test('extractBoeCalendar: BOE以外の登壇者（Phil Evans、ISDAフォーラムの同日パネリスト）も機械的に抽出する（是非の判定はbuild-ledger.js側の既存フォールバックに委ねる設計。説明文に「ISDA...London」とあるため時刻確定）', () => {
  const r = extractBoeCalendar(fx(), { targetWeek: { targetWeekStart: '2026-09-28' } });
  const evans = r.items.find((i) => i.speakerLastName === 'Phil Evans');
  assert.ok(evans, JSON.stringify(r.items));
  assert.equal(evans.date, '2026-09-30');
  assert.equal(evans.localTime, '14:50');
  assert.equal(evans.timeAmbiguous, undefined);
});

test('extractBoeCalendar: 対象週（targetWeek.targetWeekStart）が2週目（10/5）でも正しく抽出できる', () => {
  const r = extractBoeCalendar(fx(), { targetWeek: { targetWeekStart: '2026-10-05' } });
  assert.equal(r.ok, true);
  assert.ok(r.items.some((i) => i.speakerLastName === 'Manuel Sales' && i.date === '2026-10-05'));
  assert.ok(r.items.some((i) => i.speakerLastName === 'Clare Lombardelli' && i.date === '2026-10-08'));
});

test('extractBoeCalendar: 対象週がページの表示ウィンドウ（今週+翌週）に含まれない場合は構造的失敗として扱う（前提が崩れたときに気づける仕組み）', () => {
  const r = extractBoeCalendar(fx(), { targetWeek: { targetWeekStart: '2026-10-12' } });
  assert.equal(r.ok, false);
  assert.match(r.reason, /宣言された表示期間.*対象週.*月〜金を全て含んでいない/);
});

// しょうさん指示（2026-09-27）: このページは通常必ず何らかの予定が掲載されているため、
// HTTP取得は成功したが話者行を1件も抽出できない場合は構造的失敗として扱う（サイト構造変化を
// 見逃さないため）。曜日見出しは見つかるが、話者行のパターン（{フルネーム}: {説明}({時刻})）
// 自体が変わり1件もマッチしないケースを再現する
test('extractBoeCalendar: 曜日見出しは見つかるが話者行が1件も抽出できない場合は構造的失敗を返す（HTTP取得成功でも0件は失敗扱い）', () => {
  const html = [
    '<title>Upcoming events - w/b 28 September 2026 and 5 October 2026</title>',
    '<div class="page-content">',
    '<h3>Monday 28 September</h3>',
    '<p>Some unrelated announcement with no speaker colon pattern at all</p>',
    '</div>',
    '<h2>Upcoming key publications</h2>',
  ].join('\n');
  const r = extractBoeCalendar(html);
  assert.equal(r.ok, false);
  assert.match(r.reason, /話者行を1件も抽出できなかった/);
});

test('extractBoeCalendar: <title>から表示ウィンドウを読み取れない入力は構造的失敗を返す', () => {
  const r = extractBoeCalendar('<html><title>no window here</title><div class="page-content"></div><h2>Upcoming key publications</h2></html>');
  assert.equal(r.ok, false);
  assert.match(r.reason, /表示ウィンドウ/);
});

test('extractBoeCalendar: イベント一覧の開始/終了マーカーが見つからない入力は構造的失敗を返す', () => {
  const r = extractBoeCalendar('<title>Upcoming events - w/b 28 September 2026 and 5 October 2026</title>');
  assert.equal(r.ok, false);
  assert.match(r.reason, /開始\/終了マーカー/);
});

test('extractBoeCalendar: 曜日見出しが1件も無い入力は構造的失敗を返す', () => {
  const html = '<title>Upcoming events - w/b 28 September 2026 and 5 October 2026</title><div class="page-content"><p>Andrew Bailey: Speech (9am)</p></div><h2>Upcoming key publications</h2>';
  const r = extractBoeCalendar(html);
  assert.equal(r.ok, false);
  assert.match(r.reason, /曜日見出し/);
});

test('parseDeclaredWindow: <title>のw/b表記から2つの週の月曜日を読み取る', () => {
  const html = '<title>Upcoming events - w/b 28 September 2026 and 5 October 2026 | Bank of England</title>';
  assert.deepEqual(parseDeclaredWindow(html), { monday1: '2026-09-28', monday2: '2026-10-05' });
});

// 2026-11-07追記（11/9週パイプライン失敗対応・実測で発覚）: 表示中の2週が同じ年に収まる場合、
// 1つ目の日付の年が省略される短縮形（実測: "w/b 9 November and 16 November 2026"）をBOEが
// 使うことを確認した。1つ目の年は2つ目の年を流用して解決する
test('parseDeclaredWindow: 1つ目の日付の年が省略された短縮形（表示中の2週が同じ年）でも2つ目の年を流用して読み取る', () => {
  const html = '<title>Upcoming events - w/b 9 November and 16 November 2026 | Bank of England</title>';
  assert.deepEqual(parseDeclaredWindow(html), { monday1: '2026-11-09', monday2: '2026-11-16' });
});

// 2027-01-02追記（1/4週パイプライン失敗対応、Issue #92）: 年末年始は3週分を1ページに表示し、<title>の日付も3つ並ぶ
const win = (s) => parseDeclaredWindow(`<title>Upcoming events - w/b ${s} | Bank of England</title>`);

test('parseDeclaredWindow: 日付が3つ以上並ぶ表記は、最初の週と最後の週を返す（途中の省略された年も補う）', () => {
  assert.deepEqual(win('28 December 2026, 4 January and 11 January 2027'), { monday1: '2026-12-28', monday2: '2027-01-11' });
  assert.deepEqual(win('14 December, 21 December, 28 December 2026 and 4 January 2027'), { monday1: '2026-12-14', monday2: '2027-01-04' });
  assert.deepEqual(win('14 December, 21 December, and 28 December 2026'), { monday1: '2026-12-14', monday2: '2026-12-28' });
});

test('parseDeclaredWindow: 年をまたぐのに1つ目の年が省略された場合は、前の年とみなす', () => {
  assert.deepEqual(win('28 December and 4 January 2027'), { monday1: '2026-12-28', monday2: '2027-01-04' });
});

test('parseDeclaredWindow: 土曜始まり・9日間隔の表記（10/17実測）は従来どおり読み取れる', () => {
  assert.deepEqual(win('17 October 2026 and 26 October 2026'), { monday1: '2026-10-17', monday2: '2026-10-26' });
});

test('parseDeclaredWindow: 推測で補えない表記はnull（構造変化の疑いのまま）', () => {
  assert.equal(win('28 December 2026'), null); // 日付が1つだけ
  assert.equal(win('28 December and 4 January'), null); // 最後の日付に年が無い
  assert.equal(win('16 November and 9 November 2026'), null); // 並び順が逆（1年前とは解釈しない）
  assert.equal(win('11 January 2027 and 4 January 2027'), null);
  assert.equal(win('28 Decembre and 4 January 2027'), null); // 読めない月名
});

test('extractBoeCalendar: 3週分のページ（2027-01-02実測）で、1/4週は予定なし・1/11週はブリーデン副総裁の1件になる', () => {
  const html = readFileSync(join(__dirname, 'fixtures', 'official-sources', 'gb_boe_calendar', 'upcoming-events-20270102-three-weeks.html'), 'utf8');
  for (const targetWeekStart of ['2026-12-28', '2027-01-04', '2027-01-11']) {
    const r = extractBoeCalendar(html, { targetWeek: { targetWeekStart } });
    assert.equal(r.ok, true, r.reason);
    assert.deepEqual(r.items.map((i) => [i.date, i.localTime, i.speakerLastName]), [['2027-01-11', '13:00', 'Sarah Breeden']]);
  }
  // 表示期間（〜1/17）の外の週は、従来どおり失敗として気づけるようにする
  assert.equal(extractBoeCalendar(html, { targetWeek: { targetWeekStart: '2027-01-18' } }).ok, false);
});

test('extractBoeCalendar: 1つ目の日付の年が省略された短縮形のタイトルでも正しく対象週を判定し抽出できる', () => {
  const html = [
    '<title>Upcoming events - w/b 9 November and 16 November 2026</title>',
    '<div class="page-content">',
    '<h3>Monday 9 November</h3>',
    '<p>Andrew Bailey: <a href="/speech">Speech at Bank of England, London</a> (9am)</p>',
    '</div>',
    '<h2>Upcoming key publications</h2>',
  ].join('\n');
  const r = extractBoeCalendar(html, { targetWeek: { targetWeekStart: '2026-11-09' } });
  assert.equal(r.ok, true);
  const bailey = r.items.find((i) => i.speakerLastName === 'Andrew Bailey');
  assert.ok(bailey, JSON.stringify(r.items));
  assert.equal(bailey.date, '2026-11-09');
  assert.equal(bailey.localTime, '09:00');
});

// 2026-11-14追加（しょうさん指摘、11/16週の実インシデント回帰テスト）: 土曜取得時、表示
// ウィンドウ（w/b 16 November and 23 November）の開始日（月曜1）より2日前の土曜見出し
// 「Saturday 14 November」が本文冒頭に残っていた実例を再現する。この見出し配下の予定
// （Megan Greeneの11am）は読み飛ばされ情報WARNになるが、ソース全体は失敗せず、
// 後続の本来の対象週内の見出し・予定は正しく抽出できることを確認する
test('extractBoeCalendar: 表示ウィンドウ開始日より前（直前の土日）の見出しは読み飛ばして情報WARNにし、後続の対象週内の予定は正しく抽出する（11/16週の実インシデント回帰テスト）', () => {
  const html = [
    '<title>Upcoming events - w/b 16 November and 23 November 2026</title>',
    '<div class="page-content">',
    '<h2>14 to 20 November</h2>',
    '<h3>Saturday 14 November</h3>',
    '<p>Megan Greene: <a href="/speech">Opening remarks at the CER Ditchley economics conference, Oxfordshire</a> (11am).</p>',
    '<h3>Wednesday 18 November</h3>',
    '<p>Andrew Bailey: <a href="/speech">Speech at the Annual Institute of Economic Development Conference, London</a> (3pm).</p>',
    '</div>',
    '<h2>Upcoming key publications</h2>',
  ].join('\n');
  const r = extractBoeCalendar(html, { targetWeek: { targetWeekStart: '2026-11-16' } });
  assert.equal(r.ok, true);
  assert.equal(r.items.length, 1);
  assert.ok(!r.items.some((i) => i.speakerLastName === 'Megan Greene'), '表示ウィンドウより前の見出し配下の予定は含まれないはず');
  const bailey = r.items.find((i) => i.speakerLastName === 'Andrew Bailey');
  assert.ok(bailey, JSON.stringify(r.items));
  assert.equal(bailey.date, '2026-11-18');
  assert.equal(r.warnings.length, 1);
  assert.match(r.warnings[0], /Saturday 14 November.*表示ウィンドウ.*より前/);
});

// 表示ウィンドウより3日以上前（読み飛ばし対象のLOOKBACK_DAYS=2日を超える）見出しは、
// 従来どおり構造的失敗のままであることを確認する（読み飛ばし範囲を広げすぎないための回帰防止）
test('extractBoeCalendar: 表示ウィンドウより3日以上前の見出しは読み飛ばし対象にせず、従来どおり構造的失敗のままにする', () => {
  const html = [
    '<title>Upcoming events - w/b 16 November and 23 November 2026</title>',
    '<div class="page-content">',
    '<h3>Friday 13 November</h3>',
    '<p>Megan Greene: <a href="/speech">Some speech</a> (11am).</p>',
    '</div>',
    '<h2>Upcoming key publications</h2>',
  ].join('\n');
  const r = extractBoeCalendar(html, { targetWeek: { targetWeekStart: '2026-11-16' } });
  assert.equal(r.ok, false);
  assert.match(r.reason, /表示ウィンドウ.*内の日付と対応しない/);
});

// 表示ウィンドウより後（2週目の終わりより先）の見出しは従来どおり構造的失敗のままであることを確認する
test('extractBoeCalendar: 表示ウィンドウより後の見出しは従来どおり構造的失敗のままにする', () => {
  const html = [
    '<title>Upcoming events - w/b 16 November and 23 November 2026</title>',
    '<div class="page-content">',
    '<h3>Monday 30 November</h3>',
    '<p>Megan Greene: <a href="/speech">Some speech</a> (11am).</p>',
    '</div>',
    '<h2>Upcoming key publications</h2>',
  ].join('\n');
  const r = extractBoeCalendar(html, { targetWeek: { targetWeekStart: '2026-11-16' } });
  assert.equal(r.ok, false);
  assert.match(r.reason, /表示ウィンドウ.*内の日付と対応しない/);
});

// 2026-11-14追加（しょうさん指示、10/17実測の回帰テスト）: <title>自体が
// 「w/b 17 October 2026 and 26 October 2026」（1つ目の日付が土曜始まり・9日間隔）になった
// 実例。宣言された表示期間（10/17〜11/1=10/26[月]が属する週の日曜）に当時の対象週
// （10/19〜10/23の月〜金）が全て含まれているため、従来の「月曜かつ7日間隔」の厳格チェックを
// 撤廃した現在の実装では受け入れられることを確認する
test('extractBoeCalendar: 1つ目の日付が土曜始まり・9日間隔の宣言ウィンドウでも、対象週の月〜金を全て含んでいれば受け入れる（10/17実測の回帰テスト）', () => {
  const html = [
    '<title>Upcoming events - w/b 17 October 2026 and 26 October 2026</title>',
    '<div class="page-content">',
    '<h3>Monday 19 October</h3>',
    '<p>Andrew Bailey: <a href="/speech">Speech at Bank of England, London</a> (9am).</p>',
    '</div>',
    '<h2>Upcoming key publications</h2>',
  ].join('\n');
  const r = extractBoeCalendar(html, { targetWeek: { targetWeekStart: '2026-10-19' } });
  assert.equal(r.ok, true, JSON.stringify(r));
  const bailey = r.items.find((i) => i.speakerLastName === 'Andrew Bailey');
  assert.ok(bailey, JSON.stringify(r.items));
  assert.equal(bailey.date, '2026-10-19');
});

test('extractBoeCalendar: 宣言された表示期間に対象週の月〜金の一部でも含まれていなければ従来どおり構造的失敗にする（10/17形式でも対象週がずれていれば失敗のまま）', () => {
  const html = [
    '<title>Upcoming events - w/b 17 October 2026 and 26 October 2026</title>',
    '<div class="page-content">',
    '<h3>Monday 19 October</h3>',
    '<p>Andrew Bailey: <a href="/speech">Speech at Bank of England, London</a> (9am).</p>',
    '</div>',
    '<h2>Upcoming key publications</h2>',
  ].join('\n');
  // 表示期間は10/17〜11/1。対象週を11/2（月）〜11/6（金）にすると金曜(11/6)が表示期間を超える
  const r = extractBoeCalendar(html, { targetWeek: { targetWeekStart: '2026-11-02' } });
  assert.equal(r.ok, false);
  assert.match(r.reason, /宣言された表示期間.*対象週.*月〜金を全て含んでいない/);
});

// 2026-11-14追加（しょうさん指示）: 原稿公表時刻（「Text to be released at (Xpm)」）が
// 講演時刻より早い場合、停止目安の基準を早い方（原稿公表時刻）に差し替え、注記で
// 「原稿公表時刻基準」と分かるようにする実例（Katherine/Katharine Braddick副総裁の実測）
test('extractBoeCalendar: 原稿公表時刻（Text to be released at）が講演時刻より早い場合、早い方を基準時刻にしmanuscriptReleaseBasis/speechLocalTimeを付ける', () => {
  const html = [
    '<title>Upcoming events - w/b 16 November and 23 November 2026</title>',
    '<div class="page-content">',
    '<h3>Wednesday 18 November</h3>',
    '<p>Katherine Braddick: <a href="/speech">Speech at the UK Finance Annual Dinner, London</a> (7pm). Text to be released at (2pm).</p>',
    '</div>',
    '<h2>Upcoming key publications</h2>',
  ].join('\n');
  const r = extractBoeCalendar(html, { targetWeek: { targetWeekStart: '2026-11-16' } });
  assert.equal(r.ok, true, JSON.stringify(r));
  const braddick = r.items.find((i) => i.speakerLastName === 'Katherine Braddick');
  assert.ok(braddick, JSON.stringify(r.items));
  assert.equal(braddick.localTime, '14:00');
  assert.equal(braddick.manuscriptReleaseBasis, true);
  assert.equal(braddick.speechLocalTime, '19:00');
});

test('extractBoeCalendar: 原稿公表時刻の注記が無い通常の行はmanuscriptReleaseBasisを付けない（既存挙動の回帰防止）', () => {
  const html = [
    '<title>Upcoming events - w/b 16 November and 23 November 2026</title>',
    '<div class="page-content">',
    '<h3>Wednesday 18 November</h3>',
    '<p>Andrew Bailey: <a href="/speech">Speech at the Annual Institute of Economic Development Conference, London</a> (3pm).</p>',
    '</div>',
    '<h2>Upcoming key publications</h2>',
  ].join('\n');
  const r = extractBoeCalendar(html, { targetWeek: { targetWeekStart: '2026-11-16' } });
  assert.equal(r.ok, true, JSON.stringify(r));
  const bailey = r.items.find((i) => i.speakerLastName === 'Andrew Bailey');
  assert.ok(bailey, JSON.stringify(r.items));
  assert.equal(bailey.localTime, '15:00');
  assert.equal(bailey.manuscriptReleaseBasis, undefined);
});

test('extractBoeCalendar: 原稿公表時刻の併記が複数時刻で一意に決まらない場合は推測で補わず講演時刻のみを基準にする', () => {
  const html = [
    '<title>Upcoming events - w/b 16 November and 23 November 2026</title>',
    '<div class="page-content">',
    '<h3>Wednesday 18 November</h3>',
    '<p>Katherine Braddick: <a href="/speech">Speech at the UK Finance Annual Dinner, London</a> (7pm). Text to be released at (2pm or 2.30pm).</p>',
    '</div>',
    '<h2>Upcoming key publications</h2>',
  ].join('\n');
  const r = extractBoeCalendar(html, { targetWeek: { targetWeekStart: '2026-11-16' } });
  assert.equal(r.ok, true, JSON.stringify(r));
  const braddick = r.items.find((i) => i.speakerLastName === 'Katherine Braddick');
  assert.ok(braddick, JSON.stringify(r.items));
  assert.equal(braddick.localTime, '19:00');
  assert.equal(braddick.manuscriptReleaseBasis, undefined);
});

test('buildWindowDates: 月曜日から14日分（2週間）の連続した日付を作る', () => {
  const dates = buildWindowDates('2026-09-28');
  assert.equal(dates.length, 14);
  assert.equal(dates[0], '2026-09-28');
  assert.equal(dates[13], '2026-10-11');
});

test('parseBoeCalendarTime: ドット区切り・整数のam/pm表記を24時間制へ変換する', () => {
  assert.equal(parseBoeCalendarTime('9am'), '09:00');
  assert.equal(parseBoeCalendarTime('11.25am'), '11:25');
  assert.equal(parseBoeCalendarTime('2.50pm'), '14:50');
  assert.equal(parseBoeCalendarTime('12am'), '00:00');
  assert.equal(parseBoeCalendarTime('12pm'), '12:00');
});

test('resolveOfficialBySurname: フルネーム抽出によりAndrew Baileyがofficials.json登録の総裁と一致する', () => {
  const bailey = resolveOfficialBySurname(officials, 'Andrew Bailey', 'GB');
  assert.ok(bailey);
  assert.equal(bailey.role_rank, 'governor');
});

test('resolveOfficialBySurname: officials.json未登録の話者（Executive Director級のNathanael Benjamin等）はnullを返す（安全側フォールバックの対象）', () => {
  assert.equal(resolveOfficialBySurname(officials, 'Nathanael Benjamin', 'GB'), null);
});

// 2026-12-13追加（しょうさん指示、12/14週で発覚）: 政策金利発表前の発言自粛期間と年末で、講演予定が本当に
// 0件の週がある。ページの作りは通常どおりで、予定の各行が「No events listed.」か公表物の告知
// （同じページの「Upcoming key publications」欄に載っている名前で始まる行）だけで説明がつく場合は、
// 構造変化の疑いではなく ok:true＋情報WARNにする。fixture は2026-12-13に取得したページそのもの
// （題名「Upcoming events - w/b 14 December and 21 December 2026」）
const fxNoSpeakers = () => readFileSync(join(__dirname, 'fixtures', 'official-sources', 'gb_boe_calendar', 'upcoming-events-20261213-no-speakers.html'), 'utf8');

test('extractBoeCalendar: 講演0件の週（No events listed. と公表物の告知だけ）は ok:true＋情報WARN（2026-12-13取得の実ページ）', () => {
  for (const targetWeekStart of ['2026-12-14', '2026-12-21']) {
    const r = extractBoeCalendar(fxNoSpeakers(), { targetWeek: { targetWeekStart } });
    assert.equal(r.ok, true, `${targetWeekStart}: ${r.reason}`);
    assert.deepEqual(r.items, []);
    assert.equal(r.warnings.length, 1);
    assert.match(r.warnings[0], /話者行は0件/);
    assert.match(r.warnings[0], /「No events listed\.」1件/);
    assert.match(r.warnings[0], /公表物の告知（Monetary Policy Summary and minutes）/);
    assert.match(r.warnings[0], /構造変化の疑いではありません/);
  }
});

test('extractBoeCalendar: 講演0件でも、説明がつかない行（形の変わった話者行）があれば従来どおり構造変化の疑い', () => {
  const html = fxNoSpeakers().replace('No events listed.', 'Andrew Bailey - Speech at the Mansion House, London (7pm).');
  assert.notEqual(html, fxNoSpeakers());
  const r = extractBoeCalendar(html, { targetWeek: { targetWeekStart: '2026-12-14' } });
  assert.equal(r.ok, false);
  assert.match(r.reason, /話者行を1件も抽出できなかった/);
});

// 2026-12-13追加（しょうさん指摘）: 同じ段落の中で、公表物の告知と読めない形式の講演が <br /><br /> で並んでいる場合、
// 先頭の公表物の名前だけで「説明がつく」と判断してはいけない（話者を読むのと同じ chunk の単位で、すべてが
// No events listed. か公表物の告知である場合だけ説明がつく）
test('extractBoeCalendar: 公表物の告知と読めない形式の講演が同じ段落（<br /><br /> 区切り）にあれば構造変化の疑い', () => {
  const pub = '<p><a href="/monetary-policy-summary-and-minutes/2026/december-2026">Monetary Policy Summary and minutes of the Monetary Policy Committee meeting - December 2026</a> (12pm).&nbsp;</p>';
  assert.ok(fxNoSpeakers().includes(pub));
  for (const sep of ['<br /><br />', '<br><br>', '<br/>\n<br/>']) {
    const html = fxNoSpeakers().replace(pub, pub.replace('&nbsp;</p>', `${sep}Andrew Bailey - Speech at the Mansion House, London (7pm).</p>`));
    const r = extractBoeCalendar(html, { targetWeek: { targetWeekStart: '2026-12-14' } });
    assert.equal(r.ok, false, JSON.stringify(sep));
    assert.match(r.reason, /話者行を1件も抽出できなかった/);
  }
  // 同じ段落でも、2つ目も公表物の告知なら説明がつく
  const twoPubs = fxNoSpeakers().replace(pub, pub.replace('&nbsp;</p>', '<br /><br />Financial Stability Report - December 2026 (10.30am).</p>'));
  const ok = extractBoeCalendar(twoPubs, { targetWeek: { targetWeekStart: '2026-12-14' } });
  assert.equal(ok.ok, true, ok.reason);
  assert.match(ok.warnings[0], /公表物の告知（Monetary Policy Summary and minutes、Financial Stability Report）/);
});

test('extractBoeCalendar: 講演0件でも、「Upcoming key publications」欄に無い公表物の行があれば構造変化の疑い（推測で認めない）', () => {
  const html = fxNoSpeakers().replace('<p><a href="/monetary-policy-summary-and-minutes/2026/december-2026">Monetary Policy Summary and minutes of the Monetary Policy Committee meeting - December 2026</a> (12pm).&nbsp;</p>', '<p>Agents&rsquo; summary of business conditions - 2026 Q4 (10am).</p>');
  assert.notEqual(html, fxNoSpeakers());
  const r = extractBoeCalendar(html, { targetWeek: { targetWeekStart: '2026-12-14' } });
  assert.equal(r.ok, false);
  assert.match(r.reason, /話者行を1件も抽出できなかった/);
});

test('extractBoeCalendar: 講演0件で「Upcoming key publications」欄に該当する公表物の名前が無いときは、公表物の行を説明に使わない（構造変化の疑い）', () => {
  const titlesGone = fxNoSpeakers().replace(/<h3([^>]*)>(\s*(?:<[^>]+>\s*)*)Monetary Policy Summary and minutes(\s*(?:<[^>]+>\s*)*)<\/h3>/g, '<h3$1>$2Other publication$3</h3>');
  assert.notEqual(titlesGone, fxNoSpeakers());
  const r = extractBoeCalendar(titlesGone, { targetWeek: { targetWeekStart: '2026-12-14' } });
  assert.equal(r.ok, false);
  assert.match(r.reason, /話者行を1件も抽出できなかった/);
});

test('extractBoeCalendar: 2週とも「No events listed.」だけ（日付見出しなし）の作りは ok:true＋情報WARN', () => {
  const html = [
    '<title>Upcoming events - w/b 28 December 2026 and 4 January 2027</title>',
    '<div class="page-content">',
    '<h2>28 December to 1 January</h2>',
    '<p>No events listed.</p>',
    '<h2>4 to 8 January</h2>',
    '<p>No events listed.</p>',
    '</div>',
    '<h2>Upcoming key publications</h2>',
  ].join('\n');
  const r = extractBoeCalendar(html, { targetWeek: { targetWeekStart: '2026-12-28' } });
  assert.equal(r.ok, true, r.reason);
  assert.deepEqual(r.items, []);
  assert.match(r.warnings[0], /「No events listed\.」2件/);
});

test('extractBoeCalendar: 予定欄に何も無い（見出しも No events listed. も無い）作りは構造変化の疑いのまま', () => {
  const html = [
    '<title>Upcoming events - w/b 28 December 2026 and 4 January 2027</title>',
    '<div class="page-content">',
    '<h2>28 December to 1 January</h2>',
    '</div>',
    '<h2>Upcoming key publications</h2>',
  ].join('\n');
  const r = extractBoeCalendar(html, { targetWeek: { targetWeekStart: '2026-12-28' } });
  assert.equal(r.ok, false);
});
