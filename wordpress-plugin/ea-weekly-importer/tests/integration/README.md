# 結合テスト（実際の WordPress ＋ WP Fastest Cache）

開発中は、作業用ブランチだけで動く一時の GitHub Actions ワークフローで実行しました（PRには含めていません）。
同じことを手元や別の CI で行う手順です。本番サイトには一切アクセスしません。

## 手動の取り込み（integration-test.php）

1. MySQL 8 を用意し、wp-cli で WordPress（最新版・日本語）を入れる
   - `wp core download --locale=ja` → `wp config create` → `wp core install --url=http://127.0.0.1:8080 ...`
   - `wp rewrite structure '/%postname%/'`
2. 週報の実ファイルを `/tmp/eawi-fixtures/` に置く（raw.githubusercontent.com の main から）
   - `output/ea-weekly-{20261102,20261109,20261116,20261123,20261130,20261207,20261214}.html`
   - `data/ledger/2026-11-23.json` と `data/ledger/2026-12-14.json` を `ledger-<週>.json` として（HOLD の差し替えに使う）
3. `mu-test-env.php` を `wp-content/mu-plugins/` へ、`router.php` を WordPress の直下へ置き、`wp eval-file setup.php`
4. `wp plugin install wp-fastest-cache --activate`、`wp option update WpFastestCache '{"wpFastestCacheStatus":"on"}'`
5. このプラグイン（tests を除く）を `wp-content/plugins/ea-weekly-importer/` へ置いて有効化し、`wp rewrite flush`
6. `php -S 127.0.0.1:8080 -t <WordPress> <WordPress>/router.php` を起動し、`/report/202611/` を2回開いてキャッシュを作る
7. `wp eval-file integration-test.php --user=admin` → 最後に `ALL PASSED (件数)` と出れば成功

2026-12-05 の実行結果（1.0.1）: WordPress 7.1.5・PHP 8.3・WP Fastest Cache 1.5.5 で ALL PASSED (60)。プラグインのPHPの警告・注意は0件。

## 自動取り込み（auto-test.php、1.1.0〜）

上の 1〜6 と同じ。ただし、別の新しい WordPress で行う（手動のテストと同じデータベースでは行わない）。
1 で `wp config set DISABLE_WP_CRON true --raw` を加える（ページの表示をきっかけにした予約実行で、テストの順番が崩れないように）。

1. `wp eval-file auto-test.php a --user=admin`（設定・予約・OFF・時間帯・お知らせだけ）
2. `wp cron event run eawi_auto_check`（ログインしたユーザーがいない予約実行。12月号を作る）
3. `wp eval-file auto-test.php b --user=admin`（12月号の作成を確かめ、公開し、時刻を土曜 12/12 に合わせる）
4. `/report/202612/` を2回開いてキャッシュを作り（`wp-content/cache/all/report/202612/index.html` ができる）、
   `wp eval 'wp_clear_scheduled_hook("eawi_auto_check"); wp_schedule_event(time()-5,"hourly","eawi_auto_check");'` の後、
   `curl http://127.0.0.1:8080/wp-cron.php`（本物の wp-cron.php の経路。12/14週を追加し、キャッシュを消す）
5. `wp eval-file auto-test.php c --user=admin`（差し替え・手直し・消された週・古い版・編集中・失敗後の停止・ゴミ箱・同じタイトル・
   複製したサイト・HOLD・権限・ロック・期限の知らせ・平日の作り直しの確認・途中で止まった確認・送れなかったメール・管理画面・削除）

各段階の最後に `ALL PASSED (件数)` と出れば成功。時刻は `eawi_test_now`（日本時間）で指定し、メールは送らずに `eawi_test_mails` に記録する（`mu-test-env.php`）。
