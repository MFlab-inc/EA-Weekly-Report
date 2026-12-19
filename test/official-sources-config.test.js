'use strict';
const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { validateOfficialSources } = require('../scripts/lib/validate-official-sources');

function loadConfig() {
  return JSON.parse(readFileSync(require('node:path').join(__dirname, '..', 'config', 'official-sources.json'), 'utf8'));
}

test('config/official-sources.json はスキーマ検証をパスする', () => {
  const config = loadConfig();
  const errors = validateOfficialSources(config);
  assert.deepEqual(errors, []);
});

test('config/official-sources.json の優先度A・9元がstatus=active/draft_scheduleで登録されている', () => {
  const config = loadConfig();
  const priorityA = ['us_bls_fred', 'au_rba', 'us_census', 'gb_ons', 'nz_statsnz', 'ca_statcan', 'au_abs', 'us_ism', 'jp_boj'];
  for (const id of priorityA) {
    const s = config.sources.find((x) => x.id === id);
    assert.ok(s, `優先度Aソース ${id} が見つからない`);
    assert.notEqual(s.status, 'pending_recon', `優先度Aソース ${id} はpending_reconであってはならない`);
  }
});

// task #49（2026-08-15、しょうさん指示の残量監視WARN切り分け）の回帰テスト:
// jp_boj・boe_policy_rate・eurostat_gdpは会合/発表間隔が既定のresidual_monitor_weeks(4週)より
// 長いため、日程データが将来まで確定していても対象週によっては必ず（誤って）WARNが出ていた。
// residual_monitor_weeksを実際の最大間隔以上に引き上げたが、将来schedule[]が更新されて
// 最大間隔がさらに伸びた場合に再びこの問題が起きうる。「設定値が実データの最大間隔を
// 常にカバーしている」ことをここで継続的に保証する
test('残量監視WARNのしきい値調整（task #49）: jp_boj/boe_policy_rate/eurostat_gdpのresidual_monitor_weeksは実scheduleの最大間隔をカバーしている', () => {
  const config = loadConfig();
  for (const id of ['jp_boj', 'boe_policy_rate', 'eurostat_gdp']) {
    const s = config.sources.find((x) => x.id === id);
    assert.ok(s, `${id} が見つからない`);
    const dates = [...new Set((s.schedule || []).map((e) => e.date))].sort();
    let maxGapDays = 0;
    for (let i = 1; i < dates.length; i++) {
      const gap = (new Date(dates[i]) - new Date(dates[i - 1])) / 86400000;
      if (gap > maxGapDays) maxGapDays = gap;
    }
    const coveredDays = s.residual_monitor_weeks * 7;
    assert.ok(
      coveredDays >= maxGapDays,
      `${id}: residual_monitor_weeks=${s.residual_monitor_weeks}週(${coveredDays}日)が実scheduleの最大間隔${maxGapDays}日をカバーしていない`
    );
  }
});

test('validateOfficialSources: sourcesが配列でなければエラーを返す', () => {
  assert.deepEqual(validateOfficialSources({}), ['sources配列が存在しません']);
});

test('validateOfficialSources: id重複を検出する', () => {
  const errors = validateOfficialSources({
    sources: [
      { id: 'x', name_ja: 'X', status: 'active', type: 'weekly_scrape', kinds: ['gdp'], access: { targets: [] }, announce_time_by_kind: {} },
      { id: 'x', name_ja: 'X2', status: 'pending_recon', type: 'weekly_scrape', kinds: ['gdp'], access: { targets: [] }, announce_time_by_kind: {} },
    ],
  });
  assert.ok(errors.some((e) => e.includes('id重複')));
});

test('validateOfficialSources: date_api_fredにfred.releasesが無ければエラー', () => {
  const errors = validateOfficialSources({
    sources: [{ id: 'x', name_ja: 'X', status: 'active', type: 'date_api_fred', kinds: ['cpi'] }],
  });
  assert.ok(errors.some((e) => e.includes('fred.releases')));
});

// structural_health_sentinel: 2026-10-12新設（しょうさん指摘、米小売売上高欠落インシデントの
// フォローアップ）。全kindを他ソースへ移し、ページ自体の構造的健全性のみを監視するセンチネル
// （us_census参照）向けの例外。明示フラグが無い限りkinds:[]は通常どおりエラーのままであることも確認する
test('validateOfficialSources: kinds:[]は通常エラーだが、structural_health_sentinel:trueなら許可される', () => {
  const withoutFlag = validateOfficialSources({
    sources: [{ id: 'x', name_ja: 'X', status: 'active', type: 'weekly_scrape', kinds: [], access: { targets: [] } }],
  });
  assert.ok(withoutFlag.some((e) => e.includes('kindsは1件以上必要')));

  const withFlag = validateOfficialSources({
    sources: [{ id: 'x', name_ja: 'X', status: 'active', type: 'weekly_scrape', kinds: [], structural_health_sentinel: true, access: { targets: [] } }],
  });
  assert.deepEqual(withFlag, []);
});

// 2026-12-05新設（しょうさん決定・案B）: access.known_access_blockの形の検証
test('validateOfficialSources: access.known_access_blockの形が崩れていればエラーを返す', () => {
  const src = (kab, type = 'weekly_scrape') => ({
    sources: [{
      id: 'x', name_ja: 'x', status: 'active', type, kinds: ['official_speech'],
      access: { targets: [{ label: 'a', url: 'https://example.invalid/' }], known_access_block: kab },
      announce_time_by_kind: { official_speech: { tz: 'UTC', local_time: '00:00' } },
      ...(type === 'annual_schedule_config' ? { schedule: [], residual_monitor_weeks: 4 } : {}),
    }],
  });
  const ok = { http_status: 403, since: '2026-12-05', review_after: '2027-01-02', note: '根拠' };
  assert.deepEqual(validateOfficialSources(src(ok)), []);
  const errs = validateOfficialSources(src({ http_status: '403', since: '12/05', note: '' }));
  assert.equal(errs.length, 4, JSON.stringify(errs)); // http_status・since・note・review_after
  assert.ok(validateOfficialSources(src(ok, 'annual_schedule_config')).some((e) => /weekly_scrapeのソースにのみ/.test(e)));
  // 見直し期限が無い・sinceより前の例外は作れない（しょうさん指示2026-12-05）
  assert.ok(validateOfficialSources(src({ ...ok, review_after: undefined })).some((e) => /review_after/.test(e)));
  assert.ok(validateOfficialSources(src({ ...ok, review_after: '2026-12-01' })).some((e) => /review_after/.test(e)));
});

// 2026-12-19: ca_boc_speeches の既知のアクセス拒否（403、2026-12-05〜）の例外は、12/14週・12/21週の生成で続けて
// 取得に成功したため外した（土曜監査の手順どおり）。再び設定するときは、このテストも合わせて直すこと
test('config: ca_boc_speeches の既知のアクセス拒否の例外は外してある（2026-12-19）', () => {
  const boc = loadConfig().sources.find((s) => s.id === 'ca_boc_speeches');
  assert.equal(boc.access.known_access_block, undefined);
  assert.equal(boc.access.targets[0].url, 'https://www.bankofcanada.ca/content_type/speeches/feed/');
});
