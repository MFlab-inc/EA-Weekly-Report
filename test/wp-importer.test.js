'use strict';
// WordPress取り込みプラグイン（wordpress-plugin/ea-weekly-importer）のテスト。
// (1) PHPの単体テスト（実際の週報HTML・台帳を材料に、週ブロックの差し替え・追加・検証を確認）を実行する
// (2) 確認画面に出す「★★★件数・発表枠」のPHP版の計算が、週報に印字される値（build-report-data.js の
//     star3Total・releaseWindowCount）と全台帳で一致し、週報HTMLがあれば印字された値とも一致することを確認する
// PHPが無い環境ではスキップする（GitHub ActionsのubuntuランナーにはPHPが入っている）。
const { test } = require('node:test');
const assert = require('node:assert/strict');
const { execFileSync, spawnSync } = require('node:child_process');
const { readFileSync, readdirSync, existsSync } = require('node:fs');
const { join } = require('node:path');
const { ledgerToWeekInput } = require('../scripts/render/ledger-to-week-input.js');
const { buildReportData } = require('../scripts/render/build-report-data.js');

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

test('wp-importer: ★★★件数・発表枠のPHP版の計算が、週報に印字される値と全台帳で一致する', { skip: !hasPhp && 'php が無い' }, () => {
  const dir = join(ROOT, 'data', 'ledger');
  const files = readdirSync(dir).filter((f) => /^\d{4}-\d{2}-\d{2}\.json$/.test(f)).sort();
  assert.ok(files.length >= 10);
  const php = JSON.parse(execFileSync('php', [join(PLUGIN, 'tests', 'print-ledger-summaries.php'), ...files.map((f) => join(dir, f))], { encoding: 'utf8' }));
  const comments = JSON.parse(readFileSync(join(ROOT, 'config', 'event-comments.json'), 'utf8'));
  let withHtml = 0;
  for (const f of files) {
    const L = JSON.parse(readFileSync(join(dir, f), 'utf8'));
    const wi = ledgerToWeekInput(L, { reportMeta: 'x', createdDateJa: 'x', heroSummary: 'x', heroPills: [] }, comments);
    const rd = buildReportData(wi);
    const s = php[f];
    assert.ok(s.ok, `${f}: ${s.error}`);
    assert.equal(s.windows, rd.releaseWindowCount, `${f}: 発表枠 PHP=${s.windows} JS=${rd.releaseWindowCount}`);
    assert.equal(s.star3, rd.star3Total, `${f}: ★★★ PHP=${s.star3} JS=${rd.star3Total}`);
    assert.equal(s.outcome, L.meta.outcome, `${f}: outcome`);
    const ids = rd.days.flatMap((d) => [...d.events, ...(d.weekendSpilloverEvents || [])].map((e) => e.id)).sort();
    assert.deepEqual(s.event_ids, ids, `${f}: 対象イベントID`);
    const html = join(ROOT, 'output', `ea-weekly-${f.slice(0, 10).replace(/-/g, '')}.html`);
    if (existsSync(html)) {
      withHtml++;
      const m = readFileSync(html, 'utf8').match(/最重要（★★★）(\d+)件 ／ 発表枠 (\d+)/);
      assert.ok(m, `${html}: 印字が見つからない`);
      assert.equal(s.star3, Number(m[1]), `${f}: ★★★ PHP=${s.star3} HTML=${m[1]}`);
      assert.equal(s.windows, Number(m[2]), `${f}: 発表枠 PHP=${s.windows} HTML=${m[2]}`);
    }
  }
  assert.ok(withHtml >= 10);
});

test('wp-importer: 全週で、週報HTMLが安全確認と台帳との照合を通る', { skip: !hasPhp && 'php が無い' }, () => {
  const r = spawnSync('php', [join(PLUGIN, 'tests', 'check-all-weeks.php'), ROOT], { encoding: 'utf8' });
  assert.equal(r.status, 0, `${r.stdout}\n${r.stderr}`);
  assert.match(r.stdout, /checked=(\d+) failed=0/);
  assert.ok(Number(r.stdout.match(/checked=(\d+)/)[1]) >= 10);
});

test('wp-importer: 管理画面の確認画面・結果画面を、どの分岐でもPHPの警告なしで描画する', { skip: !hasPhp && 'php が無い' }, () => {
  const r = spawnSync('php', [join(PLUGIN, 'tests', 'check-admin-render.php'), PLUGIN], { encoding: 'utf8' });
  assert.equal(r.status, 0, `${r.stdout}\n${r.stderr}`);
  assert.match(r.stdout, /rendered=(\d+) with_warnings=0/);
  assert.ok(Number(r.stdout.match(/rendered=(\d+)/)[1]) >= 15);
});

test('wp-importer: 自動取り込みが確認する週は、土日に週報の生成（getTargetWeek）が作る週と一致する（1年分・1時間ごと）', { skip: !hasPhp && 'php が無い' }, () => {
  const { getTargetWeek } = require('../scripts/lib/dates.js');
  const stamps = [];
  // 2026-12-05（土）0時（日本時間）から1年分、1時間ごと
  const start = Date.parse('2026-12-04T15:00:00Z');
  for (let h = 0; h < 24 * 7 * 53; h++) stamps.push(new Date(start + h * 3600 * 1000).toISOString());
  const php = {};
  for (let i = 0; i < stamps.length; i += 2000) {
    Object.assign(php, JSON.parse(execFileSync('php', [join(PLUGIN, 'tests', 'print-target-weeks.php'), ...stamps.slice(i, i + 2000)], { encoding: 'utf8' })));
  }
  let weekend = 0;
  for (const ts of stamps) {
    const jst = new Date(Date.parse(ts) + 9 * 3600 * 1000);
    const dow = jst.getUTCDay(); // 0=日 6=土
    const hour = jst.getUTCHours();
    const inWindow = dow === 6 || dow === 0 || (dow === 1 && hour < 6);
    assert.equal(php[ts].in_window, inWindow, `in_window ${ts}`);
    if (dow === 6 || dow === 0) {
      weekend++;
      assert.equal(php[ts].week, getTargetWeek(new Date(ts)).targetWeekStart, `土日の確認する週 ${ts}`);
    }
    if (dow === 1 && hour < 6) {
      // 月曜の朝は、前日（日曜）に生成された週＝その日の月曜
      assert.equal(php[ts].week, getTargetWeek(new Date(Date.parse(ts) - 24 * 3600 * 1000)).targetWeekStart, `月曜朝の確認する週 ${ts}`);
    }
  }
  assert.ok(weekend > 2000);
});
