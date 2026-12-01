<?php
/**
 * Delivery.php のテスト.
 *
 * @package L2D_Upload_Archive_For_CF7
 */

/**
 * 配信の権限・f の照合・URL の差し替え・権限の無いユーザーからの隠し方を確かめる.
 */
class L2DUACF7_Test_Delivery extends L2DUACF7_Test_Base {

	/**
	 * 管理者の ID.
	 *
	 * @var int
	 */
	private $admin;

	/**
	 * 編集者(edit_users を持たない)の ID.
	 *
	 * @var int
	 */
	private $editor;

	/**
	 * 各テストの前に, ユーザーを作る.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		$this->admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->editor = self::factory()->user->create( array( 'role' => 'editor' ) );
	}

	/**
	 * このプラグインのメディアを 1 つ作る.
	 *
	 * @return int メディアの ID.
	 */
	private function store() {
		return l2duacf7_store_file( $this->make_image( '商品の写真.jpg', 400, 300 ) );
	}

	/**
	 * 普通のメディアを 1 つ作る.
	 *
	 * @return int メディアの ID.
	 */
	private function other() {
		return self::factory()->attachment->create_object(
			array(
				'file'           => '2026/11/other.jpg',
				'post_mime_type' => 'image/jpeg',
			)
		);
	}

	/**
	 * URL の f の値(専用フォルダからの相対パス)を返す.
	 *
	 * @param string $url 配信の URL.
	 * @return string f の値.
	 */
	private function f_of( $url ) {
		$query = array();
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

		return $query['f'];
	}

	/**
	 * 権限のある管理者には, 本体とサイズ別の画像を渡す.
	 *
	 * @return void
	 */
	public function test_admin_can_get_files() {
		wp_set_current_user( $this->admin );
		$id   = $this->store();
		$meta = wp_get_attachment_metadata( $id );

		$main = l2duacf7_resolve_file_request( $id, $this->f_of( l2duacf7_get_file_url( $id ) ) );
		$this->assertIsArray( $main );
		$this->assertSame( get_attached_file( $id ), $main['path'] );
		$this->assertSame( 'image/jpeg', $main['mime'] );
		$this->assertSame( 'inline', $main['disposition'] );
		$this->assertSame( '商品の写真.jpg', $main['filename'] );

		$thumb = l2duacf7_resolve_file_request( $id, $this->f_of( l2duacf7_get_file_url( $id, $meta['sizes']['thumbnail']['file'] ) ) );
		$this->assertIsArray( $thumb );
		$this->assertSame( '商品の写真-150x150.jpg', $thumb['filename'] );
	}

	/**
	 * ダウンロードのファイル名は, 保存したままのタイトルを使う(引用符を実体参照にしない).
	 *
	 * @return void
	 */
	public function test_download_filename_uses_raw_title() {
		$id = $this->store();
		wp_update_post(
			array(
				'ID'         => $id,
				'post_title' => '見積書 "A" & B.jpg',
			)
		);

		$this->assertSame( '見積書 "A" & B.jpg', l2duacf7_download_filename( $id, get_attached_file( $id ) ) );
	}

	/**
	 * Content-Disposition の filename に入れる名前は, ASCII だけにする.
	 *
	 * @return void
	 */
	public function test_ascii_filename() {
		// ASCII でない文字を除いたときは, メディアの ID を付ける. サイズは ID のあと.
		$this->assertSame( 'file-123.jpg', l2duacf7_ascii_filename( '見積書.jpg', 123 ) );
		$this->assertSame( 'A-123.jpg', l2duacf7_ascii_filename( '見積書 A.jpg', 123 ) );
		$this->assertSame( 'file-123-150x150.jpg', l2duacf7_ascii_filename( '見積書-150x150.jpg', 123 ) );
		$this->assertSame( 'A-1-123-150x150.jpg', l2duacf7_ascii_filename( '見積書 "A"; 1-150x150.JPG', 123 ) );

		// ASCII だけ, または remove_accents() で ASCII にできる名前には付けない.
		$this->assertSame( 'memo.v2.txt', l2duacf7_ascii_filename( 'memo.v2.txt', 123 ) );
		$this->assertSame( 'cafe.pdf', l2duacf7_ascii_filename( 'café.pdf', 123 ) );
		$this->assertSame( 'photo-150x150.jpg', l2duacf7_ascii_filename( 'photo-150x150.jpg', 123 ) );
		$this->assertSame( 'file', l2duacf7_ascii_filename( '"', 123 ) );

		// ID が無ければ付けない.
		$this->assertSame( 'file.jpg', l2duacf7_ascii_filename( '見積書.jpg' ) );
	}

	/**
	 * ログインしていないとき・編集者には, ファイルがあっても 403 を返す.
	 *
	 * @return void
	 */
	public function test_forbidden_without_capability() {
		$id = $this->store();
		$f  = $this->f_of( l2duacf7_get_file_url( $id ) );

		wp_set_current_user( 0 );
		$this->assertSame( 403, l2duacf7_resolve_file_request( $id, $f )->get_error_data()['status'] );

		wp_set_current_user( $this->editor );
		$this->assertSame( 403, l2duacf7_resolve_file_request( $id, $f )->get_error_data()['status'] );

		// 権限がなければ, 無いファイルを指定しても 403(有無を探らせない).
		$this->assertSame( 403, l2duacf7_resolve_file_request( 999999, 'x.jpg' )->get_error_data()['status'] );
	}

	/**
	 * 権限はフィルターで変えられる.
	 *
	 * @return void
	 */
	public function test_capability_filter() {
		$id = $this->store();
		$f  = $this->f_of( l2duacf7_get_file_url( $id ) );
		wp_set_current_user( $this->editor );

		$filter = static function () {
			return 'edit_others_posts';
		};
		add_filter( 'l2duacf7_capability', $filter );
		$this->assertIsArray( l2duacf7_resolve_file_request( $id, $f ) );
		remove_filter( 'l2duacf7_capability', $filter );
	}

	/**
	 * Flamingo が有効なら, 既定の権限は受信メッセージの一覧を見る権限になる.
	 *
	 * @return void
	 */
	public function test_default_capability_follows_flamingo() {
		$this->assertTrue( function_exists( 'flamingo_map_meta_cap' ) );
		$this->assertSame( 'flamingo_edit_inbound_messages', l2duacf7_capability() );

		// Flamingo の既定(edit_users)のままなら, 管理者は見られて, 編集者は見られない.
		wp_set_current_user( $this->admin );
		$this->assertTrue( l2duacf7_current_user_can_view() );
		wp_set_current_user( $this->editor );
		$this->assertFalse( l2duacf7_current_user_can_view() );
	}

	/**
	 * サイトが Flamingo の受信メッセージを編集者に開放していれば, 編集者もファイルを見られる.
	 *
	 * 運用先の kenelephant-custom(inc/flamingo-editor-access.php)と同じ差し替えで確かめる.
	 *
	 * @return void
	 */
	public function test_editor_can_view_when_flamingo_is_opened() {
		$id = $this->store();
		$f  = $this->f_of( l2duacf7_get_file_url( $id ) );

		$open = static function ( $meta_caps ) {
			foreach ( array( 'flamingo_edit_inbound_messages', 'flamingo_edit_inbound_message' ) as $cap ) {
				$meta_caps[ $cap ] = 'publish_pages';
			}
			return $meta_caps;
		};
		add_filter( 'flamingo_map_meta_cap', $open ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Flamingo のフィルター.

		wp_set_current_user( $this->editor );
		$this->assertTrue( l2duacf7_current_user_can_view() );
		$this->assertIsArray( l2duacf7_resolve_file_request( $id, $f ) );
		$this->assertTrue( current_user_can( 'edit_post', $id ) );

		// REST の 1 件の取得も, ルートの表記にかかわらず取れる(運用先の kenelephant と同じ状態).
		foreach ( array( '/wp/v2/media/%d', '/WP/V2/MEDIA/%d' ) as $form ) {
			$response = rest_do_request( new WP_REST_Request( 'GET', sprintf( $form, $id ) ) );
			$this->assertSame( 200, $response->get_status(), sprintf( $form, $id ) );
			$this->assertSame( $id, $response->get_data()['id'] );
		}
		$this->assertContains( $id, wp_list_pluck( rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/media' ) )->get_data(), 'id' ) );

		// 投稿者は publish_pages を持たないので, 見られないまま. REST も 404.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertFalse( l2duacf7_current_user_can_view() );
		$this->assertSame( 403, l2duacf7_resolve_file_request( $id, $f )->get_error_data()['status'] );
		foreach ( array( '/wp/v2/media/%d', '/WP/V2/MEDIA/%d' ) as $form ) {
			$this->assertSame( 404, rest_do_request( new WP_REST_Request( 'GET', sprintf( $form, $id ) ) )->get_status(), sprintf( $form, $id ) );
		}

		remove_filter( 'flamingo_map_meta_cap', $open ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Flamingo のフィルター.
	}

	/**
	 * 一覧に無い f は, どんな値でも 404 にする.
	 *
	 * @return void
	 */
	public function test_invalid_f_is_not_found() {
		wp_set_current_user( $this->admin );
		$id   = $this->store();
		$f    = $this->f_of( l2duacf7_get_file_url( $id ) );
		$name = wp_basename( $f );

		$cases = array(
			'',
			$name,                           // フォルダが無い.
			'2000/01/' . $name,              // 別のフォルダ.
			'../../../wp-config.php',        // さかのぼり.
			dirname( $f ) . '/../../' . $f,  // 一覧のパスを含むさかのぼり.
			'.htaccess',
			dirname( $f ) . '/other.jpg',
		);

		foreach ( $cases as $case ) {
			$result = l2duacf7_resolve_file_request( $id, $case );
			$this->assertWPError( $result, $case );
			$this->assertSame( 404, $result->get_error_data()['status'], $case );
		}

		// このプラグインのものでないメディアも 404.
		$this->assertSame( 404, l2duacf7_resolve_file_request( $this->other(), '2026/11/other.jpg' )->get_error_data()['status'] );
	}

	/**
	 * 元の画像(original_image)も渡せる. 本体と MIME タイプが違ってもよい.
	 *
	 * @return void
	 */
	public function test_original_image() {
		wp_set_current_user( $this->admin );
		$id   = $this->store();
		$main = get_attached_file( $id );

		// HEIC を JPEG に変換したときの形を作る. 元の画像は同じフォルダの .heic.
		$original = preg_replace( '/\.jpg$/', '.heic', $main );
		copy( $main, $original );
		$meta                   = wp_get_attachment_metadata( $id );
		$meta['original_image'] = wp_basename( $original );
		wp_update_attachment_metadata( $id, $meta );

		$result = l2duacf7_resolve_file_request( $id, dirname( $this->f_of( l2duacf7_get_file_url( $id ) ) ) . '/' . wp_basename( $original ) );

		$this->assertIsArray( $result );
		$this->assertSame( 'image/heic', $result['mime'] );
		$this->assertSame( '商品の写真.heic', $result['filename'] );
	}

	/**
	 * Wp_get_attachment_url() とサイズ別の画像の URL が, 配信の URL になる.
	 *
	 * @return void
	 */
	public function test_attachment_url_is_replaced() {
		$id   = $this->store();
		$meta = wp_get_attachment_metadata( $id );

		$this->assertSame( l2duacf7_get_file_url( $id ), wp_get_attachment_url( $id ) );

		// image_downsize() が, URL の最後のファイル名を置き換えて作る.
		$this->assertSame(
			l2duacf7_get_file_url( $id, $meta['sizes']['thumbnail']['file'] ),
			wp_get_attachment_image_url( $id, 'thumbnail' )
		);
		$this->assertSame(
			l2duacf7_get_file_url( $id, $meta['sizes']['medium']['file'] ),
			wp_get_attachment_image_url( $id, 'medium' )
		);

		// ほかのメディアの URL は変えない.
		$this->assertStringContainsString( '/uploads/2026/11/other.jpg', wp_get_attachment_url( $this->other() ) );
	}

	/**
	 * メディアの選択の問い合わせで, 編集者には隠し, 管理者には出す.
	 *
	 * @return void
	 */
	public function test_ajax_query_hides_from_editor() {
		$own   = $this->store();
		$other = $this->other();

		$ids = function () {
			// コアのフィルターを呼んで確かめる.
			// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			$args = apply_filters(
				'ajax_query_attachments_args',
				array(
					'post_type'      => 'attachment',
					'post_status'    => 'inherit',
					'posts_per_page' => -1,
					'fields'         => 'ids',
				)
			);
			// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			return ( new WP_Query( $args ) )->posts;
		};

		wp_set_current_user( $this->editor );
		$this->assertNotContains( $own, $ids() );
		$this->assertContains( $other, $ids() );

		wp_set_current_user( $this->admin );
		$this->assertContains( $own, $ids() );
	}

	/**
	 * もとの meta_query がある問い合わせでも, AND でつないで隠す.
	 *
	 * @return void
	 */
	public function test_ajax_query_keeps_existing_meta_query() {
		$own = $this->store();
		update_post_meta( $own, 'flag', '1' );
		$other = $this->other();
		update_post_meta( $other, 'flag', '1' );

		wp_set_current_user( $this->editor );
		// コアのフィルターを呼んで確かめる.
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$args = apply_filters(
			'ajax_query_attachments_args',
			array(
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'fields'      => 'ids',
				'meta_query'  => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- テスト.
					array(
						'key'   => 'flag',
						'value' => '1',
					),
				),
			)
		);
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

		$this->assertSame( array( $other ), ( new WP_Query( $args ) )->posts );
	}

	/**
	 * REST API の一覧と 1 件の取得で, 編集者には隠し, 管理者には出す.
	 *
	 * @return void
	 */
	public function test_rest_hides_from_editor() {
		$own   = $this->store();
		$other = $this->other();

		wp_set_current_user( $this->editor );
		$list = wp_list_pluck( rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/media' ) )->get_data(), 'id' );
		$this->assertNotContains( $own, $list );
		$this->assertContains( $other, $list );
		$this->assertSame( 404, rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/media/' . $own ) )->get_status() );
		$this->assertSame( 404, rest_do_request( new WP_REST_Request( 'DELETE', '/wp/v2/media/' . $own ) )->get_status() );
		$this->assertNotNull( get_post( $own ) );

		wp_set_current_user( 0 );
		$this->assertSame( 404, rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/media/' . $own ) )->get_status() );

		wp_set_current_user( $this->admin );
		$list = wp_list_pluck( rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/media' ) )->get_data(), 'id' );
		$this->assertContains( $own, $list );
		$this->assertSame( 200, rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/media/' . $own ) )->get_status() );
	}

	/**
	 * ルートの表記(大文字・小文字)を変えても, 権限の無いユーザーには 404, 管理者には 200.
	 *
	 * コアはルートを大文字と小文字を区別せずに照合するため(2026-12-01 の再レビューの指摘).
	 *
	 * @return void
	 */
	public function test_rest_item_guard_ignores_route_case() {
		$own   = $this->store();
		$other = $this->other();
		$forms = array( '/wp/v2/media/%d', '/WP/V2/MEDIA/%d', '/wp/v2/Media/%d', '/Wp/V2/media/%d' );

		foreach ( array( 0, $this->editor ) as $user ) {
			wp_set_current_user( $user );
			foreach ( $forms as $form ) {
				$response = rest_do_request( new WP_REST_Request( 'GET', sprintf( $form, $own ) ) );
				$this->assertSame( 404, $response->get_status(), sprintf( $form, $own ) . ' / user ' . $user );
				$this->assertSame( 'rest_post_invalid_id', $response->get_data()['code'] );
			}
			$this->assertSame( 404, rest_do_request( new WP_REST_Request( 'POST', sprintf( '/WP/V2/MEDIA/%d/post-process', $own ) ) )->get_status() );
		}

		// 普通のメディアは, 表記を変えても今までどおり取れる.
		wp_set_current_user( 0 );
		$this->assertSame( 200, rest_do_request( new WP_REST_Request( 'GET', sprintf( '/WP/V2/MEDIA/%d', $other ) ) )->get_status() );

		wp_set_current_user( $this->admin );
		foreach ( $forms as $form ) {
			$response = rest_do_request( new WP_REST_Request( 'GET', sprintf( $form, $own ) ) );
			$this->assertSame( 200, $response->get_status(), sprintf( $form, $own ) );
			$this->assertSame( $own, $response->get_data()['id'] );
		}
	}

	/**
	 * 編集者は, このプラグインのメディアを編集・削除できない. ほかのメディアは今までどおり.
	 *
	 * @return void
	 */
	public function test_editor_cannot_edit_or_delete() {
		$own   = $this->store();
		$other = $this->other();

		wp_set_current_user( $this->editor );
		$this->assertFalse( current_user_can( 'edit_post', $own ) );
		$this->assertFalse( current_user_can( 'delete_post', $own ) );
		$this->assertTrue( current_user_can( 'edit_post', $other ) );

		wp_set_current_user( $this->admin );
		$this->assertTrue( current_user_can( 'edit_post', $own ) );
		$this->assertTrue( current_user_can( 'delete_post', $own ) );
	}

	/**
	 * 添付ページは, 権限の無いユーザーには 404 になる. 普通のメディアの添付ページは, そのまま表示される.
	 *
	 * @return void
	 */
	public function test_attachment_page_is_not_found_without_capability() {
		update_option( 'wp_attachment_pages_enabled', 1 );
		$own   = $this->store();
		$other = $this->other();

		foreach ( array( 0, $this->editor ) as $user ) {
			wp_set_current_user( $user );

			$this->go_to( add_query_arg( 'attachment_id', $own, home_url( '/' ) ) );
			$this->assertQueryTrue( 'is_404' );

			$this->go_to( add_query_arg( 'attachment_id', $other, home_url( '/' ) ) );
			$this->assertTrue( is_attachment() );
		}

		wp_set_current_user( $this->admin );
		$this->go_to( add_query_arg( 'attachment_id', $own, home_url( '/' ) ) );
		$this->assertTrue( is_attachment() );
	}

	/**
	 * フロント側の WP_Query の結果から, 権限の無いユーザーには除く. 管理画面では除かない.
	 *
	 * @return void
	 */
	public function test_front_query_hides_from_visitor() {
		$own   = $this->store();
		$other = $this->other();
		$ids   = static function () {
			$query = new WP_Query(
				array(
					'post_type'   => 'attachment',
					'post_status' => 'inherit',
					'fields'      => 'all',
				)
			);
			return wp_list_pluck( $query->posts, 'ID' );
		};

		wp_set_current_user( 0 );
		$this->assertNotContains( $own, $ids() );
		$this->assertContains( $other, $ids() );

		wp_set_current_user( $this->admin );
		$this->assertContains( $own, $ids() );

		// 管理画面では, この処理は何もしない(メディアの一覧は個別のフィルターで隠す).
		wp_set_current_user( 0 );
		set_current_screen( 'upload' );
		$this->assertContains( $own, $ids() );
		set_current_screen( 'front' );
	}

	/**
	 * OEmbed では, 権限にかかわらず, このプラグインのメディアを無いものとして 404 にする.
	 *
	 * @return void
	 */
	public function test_oembed_is_not_found() {
		update_option( 'wp_attachment_pages_enabled', 1 );
		$own   = $this->store();
		$other = $this->other();

		wp_set_current_user( $this->admin );
		$this->assertFalse( get_oembed_response_data_for_url( get_permalink( $own ), array() ) );
		$this->assertIsObject( get_oembed_response_data_for_url( get_permalink( $other ), array() ) );

		$request = new WP_REST_Request( 'GET', '/oembed/1.0/embed' );
		$request->set_param( 'url', get_permalink( $own ) );
		$this->assertSame( 404, rest_do_request( $request )->get_status() );
	}

	/**
	 * ログインしていないときも, ログインしているときも, 配信の処理が登録されている.
	 *
	 * @return void
	 */
	public function test_admin_post_actions() {
		$this->assertSame( 10, has_action( 'admin_post_l2duacf7_file', 'l2duacf7_handle_file_request' ) );
		$this->assertSame( 10, has_action( 'admin_post_nopriv_l2duacf7_file', 'l2duacf7_handle_file_request' ) );
	}
}
