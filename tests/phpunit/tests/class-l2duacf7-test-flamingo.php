<?php
/**
 * Flamingo.php と, ファイルの URL の関数のテスト.
 *
 * @package L2D_Upload_Archive_For_CF7
 */

/**
 * 欄の値の置き換え・親の設定・詳細画面での表示・削除の連動を確かめる.
 */
class L2DUACF7_Test_Flamingo extends L2DUACF7_Test_Base {

	/**
	 * 各テストのあとに, このリクエストで保存した記録を空に戻す.
	 *
	 * @return void
	 */
	public function tear_down() {
		l2duacf7_stored_attachments( array() );
		parent::tear_down();
	}

	/**
	 * テスト用に, このプラグインのメディアを 1 つ作る.
	 *
	 * @param string $name 元のファイル名.
	 * @return int メディアの ID.
	 */
	private function store( $name = 'photo.jpg' ) {
		return l2duacf7_store_file( $this->make_image( $name, 400, 300 ) );
	}

	/**
	 * 受信メッセージ(flamingo_inbound の投稿)を作る.
	 *
	 * @return int 投稿の ID.
	 */
	private function make_inbound() {
		return self::factory()->post->create(
			array(
				'post_type'   => L2DUACF7_INBOUND_POST_TYPE,
				'post_status' => 'publish',
			)
		);
	}

	/**
	 * ファイルの URL は, admin-post.php を通り, 最後に専用フォルダからの相対パスが付く.
	 *
	 * @return void
	 */
	public function test_file_url() {
		$id       = $this->store();
		$relative = get_post_meta( $id, '_wp_attached_file', true );
		$inner    = substr( $relative, strlen( 'l2d-cf7-uploads/' ) );

		$this->assertSame(
			admin_url( 'admin-post.php' ) . '?action=l2duacf7_file&id=' . $id . '&f=' . $inner,
			l2duacf7_get_file_url( $id )
		);

		// 最後の / の後ろがファイル名になっている(image_downsize() がここを置き換える).
		$this->assertSame( wp_basename( $relative ), wp_basename( l2duacf7_get_file_url( $id ) ) );

		$this->assertSame( $id, l2duacf7_parse_file_url( l2duacf7_get_file_url( $id ) ) );
	}

	/**
	 * このプラグインのものでないメディアには, URL を作らない. ほかの URL は ID にしない.
	 *
	 * @return void
	 */
	public function test_file_url_for_other() {
		$other = self::factory()->attachment->create_object(
			array(
				'file'           => '2026/11/other.jpg',
				'post_mime_type' => 'image/jpeg',
			)
		);

		$this->assertSame( '', l2duacf7_get_file_url( $other ) );
		$this->assertSame( 0, l2duacf7_parse_file_url( admin_url( 'admin-post.php' ) . '?action=l2duacf7_file&id=' . $other . '&f=2026/11/other.jpg' ) );
		$this->assertSame( 0, l2duacf7_parse_file_url( admin_url( 'admin-post.php' ) . '?action=other&id=1' ) );
		$this->assertSame( 0, l2duacf7_parse_file_url( 'https://example.com/?action=l2duacf7_file&id=1' ) );
		$this->assertSame( 0, l2duacf7_parse_file_url( array( 'x' ) ) );
	}

	/**
	 * サムネイルの URL は, サイズ別のファイル名になる.
	 *
	 * @return void
	 */
	public function test_image_src() {
		$id   = $this->store();
		$meta = wp_get_attachment_metadata( $id );
		$src  = l2duacf7_get_image_src( $id, 'thumbnail' );

		$this->assertSame( l2duacf7_get_file_url( $id, $meta['sizes']['thumbnail']['file'] ), $src['url'] );
		$this->assertSame( 150, $src['width'] );
	}

	/**
	 * ファイルの欄の値は, ファイルが 1 つなら URL の文字列, 複数なら URL の配列になる.
	 *
	 * @return void
	 */
	public function test_replace_fields() {
		$a = $this->store( 'a.jpg' );
		$b = $this->store( 'b.jpg' );
		$c = $this->store( 'c.jpg' );

		l2duacf7_stored_attachments(
			array(
				'single'   => array( $a ),
				'multiple' => array( $b, $c ),
				'missing'  => array( $a ),
			)
		);

		// Contact Form 7 の Stripe のモジュールも同じフィルターに登録していて, 送信のインスタンスが
		// 無いと止まるので, フィルターを通さずに関数を呼ぶ. 登録されていることは別に確かめる.
		$this->assertSame( 10, has_filter( 'wpcf7_flamingo_inbound_message_parameters', 'l2duacf7_flamingo_replace_fields' ) );

		$args = l2duacf7_flamingo_replace_fields(
			array(
				'fields' => array(
					'single'     => 'hash-a',
					'multiple'   => 'hash-b hash-c',
					'your-name'  => '山田',
					'not-stored' => 'hash-x',
				),
			)
		);

		$this->assertSame( l2duacf7_get_file_url( $a ), $args['fields']['single'] );
		$this->assertSame( array( l2duacf7_get_file_url( $b ), l2duacf7_get_file_url( $c ) ), $args['fields']['multiple'] );
		$this->assertSame( '山田', $args['fields']['your-name'] );
		$this->assertSame( 'hash-x', $args['fields']['not-stored'] );
		// Contact Form 7 が外した欄は足さない.
		$this->assertArrayNotHasKey( 'missing', $args['fields'] );
	}

	/**
	 * 保存していないリクエストでは, 何も変えない.
	 *
	 * @return void
	 */
	public function test_replace_fields_without_stored() {
		$args = array( 'fields' => array( 'product-photo' => 'hash' ) );

		$this->assertSame( $args, l2duacf7_flamingo_replace_fields( $args ) );
	}

	/**
	 * 受信メッセージを保存したあと, メディアの親が受信メッセージになる.
	 *
	 * @return void
	 */
	public function test_set_parent() {
		$id      = $this->store();
		$inbound = $this->make_inbound();
		l2duacf7_stored_attachments( array( 'product-photo' => array( $id ) ) );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Contact Form 7 のフックを呼んで確かめる.
		do_action( 'wpcf7_after_flamingo', array( 'flamingo_inbound_id' => $inbound ) );

		$this->assertSame( $inbound, (int) get_post( $id )->post_parent );
	}

	/**
	 * 受信メッセージの保存に失敗した(ID が 0)ときは, 親を変えない.
	 *
	 * @return void
	 */
	public function test_set_parent_without_inbound() {
		$id = $this->store();
		l2duacf7_stored_attachments( array( 'product-photo' => array( $id ) ) );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Contact Form 7 のフックを呼んで確かめる.
		do_action( 'wpcf7_after_flamingo', array( 'flamingo_inbound_id' => 0 ) );

		$this->assertSame( 0, (int) get_post( $id )->post_parent );
	}

	/**
	 * 詳細画面では, ファイルの URL がサムネイルとリンクになる. ほかの値は変えない.
	 *
	 * @return void
	 */
	public function test_htmlize() {
		$id   = $this->store( '商品の写真.jpg' );
		$url  = l2duacf7_get_file_url( $id );
		$html = wp_kses_post( flamingo_htmlize( $url ) );

		// wp_kses_post() は & を &amp; にするので, 比べる側も同じ形にする.
		$this->assertStringContainsString( '<img src="' . esc_html( l2duacf7_get_image_src( $id )['url'] ) . '"', $html );
		$this->assertStringContainsString( 'href="' . esc_html( $url ) . '"', $html );
		$this->assertStringContainsString( '商品の写真.jpg</a>', $html );

		$this->assertSame( wpautop( esc_html( 'ふつうの値' ) ), flamingo_htmlize( 'ふつうの値' ) );
	}

	/**
	 * 値が配列(ファイルが複数)のときも, 要素ごとにサムネイルとリンクになる.
	 *
	 * @return void
	 */
	public function test_htmlize_array() {
		$a    = $this->store( 'a.jpg' );
		$b    = $this->store( 'b.jpg' );
		$html = flamingo_htmlize( array( l2duacf7_get_file_url( $a ), l2duacf7_get_file_url( $b ) ) );

		$this->assertSame( 2, substr_count( $html, '<img ' ) );
		$this->assertStringStartsWith( '<ul><li>', $html );
	}

	/**
	 * ゴミ箱に移しただけでは消さず, 完全に削除したら, このプラグインの子のメディアとファイルを消す.
	 *
	 * @return void
	 */
	public function test_delete_inbound() {
		$id      = $this->store();
		$inbound = $this->make_inbound();
		$file    = get_attached_file( $id );
		$thumb   = dirname( $file ) . '/' . wp_get_attachment_metadata( $id )['sizes']['thumbnail']['file'];
		wp_update_post(
			array(
				'ID'          => $id,
				'post_parent' => $inbound,
			)
		);

		// ほかのプラグインなどで, 手で親を付けたメディア. これは消さない.
		$other = self::factory()->attachment->create_object(
			array(
				'file'           => '2026/11/other.jpg',
				'post_mime_type' => 'image/jpeg',
				'post_parent'    => $inbound,
			)
		);

		wp_trash_post( $inbound );
		$this->assertNotNull( get_post( $id ) );
		$this->assertFileExists( $file );

		wp_delete_post( $inbound, true );
		$this->assertNull( get_post( $id ) );
		$this->assertFileDoesNotExist( $file );
		$this->assertFileDoesNotExist( $thumb );
		$this->assertNotNull( get_post( $other ) );
	}

	/**
	 * 受信メッセージでない投稿を削除しても, 子のメディアは消さない.
	 *
	 * @return void
	 */
	public function test_delete_other_post_type() {
		$id     = $this->store();
		$parent = self::factory()->post->create();
		wp_update_post(
			array(
				'ID'          => $id,
				'post_parent' => $parent,
			)
		);

		wp_delete_post( $parent, true );

		$this->assertNotNull( get_post( $id ) );
	}
}
