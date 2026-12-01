<?php
/**
 * 保存したファイルの配信と, 権限の無いユーザーからの隠し方.
 *
 * - ファイルは admin-post.php を通して, 権限のあるログイン中のユーザーにだけ渡す.
 * - wp_get_attachment_url() の URL を, 配信の URL に差し替える.
 * - 権限の無いユーザーには, メディアライブラリ・メディアの選択・REST API に出さず,
 *   編集・削除もさせない.
 *
 * 権限は, 既定で「Flamingo の受信メッセージの一覧を見られる人」にしている(l2duacf7_capability()).
 *
 * @package L2D_Upload_Archive_For_CF7
 */

defined( 'ABSPATH' ) || exit;

/**
 * このプラグインのファイルを見るのに要る権限を返す.
 *
 * 既定は, 次のとおり.
 * - Flamingo が有効なら flamingo_edit_inbound_messages(受信メッセージの一覧を見る権限).
 *   Flamingo の map_meta_cap(includes/capabilities.php の flamingo_map_meta_cap())が,
 *   フィルター flamingo_map_meta_cap で決めた本当の権限(既定は edit_users)に置き換える.
 *   サイトの独自プラグインがこのフィルターで編集者にも受信メッセージを開放していれば,
 *   ファイルも同じ人が見られるようになる. 受信メッセージは読めるのに添付ファイルだけ 403,
 *   ということが起きないようにするため(2026-12-01 運用先の kenelephant-custom で,
 *   編集者に publish_pages で開放していることを確かめて変えた).
 * - Flamingo が無効なら edit_users(Flamingo の既定と同じ).
 *   Flamingo が無効なときに flamingo_edit_inbound_messages を使うと, 置き換える処理が無いので,
 *   マルチサイトの特権管理者のほかは誰も持たない権限になってしまうため.
 *
 * @return string 権限の名前.
 */
function l2duacf7_capability() {
	$default = function_exists( 'flamingo_map_meta_cap' ) ? 'flamingo_edit_inbound_messages' : 'edit_users';

	/**
	 * このプラグインのファイルを見るのに要る権限を絞り込む.
	 *
	 * マルチサイトでは edit_users を持つのは特権管理者だけなので, 必要ならここで変える.
	 *
	 * @param string $capability 権限の名前. 既定は Flamingo が有効なら flamingo_edit_inbound_messages,
	 *                           無効なら edit_users.
	 */
	return (string) apply_filters( 'l2duacf7_capability', $default );
}

/**
 * 今のユーザーが, このプラグインのファイルを見られるかを返す.
 *
 * @return bool 見られるなら true.
 */
function l2duacf7_current_user_can_view() {
	return is_user_logged_in() && current_user_can( l2duacf7_capability() );
}

// ---------------------------------------------------------------------------
// 配信.
// ---------------------------------------------------------------------------

/**
 * メディアの, 配信してよいファイルの一覧を返す.
 *
 * 本体・サイズ別の画像・元の画像(original_image)のファイル名を, 専用フォルダからの相対パスにして返す.
 * どれも本体と同じフォルダにある. EXIF の回転や HEIC の変換で本体が差し替わったときは,
 * 送られてきたファイルが original_image に入る(コアの wp_create_image_subsizes()).
 *
 * @param int $attachment_id メディアの ID.
 * @return string[] 専用フォルダからの相対パスの一覧.
 */
function l2duacf7_get_allowed_files( $attachment_id ) {
	$relative = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );

	if ( ! l2duacf7_is_own_relative_path( $relative ) ) {
		return array();
	}

	$inner = substr( $relative, strlen( L2DUACF7_DIR_NAME ) + 1 );
	$dir   = dirname( $inner );
	$names = array( wp_basename( $inner ) );
	$meta  = wp_get_attachment_metadata( $attachment_id );

	if ( is_array( $meta ) ) {
		foreach ( (array) ( $meta['sizes'] ?? array() ) as $size ) {
			if ( ! empty( $size['file'] ) ) {
				$names[] = wp_basename( $size['file'] );
			}
		}

		if ( ! empty( $meta['original_image'] ) ) {
			$names[] = wp_basename( $meta['original_image'] );
		}
	}

	$prefix = '.' === $dir ? '' : $dir . '/';

	return array_values(
		array_unique(
			array_map(
				static function ( $name ) use ( $prefix ) {
					return $prefix . $name;
				},
				$names
			)
		)
	);
}

/**
 * ファイルを取り出すリクエストを調べて, 渡すファイルを決める.
 *
 * 先に権限を確かめ, 権限が無ければ, ファイルがあるかどうかに関係なく 403 にする.
 * ファイルの有無を探られないようにするため.
 *
 * f は, 配信してよいファイルの一覧(l2duacf7_get_allowed_files())と完全に一致するときだけ受け付ける.
 * パスを組み立てる前に一覧と照らし合わせるので, ../ などでフォルダをさかのぼることはできない.
 *
 * @param int    $attachment_id メディアの ID.
 * @param string $file          専用フォルダからの相対パス(クエリの f).
 * @return array{path: string, mime: string, disposition: string, filename: string}|WP_Error
 *         渡すファイル. 渡せないときは, data の status に HTTP のステータスを入れた WP_Error.
 */
function l2duacf7_resolve_file_request( $attachment_id, $file ) {
	if ( ! l2duacf7_current_user_can_view() ) {
		return new WP_Error( 'l2duacf7_forbidden', __( 'このファイルを表示する権限がありません.', 'l2d-upload-archive-for-cf7' ), array( 'status' => 403 ) );
	}

	$attachment_id = absint( $attachment_id );
	$file          = (string) $file;
	$not_found     = new WP_Error( 'l2duacf7_not_found', __( 'ファイルが見つかりません.', 'l2d-upload-archive-for-cf7' ), array( 'status' => 404 ) );

	if ( ! $attachment_id || '' === $file || ! in_array( $file, l2duacf7_get_allowed_files( $attachment_id ), true ) ) {
		return $not_found;
	}

	$path = l2duacf7_get_base_dir() . '/' . $file;

	if ( ! is_file( $path ) || ! is_readable( $path ) ) {
		return $not_found;
	}

	// MIME タイプは, ファイルごとに拡張子から決める. HEIC を変換した本体(.jpg)と,
	// 元の画像(.heic)とで違うことがあるため. ユーザーで変わらない一覧を使う.
	$filetype = wp_check_filetype( $path, wp_get_mime_types() );
	$mime     = $filetype['type'] ? $filetype['type'] : 'application/octet-stream';

	return array(
		'path'        => $path,
		'mime'        => $mime,
		// 画像はブラウザでそのまま表示し, それ以外はダウンロードさせる.
		'disposition' => str_starts_with( $mime, 'image/' ) ? 'inline' : 'attachment',
		'filename'    => l2duacf7_download_filename( $attachment_id, $path ),
	);
}

/**
 * ダウンロードするときのファイル名を返す.
 *
 * 保存したファイルはランダムな名前なので, 送信者が付けた名前(メディアのタイトル)を使う.
 * 拡張子は, 実際に渡すファイルのものにする(HEIC を JPEG に変換した本体など).
 * サイズ別の画像は, 名前の末尾に -150x150 などを付けて区別する.
 *
 * @param int    $attachment_id メディアの ID.
 * @param string $path          渡すファイルの絶対パス.
 * @return string ファイル名.
 */
function l2duacf7_download_filename( $attachment_id, $path ) {
	// get_the_title() は使わない. 表示用の整形(wptexturize)で, 引用符などが &#8220; のような
	// 実体参照に変わってしまうため(2026-12-01 に配信の HTTP の確認で見つけた).
	// 保存したままの値も, unfiltered_html を持たないユーザー(ログインしていないフォームの送信者など)のときは,
	// kses(title_save_pre)で & が &amp; になっている. ファイル名はヘッダーに入れる文字列で HTML ではないので, 元の文字に戻す.
	$raw   = html_entity_decode( (string) get_post_field( 'post_title', $attachment_id, 'raw' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$title = pathinfo( $raw, PATHINFO_FILENAME );
	$ext   = pathinfo( $path, PATHINFO_EXTENSION );

	if ( '' === $title ) {
		return wp_basename( $path );
	}

	// サイズ別の画像なら, -幅x高さ を付ける.
	$suffix = '';
	if ( preg_match( '/-(\d+x\d+)\.[^.]+$/', wp_basename( $path ), $matches ) ) {
		$suffix = '-' . $matches[1];
	}

	return $title . $suffix . ( '' !== $ext ? '.' . $ext : '' );
}

/**
 * Content-Disposition の filename(引用符で囲む方)に入れる, ASCII だけのファイル名を返す.
 *
 * 本当の名前は filename* で UTF-8 のまま渡す(RFC 6266). filename は, filename* を読めない
 * 古いクライアント向けの代わりの名前で, ヘッダーに ASCII 以外の文字や引用符を入れないためのもの.
 * sanitize_file_name() は日本語を残すので, それだけでは足りない(2026-12-01 に確かめた).
 *
 * ASCII でない文字(日本語など)を除いたときは, 名前の末尾に -{メディアの ID} を付ける.
 * 日本語だけの名前はどれも file.jpg に, 一部だけ日本語の名前も別の名前と同じになりうるので,
 * 区別できるようにするため(2026-12-01 ユーザーの指示. 秒単位の filemtime は, 1 回の送信の
 * 複数のファイルで同じになりうるので使わない). サイズ別の画像の -150x150 などは, ID のあとに残す.
 *
 * @param string $filename      ファイル名(l2duacf7_download_filename() の戻り値).
 * @param int    $attachment_id メディアの ID. 0 なら付けない.
 * @return string ASCII の英数字・ハイフン・ドット・アンダースコアだけの名前.
 */
function l2duacf7_ascii_filename( $filename, $attachment_id = 0 ) {
	$ext  = strtolower( (string) preg_replace( '/[^A-Za-z0-9]/', '', pathinfo( $filename, PATHINFO_EXTENSION ) ) );
	$name = remove_accents( pathinfo( $filename, PATHINFO_FILENAME ) );

	// サイズ別の画像の -幅x高さ を切り分ける. ID はその前に入れる.
	$suffix = '';
	if ( preg_match( '/-(\d+x\d+)$/', $name, $matches ) ) {
		$suffix = '-' . $matches[1];
		$name   = substr( $name, 0, -strlen( $suffix ) );
	}

	// remove_accents() で ASCII にできなかった文字が残っていれば, 除くことになる.
	$lossy = (bool) preg_match( '/[^\x00-\x7F]/', $name );

	// 使えない文字はハイフンにし, 続いたハイフンと前後のハイフン・ドットを除く.
	$name = trim( (string) preg_replace( '/-+/', '-', (string) preg_replace( '/[^A-Za-z0-9._-]/', '-', $name ) ), '-.' );

	if ( '' === $name ) {
		$name = 'file';
	}

	if ( $lossy && (int) $attachment_id > 0 ) {
		$name .= '-' . (int) $attachment_id;
	}

	return $name . $suffix . ( '' !== $ext ? '.' . $ext : '' );
}

/**
 * Admin-post.php の l2duacf7_file のリクエストに応えて, ファイルを渡す.
 *
 * ログインしていないとき(admin_post_nopriv_)も同じ関数で受けて, 403 を返す.
 * 登録しないと admin-post.php は 400 を返すが, 意味が分かりにくいため.
 *
 * キャッシュのヘッダーは, admin-post.php が先に送る nocache_headers() のまま
 * (Cache-Control に no-store と private を含む). 個人の情報を含むファイルを, 途中のキャッシュに残さないため.
 *
 * @return void
 */
function l2duacf7_handle_file_request() {
	// 読み取りだけで状態を変えないので nonce は使わない. 権限は l2duacf7_resolve_file_request() で確かめる.
	// phpcs:disable WordPress.Security.NonceVerification.Recommended
	$attachment_id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
	$file          = isset( $_GET['f'] ) ? sanitize_text_field( wp_unslash( $_GET['f'] ) ) : '';
	// phpcs:enable WordPress.Security.NonceVerification.Recommended

	$resolved = l2duacf7_resolve_file_request( $attachment_id, $file );

	if ( is_wp_error( $resolved ) ) {
		$data = $resolved->get_error_data();
		wp_die(
			esc_html( $resolved->get_error_message() ),
			'',
			array( 'response' => (int) ( $data['status'] ?? 403 ) )
		);
	}

	// ほかのプラグインなどが出力したものが, ファイルの前に混ざらないようにする.
	while ( ob_get_level() > 0 ) {
		ob_end_clean();
	}

	header( 'Content-Type: ' . $resolved['mime'] );
	header( 'Content-Length: ' . (string) filesize( $resolved['path'] ) );
	header( 'X-Content-Type-Options: nosniff' );
	// 日本語のファイル名は filename* で渡す(RFC 6266). filename は古いブラウザ向けの ASCII だけの名前.
	header(
		sprintf(
			'Content-Disposition: %1$s; filename="%2$s"; filename*=UTF-8\'\'%3$s',
			$resolved['disposition'],
			l2duacf7_ascii_filename( $resolved['filename'], $attachment_id ),
			rawurlencode( $resolved['filename'] )
		)
	);

	readfile( $resolved['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- ファイルをそのまま渡すため.
	exit;
}
add_action( 'admin_post_l2duacf7_file', 'l2duacf7_handle_file_request' );
add_action( 'admin_post_nopriv_l2duacf7_file', 'l2duacf7_handle_file_request' );

/**
 * このプラグインのメディアの URL を, 配信の URL に差し替える.
 *
 * 直接の URL(uploads/l2d-cf7-uploads/...)は .htaccess で拒否されるので, 管理画面のメディアライブラリや
 * 添付ページのリダイレクトで使われる URL を, 配信の URL にする. サイズ別の URL は, コアの image_downsize() が
 * この URL の最後の / より後ろを置き換えて作る(l2duacf7_get_file_url() の説明を参照).
 *
 * @param string $url           URL.
 * @param int    $attachment_id メディアの ID.
 * @return string URL.
 */
function l2duacf7_filter_attachment_url( $url, $attachment_id ) {
	$own_url = l2duacf7_get_file_url( $attachment_id );

	return '' !== $own_url ? $own_url : $url;
}
add_filter( 'wp_get_attachment_url', 'l2duacf7_filter_attachment_url', 10, 2 );

// ---------------------------------------------------------------------------
// 権限の無いユーザーから隠す.
// ---------------------------------------------------------------------------

/**
 * このプラグインのメディアを除く meta_query を返す.
 *
 * _wp_attached_file が専用フォルダで始まらないもの(と, _wp_attached_file が無いもの)だけを残す.
 *
 * @return array meta_query の 1 つの条件.
 */
function l2duacf7_exclusion_meta_query() {
	return array(
		'relation' => 'OR',
		array(
			'key'     => '_wp_attached_file',
			'compare' => 'NOT EXISTS',
		),
		array(
			'key'     => '_wp_attached_file',
			'value'   => '^' . L2DUACF7_DIR_NAME . '/',
			'compare' => 'NOT REGEXP',
		),
	);
}

/**
 * 問い合わせの引数に, このプラグインのメディアを除く条件を足す.
 *
 * もとの meta_query があれば, AND でつなぐ.
 *
 * @param array $meta_query もとの meta_query.
 * @return array 足したあとの meta_query.
 */
function l2duacf7_merge_exclusion( $meta_query ) {
	if ( empty( $meta_query ) ) {
		return array( l2duacf7_exclusion_meta_query() );
	}

	return array(
		'relation' => 'AND',
		$meta_query,
		l2duacf7_exclusion_meta_query(),
	);
}

/**
 * メディアの選択(投稿画面など)とメディアライブラリのグリッドから, 権限の無いユーザーには隠す.
 *
 * どちらも admin-ajax.php の query-attachments を使い, ajax_query_attachments_args を通る.
 *
 * @param array $args WP_Query の引数.
 * @return array 引数.
 */
function l2duacf7_filter_ajax_query_args( $args ) {
	if ( l2duacf7_current_user_can_view() ) {
		return $args;
	}

	$args['meta_query'] = l2duacf7_merge_exclusion( $args['meta_query'] ?? array() ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- 権限の無いユーザーのメディアの一覧だけで使う.

	return $args;
}
add_filter( 'ajax_query_attachments_args', 'l2duacf7_filter_ajax_query_args' );

/**
 * REST API のメディアの一覧(/wp/v2/media)から, 権限の無いユーザーには隠す.
 *
 * 一覧の件数(X-WP-Total)にも数えないよう, 問い合わせの段階で除く.
 *
 * @param array $args WP_Query の引数.
 * @return array 引数.
 */
function l2duacf7_filter_rest_query_args( $args ) {
	return l2duacf7_filter_ajax_query_args( $args );
}
add_filter( 'rest_attachment_query', 'l2duacf7_filter_rest_query_args' );

/**
 * メディアライブラリの一覧表示(upload.php?mode=list)から, 権限の無いユーザーには隠す.
 *
 * 一覧表示は admin-ajax.php を通らず, 管理画面のメインの問い合わせで取得する.
 *
 * @param WP_Query $query 問い合わせ.
 * @return void
 */
function l2duacf7_filter_media_list_query( $query ) {
	global $pagenow;

	if ( ! is_admin() || ! $query->is_main_query() || 'upload.php' !== $pagenow || l2duacf7_current_user_can_view() ) {
		return;
	}

	$query->set( 'meta_query', l2duacf7_merge_exclusion( $query->get( 'meta_query' ) ) );
}
add_action( 'pre_get_posts', 'l2duacf7_filter_media_list_query' );

/**
 * REST API でこのプラグインのメディアを 1 件取得・更新・削除しようとしたら, 権限の無いユーザーには 404 を返す.
 *
 * REST の読み取りの判定(WP_REST_Posts_Controller::check_read_permission())は,
 * 親の無い inherit の添付を誰でも読めるとして通すので, 権限の判定だけでは隠せない.
 * そこで, コールバックの前に止める.
 *
 * ルートの文字列(/wp/v2/media/123)では見分けない. コアはルートを大文字と小文字を区別せずに照合する
 * (WP_REST_Server::match_request_to_handler() の preg_match( '@^' . $route . '$@i' ). WordPress 7.1.5 で確認)ので,
 * /WP/V2/MEDIA/123 のような表記で通り抜けてしまうため(2026-12-01 の再レビューの指摘. 直す前に wp-env で,
 * ログインしていない状態の /WP/V2/MEDIA/{ID} が 200 で元のファイル名を返すことを確かめた).
 * 代わりに, 処理するのがメディアのコントローラー(WP_REST_Attachments_Controller)かと,
 * コアがルートから取り出した ID(URL のパラメーター id)で判定する. /wp/v2/media/{ID}/post-process などの
 * 1 件を扱うほかのルートも, 同じコントローラーなので止まる.
 *
 * @param WP_REST_Response|WP_HTTP_Response|WP_Error|mixed $response 応答. 通常は null.
 * @param array                                            $handler  ルートの定義.
 * @param WP_REST_Request                                  $request  リクエスト.
 * @return WP_REST_Response|WP_HTTP_Response|WP_Error|mixed 応答.
 */
function l2duacf7_guard_rest_media_item( $response, $handler, $request ) {
	$callback = $handler['callback'] ?? null;

	if ( ! is_array( $callback ) || ! ( ( $callback[0] ?? null ) instanceof WP_REST_Attachments_Controller ) ) {
		return $response;
	}

	// 一覧のルートには URL のパラメーター id が無い(一覧は rest_attachment_query で隠す).
	$url_params    = $request->get_url_params();
	$attachment_id = isset( $url_params['id'] ) ? absint( $url_params['id'] ) : 0;

	if ( $attachment_id && l2duacf7_is_own_attachment( $attachment_id ) && ! l2duacf7_current_user_can_view() ) {
		// コアの「無い ID」と同じエラーにして, あることを知らせない.
		return new WP_Error( 'rest_post_invalid_id', __( 'Invalid post ID.' ), array( 'status' => 404 ) ); // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- コアの文言と同じにするため.
	}

	return $response;
}
add_filter( 'rest_request_before_callbacks', 'l2duacf7_guard_rest_media_item', 10, 3 );

/**
 * フロント側の問い合わせの結果から, 権限の無いユーザーには, このプラグインのメディアを取り除く.
 *
 * 添付ページ(?attachment_id=N)が有効なサイトでは, このプラグインのメディアのページが誰にでも表示され,
 * タイトル(送信者が付けた元のファイル名)と説明(フォーム名・送信日時)が見えてしまう.
 * 2026-12-01 に wp-env で, ログインしていない状態の ?attachment_id=N が 200 で,
 * 元のファイル名とフォーム名を表示することを確かめた.
 *
 * テンプレートを読む前(template_redirect)に 404 にする方法は使わない. WP_Query::set_404() は is_feed を
 * 残すので, 添付ページのコメントのフィードなどでは, そのままフィードが出てしまうため.
 * 結果から取り除けば, 添付ページ・埋め込み(?embed=true)・フィードは, 投稿が無いものとして 404 になり,
 * ほかのプラグインが WP_Query で作る一覧(サイトマップなど)にも出なくなる.
 *
 * - 管理画面(is_admin())は対象外. メディアの一覧などは, 上の個別のフィルターで隠している.
 * - suppress_filters が true の問い合わせ(get_posts() や get_children() など)は, the_posts を通らない.
 *   受信メッセージの削除の連動(flamingo.php の get_children())に影響させないためにも, そのままにする.
 * - 件数(found_posts)は減らさない. 一覧のページ送りの数が 1 つずれることがあるが, 中身は漏れない.
 *
 * @param WP_Post[]|int[] $posts 結果の投稿.
 * @return WP_Post[]|int[] 結果の投稿.
 */
function l2duacf7_filter_front_posts( $posts ) {
	if ( is_admin() || empty( $posts ) || ! is_array( $posts ) || l2duacf7_current_user_can_view() ) {
		return $posts;
	}

	$filtered = array_filter(
		$posts,
		static function ( $post ) {
			$post_id = $post instanceof WP_Post ? $post->ID : (int) $post;
			return ! l2duacf7_is_own_attachment( $post_id );
		}
	);

	return count( $filtered ) === count( $posts ) ? $posts : array_values( $filtered );
}
add_filter( 'the_posts', 'l2duacf7_filter_front_posts' );

/**
 * OEmbed(/wp-json/oembed/1.0/embed と, サイトの中での埋め込み)で, このプラグインのメディアを無いものとして扱う.
 *
 * OEmbed の応答は, 添付ページの URL からタイトル(元のファイル名)を返す. 投稿の ID を 0 にすると,
 * コアは 404(oembed_invalid_url)を返す(WordPress 7.1 の class-wp-oembed-controller.php と embed.php で確認).
 * 権限のあるユーザーでも 0 にする. 埋め込みの結果は投稿の本文に残り, 誰でも見られるため.
 *
 * @param int $post_id 投稿の ID.
 * @return int 投稿の ID.
 */
function l2duacf7_filter_oembed_post_id( $post_id ) {
	return l2duacf7_is_own_attachment( (int) $post_id ) ? 0 : $post_id;
}
add_filter( 'oembed_request_post_id', 'l2duacf7_filter_oembed_post_id' );

/**
 * 権限の無いユーザーには, このプラグインのメディアを編集・削除・閲覧させない.
 *
 * メディアの編集画面(post.php)や一覧の操作から, 説明(フォーム名・送信日時)を見たり,
 * ファイルを消したりできないようにする. 権限のあるユーザーは, そのまま通す.
 *
 * 受信メッセージを削除したときの連動(flamingo.php)や, 送信のときの保存は, 権限を確かめない
 * 関数(wp_delete_attachment() や wp_insert_attachment())で行うので, ここの影響を受けない.
 *
 * @param string[] $caps    要る権限.
 * @param string   $cap     確かめる権限.
 * @param int      $user_id ユーザーの ID.
 * @param array    $args    追加の引数. 先頭が投稿の ID.
 * @return string[] 要る権限.
 */
function l2duacf7_map_meta_cap( $caps, $cap, $user_id, $args ) {
	if ( ! in_array( $cap, array( 'edit_post', 'delete_post', 'read_post' ), true ) || empty( $args[0] ) ) {
		return $caps;
	}

	$post_id = $args[0] instanceof WP_Post ? $args[0]->ID : (int) $args[0];

	if ( ! l2duacf7_is_own_attachment( $post_id ) ) {
		return $caps;
	}

	// 権限のあるユーザーには, もとの判定(edit_others_posts など)をそのまま使う.
	if ( $user_id && user_can( $user_id, l2duacf7_capability() ) ) {
		return $caps;
	}

	return array( 'do_not_allow' );
}
add_filter( 'map_meta_cap', 'l2duacf7_map_meta_cap', 10, 4 );
