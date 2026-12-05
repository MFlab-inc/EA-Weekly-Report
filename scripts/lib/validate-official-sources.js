'use strict';
// config/official-sources.json の形状検証（純粋関数）。CIでの設定ミス検知用。
const VALID_TYPES = ['date_api_fred', 'weekly_scrape', 'annual_schedule_config'];
const VALID_STATUS = ['active', 'draft_schedule', 'pending_recon'];
// bond_auctionは既刊ground truthで一貫して時刻未公表（time:null）のkindのため、
// announce_time_by_kindの必須要件から除外する（SPEC report-policy.jsonのno_time_note参照）
const TIME_EXEMPT_KINDS = new Set(['bond_auction']);
// access.provides_exact_time:true のソース（例: RSS pubDate・ABS/ONSのtime属性）は
// 抽出結果自体が絶対時刻を持つため、config固定時刻（announce_time_by_kind）を必須としない

function validateOfficialSources(config) {
  const errors = [];
  if (!config || !Array.isArray(config.sources)) {
    return ['sources配列が存在しません'];
  }
  const seenIds = new Set();
  for (const s of config.sources) {
    const tag = `[${s.id || '(id無し)'}]`;
    if (!s.id) errors.push(`${tag} idが必須です`);
    if (seenIds.has(s.id)) errors.push(`${tag} id重複`);
    seenIds.add(s.id);
    if (!s.name_ja) errors.push(`${tag} name_jaが必須です`);
    if (!VALID_STATUS.includes(s.status)) errors.push(`${tag} status不正: ${s.status}`);
    if (!VALID_TYPES.includes(s.type)) errors.push(`${tag} type不正: ${s.type}`);
    // structural_health_sentinel: true（2026-10-12新設。us_census参照）は例外的にkinds:[]を
    // 許可する。全kindを他ソース（annual_schedule_config等）へ移し、ページ自体の構造的健全性
    // （0行失敗・対象週近辺の行の有無）のみを監視するセンチネルとして残すソース向け。
    // 明示フラグが無い限り、通常のソースはkinds 1件以上を必須とする既存ルールのまま
    if (!Array.isArray(s.kinds) || (s.kinds.length === 0 && !s.structural_health_sentinel)) {
      errors.push(`${tag} kindsは1件以上必要（structural_health_sentinel:trueの場合のみ空配列可）`);
    }

    if (s.type === 'date_api_fred') {
      if (!s.fred || !s.fred.api_base) errors.push(`${tag} fred.api_baseが必須です`);
      if (!s.fred || !Array.isArray(s.fred.releases) || s.fred.releases.length === 0) errors.push(`${tag} fred.releasesは1件以上必要`);
    }
    if (s.type === 'annual_schedule_config') {
      if (!Array.isArray(s.schedule)) errors.push(`${tag} scheduleは配列が必須です（空配列可）`);
      if (typeof s.residual_monitor_weeks !== 'number') errors.push(`${tag} residual_monitor_weeksが必須です`);
    }
    // 2026-12-05新設（しょうさん決定・案B）: 既知のアクセス拒否の記録。harness.mjsの
    // isKnownAccessBlockFailureが参照するため、形が崩れていると除外判定が黙って効かなくなる
    const kab = s.access?.known_access_block;
    if (kab !== undefined) {
      if (s.type !== 'weekly_scrape') errors.push(`${tag} access.known_access_blockはweekly_scrapeのソースにのみ設定できます`);
      if (!Number.isInteger(kab?.http_status) || kab.http_status < 400 || kab.http_status > 599) errors.push(`${tag} access.known_access_block.http_statusは400〜599の整数が必要です`);
      if (typeof kab?.since !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(kab.since)) errors.push(`${tag} access.known_access_block.sinceはYYYY-MM-DD形式が必要です`);
      if (typeof kab?.note !== 'string' || kab.note.trim() === '') errors.push(`${tag} access.known_access_block.note（確認日・根拠）が必要です`);
      // 見直し条件（しょうさん指示2026-12-05）: 期限の無い例外を作らない
      if (typeof kab?.review_after !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(kab.review_after) || (typeof kab?.since === 'string' && kab.review_after <= kab.since)) {
        errors.push(`${tag} access.known_access_block.review_after（見直し期限、sinceより後のYYYY-MM-DD）が必要です`);
      }
    }
    if (s.type === 'weekly_scrape' && s.status !== 'pending_recon') {
      if (!s.access || !Array.isArray(s.access.targets)) errors.push(`${tag} access.targetsが必須です`);
    }
    for (const kind of s.kinds || []) {
      const hasTime = s.announce_time_by_kind && s.announce_time_by_kind[kind];
      const isAnnualOrPending =
        s.type === 'annual_schedule_config' ||
        s.status === 'pending_recon' ||
        TIME_EXEMPT_KINDS.has(kind) ||
        s.access?.provides_exact_time === true;
      if (!hasTime && !isAnnualOrPending) {
        errors.push(`${tag} kind="${kind}" のannounce_time_by_kindが未設定`);
      }
      // provides_exact_time:true のソース（例: jp_boj_speeches）はtoRow側が行ごとに個別のlocalTimeを
      // 供給するため、config固定値のlocal_timeは不要（tzのみ必須。ゾーン変換に使うため）。
      // 2026-08-22追加（task #64）: 従来はhasTime設定時にlocal_time/tzを常に両方必須としていたが、
      // us_frb_speeches（utcInstant・announce_time_by_kind自体が空）とは異なる「tzのみ必要」な
      // 中間パターンが新たに生じたため区別した
      if (hasTime) {
        const localTimeRequired = s.access?.provides_exact_time !== true;
        if (!hasTime.tz || (localTimeRequired && !hasTime.local_time)) {
          errors.push(`${tag} kind="${kind}" のannounce_time_by_kindにlocal_time/tzが必要`);
        }
      }
    }
  }
  return errors;
}

module.exports = { validateOfficialSources, TIME_EXEMPT_KINDS };
