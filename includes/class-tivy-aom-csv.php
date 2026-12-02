<?php
/**
 * CSV export of the matrix, honouring the current filters.
 *
 * @package Tivy_AOM
 */

defined( 'ABSPATH' ) || exit;

/**
 * CSV download handler.
 */
final class Tivy_AOM_CSV {

	const ACTION = 'tivy_aom_csv';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'download' ) );
	}

	/**
	 * Nonced download URL for the current filters.
	 *
	 * @param array $args Current args.
	 * @return string
	 */
	public static function url( array $args ) {
		$q           = Tivy_AOM_Admin::clean( $args );
		$q['action'] = self::ACTION;
		unset( $q['view'], $q['pid'], $q['bid'] );
		return wp_nonce_url( add_query_arg( $q, admin_url( 'admin-post.php' ) ), self::ACTION );
	}

	/**
	 * Neutralise values a spreadsheet would treat as a formula.
	 *
	 * @param mixed $v Cell value.
	 * @return mixed
	 */
	private static function cell( $v ) {
		if ( is_string( $v ) && '' !== $v && in_array( $v[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
			return "'" . $v;
		}
		return $v;
	}

	/**
	 * Write one CSV row.
	 *
	 * @param resource $out  Output handle.
	 * @param array    $cols Values.
	 */
	private static function row( $out, array $cols ) {
		fputcsv( $out, array_map( array( __CLASS__, 'cell' ), $cols ), ',', '"', '' );
	}

	/**
	 * Stream the CSV.
	 */
	public static function download() {
		if ( ! current_user_can( Tivy_AOM_Admin::cap() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) );
		}
		check_admin_referer( self::ACTION );

		$args                = Tivy_AOM_Admin::args();
		$d                   = Tivy_AOM_Model::load( $args['children'] );
		list( $rows, $cols ) = Tivy_AOM_Admin::visible( $d, $args );

		$codes = array(
			'direct'   => 'P',
			'cat'      => 'C',
			'tag'      => 'T',
			'all'      => 'A',
			'excluded' => 'X',
		);

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="addons-matrix-' . gmdate( 'Y-m-d' ) . '.csv"' );

		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Streaming to php://output, not the filesystem.
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" ); // UTF-8 BOM so Excel reads accents correctly.

		$head = array(
			__( 'Product ID', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
			__( 'Product', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
			__( 'Status', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
			__( 'Categories', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
			__( 'Rules applied', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
		);
		foreach ( $cols as $bid => $b ) {
			$head[] = '#' . $bid . ' ' . $b['name'] . ( $b['enabled'] ? '' : ' ' . __( '(disabled)', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) );
		}
		self::row( $out, $head );

		foreach ( $rows as $pid => $p ) {
			$cells = $d['matrix'][ $pid ] ?? array();
			$cats  = array();
			foreach ( array_keys( $d['prod_cats'][ $pid ] ?? array() ) as $t ) {
				$cats[] = $d['cats'][ $t ]['name'] ?? $t;
			}
			$line = array( $pid, $p['title'], $p['status'], implode( ' | ', $cats ), Tivy_AOM_Admin::applied_count( $d, $pid ) );
			foreach ( $cols as $bid => $b ) {
				$line[] = isset( $cells[ $bid ] ) ? $codes[ $cells[ $bid ] ] : '';
			}
			self::row( $out, $line );
		}
		self::row( $out, array() );
		self::row( $out, array( __( 'Key: P = assigned to product, C = via category, T = via tag, A = all products, X = excluded', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) ) );
		fclose( $out );
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}
}
