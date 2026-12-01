<?php
/**
 * Storage.php のテスト.
 *
 * @package L2D_Upload_Archive_For_CF7
 */

/**
 * 専用フォルダへのコピー・メディアへの登録・判別を確かめる.
 */
class L2DUACF7_Test_Storage extends L2DUACF7_Test_Base {

	/**
	 * ランダムなファイル名は, 小文字の英字と数字の 20 文字 + 小文字の拡張子になる.
	 *
	 * @return void
	 */
	public function test_random_filename() {
		$name = l2duacf7_random_filename( 'JPG' );

		$this->assertMatchesRegularExpression( '/^[a-z0-9]{20}\.jpg$/', $name );
		$this->assertNotSame( $name, l2duacf7_random_filename( 'jpg' ) );
	}

	/**
	 * 画像を保存すると, 専用フォルダ/YYYY/MM/ にランダムな名前で置かれ, メディアに登録される.
	 *
	 * @return void
	 */
	public function test_store_image() {
		$source = $this->make_image( 'product-photo.jpg', 800, 600 );

		$id = l2duacf7_store_file(
			$source,
			array(
				'form_title' => 'お問い合わせ',
				'form_id'    => 123,
			)
		);

		$this->assertIsInt( $id );

		$relative = get_post_meta( $id, '_wp_attached_file', true );
		$this->assertMatchesRegularExpression( '#^l2d-cf7-uploads/\d{4}/\d{2}/[a-z0-9]{20}\.jpg$#', $relative );
		$this->assertFileExists( get_attached_file( $id ) );

		// 一時ファイルは消さない(Contact Form 7 が自分で消す).
		$this->assertFileExists( $source );

		$post = get_post( $id );
		$this->assertSame( 'product-photo.jpg', $post->post_title );
		$this->assertSame( 'image/jpeg', $post->post_mime_type );
		$this->assertSame( 0, (int) $post->post_parent );
		$this->assertStringContainsString( 'お問い合わせ(ID: 123)', $post->post_content );
		$this->assertStringContainsString( '送信日時: ', $post->post_content );

		$this->assertTrue( l2duacf7_is_own_attachment( $id ) );
	}

	/**
	 * 親の投稿を渡すと, post_parent に入る.
	 *
	 * @return void
	 */
	public function test_store_with_parent() {
		$parent = self::factory()->post->create();
		$id     = l2duacf7_store_file( $this->make_image( 'a.png', 100, 100, 'png' ), array( 'parent' => $parent ) );

		$this->assertIsInt( $id );
		$this->assertSame( $parent, (int) get_post( $id )->post_parent );
		$this->assertSame( 'image/png', get_post_mime_type( $id ) );
	}

	/**
	 * 作る画像のサイズは thumbnail と medium だけ.
	 *
	 * @return void
	 */
	public function test_only_thumbnail_and_medium_are_generated() {
		$id   = l2duacf7_store_file( $this->make_image( 'big.jpg', 1600, 1200 ) );
		$meta = wp_get_attachment_metadata( $id );

		$this->assertEqualsCanonicalizing( array( 'thumbnail', 'medium' ), array_keys( $meta['sizes'] ) );

		// サイズを絞るフィルターは, 保存の中だけで付けて外している.
		$this->assertFalse( has_filter( 'intermediate_image_sizes_advanced', 'l2duacf7_filter_image_sizes' ) );
	}

	/**
	 * 大きい画像も縮小せず, 送られてきたままのファイルを本体にする.
	 *
	 * @return void
	 */
	public function test_big_image_is_not_scaled() {
		$id   = l2duacf7_store_file( $this->make_image( 'huge.jpg', 3000, 2000 ) );
		$meta = wp_get_attachment_metadata( $id );

		$this->assertSame( 3000, $meta['width'] );
		$this->assertArrayNotHasKey( 'original_image', $meta );
		$this->assertStringNotContainsString( '-scaled', get_attached_file( $id ) );
		$this->assertFalse( has_filter( 'big_image_size_threshold', '__return_false' ) );
	}

	/**
	 * 専用フォルダの直下に, .htaccess と index.php が置かれる.
	 *
	 * @return void
	 */
	public function test_protection_files_are_written() {
		l2duacf7_store_file( $this->make_image( 'a.jpg', 50, 50 ) );

		$base = l2duacf7_get_base_dir();
		$this->assertFileExists( $base . '/index.php' );
		$this->assertFileExists( $base . '/.htaccess' );

		$htaccess = file_get_contents( $base . '/.htaccess' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- ローカルのファイル.
		$this->assertStringContainsString( 'Require all denied', $htaccess );
		$this->assertStringContainsString( 'Deny from all', $htaccess );
	}

	/**
	 * 別の中身の .htaccess があれば, このプラグインのものに書き直す.
	 *
	 * @return void
	 */
	public function test_foreign_htaccess_is_replaced() {
		$base = l2duacf7_get_base_dir();
		wp_mkdir_p( $base );
		file_put_contents( $base . '/.htaccess', "Options +Indexes\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- テスト用のファイル.

		$this->assertTrue( l2duacf7_write_protection_files( $base ) );
		$this->assertStringStartsWith( '# L2D Upload Archive for CF7', file_get_contents( $base . '/.htaccess' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- ローカルのファイル.
	}

	/**
	 * 拡張子が画像でも, 中身が画像でなければ保存しない.
	 *
	 * @return void
	 */
	public function test_fake_image_is_rejected() {
		$result = l2duacf7_store_file( $this->make_file( 'fake.jpg', 'これは画像ではありません.' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'l2duacf7_filetype', $result->get_error_code() );
		$this->assertSame( 0, $this->count_own_files() );
	}

	/**
	 * サイトで許可されていない種類のファイルは保存しない.
	 *
	 * @return void
	 */
	public function test_disallowed_type_is_rejected() {
		$result = l2duacf7_store_file( $this->make_file( 'shell.php', '<?php echo 1;' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'l2duacf7_filetype', $result->get_error_code() );
	}

	/**
	 * 無いファイルを渡すと, エラーを返す.
	 *
	 * @return void
	 */
	public function test_missing_file_is_rejected() {
		$result = l2duacf7_store_file( $this->tmp_dir . '/nothing.jpg' );

		$this->assertWPError( $result );
		$this->assertSame( 'l2duacf7_missing', $result->get_error_code() );
	}

	/**
	 * 直接取得できてしまうと分かっているときは, 保存しない.
	 *
	 * @return void
	 */
	public function test_not_stored_when_exposed() {
		$this->set_protection_status( 'exposed' );

		$result = l2duacf7_store_file( $this->make_image( 'photo.jpg', 100, 100 ) );

		$this->assertWPError( $result );
		$this->assertSame( 'l2duacf7_exposed', $result->get_error_code() );
		$this->assertSame( 0, $this->count_own_files() );
	}

	/**
	 * 確かめられないときは, 保存する.
	 *
	 * @return void
	 */
	public function test_stored_when_unknown() {
		$this->set_protection_status( 'unknown' );

		$this->assertIsInt( l2duacf7_store_file( $this->make_image( 'photo.jpg', 100, 100 ) ) );
		$this->assertSame( 1, $this->count_own_files() );
	}

	/**
	 * L2duacf7_require_protection が true なら, 確かめられないときは保存せず, 防げているときは保存する.
	 *
	 * @return void
	 */
	public function test_require_protection_filter() {
		add_filter( 'l2duacf7_require_protection', '__return_true' );

		$this->set_protection_status( 'unknown' );
		$result = l2duacf7_store_file( $this->make_image( 'a.jpg', 100, 100 ) );
		$this->assertWPError( $result );
		$this->assertSame( 'l2duacf7_unverified', $result->get_error_code() );
		$this->assertSame( 0, $this->count_own_files() );

		$this->set_protection_status( 'exposed' );
		$this->assertSame( 'l2duacf7_exposed', l2duacf7_store_file( $this->make_image( 'b.jpg', 100, 100 ) )->get_error_code() );

		$this->set_protection_status( 'protected' );
		$this->assertIsInt( l2duacf7_store_file( $this->make_image( 'c.jpg', 100, 100 ) ) );

		remove_filter( 'l2duacf7_require_protection', '__return_true' );
	}

	/**
	 * 保存した結果が無ければ, その場で確かめてから保存し, 結果を保存する.
	 *
	 * @return void
	 */
	public function test_check_runs_when_no_cached_status() {
		delete_transient( L2DUACF7_PROTECTION_TRANSIENT );

		$requests = 0;
		$fake     = function () use ( &$requests ) {
			++$requests;
			return array(
				'headers'  => array(),
				'body'     => 'Forbidden',
				'response' => array(
					'code'    => 403,
					'message' => '',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		};
		add_filter( 'pre_http_request', $fake );

		$this->assertIsInt( l2duacf7_store_file( $this->make_image( 'a.jpg', 100, 100 ) ) );
		$this->assertIsInt( l2duacf7_store_file( $this->make_image( 'b.jpg', 100, 100 ) ) );

		remove_filter( 'pre_http_request', $fake );

		// 2 つ目のファイルでは, 保存した結果を使う.
		$this->assertSame( 1, $requests );
		$this->assertSame( 'protected', get_transient( L2DUACF7_PROTECTION_TRANSIENT )['status'] );
	}

	/**
	 * 普通にアップロードしたメディアは, このプラグインのものと判定しない.
	 *
	 * @return void
	 */
	public function test_other_attachment_is_not_own() {
		$id = self::factory()->attachment->create_object(
			array(
				'file'           => '2026/11/other.jpg',
				'post_mime_type' => 'image/jpeg',
			)
		);

		$this->assertFalse( l2duacf7_is_own_attachment( $id ) );
		$this->assertFalse( l2duacf7_is_own_attachment( 0 ) );
		$this->assertFalse( l2duacf7_is_own_attachment( self::factory()->post->create() ) );
	}

	/**
	 * 専用フォルダの中の, 年月のフォルダにあるファイルの数を返す.
	 *
	 * @return int ファイルの数. .htaccess と index.php は数えない.
	 */
	private function count_own_files() {
		$base = l2duacf7_get_base_dir();
		if ( ! is_dir( $base ) ) {
			return 0;
		}

		return count( glob( $base . '/*/*/*' ) );
	}
}
