<?php
/**
 * Admin screen: matrix, per-product, per-rule, health and diagnostics views.
 *
 * @package Tivy_AOM
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin page controller and views.
 */
final class Tivy_AOM_Admin {

	const SLUG = 'tivy-add-ons-matrix';

	/**
	 * Hook suffix of our admin page.
	 *
	 * @var string
	 */
	private static $hook = '';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 99 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( TIVY_AOM_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Capability required to view the page.
	 *
	 * @return string
	 */
	public static function cap() {
		/**
		 * Filter the capability needed to view the matrix and download CSV.
		 *
		 * @param string $cap Capability. Default manage_woocommerce.
		 */
		return apply_filters( 'tivy_aom_capability', 'manage_woocommerce' );
	}

	/**
	 * Add the submenu page.
	 */
	public static function menu() {
		/**
		 * Filter the parent menu slug the page hangs under.
		 *
		 * @param string $parent Parent slug. Default woocommerce.
		 */
		$parent     = apply_filters( 'tivy_aom_parent_menu', 'woocommerce' );
		self::$hook = (string) add_submenu_page(
			$parent,
			__( 'Add-ons Matrix', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
			__( 'Add-ons Matrix', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
			self::cap(),
			self::SLUG,
			array( __CLASS__, 'page' )
		);
	}

	/**
	 * Enqueue CSS on our page only.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public static function assets( $hook ) {
		if ( ! self::$hook || $hook !== self::$hook ) {
			return;
		}
		wp_enqueue_style( 'tivy-aom-admin', TIVY_AOM_URL . 'assets/css/admin.css', array(), TIVY_AOM_VERSION );
	}

	/**
	 * "Open" link on the Plugins screen.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift(
			$links,
			sprintf(
				'<a href="%s">%s</a>',
				esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ),
				esc_html__( 'Open matrix', 'tivy-add-ons-matrix-for-yith-product-add-ons' )
			)
		);
		return $links;
	}

	/**
	 * Symbols and labels for how a rule reaches a product.
	 *
	 * @return array
	 */
	public static function how() {
		return array(
			'direct'   => array( '●', __( 'Assigned directly to product', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) ),
			'cat'      => array( '◐', __( 'Via product category', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) ),
			'tag'      => array( '◑', __( 'Via product tag', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) ),
			'all'      => array( '○', __( 'Via "All products"', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) ),
			'excluded' => array( '✕', __( 'Excluded by an exception', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) ),
		);
	}

	/* ------------------------------------------------------------------ *
	 * Request / filtering
	 * ------------------------------------------------------------------ */

	/**
	 * Read view/filter arguments from the query string.
	 *
	 * These only control which read-only data is displayed, so no nonce is needed.
	 *
	 * @return array
	 */
	public static function args() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only display filters.
		$args = array(
			'view'     => isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'matrix',
			'cat'      => isset( $_GET['cat'] ) ? absint( $_GET['cat'] ) : 0,
			's'        => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '',
			'disabled' => ! empty( $_GET['disabled'] ),
			'children' => ! empty( $_GET['children'] ),
			'drafts'   => ! empty( $_GET['drafts'] ),
			'hide'     => ! empty( $_GET['hide'] ),
			'pid'      => isset( $_GET['pid'] ) ? absint( $_GET['pid'] ) : 0,
			'bid'      => isset( $_GET['bid'] ) ? absint( $_GET['bid'] ) : 0,
		);
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return $args;
	}

	/**
	 * Drop empty values so URLs stay short.
	 *
	 * @param array $q Query args.
	 * @return array
	 */
	public static function clean( array $q ) {
		$out = array();
		foreach ( $q as $k => $v ) {
			if ( '' === $v || false === $v || 0 === $v || null === $v ) {
				continue;
			}
			$out[ $k ] = true === $v ? 1 : $v;
		}
		return $out;
	}

	/**
	 * URL to this page with the given args.
	 *
	 * @param array $args Current args.
	 * @param array $over Overrides.
	 * @return string
	 */
	public static function url( array $args, array $over = array() ) {
		$q         = self::clean( array_merge( $args, $over ) );
		$q['page'] = self::SLUG;
		return add_query_arg( $q, admin_url( 'admin.php' ) );
	}

	/**
	 * Products and rule columns visible under the current filters.
	 *
	 * @param array $d    Model.
	 * @param array $args Args.
	 * @return array array( rows, cols ).
	 */
	public static function visible( array $d, array $args ) {
		$cat_set = array();
		if ( $args['cat'] ) {
			$cat_set[ $args['cat'] ] = true;
			foreach ( $d['cats'] as $tid => $t ) {
				if ( in_array( $args['cat'], Tivy_AOM_Model::ancestors( $tid, $d['cats'] ), true ) ) {
					$cat_set[ $tid ] = true;
				}
			}
		}

		$rows = array();
		foreach ( $d['products'] as $pid => $p ) {
			if ( ! $args['drafts'] && 'publish' !== $p['status'] ) {
				continue;
			}
			if ( $cat_set && ! array_intersect_key( $cat_set, $d['prod_cats'][ $pid ] ?? array() ) ) {
				continue;
			}
			if ( '' !== $args['s'] && false === stripos( $p['title'], $args['s'] ) && (string) $pid !== $args['s'] ) {
				continue;
			}
			$rows[ $pid ] = $p;
		}

		$cols = self::used_cols( $d, $args, $rows );

		// Optionally drop products with no marks in any visible column, then re-check columns.
		if ( ! empty( $args['hide'] ) ) {
			foreach ( $rows as $pid => $p ) {
				if ( ! array_intersect_key( $d['matrix'][ $pid ] ?? array(), $cols ) ) {
					unset( $rows[ $pid ] );
				}
			}
			$cols = self::used_cols( $d, $args, $rows );
		}
		return array( $rows, $cols );
	}

	/**
	 * Rules with at least one mark against the given products.
	 *
	 * @param array $d    Model.
	 * @param array $args Args.
	 * @param array $rows Products.
	 * @return array
	 */
	private static function used_cols( array $d, array $args, array $rows ) {
		$cols = array();
		foreach ( $d['blocks'] as $bid => $b ) {
			if ( ! $b['enabled'] && ! $args['disabled'] ) {
				continue;
			}
			foreach ( $rows as $pid => $p ) {
				if ( isset( $d['matrix'][ $pid ][ $bid ] ) ) {
					$cols[ $bid ] = $b;
					break;
				}
			}
		}
		return $cols;
	}

	/**
	 * Number of enabled, non-excluded rules reaching a product.
	 *
	 * @param array $d   Model.
	 * @param int   $pid Product ID.
	 * @return int
	 */
	public static function applied_count( array $d, $pid ) {
		$n = 0;
		foreach ( $d['matrix'][ $pid ] ?? array() as $bid => $how ) {
			if ( 'excluded' !== $how && $d['blocks'][ $bid ]['enabled'] ) {
				++$n;
			}
		}
		return $n;
	}

	/* ------------------------------------------------------------------ *
	 * Page
	 * ------------------------------------------------------------------ */

	/**
	 * Render the page.
	 */
	public static function page() {
		if ( ! current_user_can( self::cap() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to view this page.', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) );
		}
		$args = self::args();
		$d    = Tivy_AOM_Model::load( $args['children'] );

		echo '<div class="wrap tivy-aom">';
		printf(
			'<h1>%s <span class="tw-sub">%s</span></h1>',
			esc_html__( 'YITH Add-ons Matrix', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
			esc_html__( 'read-only', 'tivy-add-ons-matrix-for-yith-product-add-ons' )
		);

		foreach ( $d['issues'] as $i ) {
			if ( 'error' === $i['level'] ) {
				printf( '<div class="notice notice-error inline"><p>%s</p></div>', esc_html( $i['msg'] ) );
			}
		}

		$warnings = 0;
		foreach ( $d['issues'] as $i ) {
			if ( 'info' !== $i['level'] ) {
				++$warnings;
			}
		}

		$tabs = array(
			'matrix' => __( 'Matrix', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
			/* translators: %d: number of rules. */
			'rules'  => sprintf( __( 'Rules (%d)', 'tivy-add-ons-matrix-for-yith-product-add-ons' ), count( $d['blocks'] ) ),
			/* translators: %d: number of warnings. */
			'health' => sprintf( __( 'Health (%d)', 'tivy-add-ons-matrix-for-yith-product-add-ons' ), $warnings ),
			'diag'   => __( 'Diagnostics', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
		);

		/**
		 * Filter the tabs. Add a key here and hook tivy_aom_view_{key} to render it.
		 *
		 * @param array $tabs Tab key => label.
		 * @param array $d    Model.
		 * @param array $args Current args.
		 */
		$tabs = apply_filters( 'tivy_aom_tabs', $tabs, $d, $args );

		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $k => $label ) {
			$active = ( $args['view'] === $k || ( 'product' === $args['view'] && 'matrix' === $k ) || ( 'rule' === $args['view'] && 'rules' === $k ) );
			printf(
				'<a class="nav-tab%s" href="%s">%s</a>',
				$active ? ' nav-tab-active' : '',
				esc_url(
					self::url(
						$args,
						array(
							'view' => $k,
							'pid'  => 0,
							'bid'  => 0,
						)
					)
				),
				esc_html( $label )
			);
		}
		echo '</nav>';

		switch ( $args['view'] ) {
			case 'product':
				self::view_product( $d, $args );
				break;
			case 'rule':
				self::view_rule( $d, $args );
				break;
			case 'rules':
				self::view_rules( $d, $args );
				break;
			case 'health':
				self::view_health( $d, $args );
				break;
			case 'diag':
				self::view_diag( $d );
				break;
			default:
				if ( 'matrix' !== $args['view'] && has_action( 'tivy_aom_view_' . $args['view'] ) ) {
					/**
					 * Render a custom tab added through tivy_aom_tabs.
					 *
					 * @param array $d    Model.
					 * @param array $args Current args.
					 */
					do_action( 'tivy_aom_view_' . $args['view'], $d, $args );
				} else {
					self::view_matrix( $d, $args );
				}
		}
		echo '</div>';
	}

	/**
	 * Filter form.
	 *
	 * @param array  $args Args.
	 * @param string $view Current view.
	 */
	private static function filters( array $args, $view ) {
		echo '<form method="get" class="tw-filters">';
		printf(
			'<input type="hidden" name="page" value="%s"><input type="hidden" name="view" value="%s">',
			esc_attr( self::SLUG ),
			esc_attr( $view )
		);
		echo '<label>' . esc_html__( 'Category', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) . ' ';
		wp_dropdown_categories(
			array(
				'taxonomy'        => 'product_cat',
				'name'            => 'cat',
				'selected'        => $args['cat'],
				'show_option_all' => __( 'All categories', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
				'hierarchical'    => true,
				'hide_empty'      => false,
				'orderby'         => 'name',
			)
		);
		echo '</label>';
		printf(
			'<label>%s <input type="search" name="s" value="%s" placeholder="%s"></label>',
			esc_html__( 'Product', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
			esc_attr( $args['s'] ),
			esc_attr__( 'name or ID', 'tivy-add-ons-matrix-for-yith-product-add-ons' )
		);
		printf(
			'<label><input type="checkbox" name="disabled" value="1" %s> %s</label>',
			checked( $args['disabled'], true, false ),
			esc_html__( 'Show disabled rules', 'tivy-add-ons-matrix-for-yith-product-add-ons' )
		);
		printf(
			'<label><input type="checkbox" name="drafts" value="1" %s> %s</label>',
			checked( $args['drafts'], true, false ),
			esc_html__( 'Include unpublished products', 'tivy-add-ons-matrix-for-yith-product-add-ons' )
		);
		printf(
			'<label title="%s"><input type="checkbox" name="hide" value="1" %s> %s</label>',
			esc_attr__( 'Hide products that no rule reaches, and rules that reach none of the listed products', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
			checked( $args['hide'], true, false ),
			esc_html__( 'Hide unused rows and columns', 'tivy-add-ons-matrix-for-yith-product-add-ons' )
		);
		printf(
			'<label title="%s"><input type="checkbox" name="children" value="1" %s> %s</label>',
			esc_attr__( 'Tick if YITH applies a category rule to products in its sub-categories too', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
			checked( $args['children'], true, false ),
			esc_html__( 'Category rules cover sub-categories', 'tivy-add-ons-matrix-for-yith-product-add-ons' )
		);
		submit_button( __( 'Filter', 'tivy-add-ons-matrix-for-yith-product-add-ons' ), 'secondary', '', false );
		echo '</form>';
	}

	/**
	 * Legend.
	 */
	private static function legend() {
		echo '<p class="tw-legend">';
		foreach ( self::how() as $k => $h ) {
			printf( '<span class="tw-%s">%s</span> %s &nbsp; ', esc_attr( $k ), esc_html( $h[0] ), esc_html( $h[1] ) );
		}
		printf(
			'<span class="tw-off">%s</span> = %s</p>',
			esc_html__( 'grey column', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
			esc_html__( 'disabled rule', 'tivy-add-ons-matrix-for-yith-product-add-ons' )
		);
	}

	/**
	 * Echo " (status)" for non-published products.
	 *
	 * @param string $status Post status.
	 */
	private static function status_suffix( $status ) {
		if ( 'publish' !== $status ) {
			echo ' <em>(' . esc_html( $status ) . ')</em>';
		}
	}

	/**
	 * Matrix view.
	 *
	 * @param array $d    Model.
	 * @param array $args Args.
	 */
	private static function view_matrix( array $d, array $args ) {
		self::filters( $args, 'matrix' );
		list( $rows, $cols ) = self::visible( $d, $args );

		$hidden_note = '';
		if ( $args['hide'] ) {
			list( $all_rows ) = self::visible( $d, array_merge( $args, array( 'hide' => false ) ) );
			$hidden           = count( $all_rows ) - count( $rows );
			if ( $hidden ) {
				$hidden_note = ' ' . sprintf(
					/* translators: %d: number of hidden products. */
					_n( '(%d unused product hidden)', '(%d unused products hidden)', $hidden, 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
					$hidden
				);
			}
		}

		printf(
			'<p>%s%s <a class="button" href="%s">%s</a></p>',
			wp_kses(
				sprintf(
					/* translators: 1: number of products, 2: number of rules. */
					__( '<strong>%1$d</strong> products × <strong>%2$d</strong> rules.', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
					count( $rows ),
					count( $cols )
				),
				array( 'strong' => array() )
			),
			esc_html( $hidden_note ),
			esc_url( Tivy_AOM_CSV::url( $args ) ),
			esc_html__( 'Download CSV', 'tivy-add-ons-matrix-for-yith-product-add-ons' )
		);
		self::legend();

		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No products match these filters.', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) . '</p>';
			return;
		}

		$how = self::how();

		echo '<div class="tw-scroll"><table class="tw-matrix"><thead><tr>';
		printf( '<th class="tw-pcol">%s</th><th class="tw-n">#</th>', esc_html__( 'Product', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) );
		foreach ( $cols as $bid => $b ) {
			$title = sprintf(
				/* translators: 1: rule ID, 2: rule name, 3: priority, 4: number of options. */
				_n( '#%1$d %2$s — priority %3$s, %4$d option', '#%1$d %2$s — priority %3$s, %4$d options', count( $b['addons'] ), 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
				$bid,
				$b['name'],
				$b['priority'],
				count( $b['addons'] )
			);
			printf(
				'<th class="tw-r%s" title="%s"><a href="%s"><span>#%d %s</span></a></th>',
				$b['enabled'] ? '' : ' tw-off',
				esc_attr( $title ),
				esc_url(
					self::url(
						$args,
						array(
							'view' => 'rule',
							'bid'  => $bid,
						)
					)
				),
				(int) $bid,
				esc_html( $b['name'] )
			);
		}
		echo '</tr></thead><tbody>';

		foreach ( $rows as $pid => $p ) {
			$cells = $d['matrix'][ $pid ] ?? array();
			printf(
				'<tr><th class="tw-pcol"><a href="%s">%s</a>',
				esc_url(
					self::url(
						$args,
						array(
							'view' => 'product',
							'pid'  => $pid,
						)
					)
				),
				esc_html( $p['title'] )
			);
			self::status_suffix( $p['status'] );
			printf( '</th><td class="tw-n">%d</td>', (int) self::applied_count( $d, $pid ) );

			foreach ( $cols as $bid => $b ) {
				$h = $cells[ $bid ] ?? '';
				if ( ! $h ) {
					echo '<td></td>';
					continue;
				}
				printf(
					'<td class="tw-%s%s" title="%s">%s</td>',
					esc_attr( $h ),
					$b['enabled'] ? '' : ' tw-off',
					esc_attr( $p['title'] . ' ← #' . $bid . ' ' . $b['name'] . ': ' . $how[ $h ][1] ),
					esc_html( $how[ $h ][0] )
				);
			}
			echo '</tr>';
		}
		echo '</tbody></table></div>';
	}

	/**
	 * Per-product view.
	 *
	 * @param array $d    Model.
	 * @param array $args Args.
	 */
	private static function view_product( array $d, array $args ) {
		$pid = $args['pid'];
		if ( ! isset( $d['products'][ $pid ] ) ) {
			echo '<p>' . esc_html__( 'Product not found.', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) . '</p>';
			return;
		}
		$p = $d['products'][ $pid ];
		printf(
			'<h2>%s <small>#%d · <a href="%s">%s</a> · <a href="%s" target="_blank" rel="noopener">%s</a></small></h2>',
			esc_html( $p['title'] ),
			(int) $pid,
			esc_url( (string) get_edit_post_link( $pid ) ),
			esc_html__( 'edit product', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
			esc_url( (string) get_permalink( $pid ) ),
			esc_html__( 'view', 'tivy-add-ons-matrix-for-yith-product-add-ons' )
		);

		$cats = array();
		foreach ( array_keys( $d['prod_cats'][ $pid ] ?? array() ) as $t ) {
			$cats[] = $d['cats'][ $t ]['name'] ?? $t;
		}
		printf(
			'<p>%s %s</p>',
			esc_html__( 'Categories:', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
			esc_html( $cats ? implode( ', ', $cats ) : '—' )
		);

		$refs = Tivy_AOM_Model::references( $d, $pid );
		echo '<h3>' . esc_html__( 'Where this product is referenced', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) . '</h3>';
		if ( $refs ) {
			printf(
				'<table class="widefat striped"><thead><tr><th>%s</th><th>%s</th><th>%s</th></tr></thead><tbody>',
				esc_html__( 'Rule', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
				esc_html__( 'Status', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
				esc_html__( 'Reference', 'tivy-add-ons-matrix-for-yith-product-add-ons' )
			);
			foreach ( $refs as $r ) {
				$b = $d['blocks'][ $r[0] ];
				printf(
					'<tr class="%s"><td><a href="%s">#%d %s</a></td><td>%s</td><td>%s</td></tr>',
					$b['enabled'] ? '' : 'tw-muted',
					esc_url(
						self::url(
							$args,
							array(
								'view' => 'rule',
								'bid'  => $r[0],
							)
						)
					),
					(int) $r[0],
					esc_html( $b['name'] ),
					$b['enabled'] ? esc_html__( 'Enabled', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) : esc_html__( 'Disabled', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
					esc_html( $r[1] )
				);
			}
			echo '</tbody></table>';
		} else {
			echo '<p>' . esc_html__( 'Not named in any rule\'s product lists, exclusions or add-on options.', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) . '</p>';
			self::raw_search( $pid );
		}

		echo '<h3>' . esc_html__( 'Rules shown on this product\'s page', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) . '</h3>';
		$cells = $d['matrix'][ $pid ] ?? array();
		if ( ! $cells ) {
			echo '<p><strong>' . esc_html__( 'No add-on rules reach this product.', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) . '</strong></p>';
			return;
		}

		$how = self::how();
		echo '<p>' . esc_html__( 'Rules in YITH priority order — this is what a customer sees, top to bottom (disabled and excluded rules shown for reference).', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) . '</p>';
		printf(
			'<table class="widefat striped"><thead><tr><th>%s</th><th>%s</th><th>%s</th><th>%s</th></tr></thead><tbody>',
			esc_html__( 'Rule', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
			esc_html__( 'Priority', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
			esc_html__( 'How', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
			esc_html__( 'Options in this rule', 'tivy-add-ons-matrix-for-yith-product-add-ons' )
		);
		foreach ( $d['blocks'] as $bid => $b ) {
			if ( ! isset( $cells[ $bid ] ) ) {
				continue;
			}
			$h     = $cells[ $bid ];
			$muted = ( 'excluded' === $h || ! $b['enabled'] );
			printf(
				'<tr class="%s"><td><a href="%s">#%d %s</a>%s</td><td>%s</td><td class="tw-%s">%s %s</td><td>%s</td></tr>',
				$muted ? 'tw-muted' : '',
				esc_url(
					self::url(
						$args,
						array(
							'view' => 'rule',
							'bid'  => $bid,
						)
					)
				),
				(int) $bid,
				esc_html( $b['name'] ),
				$b['enabled'] ? '' : ' <em>' . esc_html__( '(disabled)', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) . '</em>',
				esc_html( $b['priority'] ),
				esc_attr( $h ),
				esc_html( $how[ $h ][0] ),
				esc_html( $how[ $h ][1] ),
				esc_html( self::addon_list( $b ) )
			);
		}
		echo '</tbody></table>';
	}

	/**
	 * Fallback raw search output.
	 *
	 * @param int $pid Product ID.
	 */
	private static function raw_search( $pid ) {
		$hits = Tivy_AOM_Model::raw_search( $pid );
		if ( null === $hits ) {
			return;
		}
		if ( ! $hits ) {
			echo '<p class="tw-n">' . esc_html(
				sprintf(
					/* translators: %d: product ID. */
					__( 'Raw check: the ID %d does not appear anywhere in the add-ons table either.', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
					$pid
				)
			) . '</p>';
			return;
		}
		echo '<p>' . wp_kses(
			__( '<strong>Raw check:</strong> the ID does appear in the add-ons table, in a layout this page does not yet understand. These snippets show where:', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
			array( 'strong' => array() )
		) . '</p>';
		printf(
			'<table class="widefat striped"><thead><tr><th>%s</th><th>%s</th><th>%s</th><th>%s</th></tr></thead><tbody>',
			esc_html__( 'Add-on', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
			esc_html__( 'Rule', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
			esc_html__( 'Column', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
			esc_html__( 'Context', 'tivy-add-ons-matrix-for-yith-product-add-ons' )
		);
		foreach ( array_slice( $hits, 0, 20 ) as $h ) {
			printf(
				'<tr><td>%s</td><td>%s</td><td>%s</td><td><code class="tw-break">%s</code></td></tr>',
				esc_html( $h['addon'] ),
				esc_html( $h['rule'] ),
				esc_html( $h['column'] ),
				esc_html( $h['context'] )
			);
		}
		echo '</tbody></table>';
	}

	/**
	 * Comma list of a rule's add-ons.
	 *
	 * @param array $b Rule.
	 * @return string
	 */
	public static function addon_list( array $b ) {
		if ( ! $b['addons'] ) {
			return '—';
		}
		$out = array();
		foreach ( $b['addons'] as $a ) {
			$out[] = ( '' !== $a['title'] ? $a['title'] : sprintf( /* translators: %d: add-on ID. */ __( 'option #%d', 'tivy-add-ons-matrix-for-yith-product-add-ons' ), $a['id'] ) )
				. ( $a['type'] ? ' [' . $a['type'] . ']' : '' )
				. ( $a['enabled'] ? '' : ' ' . __( '(off)', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) );
		}
		return implode( ', ', $out );
	}

	/**
	 * Names for a list of IDs.
	 *
	 * @param array $ids     IDs.
	 * @param array $lookup  Lookup table.
	 * @param bool  $is_post Whether the lookup holds posts.
	 * @return string
	 */
	private static function names( array $ids, array $lookup, $is_post = false ) {
		if ( ! $ids ) {
			return '—';
		}
		$out = array();
		foreach ( $ids as $id ) {
			if ( ! isset( $lookup[ $id ] ) ) {
				/* translators: %d: ID. */
				$out[] = sprintf( __( '#%d (missing)', 'tivy-add-ons-matrix-for-yith-product-add-ons' ), $id );
			} elseif ( $is_post ) {
				$out[] = $lookup[ $id ]['post_title'] . ' (#' . $id . ( 'product_variation' === $lookup[ $id ]['post_type'] ? ', ' . __( 'variation', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) : '' ) . ')';
			} else {
				$out[] = $lookup[ $id ]['name'];
			}
		}
		return implode( ', ', $out );
	}

	/**
	 * All-rules list.
	 *
	 * @param array $d    Model.
	 * @param array $args Args.
	 */
	private static function view_rules( array $d, array $args ) {
		echo '<p>' . esc_html__( 'All rules in YITH priority order. Click a rule for full detail.', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) . '</p>';
		$heads = array(
			'#',
			__( 'Name', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
			__( 'Priority', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
			__( 'Status', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
			__( 'Applies to', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
			__( 'Exclusions', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
			__( 'Reaches', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
			__( 'Excluded', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
			__( 'Options', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
		);
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( $heads as $h ) {
			echo '<th>' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $d['blocks'] as $bid => $b ) {
			if ( 'all' === $b['mode'] ) {
				$applies = __( 'All products', 'tivy-add-ons-matrix-for-yith-product-add-ons' );
			} else {
				$parts = array();
				if ( $b['inc_products'] ) {
					/* translators: %d: count. */
					$parts[] = sprintf( _n( '%d product', '%d products', count( $b['inc_products'] ), 'tivy-add-ons-matrix-for-yith-product-add-ons' ), count( $b['inc_products'] ) );
				}
				if ( $b['inc_cats'] ) {
					/* translators: %d: count. */
					$parts[] = sprintf( _n( '%d category', '%d categories', count( $b['inc_cats'] ), 'tivy-add-ons-matrix-for-yith-product-add-ons' ), count( $b['inc_cats'] ) );
				}
				if ( $b['inc_tags'] ) {
					/* translators: %d: count. */
					$parts[] = sprintf( _n( '%d tag', '%d tags', count( $b['inc_tags'] ), 'tivy-add-ons-matrix-for-yith-product-add-ons' ), count( $b['inc_tags'] ) );
				}
				$applies = $parts ? implode( ', ', $parts ) : __( '— nothing —', 'tivy-add-ons-matrix-for-yith-product-add-ons' );
			}
			$exc = count( $b['exc_products'] ) + count( $b['exc_cats'] ) + count( $b['exc_tags'] );
			if ( $exc ) {
				$exc_text = $b['exc_switch'] ? (string) $exc : sprintf( /* translators: %d: count. */ __( '%d (switch off)', 'tivy-add-ons-matrix-for-yith-product-add-ons' ), $exc );
			} else {
				$exc_text = '—';
			}

			printf(
				'<tr class="%s"><td>%d</td><td><a href="%s">%s</a></td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%d</td><td>%d</td><td>%d</td></tr>',
				$b['enabled'] ? '' : 'tw-muted',
				(int) $bid,
				esc_url(
					self::url(
						$args,
						array(
							'view' => 'rule',
							'bid'  => $bid,
						)
					)
				),
				esc_html( $b['name'] ),
				esc_html( $b['priority'] ),
				$b['enabled'] ? esc_html__( 'Enabled', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) : esc_html__( 'Disabled', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
				esc_html( $applies ),
				esc_html( $exc_text ),
				(int) $b['hits'],
				(int) $b['excluded_hits'],
				count( $b['addons'] )
			);
		}
		echo '</tbody></table>';
	}

	/**
	 * Per-rule view.
	 *
	 * @param array $d    Model.
	 * @param array $args Args.
	 */
	private static function view_rule( array $d, array $args ) {
		$bid = $args['bid'];
		if ( ! isset( $d['blocks'][ $bid ] ) ) {
			echo '<p>' . esc_html__( 'Rule not found.', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) . '</p>';
			return;
		}
		$b = $d['blocks'][ $bid ];
		printf(
			'<h2>#%d %s <small><a href="%s">%s</a></small></h2>',
			(int) $bid,
			esc_html( $b['name'] ),
			esc_url( admin_url( 'admin.php?page=yith_wapo_panel&tab=blocks&block_id=' . $bid ) ),
			esc_html__( 'open in YITH', 'tivy-add-ons-matrix-for-yith-product-add-ons' )
		);

		$users = $b['users'] ? $b['users'] : '—';
		if ( $b['exclude_users'] ) {
			$users .= ' ' . __( '(with user exclusions)', 'tivy-add-ons-matrix-for-yith-product-add-ons' );
		}

		$rows = array(
			__( 'Status', 'tivy-add-ons-matrix-for-yith-product-add-ons' )            => $b['enabled'] ? __( 'Enabled', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) : __( 'Disabled', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
			__( 'Priority', 'tivy-add-ons-matrix-for-yith-product-add-ons' )          => $b['priority'],
			__( 'Product mode', 'tivy-add-ons-matrix-for-yith-product-add-ons' )      => $b['mode'] ? $b['mode'] : __( '(empty)', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
			__( 'Included products', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) => self::names( $b['inc_products'], $d['posts'], true ),
			__( 'Included categories', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) => self::names( $b['inc_cats'], $d['cats'] ),
			__( 'Included tags', 'tivy-add-ons-matrix-for-yith-product-add-ons' )     => self::names( $b['inc_tags'], $d['tags'] ),
			__( 'Exclude switch', 'tivy-add-ons-matrix-for-yith-product-add-ons' )    => $b['exc_switch'] ? __( 'On', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) : __( 'Off', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
			__( 'Excluded products', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) => self::names( $b['exc_products'], $d['posts'], true ),
			__( 'Excluded categories', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) => self::names( $b['exc_cats'], $d['cats'] ),
			__( 'Excluded tags', 'tivy-add-ons-matrix-for-yith-product-add-ons' )     => self::names( $b['exc_tags'], $d['tags'] ),
			__( 'Users', 'tivy-add-ons-matrix-for-yith-product-add-ons' )             => $users,
			__( 'Options', 'tivy-add-ons-matrix-for-yith-product-add-ons' )           => self::addon_list( $b ),
			__( 'Last updated', 'tivy-add-ons-matrix-for-yith-product-add-ons' )      => $b['updated'],
		);
		echo '<table class="widefat striped tw-kv"><tbody>';
		foreach ( $rows as $k => $v ) {
			printf( '<tr><th>%s</th><td>%s</td></tr>', esc_html( $k ), esc_html( (string) $v ) );
		}
		echo '</tbody></table>';

		$sold = array();
		foreach ( $b['addons'] as $a ) {
			foreach ( $a['refs'] as $o ) {
				$sold[ $o ] = Tivy_AOM_Model::addon_title( $a );
			}
		}
		if ( $sold ) {
			printf(
				'<h3>%s</h3><ul class="tw-cols">',
				esc_html(
					sprintf(
						/* translators: %d: number of products. */
						__( 'Products sold as options in this rule (%d)', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
						count( $sold )
					)
				)
			);
			foreach ( $sold as $o => $addon_title ) {
				$target = Tivy_AOM_Model::parent_id( $o, $d['posts'] );
				printf(
					'<li><a href="%s">%s</a> <em>%s</em></li>',
					esc_url(
						self::url(
							$args,
							array(
								'view' => 'product',
								'pid'  => $target,
							)
						)
					),
					esc_html( self::names( array( $o ), $d['posts'], true ) ),
					/* translators: %s: add-on title. */
					esc_html( sprintf( __( 'in "%s"', 'tivy-add-ons-matrix-for-yith-product-add-ons' ), $addon_title ) )
				);
			}
			echo '</ul>';
		}

		$reach = array();
		$excl  = array();
		foreach ( $d['products'] as $pid => $p ) {
			$h = $d['matrix'][ $pid ][ $bid ] ?? '';
			if ( 'excluded' === $h ) {
				$excl[ $pid ] = $p;
			} elseif ( $h ) {
				$reach[ $pid ] = array( $p, $h );
			}
		}

		$how = self::how();
		printf(
			'<h3>%s</h3>',
			esc_html(
				sprintf(
					/* translators: %d: number of products. */
					_n( 'Reaches %d product', 'Reaches %d products', count( $reach ), 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
					count( $reach )
				)
			)
		);
		if ( $reach ) {
			echo '<ul class="tw-cols">';
			foreach ( $reach as $pid => $r ) {
				printf(
					'<li><span class="tw-%s" title="%s">%s</span> <a href="%s">%s</a>',
					esc_attr( $r[1] ),
					esc_attr( $how[ $r[1] ][1] ),
					esc_html( $how[ $r[1] ][0] ),
					esc_url(
						self::url(
							$args,
							array(
								'view' => 'product',
								'pid'  => $pid,
							)
						)
					),
					esc_html( $r[0]['title'] )
				);
				self::status_suffix( $r[0]['status'] );
				echo '</li>';
			}
			echo '</ul>';
		}
		if ( $excl ) {
			printf(
				'<h3>%s</h3><ul class="tw-cols">',
				esc_html(
					sprintf(
						/* translators: %d: number of products. */
						_n( 'Excluded from %d product that would otherwise match', 'Excluded from %d products that would otherwise match', count( $excl ), 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
						count( $excl )
					)
				)
			);
			foreach ( $excl as $pid => $p ) {
				printf(
					'<li><span class="tw-excluded">✕</span> <a href="%s">%s</a></li>',
					esc_url(
						self::url(
							$args,
							array(
								'view' => 'product',
								'pid'  => $pid,
							)
						)
					),
					esc_html( $p['title'] )
				);
			}
			echo '</ul>';
		}
	}

	/**
	 * Health view.
	 *
	 * @param array $d    Model.
	 * @param array $args Args.
	 */
	private static function view_health( array $d, array $args ) {
		if ( ! $d['issues'] ) {
			echo '<p>' . esc_html__( 'No issues found.', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) . '</p>';
			return;
		}
		$order  = array(
			'error' => 0,
			'warn'  => 1,
			'info'  => 2,
		);
		$labels = array(
			'error' => __( 'Error', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
			'warn'  => __( 'Warning', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
			'info'  => __( 'Info', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
		);
		$issues = $d['issues'];
		usort(
			$issues,
			function ( $a, $b ) use ( $order ) {
				return $order[ $a['level'] ] <=> $order[ $b['level'] ];
			}
		);
		printf(
			'<table class="widefat striped"><thead><tr><th class="tw-lvl">%s</th><th>%s</th><th class="tw-lvl"></th></tr></thead><tbody>',
			esc_html__( 'Level', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
			esc_html__( 'Finding', 'tivy-add-ons-matrix-for-yith-product-add-ons' )
		);
		foreach ( $issues as $i ) {
			$link = '';
			if ( $i['bid'] && isset( $d['blocks'][ $i['bid'] ] ) ) {
				$link = self::url(
					$args,
					array(
						'view' => 'rule',
						'bid'  => $i['bid'],
					)
				);
			} elseif ( $i['pid'] ) {
				$link = self::url(
					$args,
					array(
						'view' => 'product',
						'pid'  => $i['pid'],
					)
				);
			}
			printf(
				'<tr><td class="tw-lvl-%s">%s</td><td>%s</td><td>%s</td></tr>',
				esc_attr( $i['level'] ),
				esc_html( $labels[ $i['level'] ] ?? $i['level'] ),
				esc_html( $i['msg'] ),
				$link ? '<a href="' . esc_url( $link ) . '">' . esc_html__( 'View', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) . '</a>' : ''
			);
		}
		echo '</tbody></table>';
	}

	/**
	 * Diagnostics view.
	 *
	 * @param array $d Model.
	 */
	private static function view_diag( array $d ) {
		echo '<p>' . esc_html__( 'Raw facts about how YITH has stored the rules — useful for checking this page interprets them correctly.', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) . '</p>';

		echo '<h3>' . esc_html__( 'product_association values', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) . '</h3><ul>';
		foreach ( $d['modes'] as $m => $n ) {
			printf( '<li><code>%s</code> × %d</li>', esc_html( '' === $m ? __( '(empty)', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) : $m ), (int) $n );
		}
		echo '</ul>';

		echo '<h3>' . esc_html__( 'blocks_assoc type values', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) . '</h3><ul>';
		foreach ( $d['types'] as $t => $n ) {
			printf( '<li><code>%s</code> × %d</li>', esc_html( $t ), (int) $n );
		}
		echo '</ul>';

		printf(
			'<h3>%s</h3><p><code>%s</code></p>',
			esc_html__( 'blocks_assoc columns used', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
			esc_html( (string) wp_json_encode( $d['assoc_cols'] ) )
		);
		printf(
			'<h3>%s</h3><p><code>%s</code></p>',
			esc_html__( 'addons table columns', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
			esc_html( implode( ', ', $d['addon_cols'] ) )
		);
		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: rules, 2: products, 3: categories. */
				__( '%1$d rules, %2$d products, %3$d categories.', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
				count( $d['blocks'] ),
				count( $d['products'] ),
				count( $d['cats'] )
			)
		) . '</p>';
		printf(
			'<p class="tw-n">%s</p>',
			esc_html(
				sprintf(
					/* translators: %s: plugin version. */
					__( 'Tivy Add-ons Matrix %s', 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
					TIVY_AOM_VERSION
				)
			)
		);
	}
}
