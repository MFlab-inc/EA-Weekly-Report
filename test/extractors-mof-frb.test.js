'use strict';
const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { extractMofAuctions, tenorToJa } = require('../scripts/checkers/extractors/mof');
const { extractFrbSpeeches } = require('../scripts/checkers/extractors/frb-speeches');
const { utcToJstParts } = require('../scripts/lib/tz-convert');

const fx = (...p) => readFileSync(join(__dirname, 'fixtures', 'official-sources', ...p), 'utf8');

test('tenorToJa: "10-year"→"10年"、非対応表記はnull', () => {
  assert.equal(tenorToJa('10-year'), '10年');
  assert.equal(tenorToJa('30-year'), '30年');
  assert.equal(tenorToJa('Treasury Discount Bills (6-month)'), null);
});

test('extractMofAuctions: 実fixtureからground truth（10年債8/4・30年債8/6）を抽出できる', () => {
  const r = extractMofAuctions(fx('jp_mof', 'auction_calendar_2608.html'));
  assert.equal(r.ok, true);
  assert.ok(r.rows.some((x) => x.date === '2026-08-04' && x.tenorJa === '10年'));
  assert.ok(r.rows.some((x) => x.date === '2026-08-06' && x.tenorJa === '30年'));
});

test('extractMofAuctions: 回号を<span>で囲まない書き方（10-year(385)）でも抽出できる（2026-12-26実測、Issue #89の再発防止）', () => {
  const r = extractMofAuctions(fx('jp_mof', 'auction_calendar_2612.html'));
  assert.equal(r.ok, true);
  assert.deepEqual(r.rows.map((x) => [x.date, x.tenorJa, x.issueRaw]), [
    ['2026-12-03', '10年', '10-year'],
    ['2026-12-08', '30年', '30-year'],
    ['2026-12-10', '5年', '5-year'],
    ['2026-12-17', '20年', '20-year'],
    ['2026-12-24', '2年', '2-year'],
  ]);
});

test('extractMofAuctions: 2つの書き方が混ざっても行を落とさず、短期証券（〜-month）は対象外のまま', () => {
  const row = (d, issue) => `<tr><td>${d}</td>\n<td class="sente">${issue}</td></tr>`;
  const r = extractMofAuctions([
    row('Jan. 5, 2027', '10-year(385)'),
    row('Jan. 7, 2027', '30-year<span>(93)</span>'),
    row('Jan. 13, 2027', '5-year'),
    row('Jan. 15, 2027', 'Treasury Discount Bills (3-month)(1430)'),
  ].join('\n'));
  assert.deepEqual(r.rows.map((x) => [x.date, x.tenorJa]), [
    ['2027-01-05', '10年'], ['2027-01-07', '30年'], ['2027-01-13', '5年'],
  ]);
});

test('extractMofAuctions: 入札行が無い入力は構造的失敗を返す', () => {
  const r = extractMofAuctions('<html><body>no table</body></html>');
  assert.equal(r.ok, false);
});

test('extractFrbSpeeches: 実fixtureからground truth（Cook, 8/6 05:05 JST）を抽出できる', () => {
  const r = extractFrbSpeeches(fx('us_frb_speeches', 'speeches_rss.xml'));
  assert.equal(r.ok, true);
  const cook = r.items.find((i) => i.title.startsWith('Cook, Outlook for the U.S. and Alaskan Economies'));
  assert.ok(cook);
  assert.equal(cook.speakerLastName, 'Cook');
  const jst = utcToJstParts(new Date(cook.pubDateRaw));
  assert.equal(jst.date, '2026-08-06');
  assert.equal(jst.time, '05:05');
});

test('extractFrbSpeeches: item要素が無い入力は構造的失敗を返す', () => {
  const r = extractFrbSpeeches('<rss><channel></channel></rss>');
  assert.equal(r.ok, false);
});
