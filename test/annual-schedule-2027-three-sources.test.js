'use strict';
// 2027年日程の追加（2026-12-17、しょうさん依頼）: 税関（貿易統計）・Stats NZ（GDP）・ユーロ圏HICP速報。
// 公式ページ（税関 calend.htm・Stats NZ calendar-export・ECB statscal sthicp.en.html）で確認した日付が
// config/official-sources.jsonに登録され、日本時間へ正しく換算されることを確認する
const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');

const read = (p) => JSON.parse(readFileSync(join(__dirname, '..', 'config', p), 'utf8'));
const sourcesConfig = read('official-sources.json');
const importanceRules = read('importance-rules.json');
const eventNames = read('event-names.json').entries;
const source = (id) => sourcesConfig.sources.find((s) => s.id === id);

async function jstOf(id, date) {
  const { annualEntryToCandidate } = await import('../scripts/phase1/observation-run.mjs');
  const s = source(id);
  const entry = s.schedule.find((e) => e.date === date);
  assert.ok(entry, `${id}: ${date} が登録されていない`);
  const c = annualEntryToCandidate(entry, s, importanceRules, eventNames);
  return `${c.date} ${c.time}`;
}

const EXPECTED = {
  // 税関 calend.htm『普通貿易統計（速報、確報等）』の『月分』列（速報、公表時間 午前8時50分）
  jp_customs_trade: {
    '2027-02-17': '2027-02-17 08:50',
    '2027-03-17': '2027-03-17 08:50',
    '2027-04-21': '2027-04-21 08:50',
  },
  // Stats NZ calendar-export（ICS）。NZ時間10:45（3月は夏時間UTC+13、6月は冬時間UTC+12）
  nz_stats_gdp: {
    '2027-03-18': '2027-03-18 06:45',
    '2027-06-17': '2027-06-17 07:45',
  },
  // ECB statscal の flash estimate 行の日付。時刻はEurostat速報の11:00 CET/CEST
  // （欧州の夏時間は2027-03-28〜10-31）
  eurostat_hicp: {
    '2027-02-02': '2027-02-02 19:00',
    '2027-03-02': '2027-03-02 19:00',
    '2027-04-01': '2027-04-01 18:00',
    '2027-05-03': '2027-05-03 18:00',
    '2027-06-01': '2027-06-01 18:00',
    '2027-07-01': '2027-07-01 18:00',
    '2027-08-03': '2027-08-03 18:00',
    '2027-09-01': '2027-09-01 18:00',
    '2027-10-01': '2027-10-01 18:00',
    '2027-11-04': '2027-11-04 19:00',
    '2027-12-01': '2027-12-01 19:00',
  },
};

for (const [id, dates] of Object.entries(EXPECTED)) {
  test(`${id}: 2027年の追加分が登録され、日本時間へ正しく換算される`, async () => {
    for (const [date, jst] of Object.entries(dates)) {
      assert.equal(await jstOf(id, date), jst, `${id} ${date}`);
    }
  });

  test(`${id}: 日付は平日で、同じ日・同じkindの重複が無い`, () => {
    const s = source(id);
    const keys = s.schedule.map((e) => `${e.date}|${e.kind}`);
    assert.equal(new Set(keys).size, keys.length);
    for (const date of Object.keys(dates)) {
      const wd = new Date(`${date}T00:00:00Z`).getUTCDay();
      assert.ok(wd >= 1 && wd <= 5, `${id} ${date} が週末`);
    }
  });
}
