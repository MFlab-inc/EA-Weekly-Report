'use strict';
// 12月分の登録漏れの検知（scripts/lib/fail-closed.js checkDecemberScheduleRegistered、2026-12-13新設、
// しょうさん指摘）の harness 経路のテスト。test/harness.test.js とは別ファイルにしている（同時期の別PRと
// 同じファイルの末尾に追記して衝突しないようにするため）
const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');

// harness.mjsはESM。CJSのテストからは動的importで読み込む（test/harness.test.js と同じ）
async function loadHarness() {
  return import('../scripts/checkers/harness.mjs');
}

// 2026-12-13追加（しょうさん指摘）: draft_rule.december_excluded のソースで、対象週から4週先までに12月が来るのに
// 12月分が未登録なら decemberMissingWarnings に載る。december_excluded の無いソース・登録済みのソースは載らない
test('runChecks: 12月を規則で計算しないソースの12月分が未登録なら decemberMissingWarnings に載る', async () => {
  const { runChecks } = await loadHarness();
  const base = { status: 'active', type: 'annual_schedule_config', residual_monitor_weeks: 4, kinds: ['pmi_ism'] };
  const sourcesConfig = {
    sources: [
      { ...base, id: 'flash_no_dec', draft_rule: { december_excluded: true }, schedule: [{ date: '2026-11-23', kind: 'pmi_ism' }, { date: '2027-01-22', kind: 'pmi_ism' }] },
      { ...base, id: 'flash_with_dec', draft_rule: { december_excluded: true }, schedule: [{ date: '2026-11-23', kind: 'pmi_ism' }, { date: '2026-12-16', kind: 'pmi_ism' }, { date: '2027-01-22', kind: 'pmi_ism' }] },
      { ...base, id: 'other_annual', schedule: [{ date: '2026-11-23', kind: 'pmi_ism' }, { date: '2027-01-22', kind: 'pmi_ism' }] },
    ],
  };
  const targetWeek = {
    collectionDate: '2026-12-12', targetWeekStart: '2026-12-14', targetWeekEnd: '2026-12-18',
    dates: [
      { date: '2026-12-14', md: '12/14', weekday: '月' }, { date: '2026-12-15', md: '12/15', weekday: '火' },
      { date: '2026-12-16', md: '12/16', weekday: '水' }, { date: '2026-12-17', md: '12/17', weekday: '木' },
      { date: '2026-12-18', md: '12/18', weekday: '金' },
    ],
  };
  const report = await runChecks({ sourcesConfig, importanceRules: { recurring_checks: [] }, targetWeek });
  assert.deepEqual(report.decemberMissingWarnings.map((w) => w.id), ['flash_no_dec']);
  assert.equal(report.decemberMissingWarnings[0].targetWeekInDecember, true);
  assert.equal(report.outcome.status, 'OK', 'WARNを足すだけで、判定（OK/WARN/HOLD）は変えない');
});

test('runChecks: 実際の config（2026年12月分を登録済み）では、12/14週に12月分の未登録WARNは出ない', async () => {
  const { runChecks } = await loadHarness();
  const realSources = JSON.parse(readFileSync(join(__dirname, '..', 'config', 'official-sources.json'), 'utf8'));
  const annualOnly = { ...realSources, sources: realSources.sources.filter((s) => s.type === 'annual_schedule_config') };
  const targetWeek = {
    collectionDate: '2026-12-12', targetWeekStart: '2026-12-14', targetWeekEnd: '2026-12-18',
    dates: ['14', '15', '16', '17', '18'].map((d, i) => ({ date: `2026-12-${d}`, md: `12/${d}`, weekday: '月火水木金'[i] })),
  };
  const report = await runChecks({ sourcesConfig: annualOnly, importanceRules: { recurring_checks: [] }, targetWeek });
  assert.deepEqual(report.decemberMissingWarnings, []);
  const flashIds = annualOnly.sources.filter((s) => s.draft_rule?.december_excluded === true).map((s) => s.id).sort();
  assert.deepEqual(flashIds, ['de_flash_pmi', 'eu_flash_pmi', 'gb_flash_pmi', 'us_flash_pmi']);
});
