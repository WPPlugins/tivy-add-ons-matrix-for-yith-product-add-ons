<?php
/**
 * Data model: reads YITH Product Add-Ons rules and resolves them against products.
 *
 * Everything here is read-only. No query in this file writes to the database.
 *
 * @package Tivy_AOM
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds the resolved rules × products model.
 */
final class Tivy_AOM_Model {

	/**
	 * Full table name for a YITH Add-Ons table.
	 *
	 * @param string $name Table suffix (blocks, blocks_assoc, addons).
	 * @return string
	 */
	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'yith_wapo_' . $name;
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Full table name.
	 * @return bool
	 */
	public static function table_exists( $table ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read-only schema check on a third-party table.
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;
	}

	/**
	 * First key matching a pattern, or a fallback.
	 *
	 * @param array  $keys     Candidate keys.
	 * @param string $pattern  Regex.
	 * @param string $fallback Fallback key.
	 * @return string
	 */
	private static function pick( array $keys, $pattern, $fallback ) {
		foreach ( $keys as $k ) {
			if ( preg_match( $pattern, $k ) ) {
				return $k;
			}
		}
		return $fallback;
	}

	/**
	 * Decode a stored value that may be serialized PHP or JSON.
	 *
	 * @param mixed $raw Stored value.
	 * @return array
	 */
	private static function decode( $raw ) {
		if ( is_array( $raw ) ) {
			return $raw;
		}
		$v = maybe_unserialize( $raw );
		if ( is_array( $v ) ) {
			return $v;
		}
		$j = json_decode( (string) $raw, true );
		return is_array( $j ) ? $j : array();
	}

	/**
	 * Record a health finding.
	 *
	 * @param array  $d     Model (by reference).
	 * @param string $level error|warn|info.
	 * @param string $msg   Message.
	 * @param int    $bid   Related rule ID, if any.
	 * @param int    $pid   Related product ID, if any.
	 */
	private static function issue( array &$d, $level, $msg, $bid = 0, $pid = 0 ) {
		$d['issues'][] = array(
			'level' => $level,
			'msg'   => $msg,
			'bid'   => (int) $bid,
			'pid'   => (int) $pid,
		);
	}

	/**
	 * Build the complete resolved model.
	 *
	 * @param bool $cat_children Treat a category rule as also covering its sub-categories.
	 * @return array
	 */
	public static function load( $cat_children ) {
		global $wpdb;

		$d = array(
			'blocks'     => array(),
			'products'   => array(),
			'posts'      => array(),
			'cats'       => array(),
			'tags'       => array(),
			'prod_cats'  => array(),
			'prod_tags'  => array(),
			'matrix'     => array(),
			'issues'     => array(),
			'types'      => array(),
			'modes'      => array(),
			'addon_cols' => array(),
			'assoc_cols' => array(),
			'ready'      => false,
		);

		$bt = self::table( 'blocks' );
		$at = self::table( 'blocks_assoc' );
		$ad = self::table( 'addons' );

		if ( ! self::table_exists( $bt ) ) {
			self::issue(
				$d,
				'error',
				/* translators: %s: database table name. */
				sprintf( __( 'YITH Product Add-Ons tables were not found (looked for %s). Is YITH Product Add-Ons installed and has it been activated at least once?', 'tivy-add-ons-matrix-for-yith-product-add-ons' ), $bt )
			);
			return apply_filters( 'tivy_aom_model', $d, $cat_children );
		}
		$d['ready'] = true;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read-only reporting over third-party tables; results are needed fresh on every view.

		/* --- Blocks (rules) --- */
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY priority ASC, id ASC', $bt ), ARRAY_A );
		foreach ( (array) $rows as $r ) {
			$id   = (int) $r['id'];
			$mode = strtolower( trim( (string) ( $r['product_association'] ?? '' ) ) );

			$d['modes'][ $mode ] = ( $d['modes'][ $mode ] ?? 0 ) + 1;

			$name = trim( (string) ( $r['name'] ?? '' ) );

			$d['blocks'][ $id ] = array(
				'id'            => $id,
				/* translators: %d: rule ID. */
				'name'          => '' !== $name ? $name : sprintf( __( '(unnamed #%d)', 'tivy-add-ons-matrix-for-yith-product-add-ons' ), $id ),
				'priority'      => (float) ( $r['priority'] ?? 0 ),
				'enabled'       => 1 === (int) ( $r['visibility'] ?? 1 ),
				'mode'          => $mode,
				'exc_switch'    => ! empty( $r['exclude_products'] ),
				'users'         => (string) ( $r['user_association'] ?? '' ),
				'exclude_users' => ! empty( $r['exclude_users'] ),
				'updated'       => $r['last_update'] ?? '',
				'inc_products'  => array(),
				'inc_cats'      => array(),
				'inc_tags'      => array(),
				'exc_products'  => array(),
				'exc_cats'      => array(),
				'exc_tags'      => array(),
				'other'         => array(),
				'addons'        => array(),
				'hits'          => 0,
				'excluded_hits' => 0,
			);
		}

		/* --- Associations --- */
		if ( self::table_exists( $at ) ) {
			$arows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', $at ), ARRAY_A );
			if ( $arows ) {
				$keys = array_keys( $arows[0] );
				$rk   = self::pick( $keys, '/rule|block/i', $keys[0] );
				$ok   = self::pick( $keys, '/object/i', $keys[1] ?? $keys[0] );
				$tk   = self::pick( $keys, '/type/i', $keys[2] ?? $keys[0] );

				$d['assoc_cols'] = array(
					'rule'   => $rk,
					'object' => $ok,
					'type'   => $tk,
				);

				foreach ( $arows as $a ) {
					$bid  = (int) $a[ $rk ];
					$obj  = (int) $a[ $ok ];
					$type = strtolower( (string) $a[ $tk ] );

					$d['types'][ $type ] = ( $d['types'][ $type ] ?? 0 ) + 1;

					if ( ! isset( $d['blocks'][ $bid ] ) ) {
						self::issue(
							$d,
							'warn',
							/* translators: 1: rule ID, 2: association type, 3: object ID. */
							sprintf( __( 'Association row points to rule #%1$d, which no longer exists (%2$s %3$d).', 'tivy-add-ons-matrix-for-yith-product-add-ons' ), $bid, $type, $obj )
						);
						continue;
					}

					$excl = (bool) preg_match( '/excl/', $type );
					if ( false !== strpos( $type, 'cat' ) ) {
						$bucket = 'cats';
					} elseif ( false !== strpos( $type, 'tag' ) ) {
						$bucket = 'tags';
					} elseif ( false !== strpos( $type, 'prod' ) ) {
						$bucket = 'products';
					} else {
						$d['blocks'][ $bid ]['other'][] = $type . ':' . $obj;
						continue;
					}
					$d['blocks'][ $bid ][ ( $excl ? 'exc_' : 'inc_' ) . $bucket ][] = $obj;
				}
			}
		}

		/* --- Add-ons (options inside each rule) --- */
		if ( self::table_exists( $ad ) ) {
			$cols            = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $ad ) );
			$d['addon_cols'] = $cols;
			$bk              = self::pick( $cols, '/^block_id$|block/i', '' );

			if ( $bk ) {
				if ( in_array( 'priority', $cols, true ) ) {
					$adds = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY priority ASC, id ASC', $ad ), ARRAY_A );
				} else {
					$adds = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id ASC', $ad ), ARRAY_A );
				}

				foreach ( (array) $adds as $a ) {
					$bid = (int) $a[ $bk ];
					if ( ! isset( $d['blocks'][ $bid ] ) ) {
						continue;
					}
					$s     = self::decode( $a['settings'] ?? '' );
					$title = '';
					foreach ( array( 'title', 'addon_title', 'label', 'name' ) as $tkey ) {
						if ( ! empty( $s[ $tkey ] ) && is_string( $s[ $tkey ] ) ) {
							$title = $s[ $tkey ];
							break;
						}
					}
					$type = (string) ( $a['type'] ?? ( $s['type'] ?? '' ) );

					// Scan every stored column (settings, options, …), not just settings.
					$refs = array();
					foreach ( $a as $col => $val ) {
						if ( in_array( $col, array( 'id', $bk, 'priority', 'visibility' ), true ) ) {
							continue;
						}
						$decoded = self::decode( $val );
						if ( $decoded ) {
							self::product_refs( $decoded, false !== stripos( $col, 'product' ), $refs );
						}
					}

					$d['blocks'][ $bid ]['addons'][] = array(
						'id'      => (int) $a['id'],
						'title'   => wp_strip_all_tags( $title ),
						'type'    => $type,
						'enabled' => ! isset( $a['visibility'] ) || 1 === (int) $a['visibility'],
						'refs'    => array_keys( $refs ),
					);
				}
			}
		}

		/* --- Products --- */
		$posts = $wpdb->get_results(
			"SELECT ID, post_title, post_status, post_type, post_parent FROM {$wpdb->posts}
			 WHERE post_type IN ('product','product_variation') AND post_status NOT IN ('auto-draft','inherit')",
			ARRAY_A
		);
		foreach ( (array) $posts as $p ) {
			$pid                = (int) $p['ID'];
			$d['posts'][ $pid ] = $p;
			if ( 'product' === $p['post_type'] && 'trash' !== $p['post_status'] ) {
				$d['products'][ $pid ] = array(
					'id'     => $pid,
					'title'  => $p['post_title'],
					'status' => $p['post_status'],
				);
			}
		}
		uasort(
			$d['products'],
			function ( $a, $b ) {
				return strcasecmp( $a['title'], $b['title'] );
			}
		);

		/* --- Terms --- */
		foreach ( array( 'product_cat' => 'cats', 'product_tag' => 'tags' ) as $tax => $key ) {
			$terms = get_terms(
				array(
					'taxonomy'   => $tax,
					'hide_empty' => false,
				)
			);
			if ( ! is_wp_error( $terms ) ) {
				foreach ( $terms as $t ) {
					$d[ $key ][ (int) $t->term_id ] = array(
						'name'   => $t->name,
						'parent' => (int) $t->parent,
					);
				}
			}
		}

		$rels = $wpdb->get_results(
			"SELECT tr.object_id, tt.term_id, tt.taxonomy FROM {$wpdb->term_relationships} tr
			 JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
			 WHERE tt.taxonomy IN ('product_cat','product_tag')",
			ARRAY_A
		);

		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		foreach ( (array) $rels as $r ) {
			$key = 'product_cat' === $r['taxonomy'] ? 'prod_cats' : 'prod_tags';
			$d[ $key ][ (int) $r['object_id'] ][ (int) $r['term_id'] ] = true;
		}

		if ( $cat_children ) {
			foreach ( $d['prod_cats'] as $pid => $set ) {
				foreach ( array_keys( $set ) as $tid ) {
					foreach ( self::ancestors( $tid, $d['cats'] ) as $anc ) {
						$d['prod_cats'][ $pid ][ $anc ] = true;
					}
				}
			}
		}

		/* --- Resolve each rule against each product --- */
		foreach ( $d['blocks'] as $bid => &$b ) {
			// Variation IDs in product lists apply to their parent product.
			$inc_p = array();
			foreach ( $b['inc_products'] as $o ) {
				$inc_p[ self::parent_id( $o, $d['posts'] ) ] = true;
			}
			$exc_p = array();
			foreach ( $b['exc_products'] as $o ) {
				$exc_p[ self::parent_id( $o, $d['posts'] ) ] = true;
			}
			$inc_c = array_fill_keys( $b['inc_cats'], true );
			$inc_t = array_fill_keys( $b['inc_tags'], true );
			$exc_c = array_fill_keys( $b['exc_cats'], true );
			$exc_t = array_fill_keys( $b['exc_tags'], true );
			$all   = ( 'all' === $b['mode'] );

			foreach ( $d['products'] as $pid => $p ) {
				$cats = $d['prod_cats'][ $pid ] ?? array();
				$tags = $d['prod_tags'][ $pid ] ?? array();

				if ( isset( $inc_p[ $pid ] ) ) {
					$how = 'direct';
				} elseif ( array_intersect_key( $inc_c, $cats ) ) {
					$how = 'cat';
				} elseif ( array_intersect_key( $inc_t, $tags ) ) {
					$how = 'tag';
				} elseif ( $all ) {
					$how = 'all';
				} else {
					continue;
				}

				if ( $b['exc_switch'] && ( isset( $exc_p[ $pid ] ) || array_intersect_key( $exc_c, $cats ) || array_intersect_key( $exc_t, $tags ) ) ) {
					$how = 'excluded';
					++$b['excluded_hits'];
				} else {
					++$b['hits'];
				}
				$d['matrix'][ $pid ][ $bid ] = $how;
			}
		}
		unset( $b );

		self::health( $d );

		/**
		 * Filter the resolved model before it is displayed or exported.
		 *
		 * @param array $d            Model.
		 * @param bool  $cat_children Whether category rules cover sub-categories.
		 */
		return apply_filters( 'tivy_aom_model', $d, $cat_children );
	}

	/**
	 * Collect product IDs mentioned in an add-on's settings. Only values sitting
	 * under a key containing "product" count, so prices and sizes are ignored.
	 *
	 * @param mixed $node           Current node.
	 * @param bool  $in_product_key Whether an ancestor key mentions "product".
	 * @param array $out            Collected IDs (by reference).
	 */
	private static function product_refs( $node, $in_product_key, array &$out ) {
		if ( is_array( $node ) ) {
			foreach ( $node as $k => $v ) {
				self::product_refs( $v, $in_product_key || ( is_string( $k ) && false !== stripos( $k, 'product' ) ), $out );
			}
			return;
		}
		if ( ! $in_product_key || is_bool( $node ) || null === $node || is_object( $node ) ) {
			return;
		}
		foreach ( preg_split( '/[\s,]+/', (string) $node ) as $part ) {
			if ( ctype_digit( $part ) && (int) $part > 0 ) {
				$out[ (int) $part ] = true;
			}
		}
	}

	/**
	 * Every place a product (or one of its variations) is named in the rules.
	 *
	 * @param array $d   Model.
	 * @param int   $pid Product ID.
	 * @return array List of array( rule_id, description ).
	 */
	public static function references( array $d, $pid ) {
		$ids = array( $pid => true );
		foreach ( $d['posts'] as $id => $p ) {
			if ( 'product_variation' === $p['post_type'] && (int) $p['post_parent'] === $pid ) {
				$ids[ $id ] = true;
			}
		}
		$label = function ( $id ) use ( $pid, $d ) {
			/* translators: %s: variation title. */
			return $id === $pid ? '' : ' ' . sprintf( __( '(variation: %s)', 'tivy-add-ons-matrix-for-yith-product-add-ons' ), $d['posts'][ $id ]['post_title'] );
		};

		$out = array();
		foreach ( $d['blocks'] as $bid => $b ) {
			foreach ( $b['inc_products'] as $o ) {
				if ( isset( $ids[ $o ] ) ) {
					$out[] = array( $bid, __( 'Listed in the rule\'s products', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) . $label( $o ) );
				}
			}
			foreach ( $b['exc_products'] as $o ) {
				if ( isset( $ids[ $o ] ) ) {
					$out[] = array(
						$bid,
						__( 'Listed as an exclusion', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) . $label( $o )
						. ( $b['exc_switch'] ? '' : ' — ' . __( 'Exclude switch is off, so ignored', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) ),
					);
				}
			}
			foreach ( $b['addons'] as $a ) {
				foreach ( $a['refs'] as $o ) {
					if ( isset( $ids[ $o ] ) ) {
						$out[] = array(
							$bid,
							/* translators: %s: add-on title. */
							sprintf( __( 'Sold as an option in add-on "%s"', 'tivy-add-ons-matrix-for-yith-product-add-ons' ), self::addon_title( $a ) )
							. ( $a['type'] ? ' [' . $a['type'] . ']' : '' )
							. $label( $o )
							. ( $a['enabled'] ? '' : ' ' . __( '(add-on off)', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) ),
						);
					}
				}
			}
		}
		return $out;
	}

	/**
	 * Fallback: plain-text search of the add-ons table for an ID, with context snippets.
	 *
	 * @param int $pid Product ID.
	 * @return array|null Null if the table is missing, else list of hits.
	 */
	public static function raw_search( $pid ) {
		global $wpdb;
		$ad = self::table( 'addons' );
		if ( ! self::table_exists( $ad ) ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read-only diagnostic search of a third-party table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', $ad ), ARRAY_A );
		$hits = array();
		$pid  = (int) $pid;
		foreach ( (array) $rows as $r ) {
			foreach ( $r as $col => $val ) {
				$val = (string) $val;
				if ( preg_match_all( '/(?<!\d)' . $pid . '(?!\d)/', $val, $m, PREG_OFFSET_CAPTURE ) ) {
					foreach ( $m[0] as $hit ) {
						$start  = max( 0, $hit[1] - 90 );
						$hits[] = array(
							'addon'   => $r['id'] ?? '?',
							'rule'    => $r['block_id'] ?? '?',
							'column'  => $col,
							'context' => ( $start ? '…' : '' ) . substr( $val, $start, 180 ) . '…',
						);
					}
				}
			}
		}
		return $hits;
	}

	/**
	 * Display title for an add-on.
	 *
	 * @param array $a Add-on.
	 * @return string
	 */
	public static function addon_title( array $a ) {
		return '' !== $a['title'] ? $a['title'] : '#' . $a['id'];
	}

	/**
	 * Parent product ID for a variation, or the ID itself.
	 *
	 * @param int   $id    Post ID.
	 * @param array $posts Post lookup.
	 * @return int
	 */
	public static function parent_id( $id, $posts ) {
		if ( isset( $posts[ $id ] ) && 'product_variation' === $posts[ $id ]['post_type'] ) {
			return (int) $posts[ $id ]['post_parent'];
		}
		return (int) $id;
	}

	/**
	 * Ancestor term IDs.
	 *
	 * @param int   $tid   Term ID.
	 * @param array $terms Term lookup.
	 * @return int[]
	 */
	public static function ancestors( $tid, $terms ) {
		$out  = array();
		$seen = array();
		while ( isset( $terms[ $tid ] ) && $terms[ $tid ]['parent'] && ! isset( $seen[ $tid ] ) ) {
			$seen[ $tid ] = true;
			$tid          = $terms[ $tid ]['parent'];
			$out[]        = $tid;
		}
		return $out;
	}

	/**
	 * Health checks.
	 *
	 * @param array $d Model (by reference).
	 */
	private static function health( array &$d ) {
		foreach ( $d['blocks'] as $bid => $b ) {
			$label = '#' . $b['id'] . ' ' . $b['name'];

			if ( ! $b['enabled'] ) {
				/* translators: %s: rule label. */
				self::issue( $d, 'info', sprintf( __( '%s is disabled.', 'tivy-add-ons-matrix-for-yith-product-add-ons' ), $label ), $bid );
			}
			if ( $b['enabled'] && 0 === $b['hits'] ) {
				/* translators: %s: rule label. */
				self::issue( $d, 'warn', sprintf( __( '%s is enabled but reaches no current products.', 'tivy-add-ons-matrix-for-yith-product-add-ons' ), $label ), $bid );
			}
			if ( ! $b['exc_switch'] && ( $b['exc_products'] || $b['exc_cats'] || $b['exc_tags'] ) ) {
				/* translators: %s: rule label. */
				self::issue( $d, 'warn', sprintf( __( '%s has exclusions saved but the Exclude switch is off, so they are ignored.', 'tivy-add-ons-matrix-for-yith-product-add-ons' ), $label ), $bid );
			}
			if ( $b['exc_switch'] && ! $b['exc_products'] && ! $b['exc_cats'] && ! $b['exc_tags'] ) {
				/* translators: %s: rule label. */
				self::issue( $d, 'info', sprintf( __( '%s has Exclude switched on but no exclusions listed.', 'tivy-add-ons-matrix-for-yith-product-add-ons' ), $label ), $bid );
			}
			if ( 'all' !== $b['mode'] && ! $b['inc_products'] && ! $b['inc_cats'] && ! $b['inc_tags'] ) {
				/* translators: 1: rule label, 2: stored product association mode. */
				self::issue( $d, 'warn', sprintf( __( '%1$s is not set to All products and has no products, categories or tags assigned (mode: \'%2$s\').', 'tivy-add-ons-matrix-for-yith-product-add-ons' ), $label, $b['mode'] ), $bid );
			}
			if ( ! $b['addons'] && $d['addon_cols'] ) {
				/* translators: %s: rule label. */
				self::issue( $d, 'warn', sprintf( __( '%s contains no add-on options.', 'tivy-add-ons-matrix-for-yith-product-add-ons' ), $label ), $bid );
			}
			if ( $b['users'] && ! in_array( strtolower( $b['users'] ), array( 'all', 'everyone', '' ), true ) ) {
				$msg = $b['exclude_users']
					/* translators: 1: rule label, 2: stored user association. */
					? __( '%1$s is limited by user association (\'%2$s\', with user exclusions).', 'tivy-add-ons-matrix-for-yith-product-add-ons' )
					/* translators: 1: rule label, 2: stored user association. */
					: __( '%1$s is limited by user association (\'%2$s\').', 'tivy-add-ons-matrix-for-yith-product-add-ons' );
				self::issue( $d, 'info', sprintf( $msg, $label, $b['users'] ), $bid );
			}

			foreach ( array( 'inc_products', 'exc_products' ) as $k ) {
				$bad = array();
				foreach ( $b[ $k ] as $o ) {
					if ( ! isset( $d['posts'][ $o ] ) ) {
						/* translators: %d: post ID. */
						$bad[] = sprintf( __( '%d (missing)', 'tivy-add-ons-matrix-for-yith-product-add-ons' ), $o );
					} elseif ( 'trash' === $d['posts'][ $o ]['post_status'] ) {
						/* translators: %d: post ID. */
						$bad[] = sprintf( __( '%d (in trash)', 'tivy-add-ons-matrix-for-yith-product-add-ons' ), $o );
					}
				}
				if ( $bad ) {
					$msg = 'inc_products' === $k
						/* translators: 1: rule label, 2: list of IDs. */
						? __( '%1$s has included product IDs that no longer exist: %2$s', 'tivy-add-ons-matrix-for-yith-product-add-ons' )
						/* translators: 1: rule label, 2: list of IDs. */
						: __( '%1$s has excluded product IDs that no longer exist: %2$s', 'tivy-add-ons-matrix-for-yith-product-add-ons' );
					self::issue( $d, 'warn', sprintf( $msg, $label, implode( ', ', $bad ) ), $bid );
				}
			}
			foreach ( array( 'inc_cats', 'exc_cats' ) as $k ) {
				$bad = array();
				foreach ( $b[ $k ] as $t ) {
					if ( ! isset( $d['cats'][ $t ] ) ) {
						$bad[] = $t;
					}
				}
				if ( $bad ) {
					$msg = 'inc_cats' === $k
						/* translators: 1: rule label, 2: list of IDs. */
						? __( '%1$s has included category IDs that no longer exist: %2$s', 'tivy-add-ons-matrix-for-yith-product-add-ons' )
						/* translators: 1: rule label, 2: list of IDs. */
						: __( '%1$s has excluded category IDs that no longer exist: %2$s', 'tivy-add-ons-matrix-for-yith-product-add-ons' );
					self::issue( $d, 'warn', sprintf( $msg, $label, implode( ', ', $bad ) ), $bid );
				}
			}
			if ( $b['other'] ) {
				/* translators: 1: rule label, 2: list of association types. */
				self::issue( $d, 'info', sprintf( __( '%1$s has association types this page does not interpret: %2$s', 'tivy-add-ons-matrix-for-yith-product-add-ons' ), $label, implode( ', ', $b['other'] ) ), $bid );
			}
		}

		// Products sold as an option in more than one rule.
		$sold = array();
		foreach ( $d['blocks'] as $bid => $b ) {
			foreach ( $b['addons'] as $a ) {
				foreach ( $a['refs'] as $o ) {
					$target                    = self::parent_id( $o, $d['posts'] );
					$sold[ $target ][ $bid ][] = self::addon_title( $a );
				}
			}
		}
		foreach ( $sold as $target => $rules ) {
			if ( count( $rules ) < 2 ) {
				continue;
			}
			$name  = isset( $d['posts'][ $target ] ) ? $d['posts'][ $target ]['post_title'] : __( '(missing product)', 'tivy-add-ons-matrix-for-yith-product-add-ons' );
			$parts = array();
			foreach ( $rules as $bid => $titles ) {
				$b       = $d['blocks'][ $bid ];
				$parts[] = '#' . $bid . ' ' . $b['name'] . ' ("' . implode( '", "', array_unique( $titles ) ) . '")' . ( $b['enabled'] ? '' : ' [' . __( 'disabled', 'tivy-add-ons-matrix-for-yith-product-add-ons' ) . ']' );
			}
			self::issue(
				$d,
				'warn',
				/* translators: 1: product name, 2: product ID, 3: number of rules, 4: list of rules. */
				sprintf( __( 'Product "%1$s" (#%2$d) is sold as an option in %3$d rules: %4$s.', 'tivy-add-ons-matrix-for-yith-product-add-ons' ), $name, $target, count( $rules ), implode( '; ', $parts ) ),
				0,
				isset( $d['products'][ $target ] ) ? $target : 0
			);
		}

		// Products with nothing, and products seeing the same option title from two rules.
		$none = array();
		foreach ( $d['products'] as $pid => $p ) {
			if ( 'publish' !== $p['status'] ) {
				continue;
			}
			$titles = array();
			$any    = false;
			foreach ( $d['matrix'][ $pid ] ?? array() as $bid => $how ) {
				$b = $d['blocks'][ $bid ];
				if ( 'excluded' === $how || ! $b['enabled'] ) {
					continue;
				}
				$any = true;
				foreach ( $b['addons'] as $a ) {
					if ( $a['enabled'] && '' !== $a['title'] ) {
						$titles[ strtolower( trim( $a['title'] ) ) ][ $bid ] = $a['title'];
					}
				}
			}
			if ( ! $any ) {
				$none[] = $p['title'] . ' (#' . $pid . ')';
			}
			foreach ( $titles as $set ) {
				if ( count( $set ) > 1 ) {
					$rule_list = implode(
						', ',
						array_map(
							function ( $i ) {
								return '#' . $i;
							},
							array_keys( $set )
						)
					);
					self::issue(
						$d,
						'warn',
						/* translators: 1: product name, 2: product ID, 3: option title, 4: list of rule IDs. */
						sprintf( __( 'Product "%1$s" (#%2$d) gets option "%3$s" from rules %4$s.', 'tivy-add-ons-matrix-for-yith-product-add-ons' ), $p['title'], $pid, reset( $set ), $rule_list ),
						0,
						$pid
					);
				}
			}
		}
		if ( $none ) {
			self::issue(
				$d,
				'info',
				sprintf(
					/* translators: 1: number of products, 2: list of products. */
					_n( '%1$d published product gets no add-ons: %2$s', '%1$d published products get no add-ons: %2$s', count( $none ), 'tivy-add-ons-matrix-for-yith-product-add-ons' ),
					count( $none ),
					implode( '; ', $none )
				)
			);
		}
	}
}
