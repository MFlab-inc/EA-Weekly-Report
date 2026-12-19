'use strict';
// ECB議事要旨（Accounts of the monetary policy meeting）の2027-01-21分（2026-12-16-17会合分）。
// 12/21週の土曜監査（2026-12-19）で、Accountsの登録が2026-08-27分で止まっていたことが見つかった。
// ECB公式のAccounts一覧ページの『Next release: 21 January 2027』で確認して追加した。時刻はページに無いため時刻なし
const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { candidateToLedgerEvent } = require('../scripts/lib/build-ledger');

const read = (p) => JSON.parse(readFileSync(join(__dirname, '..', 'config', p), 'utf8'));
const sourcesConfig = read('official-sources.json');
const importanceRules = read('importance-rules.json');
const eventNames = read('event-names.json').entries;
const officials = read('officials.json').officials;

test('ecb_policy_rate: 2027-01-21のECB議事要旨が★★★・時刻なしで台帳に載る（停止目安は作らない）', async () => {
  const { annualEntryToCandidate } = await import('../scripts/phase1/observation-run.mjs');
  const source = sourcesConfig.sources.find((s) => s.id === 'ecb_policy_rate');
  const entry = source.schedule.find((e) => e.date === '2027-01-21' && e.kind === 'minutes_summary');
  assert.ok(entry, '2027-01-21のminutes_summaryが登録されていない');
  const candidate = annualEntryToCandidate(entry, source, importanceRules, eventNames);
  assert.equal(candidate.date, '2027-01-21');
  assert.equal(candidate.time, null, '公表時刻は公式ページに無いため推測で入れない');
  assert.equal(candidate.importance, 3);
  const ev = candidateToLedgerEvent({ ...candidate, sourceId: source.id }, new Set(), officials);
  assert.equal(ev.name_ja, 'ECB議事要旨');
  assert.equal(ev.importance, 3);
  assert.equal(ev.datetime_jst, null);
  assert.equal(ev.halt_window_start_jst, null);
});
