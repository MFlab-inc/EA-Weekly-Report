# 年次スケジュールconfigの運用手順

対象: `docs/phase1-official-sources.md` で「年次スケジュールconfig型」に分類した公式ソース（発表元が向こう1年程度の日程を事前公表しており、週次スクレイピングでなくconfig照合で足りるもの）。SPEC §3.5参照。

## 仕組み

- 各ソースの確定済み日程は `config/official-sources.json`（Phase 1構築）内に、そのソース専用のスケジュール配列として保持する
- 週次runのcheck段で、年次スケジュールconfig型の各ソースについて「対象週から4週先までの日程がconfigに存在するか」を確認する
- 存在しない場合はWARNを出す（HOLDにはしない。ただし放置すると当該ソースの検出が静かに欠落し続けるため、しょうさんへの可視化が目的）
- WARNは `hold-report.json` と同様の仕組みでActionsログ・Pagesプレビューに出す想定（PUBLISH_READY自体は妨げない）

## しょうさんの対応

WARNが出たら、そのメッセージ（対象ソース名）をそのままClaude Codeに伝えてください。「◯◯（発表元名）の年次スケジュールWARNが出ています」で通じます。config更新はClaude Code側で行います（GitHub Web UI操作は不要）。

## 各ソースの年次公表時期（実測済み・Phase 0/1調査結果に基づく）

| ソース | 年次スケジュール公表時期 | 公表内容 | 出典URL（実測時点） |
|---|---|---|---|
| BOJ（金融政策決定会合） | 毎年7月31日（翌年分） | 翌年8回の会合日程＋主な意見・議事要旨の発表日 | boj.or.jp/en/mopo/mpmsche_minu/index.htm（mpm_index.htm。2026-08-14実測でHTML抽出済み。PDFより安定） |
| MOF（国債発行計画） | 毎年12月頃（翌年度＝4月始まり分） | 年間発行計画。年度途中（6月頃）に改定あり | mof.go.jp/jgbs/issuance_plan/fy{年度}/（未実測。task #11） |
| RBA（理事会日程） | 前年内（例: 2025年に2026年分。2026-08-14実測時点で2027年分も一部掲載済み） | 翌年8回の会合日程（政策金利＋四半期報告＋会見） | rba.gov.au/schedules-events/board-meeting-schedules.html（2026-08-14実測でHTML抽出済み。四半期報告(SMP)月はFeb/May/Aug/Novと推定＝Aug以外は月曜FF突合待ち。**2026-12-17更新**: 2027年分は公式カレンダー（rba.gov.au/schedules-events/calendar/）でSMPの日付・議事要旨の日付まで確認済みで、推定ではない。下記「2027年日程の更新」参照） |
| Statistics Canada（Labour Force Survey・国際商品貿易） | 毎年公表（前年に翌年分＋当年残り分をカバー。今回確認分は2026年1月〜2027年3月） | Labour Force Survey（雇用統計）・Canadian international merchandise trade（国際商品貿易）の発表日・対象期間一覧（1年分の全指標を含む年次PDFの一部） | statcan.gc.ca/n1/release-diffusion/{年}-eng.pdf（**2026-08-14再実測で解決**: 直接取得可能・リダイレクト無し・HTTP 200のPDFと判明。前回記録「中間HTML着地ページに転送」は誤りだった。`scripts/checkers/extractors/statcan.js`で抽出、ground truthと完全一致確認済み。`docs/phase1-official-sources.md` §7-5・task #15参照） |
| ISM（製造業/非製造業PMI） | **手動確定が必要（自動取得不可）**。年1回、下記手順で確定 | 製造業=第1営業日・非製造業=第3営業日・米東部10:00（規則ドラフト） | ismworld.org/.../rob-report-calendar/（CAPTCHAのため自動取得不可）。**2026-08-14: 初回確定完了**（しょうさん目視確認、8〜10月分。下記「ISM固有の手順」参照） |
| FRB（FOMC政策金利カレンダー） | 随時（前年末〜当年始めに翌年分を公表。実測時点で2027年分も掲載済み） | 年8回の会合日程（政策金利＋会見＋うち4回はSummary of Economic Projections＝四半期報告相当） | federalreserve.gov/monetarypolicy/fomccalendars.htm（2026-08-15実測でHTML抽出済み。task #19。`scripts/checkers/extractors/frb-policy-rate.js`） |
| ECB（Governing Council政策金利カレンダー） | 随時（実測時点で2028年分まで掲載済み） | 年8回の金融政策会合日程（政策金利＋会見） | ecb.europa.eu/press/calendars/mgcgc/html/index.en.html（2026-08-15実測でHTML抽出済み。task #19。`scripts/checkers/extractors/ecb-policy-rate.js`。country="EU"採用の設計判断は下記参照） |
| BOE（MPC政策金利カレンダー） | 随時（実測時点で2026・2027年分が確定済み(confirmed)として掲載） | 年8回の会合日程（政策金利のみ。会見は本ソース未収録） | bankofengland.co.uk/monetary-policy/upcoming-mpc-dates（2026-08-15実測でHTML抽出済み。task #19。`scripts/checkers/extractors/boe-policy-rate.js`） |
| BOC（政策金利発表カレンダー） | 毎年7〜8月頃（翌年分。2012年から継続する年次プレスリリース慣行をWebSearchで確認、2026-08-15） | 年8回の会合日程（政策金利＋うち1/4/7/10月の4回はMonetary Policy Report同時発表） | bankofcanada.ca『Bank of Canada publishes its {年} schedule for policy interest rate announcements and other major publications』（2026-08-15実測でプレスリリース本文2件を直接確認・annual_schedule_config化。`scripts/checkers/extractors/boc-policy-rate.js`は将来の再検証用に温存、harness.mjs実行時抽出からは除外） |
| RBNZ（OCR政策金利カレンダー） | 前年内（2026-02-19公表の最新ページで2028年2月分まで掲載）。年1回、下記手順で確定 | 年8回のOCR決定日程（現地時間14:00が通例） | rbnz.govt.nz/.../ocr-decision-dates-and-financial-stability-report-dates-to-feb-2028（**2026-08-15訂正**: 旧URL[until-february-2027]は廃止・404。しょうさんが一次ソースを直接確認し新URL・全12回分の日程を転記、schedule_status=confirmed。robots.txt自体が新URLでもHTTP403でありClaude Code側の自動取得は引き続き不可。下記「RBNZ固有の手順」参照） |
| SNB（Time schedule・金融政策評価カレンダー） | 常時（ページ自体が将来分を掲載し続けるため年次確定作業は不要） | 年4回（3・6・9・12月）の金融政策評価（press release 09:30＋news conference 10:00）＋Summary of monetary policy discussion | snb.ch/en/services-events/digital-services/event-schedule（**2026-08-15訂正**: 「一括先行公表なし」は誤りだった。しょうさんが一次ソースを直接確認し発見。同ページ本文の平文日程リストを`scripts/checkers/extractors/snb-policy-rate.js`で直接抽出するweekly_scrape型へ変更、annual_schedule_config方式は不採用。下記「SNB固有の手順」参照） |
| Census（米小売売上高・`us_census_retail_sales`） | 随時（1〜2年分を先行掲載し続けるページ。2026-10-12実測時点では『Release Dates for 2025/2026』の表に2026年11月分までが確定済み、2026年12月分のみ『To be announced at a later date』。**2026-12-17更新**: 見出しが『Release Dates for 2026/2027』になり、2027年11月分（2027-12-15発表）まで登録済み。未確定は2027年12月分のみ） | 月次（Advance Monthly Retail Trade Report、Release Date at 8:30 am ET）の発表予定日 | census.gov/retail/release_schedule.html（robots.txt許可・自動取得可。2026-10-12にGitHub Actions上の一時調査ワークフローで直接取得し全13件を確認。**2026-10-12新設**: us_census（weekly_scrape、calendar-listview.html）が対象週のretail_salesを無警告で取りこぼしたインシデントを受け、kinds分割のうえannual_schedule_config型へ切り替えた。未確定の月（2026-12-17時点では2027年12月分）が公表されたら、このページを再取得してconfig/official-sources.jsonのus_census_retail_sales.scheduleへ追記する。自動取得可能なページのため、ISM/RBNZのような人間の目視確認は必須ではないが、他の年次config同様、追記前に本文の表記（表の見出し年・『To be announced』の有無）を目視確認してから反映すること） |
| Census（米貿易収支・`us_census_trade_balance`） | 随時（2〜3年分を先行掲載し続けるページ。2026-10-12実測時点では『FT900 U.S. International Trade in Goods and Services』表に2027年10月分まで確定済み、2027年11月分・12月分のみ『TBD』） | 月次（FT900 Monthly Press Release Schedule、全releases 8:30am Eastern）の発表予定日 | census.gov/foreign-trade/reference/release_schedule.html（robots.txt許可・自動取得可。2026-10-12にGitHub Actions上の一時調査ワークフローで直接取得し確認。**2026-10-12新設**: calendar-listview.html自体が年初来のある時点で「翌年の予定表」へ切り替わる仕様と判明し（2026-10-12実測で164行全てが2027年、2026年の行が0件だった）、us_census（weekly_scrape）がtrade_balanceも無警告で取りこぼすリスクがあると判明したため、us_census_retail_salesと同じ方式でannual_schedule_config型へ切り替えた。未確定の月（2027年11月分・12月分）が公表されたら、このページを再取得してconfig/official-sources.jsonのus_census_trade_balance.scheduleへ追記する。自動取得可能なページのため人間の目視確認は必須ではないが、他の年次config同様、追記前に本文の表記（表の見出し年・『TBD』の有無）を目視確認してから反映すること。なおus_census自体は削除せず、calendar-listview.htmlの構造的健全性（0行失敗・対象週近辺の行が1件も無い＝別の年を表示している疑い）を監視するセンチネル[kinds:[]、structural_health_sentinel:true]として残している） |

### ISM固有の手順（年1回・手動照合が必須）

ISM公式サイトは自動取得がCAPTCHAでブロックされるため、他ソースと異なり**人手による年1回の照合**が必須の工程として組み込まれている（`docs/phase1-official-sources.md` §5-4）:

1. ルールベースで翌年分ドラフトを機械生成（製造業=各月第1営業日、非製造業=各月第3営業日、米東部10:00、米連邦祝日を考慮。`scripts/lib/ism-schedule.js`）
2. しょうさんまたはClaude Codeが、ismworld.orgのリリースカレンダーページをブラウザで開き、ドラフトと目視で突合（祝日ずれ等の例外を確認）
3. 確定した日程を`config/official-sources.json`のISMエントリへ手動反映・コミット（`schedule_status`を`confirmed`に、`confirmed_at`/`confirmed_by`を記録）
4. 以後は残量監視WARN（本文の仕組み参照）が翌年分の確定時期を知らせる

**初回実施記録**: 2026-08-14、しょうさんが8〜10月分ドラフト（6件）をISM公式カレンダーページと目視突合し、全件一致を確認（`config/official-sources.json` us_ism.confirmed_at参照）。

**確定済み（2026-08-14実測）**: ABSは公表ホライズンが向こう6ヶ月分のみと確認したため年次config型は不採用（weekly_scrapeのまま）。Statistics Canadaは年次PDFが直接取得可能と判明し年次config型で解決（上表参照）。RBA議会証言（aph.gov.au）は未実測・担当ソース未定義（task化未実施）。

### RBNZ固有の手順（年1回・手動照合が必須。ISMと同方式）

RBNZ公式サイトはrobots.txt自体がHTTP 403でインフラ側ブロックされており自動取得不可（2026-08-14実測、2026-08-15新URLでも再現）。一方でRBNZは年8回のOCR（Official Cash Rate）決定日程を専用ページで前年に一括先行公表する運用のため、ISMと同じ「人間が年1回、公式ページを目視して確定する」annual_schedule_config方式を採用する。WARN暫定緩和では対応しない（NZDペア運用者にとってRBNZ政策金利は★★★の停止対象のため、しょうさん指示によりWARNのみの緩和は不採用）。

1. しょうさんが下記URLをブラウザで開き、以下の項目を目視確認してClaude Codeへ転記する:
   - **確認URL**: `https://www.rbnz.govt.nz/news-and-events/how-we-release-information/ocr-decision-dates-and-financial-stability-report-dates-to-feb-2028`（2026-08-15訂正: 旧URL[...-until-february-2027]は廃止・404済み。新URLは2026-02-19公表・2028年2月分までカバー）
   - **転記してほしい項目**（会合ごとに）:
     - 会合日（決定発表日）
     - 発表時刻（現地時間。暫定値はNZ時間14:00と想定しているが、ページ記載の実際の値で確認してほしい）
     - 現地タイムゾーン表記（NZST/NZDTの記載有無・サマータイム切替の記載があれば併せて）
2. 転記内容をClaude Codeが`config/official-sources.json`のrbnz_policy_rate.scheduleへ反映し、`schedule_status`を`confirmed`に、`confirmed_at`/`confirmed_by`を記録する
3. 以後は残量監視WARN（本文の仕組み参照）が翌年分の確定時期を知らせる

**現在の状態（2026-08-15、しょうさんが一次ソース直接確認）**: 新URL・2026年9月〜2028年2月分の全12回分をしょうさんが直接転記し、`schedule_status: "confirmed"`・`status: "active"`へ反映済み（2027年から年7→8回体制へ増加し、旧2027年2月分程日程は1週間前倒しになった点も反映）。発表時刻14:00 NZTの一次ソース照合は**クローズ済み**（`docs/open-questions.md` O3）: しょうさんが直近MPSページ（2026年5月分）を直接確認し、公式ページ本文に時刻表記自体が無いことを確認（Claude Codeのrobots.txt 403実測と整合）。14:00 NZ時間（第三者複数ソースで裏付け済み）を慣行値として採用し、初回発生週（2026年9/2週）は月曜のFF事後突合runで実際の発表時刻を自動検知する運用でクローズした。

### SNB固有の手順（2026-08-15訂正: 先行一括公表あり・手動確認は不要に）

**訂正**: 旧記録「先行一括公表ページ無し・四半期ごとの手動確認が必要」は誤りだった。しょうさんが一次ソースを直接取得し、SNB公式「Time schedule」ページ（`https://www.snb.ch/en/services-events/digital-services/event-schedule`）に金融政策評価・Summary of monetary policy discussionを含む全日程が掲載されていることを発見した。

同ページは各イベントに個別iCalendarファイル（`snb.ch/public/ical/event/en/{uuid}.ics`）も提供しており、Claude Codeが実測（Actionsランナー経由）で94件のICSリンクを発見、サンプル3件とも有効なVCALENDAR形式（`X-WR-TIMEZONE:Europe/Zurich`・`REFRESH-INTERVAL:PT6H`）であることを確認した。ただしICS個別取得は94件と週次には非効率で、かつUUID→イベント名の対応がページのDOM順とずれる構造（実測で判明）のため、**同じ公式データソースであるページ本文の平文リスト（「DD.MM.YYYY HH:MM タイトル」形式）を直接パースするweekly_scrape抽出を採用**した（`scripts/checkers/extractors/snb-policy-rate.js`）。annual_schedule_config方式は不採用（ページ自体が常に将来分を掲載し続けるため、他の年次確定ソースと違って人間による年次確認作業が不要）。

しょうさん転記の日程（金融政策評価6回・Summary of monetary policy discussion 5回）はすべて実測データと完全一致確認済み。発表時刻（press release 09:30・news conference 10:00）もページ本文で確認済み。ページ末尾の注記に「All times are local time in Switzerland (CET/CEST)」との明記があることも実測で確認した（tz=Europe/Zurich指定でCET/CEST切替は自動判定される）。

**現在の状態（2026-08-15）**: `type: "weekly_scrape"`・`status: "active"`。RBNZとは異なり年次の手動確認作業自体が不要になったため、以後はページ構造変化時の抽出失敗（フェールクローズ）でのみ気づく運用（他のweekly_scrapeソースと同様）。

### Stats NZ固有の手順（annual_schedule_config型ではなくweekly_scrape型・四半期ごとの手動URL更新が必要）

Stats NZはopen data API（api.stats.govt.nz）が2024-08-30に閉鎖済み、年次PDFカレンダーも見つからなかったため、annual_schedule_config型は採用できなかった。代わりに、各四半期の情報公開ページ（例: `labour-market-statistics-june-2026-quarter`）自体が本文に次回リリース予定日を埋め込み公表している（Stats NZ自身の公式コンテンツ）ことを利用し、`scripts/checkers/extractors/nz-statsnz.js`でこれを抽出する方式とした（`config/official-sources.json`のnz_statsnz.typeはweekly_scrapeのまま）。

この方式は**四半期ごとに`access.targets`のURLを最新の公表ページへ手動更新する必要がある**（jp_mofの月次URL更新と同種の運用）:

1. 新しい四半期のLabour market statisticsが公表されたら（例年2月・5月・8月・11月上旬）、`config/official-sources.json`のnz_statsnz.access.targets[0].urlを新しいページ（例: `labour-market-statistics-september-2026-quarter`）へ更新する
2. URLの更新を怠ると、ページに埋め込まれた「次回リリース予定日」が既に過ぎた日付になる。この場合`config/official-sources.json`のnz_statsnz.access.next_release_pointer:trueにより、`checkWeeklyScrapeSource`が「抽出結果が全件対象週より過去＝URL更新漏れの疑い」として構造的失敗（ok:false）を明示的に返すよう実装済み（2026-08-14・task #18対応時に追加）。annual_schedule_config型の残量監視WARN（4週先までの日程確認）とは仕組みが異なるが、同じ「更新漏れを黙って見逃さない」という目的をweekly_scrape型なりの方式で満たしている
3. しょうさんへの通知は不要（Claude Code側でURL更新を検知・実施する運用を想定）。更新漏れは上記2の構造的失敗が対象週で顕在化した時点でActionsログ・hold-report経由で分かる

**次回のURL更新目安**: 2026年11月上旬（2026年9月期のLabour market statisticsが公表され次第、`labour-market-statistics-september-2026-quarter`へ更新）。

**初回実施記録（2026-08-14）**: 前四半期（2026年3月期）ページの埋め込みテキストが「Labour market statistics: June 2026 quarter will be released on 5 August 2026」を予告しており、ground truth（nz_labour_q2_20260805）と完全一致することを確認した。

### DE/EU/GBフラッシュPMI固有の手順（task #53・2026-08-15、しょうさん承認済み規則。年1回・手動照合が必須）

S&P Global/HCOB Flash Manufacturing & Services PMI（DE/EU/GBの3ヶ国、`de_flash_pmi`・`eu_flash_pmi`・`gb_flash_pmi`）は、ISM・RBNZと同じ理由（公式サイトが自動取得不可）で年次スケジュールconfig方式を採るが、**先行一括公表ページそのものが存在しない**点がISM/RBNZと異なる。ISM/RBNZは「サイトはブロックされているが年間分の日程は公式に公表されている」のに対し、S&P Globalは4経路（`pmi.spglobal.com`・旧ドメイン`markiteconomics.com`・自社サイト`hcob-bank.com`・Ifo公式サイトの『Calendar of Events and Release Dates』）すべてで日程データそのものに到達できないことを確認済み（詳細は`config/official-sources.json`のde_flash_pmi/eu_flash_pmi/gb_flash_pmi notesを参照）。よって他ソースのような「ドラフト生成→公式ページと目視突合」ではなく、**ドラフト生成→翌月の実際の発表（ニュース報道）で答え合わせ**という運用にした。

**規則（`scripts/lib/flash-pmi-schedule.js`）**: 月末から5英国営業日前（営業日は週末＋England and Wales銀行休業日を除外。祝日データは`config/gb-bank-holidays.json`＝GOV.UK公式`bank-holidays.json`）。DE/EU/GBの3ヶ国は毎月同一暦日に発表される（S&P Globalが単一カレンダーで運用しておりEngland and Wales祝日を基準にしていることが示唆される）ため、3ソース共通のルールで生成する。発表時刻はDE 09:30・EU 10:00（いずれもCET/CEST）・GB 09:30（BST/GMT）で、pmi.spglobal.comのエンバーゴヘッダー（`Embargoed until HH:MM TZ`）をWebSearchスニペット経由で複数月・複数年分直接確認した（高確度）。

**検証**: WebSearch研究agent3系統（DE/EU/GB個別）＋GOV.UK公式データでの機械計算という独立2経路で、2024年通年＋2025年8月〜2026年7月の直近24ヶ月を突合し、12月を除く22/22ヶ月で完全一致することを確認した（2026年3月・2024年3月のGood Friday前倒しケース、2024年5月のEarly May+Spring Bank Holiday2件重複ケースを含む）。

**12月の扱い（規則の唯一の例外）**: 12月はクリスマス休暇を避けるため意図的に大きく前倒しされる（2024年12/16・2025年12/16、いずれも実績確認済み）が、機械的な規則が見出せなかったため`flashPmiDraftForMonth(y, 12)`は常に`null`を返す設計にした。**12月分はscheduleに含めない**（規則で計算しないため、毎年手動で登録する。登録漏れの知らせ方は下の3を参照）。よって12月の対象週に到達する前に、年次確認の一環として以下を必ず実施すること:

1. 11月中（対象週の3〜4週前を目安に）、実際の12月発表日を確認する。S&P Global公式PMIカレンダー（https://www.pmi.spglobal.com/Public/Release/ReleaseDates 。こちらの環境・GitHub Actionsからは自動取得できないため、ブラウザで確認する）が一次情報。補助としてDE/EU/GB flash PMIの直近報道（Reuters/investingLive/ForexLive等の同日速報記事）
2. `config/official-sources.json`のde_flash_pmi/eu_flash_pmi/gb_flash_pmi/us_flash_pmiのschedule配列へ、確認した日付を同時に追記する（4ソースは同一暦日で運用。2026年も12/16で4ソース同日だった）。根拠（確認日・確認した人・掲載内容）を各エントリのnoteに書く
3. 未追記のまま12月が近づくと、`【要対応】12月分の日程が未登録`のWARNが出る（`scripts/lib/fail-closed.js`の`checkDecemberScheduleRegistered`。`draft_rule.december_excluded: true`のソースが対象）。対象週から4週先（`residual_monitor_weeks`）までに12月の週が来た時点（11月上旬の週）から出て、対象週自体が12月にかかる週は「この週の発表がレポートに載らない恐れ」と強い文言になる。いずれもWARNで、判定（PUBLISH_READY/HOLD）は変えない
   - 2026-12-13訂正: 以前この欄には「`checkAnnualScheduleSource`が日程未検出として扱い、通常の週次ゲート（欠落WARN/HOLD）で検知される」と書いていたが誤り。`checkAnnualScheduleSource`は対象週に日程が無くても`ok:true`を返す（日程が無い週は「その週の発表なし」として扱う）ため、週次ゲートでは検知されない
   - 同じく「残量監視WARNでは検知できない」とも書いていたが誤り。11月と1月の間が4週を超えるため、11月下旬の週から残量監視WARN（「4週先までの日程が見つからない」）は出る。ただし12月分の登録漏れとは書かれない間接的な知らせのため、上の専用のWARNを追加した
   - 2026年の実例: 12月分が未登録のまま、11/30週から残量監視WARNが3週続いた。2026-12-13にしょうさんがS&P Global公式PMIカレンダーで12/16を確認して4ソースへ追記し、12/14週を作り直した

**月曜FF事後突合への組み込み（しょうさん条件4）**: このソースは規則生成＋年1回手動確認という他の完全確定ソースより精度限界のある方式のため、`config/official-sources.json`の各エントリのnotes/confirmed_noteに「規則生成・年次手動確認・月曜FF突合でのクロスチェック対象」と明記した。月曜のFF事後突合run（task #39）で、DE/EU/GB flash PMIの実際の発表日・時刻がscheduleの値と一致するかを確認し、不一致があれば`docs/coverage-gap-2026-08-15.md`系のdiscrepancy-reportに計上する運用とする。

**GB調査で判明した表示上の重要な発見**: 実際の発表は製造業PMI単独ではなく、製造業PMI・サービス業Business Activity Index・総合Output Indexが同一エンバーゴ時刻で一体公表される単一リリース（`S&P Global Flash UK PMI`という1つの文書）。DE/EUも同型と推定される。既存の束ねルール（bundle_id、同一国×同一source_id×同一日×90分以内）はこのソースがscheduleに単一行（subtype:flash）しか登録しないため元々発火対象外であり、代わりに`config/event-names.json`の`bundle_as_one_line`表記（US/CA/GB/AU小売売上高の「＆」併記と同型）でdisplay_nameに複数系列を反映した（例: 「英フラッシュPMI（製造業＆サービス業）」）。

**初回実施記録（2026-08-15）**: Claude Codeが上記2経路の検証を実施し、しょうさんが規則の採用を承認。`schedule_status: "confirmed"`・`confirmed_at: "2026-08-15"`で2026年8月〜2027年11月分（12月除く）を`config/official-sources.json`へ反映した。次回の年次確認目安は2027年11月頃（scheduleの残量が`residual_monitor_weeks`＝4週を下回った時点でWARNが出る）。ただし12月分の穴は上記の別手順で毎年11月中に埋めること。

### 日本・完全失業率／米製造業PMI【確報値】／中国RatingDog製造業PMIの手順（2026-11-28新設、しょうさん依頼）

11/30週に`config/manual-events.json`で手動登録した3指標（いずれも★★）を、翌月以降は自動で拾うために追加した担当ソース。12/1分は手動登録と重複しないよう、各scheduleには含めていない。

| ソース | 発表時刻 | 日程の決め方 | 年1回の更新作業 |
|---|---|---|---|
| `jp_stat_labour`（総務省統計局・労働力調査） | 08:30 東京 | 公式の公表予定表PDF（`stat.go.jp/data/roudou/pdf/kohyo{西暦下2桁}.pdf`）をGitHub Actions経由で直接確認し、そのまま転記 | 翌年版PDF（2027年版は2026-11-28時点でHTTP 404）が出たら同じ手順で追記する。scheduleは2027-03-30分で終わるため、残量監視WARN（6週前）が2027年2月中旬ごろに出る |
| `us_sp_final_mfg_pmi`（S&P Global・米製造業PMI確報値） | 09:45 ET | 規則「月の第1米営業日」（`scripts/lib/final-mfg-pmi-schedule.js`の`usFinalMfgPmiDraftForMonth`）。2024-01〜2026-11の35ヶ月の実績で35/35一致 | 翌年分を規則で計算して転記する（`node -e "console.log(require('./scripts/lib/final-mfg-pmi-schedule').finalMfgPmiDraftRange(2028,1,12))"`）。scheduleは2027-12-01分で終わる |
| `cn_pmi`（S&P Global・RatingDog(旧財新)中国製造業PMI） | 09:45 北京 | 規則「月の最初の平日（1月は1/1を除く）。中国の祝日に当たれば、5月・10月は前月の最終平日へ前倒し、それ以外は自動で決めない（null）」（`cnRatingDogMfgPmiDraftForMonth`）。祝日は`config/cn-public-holidays.json` | 毎年11月上旬に出る国务院办公厅『关于{翌年}年部分节假日安排的通知』（gov.cn）を確認し、`config/cn-public-holidays.json`へ翌年分を追記してから規則で計算・転記する。nullになった月は自動で決めず、外部カレンダー等で実際の日付を確認して手動で登録する |

**どちらのPMIも一次情報源に直接アクセスできない**（`pmi.spglobal.com`はrobots.txt自体がHTTP 403、UA偽装は行わない）。そのためフラッシュPMIと同じく「過去実績で検証した規則→転記→実際の発表で答え合わせ」の運用とする。過去実績（35ヶ月×2系列）は`test/final-mfg-pmi-schedule.test.js`に残してあり、schedule配列と規則の計算結果がずれていればこのテストが失敗する。

**中国PMIの既知の限界**:
1. 祝日が重なった月のうち、元旦・春节・端午节は過去の実績が前倒し（2025-12-31）・後ろ倒し（2025-06-03）・祝日中でもそのまま（2025-02-03）とばらばらだったため、規則では決めない。2027年はこの種の月が無い（元旦休暇は1/1〜1/3で、1/4[月]は平日）
2. 2026年3月は規則の3/2に対して実際は3/4で、理由が分からない。2027年3月分（3/1）のnoteに注意書きを残した
3. 非製造業（サービス業）PMIは未対応。`中国PMI`の定例チェック（`config/importance-rules.json`の`recurring_checks`）は`schedule_source_id: "cn_pmi"`方式に切り替えたため、以前のような恒常WARNは出なくなった

### 2027年日程の更新（2026-12-17、しょうさん依頼）

しょうさんが2026-12-17に各公式ページをブラウザで直接確認した日付・時刻だけで登録した（書かれていない時刻は推測で補っていない）。

- **EIA（`us_eia_petroleum`）**: 2026-12-30〜2027-12-29の毎週1件、計53件。通常は水曜10:30 ET、例外は「Holiday Release Schedule」表の行だけ（木曜12:00へずれる6件: 1/21・2/18・6/3・7/8・9/9・10/14）。ずれる週は木曜の1件だけを入れ、同じ週の水曜は入れない。2026年末は同表に例外行が無く、WPSRページも祝日の告知が無いため12/30・1/6は通常の水曜10:30（`confirmed_note`参照）。**12/26（土）の配信前監査で、EIAの告知が出ていないかを再確認する**
- **米小売売上高・速報（`us_census_retail_sales`）**: 2027-01-15（2026年12月分）〜2027-12-15（2027年11月分）の12件。2027年12月分は「To be announced at a later date」のため未登録（公表後に追記）
- **RBA（`au_rba`）**: 公式カレンダー（`https://www.rba.gov.au/schedules-events/calendar/`）の2027年分。政策金利14:30・会見15:30 各8件、SMP 14:30 4件、議事要旨11:30 8件。**議事要旨は「会合2週間後」の規則で計算しない**（12月分は会合12/14の15日後の12/29。規則だと12/28になり誤る）。2027年分以降は公式カレンダーの日付を使う
- **FOMC（`us_frb_policy_rate`）**: FRB 2026-11-12の改定で、2027年10/26-27は政策決定をしない「Monetary Policy Strategy Meeting」、12月会合は11/16-17*へ移った。2027年の決定会合は7回。10月の戦略会合からは政策金利・会見・議事要旨とも作らない。11/17の会見（14:30 ET）と12/8の議事要旨（決定日の3週間後）は運用規則による登録で、各エントリのnoteにそう書いてある。抽出処理`scripts/checkers/extractors/frb-policy-rate.js`も、会合欄に「Monetary Policy Strategy Meeting」がある会合からは何も出さない
- **ECBの総裁・専務理事の交代**: `config/officials.json`に`until`（在任の最終日）を追加し、`since`／`until`をイベントの現地日付で判定する（`scripts/lib/naming.js`の`isInOffice`）。ラガルド総裁〜2027-02-07→エルナンデスデコス総裁2027-02-08〜、シュナーベル専務理事〜2027-01-03→ブーン専務理事2027-01-04〜、レーン専務理事〜2027-05-31→ブルネルマイヤー専務理事2027-06-01〜（EU理事会2026-12-16の発表）。新任3人のカタカナ表記は暫定。**今後の人事交代も、前任に`until`、後任に`since`を入れて両方の行を残す**（同じ国の総裁の在任期間が重ならないことを`test/officials-tenure.test.js`が検査する）

### 2027年日程の追加（税関・NZ GDP・ユーロ圏HICP速報、2026-12-17、しょうさん依頼）

残量監視WARNが出ていた4ソースの公式ページを、作業用ブランチ限定の一時ワークフロー（GitHub Actions実ネットワーク、プロジェクト既定のUA）で取得して確認した。

- **日本・貿易統計（`jp_customs_trade`）**: 税関の公表予定（calend.htm）の「月分」列（速報、8:50）から、2027年1月分〜3月分の3件（2/17・3/17・4/21）を追加。表は2027年3月分までで、4月分以降は公表後に追記する
- **NZ・GDP（`nz_stats_gdp`）**: Stats NZのcalendar-export（ICS）から、2026年12月期（2027-03-18）と2027年3月期（2027-06-17）、いずれも現地10:45を追加。calendar-exportは現在301リダイレクトで末尾スラッシュ付きURLへ移り、month/yearの指定にかかわらず同じ先々の予定一覧を返す。6月期・9月期は公表後に追記する
- **ユーロ圏HICP速報（`eurostat_hicp`）**: ECB statscal（sthicp.en.html）の「Euro area seasonally adjusted HICP flash estimate」行の日付から、2027年1月分〜11月分の11件を追加（2026年8月分以降と同じ経路、中程度の確度）。この経路で登録した2026年9月〜12月の4件は、各週の月曜のFF事後突合で、ユーロ圏CPIについて「同じ日に台帳の対応イベントが無い」という指摘が出ておらず、発表日が食い違っていた形跡は無い（一致の明細は残っていないため、直接の確認ではない）。時刻はECBページの15:00ではなく、Eurostat速報の11:00 CET/CESTのまま。Eurostat自身のrelease calendarとICS購読URLはJavaScriptで組み立てられ、静的には取得できなかった
- **中国（`cn_nbs_data`）は未登録のまま**: 国家統計局の2027年版の発表日程表は2026-12-17時点で未公表（2026年版は2025-12-24公表）。1/18週の中国統計（12月分の月次統計と第4四半期GDP）に必要なので、**12/26の配信前監査のころに再確認し、1/16（土）の生成より前に登録する**

### ECB議事要旨（Accounts）の登録（2026-12-19、12/21週の土曜監査で発見）

- ECBのAccounts（`ecb_policy_rate` の minutes_summary、★★★）は、会合ごとにECBが次回の公表日を告知する運用で、規則では計算できない。公式のAccounts一覧ページ（https://www.ecb.europa.eu/press/accounts/html/index.en.html）の「Next release」で確認して、1件ずつ登録する
- 2026-08-27分（7月会合分）を最後に登録が止まっていた。このソースは政策金利の日程が2028年まであるため、残量監視WARNが出ず、9月会合分・10月会合分は台帳に載らないまま過ぎていた
- 12月会合（12/16-17）分は「Next release: 21 January 2027」を確認して登録した（時刻はページに無いため時刻なし）
- **ECBの会合のあと（次は2/4会合）、一覧ページの「Next release」を確認して次のAccountsを登録すること**

### ECBのcountry="EU"採用について（task #19・2026-08-15）

`official-sources.json`のcountryフィールドは他ソースでは全てISO国コード（US/JP/GB/AU/CA/NZ/CH/CN）だが、ECB（ユーロ圏）は単一国に対応しないため`"EU"`とした。影響範囲を確認済み: `scripts/lib/naming.js`のpolicyRateName()等はbankAbbr（"ECB"）を直接受け取る設計でcountry値に依存しない。`resolveCandidateEvent`のruleGenerated分岐（SPEC §4.2の規則生成命名kind向け）を使うためevent-names.json辞書照合（country+kindキー）も経由しない。よって"EU"という非ISOコードによる実害は無いと判断した。`scripts/phase0/phase0.mjs`のCOUNTRY_JA_TO_CODEマップで「ユーロ圏」→「EU」の対応が既に前例としてあり整合的。

### 残量監視WARNの2つの原因パターン（task #49、しょうさん指示の切り分け、2026-08-15）

8/17週のフルパイプライン実ネットワーク検証で残量監視WARNが8件発生し、しょうさんの指示で
「configの日程追加で解消するもの」と「恒久的に解消しない構造的ブロッカー由来のもの」に
切り分けた。結果、原因は2パターンに分かれることが分かった：

**パターンA: しきい値ミスマッチ（config自体は十分。日程データ不足ではない）**

`checkResidualMonitoring`の既定`residual_monitor_weeks`（4週）は、月次・週次カデンスの
発表元を想定した値であり、**会合間隔・発表間隔がそれより長い発表元では、日程データが
将来まで正しく確定していても、対象週がたまたま「前回発表の直後」に当たると必ず
（誤って）WARNが出る**。これは日程データの欠落ではなく、しきい値が発表元の実際の頻度に
対して短すぎることが原因。該当ソースの`residual_monitor_weeks`を、既存scheduleの最大間隔
（週）以上に引き上げることで解消する（新しい日程の取得・ライブ検証は不要）。

2026-08-15時点で対応済み:

| ソース | 会合/発表間隔の最大値 | 引き上げ後の値 |
|---|---|---|
| `jp_boj` | 54日（約7.7週） | 9週 |
| `boe_policy_rate` | 49日（7.0週） | 8週 |
| `eurostat_gdp` | 78日（約11.1週、予備速報→統合速報ペア間の間隔） | 13週 |

2026-10-10追加対応（10/12週の残量監視WARN5件、しょうさん指摘）: 下記4ソースも同種のしきい値ミスマッチと判明:

| ソース | 会合/発表間隔の最大値 | 引き上げ後の値 |
|---|---|---|
| `jp_esri_gdp` | 71日（約10.1週、2次速報→次四半期1次速報の間隔） | 11週 |
| `nz_stats_cpi` | 93日（約13.3週、四半期リリースの間隔） | 14週 |
| `nz_stats_gdp` | 91日（13週、四半期リリースの間隔） | 14週 |
| `cn_nbs_data` | 56日（8週、1-2月統合分特有の空白） | 9週 |

`jp_esri_gdp`は特に注意が必要な事例だった: scheduleは2027-03-09まで確定済みデータが揃っており、真の日程切れではなく純粋なしきい値ミスマッチ（既定4週が四半期ペア間の約10週の空白に対して短すぎた）だった。5件のWARNを機械的に「全て日程を補充すべきもの」と扱わず、各ソースの既存schedule末尾が実際の既知日程の限界なのか、単に次回発表までの正常な空白なのかを個別に確認する必要がある。

**パターンB: 構造的ブロッカー（直接取得は不可。ただしWebSearch等で個別に日程を確認・補充できる場合がある）**

以下は発表元の公式ページへの直接アクセス（自動取得）が構造的にブロックされている
（いずれも既存の実測[task #41ライブ検証等]で確認済み）。ただし「直接アクセス不可」は
「日程が一切分からない」ことを意味しない。ISM/RBNZと同様、発表の都度ニュース報道や
発表元自身の告知文（methods update等）をWebSearchで探せば、個別に日程を確認・config
へ追記できることが2026-10-10のWARN対応で判明した（下記3ソース）。放置すると
`schedule[]`が尽きて残量監視WARNが出続けるため、WARNが出た時点でWebSearch確認を
行うこと（ISM/RBNZのような先行一括公表ページが無いため、年1回ではなく発表の都度
個別確認が必要な点が異なる）。

| ソース | 2026-08-15時点の最終確定日 | ブロッカーの内容 | 2026-10-10時点の状態 |
|---|---|---|---|
| `nz_stats_cpi` | 2026-07-21 | Stats NZ release-calendar/がSPA構造（JavaScript動的読み込み）で取得不可 | WebSearchで2026年9月期分（2026-10-22）を確認・追加済み。12月期分は未発表のため未確認 |
| `nz_stats_gdp` | 2026-06-18 | 同上 | WebSearchで2026年6月期分（2026-09-17、既に過去）を確認・追加済み。9月期分（12月発表見込み）は未発表のため未確認 |
| `cn_nbs_data` | 2026-07-16 | 国家統計局トップページは到達可能（HTTP 200・robots許可）だが年次文書一覧のみで実スケジュール本文が無い | WebSearchで2025-12-24公表済みの2026年発表日程表の内容（8〜11月分4回）を確認・追加済み |
| `eu_flash_pmi` | 2026-07-24 | S&P Global press-release-hubのrobots.txt自体がHTTP 403（インフラ側ブロック）。UA偽装による回避は方針上不採用 | 未対応（規則生成＋年1回手動確認方式[本文中段参照]のまま） |
| `gb_flash_pmi` | 2026-07-24 | 同上（S&P Global） | 同上 |

NZ Stats・中国NBSはISM/RBNZと異なり先行一括公表ページ自体に到達できないため、
「次の発表が近づいてから初めてニュース等で日程が分かる」という制約が残る。そのため
WebSearchで確認できるのは基本的に「直近1件先」までで、ISM/RBNZのような年1回で
翌年分を一括確定する運用には今のところできない（発表の都度、WARNが出たタイミングで
個別に確認する運用とする）。EU/GBフラッシュPMIはS&P Globalが発表後も報道自体を
追いにくいため、引き続き規則生成＋年1回手動確認（12月の穴は別途11月中に確認）の
運用を維持する。

## 「登録済みソースの取りこぼし」の2つの故障パターン（task #50/51、しょうさん指摘・2026-08-15）

Manus生成レポートとの突合で、登録済み（statusがactive/draft_scheduleの）ソースなのに特定のkindだけ発表が欠落する事故が繰り返し発生した（CA CPI・AU雇用統計・GB雇用統計/小売売上高・CA小売売上高・AU小売売上高）。原因を突き詰めると2つの異なるパターンに分かれる:

**パターン1: 単純な未マッピング（同一データ内に既に存在していた）**

ソースが取得している生データ（年次PDF・weekly_scrape対象ページ）自体には該当kindのデータが最初から含まれていたが、`kinds[]`配列・`event-names.json`の辞書エントリが漏れていたために分類・表示されなかったケース。修正は「既存fixtureを再確認し、辞書エントリを追加するだけ」で完結し、新規のライブ調査は不要（CA小売売上高がこの典型例）。

**パターン2: 発表元の統計改編への追随漏れ（AU小売売上高で新規発覚）**

パターン1と違い、発表元自体が指標の名称・構造を変更しており、旧名称でmatchしていたコードが新統計を認識できなくなっていたケース。AU小売売上高では、豪州統計局（ABS）が2025-07-31付けで月次「Retail Trade」の単独公表を終了し「Monthly Household Spending Indicator」（MHSI）へ統合した（Retail Trade Replacement Program）。これは抽出コードのバグではなく、**発表元側の制度変更に config が追随できていなかった**ことが原因。同じ轍を踏む可能性がある例: 各国統計局の指数改定・基準年変更（例: jp_stat_cpiの2025年基準改定が2027年2月分から予定されている。同ソースnotes参照）、指標の統合・分割・名称変更全般。

**再発防止策（task #50一括監査で試験導入）**: 登録済み全ソースについて「発表元が公表している全リリース種別」と「configで実際にマッピング済みのkinds[]」の差分を年1回棚卸しする。手順は既存のISM/RBNZ手動照合（本文上記）と同様の「人間が公式ページを一次確認する」枠組みを流用できる:

1. 各ソースのaccess.targetsの取得先ページ（またはその上位インデックスページ）を開き、そのソースが実際に公表している統計の一覧を確認する
2. `kinds[]`に含まれないが★★以上に相当しそうな項目が無いか確認する
3. 見つかった場合は、まず該当ソースの既存fixture（`test/fixtures/official-sources/{id}/`）に該当データが既に含まれていないか確認する（含まれていればパターン1、含まれていなければ発表元側の変更＝パターン2の可能性を疑い、WebSearchで名称変更・統合の有無を確認する）
4. `config/official-sources.json`のkinds[]・`config/event-names.json`のエントリを追加し、回帰テストを追加する

**初回実施記録（task #50、2026-08-15）**: 全31ソースを棚卸しし、上記の再発事例（GB雇用統計・GB小売売上高・CA小売売上高・AU小売売上高）を発見・修正した。加えて中国CPI（NBS）が未追跡と判明したが、こちらは「既存データ内の未マッピング」ではなく別日程の別リリースであり本監査の対象外の新規調査事項として別途記録した（`config/expected-coverage.json`の`_pending_not_yet_added`参照）。

**次回実施目安**: 年1回（次回目安2027年8月頃）、または新規ソース追加時・Manus等の外部レポートとの突合で新たな欠落が見つかった時。

## 公表リリース差分監査（catalog_audit_excluded_release_ids）の年次見直し（task #93フォローアップ、2026-09-05）

`checkFredCatalogAudit`（`scripts/checkers/harness.mjs`）は、BLS（source_id=22）・BEA（source_id=18）が実際に公表している全リリースと`official-sources.json`に登録済みのkindsとの差分を検出し、未登録のリリースをWARN化する仕組み（task #93、Manus突合廃止に伴う欠落検知強化3点のひとつ）。2026-09-05の本番初回runで、州別・郡別・産業別の細分化統計・低頻度学術系列など39件が一括でノイズWARN化されたため、`config/official-sources.json`のus_bls_fred.fred.catalog_audit_excluded_release_idsへ除外リストとして登録した（各IDの除外理由はconfig内のnoteに個別記載）。

除外は「現時点でEA週次レポートの対象外」という判断であり、将来的に発表元の統計改編・再編でこの判断が変わる可能性がある（本ドキュメント上部「発表元の統計改編への追随漏れ」パターンと同種のリスク）。年1回、以下を確認すること:

1. `catalog_audit_excluded_release_ids`に登録されている各release_idについて、FRED（`https://api.stlouisfed.org/fred/release?release_id={id}`）で名称・公表内容が除外時の判断根拠（configのnote記載）から変化していないか確認する
2. 変化があれば（例: 州別統計だったものが全国統計へ再編された、既存トラッキング統計との重複が解消された等）、除外リストから外し、`kinds[]`・`event-names.json`側の対応を検討する
3. 変化が無ければ何もしない（除外を維持）

**次回実施目安**: 2027年9月頃（初回運用から1年後）、または新規に大量の除外対象が発生した時。

## config更新時のチェックリスト（Claude Code向け）

1. 該当ソースの最新年次スケジュールPDF/ページを取得
2. `config/official-sources.json` の当該ソースエントリを更新（既存の過去日程は履歴として残すか削除するかは容量次第で判断）
3. `npm test` で既存テストに影響がないことを確認
4. コミットメッセージに更新元URLと公表日を明記
5. 新しい国コードを追加した場合は、国×通貨・国×日本語名の対応辞書2箇所（`scripts/lib/build-ledger.js`のCURRENCY_BY_COUNTRY、`scripts/render/ledger-to-week-input.js`のCOUNTRY_JA_BY_ISO）の両方に追加する。`test/validate-country-currency-coverage.test.js`（`scripts/lib/validate-country-currency-coverage.js`）が両dictへの登録漏れをCIで検出する（task #54再発防止ゲート）。**`config/country-currency-map.json.unused`は実体ではない**（どのコードからも読み込まれていない削除予定の旧資料。task #56参照）ため編集しても無意味
