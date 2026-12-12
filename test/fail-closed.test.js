import { test } from 'node:test';
import assert from 'node:assert/strict';
import { isExpectedThisWeek, decideRunOutcome, checkResidualMonitoring, checkDecemberScheduleRegistered, checkRecurringMissing, combineOutcomes } from '../scripts/lib/fail-closed.js';

test('isExpectedThisWeek: いずれのシグナルもfalseならfalse', () => {
  assert.equal(isExpectedThisWeek({}), false);
  assert.equal(isExpectedThisWeek({ annualConfigHasTargetWeek: false, recurringCheckMatches: false, ffHintPresent: false }), false);
});

test('isExpectedThisWeek: いずれか1つでもtrueならtrue', () => {
  assert.equal(isExpectedThisWeek({ annualConfigHasTargetWeek: true }), true);
  assert.equal(isExpectedThisWeek({ recurringCheckMatches: true }), true);
  assert.equal(isExpectedThisWeek({ ffHintPresent: true }), true);
});

test('decideRunOutcome: 失敗ゼロならOK', () => {
  assert.deepEqual(decideRunOutcome([]), { status: 'OK', reasons: [] });
});

test('decideRunOutcome: 単一失敗・見込みありならHOLD', () => {
  const r = decideRunOutcome([{ sourceId: 'us_bls_fred', expected: true }]);
  assert.equal(r.status, 'HOLD');
  assert.match(r.reasons[0], /見込みあり/);
});

test('decideRunOutcome: 単一失敗・見込みなしならWARN', () => {
  const r = decideRunOutcome([{ sourceId: 'au_abs', expected: false }]);
  assert.equal(r.status, 'WARN');
  assert.match(r.reasons[0], /見込みなし/);
});

// reason: 2026-10-12追加（しょうさん指摘）。us_censusセンチネルの「別の年を表示している疑い」等、
// 個別ソースの失敗理由をWARN/HOLD文言に含められるようにした（土曜監査が文言だけで
// 「小売売上高・貿易収支への影響なし」等を判断できるようにする目的）
test('decideRunOutcome: reasonを渡すとWARN文言に含まれる', () => {
  const r = decideRunOutcome([{ sourceId: 'us_census', expected: false, reason: '別の年を表示している疑い。小売売上高・貿易収支への影響なし' }]);
  assert.equal(r.status, 'WARN');
  assert.match(r.reasons[0], /見込みなし/);
  assert.match(r.reasons[0], /別の年を表示している疑い。小売売上高・貿易収支への影響なし/);
});

test('decideRunOutcome: reasonを渡すとHOLD文言にも含まれる', () => {
  const r = decideRunOutcome([{ sourceId: 'us_bls_fred', expected: true, reason: 'API応答がタイムアウトした' }]);
  assert.equal(r.status, 'HOLD');
  assert.match(r.reasons[0], /見込みあり/);
  assert.match(r.reasons[0], /API応答がタイムアウトした/);
});

test('decideRunOutcome: reasonを省略しても従来どおりの文言になる（後方互換）', () => {
  const r = decideRunOutcome([{ sourceId: 'au_abs', expected: false }]);
  assert.equal(r.reasons[0], '見込みなし: au_abs が失敗したが対象週の発生シグナルなし（WARNのみ）');
});

test('decideRunOutcome: 複数同時失敗は見込み判定に関わらず無条件HOLD', () => {
  const r = decideRunOutcome([
    { sourceId: 'a', expected: false },
    { sourceId: 'b', expected: false },
  ]);
  assert.equal(r.status, 'HOLD');
  assert.match(r.reasons[0], /判定不能/);
});

test('checkResidualMonitoring: 対象週+4週先までに日程があればok', () => {
  const r = checkResidualMonitoring(['2026-09-01', '2026-10-01'], '2026-08-10', 4);
  assert.equal(r.ok, true);
});

test('checkResidualMonitoring: 対象週+4週先までに日程が無ければWARN', () => {
  const r = checkResidualMonitoring(['2027-01-01'], '2026-08-10', 4);
  assert.equal(r.ok, false);
  assert.match(r.warn, /年次スケジュールconfig/);
});

test('checkResidualMonitoring: スケジュール空配列も未カバー扱い', () => {
  const r = checkResidualMonitoring([], '2026-08-10', 4);
  assert.equal(r.ok, false);
});

test('checkRecurringMissing: 該当週なのに未検出ならWARN文言を返す', () => {
  const rules = [{ name: '米CPI', rule: '毎月中旬', action: '対象週に該当し得るのに不在ならWARN' }];
  const warnings = checkRecurringMissing(
    rules,
    { label: 'week' },
    () => true,
    () => false
  );
  assert.equal(warnings.length, 1);
  assert.match(warnings[0], /定例欠落/);
  assert.match(warnings[0], /米CPI/);
});

test('checkRecurringMissing: 検出済みなら警告なし', () => {
  const rules = [{ name: '米CPI', rule: '毎月中旬', action: '...' }];
  const warnings = checkRecurringMissing(rules, {}, () => true, () => true);
  assert.equal(warnings.length, 0);
});

test('checkRecurringMissing: 対象週に該当しないルールは無視', () => {
  const rules = [{ name: '米CPI', rule: '毎月中旬', action: '...' }];
  const warnings = checkRecurringMissing(rules, {}, () => false, () => false);
  assert.equal(warnings.length, 0);
});

// combineOutcomes: 2026-10-17新設（しょうさん指摘、10/19週パイプライン失敗対応）。
// structural_health_sentinel（us_census等）の失敗をdecideRunOutcome()の「2件以上同時失敗」
// カウントから分離するためharness.mjsが使う。OK<WARN<HOLDの順で最も重い状態を採る
test('combineOutcomes: 全てOKならOK・reasonsは空', () => {
  const r = combineOutcomes({ status: 'OK', reasons: [] }, { status: 'OK', reasons: [] });
  assert.deepEqual(r, { status: 'OK', reasons: [] });
});

test('combineOutcomes: OK+WARNならWARN・WARN側のreasonsを含む', () => {
  const r = combineOutcomes({ status: 'OK', reasons: [] }, { status: 'WARN', reasons: ['warn-a'] });
  assert.equal(r.status, 'WARN');
  assert.deepEqual(r.reasons, ['warn-a']);
});

test('combineOutcomes: WARN+HOLDならHOLD・両方のreasonsを連結', () => {
  const r = combineOutcomes({ status: 'WARN', reasons: ['warn-a'] }, { status: 'HOLD', reasons: ['hold-b'] });
  assert.equal(r.status, 'HOLD');
  assert.deepEqual(r.reasons, ['warn-a', 'hold-b']);
});

test('combineOutcomes: 引数の順序に関わらず最も重い状態になる', () => {
  const r = combineOutcomes({ status: 'HOLD', reasons: ['hold-a'] }, { status: 'OK', reasons: [] });
  assert.equal(r.status, 'HOLD');
});

// 2026-12-13追加（しょうさん指摘）: 12月を規則で計算しないソース（フラッシュPMI）の12月分の登録漏れを、
// 残量監視とは別に明示的に知らせる。checkAnnualScheduleSource は日程が無い週でも ok:true を返すため、
// 週次ゲートでは検知されない（2026年は11/30週から残量監視WARNで間接的に気づけただけだった）
const NO_DEC_2026 = ['2026-11-23', '2027-01-22'];
const WITH_DEC_2026 = ['2026-11-23', '2026-12-16', '2027-01-22'];

test('checkDecemberScheduleRegistered: 4週先までに12月が来ない週はok（10/26週・11/2週）', () => {
  assert.equal(checkDecemberScheduleRegistered(NO_DEC_2026, '2026-10-26', 4).ok, true);
  assert.equal(checkDecemberScheduleRegistered(NO_DEC_2026, '2026-11-02', 4).ok, true);
});

test('checkDecemberScheduleRegistered: 4週先に12月が来るのに12月分が無ければ、前もってWARN（11/9週）', () => {
  const r = checkDecemberScheduleRegistered(NO_DEC_2026, '2026-11-09', 4);
  assert.equal(r.ok, false);
  assert.equal(r.year, 2026);
  assert.equal(r.targetWeekInDecember, false);
  assert.match(r.warn, /2026年12月の日程がscheduleに1件も無い/);
  assert.match(r.warn, /4週先\(2026-12-07\)までに12月の週が来る/);
});

test('checkDecemberScheduleRegistered: 対象週が12月にかかるのに12月分が無ければ、強い文言のWARN（11/30週・12/14週・年をまたぐ12/28週）', () => {
  for (const week of ['2026-11-30', '2026-12-14', '2026-12-28']) {
    const r = checkDecemberScheduleRegistered(NO_DEC_2026, week, 4);
    assert.equal(r.ok, false, week);
    assert.equal(r.targetWeekInDecember, true, week);
    assert.match(r.warn, /この週の発表がレポートに載らない恐れがある/);
  }
});

test('checkDecemberScheduleRegistered: 12月分が登録済みならok。12月を過ぎた1月の週もok', () => {
  for (const week of ['2026-11-09', '2026-12-14', '2026-12-28']) assert.equal(checkDecemberScheduleRegistered(WITH_DEC_2026, week, 4).ok, true, week);
  assert.equal(checkDecemberScheduleRegistered(NO_DEC_2026, '2027-01-04', 4).ok, true);
});

test('checkDecemberScheduleRegistered: 翌年の12月分は、その年の11月に前もってWARN（2027年12月が未登録なら2027-11-08週から）', () => {
  assert.equal(checkDecemberScheduleRegistered(WITH_DEC_2026, '2027-11-01', 4).ok, true);
  const r = checkDecemberScheduleRegistered(WITH_DEC_2026, '2027-11-08', 4);
  assert.equal(r.ok, false);
  assert.equal(r.year, 2027);
});
