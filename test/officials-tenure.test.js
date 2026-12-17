'use strict';
// 役職者の在任期間（config/officials.jsonのsince/until）をイベントの日付で判定する仕組みのテスト
// （2026-12-17、しょうさん指示: ECB総裁・専務理事の交代を正式な就任日で切り替える）。
// 根拠: EU理事会（European Council）2026-12-16の発表
//   「Mr Hernández de Cos will succeed the outgoing President, Christine Lagarde, as of 8 February 2027.」
//   「Ms Boone will take up the position currently held by Isabel Schnabel and will begin her mandate on 4 January 2027.」
//   「Mr Brunnermeier will take up his position on 1 June 2027, succeeding Philip Lane」
const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const naming = require('../scripts/lib/naming');
const { candidateToLedgerEvent, resolveOfficialSpeechImportance, officialLookupDate } = require('../scripts/lib/build-ledger');
const { extractEcbSpeeches } = require('../scripts/checkers/extractors/ecb-speeches');
const { resolveCandidateEvent } = require('../scripts/lib/resolve-candidate');
const { deriveRequiredCoverage } = require('../scripts/lib/validate-expected-coverage');

const officialsConfig = JSON.parse(readFileSync(join(__dirname, '..', 'config', 'officials.json'), 'utf8'));
const officials = officialsConfig.officials;

test('isInOffice: sinceとuntilは両端を含む。未設定の側は制限しない。日付なしは判定しない', () => {
  const o = { since: '2027-01-04', until: '2027-05-31' };
  assert.equal(naming.isInOffice(o, '2027-01-03'), false);
  assert.equal(naming.isInOffice(o, '2027-01-04'), true);
  assert.equal(naming.isInOffice(o, '2027-05-31'), true);
  assert.equal(naming.isInOffice(o, '2027-06-01'), false);
  assert.equal(naming.isInOffice({ since: null, until: '2027-01-03' }, '1999-01-01'), true);
  assert.equal(naming.isInOffice({ since: '2019-11-01' }, '2099-12-31'), true);
  assert.equal(naming.isInOffice(o, undefined), true);
  assert.equal(naming.isInOffice(o, '2027-01-04T14:45:00+01:00'), true, '日時文字列は先頭の日付で判定する');
});

test('isInOffice: 年月だけのsince（既存エントリ。例 "2026-06"）はその月の1日から在任とみなす', () => {
  const o = { since: '2026-06' };
  assert.equal(naming.isInOffice(o, '2026-05-31'), false);
  assert.equal(naming.isInOffice(o, '2026-06-01'), true);
  assert.equal(naming.isInOffice(o, '2026-12-17'), true);
});

test('resolveGovernor(EU): 2/4のECB理事会はラガルド総裁、3/18からエルナンデスデコス総裁（境界は2/7→2/8）', () => {
  const at = (d) => naming.resolveGovernor(officials, 'EU', d)?.name_ja;
  assert.equal(at('2027-02-04'), 'ラガルド');
  assert.equal(at('2027-02-07'), 'ラガルド');
  assert.equal(at('2027-02-08'), 'エルナンデスデコス');
  assert.equal(at('2027-03-18'), 'エルナンデスデコス');
  assert.equal(at('2026-12-17'), 'ラガルド');
});

test('resolveOfficialBySurname(EU): シュナーベル→ブーン（1/3→1/4）、レーン→ブルネルマイヤー（5/31→6/1）を日付で切り替える', () => {
  const who = (name, d) => naming.resolveOfficialBySurname(officials, name, 'EU', d)?.name_ja || null;
  assert.equal(who('Isabel Schnabel', '2027-01-03'), 'シュナーベル');
  assert.equal(who('Isabel Schnabel', '2027-01-04'), null, '退任後の日付ではシュナーベル氏をECB専務理事として照合しない');
  assert.equal(who('Laurence Boone', '2027-01-03'), null, '就任前の日付ではブーン氏をECB専務理事として照合しない');
  assert.equal(who('Laurence Boone', '2027-01-04'), 'ブーン');
  assert.equal(who('Philip R. Lane', '2027-05-31'), 'レーン');
  assert.equal(who('Philip R. Lane', '2027-06-01'), null);
  assert.equal(who('Markus Brunnermeier', '2027-05-31'), null);
  assert.equal(who('Markus Brunnermeier', '2027-06-01'), 'ブルネルマイヤー');
  assert.equal(who('Christine Lagarde', '2027-02-07'), 'ラガルド');
  assert.equal(who('Christine Lagarde', '2027-02-08'), null);
  assert.equal(who('Pablo Hernández de Cos', '2027-02-08'), 'エルナンデスデコス');
  assert.equal(naming.resolveOfficialBySurname(officials, 'Pablo Hernández de Cos', 'EU', '2027-02-08').role_rank, 'governor');
});

test('resolveOfficialBySurname/resolveGovernor: 日付を渡さない従来の呼び出しは在任期間を見ない（後方互換）', () => {
  assert.equal(naming.resolveOfficialBySurname(officials, 'Christine Lagarde', 'EU').name_ja, 'ラガルド');
  assert.equal(naming.resolveOfficialBySurname(officials, 'Isabel Schnabel', 'EU').name_ja, 'シュナーベル');
  assert.equal(naming.resolveGovernor(officials, 'EU').name_ja, 'ラガルド');
});

// 台帳の名称（candidateToLedgerEvent）まで通して、ECB理事会の記者会見が日付の前後で正しい総裁名になること
const ecbPressCandidate = (date) => ({
  date, localDate: date, time: '22:45', localTime: '14:45', tz: 'Europe/Berlin',
  kind: 'press_conference', country: 'EU', importance: 3, sourceId: 'ecb_policy_rate',
});

test('candidateToLedgerEvent: 2027-02-04のECB記者会見は「ラガルドECB総裁の記者会見」', () => {
  const ev = candidateToLedgerEvent(ecbPressCandidate('2027-02-04'), new Set(), officials);
  assert.equal(ev.name_ja, 'ラガルドECB総裁の記者会見');
  assert.equal(ev.speaker_named, true);
});

test('candidateToLedgerEvent: 2027-03-18のECB記者会見は「エルナンデスデコスECB総裁の記者会見」', () => {
  const ev = candidateToLedgerEvent(ecbPressCandidate('2027-03-18'), new Set(), officials);
  assert.equal(ev.name_ja, 'エルナンデスデコスECB総裁の記者会見');
  assert.equal(ev.speaker_named, true);
});

test('candidateToLedgerEvent: 在任の判定は日本時間ではなく現地日付（localDate）で行う', () => {
  // 現地2/7の夜（日本時間では2/8）の会見はラガルド総裁のまま
  const c = { ...ecbPressCandidate('2027-02-08'), localDate: '2027-02-07' };
  assert.equal(candidateToLedgerEvent(c, new Set(), officials).name_ja, 'ラガルドECB総裁の記者会見');
});

test('ECB専務理事の講演: 就任後のブーン氏は★★（board_member）で名前つき、退任後のシュナーベル氏は未登録扱い', () => {
  const speech = (name, date) => ({
    date, localDate: date, time: '18:00', kind: 'official_speech', country: 'EU', importance: 2,
    sourceId: 'ecb_speeches', speakerLastName: name,
  });
  const boone = candidateToLedgerEvent(speech('Laurence Boone', '2027-01-11'), new Set(), officials);
  assert.equal(boone.name_ja, 'ブーンECB専務理事の発言');
  assert.equal(boone.speaker_named, true);
  const schnabelEv = candidateToLedgerEvent(speech('Isabel Schnabel', '2027-01-11'), new Set(), officials);
  assert.equal(schnabelEv.speaker_named, false, '退任後の話者名で始まる表示名とはみなさない（国名の前置きを残す）');
  assert.doesNotMatch(schnabelEv.name_ja, /シュナーベル/);
  assert.equal(resolveOfficialSpeechImportance(speech('Laurence Boone', '2027-01-11'), officials).warning, null);
  const after = resolveOfficialSpeechImportance(speech('Isabel Schnabel', '2027-01-11'), officials);
  assert.equal(after.importance, 2);
  assert.match(after.warning, /話者の格を判定できず/);
  const hdc = resolveOfficialSpeechImportance(speech('Pablo Hernández de Cos', '2027-03-01'), officials);
  assert.equal(hdc.importance, 3, '就任後のエルナンデスデコス総裁の講演は★★★');
});

// 実configの形の検査（交代を登録するときの書き間違いを防ぐ）
test('officials.json: since/untilはYYYY-MM-DD（sinceは既存の年月だけ表記も可）で、until>=since', () => {
  for (const o of officials) {
    const tag = `${o.role_ja} ${o.name_ja}`;
    if (o.since != null) assert.match(o.since, /^\d{4}-\d{2}(-\d{2})?$/, `${tag}: since`);
    if (o.until != null) {
      assert.match(o.until, /^\d{4}-\d{2}-\d{2}$/, `${tag}: untilは年月日まで書く`);
      if (o.since) assert.ok(o.until >= o.since, `${tag}: untilがsinceより前`);
    }
  }
});

test('officials.json: 同じ国の中銀総裁の在任期間は重ならない（同じ日に総裁が2人にならない）', () => {
  const byCountry = new Map();
  for (const o of officials.filter((x) => x.role_type === 'central_bank_governor')) {
    if (!byCountry.has(o.country)) byCountry.set(o.country, []);
    byCountry.get(o.country).push(o);
  }
  for (const [country, list] of byCountry) {
    const sorted = [...list].sort((a, b) => String(a.since || '').localeCompare(String(b.since || '')));
    for (let i = 1; i < sorted.length; i++) {
      const prev = sorted[i - 1];
      assert.ok(prev.until, `${country}: ${prev.name_ja}に後任がいるのにuntilが無い`);
      assert.ok(prev.until < sorted[i].since, `${country}: ${prev.name_ja}（〜${prev.until}）と${sorted[i].name_ja}（${sorted[i].since}〜）の在任が重なる`);
    }
  }
});

test('officials.json: ECBの交代3件が発表どおりの日付で登録されている', () => {
  const get = (n) => officials.find((o) => o.country === 'EU' && o.name_ja === n);
  assert.equal(get('ラガルド').until, '2027-02-07');
  assert.equal(get('エルナンデスデコス').since, '2027-02-08');
  assert.equal(get('エルナンデスデコス').role_type, 'central_bank_governor');
  assert.equal(get('シュナーベル').until, '2027-01-03');
  assert.equal(get('ブーン').since, '2027-01-04');
  assert.equal(get('レーン').until, '2027-05-31');
  assert.equal(get('ブルネルマイヤー').since, '2027-06-01');
  for (const n of ['エルナンデスデコス', 'ブーン', 'ブルネルマイヤー']) {
    assert.match(get(n).note, /暫定/, `${n}: カタカナ表記が暫定であることをnoteに書く`);
  }
});

test('deriveRequiredCoverage: 前任・後任の2行があっても国×kindは1件にまとめる', () => {
  const rules = { derived_rules: [{ name: '中銀のpolicy_rate担当ソース必須', officials_role_type: 'central_bank_governor', required_kind: 'policy_rate' }] };
  const required = deriveRequiredCoverage(officialsConfig, rules);
  assert.equal(required.filter((r) => r.country === 'EU').length, 1);
  assert.equal(new Set(required.map((r) => `${r.country}|${r.kind}`)).size, required.length);
});

// 現地日付（localDate）を持たない講演RSS（ecb_speeches: configに発表元タイムゾーンが無く、
// resolve-candidate.jsはutcInstantだけを持つ候補を作る）でも、日本時間の日付ではなく中銀の所在地
// （ECB=フランクフルト）の日付で在任を判定する。5/31 18:00 CESTは日本時間では6/1 01:00
const ecbRss = (items) => `<rss><channel>${items.map(([title, pubDate], i) =>
  `<item><title>${title}</title><link>https://www.ecb.europa.eu/press/key/date/2027/html/ecb.sp27053${i}.en.html</link><pubDate>${pubDate}</pubDate></item>`).join('')}</channel></rss>`;

test('ecb_speeches（現地日付なし）: 5/31夜の講演はレーン専務理事として照合し、6/1就任のブルネルマイヤー氏としては照合しない', () => {
  const r = extractEcbSpeeches(ecbRss([
    ['Philip R. Lane: Monetary policy outlook', 'Mon, 31 May 2027 18:00:00 +0200'],
    ['Markus Brunnermeier: Introductory remarks', 'Mon, 31 May 2027 18:00:00 +0200'],
  ]));
  assert.equal(r.ok, true);
  // scripts/checkers/harness.mjs の ecb_speeches.toRow と同じ形の行にする（utcInstant=RSSのpubDate）
  const rows = r.items.map((it) => ({ title: it.title, utcInstant: it.pubDateRaw, kind: 'official_speech', speakerLastName: it.speakerLastName }));
  const cands = rows.map((row) => resolveCandidateEvent(row, { country: 'EU', kind: 'official_speech', tz: undefined, eventNames: [], importanceRules: {}, ruleGenerated: true }));
  for (const c of cands) {
    assert.equal(c.ok, true);
    assert.equal(c.date, '2027-06-01', '日本時間では6/1');
    assert.equal(officialLookupDate(c), '2027-05-31', '在任判定は現地（フランクフルト）の5/31');
  }
  const [lane, brunnermeier] = cands.map((c) => ({ ...c, sourceId: 'ecb_speeches', importance: 2 }));
  assert.equal(candidateToLedgerEvent(lane, new Set(), officials).name_ja, 'レーンECB専務理事の発言');
  assert.equal(resolveOfficialSpeechImportance(lane, officials).warning, null);
  assert.doesNotMatch(candidateToLedgerEvent(brunnermeier, new Set(), officials).name_ja, /ブルネルマイヤー/);
  assert.match(resolveOfficialSpeechImportance(brunnermeier, officials).warning, /話者の格を判定できず/);
});
