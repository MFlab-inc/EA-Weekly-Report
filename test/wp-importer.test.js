'use strict';
// WordPress取り込みプラグイン（wordpress-plugin/ea-weekly-importer）のテスト。
// (1) PHPの単体テスト（実際の週報HTML・台帳を材料に、週ブロックの差し替え・追加・検証を確認）を実行する
// (2) 確認画面に出す「★★★件数・発表枠」のPHP版の計算が、週報の描画（ledger-to-week-input.js）と
//     全台帳で一致することを確認する
// PHPが無い環境ではスキップする（GitHub ActionsのubuntuランナーにはPHPが入っている）。
const { test } = require('node:test');
const assert = require('node:assert/strict');
const { execFileSync, spawnSync } = require('node:child_process');
const { readFileSync, readdirSync } = require('node:fs');
const { join } = require('node:path');
const { ledgerToWeekInput } = require('../scripts/render/ledger-to-week-input.js');

const ROOT = join(__dirname, '..');
const PLUGIN = join(ROOT, 'wordpress-plugin', 'ea-weekly-importer');
const hasPhp = spawnSync('php', ['-v']).status === 0;

test('wp-importer: PHPの単体テストがすべて通る', { skip: !hasPhp && 'php が無い' }, () => {
  const r = spawnSync('php', [join(PLUGIN, 'tests', 'run-unit-tests.php'), ROOT], { encoding: 'utf8' });
  assert.equal(r.status, 0, `${r.stdout}\n${r.stderr}`);
  assert.match(r.stdout, /fail=0/);
});

test('wp-importer: PHPの構文チェック（全ファイル）', { skip: !hasPhp && 'php が無い' }, () => {
  const files = [];
  const walk = (d) => readdirSync(d, { withFileTypes: true }).forEach((e) => (e.isDirectory() ? walk(join(d, e.name)) : e.name.endsWith('.php') && files.push(join(d, e.name))));
  walk(PLUGIN);
  assert.ok(files.length >= 4);
  for (const f of files) {
    const r = spawnSync('php', ['-l', f], { encoding: 'utf8' });
    assert.equal(r.status, 0, `${f}: ${r.stdout}${r.stderr}`);
  }
});

test('wp-importer: ★★★件数・発表枠のPHP版の計算が、週報の描画と全台帳で一致する', { skip: !hasPhp && 'php が無い' }, () => {
  const dir = join(ROOT, 'data', 'ledger');
  const files = readdirSync(dir).filter((f) => /^\d{4}-\d{2}-\d{2}\.json$/.test(f)).sort();
  assert.ok(files.length >= 10);
  const php = JSON.parse(execFileSync('php', [join(PLUGIN, 'tests', 'print-ledger-summaries.php'), ...files.map((f) => join(dir, f))], { encoding: 'utf8' }));
  const comments = JSON.parse(readFileSync(join(ROOT, 'config', 'event-comments.json'), 'utf8'));
  for (const f of files) {
    const L = JSON.parse(readFileSync(join(dir, f), 'utf8'));
    const wi = ledgerToWeekInput(L, { reportMeta: 'x', createdDateJa: 'x', heroSummary: 'x', heroPills: [] }, comments);
    let windows = 0;
    for (const d of wi.days) windows += (d.windowGroups || []).length + (d.weekendSpilloverWindowGroups || []).length;
    const s = php[f];
    assert.ok(s.ok, `${f}: ${s.error}`);
    assert.equal(s.windows, windows, `${f}: 発表枠 PHP=${s.windows} JS=${windows}`);
    assert.equal(s.star3, L.events.filter((e) => e.importance === 3).length, `${f}: ★★★`);
    assert.equal(s.outcome, L.meta.outcome, `${f}: outcome`);
  }
});
