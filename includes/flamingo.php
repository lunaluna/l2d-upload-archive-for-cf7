<?php
/**
 * Flamingo との連携.
 *
 * - 受信メッセージのファイルの欄の値を, ハッシュ値からファイルの URL に置き換える.
 * - 保存したメディアの親(post_parent)を, 受信メッセージにする.
 * - 受信メッセージの詳細画面で, URL をサムネイルとリンクにして表示する.
 * - 受信メッセージを完全に削除したら, 子のメディアも削除する.
 *
 * どれも Flamingo や Contact Form 7 の Flamingo 連携が呼ぶフックに登録するだけなので,
 * Flamingo が無効なら何も起きない.
 *
 * @package L2D_Upload_Archive_For_CF7
 */

defined( 'ABSPATH' ) || exit;

/**
 * 受信メッセージの投稿タイプ.
 *
 * Flamingo の Flamingo_Inbound_Message::post_type と同じ値. Flamingo が無効なときも
 * 削除の判定で使うので, 定数で持つ.
 */
const L2DUACF7_INBOUND_POST_TYPE = 'flamingo_inbound';

/**
 * 受信メッセージに保存する欄の値を, ファイルの URL に置き換える.
 *
 * Contact Form 7 の Flamingo 連携(modules/flamingo.php の wpcf7_flamingo_submit())が,
 * Flamingo_Inbound_Message::add() の直前に呼ぶフィルター wpcf7_flamingo_inbound_message_parameters に登録する.
 * Contact Form 7 は, ファイルの欄の値を SHA-256 のハッシュ値にしている(submission.php の add_uploaded_file()).
 *
 * ファイルが 1 つなら文字列, 複数なら配列にする. CSV の出力・一覧の列・本文の検索に,
 * そのまま URL が出るようにするため. 保存できなかった欄は, ハッシュ値のまま残る.
 *
 * @param array $args 受信メッセージの内容.
 * @return array 置き換えたあとの内容.
 */
function l2duacf7_flamingo_replace_fields( $args ) {
	$stored = l2duacf7_stored_attachments();

	if ( empty( $stored ) || ! isset( $args['fields'] ) || ! is_array( $args['fields'] ) ) {
		return $args;
	}

	foreach ( $stored as $field => $attachment_ids ) {
		// do-not-store の欄などで, Contact Form 7 が値を外していれば, 足さない.
		if ( ! array_key_exists( $field, $args['fields'] ) ) {
			continue;
		}

		$urls = array_values( array_filter( array_map( 'l2duacf7_get_file_url', (array) $attachment_ids ) ) );

		if ( empty( $urls ) ) {
			continue;
		}

		$args['fields'][ $field ] = 1 === count( $urls ) ? $urls[0] : $urls;
	}

	return $args;
}
add_filter( 'wpcf7_flamingo_inbound_message_parameters', 'l2duacf7_flamingo_replace_fields' );

/**
 * 保存したメディアの親を, 受信メッセージにする.
 *
 * Contact Form 7 の Flamingo 連携が, 受信メッセージを保存したあとに呼ぶ wpcf7_after_flamingo に登録する.
 * 結果の flamingo_inbound_id に受信メッセージの ID が入る. 紐づけに独自の postmeta は使わない.
 *
 * 受信メッセージの保存に失敗した(ID が 0)ときは, 親は 0 のままにする.
 * メディアは残るが, 削除の連動は無い.
 *
 * @param array $result 送信の結果. flamingo_inbound_id を含む.
 * @return void
 */
function l2duacf7_flamingo_set_parent( $result ) {
	$inbound_id = isset( $result['flamingo_inbound_id'] ) ? absint( $result['flamingo_inbound_id'] ) : 0;

	if ( ! $inbound_id ) {
		return;
	}

	foreach ( l2duacf7_stored_attachments() as $attachment_ids ) {
		foreach ( (array) $attachment_ids as $attachment_id ) {
			wp_update_post(
				array(
					'ID'          => (int) $attachment_id,
					'post_parent' => $inbound_id,
				)
			);
		}
	}
}
add_action( 'wpcf7_after_flamingo', 'l2duacf7_flamingo_set_parent' );

/**
 * 受信メッセージの詳細画面で, ファイルの URL をサムネイルとリンクにする.
 *
 * Flamingo の flamingo_htmlize()(includes/formatting.php)が通すフィルターに登録する.
 * flamingo_htmlize() は値をエスケープして wpautop() を通したものを $result に渡す.
 * 値が配列のときは要素ごとにも呼ばれるので, ここでは文字列の値だけを見る.
 * 返した HTML は, 詳細画面で wp_kses_post() を通して表示される(admin/includes/meta-boxes.php).
 *
 * @param string $result HTML.
 * @param mixed  $value  欄の値.
 * @return string HTML.
 */
function l2duacf7_flamingo_htmlize( $result, $value ) {
	$attachment_id = l2duacf7_parse_file_url( $value );

	if ( ! $attachment_id ) {
		return $result;
	}

	$title = get_the_title( $attachment_id );
	$image = l2duacf7_get_image_src( $attachment_id, 'thumbnail' );
	$html  = '';

	if ( $image ) {
		$html .= sprintf(
			'<a href="%1$s" target="_blank" rel="noopener"><img src="%2$s" width="%3$d" height="%4$d" alt="%5$s" loading="lazy" /></a><br />',
			esc_url( $value ),
			esc_url( $image['url'] ),
			$image['width'],
			$image['height'],
			esc_attr( $title )
		);
	}

	$html .= sprintf(
		'<a href="%1$s" target="_blank" rel="noopener">%2$s</a>',
		esc_url( $value ),
		esc_html( $title )
	);

	return '<p>' . $html . '</p>';
}
add_filter( 'flamingo_htmlize', 'l2duacf7_flamingo_htmlize', 10, 2 );

/**
 * 受信メッセージを完全に削除するときに, 子のメディアのうち, このプラグインのものを削除する.
 *
 * コアの wp_delete_post() の中の before_delete_post に登録する. このフックは, 子のメディアの親を
 * 付け替える処理より前に呼ばれるので, まだ親が受信メッセージのままになっている
 * (WordPress 7.1 の post.php の wp_delete_post()).
 *
 * ゴミ箱を空にする・完全に削除する・プライバシーのデータ消去・スパムの定期削除は,
 * どれも Flamingo が wp_delete_post() を呼ぶので, ここを通る. ゴミ箱に移しただけのときは通らない.
 *
 * このプラグインのものでない子のメディア(手で親を付けたものなど)は削除しない.
 *
 * @param int     $post_id 削除する投稿の ID.
 * @param WP_Post $post    削除する投稿.
 * @return void
 */
function l2duacf7_delete_inbound_attachments( $post_id, $post = null ) {
	if ( ! $post instanceof WP_Post ) {
		$post = get_post( $post_id );
	}

	if ( ! $post || L2DUACF7_INBOUND_POST_TYPE !== $post->post_type ) {
		return;
	}

	$children = get_children(
		array(
			'post_parent' => (int) $post_id,
			'post_type'   => 'attachment',
			'fields'      => 'ids',
		)
	);

	foreach ( $children as $attachment_id ) {
		if ( l2duacf7_is_own_attachment( $attachment_id ) ) {
			// 第 2 引数を true にして, ゴミ箱を通さずにファイルごと消す.
			wp_delete_attachment( $attachment_id, true );
		}
	}
}
add_action( 'before_delete_post', 'l2duacf7_delete_inbound_attachments', 10, 2 );
