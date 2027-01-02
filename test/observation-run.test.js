'use strict';
// 観測モード実行スクリプト（scripts/phase1/observation-run.mjs）の合成データ検証。
// 実アクセスはActions上の本番実行（2026-08-15 08:06 JST予定）でのみ行うため、
// ここでは合成report（runChecks()の戻り値と同じ形）で組み立てロジックのみを検証する。
const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');

const realEventNames = JSON.parse(readFileSync(join(__dirname, '..', 'config', 'event-names.json'), 'utf8')).entries;
const realSourcesConfig = JSON.parse(readFileSync(join(__dirname, '..', 'config', 'official-sources.json'), 'utf8'));
const realImportanceRules = JSON.parse(readFileSync(join(__dirname, '..', 'config', 'importance-rules.json'), 'utf8'));

test('annualEntryToCandidate: announce_time_by_kindのlocal_time+tzからJST時刻を正しく変換する', async () => {
  const { annualEntryToCandidate } = await import('../scripts/phase1/observation-run.mjs');
  const source = {
    id: 'au_rba',
    country: 'AU',
    announce_time_by_kind: { policy_rate: { local_time: '14:30', tz: 'Australia/Sydney' } },
  };
  const importanceRules = { importance_by_kind: { policy_rate: 3 } };
  const c = annualEntryToCandidate({ date: '2026-08-11', kind: 'policy_rate' }, source, importanceRules);
  assert.equal(c.date, '2026-08-11');
  assert.equal(c.time, '13:30'); // AEST(UTC+10)夏時間なし 14:30→JST 13:30
  assert.equal(c.importance, 3);
  assert.equal(c.sourceId, 'au_rba');
});

test('annualEntryToCandidate: announce_time_by_kindが無いkindはtime:nullで返す（構造的に想定されるケース）', async () => {
  const { annualEntryToCandidate } = await import('../scripts/phase1/observation-run.mjs');
  const source = { id: 'x', country: 'XX', announce_time_by_kind: {} };
  const c = annualEntryToCandidate({ date: '2026-08-11', kind: 'unknown_kind' }, source, {});
  assert.equal(c.time, null);
  assert.equal(c.timeNote, 'announce_time_by_kind未設定');
});

// timeEstimated: 2026-10-26追加（しょうさん指摘、GPTの指摘の検証を経てjp_boj policy_rateに適用）。
// announce_time_by_kind側にestimated:trueがある場合のみ候補へ伝播し、他ソースは影響を受けないことを確認する
test('annualEntryToCandidate: announce_time_by_kind.{kind}.estimated:trueはcandidate.timeEstimated:trueになる', async () => {
  const { annualEntryToCandidate } = await import('../scripts/phase1/observation-run.mjs');
  const source = {
    id: 'jp_boj',
    country: 'JP',
    announce_time_by_kind: { policy_rate: { local_time: '12:00', tz: 'Asia/Tokyo', estimated: true } },
  };
  const c = annualEntryToCandidate({ date: '2026-10-30', kind: 'policy_rate' }, source, { importance_by_kind: { policy_rate: 3 } });
  assert.equal(c.time, '12:00');
  assert.equal(c.timeEstimated, true);
});

test('annualEntryToCandidate: estimated未設定（通常の中銀）はtimeEstimated:falseになる（他ソースへの影響なし）', async () => {
  const { annualEntryToCandidate } = await import('../scripts/phase1/observation-run.mjs');
  const source = {
    id: 'au_rba',
    country: 'AU',
    announce_time_by_kind: { policy_rate: { local_time: '14:30', tz: 'Australia/Sydney' } },
  };
  const c = annualEntryToCandidate({ date: '2026-08-11', kind: 'policy_rate' }, source, { importance_by_kind: { policy_rate: 3 } });
  assert.equal(c.timeEstimated, false);
});

test('annualEntryToCandidate: schedule側entry.local_timeで個別上書きされた場合はestimatedを継承しない（個別確定とみなす）', async () => {
  const { annualEntryToCandidate } = await import('../scripts/phase1/observation-run.mjs');
  const source = {
    id: 'jp_boj',
    country: 'JP',
    announce_time_by_kind: { policy_rate: { local_time: '12:00', tz: 'Asia/Tokyo', estimated: true } },
  };
  const c = annualEntryToCandidate(
    { date: '2026-10-30', kind: 'policy_rate', local_time: '11:45', tz: 'Asia/Tokyo' },
    source,
    { importance_by_kind: { policy_rate: 3 } }
  );
  assert.equal(c.time, '11:45');
  assert.equal(c.timeEstimated, false);
});

test('実config: jp_bojのpolicy_rateは引き続きestimated:trueで登録されている（本回帰テストの前提確認）', () => {
  const jpBoj = realSourcesConfig.sources.find((s) => s.id === 'jp_boj');
  assert.equal(jpBoj.announce_time_by_kind.policy_rate.estimated, true);
});

test('annualEntryToCandidate: displayNameはnull（naming.js統合はscripts/lib/build-ledger.jsのresolveRuleGeneratedName側の責務）', async () => {
  const { annualEntryToCandidate } = await import('../scripts/phase1/observation-run.mjs');
  const source = {
    id: 'au_rba',
    country: 'AU',
    announce_time_by_kind: { policy_rate: { local_time: '14:30', tz: 'Australia/Sydney' } },
  };
  const c = annualEntryToCandidate({ date: '2026-08-11', kind: 'policy_rate' }, source, { importance_by_kind: { policy_rate: 3 } });
  assert.equal(c.displayName, null);
});

test('annualEntryToCandidate: jp_bojのopinions_summary/minutes_summaryはsource.scheduleからperiodJaを算出する（既刊2週と一致）', async () => {
  const { annualEntryToCandidate } = await import('../scripts/phase1/observation-run.mjs');
  const source = {
    id: 'jp_boj',
    country: 'JP',
    name_ja: '日本銀行（BOJ）',
    announce_time_by_kind: {
      opinions_summary: { local_time: '08:50', tz: 'Asia/Tokyo' },
      minutes_summary: { local_time: '08:50', tz: 'Asia/Tokyo' },
      policy_rate: { local_time: '12:00', tz: 'Asia/Tokyo' },
    },
    schedule: [
      { date: '2026-06-16', kind: 'policy_rate' },
      { date: '2026-07-31', kind: 'policy_rate' },
      { date: '2026-08-05', kind: 'minutes_summary' },
      { date: '2026-08-10', kind: 'opinions_summary' },
      { date: '2026-09-18', kind: 'policy_rate' },
    ],
  };
  const importanceRules = { importance_by_kind: { opinions_summary: 3, minutes_summary: 2 } };

  const opinions = annualEntryToCandidate({ date: '2026-08-10', kind: 'opinions_summary' }, source, importanceRules);
  assert.equal(opinions.periodJa, '7月30・31日開催分');

  const minutes = annualEntryToCandidate({ date: '2026-08-05', kind: 'minutes_summary' }, source, importanceRules);
  assert.equal(minutes.periodJa, '2026年6月15日・16日開催分');
});

test('annualEntryToCandidate: jp_boj以外・opinions/minutes以外のkindはperiodJa:null', async () => {
  const { annualEntryToCandidate } = await import('../scripts/phase1/observation-run.mjs');
  const rbaSource = { id: 'au_rba', country: 'AU', announce_time_by_kind: {}, schedule: [] };
  const c1 = annualEntryToCandidate({ date: '2026-08-11', kind: 'policy_rate' }, rbaSource, {});
  assert.equal(c1.periodJa, null);

  const bojSource = { id: 'jp_boj', country: 'JP', announce_time_by_kind: {}, schedule: [] };
  const c2 = annualEntryToCandidate({ date: '2026-08-11', kind: 'policy_rate' }, bojSource, {});
  assert.equal(c2.periodJa, null);
});

test('buildObservationSummary: thisWeek由来とmatchedEntries由来の候補を統合し、★★★のみ停止窓を計算する', async () => {
  const { buildObservationSummary } = await import('../scripts/phase1/observation-run.mjs');
  const report = {
    targetWeek: { start: '2026-08-17', end: '2026-08-21' },
    outcome: { status: 'OK' },
    residualWarnings: [],
    recurringMissingWarnings: [],
    results: [
      {
        id: 'us_bls_fred',
        ok: true,
        thisWeek: [
          { date: '2026-08-19', time: '21:30', kind: 'cpi', country: 'US', importance: 3, displayName: '消費者物価指数（CPI）' },
        ],
      },
      {
        id: 'au_rba',
        ok: true,
        matchedEntries: [{ date: '2026-08-18', kind: 'policy_rate' }],
      },
      { id: 'nz_statsnz', ok: false, skipped: false, reason: 'テスト用失敗' },
      { id: 'cn_pmi', skipped: true, reason: 'pending_recon' },
    ],
  };
  const sourcesConfig = {
    sources: [
      { id: 'au_rba', country: 'AU', announce_time_by_kind: { policy_rate: { local_time: '14:30', tz: 'Australia/Sydney' } } },
    ],
  };
  const importanceRules = { importance_by_kind: { policy_rate: 3 } };

  const summary = buildObservationSummary(report, sourcesConfig, importanceRules);
  assert.equal(summary.candidateCount, 2);
  assert.equal(summary.star3Count, 2);
  assert.equal(summary.star3TimedCount, 2);
  assert.ok(summary.haltByDate['2026-08-19']);
  assert.ok(summary.haltByDate['2026-08-18']);
  assert.equal(summary.haltByDate['2026-08-19'].windowCount, 1);
  // CPI 21:30 -> 停止開始目安 09:30-17:30（4〜12時間前）
  assert.equal(summary.haltByDate['2026-08-19'].windows[0].displayStart, '09:30');
  assert.equal(summary.haltByDate['2026-08-19'].windows[0].displayEnd, '17:30');
  // skippedは候補に含まれない
  assert.ok(!summary.candidates.some((c) => c.sourceId === 'cn_pmi'));
});

test('buildObservationSummary: annual_schedule_config型のmatchedEntriesはJST変換後に対象週をロールオーバーする候補を週末スピルオーバーとして取り込む（2026-10-03発見、2026-11-14是正、ca_ivey実例）', async () => {
  // ca_ivey（Ivey PMI、annual_schedule_config型）の実設定: 2026-11-06（対象週最終日=金）
  // 10:00 America/Toronto（EST、夏時間終了後）で発表 → UTC 15:00 → JST 2026-11-07T00:00:00+09:00（土）。
  // harness.mjsのcheckAnnualScheduleSourceはscheduleのローカル日付（2026-11-06）で対象週内と
  // 判定してmatchedEntriesに含めるが、JST変換後は対象週（〜11/6）の翌日（土）にロールオーバーする。
  // 2026-10-03時点の修正はisWithinWeekのみの再チェックで除外する方式だったが、2026-11-14
  // （11/16週、米ミシガン大学消費者信頼感指数[FRED経路]のHOLD対応と同時に発覚）: これは
  // 週末スピルオーバー（金曜NY市場クローズ前の発表として金曜カードへ掲載する既存の仕組み）の
  // 対象外にされてしまい、★★発表が無警告のまま丸ごと取りこぼされる潜在バグだった。
  // weekly_scrape型・FRED型と同じapplyWeekendSpillover()を適用し、対象週の翌日（土）扱いで
  // 候補へ残しisWeekendSpillover:trueを付けることを確認する
  const { buildObservationSummary } = await import('../scripts/phase1/observation-run.mjs');
  const report = {
    targetWeek: { start: '2026-11-02', end: '2026-11-06' },
    outcome: { status: 'OK' },
    residualWarnings: [],
    recurringMissingWarnings: [],
    results: [
      {
        id: 'ca_ivey',
        ok: true,
        matchedEntries: [{ date: '2026-11-06', kind: 'pmi_ism' }],
      },
    ],
  };
  const sourcesConfig = {
    sources: [
      {
        id: 'ca_ivey',
        country: 'CA',
        announce_time_by_kind: { pmi_ism: { local_time: '10:00', tz: 'America/Toronto' } },
      },
    ],
  };
  const importanceRules = { importance_by_kind: { pmi_ism: 2 } };

  const summary = buildObservationSummary(report, sourcesConfig, importanceRules);
  assert.equal(summary.candidateCount, 1);
  const candidate = summary.candidates.find((c) => c.sourceId === 'ca_ivey');
  assert.ok(candidate, JSON.stringify(summary.candidates));
  assert.equal(candidate.date, '2026-11-07');
  assert.equal(candidate.time, '00:00');
  assert.equal(candidate.isWeekendSpillover, true);
});

// 2027-01-02追加（1/4週の監査）: 米東部の金曜10:00の発表は日本時間で土0:00になる。手動登録でもFRED・年間予定と
// 同じ「金曜のカードに翌日扱いで載せる」印（isWeekendSpillover）が付くことを確認する（無いと生成がHOLDする）
test('buildObservationSummary: 手動登録にも週末スピルオーバーの印が付く（対象週内の候補には付かない）', async () => {
  const { buildObservationSummary } = await import('../scripts/phase1/observation-run.mjs');
  const base = { country: 'US', importance: 2, source_note: 'x', registered_by: 'x', registered_at: '2027-01-02' };
  const manualEventsConfig = { entries: [
    { ...base, id: 'jolts', date: '2027-01-05', local_time: '10:00', tz: 'America/New_York', kind: 'employment_indicator', display_name: 'JOLTS' },
    { ...base, id: 'umich', date: '2027-01-08', local_time: '10:00', tz: 'America/New_York', kind: 'sentiment', display_name: 'ミシガン' },
    { ...base, id: 'late', date: '2027-01-08', local_time: '18:00', tz: 'America/New_York', kind: 'x', display_name: '市場クローズ後' },
    { ...base, id: 'untimed', date: '2027-01-08', kind: 'y', display_name: '時刻未定' },
  ] };
  const report = { targetWeek: { start: '2027-01-04', end: '2027-01-08' }, outcome: { status: 'OK', reasons: [] }, results: [], residualWarnings: [], recurringMissingWarnings: [] };
  const byName = Object.fromEntries(buildObservationSummary(report, { sources: [] }, {}, manualEventsConfig).candidates.map((c) => [c.displayName, c]));
  assert.deepEqual([byName.JOLTS.date, byName.JOLTS.time, Boolean(byName.JOLTS.isWeekendSpillover)], ['2027-01-06', '00:00', false]);
  assert.deepEqual([byName['ミシガン'].date, byName['ミシガン'].time, byName['ミシガン'].isWeekendSpillover], ['2027-01-09', '00:00', true]);
  // ニューヨークの金曜17:00より後の登録は印を付けず、黙って落としもしない（突合で気づけるようにする）
  assert.deepEqual([byName['市場クローズ後'].date, Boolean(byName['市場クローズ後'].isWeekendSpillover)], ['2027-01-09', false]);
  assert.equal(Boolean(byName['時刻未定'].isWeekendSpillover), false);
});

test('buildObservationSummary: manualEventsConfigの対象週内entriesを他ソースと同列の候補として取り込む', async () => {
  const { buildObservationSummary } = await import('../scripts/phase1/observation-run.mjs');
  const report = {
    targetWeek: { start: '2026-08-17', end: '2026-08-21' },
    outcome: { status: 'OK' },
    residualWarnings: [],
    recurringMissingWarnings: [],
    results: [],
  };
  const manualEventsConfig = {
    entries: [
      {
        id: 'rba-testimony-2026-08',
        date: '2026-08-18',
        local_time: '08:30',
        tz: 'Australia/Sydney',
        country: 'AU',
        kind: 'testimony',
        display_name: 'ブロックRBA総裁：下院経済委員会への出席',
        importance: 3,
        source_note: 'aph.gov.au確認',
        registered_by: 'しょうさん',
        registered_at: '2026-08-15',
      },
      {
        id: 'out-of-week',
        date: '2026-09-01',
        local_time: '08:30',
        tz: 'Australia/Sydney',
        country: 'AU',
        kind: 'testimony',
        display_name: '対象週外イベント（含まれてはいけない）',
        importance: 3,
        source_note: 'test',
        registered_by: 'test',
        registered_at: '2026-08-15',
      },
    ],
  };
  const summary = buildObservationSummary(report, { sources: [] }, {}, manualEventsConfig);
  assert.equal(summary.candidateCount, 1);
  assert.equal(summary.candidates[0].sourceId, 'manual');
  assert.equal(summary.candidates[0].displayName, 'ブロックRBA総裁：下院経済委員会への出席');
  assert.ok(!summary.candidates.some((c) => c.displayName?.includes('含まれてはいけない')));
});

// task #38実ネットワーク検証（しょうさん指摘2026-08-15）の回帰テスト: ca_statcanは登録済み
// ソースだったがCPI・GDPがkind未登録のため名称解決できなかった（8/17週のCA CPI=8/17発表分が
// まさにその欠損事例）。config/official-sources.json・config/event-names.jsonの実データを使い、
// annualEntryToCandidate経由でCA CPI/GDPの名称が正しく解決されることを確認する
test('annualEntryToCandidate: CA CPI/GDP(月次)が実configから名称解決できる（8/17週の欠損事例の回帰テスト）', async () => {
  const { annualEntryToCandidate } = await import('../scripts/phase1/observation-run.mjs');
  const source = realSourcesConfig.sources.find((s) => s.id === 'ca_statcan');
  const importanceRules = { importance_by_kind: { cpi: 3, gdp: 3 } };

  const cpiCandidate = annualEntryToCandidate({ date: '2026-08-17', kind: 'cpi' }, source, importanceRules, realEventNames);
  assert.equal(cpiCandidate.displayName, '消費者物価指数（CPI）');
  assert.equal(cpiCandidate.time, '21:30'); // 08:30 America/Toronto(EDT, UTC-4) → JST

  const gdpCandidate = annualEntryToCandidate({ date: '2026-08-28', kind: 'gdp' }, source, importanceRules, realEventNames);
  assert.equal(gdpCandidate.displayName, '国内総生産（GDP）');
});

// task #41-1（しょうさん承認済み国×kindマトリクス）の回帰テスト: FOMC議事録・RBA議事要旨を
// 既存の中銀ソース（新規フェッチ不要・会合日程から固定オフセットで算出）へ追加した。
// 2026-07-29のFOMC会合→米東部時間2026-08-19 14:00の議事録公表は、まさに8/17週の欠損事例
// （しょうさん指摘）そのもの（JST変換すると日付繰り上がりで2026-08-20 03:00になる。下記参照）。
// minutes_summaryはSPEC §4.2の規則生成kindのため、displayNameの解決はannualEntryToCandidate
// （resolveAnnualDictionaryName経由）ではなくresolveRuleGeneratedName（scripts/lib/build-ledger.js）
// の責務（RULE_GENERATED_KINDSにより常にnullを返す。36行目「displayNameはnull」テスト参照）。
// 2026-08-15: 当初annualEntryToCandidate側でdisplayNameを検証する誤ったテストを書いており
// （resolveAnnualDictionaryNameがminutes_summaryを解決しないため失敗）、責務どおりに修正した際、
// c.dateの期待値も誤り（JST日付繰り上がりを考慮していなかった）と判明したため合わせて修正した
test('annualEntryToCandidate + resolveRuleGeneratedName: FOMC議事録（US minutes_summary）が実configから正しく組み立てられる（8/17週の欠損事例の回帰テスト）', async () => {
  const { annualEntryToCandidate } = await import('../scripts/phase1/observation-run.mjs');
  const { resolveRuleGeneratedName } = require('../scripts/lib/build-ledger');
  const source = realSourcesConfig.sources.find((s) => s.id === 'us_frb_policy_rate');
  const importanceRules = { importance_by_kind: { minutes_summary: 2 }, country_overrides: [{ kind: 'minutes_summary', country: 'US', importance: 3 }] };
  const entry = source.schedule.find((e) => e.kind === 'minutes_summary' && e.date === '2026-08-19');
  assert.ok(entry, '2026-08-19のFOMC議事録scheduleエントリが見つからない');
  const c = annualEntryToCandidate(entry, source, importanceRules, realEventNames);
  assert.equal(c.displayName, null); // rule_generated kindのためresolveAnnualDictionaryNameは対象外
  assert.equal(c.time, '03:00'); // 14:00 ET(EDT, UTC-4、8月はサマータイム中) → 翌日03:00 JST
  assert.equal(c.date, '2026-08-20'); // JST変換で日付が繰り上がる（8/17週内・木曜のまま）
  assert.equal(c.importance, 3); // country_overrides（US/minutes_summary）で★★★
  assert.equal(resolveRuleGeneratedName({ kind: c.kind, country: c.country }, null), 'FOMC議事録');
});

test('annualEntryToCandidate + resolveRuleGeneratedName: RBA議事要旨（AU minutes_summary）が実configから正しく組み立てられる', async () => {
  const { annualEntryToCandidate } = await import('../scripts/phase1/observation-run.mjs');
  const { resolveRuleGeneratedName } = require('../scripts/lib/build-ledger');
  const source = realSourcesConfig.sources.find((s) => s.id === 'au_rba');
  const importanceRules = { importance_by_kind: { minutes_summary: 2 } };
  const entry = source.schedule.find((e) => e.kind === 'minutes_summary' && e.date === '2026-08-25');
  assert.ok(entry, '2026-08-25のRBA議事要旨scheduleエントリが見つからない（8/11会合の2週間後）');
  const c = annualEntryToCandidate(entry, source, importanceRules, realEventNames);
  assert.equal(c.displayName, null); // rule_generated kindのためresolveAnnualDictionaryNameは対象外
  assert.equal(c.importance, 2); // country_overrides無し（既定の★★のまま）
  assert.equal(resolveRuleGeneratedName({ kind: c.kind, country: c.country }, null), 'RBA議事要旨');
});

// task #41-1完了分の回帰テスト: ECB Accounts of the monetary policy meeting・BOC Summary of
// Governing Council Deliberationsは、FOMC/RBAと異なり固定オフセット計算ではなく各中銀が単発
// 告知する実日付をWebSearch経由で個別収録した（config/official-sources.jsonの該当notes参照）。
// ここでは収録した実日付の1件が正しく解決されることを確認する
test('annualEntryToCandidate + resolveRuleGeneratedName: ECB議事要旨（EU minutes_summary）が実configから正しく組み立てられる', async () => {
  const { annualEntryToCandidate } = await import('../scripts/phase1/observation-run.mjs');
  const { resolveRuleGeneratedName } = require('../scripts/lib/build-ledger');
  const source = realSourcesConfig.sources.find((s) => s.id === 'ecb_policy_rate');
  const importanceRules = { importance_by_kind: { minutes_summary: 2 } };
  const entry = source.schedule.find((e) => e.kind === 'minutes_summary' && e.date === '2026-08-27');
  assert.ok(entry, '2026-08-27のECB Accounts scheduleエントリが見つからない（accounts索引ページのnext release表記で確認済み）');
  const c = annualEntryToCandidate(entry, source, importanceRules, realEventNames);
  assert.equal(c.displayName, null); // rule_generated kindのためresolveAnnualDictionaryNameは対象外
  assert.equal(c.time, null); // announce_time_by_kind.minutes_summary未設定（公表時刻がWebSearchで確認できなかったため推測値を入れていない）
  assert.equal(resolveRuleGeneratedName({ kind: c.kind, country: c.country }, null), 'ECB議事要旨');
});

test('annualEntryToCandidate + resolveRuleGeneratedName: BOC議事要旨（CA minutes_summary）が実configから正しく組み立てられる', async () => {
  const { annualEntryToCandidate } = await import('../scripts/phase1/observation-run.mjs');
  const { resolveRuleGeneratedName } = require('../scripts/lib/build-ledger');
  const source = realSourcesConfig.sources.find((s) => s.id === 'boc_policy_rate');
  const importanceRules = { importance_by_kind: { minutes_summary: 2 } };
  const entry = source.schedule.find((e) => e.kind === 'minutes_summary' && e.date === '2026-09-16');
  assert.ok(entry, '2026-09-16のBOC Summary scheduleエントリが見つからない（2026-09-02決定分）');
  const c = annualEntryToCandidate(entry, source, importanceRules, realEventNames);
  assert.equal(c.displayName, null); // rule_generated kindのためresolveAnnualDictionaryNameは対象外
  assert.equal(c.time, '02:30'); // 13:30 ET(EDT, UTC-4) → 翌日02:30 JST
  assert.equal(c.date, '2026-09-17'); // JST変換で日付が繰り上がる
  assert.equal(resolveRuleGeneratedName({ kind: c.kind, country: c.country }, null), 'BOC議事要旨');
});

// task #41-2（しょうさん承認済み国×kindマトリクス）の回帰テスト: 総務省統計局CPI・内閣府GDP・
// 財務省貿易統計を新規annual_schedule_config型ソースとして追加した。3件とも8/17週の欠損事例
// （しょうさん指摘の『日本GDP速報』『日本の全国CPI』『日本 7月貿易統計』）に該当する日付
test('annualEntryToCandidate: 全国消費者物価指数（JP cpi）が実configから名称解決できる（8/17週の欠損事例の回帰テスト）', async () => {
  const { annualEntryToCandidate } = await import('../scripts/phase1/observation-run.mjs');
  const source = realSourcesConfig.sources.find((s) => s.id === 'jp_stat_cpi');
  const importanceRules = { importance_by_kind: { cpi: 3 } };
  const entry = source.schedule.find((e) => e.kind === 'cpi' && e.date === '2026-08-21');
  assert.ok(entry, '2026-08-21のCPI scheduleエントリが見つからない（2026年7月分）');
  const c = annualEntryToCandidate(entry, source, importanceRules, realEventNames);
  assert.equal(c.displayName, '全国消費者物価指数（CPI）');
  assert.equal(c.time, '08:30'); // Asia/TokyoはDST無しのためJSTそのまま
  assert.equal(c.date, '2026-08-21');
});

// task #65（しょうさん指摘、Manus版8/24週突合）の回帰テスト: 全国CPIと同一kind(cpi)・別subtype(tokyo)の
// 東京都区部消費者物価指数（中旬速報値）が正しく名称解決できることを確認する
test('annualEntryToCandidate: 東京都区部消費者物価指数（JP cpi subtype:tokyo）が実configから名称解決できる（Manus版8/24週突合の欠損事例の回帰テスト）', async () => {
  const { annualEntryToCandidate } = await import('../scripts/phase1/observation-run.mjs');
  const source = realSourcesConfig.sources.find((s) => s.id === 'jp_stat_cpi');
  const importanceRules = { importance_by_kind: { cpi: 3 } };
  const entry = source.schedule.find((e) => e.kind === 'cpi' && e.subtype === 'tokyo' && e.date === '2026-08-28');
  assert.ok(entry, '2026-08-28の東京都区部CPI scheduleエントリが見つからない（2026年8月分）');
  const c = annualEntryToCandidate(entry, source, importanceRules, realEventNames);
  assert.equal(c.displayName, '東京都区部消費者物価指数（中旬速報値）');
  assert.equal(c.time, '08:30');
  assert.equal(c.date, '2026-08-28');
  assert.equal(c.importance, 3);

  // 同一週内で全国CPIとは別イベントとして共存できる（subtypeで正しく区別されている）ことも確認する
  const nationalEntry = source.schedule.find((e) => e.kind === 'cpi' && e.subtype === 'national' && e.date === '2026-08-21');
  assert.ok(nationalEntry, '2026-08-21の全国CPI scheduleエントリが見つからない');
  const nationalC = annualEntryToCandidate(nationalEntry, source, importanceRules, realEventNames);
  assert.equal(nationalC.displayName, '全国消費者物価指数（CPI）');
});

test('annualEntryToCandidate: GDP【速報値】（JP gdp）が実configから名称解決できる（8/17週の欠損事例の回帰テスト）', async () => {
  const { annualEntryToCandidate } = await import('../scripts/phase1/observation-run.mjs');
  const source = realSourcesConfig.sources.find((s) => s.id === 'jp_esri_gdp');
  const importanceRules = { importance_by_kind: { gdp: 3 } };
  const entry = source.schedule.find((e) => e.kind === 'gdp' && e.date === '2026-08-17');
  assert.ok(entry, '2026-08-17のGDP scheduleエントリが見つからない（2026年04-06月期1次速報）');
  const c = annualEntryToCandidate(entry, source, importanceRules, realEventNames);
  assert.equal(c.displayName, 'GDP【速報値】');
  assert.equal(c.time, '08:50');
  assert.equal(c.date, '2026-08-17');
});

test('annualEntryToCandidate: 貿易収支（JP trade_balance）が実configから名称解決できる（8/17週の欠損事例の回帰テスト。2026-08-15ライブ検証で時刻08:50が確定した）', async () => {
  const { annualEntryToCandidate } = await import('../scripts/phase1/observation-run.mjs');
  const source = realSourcesConfig.sources.find((s) => s.id === 'jp_customs_trade');
  const importanceRules = { importance_by_kind: { trade_balance: 2 } };
  const entry = source.schedule.find((e) => e.kind === 'trade_balance' && e.date === '2026-08-20');
  assert.ok(entry, '2026-08-20の貿易統計scheduleエントリが見つからない（2026年7月分）');
  const c = annualEntryToCandidate(entry, source, importanceRules, realEventNames);
  assert.equal(c.displayName, '貿易収支');
  assert.equal(c.time, '08:50'); // ライブ検証（task #41、2026-08-15）でcalend.htmの表組みヘッダー『月分』列=午前8時50分を直接確認し確定
});

// task #50/51（2026-08-15、しょうさんのManus突合指摘）の回帰テスト: ca_statcanは登録済みだが
// retail_sales（小売売上高）がkind未登録のため8/21発表分が欠落していた
test('annualEntryToCandidate: 小売売上高（CA retail_sales）が実configから名称解決できる（8/17週の欠損事例の回帰テスト）', async () => {
  const { annualEntryToCandidate } = await import('../scripts/phase1/observation-run.mjs');
  const source = realSourcesConfig.sources.find((s) => s.id === 'ca_statcan');
  const importanceRules = { importance_by_kind: { retail_sales: 3 } };
  const entry = source.schedule.find((e) => e.kind === 'retail_sales' && e.date === '2026-08-21');
  assert.ok(entry, '2026-08-21のCA小売売上高scheduleエントリが見つからない（2026年6月分）');
  const c = annualEntryToCandidate(entry, source, importanceRules, realEventNames);
  assert.equal(c.displayName, '小売売上高＆【除自動車】');
  assert.equal(c.time, '21:30'); // 08:30 America/Toronto → 21:30 JST（既存4kindと同一のStatCan標準発表時刻）
});

// task #50/52（2026-08-15、しょうさんのDE国追加指摘）の回帰テスト: ZEW景況感指数（de_zew）が
// 実configから名称解決でき、8/17週該当分（2026-08-18）のJST時刻が正しく計算できることを確認する
test('annualEntryToCandidate: ZEW景況感指数（DE sentiment）が実configから名称解決できる（DE国追加・8/17週該当分）', async () => {
  const { annualEntryToCandidate } = await import('../scripts/phase1/observation-run.mjs');
  const source = realSourcesConfig.sources.find((s) => s.id === 'de_zew');
  assert.ok(source, 'de_zewソースが見つからない');
  const importanceRules = { importance_by_kind: { sentiment: 2 }, country_overrides: [{ kind: 'sentiment', country: 'DE', importance: 3 }] };
  const entry = source.schedule.find((e) => e.date === '2026-08-18');
  assert.ok(entry, '2026-08-18のZEW scheduleエントリが見つからない（8/17週該当分）');
  const c = annualEntryToCandidate(entry, source, importanceRules, realEventNames);
  assert.equal(c.displayName, 'ZEW景況感指数');
  assert.equal(c.time, '18:05'); // 11:05 Europe/Berlin（8月はCEST=UTC+2）→ 18:05 JST
  assert.equal(c.importance, 3); // country_overridesでsentimentの既定値(★★)から引き上げ
});

// task #41-3（しょうさん承認済み国×kindマトリクス）の回帰テスト: Eurostat HICP・GDP速報値、
// EU/GBフラッシュPMIを新規annual_schedule_config型ソースとして追加した
test('annualEntryToCandidate: 消費者物価指数（HICP）（EU cpi）が実configから名称解決できる（時刻はEurostat自身のld+json datePublishedで確定）', async () => {
  const { annualEntryToCandidate } = await import('../scripts/phase1/observation-run.mjs');
  const source = realSourcesConfig.sources.find((s) => s.id === 'eurostat_hicp');
  const importanceRules = { importance_by_kind: { cpi: 3 } };
  const entry = source.schedule.find((e) => e.kind === 'cpi' && e.date === '2026-07-31');
  assert.ok(entry, '2026-07-31のHICP速報値scheduleエントリが見つからない（2026年7月分）');
  const c = annualEntryToCandidate(entry, source, importanceRules, realEventNames);
  assert.equal(c.displayName, '消費者物価指数（HICP）');
  // 2026-08-29是正（しょうさん指摘）: 旧値15:00 CETはECBの季節調整版ページ由来の誤りだった。
  // .eurostat-embargo-recon実測でEurostatニュースリリース本文のld+json datePublishedを直接確認し、
  // 11:00 CET/CESTが正しい公表時刻と判明（zonedWallTimeToJst(2026,7,31,11,0,'Europe/Berlin')で
  // 18:00 JSTと確認済み）
  assert.equal(c.time, '18:00');
  assert.equal(c.date, '2026-07-31');
});

test('annualEntryToCandidate: 消費者物価指数（HICP）（EU cpi）8月分以降の新規追加分も名称解決できる', async () => {
  const { annualEntryToCandidate } = await import('../scripts/phase1/observation-run.mjs');
  const source = realSourcesConfig.sources.find((s) => s.id === 'eurostat_hicp');
  const importanceRules = { importance_by_kind: { cpi: 3 } };
  const entry = source.schedule.find((e) => e.kind === 'cpi' && e.date === '2026-09-01');
  assert.ok(entry, '2026-09-01のHICP速報値scheduleエントリが見つからない（2026年8月分）');
  const c = annualEntryToCandidate(entry, source, importanceRules, realEventNames);
  assert.equal(c.displayName, '消費者物価指数（HICP）');
  assert.equal(c.time, '18:00'); // 11:00 CEST → 同日18:00 JST（しょうさん自身の計算とも一致）
});

test('annualEntryToCandidate: GDP【速報値】（EU gdp）が実configから名称解決できる（8/10週の既刊fixtureと重なる実例）', async () => {
  const { annualEntryToCandidate } = await import('../scripts/phase1/observation-run.mjs');
  const source = realSourcesConfig.sources.find((s) => s.id === 'eurostat_gdp');
  const importanceRules = { importance_by_kind: { gdp: 3 } };
  const entry = source.schedule.find((e) => e.kind === 'gdp' && e.date === '2026-08-14');
  assert.ok(entry, '2026-08-14のGDP統合速報scheduleエントリが見つからない（2026年04-06月期）');
  const c = annualEntryToCandidate(entry, source, importanceRules, realEventNames);
  assert.equal(c.displayName, 'GDP【速報値】');
  // 2026-08-29追加（しょうさん指摘、eurostat_hicpと同じ疑いの確認）: .eurostat-embargo-recon実測で
  // GDPニュースリリース本文のld+json datePublishedも11:00 CET/CESTと確認できたため、
  // announce_time_by_kind.gdpを新設した（旧: 未設定でtime:null）
  assert.equal(c.time, '18:00'); // 11:00 CEST → 同日18:00 JST
});

// task #46（2026-08-15、しょうさん指示の経路A/B）の回帰テスト: EurostatのSPAカレンダーを迂回し、
// 経路A(QNA_release_calendar.pdf・年間骨格)と経路B(ニュースリリース本文のNext release記載)を
// ライブ検証してeurostat_gdpのschedule 2026Q3・Q4分を新規追加した
test('annualEntryToCandidate: GDP【速報値】（EU gdp）2026Q3分（経路A・B両方で確認済み）も名称解決できる', async () => {
  const { annualEntryToCandidate } = await import('../scripts/phase1/observation-run.mjs');
  const source = realSourcesConfig.sources.find((s) => s.id === 'eurostat_gdp');
  const importanceRules = { importance_by_kind: { gdp: 3 } };
  const entry = source.schedule.find((e) => e.kind === 'gdp' && e.date === '2026-11-13');
  assert.ok(entry, '2026-11-13のGDP統合速報scheduleエントリが見つからない（2026年07-09月期、task #46で新規追加）');
  const c = annualEntryToCandidate(entry, source, importanceRules, realEventNames);
  assert.equal(c.displayName, 'GDP【速報値】');
  assert.equal(c.time, '19:00'); // 11:00 CET（11月は冬時間） → 同日19:00 JST
});

// GB pmi_ismは既存の建設業PMI（gb_construction_pmi、subtype:construction）とkind衝突するため、
// resolveAnnualDictionaryNameのsubtype照合による曖昧性解消（task #41-3で一般化）が正しく機能し、
// 両者が別々の表示名に解決されることを確認する
test('annualEntryToCandidate: 英フラッシュPMI（GB pmi_ism, subtype:flash）が建設業PMI（subtype:construction）と混同されずに名称解決できる', async () => {
  const { annualEntryToCandidate } = await import('../scripts/phase1/observation-run.mjs');
  const source = realSourcesConfig.sources.find((s) => s.id === 'gb_flash_pmi');
  const importanceRules = { importance_by_kind: { pmi_ism: 2 } };
  // task #53で規則生成方式へ切替、schedule収録範囲が2026-08〜2027-11へ変更（2026-07-24は収録外）
  const entry = source.schedule.find((e) => e.kind === 'pmi_ism' && e.date === '2026-08-21');
  assert.ok(entry, '2026-08-21のフラッシュPMI scheduleエントリが見つからない');
  assert.equal(entry.subtype, 'flash');
  const c = annualEntryToCandidate(entry, source, importanceRules, realEventNames);
  assert.equal(c.displayName, '英フラッシュPMI（製造業＆サービス業）');
});

test('annualEntryToCandidate: ユーロ圏フラッシュPMI（EU pmi_ism）が実configから名称解決できる', async () => {
  const { annualEntryToCandidate } = await import('../scripts/phase1/observation-run.mjs');
  const source = realSourcesConfig.sources.find((s) => s.id === 'eu_flash_pmi');
  const importanceRules = { importance_by_kind: { pmi_ism: 2 } };
  const entry = source.schedule.find((e) => e.kind === 'pmi_ism' && e.date === '2026-08-21');
  assert.ok(entry, '2026-08-21のフラッシュPMI scheduleエントリが見つからない');
  const c = annualEntryToCandidate(entry, source, importanceRules, realEventNames);
  assert.equal(c.displayName, 'ユーロ圏フラッシュPMI（製造業＆サービス業）');
});

test('annualEntryToCandidate: 独フラッシュPMI（DE pmi_ism、task #53新規追加）が実configから名称解決できる', async () => {
  const { annualEntryToCandidate } = await import('../scripts/phase1/observation-run.mjs');
  const source = realSourcesConfig.sources.find((s) => s.id === 'de_flash_pmi');
  assert.ok(source, 'de_flash_pmiがofficial-sources.jsonに見つからない');
  const importanceRules = { importance_by_kind: { pmi_ism: 2 } };
  const entry = source.schedule.find((e) => e.kind === 'pmi_ism' && e.date === '2026-08-21');
  assert.ok(entry, '2026-08-21のフラッシュPMI scheduleエントリが見つからない');
  const c = annualEntryToCandidate(entry, source, importanceRules, realEventNames);
  assert.equal(c.displayName, '独フラッシュPMI（製造業＆サービス業）');
});

test('DE/EU/GBフラッシュPMIは全て同一暦日（8/21）に発表される（task #53の規則検証どおり同一調査元・同日エンバーゴ）', async () => {
  const { annualEntryToCandidate } = await import('../scripts/phase1/observation-run.mjs');
  const importanceRules = { importance_by_kind: { pmi_ism: 2 } };
  for (const id of ['de_flash_pmi', 'eu_flash_pmi', 'gb_flash_pmi']) {
    const source = realSourcesConfig.sources.find((s) => s.id === id);
    const entry = source.schedule.find((e) => e.date === '2026-08-21');
    assert.ok(entry, `${id}: 2026-08-21のscheduleエントリが見つからない`);
  }
});

// task #41-4（しょうさん承認済み国×kindマトリクス、着手順4・最後）の回帰テスト:
// NZ CPI/GDP・AU GDP・CN 3件を実装した。これでtask #41完了条件（国×kindマトリクス全件充足）を満たす
test('annualEntryToCandidate: 消費者物価指数（CPI）（NZ cpi）が実configから名称解決できる', async () => {
  const { annualEntryToCandidate } = await import('../scripts/phase1/observation-run.mjs');
  const source = realSourcesConfig.sources.find((s) => s.id === 'nz_stats_cpi');
  const importanceRules = { importance_by_kind: { cpi: 3 } };
  const entry = source.schedule.find((e) => e.kind === 'cpi' && e.date === '2026-07-21');
  assert.ok(entry, '2026-07-21のCPI scheduleエントリが見つからない（2026年6月期）');
  const c = annualEntryToCandidate(entry, source, importanceRules, realEventNames);
  assert.equal(c.displayName, '消費者物価指数（CPI）');
  assert.equal(c.time, '07:45'); // 10:45 NZST(2026-07-21は冬時間、UTC+12) → 同日07:45 JST
  assert.equal(c.date, '2026-07-21');
});

test('annualEntryToCandidate: GDP（NZ gdp）が実configから名称解決できる', async () => {
  const { annualEntryToCandidate } = await import('../scripts/phase1/observation-run.mjs');
  const source = realSourcesConfig.sources.find((s) => s.id === 'nz_stats_gdp');
  const importanceRules = { importance_by_kind: { gdp: 3 } };
  const entry = source.schedule.find((e) => e.kind === 'gdp' && e.date === '2026-06-18');
  assert.ok(entry, '2026-06-18のGDP scheduleエントリが見つからない（2026年3月期）');
  const c = annualEntryToCandidate(entry, source, importanceRules, realEventNames);
  assert.equal(c.displayName, 'GDP');
});

test('classifyRowKind経由: GDP（AU gdp）がau_absの新規kindsエントリとevent-names.jsonのmatchで分類できる', async () => {
  // au_absはweekly_scrape型のためhardcoded scheduleではなくclassifyRowKind（harness.mjs）の
  // match keyword経由で分類される。ここではevent-names.jsonのmatch定義自体を直接検証する
  const auGdpEntry = realEventNames.find((e) => e.country === 'AU' && e.kind === 'gdp');
  assert.ok(auGdpEntry, 'AU:gdpのevent-names.jsonエントリが見つからない');
  assert.ok(
    auGdpEntry.match.some((k) => 'australian national accounts: national income, expenditure and product'.includes(k.toLowerCase())),
    'ABS公式タイトルがmatchキーワードに一致しない'
  );
  const auAbsSource = realSourcesConfig.sources.find((s) => s.id === 'au_abs');
  assert.ok(auAbsSource.kinds.includes('gdp'), 'au_abs.kindsにgdpが登録されていない');
});

// 2026-09-19追加（しょうさん指摘、9/21週監査で発覚した実バグの回帰テスト）: 従来のmatch
// ["australian national accounts"]は、ABS公式の別リリース「Australian National Accounts:
// Finance and Wealth」（家計・法人の資産・負債＝国富統計。GDPとは別物）まで同じ接頭辞を持つため
// 誤ってgdp kindに分類してしまっていた（au-gdp-2026-09-24として誤登録された実例）。
// GitHub Actions実ネットワーク経由の再実測（source-recon-n.mjs、Actions run 35434060896）で
// 2026年通期はこの2リリースしか「national accounts」を含まないことを確認済み。
// matchをGDP本体固有の部分文字列へ絞り込み、Finance and Wealthは誤って一致しないことを確認する
test('classifyRowKind経由: AU gdpのmatchは「Australian National Accounts: Finance and Wealth」（別リリース）には一致しない', () => {
  const auGdpEntry = realEventNames.find((e) => e.country === 'AU' && e.kind === 'gdp');
  const financeAndWealthTitle = 'australian national accounts: finance and wealth';
  assert.ok(
    !auGdpEntry.match.some((k) => financeAndWealthTitle.includes(k.toLowerCase())),
    'Finance and Wealth（GDPとは別のABSリリース）がgdpのmatchキーワードに誤って一致してしまう'
  );
});

test('annualEntryToCandidate: 鉱工業生産指数・小売売上高・GDP（CN）が実configから名称解決できる', async () => {
  const { annualEntryToCandidate } = await import('../scripts/phase1/observation-run.mjs');
  const source = realSourcesConfig.sources.find((s) => s.id === 'cn_nbs_data');
  const importanceRules = { importance_by_kind: { industrial_production: 3, retail_sales: 3, gdp: 3 } };

  const ipEntry = source.schedule.find((e) => e.kind === 'industrial_production' && e.date === '2026-04-16');
  assert.ok(ipEntry, '2026-04-16の鉱工業生産scheduleエントリが見つからない（2026年3月分）');
  const ipCandidate = annualEntryToCandidate(ipEntry, source, importanceRules, realEventNames);
  assert.equal(ipCandidate.displayName, '鉱工業生産指数');

  const rsEntry = source.schedule.find((e) => e.kind === 'retail_sales' && e.date === '2026-04-16');
  const rsCandidate = annualEntryToCandidate(rsEntry, source, importanceRules, realEventNames);
  assert.equal(rsCandidate.displayName, '小売売上高');

  const gdpEntry = source.schedule.find((e) => e.kind === 'gdp' && e.date === '2026-04-16');
  const gdpCandidate = annualEntryToCandidate(gdpEntry, source, importanceRules, realEventNames);
  assert.equal(gdpCandidate.displayName, 'GDP');
  // 2026-01-19（Q4/通年GDP・12月分IP/小売）・2026-03-16（1-2月統合分IP/小売）等、同日3イベントが
  // 想定どおり収録されていることも確認する
  const jan19Entries = source.schedule.filter((e) => e.date === '2026-01-19');
  assert.deepEqual(jan19Entries.map((e) => e.kind).sort(), ['gdp', 'industrial_production', 'retail_sales']);
});

test('renderText: outcome・候補一覧・停止目安を含むテキストを生成する（例外を投げない）', async () => {
  const { buildObservationSummary, renderText } = await import('../scripts/phase1/observation-run.mjs');
  const report = {
    targetWeek: { start: '2026-08-17', end: '2026-08-21' },
    outcome: { status: 'HOLD', reason: 'テスト理由' },
    residualWarnings: [{ id: 'us_ism', reason: 'テストWARN' }],
    recurringMissingWarnings: ['定例欠落テスト'],
    results: [{ id: 'x', skipped: true, reason: 'テスト' }],
  };
  const summary = buildObservationSummary(report, { sources: [] }, {});
  const text = renderText(summary);
  assert.match(text, /HOLD/);
  assert.match(text, /テストWARN/);
  assert.match(text, /定例欠落テスト/);
  assert.match(text, /対象週に時刻判明済みの★★★候補なし/);
});

// task #94フォローアップ（2026-09-19、us_flash_pmi新設）: US×pmi_ismは既にISM向けに
// country_overridesで★★★昇格済みだが、米フラッシュPMI（subtype:flash）はDE/EU/GBと同じ
// 理由で★★据え置きが必要（scripts/lib/importance.jsのsubtype優先ロジック回帰テスト）。
// 実configを使い、ISM（subtype:manufacturing）は従来どおり★★★、米フラッシュPMI
// （subtype:flash）は★★になることを確認する
test('annualEntryToCandidate: 実configで米フラッシュPMI（subtype:flash）はISMの★★★昇格に巻き込まれず★★のまま', async () => {
  const { annualEntryToCandidate } = await import('../scripts/phase1/observation-run.mjs');
  const flashSource = realSourcesConfig.sources.find((s) => s.id === 'us_flash_pmi');
  const ismSource = realSourcesConfig.sources.find((s) => s.id === 'us_ism');
  assert.ok(flashSource.schedule.some((e) => e.date === '2026-09-23'), '2026-09-23がus_flash_pmi.scheduleに存在するはず');

  const flashCandidate = annualEntryToCandidate({ date: '2026-09-23', kind: 'pmi_ism', subtype: 'flash' }, flashSource, realImportanceRules, realEventNames);
  assert.equal(flashCandidate.importance, 2, '米フラッシュPMIはISMの★★★昇格に巻き込まれず★★のはず');
  assert.equal(flashCandidate.displayName, '米フラッシュPMI（製造業＆サービス業）');

  const ismCandidate = annualEntryToCandidate({ date: '2026-09-01', kind: 'pmi_ism', subtype: 'manufacturing' }, ismSource, realImportanceRules, realEventNames);
  assert.equal(ismCandidate.importance, 3, 'ISM製造業PMIは従来どおり★★★のはず');
  assert.equal(ismCandidate.displayName, 'ISM製造業景況指数');
});

// task #94フォローアップ（2026-09-19、us_eia_petroleum新設）: 実configから名称・重要度・
// 祝日シフト日程が正しく解決されることを確認する
test('annualEntryToCandidate: 実configで米EIA週間石油在庫統計の名称・重要度・祝日シフトが正しく解決される', async () => {
  const { annualEntryToCandidate } = await import('../scripts/phase1/observation-run.mjs');
  const source = realSourcesConfig.sources.find((s) => s.id === 'us_eia_petroleum');
  assert.ok(source, 'us_eia_petroleumがconfig/official-sources.jsonに存在するはず');

  // 通常週（今週、9/23水曜）。source.scheduleの実エントリを使う（entry.local_time上書きが
  // 無い通常週はsource.announce_time_by_kind側の10:30を使うはず）
  const normalEntry = source.schedule.find((e) => e.date === '2026-09-23');
  assert.ok(normalEntry, '2026-09-23がscheduleに存在するはず');
  const normalCandidate = annualEntryToCandidate(normalEntry, source, realImportanceRules, realEventNames);
  assert.equal(normalCandidate.displayName, '米EIA週間石油在庫統計');
  assert.equal(normalCandidate.importance, 2);
  assert.equal(normalCandidate.time, '23:30'); // 10:30 America/New_York(EDT, UTC-4) → JST

  // レイバーデー週（木曜9/10へシフト、entry.local_time:"12:00"で上書きされるはず）
  const holidayEntry = source.schedule.find((e) => e.date === '2026-09-10');
  assert.ok(holidayEntry, '2026-09-10（レイバーデー週シフト分）がscheduleに存在するはず');
  assert.equal(holidayEntry.local_time, '12:00', 'schedule側でlocal_timeが上書きされているはず');
  const holidayCandidate = annualEntryToCandidate(holidayEntry, source, realImportanceRules, realEventNames);
  assert.equal(holidayCandidate.date, '2026-09-11'); // 12:00 EDT(UTC-4)=16:00 UTC→翌日01:00 JST
  assert.equal(holidayCandidate.time, '01:00');
});
