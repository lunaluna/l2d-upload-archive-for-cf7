#!/usr/bin/env bash
#
# 配布用の ZIP を作る.
#
# 使い方: プラグインのルートで bash bin/build-zip.sh
#   {スラッグ}.{バージョン}.zip をプラグインのルートに作る. ZIP の中は {スラッグ}/ の下にファイルが入る.
#
# 処理は同梱している l2d-updater の汎用のビルド処理(lib/l2d-updater/bin/build-zip.sh・dist-1.3.1)に任せる.
# 除外するファイルは .distignore に書く. リリースのワークフロー(.github/workflows/release.yml)が呼ぶ
# 再利用ワークフローの build-zip も, このスクリプトを通して同じ .distignore を読む.
#
# 呼び出し先はディレクトリを移動しないので, プラグインのルートで実行すること.

set -euo pipefail

bash lib/l2d-updater/bin/build-zip.sh
