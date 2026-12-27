'use strict';
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { buildLedger, candidateToLedgerEvent, resolveRuleGeneratedName, resolveOfficialSpeechImportance, filterUnregisteredSpeakers, filterDuplicateManualCandidates, checkTimeAmbiguousWarning, checkInstitutionalHintOnlyWarning, computeBundleIds, makeEventId, minutesToJstIso } = require('../scripts/lib/build-ledger');
const { validateLedger } = require('../scripts/lib/validate-ledger');

const officials = JSON.parse(fs.readFileSync(path.join(__dirname, '..', 'config', 'officials.json'), 'utf8')).officials;

test('minutesToJstIso: 正の分は当日、負の分は前日のISO日時になる', () => {
  assert.equal(minutesToJstIso('2026-08-18', 90), '2026-08-18T01:30:00+09:00');
  assert.equal(minutesToJstIso('2026-08-18', -30), '2026-08-17T23:30:00+09:00');
});

test('makeEventId: 同一country-kind-dateの衝突時は連番を付与する', () => {
  const used = new Set();
  const id1 = makeEventId({ country: 'US', kind: 'cpi', date: '2026-08-19' }, used);
  const id2 = makeEventId({ country: 'US', kind: 'cpi', date: '2026-08-19' }, used);
  assert.equal(id1, 'us-cpi-2026-08-19');
  assert.equal(id2, 'us-cpi-2026-08-19-2');
});

test('candidateToLedgerEvent: importance=3・時刻確定はhalt_windowを計算する', () => {
  const used = new Set();
  const candidate = {
    date: '2026-08-18', time: '13:30', kind: 'policy_rate', country: 'AU', importance: 3,
    displayName: 'RBA政策金利＆声明発表', sourceId: 'au_rba', sourceEvidence: 'ground truth一致確認済み',
    localDate: '2026-08-18', localTime: '14:30', tz: 'Australia/Sydney',
  };
  const ev = candidateToLedgerEvent(candidate, used);
  assert.equal(ev.event_id, 'au-policy_rate-2026-08-18');
  assert.equal(ev.datetime_jst, '2026-08-18T13:30:00+09:00');
  assert.equal(ev.time_status, 'published');
  assert.equal(ev.currency, 'AUD');
  assert.equal(ev.name_resolution, 'dictionary');
  assert.equal(ev.halt_window_start_jst, '2026-08-18T01:30:00+09:00');
  assert.equal(ev.halt_window_end_jst, '2026-08-18T09:30:00+09:00');
  assert.equal(ev.time_is_estimated, false, 'timeEstimated未設定の通常ソースはfalse');
});

// time_is_estimated: 2026-10-26追加（しょうさん指摘、GPTの指摘の検証を経てjp_boj policy_rateに適用）。
// candidate.timeEstimatedがそのままtime_is_estimatedへ渡ること、かつ停止目安の計算
// （halt_window_start_jst/end_jst）には一切影響しないこと（従来どおりcandidate.timeを基準に算出）を確認する
test('candidateToLedgerEvent: candidate.timeEstimated=trueはtime_is_estimated:trueとして記録され、halt_windowの計算には影響しない（表示のみの変更）', () => {
  const used = new Set();
  const candidate = {
    date: '2026-10-30', time: '12:00', kind: 'policy_rate', country: 'JP', importance: 3,
    displayName: '日銀政策金利＆声明発表', sourceId: 'jp_boj', sourceEvidence: '年次確定スケジュール',
    localDate: '2026-10-30', localTime: '12:00', tz: 'Asia/Tokyo', timeEstimated: true,
  };
  const ev = candidateToLedgerEvent(candidate, used);
  assert.equal(ev.time_is_estimated, true);
  assert.equal(ev.time_status, 'published');
  assert.equal(ev.halt_window_start_jst, '2026-10-30T00:00:00+09:00');
  assert.equal(ev.halt_window_end_jst, '2026-10-30T08:00:00+09:00');
});

// uses_manuscript_release_time/speech_local_time/speech_datetime_jst: 2026-11-14追加
// （しょうさん指示、gb_boe_calendar限定）。candidate.time自体は抽出器側で既に早い方
// （原稿公表時刻）に差し替え済みのため、halt_windowはその時刻（manuscriptReleaseBasis
// 適用後のcandidate.time）を基準に自動的に算出される（time_is_estimatedと異なり、こちらは
// 停止目安の計算対象そのものを変える設計のため、この点が正しく動くことを確認する）。
// date/time（原稿公表14:00 London→JST23:00、同日）・speechDatetimeJst（講演本体19:00 London→
// JST04:00、翌日）はresolveCandidateEventが実際に計算する値（test/resolve-candidate.test.js参照）
// と一致させている
test('candidateToLedgerEvent: candidate.manuscriptReleaseBasis=trueはuses_manuscript_release_time:true・speech_local_time・speech_datetime_jstを記録し、halt_windowはcandidate.time（既に早い方へ差し替え済み）を基準に算出する', () => {
  const used = new Set();
  const candidate = {
    date: '2026-11-18', time: '23:00', kind: 'official_speech', country: 'GB', importance: 3,
    sourceId: 'gb_boe_calendar', sourceEvidence: 'Katherine Braddick: Speech ... (7pm). Text to be released at (2pm).',
    localDate: '2026-11-18', localTime: '14:00', tz: 'Europe/London',
    manuscriptReleaseBasis: true, speechLocalTime: '19:00', speechDatetimeJst: '2026-11-19T04:00:00+09:00',
  };
  const ev = candidateToLedgerEvent(candidate, used);
  assert.equal(ev.uses_manuscript_release_time, true);
  assert.equal(ev.speech_local_time, '19:00');
  assert.equal(ev.speech_datetime_jst, '2026-11-19T04:00:00+09:00');
  assert.equal(ev.time_local, '14:00');
  assert.equal(ev.datetime_jst, '2026-11-18T23:00:00+09:00');
  assert.equal(ev.halt_window_start_jst, '2026-11-18T11:00:00+09:00');
  assert.equal(ev.halt_window_end_jst, '2026-11-18T19:00:00+09:00');
});

test('candidateToLedgerEvent: manuscriptReleaseBasis未設定の通常候補はuses_manuscript_release_time:false・speech_local_time/speech_datetime_jstともnull', () => {
  const used = new Set();
  const candidate = {
    date: '2026-08-18', time: '13:30', kind: 'policy_rate', country: 'AU', importance: 3,
    displayName: 'RBA政策金利＆声明発表', sourceId: 'au_rba', sourceEvidence: 'ground truth一致確認済み',
    localDate: '2026-08-18', localTime: '14:30', tz: 'Australia/Sydney',
  };
  const ev = candidateToLedgerEvent(candidate, used);
  assert.equal(ev.uses_manuscript_release_time, false);
  assert.equal(ev.speech_local_time, null);
  assert.equal(ev.speech_datetime_jst, null);
});

test('candidateToLedgerEvent: displayName未解決・officials未指定はFALLBACK_KIND_LABELを使いrule_generatedになる', () => {
  const used = new Set();
  const candidate = {
    date: '2026-08-18', time: '09:30', kind: 'press_conference', country: 'CH', importance: 3,
    displayName: null, sourceId: 'snb_policy_rate', sourceEvidence: 'SNB event-schedule抽出',
  };
  const ev = candidateToLedgerEvent(candidate, used);
  assert.equal(ev.name_ja, '記者会見');
  assert.equal(ev.name_resolution, 'rule_generated');
  assert.equal(ev.speaker_named, false, 'officials未指定で解決不能な場合はspeaker_named=false');
});

test('candidateToLedgerEvent: displayName未解決・officials指定時はnaming.jsの規則生成命名を使う（SPEC §4.2）', () => {
  const used = new Set();
  const rateCandidate = {
    date: '2026-08-18', time: '09:30', kind: 'policy_rate', country: 'CH', importance: 3,
    displayName: null, sourceId: 'snb_policy_rate', sourceEvidence: 'SNB event-schedule抽出',
  };
  const rateEv = candidateToLedgerEvent(rateCandidate, used, officials);
  assert.equal(rateEv.name_ja, 'SNB政策金利＆声明発表');
  assert.equal(rateEv.name_resolution, 'rule_generated');
  assert.equal(rateEv.speaker_named, false, 'policy_rateはspeaker_named判定の対象外（常にfalse）');

  const pressCandidate = {
    date: '2026-08-18', time: '10:00', kind: 'press_conference', country: 'CH', importance: 3,
    displayName: null, sourceId: 'snb_policy_rate', sourceEvidence: 'SNB event-schedule抽出',
  };
  const pressEv = candidateToLedgerEvent(pressCandidate, used, officials);
  assert.equal(pressEv.name_ja, 'シュレーゲルSNB総裁の記者会見');
  assert.equal(pressEv.name_resolution, 'rule_generated');
  // しょうさん指摘（2026-09-19）: 既に人名（シュレーゲル）から始まる表示名のため、ヒーロー文言の
  // 国名前置省略の判断材料としてspeaker_named=trueになることを確認する（scripts/render.mjs参照）
  assert.equal(pressEv.speaker_named, true, 'officials.json解決済みの人名で始まる場合はspeaker_named=true');
});

// task #84（2026-08-30、しょうさん指摘: 8/31週監査でRBNZ・BOC総裁記者会見★★★の不検出を発見）。
// config/official-sources.jsonのrbnz_policy_rate/boc_policy_rateへpress_conference kindを追加した
// 回帰テスト。SNB同様officials.jsonの登録済み総裁（NZ=ブレマン、CA=マックレム）で解決できることを確認する
test('candidateToLedgerEvent: press_conference（NZ・CA）もofficials.json登録済み総裁で解決する（task #84）', () => {
  const used = new Set();
  const nzCandidate = {
    date: '2026-09-02', time: '12:00', kind: 'press_conference', country: 'NZ', importance: 3,
    displayName: null, sourceId: 'rbnz_policy_rate', sourceEvidence: 'RBNZ年次確定スケジュール',
  };
  const nzEv = candidateToLedgerEvent(nzCandidate, used, officials);
  assert.equal(nzEv.name_ja, 'ブレマンRBNZ総裁の記者会見');
  assert.equal(nzEv.name_resolution, 'rule_generated');
  assert.equal(nzEv.speaker_named, true);

  const caCandidate = {
    date: '2026-09-02', time: '23:30', kind: 'press_conference', country: 'CA', importance: 3,
    displayName: null, sourceId: 'boc_policy_rate', sourceEvidence: 'BOC年次確定スケジュール',
  };
  const caEv = candidateToLedgerEvent(caCandidate, used, officials);
  assert.equal(caEv.name_ja, 'マックレムBOC総裁の記者会見');
  assert.equal(caEv.name_resolution, 'rule_generated');
  assert.equal(caEv.speaker_named, true);
});

// しょうさん指摘（2026-09-19）: official_speechは話者が実際に解決できたか（officials.json
// verified:trueの人物名がname_jaに含まれるか）でspeaker_namedが決まることを確認する。
// manual-events.json由来（candidate.displayNameが運用者の直接指定）の場合は、その文言の人名有無を
// 機械的に判定できないため常にfalse（安全側）になることもあわせて確認する
test('candidateToLedgerEvent: official_speechのspeaker_named — 話者解決済みはtrue、役職名のみ・displayName直接指定はfalse', () => {
  const used = new Set();
  const namedCandidate = {
    date: '2026-08-06', time: '05:05', kind: 'official_speech', country: 'US', importance: 2,
    displayName: null, speakerLastName: 'Cook', sourceId: 'us_frb_speeches', sourceEvidence: 'test',
  };
  const namedEv = candidateToLedgerEvent(namedCandidate, used, officials);
  assert.equal(namedEv.name_ja, 'クックFRB理事の発言');
  assert.equal(namedEv.speaker_named, true);

  const unresolvedCandidate = {
    date: '2026-08-07', time: '05:05', kind: 'official_speech', country: 'US', importance: 2,
    displayName: null, speakerLastName: 'NonexistentSurname', sourceId: 'us_frb_speeches', sourceEvidence: 'test',
  };
  const unresolvedEv = candidateToLedgerEvent(unresolvedCandidate, used, officials);
  assert.equal(unresolvedEv.name_ja, 'FRB理事の発言');
  assert.equal(unresolvedEv.speaker_named, false, '役職名のみにフォールバックした場合はfalse');

  const manualCandidate = {
    date: '2026-09-22', time: '00:20', kind: 'official_speech', country: 'CA', importance: 3,
    displayName: 'マックレムBOC総裁の発言', sourceId: 'manual', sourceEvidence: 'test',
  };
  const manualEv = candidateToLedgerEvent(manualCandidate, used, officials);
  assert.equal(manualEv.name_ja, 'マックレムBOC総裁の発言');
  assert.equal(manualEv.speaker_named, false, 'displayName直接指定（manual等）は常にfalse（安全側）');
});

test('resolveRuleGeneratedName: bond_auction（tenorJa無し）・official_speech（US以外）は未対応でnullを返す', () => {
  assert.equal(resolveRuleGeneratedName({ kind: 'bond_auction', country: 'JP' }, officials), null, 'tenorJaが無いbond_auction');
  assert.equal(resolveRuleGeneratedName({ kind: 'official_speech', country: 'JP' }, officials), null, 'US以外のofficial_speech（役職ラベル未定義）');
});

test('resolveRuleGeneratedName: opinions_summary/minutes_summary（BOJ）はperiodJaがあれば会合開催日を含めて解決する', () => {
  assert.equal(
    resolveRuleGeneratedName({ kind: 'opinions_summary', country: 'JP', periodJa: '7月30・31日開催分' }, officials),
    '日銀金融政策決定会合における主な意見の公表（7月30・31日開催分）'
  );
  assert.equal(
    resolveRuleGeneratedName({ kind: 'minutes_summary', country: 'JP', periodJa: '2026年6月15日・16日開催分' }, officials),
    '金融政策決定会合議事要旨（2026年6月15日・16日開催分）'
  );
});

test('resolveRuleGeneratedName: opinions_summary/minutes_summary（BOJ）はperiodJa無しでも基底文言を返す（FALLBACK_KIND_LABELより優先）', () => {
  assert.equal(resolveRuleGeneratedName({ kind: 'opinions_summary', country: 'JP' }, officials), '日銀金融政策決定会合における主な意見の公表');
  assert.equal(resolveRuleGeneratedName({ kind: 'minutes_summary', country: 'JP' }, officials), '金融政策決定会合議事要旨');
});

test('resolveRuleGeneratedName: opinions_summary（SNB等JP以外）はBOJ固有テンプレート対象外でnullを返す', () => {
  assert.equal(resolveRuleGeneratedName({ kind: 'opinions_summary', country: 'CH' }, officials), null);
});

test('resolveRuleGeneratedName: bond_auction（tenorJaあり）は国別テンプレートで解決する', () => {
  assert.equal(
    resolveRuleGeneratedName({ kind: 'bond_auction', country: 'JP', date: '2026-08-04', tenorJa: '10年' }, officials),
    '10年利付国債（2026年8月債）の入札'
  );
  assert.equal(
    resolveRuleGeneratedName({ kind: 'bond_auction', country: 'US', date: '2026-08-19', tenorJa: '10年' }, officials),
    '米10年債入札'
  );
});

test('resolveRuleGeneratedName: official_speech（US）は未登録話者なら役職ラベルのみ、登録済み話者なら本人名で返す', () => {
  // 「Cook」は2026-09-06（task #17）でofficials.jsonへ登録済みになったため、本人名で解決される
  assert.equal(resolveRuleGeneratedName({ kind: 'official_speech', country: 'US', speakerLastName: 'Cook' }, officials), 'クックFRB理事の発言');
  // 未登録話者（本ファイルに存在しない架空の姓）は役職のみのフォールバックのまま
  assert.equal(resolveRuleGeneratedName({ kind: 'official_speech', country: 'US', speakerLastName: 'NonexistentSurname' }, officials), 'FRB理事の発言');
  assert.equal(resolveRuleGeneratedName({ kind: 'official_speech', country: 'US', speakerLastName: null }, officials), 'FRB理事の発言');
});

// task #64（しょうさん指摘、Manus版8/24週突合）の回帰テスト: jp_boj_speeches新設に伴い、
// BOJの話者はofficials.json登録者本人のrole_ja（例:「日銀副総裁」）を使う設計へ変更した
// （US=OFFICIAL_SPEECH_ROLE_BY_COUNTRYの国単位固定ラベルとは異なる経路）
test('resolveRuleGeneratedName: official_speech（JP・officials.json登録済みの氷見野副総裁）は本人のrole_jaで解決する', () => {
  assert.equal(
    resolveRuleGeneratedName({ kind: 'official_speech', country: 'JP', speakerLastName: '氷見野' }, officials),
    '氷見野日銀副総裁の発言'
  );
});

// task #88（2026-08-30、しょうさん指摘: BOEの同姓問題を受けた横断監査でBOJのもう1名の
// 副総裁「内田」が未登録と判明したため登録した）の回帰テスト
test('resolveRuleGeneratedName: official_speech（JP・officials.json登録済みの内田副総裁）は本人のrole_jaで解決する', () => {
  assert.equal(
    resolveRuleGeneratedName({ kind: 'official_speech', country: 'JP', speakerLastName: '内田' }, officials),
    '内田日銀副総裁の発言'
  );
});

test('resolveRuleGeneratedName: official_speech（JP・未登録話者）はOFFICIAL_SPEECH_ROLE_BY_COUNTRYにJPが無いためnullを返す（FALLBACK_KIND_LABEL「要人発言」へ）', () => {
  // 「田村」は2026-09-06（task #17フォローアップ）でofficials.jsonへ登録済みになったため、
  // ここでは未登録話者の例として別の（本ファイル内に存在しない）姓「神山」を使う
  assert.equal(resolveRuleGeneratedName({ kind: 'official_speech', country: 'JP', speakerLastName: '神山' }, officials), null);
  assert.equal(resolveRuleGeneratedName({ kind: 'official_speech', country: 'JP', speakerLastName: null }, officials), null);
});

// task #17フォローアップ（2026-09-06、しょうさん指摘: BOJ政策委員会6審議委員の一括登録）の回帰テスト
test('resolveRuleGeneratedName: official_speech（JP・登録済みの6審議委員）は各人のrole_jaで解決する', () => {
  const cases = [
    ['高田', '高田日銀審議委員の発言'],
    ['田村', '田村日銀審議委員の発言'],
    ['小枝', '小枝日銀審議委員の発言'],
    ['増', '増日銀審議委員の発言'],
    ['浅田', '浅田日銀審議委員の発言'],
    ['佐藤', '佐藤日銀審議委員の発言'],
  ];
  for (const [speakerLastName, want] of cases) {
    assert.equal(resolveRuleGeneratedName({ kind: 'official_speech', country: 'JP', speakerLastName }, officials), want);
  }
});

// task #68（しょうさん指摘: 一律★★★は不採用、話者の格[role_rank]に応じて重要度を決める）の回帰テスト
test('resolveOfficialSpeechImportance: official_speech以外はcandidate.importanceをそのまま素通しする', () => {
  assert.deepEqual(resolveOfficialSpeechImportance({ kind: 'policy_rate', importance: 3 }, officials), { importance: 3, warning: null });
});

// しょうさん指示（2026-09-27）: gb_boe_calendar（BOE事前公表カレンダー）はBOE以外の登壇者
// （外部主催イベントの共同パネリスト等）も混在するため、officials.json未登録の話者は
// gb_boe_speeches（実施後掲載RSS、安全側★★+WARNで掲載）とは異なり掲載対象外＋WARN（氏名入り）
// とする。SOURCES_REQUIRING_REGISTERED_SPEAKER対象ソース限定の挙動であることを確認する
test('filterUnregisteredSpeakers: gb_boe_calendarの未登録話者（Phil Evans等）は除外し、氏名入りWARNを1件出す', () => {
  const candidates = [
    { kind: 'official_speech', country: 'GB', sourceId: 'gb_boe_calendar', speakerLastName: 'Andrew Bailey', date: '2026-10-01', importance: 3 },
    { kind: 'official_speech', country: 'GB', sourceId: 'gb_boe_calendar', speakerLastName: 'Phil Evans', date: '2026-09-30', importance: 2 },
  ];
  const { kept, warnings } = filterUnregisteredSpeakers(candidates, officials);
  assert.deepEqual(kept.map((c) => c.speakerLastName), ['Andrew Bailey']);
  assert.equal(warnings.length, 1);
  assert.match(warnings[0], /gb_boe_calendar/);
  assert.match(warnings[0], /Phil Evans/);
});

test('filterUnregisteredSpeakers: gb_boe_speeches（RSS）は未登録話者も除外しない（現状維持）', () => {
  const candidates = [
    { kind: 'official_speech', country: 'GB', sourceId: 'gb_boe_speeches', speakerLastName: 'David Bailey', date: '2026-09-24', importance: 2 },
  ];
  const { kept, warnings } = filterUnregisteredSpeakers(candidates, officials);
  assert.deepEqual(kept.map((c) => c.speakerLastName), ['David Bailey']);
  assert.deepEqual(warnings, []);
});

test('filterUnregisteredSpeakers: official_speech以外のkindはSOURCES_REQUIRING_REGISTERED_SPEAKER対象ソースでも除外しない', () => {
  const candidates = [{ kind: 'policy_rate', country: 'GB', sourceId: 'gb_boe_calendar', importance: 3 }];
  const { kept, warnings } = filterUnregisteredSpeakers(candidates, officials);
  assert.deepEqual(kept, candidates);
  assert.deepEqual(warnings, []);
});

test('filterUnregisteredSpeakers: 話者未指定（speakerLastName null）のgb_boe_calendar候補は「(話者不明)」としてWARNを出し除外する', () => {
  const candidates = [{ kind: 'official_speech', country: 'GB', sourceId: 'gb_boe_calendar', speakerLastName: null, date: '2026-10-01', importance: 2 }];
  const { kept, warnings } = filterUnregisteredSpeakers(candidates, officials);
  assert.deepEqual(kept, []);
  assert.match(warnings[0], /\(話者不明\)/);
});

// filterDuplicateManualCandidates: 2026-10-17新設（しょうさん指摘、10/19週インシデントの
// フォローアップ）。gb_boe_calendarが構造的失敗を起こした週の一時的なmanualバックストップ
// （speaker_last_name付き）が、同じ週に自動取得側（gb_boe_calendar）が復旧して同じ発言を
// 候補化した場合、二重掲載にならないことを確認する
test('filterDuplicateManualCandidates: 国・kind・JST日時・話者が全て一致する自動取得候補があればmanual側を除外し情報WARNを出す', () => {
  const candidates = [
    { kind: 'official_speech', country: 'GB', sourceId: 'manual', speakerLastName: 'Andrew Bailey', date: '2026-10-21', time: '22:00', importance: 3 },
    { kind: 'official_speech', country: 'GB', sourceId: 'gb_boe_calendar', speakerLastName: 'Andrew Bailey', date: '2026-10-21', time: '22:00', importance: 3 },
  ];
  const { kept, warnings } = filterDuplicateManualCandidates(candidates);
  assert.deepEqual(kept.map((c) => c.sourceId), ['gb_boe_calendar']);
  assert.equal(warnings.length, 1);
  assert.match(warnings[0], /二重掲載防止/);
  assert.match(warnings[0], /Andrew Bailey/);
  assert.match(warnings[0], /gb_boe_calendar/);
});

// 2026-12-27新設: 自動取得の代わりに手動登録した定例指標（fallback_for付き）。担当ソースが後から同じ指標を
// 取得できるようになった週に、★★★が二重に載らないことを確認する
const manualNfp = { kind: 'employment_situation', country: 'US', sourceId: 'manual', fallbackFor: 'us_bls_fred', displayName: '雇用統計', date: '2027-01-08', time: '22:30', importance: 3 };

test('filterDuplicateManualCandidates: fallback_for付きは、担当ソースが同じ国・kindを取得できたらmanual側を除外する', () => {
  const auto = { kind: 'employment_situation', country: 'US', sourceId: 'us_bls_fred', date: '2027-01-08', time: '22:30', importance: 3 };
  const { kept, warnings } = filterDuplicateManualCandidates([auto, manualNfp]);
  assert.deepEqual(kept, [auto]);
  assert.equal(warnings.length, 1);
  assert.match(warnings[0], /二重掲載防止.*us_bls_fred/);
  assert.doesNotMatch(warnings[0], /要確認/);
});

test('filterDuplicateManualCandidates: fallback_for付きで日時が違う場合は、自動取得側を採用し要確認のWARNを出す', () => {
  const auto = { kind: 'employment_situation', country: 'US', sourceId: 'us_bls_fred', date: '2027-01-07', time: '22:30', importance: 3 };
  const { kept, warnings } = filterDuplicateManualCandidates([manualNfp, auto]);
  assert.deepEqual(kept, [auto]);
  assert.match(warnings[0], /要確認.*2027-01-07 22:30/);
});

test('filterDuplicateManualCandidates: fallback_for付きでも、担当ソースに同じ国・kindが無ければmanual側を残す', () => {
  const others = [
    { kind: 'employment_situation', country: 'CA', sourceId: 'ca_statcan', date: '2027-01-08', time: '22:30', importance: 3 }, // 別の国の同時刻
    { kind: 'cpi', country: 'US', sourceId: 'us_bls_fred', date: '2027-01-08', time: '22:30', importance: 3 }, // 同じソースの別の指標
  ];
  const { kept, warnings } = filterDuplicateManualCandidates([...others, manualNfp]);
  assert.equal(kept.length, 3);
  assert.deepEqual(warnings, []);
});

test('filterDuplicateManualCandidates: fallback_forの無い手動登録は、同じ国・kindの自動取得があっても従来どおり残す', () => {
  const { fallbackFor, ...plain } = manualNfp;
  const auto = { kind: 'employment_situation', country: 'US', sourceId: 'us_bls_fred', date: '2027-01-08', time: '22:30', importance: 3 };
  assert.equal(filterDuplicateManualCandidates([auto, plain]).kept.length, 2);
});

test('filterDuplicateManualCandidates: 話者が異なれば重複とみなさず両方残す（同日同時刻でも）', () => {
  const candidates = [
    { kind: 'official_speech', country: 'GB', sourceId: 'manual', speakerLastName: 'Andrew Bailey', date: '2026-10-21', time: '22:00', importance: 3 },
    { kind: 'official_speech', country: 'GB', sourceId: 'gb_boe_calendar', speakerLastName: 'Katharine Braddick', date: '2026-10-21', time: '22:00', importance: 3 },
  ];
  const { kept, warnings } = filterDuplicateManualCandidates(candidates);
  assert.equal(kept.length, 2);
  assert.deepEqual(warnings, []);
});

test('filterDuplicateManualCandidates: 日時・国いずれかが異なれば重複とみなさない', () => {
  const sameSpeakerDifferentDate = [
    { kind: 'official_speech', country: 'GB', sourceId: 'manual', speakerLastName: 'Andrew Bailey', date: '2026-10-21', time: '22:00', importance: 3 },
    { kind: 'official_speech', country: 'GB', sourceId: 'gb_boe_calendar', speakerLastName: 'Andrew Bailey', date: '2026-10-22', time: '22:00', importance: 3 },
  ];
  assert.equal(filterDuplicateManualCandidates(sameSpeakerDifferentDate).kept.length, 2);
  const sameSpeakerDifferentCountry = [
    { kind: 'official_speech', country: 'GB', sourceId: 'manual', speakerLastName: 'Andrew Bailey', date: '2026-10-21', time: '22:00', importance: 3 },
    { kind: 'official_speech', country: 'US', sourceId: 'us_frb_calendar', speakerLastName: 'Andrew Bailey', date: '2026-10-21', time: '22:00', importance: 3 },
  ];
  assert.equal(filterDuplicateManualCandidates(sameSpeakerDifferentCountry).kept.length, 2);
});

test('filterDuplicateManualCandidates: speaker_last_name未指定（speakerLastName null）のmanual候補は対象外のまま常に残す（既存エントリとの後方互換）', () => {
  const candidates = [
    { kind: 'official_speech', country: 'CA', sourceId: 'manual', speakerLastName: null, displayName: 'マックレムBOC総裁の発言', date: '2026-09-21', time: '20:20', importance: 3 },
    { kind: 'official_speech', country: 'CA', sourceId: 'ca_boc_speeches', speakerLastName: 'Tiff Macklem', date: '2026-09-21', time: '20:20', importance: 3 },
  ];
  const { kept, warnings } = filterDuplicateManualCandidates(candidates);
  assert.equal(kept.length, 2);
  assert.deepEqual(warnings, []);
});

test('filterDuplicateManualCandidates: official_speech以外のkindのmanual候補は対象外のまま常に残す', () => {
  const candidates = [
    { kind: 'retail_sales', country: 'US', sourceId: 'manual', speakerLastName: null, date: '2026-10-15', time: '21:30', importance: 3 },
    { kind: 'retail_sales', country: 'US', sourceId: 'us_census', date: '2026-10-15', time: '21:30', importance: 3 },
  ];
  const { kept, warnings } = filterDuplicateManualCandidates(candidates);
  assert.equal(kept.length, 2);
  assert.deepEqual(warnings, []);
});

test('buildLedger経由: 二重掲載防止フィルタがfilterUnregisteredSpeakersより前段で効き、最終的なeventsに重複が残らない', () => {
  const report = {
    targetWeek: { start: '2026-10-19', end: '2026-10-23' },
    outcome: { status: 'WARN', reasons: [] },
    results: [{ id: 'gb_boe_calendar', ok: true, raw_row_count: 7 }],
    residualWarnings: [], recurringMissingWarnings: [], catalogAuditWarnings: [],
  };
  const candidates = [
    { kind: 'official_speech', country: 'GB', sourceId: 'manual', speakerLastName: 'Andrew Bailey', displayName: 'ベイリーBOE総裁の発言', date: '2026-10-21', time: '22:00', importance: 3, sourceEvidence: 'manual登録' },
    { kind: 'official_speech', country: 'GB', sourceId: 'gb_boe_calendar', speakerLastName: 'Andrew Bailey', date: '2026-10-21', time: '22:00', importance: 3, sourceEvidence: '自動取得' },
  ];
  const ledger = buildLedger({
    report, sourcesConfig: { sources: [] }, manualEventsConfig: { entries: [] }, officialsConfig: { officials },
    candidates, expectedCoverageResult: { required: [], missing: [] }, recurringChecksStatus: [],
    pipelineVersion: 'test', generatedAt: '2026-10-17T00:00:00+09:00',
  });
  assert.equal(ledger.events.length, 1);
  assert.equal(ledger.events[0].source_id, 'gb_boe_calendar');
  assert.ok(ledger.meta.warnings.some((w) => /二重掲載防止/.test(w)));
});

// 2026-10-10新設（しょうさん指摘: gb_boe_calendarで海外会場の発言にタイムゾーンの明記が無い行が
// ロンドン時間として推測変換されていた問題。resolve-candidate.jsのtimeAmbiguousフラグを受けて
// WARNを生成する関数の単体テスト）。2026-10-11、officials引数と★★★・要確認の明記を追加
test('checkTimeAmbiguousWarning: timeAmbiguous=trueの候補は話者名・日付・元の時刻表記を含むWARNを返す（board_member=Catherine L Mannは★★★明記無し）', () => {
  const w = checkTimeAmbiguousWarning({
    sourceId: 'gb_boe_calendar', country: 'GB', speakerLastName: 'Catherine L Mann', date: '2026-10-12', timeAmbiguous: true, ambiguousTimeRaw: '1.50pm',
  }, officials);
  assert.match(w, /gb_boe_calendar/);
  assert.match(w, /Catherine L Mann/);
  assert.match(w, /2026-10-12/);
  assert.match(w, /1\.50pm/);
  assert.match(w, /時刻未確定/);
  assert.doesNotMatch(w, /★★★/, 'Catherine L Mannはboard_member（★★）のため★★★・要確認は明記しない');
});

test('checkTimeAmbiguousWarning: governor（Andrew Bailey）がtimeAmbiguousになった場合はWARNに「★★★・要確認」を明記する', () => {
  const w = checkTimeAmbiguousWarning({
    sourceId: 'gb_boe_calendar', country: 'GB', speakerLastName: 'Andrew Bailey', date: '2026-10-16', timeAmbiguous: true, ambiguousTimeRaw: '3am',
  }, officials);
  assert.match(w, /★★★・要確認/);
});

test('checkTimeAmbiguousWarning: deputy_governor（Sarah Breeden）がtimeAmbiguousになった場合もWARNに「★★★・要確認」を明記する', () => {
  const w = checkTimeAmbiguousWarning({
    sourceId: 'gb_boe_calendar', country: 'GB', speakerLastName: 'Sarah Breeden', date: '2026-10-12', timeAmbiguous: true, ambiguousTimeRaw: '10.30am',
  }, officials);
  assert.match(w, /★★★・要確認/);
});

test('checkTimeAmbiguousWarning: officials未登録の話者は★★★・要確認を明記しない（officials.json未登録WARNは別の仕組みが担う）', () => {
  const w = checkTimeAmbiguousWarning({
    sourceId: 'gb_boe_calendar', country: 'GB', speakerLastName: 'Phil Evans', date: '2026-09-30', timeAmbiguous: true, ambiguousTimeRaw: '2.50pm',
  }, officials);
  assert.doesNotMatch(w, /★★★/);
});

test('checkTimeAmbiguousWarning: officials省略時は★★★・要確認を明記しない（エラーにもしない）', () => {
  const w = checkTimeAmbiguousWarning({
    sourceId: 'gb_boe_calendar', country: 'GB', speakerLastName: 'Andrew Bailey', date: '2026-10-16', timeAmbiguous: true, ambiguousTimeRaw: '3am',
  });
  assert.doesNotMatch(w, /★★★/);
});

test('checkTimeAmbiguousWarning: timeAmbiguousが無い（false/undefined）候補はnullを返す', () => {
  assert.equal(checkTimeAmbiguousWarning({ sourceId: 'gb_boe_calendar', speakerLastName: 'Sarah Breeden', timeAmbiguous: false }, officials), null);
  assert.equal(checkTimeAmbiguousWarning({ sourceId: 'gb_boe_calendar', speakerLastName: 'Sarah Breeden' }, officials), null);
});

test('checkTimeAmbiguousWarning: 話者名未設定（speakerLastName null）でも「(話者不明)」でWARNを返す', () => {
  const w = checkTimeAmbiguousWarning({ sourceId: 'gb_boe_calendar', speakerLastName: null, date: '2026-10-15', timeAmbiguous: true, ambiguousTimeRaw: '8.50am' }, officials);
  assert.match(w, /\(話者不明\)/);
});

// 2026-10-11新設（しょうさん指摘フォローアップ）: 地名ではなく「Bank of England」等のBOE関連語
// のみを根拠に英国時間と判定した候補への情報用WARN
test('checkInstitutionalHintOnlyWarning: ukHintInstitutionalOnly=trueの候補は話者名・日付を含む情報WARNを返す', () => {
  const w = checkInstitutionalHintOnlyWarning({ sourceId: 'gb_boe_calendar', speakerLastName: 'Someone Else', date: '2026-10-12', ukHintInstitutionalOnly: true });
  assert.match(w, /gb_boe_calendar/);
  assert.match(w, /Someone Else/);
  assert.match(w, /2026-10-12/);
  assert.match(w, /Bank of England/);
});

test('checkInstitutionalHintOnlyWarning: ukHintInstitutionalOnlyが無い（false/undefined）候補はnullを返す', () => {
  assert.equal(checkInstitutionalHintOnlyWarning({ sourceId: 'gb_boe_calendar', ukHintInstitutionalOnly: false }), null);
  assert.equal(checkInstitutionalHintOnlyWarning({ sourceId: 'gb_boe_calendar' }), null);
});

// buildLedger()を通した統合テスト: timeAmbiguousな候補が最終的にtime_status=unpublished・
// halt_window無し（停止目安の計算対象外）のイベントとしてそのまま掲載され、meta.warningsに
// タイムゾーン未確定WARNが載ることを確認する
test('buildLedger: timeAmbiguousな候補はイベントとして掲載されるがhalt_windowは計算されず、meta.warningsにWARNが載る', () => {
  const report = {
    outcome: { status: 'PUBLISH_READY', reasons: [] },
    targetWeek: { start: '2026-10-12', end: '2026-10-16' },
    residualWarnings: [],
    recurringMissingWarnings: [],
    catalogAuditWarnings: [],
    results: [],
  };
  const candidates = [{
    kind: 'official_speech', country: 'GB', importance: 3, sourceId: 'gb_boe_calendar',
    speakerLastName: 'Catherine L Mann', date: '2026-10-12', time: null, localDate: '2026-10-12',
    localTime: null, tz: null, timeAmbiguous: true, ambiguousTimeRaw: '1.50pm',
  }];
  const sourcesConfig = { sources: [{ id: 'gb_boe_calendar', type: 'weekly_scrape', name_ja: 'BOE（事前公表カレンダー）' }] };
  const ledger = buildLedger({
    report, sourcesConfig, manualEventsConfig: { entries: [] }, officialsConfig: { officials },
    candidates, expectedCoverageResult: { required: [], missing: [] }, recurringChecksStatus: [],
    pipelineVersion: 'test', generatedAt: '2026-10-10T00:00:00+09:00',
  });
  assert.equal(ledger.events.length, 1);
  assert.equal(ledger.events[0].time_status, 'unpublished');
  assert.equal(ledger.events[0].halt_window_start_jst, null);
  assert.equal(ledger.events[0].halt_window_end_jst, null);
  assert.ok(ledger.meta.warnings.some((w) => /タイムゾーンの記載が無く開催地も英国内と判断できないため時刻未確定/.test(w) && /Catherine L Mann/.test(w)));
});

// 2026-09-19発見の実バグの回帰テスト（task #94フォローアップ）: manual-events.json由来の
// official_speech候補（sourceId:'manual'）はspeakerLastNameを持たないため、話者照合が必ず失敗し
// 安全側の★★へ黙って格下げされていた（マックレムBOC総裁・ブロックRBA総裁・ジェファーソンFRB副議長を
// importance:3で手動登録したのに実際の生成結果が★★になっていたことで発覚）。
// sourceId:'manual'は話者照合をスキップし、運用者が指定したimportanceをそのまま使うことを確認する
test('resolveOfficialSpeechImportance: sourceId=manualの候補は話者照合をスキップし、指定importanceをそのまま使う（warningも出さない）', () => {
  const r3 = resolveOfficialSpeechImportance(
    { kind: 'official_speech', country: 'CA', importance: 3, sourceId: 'manual', speakerLastName: null, date: '2026-09-22' },
    officials
  );
  assert.deepEqual(r3, { importance: 3, warning: null });

  // speakerLastNameが未登録話者に一致してしまうケースでも、manualの指定が優先されることを確認
  const r2 = resolveOfficialSpeechImportance(
    { kind: 'official_speech', country: 'JP', importance: 2, sourceId: 'manual', speakerLastName: '神山', date: '2026-09-22' },
    officials
  );
  assert.deepEqual(r2, { importance: 2, warning: null });
});

test('resolveOfficialSpeechImportance: governor（日銀総裁・植田）は★★★、warningは無い', () => {
  const r = resolveOfficialSpeechImportance({ kind: 'official_speech', country: 'JP', speakerLastName: '植田', date: '2026-08-27' }, officials);
  assert.deepEqual(r, { importance: 3, warning: null });
});

test('resolveOfficialSpeechImportance: deputy_governor（日銀副総裁・氷見野）は★★★、warningは無い', () => {
  const r = resolveOfficialSpeechImportance({ kind: 'official_speech', country: 'JP', speakerLastName: '氷見野', date: '2026-08-27' }, officials);
  assert.deepEqual(r, { importance: 3, warning: null });
});

test('resolveOfficialSpeechImportance: deputy_governor（日銀副総裁・内田）は★★★、warningは無い（task #88）', () => {
  const r = resolveOfficialSpeechImportance({ kind: 'official_speech', country: 'JP', speakerLastName: '内田', date: '2026-08-27' }, officials);
  assert.deepEqual(r, { importance: 3, warning: null });
});

test('resolveOfficialSpeechImportance: 未登録話者（神山理事等）は安全側で★★、warningを添える', () => {
  // 「田村」は2026-09-06（task #17フォローアップ）でofficials.jsonへ登録済みになったため、
  // ここでは未登録話者の例として別の姓「神山」を使う
  const r = resolveOfficialSpeechImportance({ kind: 'official_speech', country: 'JP', speakerLastName: '神山', date: '2026-08-27' }, officials);
  assert.equal(r.importance, 2);
  assert.ok(r.warning && r.warning.includes('神山'), 'warningに話者名を含むべき');
});

// task #17フォローアップ（2026-09-06）の回帰テスト: 6審議委員は全員board_member→★★・warningなし
test('resolveOfficialSpeechImportance: board_member（BOJ審議委員6名）は★★、warningは無い', () => {
  for (const speakerLastName of ['高田', '田村', '小枝', '増', '浅田', '佐藤']) {
    const r = resolveOfficialSpeechImportance({ kind: 'official_speech', country: 'JP', speakerLastName, date: '2026-09-10' }, officials);
    assert.deepEqual(r, { importance: 2, warning: null }, `speakerLastName=${speakerLastName}`);
  }
});

// task #17フォローアップ（しょうさん強調指摘）: 姓が一文字「増」の誤マッチ耐性の回帰テスト。
// naming.resolveOfficialBySurnameを前方一致(startsWith)へ是正したことで、他の登録者
// （植田・内田・氷見野・高田・田村・小枝・浅田・佐藤）のいずれのfull_nameも「増」で始まらず
// 誤マッチしないことを確認する。また「増」を含むが先頭ではない架空の姓（例:「小増」）や、
// 「増」を含む無関係な語（例:「増加」＝経済指標の説明文などに現れうる一般語）が
// 誤って「増一行」に解決されないことも確認する
test('resolveOfficialSpeechImportance/resolveRuleGeneratedName: 一文字姓「増」は増一行にのみ解決し、無関係な文字列には誤マッチしない（task #17フォローアップ）', () => {
  const r = resolveOfficialSpeechImportance({ kind: 'official_speech', country: 'JP', speakerLastName: '増', date: '2026-09-10' }, officials);
  assert.deepEqual(r, { importance: 2, warning: null });
  assert.equal(
    resolveRuleGeneratedName({ kind: 'official_speech', country: 'JP', speakerLastName: '増' }, officials),
    '増日銀審議委員の発言'
  );
  // 「増」を含むが前方一致しない候補は誰にも解決されない（安全側フォールバック）
  for (const speakerLastName of ['小増', '増加', '未増']) {
    assert.equal(
      resolveRuleGeneratedName({ kind: 'official_speech', country: 'JP', speakerLastName }, officials),
      null,
      `speakerLastName=${speakerLastName}は誰にも誤マッチしてはいけない`
    );
  }
});

test('resolveOfficialSpeechImportance: 話者未指定（speakerLastName null）も安全側で★★、warningを添える', () => {
  const r = resolveOfficialSpeechImportance({ kind: 'official_speech', country: 'US', speakerLastName: null, date: '2026-08-06' }, officials);
  assert.equal(r.importance, 2);
  assert.ok(r.warning && r.warning.includes('話者不明'));
});

// 2026-09-19修正（task #94フォローアップ、しょうさん指摘: 9/22週のジェファーソン副議長講演
// 漏れ調査を機に「議長=★★★／副議長=★★★／理事・地区連銀総裁=★★」の整理へ変更）。
// ジェファーソン（一般の副議長、金融政策全般を含む職掌）はdeputy_governorへ格上げ。
// 2026-09-19差し戻し（しょうさん指摘、task #94フォローアップ完了報告への回答）: ボウマンの
// 「Vice Chair for Supervision」は銀行規制・監督業務に特化した別枠の役職でありジェファーソンの
// 一般的な副議長とは職掌が異なる（講演内容も規制関連中心で為替への影響度が異なる）ため、
// board_member（★★）へ差し戻した。同じ考え方（役職名に副議長／副総裁を含んでいても特定分野に
// 職掌が限定される役職はboard_member据え置き）を他中銀の同種役職にも適用する
test('resolveOfficialSpeechImportance: FRBジェファーソン副議長（一般の副議長）はdeputy_governor扱いで★★★、warningは無い', () => {
  const r = resolveOfficialSpeechImportance({ kind: 'official_speech', country: 'US', speakerLastName: 'Jefferson', date: '2026-09-22' }, officials);
  assert.deepEqual(r, { importance: 3, warning: null });
});

test('resolveOfficialSpeechImportance: FRB理事（バー・クック・ウォラー、副議長の肩書なし）・ボウマン（金融監督担当に特化した副議長）はboard_memberのまま★★、warningは無い', () => {
  for (const speakerLastName of ['Barr', 'Cook', 'Waller', 'Bowman']) {
    const r = resolveOfficialSpeechImportance({ kind: 'official_speech', country: 'US', speakerLastName, date: '2026-09-22' }, officials);
    assert.deepEqual(r, { importance: 2, warning: null }, `speakerLastName=${speakerLastName}`);
  }
});

test('resolveOfficialSpeechImportance: FRB議長（governor・Warsh、RSSタイトルは英語姓）は★★★', () => {
  const r = resolveOfficialSpeechImportance({ kind: 'official_speech', country: 'US', speakerLastName: 'Warsh', date: '2026-08-06' }, officials);
  assert.deepEqual(r, { importance: 3, warning: null });
});

test('resolveRuleGeneratedName: BANK_ABBR_BY_COUNTRY未収録の国はnullを返す', () => {
  assert.equal(resolveRuleGeneratedName({ kind: 'policy_rate', country: 'ZZ' }, officials), null);
});

test('candidateToLedgerEvent: 時刻未公表はtime_status=unpublished・halt_windowはnull', () => {
  const used = new Set();
  const candidate = {
    date: '2026-08-19', time: null, kind: 'testimony', country: 'AU', importance: 3,
    displayName: 'ブロックRBA総裁：下院経済委員会への出席', sourceId: 'manual', sourceEvidence: 'aph.gov.au確認',
  };
  const ev = candidateToLedgerEvent(candidate, used);
  assert.equal(ev.time_status, 'unpublished');
  assert.equal(ev.datetime_jst, null);
  assert.equal(ev.halt_window_start_jst, null);
  assert.equal(ev.halt_window_end_jst, null);
});

test('candidateToLedgerEvent: importance=2はhalt_windowを計算しない', () => {
  const used = new Set();
  const candidate = {
    date: '2026-08-19', time: '23:00', kind: 'employment_indicator', country: 'US', importance: 2,
    displayName: 'JOLTS求人件数', sourceId: 'us_bls_fred', sourceEvidence: 'FRED release_id=192',
  };
  const ev = candidateToLedgerEvent(candidate, used);
  assert.equal(ev.halt_window_start_jst, null);
  assert.equal(ev.halt_window_end_jst, null);
});

// 2026-10-11新設（しょうさん指示: 週末スピルオーバー。Katharine Braddick副総裁の10/23金21:00
// BST＝JST10/24土05:00の実例）。harness.mjsがisWeekendSpillover:trueを付けた候補は、
// is_weekend_spillover:trueとして台帳へ記録され、halt_windowはcandidate.date（真の日付＝土）を
// 基準に計算されるため金曜側へ正しく跨る
test('candidateToLedgerEvent: isWeekendSpillover=trueの候補はis_weekend_spillover:trueを記録し、halt_windowは金曜側へ跨って計算される', () => {
  const used = new Set();
  const candidate = {
    date: '2026-10-24', time: '05:00', kind: 'official_speech', country: 'GB', importance: 3,
    displayName: null, sourceId: 'gb_boe_calendar', sourceEvidence: 'BOE events/upcoming-events',
    speakerLastName: 'Katharine Braddick', isWeekendSpillover: true,
  };
  const ev = candidateToLedgerEvent(candidate, used);
  assert.equal(ev.is_weekend_spillover, true);
  assert.equal(ev.date_jst, '2026-10-24');
  assert.equal(ev.time_status, 'published');
  assert.equal(ev.halt_window_start_jst, '2026-10-23T17:00:00+09:00'); // 05:00-12h=前日17:00（金曜）
  assert.equal(ev.halt_window_end_jst, '2026-10-24T01:00:00+09:00'); // 05:00-4h=当日01:00（土曜）
});

test('candidateToLedgerEvent: isWeekendSpilloverが無い通常の候補はis_weekend_spillover:falseになる', () => {
  const used = new Set();
  const candidate = {
    date: '2026-10-20', time: '18:00', kind: 'official_speech', country: 'GB', importance: 3,
    displayName: null, sourceId: 'gb_boe_calendar', sourceEvidence: 'BOE events/upcoming-events',
    speakerLastName: 'Megan Greene',
  };
  const ev = candidateToLedgerEvent(candidate, used);
  assert.equal(ev.is_weekend_spillover, false);
});

function syntheticReport(overrides = {}) {
  return {
    targetWeek: { start: '2026-08-17', end: '2026-08-21' },
    outcome: { status: 'OK', reasons: [] },
    residualWarnings: [],
    recurringMissingWarnings: [],
    results: [
      {
        id: 'au_rba', ok: true, skipped: false,
        thisWeek: [{ date: '2026-08-18', time: '13:30', kind: 'policy_rate', country: 'AU', importance: 3, displayName: 'RBA政策金利＆声明発表', rawTitle: 'Cash Rate', localDate: '2026-08-18', localTime: '14:30', tz: 'Australia/Sydney' }],
      },
    ],
    ...overrides,
  };
}

function syntheticSourcesConfig() {
  return {
    sources: [
      { id: 'au_rba', type: 'annual_schedule_config', access: { robots_check: true, targets: [{ url: 'https://www.rba.gov.au/schedules-events/board-meeting-schedules.html' }] } },
    ],
  };
}

test('buildLedger: 実データに近い合成入力からスキーマに合格する台帳を組み立てる', () => {
  const report = syntheticReport();
  const sourcesConfig = syntheticSourcesConfig();
  const manualEventsConfig = { entries: [] };
  const candidates = [
    { ...report.results[0].thisWeek[0], sourceId: 'au_rba', sourceEvidence: 'Cash Rate（ground truth一致確認済み）' },
  ];
  const expectedCoverageResult = { required: new Array(8).fill(0), missing: [] };
  const recurringChecksStatus = [{ name: '米雇用統計', applies_this_week: false, found: false }];

  const ledger = buildLedger({
    report, sourcesConfig, manualEventsConfig, candidates, expectedCoverageResult, recurringChecksStatus,
    pipelineVersion: 'test-pipeline-1', generatedAt: '2026-08-15T08:06:00+09:00',
  });

  const r = validateLedger(ledger);
  assert.deepEqual(r.errors, []);
  assert.equal(r.ok, true);
  assert.equal(ledger.meta.outcome, 'PUBLISH_READY');
  assert.equal(ledger.events.length, 1);
  assert.ok(ledger.sources.some((s) => s.source_id === 'manual'), '手動イベント用のmanualソースが常に追加される');
});

// raw_row_count: 2026-10-12追加（しょうさん指摘、米小売売上高欠落インシデントのフォローアップ）。
// harness.mjsのcheckWeeklyScrapeSourceが返すrawRowCount（ページ全体で解析できた行数、
// kind分類・対象週フィルタより前）が、extractor_result_count（対象週・対象kindに該当した件数）
// とは別にledger.sources[].raw_row_countへそのまま反映されることを確認する。実インシデント
// （us_censusがextractor_result_count:0のまま無警告で欠落）では「ページ自体が読めていなかった
// のか、対象週に該当行が無かっただけなのか」が台帳から区別できなかった。この2値が別々に
// 記録されることで、今後は台帳だけで区別できるようになる
test('buildLedger: report.results[].rawRowCountがsources[].raw_row_countへ反映される（ページ全体の行数と対象週該当件数を区別できる）', () => {
  const report = syntheticReport({
    results: [
      { id: 'au_rba', ok: true, skipped: false, rawRowCount: 0, thisWeek: [] },
    ],
  });
  const sourcesConfig = syntheticSourcesConfig();
  const ledger = buildLedger({
    report, sourcesConfig, manualEventsConfig: { entries: [] }, candidates: [],
    expectedCoverageResult: { required: new Array(8).fill(0), missing: [] },
    recurringChecksStatus: [], pipelineVersion: 'test-pipeline-1', generatedAt: '2026-08-15T08:06:00+09:00',
  });
  const auRba = ledger.sources.find((s) => s.source_id === 'au_rba');
  assert.equal(auRba.extractor_result_count, 0, '対象週に該当した件数は0件（us_censusの実インシデントと同じ状況）');
  assert.equal(auRba.raw_row_count, 0, 'ページ全体で解析できた行数も0件＝構造的な異常が疑われる状況として区別できる');

  const r = validateLedger(ledger);
  assert.deepEqual(r.errors, []);
});

test('buildLedger: ページ全体では多数の行が読めたが対象週該当は0件の場合、raw_row_countとextractor_result_countが異なる値になる（「対象週に該当行が無かっただけ」を示す）', () => {
  const report = syntheticReport({
    results: [
      { id: 'au_rba', ok: true, skipped: false, rawRowCount: 178, thisWeek: [] },
    ],
  });
  const sourcesConfig = syntheticSourcesConfig();
  const ledger = buildLedger({
    report, sourcesConfig, manualEventsConfig: { entries: [] }, candidates: [],
    expectedCoverageResult: { required: new Array(8).fill(0), missing: [] },
    recurringChecksStatus: [], pipelineVersion: 'test-pipeline-1', generatedAt: '2026-08-15T08:06:00+09:00',
  });
  const auRba = ledger.sources.find((s) => s.source_id === 'au_rba');
  assert.equal(auRba.extractor_result_count, 0);
  assert.equal(auRba.raw_row_count, 178);
});

test('buildLedger: rawRowCountを返さないsource（date_api_fred等）はraw_row_count:nullになる（後方互換・該当なしの既定値）', () => {
  const report = syntheticReport();
  const sourcesConfig = syntheticSourcesConfig();
  const candidates = [
    { ...report.results[0].thisWeek[0], sourceId: 'au_rba', sourceEvidence: 'Cash Rate（ground truth一致確認済み）' },
  ];
  const ledger = buildLedger({
    report, sourcesConfig, manualEventsConfig: { entries: [] }, candidates,
    expectedCoverageResult: { required: new Array(8).fill(0), missing: [] },
    recurringChecksStatus: [], pipelineVersion: 'test-pipeline-1', generatedAt: '2026-08-15T08:06:00+09:00',
  });
  const auRba = ledger.sources.find((s) => s.source_id === 'au_rba');
  assert.equal(auRba.raw_row_count, null);
});

// 2026-08-29追加（しょうさん指摘: weekly.ymlの冪等ガードが「対象週ファイルの存在有無」だけを見て
// いたため、手動実行が先取り生成した週をコード修正後も永久にスキップしてしまう不具合があった）。
// meta.generated_from_commitはこの冪等判定の材料になるため、渡した値がそのままmetaに載ること、
// 未指定時はnullになる（旧形式の台帳・ローカル生成との後方互換）ことを確認する
test('buildLedger: generatedFromCommitを渡すとmeta.generated_from_commitに反映され、未指定時はnullになる', () => {
  const report = syntheticReport();
  const sourcesConfig = syntheticSourcesConfig();
  const base = {
    report, sourcesConfig, manualEventsConfig: { entries: [] },
    candidates: [{ ...report.results[0].thisWeek[0], sourceId: 'au_rba', sourceEvidence: 'Cash Rate（ground truth一致確認済み）' }],
    expectedCoverageResult: { required: new Array(8).fill(0), missing: [] },
    recurringChecksStatus: [], pipelineVersion: 'test-pipeline-1', generatedAt: '2026-08-15T08:06:00+09:00',
  };

  const withCommit = buildLedger({ ...base, generatedFromCommit: '03fcd77b3dcc62205fe446a0c8c7e9f91b206c2e' });
  assert.equal(withCommit.meta.generated_from_commit, '03fcd77b3dcc62205fe446a0c8c7e9f91b206c2e');
  assert.equal(validateLedger(withCommit).ok, true);

  const withoutCommit = buildLedger(base);
  assert.equal(withoutCommit.meta.generated_from_commit, null);
  assert.equal(validateLedger(withoutCommit).ok, true);
});

// 2026-09-06追加（task #92、しょうさん指摘: generated_from_commit比較方式には
// 「パイプライン自身のcommit outputsステップでHEADが進むと保険cronが毎回誤って
// 再生成してしまう」欠陥があったため、scripts/lib/pipeline-code-hash.jsのハッシュ値へ移行）。
// meta.generated_from_code_hashに渡した値がそのまま反映され、未指定時はnullになることを確認する
test('buildLedger: generatedFromCodeHashを渡すとmeta.generated_from_code_hashに反映され、未指定時はnullになる', () => {
  const report = syntheticReport();
  const sourcesConfig = syntheticSourcesConfig();
  const base = {
    report, sourcesConfig, manualEventsConfig: { entries: [] },
    candidates: [{ ...report.results[0].thisWeek[0], sourceId: 'au_rba', sourceEvidence: 'Cash Rate（ground truth一致確認済み）' }],
    expectedCoverageResult: { required: new Array(8).fill(0), missing: [] },
    recurringChecksStatus: [], pipelineVersion: 'test-pipeline-1', generatedAt: '2026-08-15T08:06:00+09:00',
  };

  const withHash = buildLedger({ ...base, generatedFromCodeHash: 'a'.repeat(64) });
  assert.equal(withHash.meta.generated_from_code_hash, 'a'.repeat(64));
  assert.equal(validateLedger(withHash).ok, true);

  const withoutHash = buildLedger(base);
  assert.equal(withoutHash.meta.generated_from_code_hash, null);
  assert.equal(validateLedger(withoutHash).ok, true);
});

test('buildLedger: officialsConfigを渡すと規則生成命名（naming.js）がイベントへ反映される', () => {
  const report = syntheticReport({
    results: [
      {
        id: 'au_rba', ok: true, skipped: false,
        thisWeek: [{ date: '2026-08-18', time: '14:30', kind: 'press_conference', country: 'AU', importance: 3, displayName: null, rawTitle: 'Press Conference', localDate: '2026-08-18', localTime: '15:30', tz: 'Australia/Sydney' }],
      },
    ],
  });
  const sourcesConfig = syntheticSourcesConfig();
  const candidates = [
    { ...report.results[0].thisWeek[0], sourceId: 'au_rba', sourceEvidence: 'Press Conference（ground truth一致確認済み）' },
  ];
  const ledger = buildLedger({
    report, sourcesConfig, manualEventsConfig: { entries: [] }, officialsConfig: { officials },
    candidates, expectedCoverageResult: { required: new Array(8).fill(0), missing: [] },
    recurringChecksStatus: [], pipelineVersion: 'test-pipeline-1', generatedAt: '2026-08-15T08:06:00+09:00',
  });
  assert.equal(ledger.events[0].name_ja, 'ブロックRBA総裁の記者会見');
  assert.equal(ledger.events[0].name_resolution, 'rule_generated');
  const r = validateLedger(ledger);
  assert.equal(r.ok, true);
});

// task #34: 発表枠の束ね（bundle_id）。しょうさん確定ルール2026-08-15
// 「同一国×同一source_id×同一日×発表時刻90分以内」を既刊2週の実例で検証する
function ledgerEvent(overrides) {
  return {
    event_id: overrides.event_id,
    country: overrides.country,
    source_id: overrides.source_id,
    date_jst: overrides.date_jst,
    datetime_jst: overrides.datetime_jst,
    bundle_id: null,
    ...overrides,
  };
}

test('computeBundleIds: RBA3件クラスタ（13:30政策金利+13:30四半期報告+14:30会見）が既刊どおり1束になる', () => {
  const events = [
    ledgerEvent({ event_id: 'au-policy_rate-2026-08-11', country: 'AU', source_id: 'au_rba', date_jst: '2026-08-11', datetime_jst: '2026-08-11T13:30:00+09:00' }),
    ledgerEvent({ event_id: 'au-quarterly_report-2026-08-11', country: 'AU', source_id: 'au_rba', date_jst: '2026-08-11', datetime_jst: '2026-08-11T13:30:00+09:00' }),
    ledgerEvent({ event_id: 'au-press_conference-2026-08-11', country: 'AU', source_id: 'au_rba', date_jst: '2026-08-11', datetime_jst: '2026-08-11T14:30:00+09:00' }),
  ];
  const result = computeBundleIds(events);
  const bundleIds = new Set(result.map((e) => e.bundle_id));
  assert.equal(bundleIds.size, 1, '3件とも同一bundle_idのはず');
  assert.notEqual([...bundleIds][0], null);
  assert.equal(result[0].bundle_id, 'au-policy_rate-2026-08-11', '先頭（最も早い時刻）のevent_idがbundle_idになる');
});

test('computeBundleIds: CPI+コアCPI（同日同時刻・同一source）が1束、PPI+コアPPIは別の束になる', () => {
  const events = [
    ledgerEvent({ event_id: 'us-cpi-2026-08-12', country: 'US', source_id: 'us_bls_fred', date_jst: '2026-08-12', datetime_jst: '2026-08-12T21:30:00+09:00' }),
    ledgerEvent({ event_id: 'us-cpi-2026-08-12-2', country: 'US', source_id: 'us_bls_fred', date_jst: '2026-08-12', datetime_jst: '2026-08-12T21:30:00+09:00' }),
    ledgerEvent({ event_id: 'us-ppi-2026-08-13', country: 'US', source_id: 'us_bls_fred', date_jst: '2026-08-13', datetime_jst: '2026-08-13T21:30:00+09:00' }),
    ledgerEvent({ event_id: 'us-ppi-2026-08-13-2', country: 'US', source_id: 'us_bls_fred', date_jst: '2026-08-13', datetime_jst: '2026-08-13T21:30:00+09:00' }),
  ];
  const result = computeBundleIds(events);
  const cpiIds = new Set(result.slice(0, 2).map((e) => e.bundle_id));
  const ppiIds = new Set(result.slice(2, 4).map((e) => e.bundle_id));
  assert.equal(cpiIds.size, 1);
  assert.equal(ppiIds.size, 1);
  assert.notDeepEqual(cpiIds, ppiIds, '日付が異なるCPIとPPIは別の束になるはず（同一日制約）');
});

test('computeBundleIds: 同一時刻でも国・sourceが異なれば束ねない（CA/US雇用統計、同日21:30）', () => {
  const events = [
    ledgerEvent({ event_id: 'ca-employment_situation-2026-08-07', country: 'CA', source_id: 'ca_statcan', date_jst: '2026-08-07', datetime_jst: '2026-08-07T21:30:00+09:00' }),
    ledgerEvent({ event_id: 'us-employment_situation-2026-08-07', country: 'US', source_id: 'us_bls_fred', date_jst: '2026-08-07', datetime_jst: '2026-08-07T21:30:00+09:00' }),
  ];
  const result = computeBundleIds(events);
  assert.equal(result[0].bundle_id, null);
  assert.equal(result[1].bundle_id, null);
});

test('computeBundleIds: 単独イベント（束ね相手なし）はbundle_id:null、時刻未公表イベントも対象外', () => {
  const events = [
    ledgerEvent({ event_id: 'jp-opinions_summary-2026-08-10', country: 'JP', source_id: 'jp_boj', date_jst: '2026-08-10', datetime_jst: '2026-08-10T08:50:00+09:00' }),
    ledgerEvent({ event_id: 'jp-bond_auction-2026-08-04', country: 'JP', source_id: 'jp_mof', date_jst: '2026-08-04', datetime_jst: null }),
  ];
  const result = computeBundleIds(events);
  assert.equal(result[0].bundle_id, null);
  assert.equal(result[1].bundle_id, null);
});

test('computeBundleIds: 90分を超える間隔は束ねない（91分ギャップ）、90分ちょうどは束ねる', () => {
  const exact90 = computeBundleIds([
    ledgerEvent({ event_id: 'a', country: 'AU', source_id: 'x', date_jst: '2026-08-11', datetime_jst: '2026-08-11T10:00:00+09:00' }),
    ledgerEvent({ event_id: 'b', country: 'AU', source_id: 'x', date_jst: '2026-08-11', datetime_jst: '2026-08-11T11:30:00+09:00' }),
  ]);
  assert.equal(exact90[0].bundle_id, 'a');
  assert.equal(exact90[1].bundle_id, 'a');

  const over90 = computeBundleIds([
    ledgerEvent({ event_id: 'a', country: 'AU', source_id: 'x', date_jst: '2026-08-11', datetime_jst: '2026-08-11T10:00:00+09:00' }),
    ledgerEvent({ event_id: 'b', country: 'AU', source_id: 'x', date_jst: '2026-08-11', datetime_jst: '2026-08-11T11:31:00+09:00' }),
  ]);
  assert.equal(over90[0].bundle_id, null);
  assert.equal(over90[1].bundle_id, null);
});

test('buildLedger: RBA3件クラスタがbuildLedger()経由でも同一bundle_idになる', () => {
  const report = syntheticReport({
    results: [
      {
        id: 'au_rba', ok: true, skipped: false,
        thisWeek: [
          { date: '2026-08-11', time: '13:30', kind: 'policy_rate', country: 'AU', importance: 3, displayName: 'RBA政策金利＆声明発表', sourceEvidence: 'test' },
          { date: '2026-08-11', time: '13:30', kind: 'quarterly_report', country: 'AU', importance: 3, displayName: 'RBA四半期金融政策報告', sourceEvidence: 'test' },
          { date: '2026-08-11', time: '14:30', kind: 'press_conference', country: 'AU', importance: 3, displayName: 'ブロックRBA総裁の記者会見', sourceEvidence: 'test' },
        ],
      },
    ],
  });
  const sourcesConfig = syntheticSourcesConfig();
  const candidates = report.results[0].thisWeek.map((c) => ({ ...c, sourceId: 'au_rba' }));
  const ledger = buildLedger({
    report, sourcesConfig, manualEventsConfig: { entries: [] }, candidates,
    expectedCoverageResult: { required: [], missing: [] }, recurringChecksStatus: [],
    pipelineVersion: 'test-pipeline-1', generatedAt: '2026-08-15T08:06:00+09:00',
  });
  const bundleIds = new Set(ledger.events.map((e) => e.bundle_id));
  assert.equal(bundleIds.size, 1);
  assert.notEqual([...bundleIds][0], null);
  const r = validateLedger(ledger);
  assert.equal(r.ok, true);
});

test('buildLedger: report.outcome=HOLDのときledger.meta.outcome=HOLD・holdsが理由を含む', () => {
  const report = syntheticReport({ outcome: { status: 'HOLD', reasons: ['判定不能: 2件のソースが同時に失敗'] } });
  const sourcesConfig = syntheticSourcesConfig();
  const ledger = buildLedger({
    report, sourcesConfig, manualEventsConfig: { entries: [] }, candidates: [],
    expectedCoverageResult: { required: [], missing: [] }, recurringChecksStatus: [],
    pipelineVersion: 'test-pipeline-1', generatedAt: '2026-08-15T08:06:00+09:00',
  });
  assert.equal(ledger.meta.outcome, 'HOLD');
  assert.deepEqual(ledger.meta.holds, ['判定不能: 2件のソースが同時に失敗']);
  const r = validateLedger(ledger);
  assert.equal(r.ok, true);
});

// task #84（2026-08-30）: RBNZ・BOCのpress_conference追加時、schedule[]へのpolicy_rate/press_conference
// 追加漏れ（片方だけ日付を足し忘れる等）を今後の年次スケジュール更新時に検出するための実config監査。
// SNB/RBA/FRB/ECBは既存実装のため対象外（新規追加した2ソースの回帰防止が目的）
test('実config — boc_policy_rate/rbnz_policy_rateのpolicy_rate日程はすべてpress_conference日程を伴う（task #84）', () => {
  const sourcesConfig = JSON.parse(fs.readFileSync(path.join(__dirname, '..', 'config', 'official-sources.json'), 'utf8'));
  for (const id of ['boc_policy_rate', 'rbnz_policy_rate']) {
    const source = sourcesConfig.sources.find((s) => s.id === id);
    const policyRateDates = new Set(source.schedule.filter((e) => e.kind === 'policy_rate').map((e) => e.date));
    const pressConferenceDates = new Set(source.schedule.filter((e) => e.kind === 'press_conference').map((e) => e.date));
    assert.deepEqual([...policyRateDates].sort(), [...pressConferenceDates].sort(), `${id}: policy_rateとpress_conferenceの日付集合が一致しない`);
    assert.ok(source.announce_time_by_kind.press_conference, `${id}: announce_time_by_kind.press_conferenceが未定義`);
  }
});

// 2026-12-13追加（しょうさん指摘）: 12月分の未登録WARN（harness の decemberMissingWarnings）が meta.warnings に
// 「【要対応】12月分の日程が未登録」として載る
test('buildLedger: decemberMissingWarnings が meta.warnings に【要対応】として載る', () => {
  const report = {
    targetWeek: { start: '2026-12-14', end: '2026-12-18' },
    outcome: { status: 'OK', reasons: [] },
    results: [],
    residualWarnings: [], recurringMissingWarnings: [], catalogAuditWarnings: [],
    decemberMissingWarnings: [{ id: 'de_flash_pmi', ok: false, year: 2026, targetWeekInDecember: true, warn: '2026年12月の日程がscheduleに1件も無い（テスト）' }],
  };
  const ledger = buildLedger({
    report, sourcesConfig: { sources: [] }, manualEventsConfig: { entries: [] }, officialsConfig: { officials },
    candidates: [], expectedCoverageResult: { required: [], missing: [] }, recurringChecksStatus: [],
    pipelineVersion: 'test', generatedAt: '2026-12-12T09:00:00+09:00',
  });
  assert.ok(ledger.meta.warnings.includes('【要対応】12月分の日程が未登録: de_flash_pmi — 2026年12月の日程がscheduleに1件も無い（テスト）'), JSON.stringify(ledger.meta.warnings));
});
