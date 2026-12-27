'use strict';
// 根拠台帳（data/ledger/YYYY-MM-DD.json）の生成（task #13、しょうさん指示2026-08-15で新設）。
// scripts/checkers/harness.mjsのrunChecks()結果＋config/manual-events.jsonの候補を、
// scripts/lib/validate-ledger.jsのスキーマへ変換する。
// 「1イベント＝1レコード、出典を必ず持つ」の一点に絞った設計（旧Manusスキーマは継承しない。
// docs/ledger-schema.md参照）。
const { parseYmd, addDays, formatYmd } = require('./dates');
const { computeHaltWindow } = require('./halt-schedule');
const naming = require('./naming');
const { utcToZonedParts } = require('./tz-convert');

// ISO国コード→通貨コード（レンダラー用のconfig/country-currency-map.jsonは日本語国名キーのため
// 台帳用に別途保持する。台帳のcountryはISOコードで統一するため）。
// 2026-08-15追記（task #54、しょうさん指摘: DE国追加時にこのdictへの追加漏れで通貨ピルが
// 「DE」と誤表示された）: scripts/render/ledger-to-week-input.jsのCOUNTRY_JA_BY_ISOと合わせて
// 2つ存在する並行dictで、config/official-sources.jsonへ新規登場した国を追加するたびに両方へ
// 手動追加する必要がある。追加漏れはscripts/lib/validate-country-currency-coverage.js
// （test/validate-country-currency-coverage.test.jsの実configゲート）で検出される
const CURRENCY_BY_COUNTRY = {
  JP: 'JPY', US: 'USD', GB: 'GBP', AU: 'AUD', EU: 'EUR',
  NZ: 'NZD', CA: 'CAD', CH: 'CHF', CN: 'CNY', DE: 'EUR',
};

// 表示名が未解決（辞書照合を経由しないSPEC §4.2の規則生成kind）の場合の暫定日本語ラベル。
// resolveRuleGeneratedName()（下記）が対応できないkind向けの最終フォールバック
// （name_resolution="rule_generated"として明示するため、これが最終形ではないことは台帳上も分かる）
const FALLBACK_KIND_LABEL = {
  policy_rate: '政策金利発表',
  press_conference: '記者会見',
  testimony: '議会証言',
  opinions_summary: '金融政策の議論の概要',
  minutes_summary: '議事要旨',
  quarterly_report: '四半期報告',
  official_speech: '要人発言',
  bond_auction: '国債入札',
};

// 国債入札のissueYearMonthJa（発行年月、例「2026年8月」）。発表元記載の発行月そのものではなく、
// 既刊ground truth2件（jp_jgb_10y_auction_20260804・jp_jgb_30y_auction_20260806）で
// 入札日=発行月が一致することを確認済みの近似として、候補date（=入札日）の年月から導出する
// （docs/ledger-schema.md参照）
function issueYearMonthJaFromDate(dateStr) {
  const [y, m] = dateStr.split('-');
  return `${y}年${Number(m)}月`;
}

// official_speech（要人発言）の役職ラベル。country単位で1つに決め打ちできる情報源のみ登録する
// （2026-08-15時点、情報源はus_frb_speeches[FRB理事講演RSS]のみ。全FRB理事が同一の日本語役職
// 表記「FRB理事」で通るため国単位定数が成立する）。JPは対象外（2026-08-22、task #64・
// jp_boj_speeches新設）: BOJの話者は副総裁・審議委員・理事など役職が話者ごとに異なるため、
// 国単位の固定ラベルでは成立しない。officials.jsonで話者本人が特定できた場合はその人物の
// role_ja（例:「日銀副総裁」）を直接使う設計とした（下記resolveRuleGeneratedName参照）。
// 未登録の話者（田村・高田・神山等）はofficial=null扱いとなりFALLBACK_KIND_LABEL『要人発言』へ
const OFFICIAL_SPEECH_ROLE_BY_COUNTRY = {
  US: 'FRB理事',
};

// official_speechの重要度を話者の格（officials.jsonのrole_rank）で決める（2026-08-22、task #68、
// しょうさん指摘: 一律★★★は審議委員クラスの地方講演まで昇格させ★★★の希少性を損なうため不採用。
// フラッシュPMIを★★据え置きとしたのと同じ理由）。governor（総裁・議長）/deputy_governor（副総裁）
// →★★★、board_member（審議委員・理事・地区連銀総裁等）→★★。話者が未登録・role_rank未設定の
// 場合は安全側でboard_member相当（★★）とし、追跡できるようwarningを添えて返す（下記
// resolveOfficialSpeechImportance参照。呼び出し側[buildEventsSection]がwarningsを収集しmeta.warningsへ
// 反映する）
const OFFICIAL_SPEECH_IMPORTANCE_BY_RANK = {
  governor: 3,
  deputy_governor: 3,
  board_member: 2,
};

// candidate.kind !== 'official_speech' はcandidate.importanceをそのまま素通しする（他kindには無関係）。
// official_speechはimportance_by_kindの既定値（★★）を無視し、話者のrole_rankから動的に決め直す。
// ただしsourceId === 'manual'（config/manual-events.jsonからの候補）は対象外とし、
// 運用者が直接指定したimportanceをそのまま素通しする（2026-09-19、task #94フォローアップで発覚した
// 実バグの修正: マックレムBOC総裁・ブロックRBA総裁・ジェファーソンFRB副議長の3件を
// importance:3で手動登録したところ、speakerLastName未設定のためofficials.json照合が必ず失敗し、
// 安全側の★★[board_member相当]へ黙って格下げされていた。manual-events.jsonのスキーマは
// 「importanceは運用者が直接指定」と明記しており[config/manual-events.jsonのschema_note参照]、
// resolveRuleGeneratedNameの表示名解決が既にmanual候補のdisplayNameを最優先する設計
// [candidateToLedgerEventのcandidate.displayName||...]になっているのと同じ原則を、
// importance解決にも揃える必要があった）
// officials.jsonの在任期間（since/until）を判定するための日付（2026-12-17追加、ECB総裁・専務理事の交代）。
// 在任の切り替えは発表地の現地日付で判定する（台帳のdate_localと同じ。例: 米東部の夜の発表は
// 日本時間では翌日になるが、その人が在任しているかは現地の日付で決まる）。naming.isInOffice参照。
// 現地日付（localDate）を持たない候補がある: 発表元のタイムゾーンをconfigに持たず、RSSの絶対時刻
// （utcInstant）だけを持つ講演ソース（例: ecb_speeches。resolve-candidate.jsはctx.tzが無いとlocalDateを
// 作らない）。この場合に日本時間の日付（candidate.date）で判定すると、欧米の夜の講演が1日ずれる
// （例: 5/31 18:00 CESTの講演が日本時間6/1になり、6/1就任の後任者として照合されてしまう）。
// 任期の切り替え日は中銀の所在地の日付で決まるため、所在地のタイムゾーンでutcInstantを日付にする
// （タイムゾーン名はconfig/official-sources.jsonで各国の中銀・統計ソースが使っているものと同じ）
const OFFICIAL_HOME_TZ_BY_COUNTRY = {
  JP: 'Asia/Tokyo', US: 'America/New_York', AU: 'Australia/Sydney', EU: 'Europe/Berlin',
  GB: 'Europe/London', CA: 'America/Toronto', NZ: 'Pacific/Auckland', CH: 'Europe/Zurich',
};

function officialLookupDate(candidate) {
  if (candidate.localDate) return candidate.localDate;
  const homeTz = OFFICIAL_HOME_TZ_BY_COUNTRY[candidate.country];
  if (candidate.utcInstant && homeTz) return utcToZonedParts(new Date(candidate.utcInstant), homeTz).date;
  return candidate.date || null;
}

function resolveOfficialSpeechImportance(candidate, officials) {
  if (candidate.kind !== 'official_speech') return { importance: candidate.importance, warning: null };
  if (candidate.sourceId === 'manual') return { importance: candidate.importance, warning: null };
  const official = naming.resolveOfficialBySurname(officials, candidate.speakerLastName, candidate.country, officialLookupDate(candidate));
  const rank = official && official.verified ? official.role_rank : null;
  if (rank && OFFICIAL_SPEECH_IMPORTANCE_BY_RANK[rank] != null) {
    return { importance: OFFICIAL_SPEECH_IMPORTANCE_BY_RANK[rank], warning: null };
  }
  const speaker = candidate.speakerLastName || '(話者不明)';
  return {
    importance: OFFICIAL_SPEECH_IMPORTANCE_BY_RANK.board_member,
    warning: `official_speechの話者の格を判定できず★★（安全側）とした: country=${candidate.country} speaker="${speaker}" date=${candidate.date}（officials.json未登録、またはrole_rank未設定）`,
  };
}

// minutes_summary（中銀議事要旨）のBOJ以外向け国別命名（task #41-1、しょうさん承認済み
// 国×kindマトリクス）。BOJ（naming.bojMinutesName、periodJa付き）とは異なり、各中銀の
// 議事要旨は通称としての固有名詞が既に確立しているため、対象会合の特定を伴わない固定文言とする。
// 会合日程自体は既存の中銀ソース（us_frb_policy_rate/au_rba/ecb_policy_rate/boc_policy_rate）の
// scheduleへ配線している（US/AUは会合日からの固定オフセット計算、EU/CAは各中銀が単発告知する
// 実日付をWebSearch経由で個別収録。config/official-sources.json該当ソースのnotes参照）。
// EU（ECB Accounts of the monetary policy meeting）・CA（BOC Summary of Governing Council
// Deliberations）はいずれも公式文書名が「議事録（transcript）」ではなく「要旨（summary/accounts）」
// のため、FOMC議事録ではなくRBA議事要旨と同じ命名パターンを踏襲した
const MINUTES_SUMMARY_NAME_BY_COUNTRY = {
  US: 'FOMC議事録',
  AU: 'RBA議事要旨',
  EU: 'ECB議事要旨',
  CA: 'BOC議事要旨',
};

// SPEC §4.2の規則生成命名テンプレート（scripts/lib/naming.js）による解決を試みる。
// - policy_rate/quarterly_report: candidate.country（naming.BANK_ABBR_BY_COUNTRY）のみで解決可能
// - press_conference: officials（country×role_type=central_bank_governor）で解決可能
// - opinions_summary/minutes_summary: BOJ（country=JP）限定。candidate.periodJa
//   （scripts/phase1/observation-run.mjsのresolveBojPeriodJaが算出）が無くても年月日なしの
//   基底文言を返す（FALLBACK_KIND_LABELの汎用ラベルより情報量が多いため常に優先する）。
//   SNB等JP以外のopinions_summaryはBOJ固有の文言のため対象外（FALLBACK_KIND_LABELへ）
// - bond_auction: candidate.tenorJa（mof.js/us-treasury.jsが抽出）が無ければ対象外。
//   country=JP/USのみテンプレートが定義されている（SPEC §4.2）
// - official_speech: candidate.speakerLastNameをofficials.jsonと照合（naming.resolveOfficialBySurname）。
//   一致し verified:true であれば、その人物自身のrole_ja（officials.json側）を使う（2026-08-22、
//   task #64修正: BOJは副総裁・審議委員・理事等で話者ごとに役職が異なるため、国単位の固定ラベル
//   [OFFICIAL_SPEECH_ROLE_BY_COUNTRY]では表現できない。US[FRB理事で統一]は元々この分岐に来ても
//   同じ値になるため後方互換）。不一致（未登録・未指定・未verified）はOFFICIAL_SPEECH_ROLE_BY_COUNTRY
//   の国単位フォールバックへ（無ければnull→FALLBACK_KIND_LABEL『要人発言』）。
//   2026-08-15時点officials.jsonにFRB理事個人（議長以外）は未登録（task #17）のため米国は実運用では
//   常に役職のみになる
// - testimony: manual-events.json由来の候補は常にcandidate.displayNameを持つため、
//   本関数を経由する前にcandidateToLedgerEvent側で優先採用される（対象外）
function resolveRuleGeneratedName(candidate, officials) {
  if (candidate.kind === 'policy_rate' || candidate.kind === 'quarterly_report') {
    const bankAbbr = naming.BANK_ABBR_BY_COUNTRY[candidate.country];
    if (!bankAbbr) return null;
    return candidate.kind === 'policy_rate' ? naming.policyRateName(bankAbbr) : naming.quarterlyReportName(bankAbbr);
  }
  if (candidate.kind === 'press_conference') {
    const official = naming.resolveGovernor(officials, candidate.country, officialLookupDate(candidate));
    return official ? naming.pressConferenceName(official, official.role_ja) : null;
  }
  if (candidate.kind === 'opinions_summary' && candidate.country === 'JP') {
    return naming.bojOpinionsName(candidate.periodJa);
  }
  if (candidate.kind === 'minutes_summary') {
    if (candidate.country === 'JP') return naming.bojMinutesName(candidate.periodJa);
    return MINUTES_SUMMARY_NAME_BY_COUNTRY[candidate.country] || null;
  }
  if (candidate.kind === 'bond_auction' && candidate.tenorJa) {
    const issueYearMonthJa = issueYearMonthJaFromDate(candidate.date);
    if (candidate.country === 'JP') return naming.bondAuctionNameJp(candidate.tenorJa, issueYearMonthJa);
    if (candidate.country === 'US') return naming.bondAuctionNameUs(candidate.tenorJa);
    return null;
  }
  if (candidate.kind === 'official_speech') {
    const official = naming.resolveOfficialBySurname(officials, candidate.speakerLastName, candidate.country, officialLookupDate(candidate));
    if (official && official.verified && official.role_ja) {
      return naming.speechName(official, official.role_ja);
    }
    const roleJa = OFFICIAL_SPEECH_ROLE_BY_COUNTRY[candidate.country];
    if (!roleJa) return null;
    return naming.speechName(official, roleJa);
  }
  return null;
}

// official_speech/press_conferenceのname_jaが、実際にofficials.json解決済み（verified:true）の
// 話者本人の人名で始まっているかを判定する（しょうさん指摘2026-09-19: 「スイスシュレーゲルSNB総裁の
// 記者会見」のように、既に人名から始まる表示名にさらに国名を前置すると冗長。人名が無い場合
// [「FRB理事の発言」「要人発言」等]は国名だけが国の手がかりのため、従来どおり国名前置を残す）。
// scripts/render.mjsのheroDisplayNameが、ヒーロー文言の国名前置を省くかどうかの判断に使う。
// candidate.displayName（manual-events.json由来等）が既に設定されている場合は、その文言が
// 運用者の直接指定であり人名の有無を機械的に判定できないため、常にfalse（＝国名前置を残す。安全側）
// とする
function isVerifiedSpeakerDisplayName(candidate, officials) {
  if (candidate.displayName) return false;
  if (candidate.kind === 'official_speech') {
    const official = naming.resolveOfficialBySurname(officials, candidate.speakerLastName, candidate.country, officialLookupDate(candidate));
    return !!(official && official.verified && official.role_ja);
  }
  if (candidate.kind === 'press_conference') {
    const official = naming.resolveGovernor(officials, candidate.country, officialLookupDate(candidate));
    return !!(official && official.verified && official.role_ja);
  }
  return false;
}

function pad2(n) {
  return String(n).padStart(2, '0');
}

// 分（負数・1440以上も許容、halt-schedule.jsのstartMin/endMinと同じ規約）を、
// baseDate（'YYYY-MM-DD'）起点のJST ISO日時（+09:00）へ変換する
function minutesToJstIso(baseDate, minutes) {
  const dayOffset = Math.floor(minutes / 1440);
  const minuteOfDay = ((minutes % 1440) + 1440) % 1440;
  const date = formatYmd(addDays(parseYmd(baseDate), dayOffset));
  const h = Math.floor(minuteOfDay / 60);
  const m = minuteOfDay % 60;
  return `${date}T${pad2(h)}:${pad2(m)}:00+09:00`;
}

function slugify(s) {
  return String(s || '')
    .toLowerCase()
    .replace(/[^\p{L}\p{N}]+/gu, '-')
    .replace(/^-+|-+$/g, '')
    .slice(0, 40);
}

function makeEventId(candidate, usedIds) {
  const base = `${(candidate.country || 'xx').toLowerCase()}-${candidate.kind}-${candidate.date}`;
  let id = base;
  let n = 2;
  while (usedIds.has(id)) {
    id = `${base}-${n}`;
    n += 1;
  }
  usedIds.add(id);
  return id;
}

// 1件の候補（resolveCandidateEvent/annualEntryToCandidate/manualEntryToCandidateいずれかの出力。
// date/time/kind/country/importance/displayName/sourceId/sourceEvidence/localDate/localTime/tz
// を持つ共通形）を台帳イベントへ変換する。importance未設定・0（非掲載）は呼び出し側でフィルタ済みの前提。
// officials: config/officials.jsonのofficials配列（省略可。省略時はresolveRuleGeneratedNameが
// 常にnullを返しFALLBACK_KIND_LABELへ落ちる＝既存呼び出し元との後方互換を保つ）
function candidateToLedgerEvent(candidate, usedIds, officials) {
  const timeStatus = candidate.time ? 'published' : 'unpublished';
  const datetimeJst = candidate.time ? `${candidate.date}T${candidate.time}:00+09:00` : null;
  const nameJa = candidate.displayName
    || resolveRuleGeneratedName(candidate, officials)
    || FALLBACK_KIND_LABEL[candidate.kind]
    || `[${candidate.kind}]`;

  let haltStart = null;
  let haltEnd = null;
  if (candidate.importance === 3 && timeStatus === 'published') {
    const w = computeHaltWindow({ date: candidate.date, firstTime: candidate.time });
    haltStart = minutesToJstIso(candidate.date, w.startMin);
    haltEnd = minutesToJstIso(candidate.date, w.endMin);
  }

  return {
    event_id: makeEventId(candidate, usedIds),
    date_local: candidate.localDate || candidate.date,
    time_local: candidate.localTime || null,
    tz: candidate.tz || null,
    date_jst: candidate.date,
    datetime_jst: datetimeJst,
    time_status: timeStatus,
    country: candidate.country,
    currency: CURRENCY_BY_COUNTRY[candidate.country] || candidate.country,
    kind: candidate.kind,
    name_ja: nameJa,
    importance: candidate.importance,
    source_id: candidate.sourceId,
    source_evidence: candidate.sourceEvidence || candidate.rawTitle || candidate.note || '',
    name_resolution: candidate.displayName ? 'dictionary' : 'rule_generated',
    halt_window_start_jst: haltStart,
    halt_window_end_jst: haltEnd,
    bundle_id: null,
    speaker_named: isVerifiedSpeakerDisplayName(candidate, officials),
    // 週末スピルオーバー（しょうさん指示2026-10-11）: 対象週の金曜(JST)市場クローズ前にかかる
    // ため、対象週の翌日(土)として追加で取り込まれた候補かどうか（harness.mjsのisWeekendSpillover
    // 参照）。ledger-to-week-input.js側がこのフラグを使い、金曜カードへの「▲翌日」表示へ振り分ける
    is_weekend_spillover: Boolean(candidate.isWeekendSpillover),
    // 2026-10-26追加（しょうさん指摘、GPTの指摘の検証を経てjp_boj policy_rateに適用）:
    // この時刻が公式の事前公表された確定値ではない（config側の推定値）ことを示すフラグ。
    // 停止目安の計算（上のhaltStart/haltEnd）には一切影響しない（従来どおりcandidate.timeを
    // 基準に計算する）。ledger-to-week-input.js→html-renderer.jsが読者向け表示のみを
    // 「HH:MM頃（目安）」＋短い注記に変える（対象: jp_bojのpolicy_rateのみ。他ソース・他kindは
    // このフラグが立たないため表示は従来どおり）
    time_is_estimated: Boolean(candidate.timeEstimated),
    // 2026-11-14追加（しょうさん指示、gb_boe_calendar限定）: 原稿公表時刻（講演時刻より早い）を
    // 停止目安の基準にした行かどうか。candidate.time自体は既に抽出器側で早い方（原稿公表時刻）に
    // 差し替え済みのため、上のdatetime_jst/halt_window_*は変更不要で自動的に正しく計算される。
    // speech_local_timeは現地（英国）時刻の生の文字列（根拠記録用。読者向け表示には使わない。
    // 2026-11-14是正: 当初は読者向け注記にこの現地時刻をそのまま出していたが、カード本体の
    // 時刻は既にJST変換済みのため、未変換の現地時刻を並べると前後関係が逆に見える事故があった
    // ＝しょうさん指摘）。speech_datetime_jstがJST変換済みの表示用の値
    // （ledger-to-week-input.js→html-renderer.js参照）
    uses_manuscript_release_time: Boolean(candidate.manuscriptReleaseBasis),
    speech_local_time: candidate.speechLocalTime || null,
    speech_datetime_jst: candidate.speechDatetimeJst || null,
  };
}

function minutesBetween(isoA, isoB) {
  return Math.round((new Date(isoB).getTime() - new Date(isoA).getTime()) / 60000);
}

// 発表枠の束ね（bundle_id、SPEC §5「発表枠は枠内最初の発表時刻を基準に計算。再開確認は
// 枠内最後のイベント終了後から」・task #34、しょうさん確定ルール2026-08-15）:
// 「同一国×同一source_id×同一日（date_jst）×発表時刻が90分以内」を同一bundleとする。
// 90分判定は隣接イベント間の間隔（time順にソートし、直前のイベントとの差）で連鎖的に判定する
// （固定の基準時刻からの絶対窓ではなく、間隔ベースのクラスタリング。既刊2週で検証した既存の
// クラスタ[RBA13:30+13:30+14:30・CPI/PPI同時刻2件]はいずれの解釈でも同じ結果になるため実害はない）。
// 時刻未公表（datetime_jst:null）のイベントは束ねの対象外（bundle_id:null=単独のまま）。
// importanceは問わない（bundle自体はimportance非依存。windowGroups生成側
// [scripts/render/ledger-to-week-input.js]でimportance=3のみに絞る）。
// bundle_idはクラスタ内で時刻が最も早いイベントのevent_idを使う（一意・追跡可能なグループID）
function computeBundleIds(events) {
  const groups = new Map(); // `${country}|${source_id}|${date_jst}` -> events[]
  for (const e of events) {
    if (!e.datetime_jst) continue;
    const key = `${e.country}|${e.source_id}|${e.date_jst}`;
    if (!groups.has(key)) groups.set(key, []);
    groups.get(key).push(e);
  }
  const bundleIdByEventId = new Map();
  for (const group of groups.values()) {
    const sorted = [...group].sort((a, b) => a.datetime_jst.localeCompare(b.datetime_jst));
    let clusterStart = 0;
    for (let i = 1; i <= sorted.length; i++) {
      const gap = i < sorted.length ? minutesBetween(sorted[i - 1].datetime_jst, sorted[i].datetime_jst) : Infinity;
      if (i === sorted.length || gap > 90) {
        const cluster = sorted.slice(clusterStart, i);
        if (cluster.length > 1) {
          const bundleId = cluster[0].event_id;
          for (const ev of cluster) bundleIdByEventId.set(ev.event_id, bundleId);
        }
        clusterStart = i;
      }
    }
  }
  return events.map((e) => (bundleIdByEventId.has(e.event_id) ? { ...e, bundle_id: bundleIdByEventId.get(e.event_id) } : e));
}

// report.results（runChecks()の戻り値）から{country,kind,importance,...}候補一覧を集める。
// annualEntryToCandidateはscripts/phase1/observation-run.mjs（ESM）にあるため、呼び出し側から
// 変換済み候補配列として渡す設計にする（build-ledger.js自体はCJSに保つ。他scripts/lib/*.jsと同じ規約）
function buildSourcesSection(report, sourcesConfig, generatedAt) {
  const sources = [];
  for (const r of report.results) {
    const source = sourcesConfig.sources.find((s) => s.id === r.id);
    const url = source?.access?.targets?.[0]?.url || source?.access?.manual_verify_url || source?.fred?.api_base || null;
    let failClosedDecision = 'OK';
    if (r.skipped) failClosedDecision = 'SKIPPED';
    else if (!r.ok) failClosedDecision = report.outcome.status === 'HOLD' ? 'HOLD' : 'WARN';
    sources.push({
      source_id: r.id,
      type: source?.type || 'weekly_scrape',
      fetched_at: generatedAt,
      url: url || 'unknown',
      ok: r.skipped ? true : Boolean(r.ok),
      http_status: null,
      extractor_result_count: (r.thisWeek?.length ?? r.matchedEntries?.length ?? 0),
      // 2026-10-12追加（しょうさん指摘、米小売売上高欠落インシデントのフォローアップ）:
      // 「ページ全体で解析できた行数」（kind分類・対象週フィルタより前の生の行数。
      // harness.mjsのcheckWeeklyScrapeSourceのrawRowCount）をextractor_result_count
      // （対象週・対象kindに該当した件数）とは別に記録する。「対象週に該当行が無かった」のか
      // 「ページ自体がほぼ読めていなかった」のかを台帳だけで区別できるようにする。
      // weekly_scrape以外（date_api_fred・annual_schedule_config・manual）はこの概念を
      // 持たないためnull
      raw_row_count: typeof r.rawRowCount === 'number' ? r.rawRowCount : null,
      robots_checked: Boolean(source?.access?.robots_check),
      fail_closed_decision: failClosedDecision,
    });
  }
  return sources;
}

// gb_boe_calendar固有の設計（しょうさん指示、2026-09-27）: BOE事前公表カレンダー
// （events/upcoming-events）はBOE主催イベント全般の告知ページであり、外部主催イベントの
// 共同パネリスト等、BOE以外の登壇者も混在する（実測例: ISDAフォーラムのPhil Evans）。
// gb_boe_speeches（実施後掲載RSS）は未登録話者を安全側★★+WARNで掲載する設計だが、この
// カレンダーソースについては同じ扱いにすると「英国要人発言★★」という表示で誤解を与える
// （読者からはBOE公式発言に見えてしまう）。よって、officials.jsonで解決できない話者は
// 掲載対象外とし、氏名を含むWARNのみ出す（未登録のBOE新任者を取りこぼすリスクはWARNで検知し
// officials.jsonへ登録して回復する運用とする）。gb_boe_speeches側は現状維持（対象外）
const SOURCES_REQUIRING_REGISTERED_SPEAKER = new Set(['gb_boe_calendar']);

function filterUnregisteredSpeakers(candidates, officials) {
  const warnings = [];
  const kept = candidates.filter((c) => {
    if (c.kind !== 'official_speech' || !SOURCES_REQUIRING_REGISTERED_SPEAKER.has(c.sourceId)) return true;
    const official = naming.resolveOfficialBySurname(officials, c.speakerLastName, c.country, officialLookupDate(c));
    if (official && official.verified) return true;
    const speaker = c.speakerLastName || '(話者不明)';
    warnings.push(`${c.sourceId}: officials.json未登録の話者のため掲載対象外とした: speaker="${speaker}" date=${c.date}`);
    return false;
  });
  return { kept, warnings };
}

// candidates: buildObservationSummary()と同じ形の候補配列（manual含む）。importance 0/nullは
// 呼び出し側で除外済みの前提（0=非掲載は台帳に載せない、というスキーマ規約のため）。
// official_speechはresolveOfficialSpeechImportanceで話者のrole_rankから重要度を決め直してから
// candidateToLedgerEventへ渡す（2026-08-22、task #68）。話者未登録等で安全側判定になった場合の
// warningsも合わせて返す（呼び出し側[buildLedger]がmeta.warningsへ合流させる）。
// filterUnregisteredSpeakers（上記）はSOURCES_REQUIRING_REGISTERED_SPEAKER対象ソースの
// 未登録話者を先に除外する（resolveOfficialSpeechImportanceより前段の処理）
// タイムゾーン不明・開催地も英国内と判断できないため時刻未確定として扱った候補
// （resolve-candidate.jsのtimeAmbiguous。現時点ではgb_boe_calendarのみが発生させるが、
// kind/ソースを問わない汎用の仕組みとする）。しょうさん指示2026-10-10/11: 海外会場での発言に
// BOE自身がBST等のタイムゾーンを明記しない行があり、ロンドン時間として推測変換するのは
// 安全でないため、推測せず時刻未確定（停止目安の計算対象外）として掲載し、WARNで気づけるように
// する。話者がofficials.json照合でgovernor/deputy_governor（★★★相当）と判定できる場合は、
// 土曜監査での見落としを防ぐためWARN文言に「★★★・要確認」を明記する（しょうさん指示2026-10-11。
// board_member[★★]や未登録話者の場合は明記しない。officials:省略時[テスト簡略化用]は常に未明記）
function checkTimeAmbiguousWarning(candidate, officials) {
  if (!candidate.timeAmbiguous) return null;
  const speaker = candidate.speakerLastName || '(話者不明)';
  const rawTime = candidate.ambiguousTimeRaw ? ` raw_time="${candidate.ambiguousTimeRaw}"` : '';
  const official = officials ? naming.resolveOfficialBySurname(officials, candidate.speakerLastName, candidate.country, officialLookupDate(candidate)) : null;
  const rank = official && official.verified ? official.role_rank : null;
  const starNote = rank === 'governor' || rank === 'deputy_governor' ? '【★★★・要確認】' : '';
  return `${candidate.sourceId}: タイムゾーンの記載が無く開催地も英国内と判断できないため時刻未確定として扱った（停止目安の計算対象外）${starNote}: speaker="${speaker}" date=${candidate.date}${rawTime}`;
}

// 地名（London等）ではなく「Bank of England」「Threadneedle Street」等のBOE関連語のみを
// 根拠に英国時間と確定した候補への情報用WARN（resolve-candidate.jsのukHintInstitutionalOnly。
// しょうさん指示2026-10-11フォローアップ）。海外開催のイベントの説明文にたまたまBOEへの言及が
// 含まれているだけのケースに気づけるようにする。確定自体（掲載・停止目安）は変えない、
// 情報提供のみのWARNのため、timeAmbiguousのWARNとは独立に出す（両方trueにはならない設計:
// ukHintInstitutionalOnlyはrule2確定[timeAmbiguous:false]の場合のみ立つ）
function checkInstitutionalHintOnlyWarning(candidate) {
  if (!candidate.ukHintInstitutionalOnly) return null;
  const speaker = candidate.speakerLastName || '(話者不明)';
  return `${candidate.sourceId}: 地名ではなく「Bank of England」等の語のみを根拠に英国時間と判定した（情報WARN、海外開催の言及混入の可能性を確認してください）: speaker="${speaker}" date=${candidate.date}`;
}

// 2026-10-17新設（しょうさん指摘、10/19週インシデントのフォローアップ）: gb_boe_calendarが
// 構造的失敗を起こした週の一時的な手動バックストップ（manual-events.json、speaker_last_name付き）を、
// 後日gb_boe_calendarが復旧した状態で再実行すると、自動取得側にも同じ発言が候補化され二重掲載になる
// （buildObservationSummaryはmanual候補を重複確認なしで追加するため）。manual側のofficial_speech候補が
// 自動取得側の候補と「国・kind・JST日時（date+time）・話者（speakerLastName）」全て一致する場合、
// manual側を除外し情報WARNを出す。speaker_last_name未指定のmanualエントリ（従来の大多数・突発会見等）は
// 対象外のまま常に掲載する（後方互換）。現時点ではofficial_speechのみを対象とする
function filterDuplicateManualCandidates(candidates) {
  const warnings = [];
  const autoCandidates = candidates.filter((c) => c.sourceId !== 'manual');
  const kept = candidates.filter((c) => {
    // 2026-12-27新設: 自動取得の代わりとして登録した定例指標（fallback_for付き。例: FREDに翌年の
    // 公表日がまだ無い週の米雇用統計）。担当ソースが同じ国・同じkindの予定を対象週に取得できたら、
    // 手動側を除外して自動取得を採用する。月次指標は週に1回しか無いため、日時が違う場合も重複とみなし
    // （公表日の変更に自動取得側が追随したケース）、WARNに両方の日時を出す。
    // 下の要人発言の照合とは条件が違うので、fallback_forを明示したエントリだけに適用する
    if (c.sourceId === 'manual' && c.fallbackFor) {
      const auto = autoCandidates.find((a) => a.sourceId === c.fallbackFor && a.kind === c.kind && a.country === c.country);
      if (!auto) return true;
      const same = auto.date === c.date && (auto.time || null) === (c.time || null);
      warnings.push(
        `二重掲載防止: manual-events.jsonの「${c.displayName}」（country=${c.country} kind=${c.kind} ${c.date} ${c.time || '時刻未定'}）は、担当ソース${auto.sourceId}が同じ指標を取得できたため、manual側を掲載から除外した${same ? '' : `。【要確認】日時が違う（自動取得は${auto.date} ${auto.time || '時刻未定'}。自動取得側を採用）`}`
      );
      return false;
    }
    if (c.sourceId !== 'manual' || c.kind !== 'official_speech' || !c.speakerLastName) return true;
    const dup = autoCandidates.find((a) =>
      a.kind === c.kind && a.country === c.country && a.date === c.date &&
      a.time && c.time && a.time === c.time && a.speakerLastName === c.speakerLastName
    );
    if (!dup) return true;
    warnings.push(
      `二重掲載防止: manual-events.jsonのエントリ（speaker="${c.speakerLastName}" country=${c.country} date=${c.date} time=${c.time}）が自動取得(${dup.sourceId})と重複するため、manual側を掲載から除外した`
    );
    return false;
  });
  return { kept, warnings };
}

function buildEventsSection(candidates, officials) {
  const usedIds = new Set();
  const { kept: deduped, warnings: dedupWarnings } = filterDuplicateManualCandidates(candidates);
  const { kept, warnings: filterWarnings } = filterUnregisteredSpeakers(deduped, officials);
  const warnings = [...dedupWarnings, ...filterWarnings];
  const adjusted = kept.map((c) => {
    const timeAmbiguousWarning = checkTimeAmbiguousWarning(c, officials);
    if (timeAmbiguousWarning) warnings.push(timeAmbiguousWarning);
    const institutionalHintWarning = checkInstitutionalHintOnlyWarning(c);
    if (institutionalHintWarning) warnings.push(institutionalHintWarning);
    const { importance, warning } = resolveOfficialSpeechImportance(c, officials);
    if (warning) warnings.push(warning);
    return importance === c.importance ? c : { ...c, importance };
  });
  const events = adjusted.map((c) => candidateToLedgerEvent(c, usedIds, officials));
  return { events: computeBundleIds(events), warnings };
}

function buildManualSourceEntry(manualEventsConfig, targetWeekStart, targetWeekEnd, generatedAt) {
  const count = (manualEventsConfig?.entries || []).filter((e) => e.date >= targetWeekStart && e.date <= targetWeekEnd).length;
  return {
    source_id: 'manual',
    type: 'manual',
    fetched_at: generatedAt,
    url: 'config/manual-events.json',
    ok: true,
    http_status: null,
    extractor_result_count: count,
    robots_checked: false,
    fail_closed_decision: 'OK',
  };
}

// meta.warnings/holdsの文字列一覧を組み立てる
function buildMetaMessages(report) {
  const warnings = [];
  const holds = [];
  if (report.outcome.status === 'WARN') warnings.push(...(report.outcome.reasons || []));
  if (report.outcome.status === 'HOLD') holds.push(...(report.outcome.reasons || []));
  warnings.push(...(report.residualWarnings || []).map((w) => `残量監視WARN: ${w.id} — ${w.warn}`));
  warnings.push(...(report.decemberMissingWarnings || []).map((w) => `【要対応】12月分の日程が未登録: ${w.id} — ${w.warn}`));
  warnings.push(...(report.recurringMissingWarnings || []));
  warnings.push(...(report.catalogAuditWarnings || []));
  warnings.push(...(report.extractorWarnings || []));
  return { warnings, holds };
}

// メインの組み立て関数。
// candidates: 対象週の全候補（manual含む・importance 0/null除外済み）
// officialsConfig: config/officials.jsonのパース済みオブジェクト（省略可。SPEC §4.2の規則生成命名
//   テンプレートのうちpolicy_rate/quarterly_report/press_conferenceの解決に使う。省略時はこれらも
//   FALLBACK_KIND_LABELへフォールバックする）
// recurringChecksStatus: [{name, applies_this_week, found}]（呼び出し側でimportanceRules.recurring_checks
//   とmatchesRecurringRule/report.resultsのfoundKindsから組み立てる。ESM依存関数を含むため
//   build-ledger.js自体には持たせず、呼び出し側[scripts/phase1/以下]で計算して渡す）
// generatedFromCommit: 生成時点のmainブランチコミットSHA（省略時null。scripts/build-ledger.mjsが
//   GITHUB_SHAから設定する）。2026-08-29〜09-05はweekly.ymlの冪等チェックがこの値と現在のHEADの
//   一致で判定していたが、パイプライン自身のcommit outputsステップがHEADを進めてしまうため
//   本番cron→保険cronの正常な連続実行でも毎回不一致になり再生成してしまう欠陥があった（task #92）。
//   現在はgenerated_from_code_hash（下記）が冪等チェックの実体を担い、この値はどのコミットが
//   実際に生成したかを追跡するための記録用フィールドとして残す
// generatedFromCodeHash: scripts/lib/pipeline-code-hash.jsのcomputePipelineCodeHash()が返す
//   ハッシュ値（省略時null）。パイプラインの出力に影響しうるファイル群（scripts/・config/・
//   package.json・package-lock.json・.github/workflows/weekly.yml。詳細はpipeline-code-hash.jsの
//   PIPELINE_HASH_SCOPE_PATHS参照）の内容だけに依存し、data/・output/への書き込み（パイプライン
//   自身の出力）やgit commit自体には影響されない。weekly.ymlの冪等チェックはこの値と現在の
//   チェックアウトで計算した値が一致する場合のみスキップする（task #92、2026-09-06是正）
function buildLedger({
  report,
  sourcesConfig,
  manualEventsConfig,
  officialsConfig,
  candidates,
  expectedCoverageResult,
  recurringChecksStatus,
  pipelineVersion,
  generatedAt,
  generatedFromCommit,
  generatedFromCodeHash,
}) {
  const { warnings, holds } = buildMetaMessages(report);
  const outcome = report.outcome.status === 'HOLD' ? 'HOLD' : 'PUBLISH_READY';

  const sources = buildSourcesSection(report, sourcesConfig, generatedAt);
  sources.push(buildManualSourceEntry(manualEventsConfig, report.targetWeek.start, report.targetWeek.end, generatedAt));

  const { events, warnings: officialSpeechWarnings } = buildEventsSection(candidates, officialsConfig?.officials);

  return {
    meta: {
      schema_version: '1.0',
      generated_at: generatedAt,
      target_week_start: report.targetWeek.start,
      target_week_end: report.targetWeek.end,
      pipeline_version: pipelineVersion,
      generated_from_commit: generatedFromCommit || null,
      generated_from_code_hash: generatedFromCodeHash || null,
      outcome,
      warnings: [...warnings, ...officialSpeechWarnings],
      holds,
    },
    sources,
    events,
    coverage: {
      expected_coverage: {
        required: expectedCoverageResult.required.length,
        missing: expectedCoverageResult.missing,
      },
      recurring_checks: recurringChecksStatus || [],
    },
  };
}

module.exports = {
  buildLedger,
  officialLookupDate,
  candidateToLedgerEvent,
  resolveRuleGeneratedName,
  resolveOfficialSpeechImportance,
  filterUnregisteredSpeakers,
  filterDuplicateManualCandidates,
  checkTimeAmbiguousWarning,
  checkInstitutionalHintOnlyWarning,
  computeBundleIds,
  makeEventId,
  minutesToJstIso,
  CURRENCY_BY_COUNTRY,
  FALLBACK_KIND_LABEL,
  MINUTES_SUMMARY_NAME_BY_COUNTRY,
  OFFICIAL_SPEECH_ROLE_BY_COUNTRY,
};
