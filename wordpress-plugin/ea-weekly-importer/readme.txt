=== EA週報 取り込み ===
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.1
License: GPL-2.0-or-later

GitHub（MFlab-inc/EA-Weekly-Report）で公開している週報HTMLを、管理画面のボタン操作で月ごとの記事へ取り込みます。

== 説明 ==

* 管理画面「ツール ＞ EA週報を取り込む」（管理者のみ）。
* 取得先は https://raw.githubusercontent.com/MFlab-inc/EA-Weekly-Report/main/ の固定のファイル（data/ledger/YYYY-MM-DD.json と output/ea-weekly-YYYYMMDD.html）だけです。パスワードやトークンは使いません。
* 確認画面で、台帳の判定（PUBLISH_READY のときだけ取り込める）・生成日時・★★★の件数・発表枠（週報HTMLの印字と照合）・処理内容を確かめてから取り込みます。台帳と週報HTMLの内容（イベントID・重要度、各イベントの表示の中の時刻・イベント名、印字された件数）が合わないときは取り込みません。
* 取り込むHTMLは、決まった形のタグ・属性・コメントだけを認めます（script・イベント属性・https 以外のリンク・ショートコードの形・WordPress が解釈するコメント・外部を読み込むCSSなどは拒否）。
* 月号は週の月曜日の月で決まります（11/30週は11月号）。同じ週があればその週だけを差し替え、無ければ新しい週が上の並びを保つ位置（通常は先頭）に区切りごと追加します。ほかの週には触れません。
* 保存は通常の更新です。更新の直前に取り込み前の内容をリビジョンとして残し、残せないとき（リビジョンが無効・保存数の上限が小さいなど）は取り込みません。保存後に、取り込んだ週以外（ほかの週・週と週の間・先頭・末尾）が変わっていれば、取り込み前の内容に戻します。
* WP Fastest Cache があれば、その記事のキャッシュを削除します（wpfc_clear_post_cache_by_id）。

詳しい導入手順・試験手順は、リポジトリの docs/wordpress-importer-guide.md を参照してください。

== 変更履歴 ==

= 1.0.1 =
* 月号を新しく作るときの確認画面に、PHPの警告（Undefined array key "position"）が出ていたのを修正。取り込みの動作は変わりません。

= 1.0.0 =
* 最初の版。
