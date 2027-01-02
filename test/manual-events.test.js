'use strict';
const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { validateManualEvents, manualEntryToCandidate, candidatesForTargetWeek } = require('../scripts/lib/manual-events');

function baseEntry(overrides = {}) {
  return {
    id: 'rba-testimony-2026-08',
    date: '2026-08-14',
    local_time: '08:30',
    tz: 'Australia/Sydney',
    country: 'AU',
    kind: 'testimony',
    display_name: 'ブロックRBA総裁：下院経済委員会への出席',
    importance: 3,
    source_note: 'aph.gov.au 2026-08-10確認',
    registered_by: 'しょうさん',
    registered_at: '2026-08-15',
    ...overrides,
  };
}

test('validateManualEvents: 妥当なentriesはエラー無し', () => {
  const errors = validateManualEvents({ entries: [baseEntry()] });
  assert.deepEqual(errors, []);
});

test('validateManualEvents: entriesが配列でなければエラー', () => {
  assert.deepEqual(validateManualEvents({}), ['entries配列が存在しません']);
});

test('validateManualEvents: id重複を検出する', () => {
  const errors = validateManualEvents({ entries: [baseEntry(), baseEntry()] });
  assert.ok(errors.some((e) => e.includes('id重複')));
});

test('validateManualEvents: date形式不正を検出する', () => {
  const errors = validateManualEvents({ entries: [baseEntry({ date: '2026/08/14' })] });
  assert.ok(errors.some((e) => e.includes('date')));
});

test('validateManualEvents: importanceが0/2/3以外はエラー', () => {
  const errors = validateManualEvents({ entries: [baseEntry({ importance: 1 })] });
  assert.ok(errors.some((e) => e.includes('importance')));
});

test('validateManualEvents: local_timeのみ・tzのみの片方指定はエラー', () => {
  const errorsA = validateManualEvents({ entries: [baseEntry({ tz: undefined })] });
  assert.ok(errorsA.some((e) => e.includes('local_time/tz')));
  const errorsB = validateManualEvents({ entries: [baseEntry({ local_time: undefined })] });
  assert.ok(errorsB.some((e) => e.includes('local_time/tz')));
});

test('validateManualEvents: local_time/tz両方省略は時刻未定として許容される', () => {
  const errors = validateManualEvents({ entries: [baseEntry({ local_time: undefined, tz: undefined })] });
  assert.deepEqual(errors, []);
});

test('validateManualEvents: source_note/registered_by/registered_at必須', () => {
  const errors = validateManualEvents({
    entries: [baseEntry({ source_note: undefined, registered_by: undefined, registered_at: undefined })],
  });
  assert.ok(errors.some((e) => e.includes('source_note')));
  assert.ok(errors.some((e) => e.includes('registered_by')));
  assert.ok(errors.some((e) => e.includes('registered_at')));
});

test('manualEntryToCandidate: local_time+tzをJSTへ変換し辞書照合を経由せずdisplayNameを直接使う', () => {
  const c = manualEntryToCandidate(baseEntry());
  // Australia/Sydney 08:30（8月=南半球冬・AEST UTC+10、DST無し）→ JST（UTC+9）はシドニーの1時間後ろ＝同日07:30
  assert.equal(c.date, '2026-08-14');
  assert.equal(c.time, '07:30');
  assert.equal(c.kind, 'testimony');
  assert.equal(c.country, 'AU');
  assert.equal(c.importance, 3);
  assert.equal(c.displayName, 'ブロックRBA総裁：下院経済委員会への出席');
  assert.equal(c.sourceId, 'manual');
});

test('manualEntryToCandidate: local_time/tz省略時はtime:null（bond_auction等と同じtime-exempt扱い）', () => {
  const c = manualEntryToCandidate(baseEntry({ local_time: undefined, tz: undefined }));
  assert.equal(c.date, '2026-08-14');
  assert.equal(c.time, null);
});

test('manualEntryToCandidate: kind省略時は既定値manual', () => {
  const c = manualEntryToCandidate(baseEntry({ kind: undefined, local_time: undefined, tz: undefined }));
  assert.equal(c.kind, 'manual');
});

test('candidatesForTargetWeek: 対象週内のentriesのみ候補化する', () => {
  const config = {
    entries: [
      baseEntry({ id: 'in-week', date: '2026-08-14', local_time: undefined, tz: undefined }),
      baseEntry({ id: 'out-of-week', date: '2026-08-20', local_time: undefined, tz: undefined }),
    ],
  };
  const candidates = candidatesForTargetWeek(config, '2026-08-10', '2026-08-16');
  assert.deepEqual(candidates.map((c) => c.date), ['2026-08-14']);
});

test('candidatesForTargetWeek: 過去日のentry（既に発生済みの実績）は将来の対象週に混入しない', () => {
  // 実運用を想定: rba-testimony-2026-08-14（既に発生済み）が残ったまま、
  // ずっと先の対象週（例: 2026-09-07週）でcandidatesForTargetWeekを呼んでも
  // 混入してはいけない（しょうさん指示2026-08-15）
  const config = {
    entries: [baseEntry({ id: 'rba-testimony-2026-08-14', date: '2026-08-14' })],
  };
  const futureWeek = candidatesForTargetWeek(config, '2026-09-07', '2026-09-11');
  assert.deepEqual(futureWeek, []);
  // 同じconfigでも、実際にその週が対象週になれば候補化される（date範囲の下限一致も含む）
  const sameWeek = candidatesForTargetWeek(config, '2026-08-10', '2026-08-14');
  assert.equal(sameWeek.length, 1);
});

test('candidatesForTargetWeek: 対象週の前後1日でも境界外は候補化されない', () => {
  const config = {
    entries: [
      baseEntry({ id: 'before', date: '2026-08-09', local_time: undefined, tz: undefined }),
      baseEntry({ id: 'after', date: '2026-08-15', local_time: undefined, tz: undefined }),
    ],
  };
  assert.deepEqual(candidatesForTargetWeek(config, '2026-08-10', '2026-08-14'), []);
});

test('candidatesForTargetWeek: configがnull/entries無しでも空配列を返す', () => {
  assert.deepEqual(candidatesForTargetWeek(null, '2026-08-10', '2026-08-16'), []);
  assert.deepEqual(candidatesForTargetWeek({}, '2026-08-10', '2026-08-16'), []);
});

test('config/manual-events.json はスキーマ検証をパスする（初期状態はentries空）', () => {
  const config = JSON.parse(readFileSync(join(__dirname, '..', 'config', 'manual-events.json'), 'utf8'));
  assert.deepEqual(validateManualEvents(config), []);
});

// 2026-12-27新設: 自動取得の代わりとして登録する定例指標（fallback_for）
test('validateManualEvents: fallback_forは担当ソースidの文字列で、kindの指定も必須', () => {
  assert.deepEqual(validateManualEvents({ entries: [baseEntry({ kind: 'cpi', fallback_for: 'au_abs' })] }), []);
  assert.ok(validateManualEvents({ entries: [baseEntry({ fallback_for: ' ' })] }).some((e) => e.includes('fallback_for')));
  assert.ok(validateManualEvents({ entries: [baseEntry({ kind: undefined, fallback_for: 'au_abs' })] }).some((e) => e.includes('kindが必須')));
});

test('config/manual-events.json: fallback_forの担当ソースが実在し、その国・kindを担当している（書き間違いで二重掲載防止が効かなくなるのを防ぐ）', () => {
  const read = (f) => JSON.parse(readFileSync(join(__dirname, '..', 'config', f), 'utf8'));
  const sources = new Map(read('official-sources.json').sources.map((s) => [s.id, s]));
  const targets = read('manual-events.json').entries.filter((e) => e.fallback_for);
  for (const e of targets) {
    const s = sources.get(e.fallback_for);
    assert.ok(s, `${e.id}: ソース${e.fallback_for}が無い`);
    assert.equal(s.country, e.country, e.id);
    assert.ok(s.kinds.includes(e.kind), `${e.id}: ${e.fallback_for}はkind=${e.kind}を担当していない`);
  }
});

test('config/manual-events.json: 1/4週・1/11週の、自動で取れない定例指標が正しい日本時間で入る', () => {
  const config = JSON.parse(readFileSync(join(__dirname, '..', 'config', 'manual-events.json'), 'utf8'));
  const pick = (start, end) => candidatesForTargetWeek(config, start, end).filter((x) => x.fallbackFor)
    .map((x) => [x.country, x.kind, x.date, x.time, x.importance, x.fallbackFor]).sort((a, b) => `${a[2]}${a[3]}`.localeCompare(`${b[2]}${b[3]}`));
  assert.deepEqual(pick('2027-01-04', '2027-01-08'), [
    ['US', 'employment_indicator', '2027-01-06', '00:00', 2, 'us_bls_fred'], // JOLTS
    ['AU', 'cpi', '2027-01-06', '09:30', 3, 'au_abs'],
    ['US', 'employment_situation', '2027-01-08', '22:30', 3, 'us_bls_fred'],
    ['US', 'sentiment', '2027-01-09', '00:00', 2, 'us_bls_fred'], // ミシガン大・速報値（金曜10:00 ET＝日本時間 土0:00）
  ]);
  assert.deepEqual(pick('2027-01-11', '2027-01-15'), [
    ['US', 'cpi', '2027-01-13', '22:30', 3, 'us_bls_fred'],
    ['US', 'ppi', '2027-01-14', '22:30', 3, 'us_bls_fred'],
  ]);
});
