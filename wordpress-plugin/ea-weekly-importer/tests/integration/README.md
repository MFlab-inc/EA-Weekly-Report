# 結合テスト（実際の WordPress ＋ WP Fastest Cache）

開発中は、作業用ブランチだけで動く一時の GitHub Actions ワークフローで実行しました（PRには含めていません）。
同じことを手元や別の CI で行う手順です。本番サイトには一切アクセスしません。

1. MySQL 8 を用意し、wp-cli で WordPress（最新版・日本語）を入れる
   - `wp core download --locale=ja` → `wp config create` → `wp core install --url=http://127.0.0.1:8080 ...`
   - `wp rewrite structure '/%postname%/'`
2. 週報の実ファイルを `/tmp/eawi-fixtures/` に置く（raw.githubusercontent.com の main から）
   - `output/ea-weekly-{20261102,20261109,20261116,20261123,20261130,20261207}.html`
   - `data/ledger/2026-11-23.json` を `ledger-2026-11-23.json` として（S7 の HOLD の差し替えに使う）
3. `mu-test-env.php` を `wp-content/mu-plugins/` へ、`router.php` を WordPress の直下へ置き、`wp eval-file setup.php`
4. `wp plugin install wp-fastest-cache --activate`、`wp option update WpFastestCache '{"wpFastestCacheStatus":"on"}'`
5. このプラグイン（tests を除く）を `wp-content/plugins/ea-weekly-importer/` へ置いて有効化し、`wp rewrite flush`
6. `php -S 127.0.0.1:8080 -t <WordPress> <WordPress>/router.php` を起動し、`/report/202611/` を2回開いてキャッシュを作る
7. `wp eval-file integration-test.php --user=admin` → 最後に `ALL PASSED (件数)` と出れば成功

2026-12-05 の実行結果（1.0.1）: WordPress 7.1.5・PHP 8.3・WP Fastest Cache 1.5.5 で ALL PASSED (60)。プラグインのPHPの警告・注意は0件。
