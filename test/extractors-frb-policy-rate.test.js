'use strict';
const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { extractFrbPolicyRateSchedule } = require('../scripts/checkers/extractors/frb-policy-rate');

const fx = (...p) => readFileSync(join(__dirname, 'fixtures', 'official-sources', ...p), 'utf8');
const html = fx('us_frb_policy_rate', 'fomc_calendars.html');

// フィクスチャ: 2026-12-17にfederalreserve.gov/monetarypolicy/fomccalendars.htmを取り直したもの
// （ページの「Last Update: December 09, 2026」。FRB 2026-11-12の改定で2027年10月が政策決定をしない
// 「Monetary Policy Strategy Meeting」になり、12月会合が11/16-17*へ移った版）。旧fixture（2026-08-15取得）は
// 改定前の2027年日程（10/27・12/8に決定会合）だったため差し替えた。
// しょうさん承認の検証基準（1〜2件の既実施会合＋年間回数の一致）で判定する
const FETCHED_AT = '2026-12-17';

test('extractFrbPolicyRateSchedule: 直近の既実施会合（2026-12-09）がpolicy_rate/press_conferenceとして抽出される', () => {
  const r = extractFrbPolicyRateSchedule(html);
  assert.equal(r.ok, true);
  assert.ok(r.entries.some((e) => e.date === '2026-12-09' && e.kind === 'policy_rate'));
  assert.ok(r.entries.some((e) => e.date === '2026-12-09' && e.kind === 'press_conference'));
  assert.ok(r.entries.some((e) => e.date === '2026-07-29' && e.kind === 'policy_rate'));
});

test('extractFrbPolicyRateSchedule: 次回会合（2027-01-27）はフィクスチャ取得日より未来', () => {
  const r = extractFrbPolicyRateSchedule(html);
  const next = r.entries
    .filter((e) => e.kind === 'policy_rate' && e.date > FETCHED_AT)
    .map((e) => e.date)
    .sort()[0];
  assert.equal(next, '2027-01-27');
});

test('extractFrbPolicyRateSchedule: 2026年通年でpolicy_rateが8回（FOMC公表回数と一致）', () => {
  const r = extractFrbPolicyRateSchedule(html);
  const dates2026 = [...new Set(r.entries.filter((e) => e.kind === 'policy_rate' && e.date.startsWith('2026')).map((e) => e.date))];
  assert.equal(dates2026.length, 8);
});

test('extractFrbPolicyRateSchedule: quarterly_report（SEP公表会合）は年4回（3/6/9/12月）のみ', () => {
  const r = extractFrbPolicyRateSchedule(html);
  const qr2026 = r.entries.filter((e) => e.kind === 'quarterly_report' && e.date.startsWith('2026'));
  assert.equal(qr2026.length, 4);
  for (const e of qr2026) {
    const month = Number(e.date.slice(5, 7));
    assert.ok([3, 6, 9, 12].includes(month), `想定外の月にquarterly_report: ${e.date}`);
  }
});

test('extractFrbPolicyRateSchedule: 年別panel見出しが無い入力は構造的失敗を返す', () => {
  const r = extractFrbPolicyRateSchedule('<html><body>no panels</body></html>');
  assert.equal(r.ok, false);
});

// ---- 2027年日程の改定（2026-12-17、しょうさん指示）の回帰テスト ----
// fomccalendars.htm 2027年欄: 1/26-27、3/16-17*、4/27-28、6/8-9*、7/27-28、9/14-15*、
// 10/26-27「Monetary Policy Strategy Meeting」、11/16-17*（12月会合なし）

const byDate = (entries, date) => entries.filter((e) => e.date === date).map((e) => e.kind).sort();

test('extractFrbPolicyRateSchedule: 2027年の決定会合は7件（戦略会合の10月を数えない）', () => {
  const r = extractFrbPolicyRateSchedule(html);
  const dates2027 = r.entries.filter((e) => e.kind === 'policy_rate' && e.date.startsWith('2027')).map((e) => e.date);
  assert.deepEqual(dates2027, ['2027-01-27', '2027-03-17', '2027-04-28', '2027-06-09', '2027-07-28', '2027-09-15', '2027-11-17']);
  const press2027 = r.entries.filter((e) => e.kind === 'press_conference' && e.date.startsWith('2027')).map((e) => e.date);
  assert.deepEqual(press2027, dates2027);
});

test('extractFrbPolicyRateSchedule: 2027-10-27（Monetary Policy Strategy Meeting）からは何も出ない', () => {
  const r = extractFrbPolicyRateSchedule(html);
  assert.deepEqual(byDate(r.entries, '2027-10-27'), []);
  assert.equal(r.entries.filter((e) => e.date.startsWith('2027-10')).length, 0);
});

test('extractFrbPolicyRateSchedule: 2027-11-17は政策金利・会見・SEP（四半期報告）の3件', () => {
  const r = extractFrbPolicyRateSchedule(html);
  assert.deepEqual(byDate(r.entries, '2027-11-17'), ['policy_rate', 'press_conference', 'quarterly_report']);
  const sep2027 = r.entries.filter((e) => e.kind === 'quarterly_report' && e.date.startsWith('2027')).map((e) => e.date);
  assert.deepEqual(sep2027, ['2027-03-17', '2027-06-09', '2027-09-15', '2027-11-17']);
});

test('extractFrbPolicyRateSchedule: 2027年12月の会合は無い（旧日程の12/8は出ない）', () => {
  const r = extractFrbPolicyRateSchedule(html);
  assert.equal(r.entries.filter((e) => e.date.startsWith('2027-12')).length, 0);
});

// 最後の会合ブロックの後ろには年欄の注記（panel-footer）が続く。注記に戦略会合の文言があっても、
// 最後の会合を誤って落とさないこと（判定は会合ブロック内だけ）
const meetingRow = (month, date, minutesHtml = '') => `
<div class="row fomc-meeting">
  <div class="fomc-meeting__month col-xs-5"><strong>${month}</strong></div>
  <div class="fomc-meeting__date col-xs-4">${date}</div>
  <div class="col-xs-12 fomc-meeting__minutes">${minutesHtml}</div>
</div>`;

test('extractFrbPolicyRateSchedule: 戦略会合の判定は会合ブロック内だけ（年欄の注記の文言では落とさない）', () => {
  const synthetic = `<h4><a id="1">2030 FOMC Meetings</a></h4>
${meetingRow('October', '22-23', '<p>Monetary Policy Strategy Meeting</p>')}
${meetingRow('December', '10-11*')}
<div class="panel-footer">* Note: the October meeting is a Monetary Policy Strategy Meeting.</div>`;
  const r = extractFrbPolicyRateSchedule(synthetic);
  assert.equal(r.ok, true);
  assert.deepEqual(byDate(r.entries, '2030-10-23'), []);
  assert.deepEqual(byDate(r.entries, '2030-12-11'), ['policy_rate', 'press_conference', 'quarterly_report']);
});

test('extractFrbPolicyRateSchedule: 戦略会合しか無い年欄は会合0件として構造的失敗を返す（黙って空成功にしない）', () => {
  const synthetic = `<h4><a id="1">2030 FOMC Meetings</a></h4>
${meetingRow('October', '22-23', '<p>Monetary Policy Strategy Meeting</p>')}`;
  const r = extractFrbPolicyRateSchedule(synthetic);
  assert.equal(r.ok, false);
});

// config/official-sources.json（us_frb_policy_rate）が、取り直したページの抽出結果と一致していること
// （決定・会見・SEPは抽出結果と完全一致、議事要旨は決定日の3週間後＝「three weeks after the date of
// the policy decision」。10月の戦略会合からは会見・議事要旨とも作らない）
const config = JSON.parse(readFileSync(join(__dirname, '..', 'config', 'official-sources.json'), 'utf8'));
const frbSource = config.sources.find((s) => s.id === 'us_frb_policy_rate');

test('config us_frb_policy_rate: 2026年以降の決定・会見・SEPが抽出結果と一致する', () => {
  const r = extractFrbPolicyRateSchedule(html);
  const fromPage = r.entries.filter((e) => e.date >= '2026').map((e) => `${e.date} ${e.kind}`).sort();
  const fromConfig = frbSource.schedule.filter((e) => e.kind !== 'minutes_summary').map((e) => `${e.date} ${e.kind}`).sort();
  assert.deepEqual(fromConfig, fromPage);
});

test('config us_frb_policy_rate: 2027年の議事要旨は各決定日の3週間後の7件（12/8を含み、11/17・12/29は無い）', () => {
  const plus21 = (d) => new Date(Date.parse(`${d}T00:00:00Z`) + 21 * 86400000).toISOString().slice(0, 10);
  const decisions = frbSource.schedule.filter((e) => e.kind === 'policy_rate' && e.date >= '2026-12-01').map((e) => e.date).sort();
  const minutes = frbSource.schedule.filter((e) => e.kind === 'minutes_summary' && e.date >= '2026-12-01').map((e) => e.date).sort();
  assert.deepEqual(minutes, decisions.map(plus21));
  assert.ok(minutes.includes('2026-12-30'));
  assert.ok(minutes.includes('2027-12-08'));
  assert.ok(!minutes.includes('2027-11-17'));
  assert.ok(!minutes.includes('2027-12-29'));
});

test('config us_frb_policy_rate: 規則による登録（11/17の会見・12/8の議事要旨）とSEPの但し書きがnoteに明記されている', () => {
  const find = (date, kind) => frbSource.schedule.find((e) => e.date === date && e.kind === kind);
  assert.match(find('2027-11-17', 'press_conference').note, /規則による登録/);
  assert.match(find('2027-12-08', 'minutes_summary').note, /規則による登録/);
  assert.match(find('2027-11-17', 'quarterly_report').note, /unless otherwise decided by the Committee/);
  assert.doesNotMatch(find('2026-12-30', 'minutes_summary').note, /要ライブ確認/);
});
