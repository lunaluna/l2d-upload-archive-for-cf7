<?php
/**
 * 添付ファイルの保存.
 *
 * Contact Form 7 の一時フォルダにあるファイルを, 専用フォルダ uploads/l2d-cf7-uploads/YYYY/MM/ に
 * ランダムな名前でコピーし, メディアに登録する. 専用フォルダには, 直接のアクセスを禁止する
 * .htaccess と, 一覧を見せないための空の index.php を置く.
 *
 * このファイルの関数は, Contact Form 7 にも Flamingo にも依存しない.
 * 保存の前に, admin.php の直接のアクセスのチェックの結果を見る.
 * いつ保存するか(送信の状態など)は submission.php が決める.
 *
 * @package L2D_Upload_Archive_For_CF7
 */

defined( 'ABSPATH' ) || exit;

/**
 * ランダムなファイル名の, 拡張子を除いた文字数.
 *
 * 小文字の英字と数字(36 種類)の 20 文字なので, 推測で当てられる見込みは無い.
 * .htaccess が効かない環境(nginx など)でも, URL を知らなければファイルを取れないようにするため.
 */
const L2DUACF7_RANDOM_NAME_LENGTH = 20;

/**
 * 専用フォルダに置く .htaccess の中身.
 *
 * Contact Form 7 の一時フォルダ(includes/file.php の wpcf7_init_uploads())と同じ書き方で,
 * Apache 2.4 以降と 2.2 の両方で, フォルダの中のファイルへの直接のアクセスを禁止する.
 * 1 行目のコメントは, 置いたファイルがこのプラグインのものかを見分けるのに使う.
 */
const L2DUACF7_HTACCESS = <<<'HTACCESS'
# L2D Upload Archive for CF7
# Apache 2.4+
<IfModule authz_core_module>
    Require all denied
</IfModule>

# Apache 2.2
<IfModule !authz_core_module>
    Deny from all
</IfModule>

HTACCESS;

/**
 * 専用フォルダの絶対パスを返す.
 *
 * 末尾にスラッシュは付けない. wp_upload_dir() の第 2 引数を false にして,
 * 年月のフォルダを作らせない(このプラグインは自分で年月のフォルダを作る).
 *
 * @return string 専用フォルダの絶対パス. アップロードのフォルダが使えないときは空文字.
 */
function l2duacf7_get_base_dir() {
	$uploads = wp_upload_dir( null, false );

	if ( ! empty( $uploads['error'] ) ) {
		return '';
	}

	return untrailingslashit( $uploads['basedir'] ) . '/' . L2DUACF7_DIR_NAME;
}

/**
 * アップロードのフォルダからの相対パスが, 専用フォルダの中かを返す.
 *
 * _wp_attached_file の値(例: l2d-cf7-uploads/2026/11/abc.jpg)を渡す.
 *
 * @param string $relative_path アップロードのフォルダからの相対パス.
 * @return bool 専用フォルダの中なら true.
 */
function l2duacf7_is_own_relative_path( $relative_path ) {
	return str_starts_with( (string) $relative_path, L2DUACF7_DIR_NAME . '/' );
}

/**
 * メディアが, このプラグインで保存したものかを返す.
 *
 * 独自の postmeta は足さず, コアが持つ _wp_attached_file が専用フォルダの中かで見分ける.
 * EXIF の回転や HEIC の変換で本体のファイルが差し替わっても, 同じフォルダの中に作られるので,
 * この判定は変わらない.
 *
 * @param int $attachment_id メディアの ID.
 * @return bool このプラグインのメディアなら true.
 */
function l2duacf7_is_own_attachment( $attachment_id ) {
	$attachment_id = (int) $attachment_id;

	if ( $attachment_id <= 0 || 'attachment' !== get_post_type( $attachment_id ) ) {
		return false;
	}

	return l2duacf7_is_own_relative_path( get_post_meta( $attachment_id, '_wp_attached_file', true ) );
}

/**
 * このプラグインのメディアのファイルを取り出す URL を返す.
 *
 * ファイルは直接のアクセスを禁止したフォルダにあるので, PHP(admin-post.php)を通して渡す
 * (配信は delivery.php). URL は次の形になる.
 *
 *     /wp-admin/admin-post.php?action=l2duacf7_file&id=123&f=2026/11/abc.jpg
 *
 * f には, 専用フォルダからの相対パスを入れ, 必ず最後に置く. コアの image_downsize() は,
 * wp_basename( URL )(最後の / より後ろ)をサイズ別のファイル名に置き換えて URL を作るので,
 * 最後の / の後ろがファイル名になっていれば, サイズ別の URL も正しく作れる.
 * f にファイル名だけを入れると, 最後の / が wp-admin/ のものになり, URL が壊れる
 * (WordPress 7.1 の media.php の image_downsize() と formatting.php の wp_basename() で確認).
 *
 * 値は英数字・ハイフン・ドット・スラッシュだけなので, エンコードしない.
 *
 * @param int    $attachment_id メディアの ID.
 * @param string $filename      ファイル名(サイズ別の画像など). 空なら本体のファイル.
 * @return string URL. このプラグインのメディアでなければ空文字.
 */
function l2duacf7_get_file_url( $attachment_id, $filename = '' ) {
	$relative = (string) get_post_meta( (int) $attachment_id, '_wp_attached_file', true );

	if ( ! l2duacf7_is_own_relative_path( $relative ) ) {
		return '';
	}

	// 専用フォルダからの相対パスにする. 例えば 2026/11/abc.jpg のような形.
	$inner = substr( $relative, strlen( L2DUACF7_DIR_NAME ) + 1 );
	$dir   = dirname( $inner );
	$name  = '' !== $filename ? wp_basename( $filename ) : wp_basename( $inner );

	return add_query_arg(
		array(
			'action' => 'l2duacf7_file',
			'id'     => (int) $attachment_id,
			'f'      => ( '.' === $dir ? '' : $dir . '/' ) . $name,
		),
		admin_url( 'admin-post.php' )
	);
}

/**
 * このプラグインのメディアの, 指定したサイズの画像の URL を返す.
 *
 * コアの image_downsize() を通さず, メタデータから直接作る. 管理画面のサムネイルの表示で使う.
 * 指定したサイズが無い(小さい画像で作られなかった・画像でない)ときは, 本体の URL を返す.
 *
 * @param int    $attachment_id メディアの ID.
 * @param string $size          サイズ名.
 * @return array{url: string, width: int, height: int}|null 画像の URL と大きさ. 画像でなければ null.
 */
function l2duacf7_get_image_src( $attachment_id, $size = 'thumbnail' ) {
	$meta = wp_get_attachment_metadata( (int) $attachment_id );

	if ( ! is_array( $meta ) || empty( $meta['width'] ) ) {
		return null;
	}

	if ( ! empty( $meta['sizes'][ $size ]['file'] ) ) {
		return array(
			'url'    => l2duacf7_get_file_url( $attachment_id, $meta['sizes'][ $size ]['file'] ),
			'width'  => (int) $meta['sizes'][ $size ]['width'],
			'height' => (int) $meta['sizes'][ $size ]['height'],
		);
	}

	return array(
		'url'    => l2duacf7_get_file_url( $attachment_id ),
		'width'  => (int) $meta['width'],
		'height' => (int) $meta['height'],
	);
}

/**
 * URL が, このプラグインのファイルを取り出す URL なら, メディアの ID を返す.
 *
 * 関数 l2duacf7_get_file_url() で作った URL かを, admin-post.php の URL で始まるかと,
 * action の値で見分ける. ID は, このプラグインのメディアかも確かめる.
 *
 * @param mixed $url 調べる値.
 * @return int メディアの ID. このプラグインの URL でなければ 0.
 */
function l2duacf7_parse_file_url( $url ) {
	if ( ! is_string( $url ) || ! str_starts_with( $url, admin_url( 'admin-post.php' ) . '?' ) ) {
		return 0;
	}

	$query = array();
	wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

	if ( empty( $query['action'] ) || 'l2duacf7_file' !== $query['action'] || empty( $query['id'] ) ) {
		return 0;
	}

	$attachment_id = absint( $query['id'] );

	return l2duacf7_is_own_attachment( $attachment_id ) ? $attachment_id : 0;
}

/**
 * ランダムなファイル名を作る.
 *
 * 大文字を混ぜないのは, 大文字と小文字を区別しないファイルシステムでも, 名前が重ならないようにするため.
 *
 * @param string $ext 拡張子(ドットなし).
 * @return string ランダムな名前 + '.' + 小文字の拡張子.
 */
function l2duacf7_random_filename( $ext ) {
	$name = strtolower( wp_generate_password( L2DUACF7_RANDOM_NAME_LENGTH, false ) );

	return $name . '.' . strtolower( $ext );
}

/**
 * 専用フォルダに, 直接のアクセスを禁止するファイルを置く.
 *
 * - .htaccess: 無いとき, または 1 行目がこのプラグインのものでないときに書く.
 * - index.php: 無いときだけ, 空のファイルを書く. フォルダの一覧を見せないため.
 *
 * WP_Filesystem ではなく file_put_contents() を使う. 保存はフロント側のフォームの送信中に動くので,
 * FTP の認証情報を求める WP_Filesystem の方式だと書けないことがあるため
 * (コアの _wp_handle_upload() も, アップロードのフォルダへは直接書いている).
 *
 * @param string $base_dir 専用フォルダの絶対パス.
 * @return bool .htaccess と index.php がそろっていれば true.
 */
function l2duacf7_write_protection_files( $base_dir ) {
	$htaccess = $base_dir . '/.htaccess';
	$index    = $base_dir . '/index.php';

	$first_line = '';
	if ( is_readable( $htaccess ) ) {
		$lines      = (array) file( $htaccess, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
		$first_line = (string) reset( $lines );
	}

	if ( strtok( L2DUACF7_HTACCESS, "\n" ) !== $first_line ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- 上の docblock のとおり.
		file_put_contents( $htaccess, L2DUACF7_HTACCESS );
	}

	if ( ! file_exists( $index ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- 上の docblock のとおり.
		file_put_contents( $index, "<?php\n// Silence is golden.\n" );
	}

	return is_file( $htaccess ) && is_file( $index );
}

/**
 * 直接のアクセスを防げていると確かめられたときだけ保存するかを返す.
 *
 * @return bool true なら, 「確かめられない」ときも保存しない.
 */
function l2duacf7_require_protection() {
	/**
	 * 直接のアクセスのチェックで「防げている」と確かめられたときだけ, 添付ファイルを保存するかを絞り込む.
	 *
	 * 既定は false(「確かめられない」ときも保存する). true にすると, Basic 認証のかかったサイトや,
	 * サイト自身への HTTP が通らないサーバーでは保存されなくなる.
	 *
	 * @param bool $require true なら, 防げていると確かめられたときだけ保存する.
	 */
	return (bool) apply_filters( 'l2duacf7_require_protection', false );
}

/**
 * 保存先のフォルダ(専用フォルダ/YYYY/MM)を用意して, 絶対パスを返す.
 *
 * 専用フォルダの直下に, 直接のアクセスを禁止するファイルも置く.
 * 直接のアクセスのチェックで「取得できてしまう」と分かっているときは, WP_Error を返す.
 * 年月は, サイトのタイムゾーンの今の日付で決める(コアの wp_upload_dir() と同じ考え方).
 *
 * @return string|WP_Error 保存先のフォルダの絶対パス. 用意できないときは WP_Error.
 */
function l2duacf7_prepare_target_dir() {
	$base_dir = l2duacf7_get_base_dir();

	if ( '' === $base_dir ) {
		return new WP_Error( 'l2duacf7_no_uploads', 'アップロードのフォルダを使えません.' );
	}

	$target_dir = $base_dir . '/' . wp_date( 'Y/m' );

	if ( ! wp_mkdir_p( $target_dir ) ) {
		return new WP_Error( 'l2duacf7_mkdir', 'フォルダを作れません: ' . $target_dir );
	}

	// 直接のアクセスを禁止できないまま保存すると, 公開の場所に置くことになる. 置けなければ保存しない.
	if ( ! l2duacf7_write_protection_files( $base_dir ) ) {
		return new WP_Error( 'l2duacf7_protection', '.htaccess か index.php を置けません: ' . $base_dir );
	}

	// .htaccess を置いても, Web サーバーが読まなければ(nginx など)直接取得できてしまう.
	// 実際に取得できてしまうと分かっているときは, 保存しない(admin.php の直接のアクセスのチェック).
	// 結果は 1 日保存してあるので, HTTP のリクエストが出るのは, 保存した結果が無いときだけ.
	// 「確かめられない」(Basic 認証・通信の失敗など)のときは, 既定では保存する. 止めると, ループバックが
	// 通らないサーバーでは一切保存されなくなるため(2026-12-01 ユーザーの判断). その代わり, 管理画面で常に
	// 警告を出す(admin.php). フィルター l2duacf7_require_protection を true にしたサイトでは,
	// 「防げている」と確かめられたときだけ保存する(2026-12-01 の再レビューの指摘 2 への対応).
	$check = l2duacf7_get_protection_status();
	if ( 'exposed' === $check['status'] ) {
		return new WP_Error( 'l2duacf7_exposed', '専用フォルダに URL で直接アクセスできるので, 保存しません. Web サーバーの設定で拒否してください: ' . $base_dir );
	}

	if ( 'protected' !== $check['status'] && l2duacf7_require_protection() ) {
		return new WP_Error( 'l2duacf7_unverified', '専用フォルダへの直接のアクセスを防げているか確かめられないので, 保存しません(l2duacf7_require_protection が true): ' . $base_dir );
	}

	return $target_dir;
}

/**
 * メディアのメタデータを作るときに, 作る画像のサイズを絞る.
 *
 * フィルター intermediate_image_sizes_advanced に, l2duacf7_store_file() の中だけで付ける.
 * 管理画面で見るためのサムネイル以外は要らないので, ファイルの数を減らす.
 *
 * @param array $sizes 作る予定の画像のサイズ. キーがサイズ名.
 * @return array 絞ったあとのサイズ.
 */
function l2duacf7_filter_image_sizes( $sizes ) {
	/**
	 * このプラグインのメディアで作る画像のサイズ名を絞り込む.
	 *
	 * @param string[] $size_names サイズ名. 既定は thumbnail と medium.
	 */
	$keep = (array) apply_filters( 'l2duacf7_image_sizes', array( 'thumbnail', 'medium' ) );

	return array_intersect_key( (array) $sizes, array_flip( $keep ) );
}

/**
 * 1 つのファイルを専用フォルダにコピーし, メディアに登録する.
 *
 * 処理の流れ.
 * 1. 拡張子と中身から, ファイルの種類を確かめる(wp_check_filetype_and_ext()).
 *    サイトで許可されていない種類や, 拡張子と中身が合わない画像は保存しない.
 * 2. 専用フォルダ/YYYY/MM/ に, ランダムな名前でコピーする. 一時ファイルは Contact Form 7 が
 *    リクエストの終わりに消すので, 移動ではなくコピーにする.
 * 3. メディアに登録し, メタデータ(サムネイルなど)を作る.
 *
 * メタデータを作るときは, 大きい画像の縮小(big_image_size_threshold)を止める.
 * 縮小すると -scaled の画像が本体になり, 送られてきたファイルが original_image に回るので,
 * 送られてきたままのファイルを本体として残すため. EXIF の回転と HEIC から JPEG への変換は,
 * コアの既定のまま行う(どちらも元のファイルは original_image として残る).
 *
 * @param string $source  コピー元のファイルの絶対パス. ファイル名は, 送信者が付けた名前
 *                        (Contact Form 7 が危険な文字を除いたもの)である前提.
 * @param array  $context {
 *     登録の内容.
 *
 *     @type int    $parent     親の投稿の ID. 既定は 0.
 *     @type string $form_title フォームの名前. メディアの説明に書く.
 *     @type int    $form_id    フォームの ID. メディアの説明に書く.
 *     @type string $original_name 送信者が付けた名前. メディアのタイトルにする. 空ならコピー元のファイル名.
 *                                 WP Multibyte Patch などで一時ファイルの名前が変わっているときに渡す(submission.php).
 * }
 * @return int|WP_Error メディアの ID. 保存できないときは WP_Error.
 */
function l2duacf7_store_file( $source, $context = array() ) {
	$context = wp_parse_args(
		$context,
		array(
			'parent'        => 0,
			'form_title'    => '',
			'form_id'       => 0,
			'original_name' => '',
		)
	);

	if ( ! is_file( $source ) || ! is_readable( $source ) ) {
		return new WP_Error( 'l2duacf7_missing', 'ファイルがありません: ' . $source );
	}

	$source_name = wp_basename( $source );
	// タイトルにする名前. 送信者が付けた名前が分かればそれを使う.
	$original_name = '' !== (string) $context['original_name'] ? wp_basename( (string) $context['original_name'] ) : $source_name;

	// ファイルの種類は, 実際のファイル(コピー元)の名前と中身で確かめる.
	// 拡張子は, 中身から直した値(proper_filename)が返ったときもその拡張子になる.
	$filetype = wp_check_filetype_and_ext( $source, $source_name );
	if ( empty( $filetype['ext'] ) || empty( $filetype['type'] ) ) {
		return new WP_Error( 'l2duacf7_filetype', '保存できない種類のファイルです: ' . $original_name );
	}

	$target_dir = l2duacf7_prepare_target_dir();
	if ( is_wp_error( $target_dir ) ) {
		return $target_dir;
	}

	// ランダムな名前がたまたま既存のファイルと重なったときに備えて, wp_unique_filename() も通す.
	$filename = wp_unique_filename( $target_dir, l2duacf7_random_filename( $filetype['ext'] ) );
	$dest     = $target_dir . '/' . $filename;

	if ( ! @copy( $source, $dest ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 失敗は戻り値で扱う.
		return new WP_Error( 'l2duacf7_copy', 'ファイルをコピーできません: ' . $original_name );
	}

	// パーミッションは, コアの _wp_handle_upload() と同じく, フォルダのものから実行の権限を外した値にする.
	$stat = stat( $target_dir );
	if ( $stat ) {
		chmod( $dest, $stat['mode'] & 0000666 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- 上の _wp_handle_upload() に合わせる.
	}

	$attachment_id = wp_insert_attachment(
		array(
			'post_mime_type' => $filetype['type'],
			'post_title'     => sanitize_text_field( $original_name ),
			'post_content'   => l2duacf7_build_description( $context ),
			'post_status'    => 'inherit',
		),
		$dest,
		(int) $context['parent'],
		true
	);

	if ( is_wp_error( $attachment_id ) ) {
		wp_delete_file( $dest );
		return $attachment_id;
	}

	l2duacf7_generate_metadata( $attachment_id, $dest );

	return $attachment_id;
}

/**
 * メディアのメタデータ(サムネイルなど)を作って保存する.
 *
 * 作る画像のサイズを絞るフィルターと, 大きい画像の縮小を止めるフィルターは,
 * この中だけで付けて, 終わったら外す. ほかのメディアの登録には影響させないため.
 *
 * @param int    $attachment_id メディアの ID.
 * @param string $file          本体のファイルの絶対パス.
 * @return void
 */
function l2duacf7_generate_metadata( $attachment_id, $file ) {
	// フロント側のフォームの送信では, 管理画面用の関数が読み込まれていない.
	if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
		require_once ABSPATH . 'wp-admin/includes/image.php';
	}

	add_filter( 'intermediate_image_sizes_advanced', 'l2duacf7_filter_image_sizes' );
	add_filter( 'big_image_size_threshold', '__return_false' );

	$metadata = wp_generate_attachment_metadata( $attachment_id, $file );

	remove_filter( 'intermediate_image_sizes_advanced', 'l2duacf7_filter_image_sizes' );
	remove_filter( 'big_image_size_threshold', '__return_false' );

	wp_update_attachment_metadata( $attachment_id, $metadata );
}

/**
 * メディアの説明に書く文を作る.
 *
 * Flamingo が無いときでも, どのフォームからいつ送られたかが分かるようにする.
 * 日時は, 管理画面(設定 > 一般)の日付と時刻の形式で書く.
 *
 * @param array $context l2duacf7_store_file() の $context.
 * @return string 説明の文.
 */
function l2duacf7_build_description( $context ) {
	$lines = array();

	if ( '' !== (string) $context['form_title'] || (int) $context['form_id'] > 0 ) {
		$lines[] = sprintf(
			/* translators: 1: フォームの名前, 2: フォームの ID. */
			__( 'フォーム: %1$s(ID: %2$d)', 'l2d-upload-archive-for-cf7' ),
			(string) $context['form_title'],
			(int) $context['form_id']
		);
	}

	$lines[] = sprintf(
		/* translators: %s: 送信日時. */
		__( '送信日時: %s', 'l2d-upload-archive-for-cf7' ),
		wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) )
	);

	return implode( "\n", $lines );
}
