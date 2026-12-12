#!/usr/bin/env node
// 公式ソースチェッカー共通ハーネス（SPEC §3.1・§3.4・§3.5）。
// config/official-sources.json を読み込み、type別に対象週の候補イベントを照合し、
// 失敗があればフェールクローズ判定（scripts/lib/fail-closed.js）でOK/WARN/HOLDを決める。
//
// I/O（fetch・ファイル書き込み）とロジックを分離してある: runChecks()以下は
// fetchImpl・robotsCheckerを引数で受け取る純粋寄りの関数のため、テストではfetchを
// モックして実ネットワークなしに検証できる。main()のみが実際のconfig読み込み・fetch・
// ファイル書き込みを行うCLIエントリ。
//
// 2026-08-14: weekly_scrapeソースのうちus_census/au_abs/gb_onsは発表元別の抽出ルールを実装済み
// （scripts/checkers/extractors/・実データfixtureで既刊ground truthと一致確認済み。docs/phase1-official-sources.md参照）。
// nz_statsnz/ca_statcanは実測の結果、静的HTML取得だけでは日程一覧を抽出できないことが判明した
// （SPAのJS描画・検索フォームのAJAX結果のため）。この2元は EXTRACTORS未登録のまま=「抽出ルール未実装」で
// 明示的にok:falseを返す（フェールクローズ設計により、抽出ロジックが無い状態で誤って「イベントなし」を
// 返すことはしない）。実運用cron（weekly.yml）にはtask #12までworkflows-draft/から移設しないため、
// 現時点でこのハーネスがHOLDを返しても実配信には影響しない。
import { readFileSync, mkdirSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { getTargetWeek, formatYmd, parseYmd, addDays, isWithinWeek } from '../lib/dates.js';
import { decideRunOutcome, isExpectedThisWeek, checkResidualMonitoring, checkDecemberScheduleRegistered, checkRecurringMissing, combineOutcomes } from '../lib/fail-closed.js';
import { matchesRecurringRule } from '../lib/recurring-rules.js';
import { createRobotsChecker } from '../lib/robots.js';
import { resolveCandidateEvent, resolveKindCandidates } from '../lib/resolve-candidate.js';
import { applyWeekendSpillover } from '../lib/tz-convert.js';
import { extractCensusCalendar } from './extractors/census.js';
import { extractAbsCalendar } from './extractors/abs.js';
import { extractOnsReleases } from './extractors/ons.js';
import { extractNzNextRelease } from './extractors/nz-statsnz.js';
import { extractBocPolicyRateSchedule } from './extractors/boc-policy-rate.js';
import { extractMofAuctions } from './extractors/mof.js';
import { extractUsTreasuryAuctions } from './extractors/us-treasury.js';
import { extractFrbSpeeches } from './extractors/frb-speeches.js';
import { extractFrbCalendar } from './extractors/frb-calendar.js';
import { extractBoeSpeeches } from './extractors/boe-speeches.js';
import { extractBoeCalendar } from './extractors/boe-calendar.js';
import { extractBocSpeeches } from './extractors/boc-speeches.js';
import { extractRbaSpeeches } from './extractors/rba-speeches.js';
import { extractRbaCalendar } from './extractors/rba-calendar.js';
import { extractEcbSpeeches } from './extractors/ecb-speeches.js';
import { extractSnbSpeeches } from './extractors/snb-speeches.js';
import { extractSnbEvents } from './extractors/snb-policy-rate.js';
import { extractBojSpeeches } from './extractors/boj-speeches.js';
import { extractNzStatsCalendar } from './extractors/nz-stats-calendar.js';

export const USER_AGENT = 'MFlab-EA-Weekly/1.0 (+https://github.com/MFlab-inc/EA-Weekly-Report; checker-harness)';

// recurring_checks の名称→担当kind（＋任意でsourceId）の対応（config/importance-rules.json）。
// ルールが増えたらここに追記する。
// sourceId省略時（米雇用統計・米CPI等）: そのkindを検出した結果が「どのソース由来でも」あれば
// 充足とみなす（複数ソースが同じkindを担当し得るため）。
// sourceId指定時（中国PMI等）: 特定のソースIDの結果に限定してfoundKindsを照合する。理由:
// pmi_ism・employment_indicatorはus_ism/ca_ivey等の実装済みソースとkindが重複するため、
// sourceId指定なしでkindだけ見ると「別ソース（例: 米ISM）がその週たまたま該当した」ことで
// 未実装ソースの欠落が覆い隠されてしまう（誤ってWARNが消える）。sourceId指定はこれを防ぐ
const RECURRING_CHECK_MATCH = {
  米雇用統計: { kind: 'employment_situation' },
  米CPI: { kind: 'cpi' },
  // task #89（2026-09-06、しょうさん指摘: 毎週発表の米新規失業保険申請件数が完全に未実装で
  // 恒常的に欠落していたと発覚）。us_bls_fred（FRED release_id=180）が唯一の担当ソースのため
  // sourceId指定は不要（他ソースとkindが重複しない）
  米新規失業保険申請件数: { kind: 'jobless_claims' },
  // RBA総裁下院経済委員会証言（testimony）は担当ソース未定義（task #18）のため、
  // このWARNは恒常的に出続ける想定。しょうさんが手動でその週の実施有無を確認する運用
  RBA総裁下院経済委員会証言: { kind: 'testimony' },
  // 中国PMI・英建設業PMI・ADP雇用統計（task #16、抽出未実装・status=pending_recon）は
  // いずれも★★・毎月発生のため、担当ソースがpending_reconである限り恒常的にWARNが出続ける
  // 想定（しょうさん指示2026-08-15: HOLDではなくWARNで可視化することが必須要件。担当ソースが
  // skipped扱いのため、そもそもfailuresに計上されずHOLDにはならない。本エントリが無いと
  // WARNすら出ず完全に無警告で欠落するため追加した）。日付範囲は既知の一般的な公表時期
  // （月初〜第1週）に基づく暫定粒度（RBA証言と同様、task #16で正確な担当ソースが確定するまでの
  // 措置。誤検知よりも見落とし防止を優先する）
  // 2026-11-28: 中国PMIはcn_pmiをannual_schedule_config（RatingDog製造業PMIの規則生成schedule）へ
  // 切り替えたため、importance-rules.json側をschedule_source_id:cn_pmi方式へ変更した（恒常WARNは解消。
  // 米小売売上高と同じく、RECURRING_CHECK_MATCHとの対応ずれを検知する安全網として残す）
  中国PMI: { kind: 'pmi_ism', sourceId: 'cn_pmi' },
  英国建設業PMI: { kind: 'pmi_ism', sourceId: 'gb_construction_pmi' },
  ADP雇用統計: { kind: 'employment_indicator', sourceId: 'us_adp' },
  // task #87（2026-08-30、しょうさん指摘）: au_absはactive状態のソースだが、future-releases-calendarの
  // 掲載horizonが直近1ヶ月強のみのため、対象発表日がhorizon外だとweekly_scrapeが無警告のまま
  // 検出できない（担当ソース自体が無いcn_pmi等とは異なる種類の欠落）。sourceId指定でau_abs自身が
  // その週に見つけられたかを機械的に可視化する
  '豪州GDP（ABS）': { kind: 'gdp', sourceId: 'au_abs' },
  '豪州貿易収支（ABS）': { kind: 'trade_balance', sourceId: 'au_abs' },
  // 2026-10-12新設（しょうさん指摘: 10/12週の米小売売上高[9月分、10/15発表]がus_censusで
  // 無警告のまま欠落していた。recurring_check_refsではなくRECURRING_CHECK_MATCH＋
  // importance-rules.jsonの登録が実際のWARN生成経路のため、ここに追加する）。
  // 同日改訂: retail_salesはus_census（weekly_scrape、calendar-listview.html）から
  // us_census_retail_sales（annual_schedule_config、Census公式の年間発表予定）へ担当を
  // 切り替えた（us_census.kindsからretail_salesを除外済み）ため、sourceIdもそちらへ変更する。
  // CA/GB/AU/NZ等他国のソースも同kind=retail_salesを使うため、sourceId指定なしでは他国の
  // 該当がus_census_retail_sales側の欠落（設定ミス等）を覆い隠してしまう点は変わらない
  米小売売上高: { kind: 'retail_sales', sourceId: 'us_census_retail_sales' },
  // 2026-10-12新設（しょうさん指摘: calendar-listview.htmlの年ロールオーバーにより
  // trade_balanceもweekly_scrapeからannual_schedule_config（us_census_trade_balance）へ
  // 切り替えたため、米小売売上高と同じsourceId指定のrecurring_checkを追加する）
  米貿易収支: { kind: 'trade_balance', sourceId: 'us_census_trade_balance' },
  // 2026-10-26新設（しょうさん指摘、GPTの指摘の検証を経て）: 日銀総裁定例記者会見は
  // jp_boj（kinds:[policy_rate,opinions_summary,minutes_summary]）にpress_conferenceが
  // 未登録・mpm_index.htmlが時刻情報を一切持たないページのため構造的に取得できず、
  // 過去のBOJ会合でも一度も掲載されたことが無い恒常的な欠落だった。jp_boj_speeches
  // （公表予定ページ、extractBojSpeechesの「総裁定例記者会見（予定）」セクション抽出）を
  // 新たな担当ソースとする。sourceId指定する理由: press_conferenceはECB/FRB/BOC/RBNZ等
  // 他国でも使うkindのため、指定無しでは他国の該当がjp_boj_speeches側の欠落を覆い隠してしまう
  日銀総裁定例記者会見: { kind: 'press_conference', sourceId: 'jp_boj_speeches' },
};

// jp_mof向け: auction_calendar_index.htmは月別ローリング公表（年次一括ではない）ため、対象週が
// またがる月ごとに{YY}{MM}e.htmを動的に組み立てる（config/official-sources.json jp_mof.access.
// month_url_patternのプレースホルダを置換）。週が月をまたぐ場合（例: 1/28〜2/3）は2ページとも対象にする
function buildMofMonthTargets(source, targetWeek) {
  const pattern = source.access?.month_url_pattern;
  if (!pattern) return source.access?.targets || [];
  const months = [...new Set([targetWeek.targetWeekStart.slice(0, 7), targetWeek.targetWeekEnd.slice(0, 7)])].sort();
  return months.map((ym) => {
    const [y, m] = ym.split('-');
    const yy = y.slice(2);
    return { label: `auction_calendar_${yy}${m}`, url: pattern.replace('{YY}', yy).replace('{MM}', m) };
  });
}

// nz_stats_calendar向け: calendar-exportはmonth/yearクエリで対象月のICSを返す（jp_mofと同じ
// 月別ローリング取得パターン）。週が月をまたぐ場合は両月とも対象にする（2026-08-22、task #66/#70）
function buildNzCalendarMonthTargets(source, targetWeek) {
  const base = source.access?.calendar_export_base_url;
  if (!base) return source.access?.targets || [];
  const months = [...new Set([targetWeek.targetWeekStart.slice(0, 7), targetWeek.targetWeekEnd.slice(0, 7)])].sort();
  return months.map((ym) => {
    const [y, m] = ym.split('-');
    return { label: `calendar_export_${y}${m}`, url: `${base}?month=${Number(m)}&year=${y}` };
  });
}

// au_abs向け: future-releases-calendar（デフォルトページ）の掲載horizonは固定ローリング窓ではなく
// 変動するため、月末近辺のスクレイプでは翌月序盤の発表（例: 2026-10-01発表の貿易収支）が掲載範囲外に
// なり得る（2026-10-03、しょうさん指摘: 9/28週で実際に発生。au-trade-balance-2026-09-03に続き2件目）。
// ABS自身がページ内の「Choose month」ナビゲーションとして提供している月指定URL
// （/future-releases-calendar/YYYYMM）は、GitHub Actions実測（2026-10-03）で対象月の約1〜2ヶ月前
// 時点で既に該当月の全リリースを掲載していることを確認済み（11月ページで11/5分、12月ページで
// 12/3分の貿易収支をそれぞれ発表の1〜2ヶ月前に検出）。ABSの各リリースは必ず自分の暦月のページに
// 載る（他の月のページに先行掲載されることはない、2026-10-03実測で確認）ため、jp_mofと同様
// 対象週の月（またがる場合は両方）のみを対象にすれば足り、us_frb_calendarのような翌月先読みは不要
function buildAbsMonthTargets(source, targetWeek) {
  const pattern = source.access?.month_url_pattern;
  if (!pattern) return source.access?.targets || [];
  const months = [...new Set([targetWeek.targetWeekStart.slice(0, 7), targetWeek.targetWeekEnd.slice(0, 7)])].sort();
  return months.map((ym) => {
    const [y, m] = ym.split('-');
    return { label: `calendar_${y}${m}`, url: pattern.replace('{YEAR}', y).replace('{MONTH}', m) };
  });
}

const FRB_CALENDAR_MONTH_NAMES = [
  'january', 'february', 'march', 'april', 'may', 'june',
  'july', 'august', 'september', 'october', 'november', 'december',
];

// us_frb_calendar向け: newsevents/{年}-{月名}.htmは月別ページのため、対象週が月をまたぐ場合は
// 両月とも対象にする（jp_mofと同じ月別ローリング取得パターン）。加えて、講演は数日〜1週間程度
// 前から事前公表される（実測確認済み。task #94フォローアップ）ため、対象週を含む月の翌月分も
// 常にfetch対象へ含め、月末近くの対象週で翌月分の講演がまだ翌月ページにしか載っていないケースに
// 備える（2026-09-19新設）
function buildFrbCalendarMonthTargets(source, targetWeek) {
  const pattern = source.access?.month_url_pattern;
  if (!pattern) return source.access?.targets || [];
  const weekMonths = [targetWeek.targetWeekStart.slice(0, 7), targetWeek.targetWeekEnd.slice(0, 7)];
  const [lastY, lastM] = weekMonths[weekMonths.length - 1].split('-').map(Number);
  const nextYm = lastM === 12 ? `${lastY + 1}-01` : `${lastY}-${String(lastM + 1).padStart(2, '0')}`;
  const months = [...new Set([...weekMonths, nextYm])].sort();
  return months.map((ym) => {
    const [y, m] = ym.split('-');
    const monthName = FRB_CALENDAR_MONTH_NAMES[Number(m) - 1];
    return { label: `calendar_${y}${m}`, url: pattern.replace('{YEAR}', y).replace('{MONTH_NAME}', monthName) };
  });
}

// weekly_scrapeソースごとの抽出関数レジストリ。source.idで引く。
// primaryLabel: source.access.targetsのうち抽出に使うfetch結果のlabel（未指定の場合はfetch成功した
// 全targetをparseFnで解析しrowsをマージする。動的複数ページ生成のjp_mof等で使用）
// buildTargets: (source, targetWeek) => [{label, url}]（省略時はsource.access.targetsをそのまま使う。
// 月別ローリング公表など対象週に応じてURLを動的生成する必要があるソース向け）
// parseFn: (生テキスト, {targetWeek, source}) → { ok, rows }（rows内の各行を toRow() で共通行形式へ変換。
// 第2引数は対象週フィルタ等が必要な抽出関数向けの追加コンテキスト。既存の単一引数parseFnは無視して動作する）
// toRow: 抽出結果の1行 → { title, date?, localTime?, utcInstant?, kind? }（resolveCandidateEventの入力形。
// kindを含めるとSPEC §4.2の規則生成命名kind向けのruleGenerated分岐が効く。他行分類classifyRowKindより優先）
const WEEKLY_SCRAPE_EXTRACTORS = {
  // 2026-10-12改訂（しょうさん指摘）: retail_sales・trade_balanceとも年次確定schedule型
  // （us_census_retail_sales・us_census_trade_balance）へ移行したためkinds:[]（配線の都合で
  // us_census自体は削除せず残す）。calendar-listview.htmlの構造的健全性（0行失敗・年ロールオーバー
  // 失敗）を監視するセンチネルとしての役割のみ持つ。ctx.targetWeekを渡し、年ロールオーバー検知
  // （census.jsのextractCensusCalendar参照）を有効にする
  us_census: {
    primaryLabel: 'calendar_listview',
    parseFn: (body, ctx) => extractCensusCalendar(body, ctx.targetWeek),
    toRow: (r) => ({ title: r.title, date: r.date, localTime: r.localTime }),
  },
  // 2026-10-03変更（しょうさん指摘、9/28週の貿易収支取りこぼし対応）: デフォルトページ単体
  // （primaryLabel方式）からbuildTargets方式へ変更。対象週の月に応じた月指定URLを動的生成し、
  // フェッチ成功した全ページの抽出結果をマージする（buildAbsMonthTargets参照）
  au_abs: {
    buildTargets: buildAbsMonthTargets,
    parseFn: extractAbsCalendar,
    toRow: (r) => ({ title: r.title, utcInstant: r.utcInstant }),
  },
  gb_ons: {
    // 2026-08-15追記（しょうさん指摘: 登録済みソースの全kind未マッピングが欠損主因）:
    // primaryLabelを外し、query=GDP・query=CPIの2ターゲットをマージする方式へ変更した
    // （CPIは実APIレスポンスのfixture化・ライブ検証が未実施。task #41参照。既存GDPターゲットの
    // 挙動は変わらず、fetch失敗したターゲットは黙ってスキップされるだけなので後方互換）
    parseFn: extractOnsReleases,
    toRow: (r) => ({ title: r.title, utcInstant: r.utcInstant }),
  },
  // titleは固定文字列（このソースはLabour market statistics専用の抽出のため、汎用カレンダーの
  // ような複数系列スクレイプではない）。localTimeはconfig/official-sources.jsonの
  // nz_statsnz.announce_time_by_kind.employment_situation.local_timeと同じ値を保つこと
  nz_statsnz: {
    primaryLabel: 'latest_labour_market_release',
    parseFn: extractNzNextRelease,
    toRow: (r) => ({ title: 'Labour market statistics', date: r.releaseDate, localTime: '10:45' }),
  },
  // BOC: row.kindが抽出側で確定済み（policy_rate / quarterly_report）。2026-08-15にconfig側の
  // boc_policy_rateはannual_schedule_config型へ格上げ済み（runChecks()はsource.typeで分岐するため
  // 本番経路では到達しない）。このマッピングはtest/harness.test.jsの「row.kind確定型」汎用回帰テスト
  // （event-names.json未登録でも抽出成功しdisplayNameがnullで返ることの検証）のために意図的に残している
  boc_policy_rate: {
    primaryLabel: 'upcoming_events',
    parseFn: extractBocPolicyRateSchedule,
    toRow: (r) => ({ title: r.title, date: r.date, localTime: r.localTime, kind: r.kind }),
  },
  // MOF: row.kind='bond_auction'は抽出側で確定済み（time-exempt。resolveCandidateEventのTIME_EXEMPT_KINDS
  // 分岐でtime:null扱い）。primaryLabel未指定のためbuildTargetsが返す全月ページをマージして解析する。
  // tenorJa（年限、例「10年」）はresolveCandidateEvent経由で候補へ引き継がれ、
  // scripts/lib/build-ledger.jsのresolveRuleGeneratedName()がSPEC §4.2の国債入札命名テンプレート
  // （naming.bondAuctionNameJp）で使う（2026-08-15配線）
  jp_mof: {
    buildTargets: buildMofMonthTargets,
    parseFn: extractMofAuctions,
    toRow: (r) => ({ title: r.issueRaw, date: r.date, kind: r.kind, tenorJa: r.tenorJa }),
  },
  // 米財務省: extractUsTreasuryAuctionsは(json, weekStart, weekEnd)を取るため、harnessが渡す
  // 第2引数ctx.targetWeekから抽出する。row.kind='bond_auction'は抽出側で確定済み（MOFと同様time-exempt）。
  // tenorJaはMOFと同様naming.bondAuctionNameUsで使う（2026-08-15配線）
  us_treasury: {
    primaryLabel: 'fiscaldata_upcoming_auctions',
    parseFn: (body, ctx) => extractUsTreasuryAuctions(body, ctx.targetWeek.targetWeekStart, ctx.targetWeek.targetWeekEnd),
    toRow: (r) => ({ title: r.securityTerm, date: r.date, kind: r.kind, tenorJa: r.tenorJa }),
  },
  // FRB理事講演: pubDateが絶対UTC値のためutcInstantとして渡す（DST判定不要）。row.kind='official_speech'は
  // ここで付与する（SPEC §4.2の規則生成命名kind）。speakerLastName（抽出元RSSタイトルの姓）は
  // resolveCandidateEvent経由で候補へ引き継がれ、resolveRuleGeneratedName()がnaming.resolveOfficialBySurname
  // で照合を試みる（2026-08-15配線）が、2026-08-15時点officials.jsonにFRB理事個人（議長以外）が
  // 未登録（task #17）のため実運用では常に不一致→役職のみ命名（SPEC §4.2のverified:falseフォールバック）
  us_frb_speeches: {
    primaryLabel: 'speeches_rss',
    parseFn: extractFrbSpeeches,
    toRow: (r) => ({ title: r.title, utcInstant: r.pubDateRaw, kind: 'official_speech', speakerLastName: r.speakerLastName }),
  },
  // FRB事前公表カレンダー: us_frb_speeches（講演実施後にしか追加されない）を補う事前検出用
  // （task #94フォローアップ、2026-09-19新設）。row.date/localTimeは抽出側で確定済み（月別ページの
  // "H:MM a.m./p.m."形式を24時間制へ変換済み）のためtz指定のみでresolveCandidateEventが解決する。
  // speakerLastNameは役職タイトル・ミドルイニシャルを除去済みのフルネーム（scripts/checkers/
  // extractors/frb-calendar.js参照）
  us_frb_calendar: {
    buildTargets: buildFrbCalendarMonthTargets,
    parseFn: extractFrbCalendar,
    toRow: (r) => ({ title: r.title, date: r.date, localTime: r.localTime, kind: 'official_speech', speakerLastName: r.speakerLastName }),
  },
  // BOE理事講演: pubDateが絶対時刻（明示的UTCオフセット付き）のためutcInstantとして渡す
  // （us_frb_speechesと同じ設計）。row.kind='official_speech'はここで付与する。speakerLastNameには
  // 姓のみではなくフルネームを渡す（scripts/checkers/extractors/boe-speeches.js参照。Andrew Bailey
  // ＝総裁とDavid Bailey＝別人のExecutive Directorが同一フィードに混在するため、姓のみだと
  // officials.jsonのfull_name部分一致で誤って両者を同一視してしまう）
  gb_boe_speeches: {
    primaryLabel: 'speeches_rss',
    parseFn: extractBoeSpeeches,
    toRow: (r) => ({ title: r.title, utcInstant: r.pubDateRaw, kind: 'official_speech', speakerLastName: r.speakerLastName }),
  },
  // BOE事前公表カレンダー: しょうさん指示（2026-09-26、gb_boe_speeches[RSS]は講演実施後にしか
  // 追加されない設計のため事前検出できない構造的限界への対策。us_frb_calendarと同じ位置づけ）。
  // events/upcoming-eventsは固定1URL（月別ページ分割が無い）のためbuildTargets不要
  // （gb_boe_speechesと同じ「primaryLabelのみ」の単一URLパターン）
  gb_boe_calendar: {
    primaryLabel: 'upcoming_events',
    parseFn: extractBoeCalendar,
    // timeAmbiguous/ambiguousTimeRawはresolveCandidateEvent（scripts/lib/resolve-candidate.js）・
    // build-ledger.jsのcheckTimeAmbiguousWarningが使う（タイムゾーン・開催地のいずれからも
    // 英国時間と確定できない行をWARN付きで時刻未確定扱いにする、しょうさん指示2026-10-10/11）。
    // manuscriptReleaseBasis/speechLocalTimeは原稿公表時刻を停止目安の基準にした行の印
    // （しょうさん指示2026-11-14）。ここで渡し忘れるとrowに付いていても後段に伝わらない
    // （2026-10-11に発覚・修正。同じ理由で新フィールドも都度ここに追加する必要がある）
    toRow: (r) => ({
      title: r.title, date: r.date, localTime: r.localTime, kind: 'official_speech', speakerLastName: r.speakerLastName,
      timeAmbiguous: r.timeAmbiguous, ambiguousTimeRaw: r.ambiguousTimeRaw, ukHintInstitutionalOnly: r.ukHintInstitutionalOnly,
      manuscriptReleaseBasis: r.manuscriptReleaseBasis, speechLocalTime: r.speechLocalTime,
    }),
  },
  // BOC/RBA/ECB/SNB講演: task #72（2026-09-19）で新設。いずれもpubDate/dc:date/cb:occurrenceDateが
  // 絶対時刻（明示的UTCオフセットまたはZ固定）のためutcInstantとして渡す（BOE/FRBと同じ設計）。
  // row.kind='official_speech'はここで付与する。speakerLastNameには各抽出器が返す話者フルネームを
  // そのまま渡す（naming.resolveOfficialBySurnameがofficials.jsonのfull_name部分一致で照合する）
  ca_boc_speeches: {
    primaryLabel: 'speeches_feed',
    parseFn: extractBocSpeeches,
    toRow: (r) => ({ title: r.title, utcInstant: r.pubDateRaw, kind: 'official_speech', speakerLastName: r.speakerLastName }),
  },
  au_rba_speeches: {
    primaryLabel: 'speeches_rss',
    parseFn: extractRbaSpeeches,
    toRow: (r) => ({ title: r.title, utcInstant: r.pubDateRaw, kind: 'official_speech', speakerLastName: r.speakerLastName }),
  },
  // RBA事前公表予定表: au_rba_speeches（実施後にしか追加されないRSS、かつ常に最新1件のみ掲載）を
  // 補う事前検出用（2026-09-27新設、しょうさん指摘）。row.utcInstantは抽出側で確定済み
  // （<time datetime="...">の明示的UTCオフセットをそのまま使う。DST判定はページ側で解決済みの
  // 値を使い、抽出器内でAustralia/Sydneyの実際のDST規則とのクロスチェックも行う。
  // scripts/checkers/extractors/rba-calendar.js参照）。speakerLastNameは抽出側が返す話者フルネーム
  // をそのまま渡す（このページはRBA自身の行事予定であり外部登壇者が基本的に混ざらないため、
  // gb_boe_calendarのような未登録話者フィルタは適用しない。未登録の場合は既存の安全側
  // フォールバック[★★+WARN]に委ねる）
  au_rba_calendar: {
    primaryLabel: 'coming_up',
    parseFn: extractRbaCalendar,
    toRow: (r) => ({ title: r.title, utcInstant: r.utcInstant, kind: 'official_speech', speakerLastName: r.speakerLastName }),
  },
  ecb_speeches: {
    primaryLabel: 'press_rss',
    parseFn: extractEcbSpeeches,
    toRow: (r) => ({ title: r.title, utcInstant: r.pubDateRaw, kind: 'official_speech', speakerLastName: r.speakerLastName }),
  },
  snb_speeches: {
    primaryLabel: 'speeches_rss',
    parseFn: extractSnbSpeeches,
    toRow: (r) => ({ title: r.title, utcInstant: r.pubDateRaw, kind: 'official_speech', speakerLastName: r.speakerLastName }),
  },
  // SNB: row.kindが抽出側で確定済み（policy_rate / press_conference / opinions_summary）。
  // event-scheduleページ本文の平文リスト「DD.MM.YYYY HH:MM タイトル」を直接パースする（2026-08-15、
  // しょうさん一次ソース訂正対応。ICS個別フィードの実在は確認済みだが94件と多いため本HTML直読み方式を採用）
  snb_policy_rate: {
    primaryLabel: 'event_schedule',
    parseFn: extractSnbEvents,
    toRow: (r) => ({ title: r.title, date: r.date, localTime: r.localTime, kind: r.kind }),
  },
  // 日銀「公表予定」ページ: 毎週金曜更新のローリング表（向こう1ヶ月強）から【挨拶】【講演】形式の
  // 行のみをofficial_speechとして抽出する（2026-08-22、task #64、しょうさん指摘のManus版8/24週突合）。
  // row.kind='official_speech'は抽出側で確定済み。speakerLastName（例:「氷見野」）は
  // resolveCandidateEvent経由で候補へ引き継がれ、resolveRuleGeneratedName()が
  // naming.resolveOfficialBySurname（officials.jsonのfull_name部分一致）で照合を試みる。
  // FRBと異なりBOJは副総裁/審議委員/理事等で役職が話者ごとに異なるため、build-ledger.jsの
  // resolveRuleGeneratedNameは一致した官職本人のrole_ja（officials.json側）を優先して使う設計とした
  // （OFFICIAL_SPEECH_ROLE_BY_COUNTRYのような国単位の固定役職ラベルはJPには設定しない）
  jp_boj_speeches: {
    primaryLabel: 'calendar',
    parseFn: extractBojSpeeches,
    // 2026-10-26追加（しょうさん指摘、GPTの指摘の検証を経て）: extractBojSpeeches側で
    // 「総裁定例記者会見（予定）」セクションから抽出した行はkind:'press_conference'を
    // 既に確定済みで渡す（ruleGenerated）。kindが未設定（従来の【挨拶】【講演】行）の場合のみ
    // 従来どおりofficial_speechへフォールバックする
    toRow: (r) => ({ title: r.title, date: r.date, localTime: r.localTime, kind: r.kind || 'official_speech', speakerLastName: r.speakerLastName }),
  },
  // Stats NZ「Release calendar」ICS書き出し: calendar-exportはStats NZの全リリース種別が混在するICSを
  // 返すため、row.kindは確定せずevent-names.jsonのmatchキーワード（"retail trade survey"）による
  // classifyRowKind絞り込みに委ねる（2026-08-22、task #66/#70。既存nz_statsnzの雇用統計・
  // nz_stats_cpi/nz_stats_gdpの年次確定scheduleとは別ソース。当面はretail_salesのみ対象）
  nz_stats_calendar: {
    buildTargets: buildNzCalendarMonthTargets,
    parseFn: extractNzStatsCalendar,
    toRow: (r) => ({ title: r.title, date: r.date, localTime: r.localTime }),
  },
};

// task #93（2026-09-06、しょうさん指示: Manus突合廃止に伴う欠落検知強化の2点目
// 「公表リリース全量の差分監査」）: 個々のrelease_idの日程を見る（checkFredSource）のではなく、
// 発表元（FRED上のsource_id）が現在公表している全リリースの一覧そのものを取得し、
// config/official-sources.jsonにまだ登録されていないrelease_idが無いか照合する。
// このプロジェクトの実際の欠落（CPI/PPI/雇用統計/GDP/PCE/新規失業保険申請件数/
// ミシガン大学消費者信頼感指数）は全てFRED経由（BLS=source_id 22、BEA=source_id 18が中心）
// だったため、まずこの2元をスコープとした（他の週次スクレイプ系ソース[ONS・ABS・BOJ等]への
// 拡張は発表元ごとに全量一覧APIの有無・形式が異なり別途設計が必要なため対象外。
// source.fred.catalog_audit_source_idsが未設定のソースは何もしない）。
// あくまで人間へ知らせるための情報提供（WARN）であり、run自体を失敗させたりHOLDにはしない
// （fetch失敗・パース失敗は静かにスキップする＝この監査自体の不調で本編のパイプラインを
// 巻き込まない設計。checkFredSourceのfail-closed設計とは意図的に非対称）
// 2026-09-06追記（実運用初回runで発覚・即日是正）: BLS(source_id=22)だけで約28件、
// BEA(source_id=18)で約17件のリリースがあり、その大半は州別・郡別・産業別の細分化統計や
// 学術目的の専門系列（例: Fixed Assets, International Comparisons of Manufacturing
// Productivity, Personal Income by County等）で、このEA向け週次レポートの対象（FX主要通貨に
// 影響しうる全国集計の主要指標）とは無関係。除外リストを設けずに実行したところ、初回runだけで
// 39件のWARNが出て本来見るべき情報が埋もれる状態になったため、source.fred.catalog_audit_excluded_
// release_idsで「確認済み・対象外と判断した」release_idを明示的に除外できるようにした
// （黙って無視するのではなく、config側にどのリリースを何故対象外としたかを記録する）
export async function checkFredCatalogAudit(source, { fetchImpl = fetch, apiKey } = {}) {
  const sourceIds = source?.fred?.catalog_audit_source_ids || [];
  if (sourceIds.length === 0 || !apiKey) return { newReleases: [] };
  const registeredIds = new Set((source.fred.releases || []).map((r) => r.release_id));
  const excludedIds = new Set(source.fred.catalog_audit_excluded_release_ids || []);
  const newReleases = [];
  for (const sourceId of sourceIds) {
    const url = new URL('https://api.stlouisfed.org/fred/source/releases');
    url.searchParams.set('source_id', String(sourceId));
    url.searchParams.set('api_key', apiKey);
    url.searchParams.set('file_type', 'json');
    let res;
    try {
      res = await fetchImpl(url.toString());
    } catch (e) {
      continue;
    }
    if (!res.ok) continue;
    let body;
    try {
      body = await res.json();
    } catch (e) {
      continue;
    }
    for (const rel of body?.releases || []) {
      if (rel?.id != null && !registeredIds.has(rel.id) && !excludedIds.has(rel.id)) {
        newReleases.push({ sourceId, releaseId: rel.id, name: rel.name || '(名称不明)' });
      }
    }
  }
  return { newReleases };
}

export async function checkFredSource(source, targetWeek, { fetchImpl = fetch, apiKey, eventNames = [], importanceRules } = {}) {
  // targetWeek.targetWeekStart/targetWeekEnd は既に 'YYYY-MM-DD' 文字列（scripts/lib/dates.js）。
  // 日付演算にはparseYmd（文字列→疑似Date）とaddDaysを使う（.getTime()は文字列には無い）
  const weekStart = targetWeek.targetWeekStart;
  const weekEnd = targetWeek.targetWeekEnd;
  const rangeStart = formatYmd(addDays(parseYmd(weekStart), -30));
  const rangeEnd = formatYmd(addDays(parseYmd(weekEnd), 30));
  if (!apiKey) {
    return { ok: false, reason: 'FRED_API_KEY未設定', annualConfigHasTargetWeek: false, recurringCheckMatches: false, foundKinds: [] };
  }
  const releaseResults = [];
  for (const rel of source.fred.releases) {
    const url = new URL(source.fred.api_base);
    url.searchParams.set('release_id', String(rel.release_id));
    url.searchParams.set('api_key', apiKey);
    url.searchParams.set('file_type', 'json');
    url.searchParams.set('sort_order', 'asc');
    url.searchParams.set('realtime_start', rangeStart);
    url.searchParams.set('realtime_end', rangeEnd);
    url.searchParams.set('include_release_dates_with_no_data', 'true');
    let res;
    try {
      res = await fetchImpl(url.toString());
    } catch (e) {
      releaseResults.push({ kind: rel.kind, releaseId: rel.release_id, ok: false, error: String(e?.message || e) });
      continue;
    }
    if (!res.ok) {
      releaseResults.push({ kind: rel.kind, releaseId: rel.release_id, ok: false, error: `HTTP ${res.status}` });
      continue;
    }
    const body = await res.json();
    const dates = (body?.release_dates || []).map((d) => d.date);
    const foundDate = dates.find((d) => isWithinWeek(d, weekStart, weekEnd)) || null;
    let thisWeekCandidates = [];
    if (foundDate) {
      const timeCfg = source.announce_time_by_kind?.[rel.kind];
      thisWeekCandidates = resolveKindCandidates(foundDate, {
        country: source.country,
        kind: rel.kind,
        tz: timeCfg?.tz,
        localTime: timeCfg?.local_time,
        matchHint: rel.match_hint,
        releaseId: rel.release_id,
        eventNames,
        importanceRules,
      });
    }
    releaseResults.push({ kind: rel.kind, releaseId: rel.release_id, ok: true, foundDate, thisWeekCandidates });
  }
  const ok = releaseResults.every((r) => r.ok);
  const foundKinds = releaseResults.filter((r) => r.foundDate).map((r) => r.kind);
  // 2026-11-14追加（11/16週、しょうさん指摘で発覚）: 米ミシガン大学消費者信頼感指数
  // （sentiment、10:00 ET）は対象週最終日（金）の発表がJST変換で翌日（土）0:00になるが、
  // 従来はcheckWeeklyScrapeSourceだけが持っていた週末スピルオーバー判定（isWeekendSpillover
  // フラグ付与）をこの経路（FRED）が一度も通っていなかったため、「対象週でも週末スピルオーバーの
  // 対象でもない」中途半端な日付のまま台帳に残り、レンダラーのbuildDays()（月〜金のみ）・
  // スピルオーバー枠（is_weekend_spilloverフラグが前提）のどちらにも描画されず、台帳×HTML突合
  // （ledger-html-audit.mjs）がHTML_EVENT_MISSINGを検出してパイプラインがHOLDする実障害と
  // なっていた。checkWeeklyScrapeSourceと同じapplyWeekendSpillover()を適用する
  const rawThisWeek = releaseResults.flatMap((r) => r.thisWeekCandidates || []).filter((c) => c.ok);
  const thisWeek = applyWeekendSpillover(rawThisWeek, weekStart, weekEnd);
  // recurringCheckMatchesはrunChecks()側でmatchesRecurringRule（実際の対象週日付に基づく判定）が
  // 一元的に計算する。ここでは未設定（false）にしておく（二重計算・不整合を避けるため）
  return { ok, releaseResults, foundKinds, thisWeek, annualConfigHasTargetWeek: false, recurringCheckMatches: false, reason: ok ? undefined : 'FREDリリース取得の一部が失敗' };
}

// annual_schedule_config型は週次のfetchを行わない（年次で確定済みのscheduleを照合するのみ）ため、
// 「失敗」の概念自体がない。okは常にtrue。対象週の該当有無・残量監視は別途返す
export function checkAnnualScheduleSource(source, targetWeek) {
  const weekStart = targetWeek.targetWeekStart;
  const weekEnd = targetWeek.targetWeekEnd;
  const schedule = source.schedule || [];
  const matched = schedule.filter((e) => isWithinWeek(e.date, weekStart, weekEnd));
  return {
    ok: true,
    annualConfigHasTargetWeek: matched.length > 0,
    recurringCheckMatches: false,
    foundKinds: [...new Set(matched.map((e) => e.kind))],
    matchedEntries: matched,
  };
}

// 生のタイトル文字列を、source.kindsのうちevent-names.jsonのmatchキーワードに一致する
// kindへ分類する。どのkindにも一致しなければnull（このソースが追跡していない無関係な行として無視する）
function classifyRowKind(row, source, eventNames) {
  for (const kind of source.kinds || []) {
    const entry = (eventNames || []).find(
      (e) => e.country === source.country && e.kind === kind && (e.match || []).some((k) => row.title.toLowerCase().includes(k.toLowerCase()))
    );
    if (entry) return kind;
  }
  return null;
}

// weekly_scrape型: robots.txt確認→フェッチ→（登録済みなら）発表元別の抽出処理。
// 抽出ルール未登録のソースは明示的に「抽出ルール未実装」の失敗を返す
// （フェールクローズ設計。誤って「イベントなし」を返さない）。
// nz_statsnzは2026-08-14にextractors/nz-statsnz.jsで登録済み（次回リリース予定日の
// 埋め込みテキストを抽出。access.targetsは直近公表ページを指す必要があり四半期ごとの
// 手動更新が必要 — next_release_maintenance参照）。ca_statcanは同日の再実測で年次PDFが
// 直接取得可能と判明しannual_schedule_config型へ再分類済み（本関数の対象外）
export async function checkWeeklyScrapeSource(source, targetWeek, { fetchImpl = fetch, robotsChecker, eventNames = [], importanceRules } = {}) {
  const extractor = WEEKLY_SCRAPE_EXTRACTORS[source.id];
  // buildTargets登録ソース（例: jp_mof）は対象週の月に応じてURLを動的に組み立てる。
  // 未登録の場合は従来どおりsource.access.targetsの静的一覧を使う
  const targets = extractor?.buildTargets ? extractor.buildTargets(source, targetWeek) : (source.access?.targets || []);
  if (targets.length === 0) {
    return { ok: false, reason: '対象URL未設定（recon未実施）', annualConfigHasTargetWeek: false, recurringCheckMatches: false, foundKinds: [] };
  }
  const fetched = [];
  for (const t of targets) {
    if (source.access?.robots_check && robotsChecker) {
      const verdict = await robotsChecker.isAllowed(t.url);
      if (!verdict.allowed) {
        fetched.push({ label: t.label, ok: false, reason: verdict.reason });
        continue;
      }
    }
    try {
      const res = await fetchImpl(t.url);
      const body = res?.ok ? await res.text() : null;
      fetched.push({ label: t.label, ok: Boolean(res?.ok), status: res?.status, body });
    } catch (e) {
      fetched.push({ label: t.label, ok: false, reason: String(e?.message || e) });
    }
  }
  const anyFetchOk = fetched.some((f) => f.ok);
  if (!anyFetchOk) {
    return {
      ok: false,
      reason: `全対象URLの取得に失敗: ${fetched.map((f) => f.reason || f.status).join(' / ')}`,
      fetched: fetched.map(({ body, ...rest }) => rest),
      annualConfigHasTargetWeek: false,
      recurringCheckMatches: false,
      foundKinds: [],
    };
  }

  if (!extractor) {
    return {
      ok: false,
      reason: '抽出ルール未実装（発表元別の抽出処理が未登録。docs/phase1-official-sources.md参照）',
      fetched: fetched.map(({ body, ...rest }) => rest),
      annualConfigHasTargetWeek: false,
      recurringCheckMatches: false,
      foundKinds: [],
    };
  }

  const toRows = (parsed) => (parsed.rows || parsed.meetings || parsed.entries || parsed.releases || parsed.items || []).map(extractor.toRow);
  const parseCtx = { targetWeek, source };
  let rawRows = [];
  // 2026-11-14追加（しょうさん指摘、BOEの表示ウィンドウ直前の見出し読み飛ばし対応）: 構造的失敗
  // ではないが読者・運用者へ知らせたい情報WARN（抽出器のparsed.warnings）を集める。
  // build-ledger.jsのbuildMetaMessages経由でmeta.warningsへ合流させる（residualWarnings等と同じ設計）
  const extractorWarnings = [];
  if (extractor.primaryLabel) {
    const primary = fetched.find((f) => f.label === extractor.primaryLabel);
    if (!primary?.ok || !primary.body) {
      return {
        ok: false,
        reason: `抽出対象(${extractor.primaryLabel})の取得に失敗`,
        fetched: fetched.map(({ body, ...rest }) => rest),
        annualConfigHasTargetWeek: false,
        recurringCheckMatches: false,
        foundKinds: [],
      };
    }
    const parsed = extractor.parseFn(primary.body, parseCtx);
    if (!parsed.ok) {
      return {
        ok: false,
        reason: `抽出失敗（構造変化の疑い）: ${parsed.reason}`,
        fetched: fetched.map(({ body, ...rest }) => rest),
        annualConfigHasTargetWeek: false,
        recurringCheckMatches: false,
        foundKinds: [],
      };
    }
    if (parsed.warnings?.length) extractorWarnings.push(...parsed.warnings.map((w) => `${source.id}: ${w}`));
    rawRows = toRows(parsed);
  } else {
    // primaryLabel未指定（buildTargets等の動的複数ページ生成ソース）: フェッチ成功した
    // 全targetをparseFnで解析しrowsをマージする（例: jp_mofの月またぎ週で2ページ分）
    const okTargets = fetched.filter((f) => f.ok && f.body);
    for (const t of okTargets) {
      const parsed = extractor.parseFn(t.body, parseCtx);
      if (!parsed.ok) {
        return {
          ok: false,
          reason: `抽出失敗（構造変化の疑い、${t.label}）: ${parsed.reason}`,
          fetched: fetched.map(({ body, ...rest }) => rest),
          annualConfigHasTargetWeek: false,
          recurringCheckMatches: false,
          foundKinds: [],
        };
      }
      if (parsed.warnings?.length) extractorWarnings.push(...parsed.warnings.map((w) => `${source.id}（${t.label}）: ${w}`));
      rawRows.push(...toRows(parsed));
    }
  }
  const candidates = [];
  const unregistered = [];
  for (const row of rawRows) {
    // row.kindが抽出側で既に確定している行（SPEC §4.2の規則生成命名kind: policy_rate・
    // bond_auction・official_speech等）は、event-names.json辞書照合（classifyRowKind）を
    // 経由せずそのkindをそのまま使う。ruleGenerated:trueをresolveCandidateEventへ伝え、
    // 辞書照合をスキップさせる（displayNameは解決しない。naming.js統合はレンダラー側の責務）
    const ruleGenerated = Boolean(row.kind);
    const kind = row.kind || classifyRowKind(row, source, eventNames);
    if (!kind) continue; // このソースが追跡していない無関係な行
    const tz = source.announce_time_by_kind?.[kind]?.tz;
    const candidate = resolveCandidateEvent(row, { country: source.country, kind, tz, eventNames, importanceRules, ruleGenerated });
    if (!candidate.ok) {
      unregistered.push(candidate.reason);
      continue;
    }
    candidates.push(candidate);
  }

  // access.next_release_pointer: true のソース（例: nz_statsnz）向けの鮮度チェック。
  // 「直近に公表されたページ」を指すURLを四半期ごとに手動更新する運用のため、
  // 抽出結果（次回リリース予定日）が全件すでに対象週より過去＝URL更新漏れの疑いとして
  // 構造的失敗を返す（フェールクローズ規則へ接続。docs/annual-schedule-maintenance.md参照）
  if (source.access?.next_release_pointer && candidates.length > 0 && candidates.every((c) => c.date < targetWeek.targetWeekStart)) {
    return {
      ok: false,
      reason: `抽出結果（次回リリース予定日）がすべて対象週より過去（最新候補: ${candidates[candidates.length - 1].date}）。access.targetsのURL更新漏れの疑い（next_release_maintenance参照）`,
      fetched: fetched.map(({ body, ...rest }) => rest),
      annualConfigHasTargetWeek: false,
      recurringCheckMatches: false,
      foundKinds: [],
    };
  }

  // 週末スピルオーバー（しょうさん指示2026-10-11）: 対象週は日本時間の月〜金だが、金曜の取引時間
  // （ニューヨーク市場クローズ＝金17:00現地時間まで）にかかる発表は、JST換算すると対象週の金曜の
  // 翌日（土）早朝になることがある（例: BOE副総裁の金21:00 BST講演＝JST土05:00）。これを
  // isWithinWeekだけで除外すると、金曜の停止目安に関わる★★★発表が週をまたいで丸ごと
  // 取りこぼされる。対象週の金曜（JST）からNY金17:00のJST換算時刻までの候補を追加で含め、
  // isWeekendSpilloverフラグを立てる（build-ledger.js・レンダラー側がこのフラグを使って
  // 金曜カードへの「▲翌日」表示に振り分ける）。時刻未確定（candidate.time===null）の候補は
  // 推測で含めない。2026-11-14: checkFredSource・buildObservationSummaryのmatchedEntries経路にも
  // 同じ基準を適用するため、applyWeekendSpillover()へ共通化した（tz-convert.js参照）
  const thisWeek = applyWeekendSpillover(candidates, targetWeek.targetWeekStart, targetWeek.targetWeekEnd);

  return {
    ok: true,
    fetched: fetched.map(({ body, ...rest }) => rest),
    // 2026-10-12追加（しょうさん指摘、米小売売上高欠落インシデントのフォローアップ）:
    // 「ページ全体で解析できた行数」（抽出器のtoRow通過後、kind分類・対象週フィルタ前）を
    // allCandidatesCount（kind分類後）・thisWeek（対象週フィルタ後）とは別に残す。
    // extractor_result_count（=thisWeek.length）だけでは「対象週に該当行が無かった」のか
    // 「ページ自体がほぼ読めていなかった」のかが台帳から区別できなかったため、build-ledger.jsの
    // buildSourcesSection経由でraw_row_countとして台帳のsourcesへ記録する
    rawRowCount: rawRows.length,
    allCandidatesCount: candidates.length,
    thisWeek,
    unregistered,
    extractorWarnings,
    foundKinds: [...new Set(thisWeek.map((c) => c.kind))],
    annualConfigHasTargetWeek: false,
    recurringCheckMatches: false,
  };
}

// recurring_checks各ルールの対象週該当・検出有無を全件返す（runChecks()内部の
// recurringMissingWarnings算出と同じ照合ロジックだが、こちらはWARN文字列化する前の
// 生ステータス全件を返す。scripts/lib/build-ledger.jsのbuildLedger()へcoverage.recurring_checks
// としてそのまま渡せる形。CLIエントリ[scripts/build-ledger.mjs、task #31]向けに公開する）
// recurring_checksのルールが対象週に該当するかを判定する。rule.schedule_source_idが
// 設定されている場合（2026-10-12新設、しょうさん指示: 「毎月中旬」等の粗い文言ヒューリスティック
// ではなく、annual_schedule_config型ソースの確定済みschedule[]の日付そのものに基づいて判定したい
// ＝米小売売上高のように発表日が月により大きく変動するケースで、粗い日範囲だと該当月なのに
// 判定漏れする問題を解消する）、そのソースのschedule[]に対象週内の日付があるかで判定する。
// 未設定の場合は従来どおり自由記述のrule.ruleをmatchesRecurringRule（キーワード一致）で判定する。
// rule.schedule_kindが設定されている場合（2026-10-26新設、しょうさん指摘: 日銀総裁定例記者会見の
// WARNは「jp_bojのpolicy_rate開催週」にのみ該当すべきで、opinions_summary/minutes_summaryのみの
// 週まで該当扱いにすると誤ってWARNが出てしまう）、schedule[]のうち該当kindのエントリのみで判定する。
// 未設定の場合は従来どおりkindを問わず該当有無を見る（米小売売上高・米貿易収支との後方互換）
function ruleAppliesThisWeek(rule, targetWeek, sourcesConfig) {
  if (rule.schedule_source_id) {
    const source = sourcesConfig?.sources?.find((s) => s.id === rule.schedule_source_id);
    return (source?.schedule || []).some((e) =>
      (!rule.schedule_kind || e.kind === rule.schedule_kind) &&
      isWithinWeek(e.date, targetWeek.targetWeekStart, targetWeek.targetWeekEnd)
    );
  }
  return matchesRecurringRule(rule, targetWeek.dates.map((d) => d.date));
}

// 2026-12-05新設（しょうさん決定・案B）: ソースの失敗が「configに記録済みの既知のアクセス拒否」と
// 一致するかを判定する。access.known_access_block.http_statusと同じステータスで、全対象URLの取得に
// 失敗した場合だけtrue（1つでも取得できた・別のステータス・ステータス無し[robots不許可や例外]はfalse）
// 2026-12-05追記（独立レビューの指摘）: 設定の形が崩れている（http_statusが整数でない・欠けている）
// 場合に、ステータスを持たない失敗（タイムアウト・DNS失敗・robots不許可）までundefined同士の一致で
// 除外対象になってしまう穴があった。設定検証（validate-official-sources.js）はnpm testでしか走らない
// ため、この関数自身も安全側（除外しない）に倒す
export function isKnownAccessBlockFailure(result, source) {
  const kab = source?.access?.known_access_block;
  if (!kab || !Number.isInteger(kab.http_status) || !result || result.ok || result.skipped) return false;
  const fetched = result.fetched || [];
  return fetched.length > 0 && fetched.every((f) => f.ok === false && typeof f.status === 'number' && f.status === kab.http_status);
}

// 2026-12-05新設（しょうさん指示: 例外の見直し条件を設定に残す）: known_access_block.review_after
// （YYYY-MM-DD、日本の暦日）以降の生成で、まだ既知のアクセス拒否として除外している場合は、
// 通常のWARNとは別に見直しを求める強いWARNを出す（ca_boc_speeches: 2026-12-05から4回分の
// 週次生成[12/5・12/12・12/19・12/26]で403が続いた場合、次の2027-01-02の生成で出る）
export function knownAccessBlockReviewDue(source, collectionDate) {
  const ra = source?.access?.known_access_block?.review_after;
  return typeof ra === 'string' && typeof collectionDate === 'string' && collectionDate >= ra;
}

export function computeRecurringChecksStatus(results, importanceRules, targetWeek, sourcesConfig) {
  return (importanceRules?.recurring_checks || []).map((rule) => {
    const appliesThisWeek = ruleAppliesThisWeek(rule, targetWeek, sourcesConfig);
    const match = RECURRING_CHECK_MATCH[rule.name];
    let found = false;
    if (match) {
      found = match.sourceId
        ? Boolean(results.find((r) => r.id === match.sourceId)?.foundKinds?.includes(match.kind))
        : results.some((r) => r.foundKinds?.includes(match.kind));
    }
    return { name: rule.name, applies_this_week: appliesThisWeek, found };
  });
}

export async function runChecks({ sourcesConfig, importanceRules, eventNames, targetWeek, fetchImpl = fetch, apiKey, robotsChecker } = {}) {
  const results = [];
  for (const source of sourcesConfig.sources) {
    if (source.status === 'pending_recon') {
      results.push({ id: source.id, skipped: true, reason: 'pending_recon（優先度B・task #11で実測予定）' });
      continue;
    }
    let result;
    if (source.type === 'date_api_fred') {
      result = await checkFredSource(source, targetWeek, { fetchImpl, apiKey, eventNames, importanceRules });
    } else if (source.type === 'annual_schedule_config') {
      result = checkAnnualScheduleSource(source, targetWeek);
    } else {
      result = await checkWeeklyScrapeSource(source, targetWeek, { fetchImpl, robotsChecker, eventNames, importanceRules });
    }
    const recurringCheckMatches = (source.recurring_check_refs || []).some((name) => {
      const rule = (importanceRules?.recurring_checks || []).find((r) => r.name === name);
      return rule && ruleAppliesThisWeek(rule, targetWeek, sourcesConfig);
    });
    results.push({ id: source.id, ...result, recurringCheckMatches: result.recurringCheckMatches || recurringCheckMatches });
  }

  // task #93「公表リリース全量の差分監査」: date_api_fred型でcatalog_audit_source_idsを
  // 定義しているソースについて、登録漏れのFRED release_idが無いか確認する（情報提供のみ・
  // run自体には影響しない）
  const catalogAuditWarnings = [];
  for (const source of sourcesConfig.sources) {
    if (source.type !== 'date_api_fred' || !source.fred?.catalog_audit_source_ids) continue;
    const audit = await checkFredCatalogAudit(source, { fetchImpl, apiKey });
    for (const nr of audit.newReleases) {
      catalogAuditWarnings.push(
        `公表リリース差分監査WARN: ${source.id} — FRED source_id=${nr.sourceId}に未登録のリリース「${nr.name}」(release_id=${nr.releaseId})が見つかりました。関連する指標か確認してください`
      );
    }
  }

  const sourceById = new Map(sourcesConfig.sources.map((s) => [s.id, s]));
  const failures = results
    .filter((r) => !r.skipped && !r.ok)
    .map((r) => {
      const knownAccessBlock = isKnownAccessBlockFailure(r, sourceById.get(r.id));
      return {
        sourceId: r.id,
        // 2026-10-12追加（しょうさん指摘）: decideRunOutcome()のWARN/HOLD文言へ個別ソースの
        // 失敗理由を含められるようにする（us_censusセンチネルの「別の年を表示している疑い」等）
        reason: knownAccessBlock
          ? `既知のアクセス拒否として同時失敗の判定から除外（config: access.known_access_block、${sourceById.get(r.id).access.known_access_block.since}〜）: ${r.reason}`
          : r.reason,
        knownAccessBlock,
        expected: isExpectedThisWeek({
          annualConfigHasTargetWeek: r.annualConfigHasTargetWeek,
          recurringCheckMatches: r.recurringCheckMatches,
          ffHintPresent: false,
        }),
      };
    });

  // 2026-10-17新設（しょうさん指摘、10/19週パイプライン失敗対応）: structural_health_sentinel
  // ソース（us_census等、kinds:[]でコンテンツ掲載に一切寄与しない）の失敗は、decideRunOutcome()の
  // 「2件以上同時失敗＝無条件HOLD」判定のカウントから除外する。コンテンツに寄与する通常ソース群
  // （coverageFailures）とセンチネル群（sentinelFailures）をそれぞれ独立にdecideRunOutcome()へ
  // かけ、combineOutcomes()で合成する（詳細はfail-closed.js combineOutcomesのコメント参照）。
  // これにより: (a) 通常ソースが2件以上同時失敗した場合の広域障害フェールクローズは従来どおり効く
  // (b) センチネル単独の失敗は従来どおり単独WARN/HOLD判定のまま変わらない (c) センチネルの恒常WARNが
  // 無関係な通常ソース1件の失敗と結託して誤って無条件HOLD化することだけを防げる
  const sentinelSourceIds = new Set(
    sourcesConfig.sources.filter((s) => s.structural_health_sentinel).map((s) => s.id)
  );
  const sentinelFailures = failures.filter((f) => sentinelSourceIds.has(f.sourceId));
  // 2026-12-05新設（しょうさん決定・案B、12/7週の生成失敗[Issue #69]対応）: access.known_access_block
  // を設定したソース（ca_boc_speeches: bankofcanada.ca全体がGitHub Actionsからの取得にAkamaiの
  // 403を返す。UA偽装等の回避はしない方針）が、設定どおりのHTTPステータスで全対象URLの取得に
  // 失敗した場合に限り、「2件以上同時失敗＝無条件HOLD」のカウントから除外し、1件ずつ単独で判定する
  // （見込みが無ければWARN。WARN文言は残る）。センチネル除外と同じ考え方で、恒常的な既知の失敗が
  // 無関係の失敗1件と結託して誤ってHOLD化するのを防ぐ。それ以外の失敗（例: ブロック解消後の
  // 抽出失敗・別のHTTPステータス・タイムアウト）は通常どおり同時失敗のカウントに含める
  const knownBlockFailures = failures.filter((f) => f.knownAccessBlock && !sentinelSourceIds.has(f.sourceId));
  const coverageFailures = failures.filter((f) => !sentinelSourceIds.has(f.sourceId) && !f.knownAccessBlock);
  const outcome = combineOutcomes(
    decideRunOutcome(coverageFailures),
    decideRunOutcome(sentinelFailures),
    ...knownBlockFailures.map((f) => decideRunOutcome([f]))
  );
  // known_access_blockを設定したままのソースが取得に成功した場合（抽出の成否は問わず、1つでも
  // 対象URLを取得できた場合）は、ブロック解消の可能性を知らせる（設定を残したままにすると、
  // 将来また同じステータスが出たときに同時失敗の判定から外れ続けるため）
  const accessBlockRecoveredNotices = results
    .filter((r) => !r.skipped && sourceById.get(r.id)?.access?.known_access_block && (r.fetched || []).some((f) => f.ok))
    .map((r) => `既知のアクセス拒否の解消の可能性: ${r.id} はconfigでaccess.known_access_block（${sourceById.get(r.id).access.known_access_block.since}〜）を設定済みだが、今回は取得に成功した。継続して成功するなら設定の削除を検討してください`);
  // 見直し期限（review_after）を過ぎても既知のアクセス拒否として除外し続けている場合の強いWARN
  const accessBlockReviewNotices = knownBlockFailures
    .filter((f) => knownAccessBlockReviewDue(sourceById.get(f.sourceId), targetWeek.collectionDate))
    .map((f) => {
      const kab = sourceById.get(f.sourceId).access.known_access_block;
      return `【要判断】既知のアクセス拒否の見直し期限超過: ${f.sourceId} は${kab.since}から${kab.http_status}が続いており、見直し期限（${kab.review_after}）を過ぎた。例外を続けるか（review_afterを延長）、外すか、別の対処をとるかを判断してください（config/official-sources.jsonのaccess.known_access_block、ops/SATURDAY_AUDIT.md参照）`;
    });

  const residualWarnings = sourcesConfig.sources
    .filter((s) => s.type === 'annual_schedule_config')
    .map((s) => ({
      id: s.id,
      ...checkResidualMonitoring(
        (s.schedule || []).map((e) => e.date),
        targetWeek.targetWeekStart,
        s.residual_monitor_weeks || sourcesConfig.residual_monitor_default_weeks || 4
      ),
    }))
    .filter((r) => !r.ok);

  // 2026-12-13追加（しょうさん指摘）: 12月を規則で計算しないソース（draft_rule.december_excluded）の
  // 12月分の登録漏れを、残量監視とは別に明示的に知らせる（fail-closed.js checkDecemberScheduleRegistered参照）
  const decemberMissingWarnings = sourcesConfig.sources
    .filter((s) => s.type === 'annual_schedule_config' && s.draft_rule?.december_excluded === true)
    .map((s) => ({
      id: s.id,
      ...checkDecemberScheduleRegistered(
        (s.schedule || []).map((e) => e.date),
        targetWeek.targetWeekStart,
        s.residual_monitor_weeks || sourcesConfig.residual_monitor_default_weeks || 4
      ),
    }))
    .filter((r) => !r.ok);

  const recurringMissingWarnings = checkRecurringMissing(
    importanceRules?.recurring_checks,
    targetWeek,
    (rule) => ruleAppliesThisWeek(rule, targetWeek, sourcesConfig),
    (rule) => {
      const match = RECURRING_CHECK_MATCH[rule.name];
      if (!match) return false;
      if (match.sourceId) {
        const sourceResult = results.find((r) => r.id === match.sourceId);
        return Boolean(sourceResult?.foundKinds?.includes(match.kind));
      }
      return results.some((r) => r.foundKinds?.includes(match.kind));
    }
  );

  // 2026-11-14追加（BOEの表示ウィンドウ直前の見出し読み飛ばし対応）: 構造的失敗ではない
  // 情報WARN（checkWeeklyScrapeSourceのextractorWarnings）をソース横断でフラットに集める
  const extractorWarnings = [...results.flatMap((r) => r.extractorWarnings || []), ...accessBlockRecoveredNotices, ...accessBlockReviewNotices];

  return {
    targetWeek: { start: targetWeek.targetWeekStart, end: targetWeek.targetWeekEnd },
    results,
    failures,
    outcome,
    residualWarnings,
    decemberMissingWarnings,
    recurringMissingWarnings,
    catalogAuditWarnings,
    extractorWarnings,
  };
}

async function main() {
  const sourcesConfig = JSON.parse(readFileSync('config/official-sources.json', 'utf8'));
  const importanceRules = JSON.parse(readFileSync('config/importance-rules.json', 'utf8'));
  const eventNames = JSON.parse(readFileSync('config/event-names.json', 'utf8')).entries;
  const targetWeek = getTargetWeek();
  const robotsChecker = createRobotsChecker({ userAgent: USER_AGENT });
  const report = await runChecks({
    sourcesConfig,
    importanceRules,
    eventNames,
    targetWeek,
    fetchImpl: fetch,
    apiKey: process.env.FRED_API_KEY,
    robotsChecker,
  });
  mkdirSync('phase1-out', { recursive: true });
  writeFileSync(join('phase1-out', 'official-sources-check-report.json'), JSON.stringify(report, null, 2));
  console.log(JSON.stringify(report, null, 2));
  if (report.outcome.status === 'HOLD') process.exitCode = 1;
}

if (import.meta.url === `file://${process.argv[1]}`) {
  main();
}
