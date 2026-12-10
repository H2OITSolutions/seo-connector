<?php
/**
 * The operation allowlist. Pure PHP, no WordPress calls, so it can be tested on its own (tests/vectors-test.php).
 * It must accept exactly what bin/apply-gate.py parse_cmd accepts; connectors/vectors.json is checked against both.
 */
if ( ! function_exists( 'seo_ap_val_ok' ) ) {

	function seo_ap_val_ok( $v ) {
		return is_string( $v ) && seo_ap_len( $v ) <= 2000 && ! preg_match( '/[\x00-\x1f\x7f]/', $v );
	}

	function seo_ap_len( $v ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $v, 'UTF-8' ) : strlen( $v );
	}

	function seo_ap_digits( $v ) {
		return is_string( $v ) && 1 === preg_match( '/^[0-9]+$/', $v );
	}

	function seo_ap_key_ok( $k ) {
		return is_string( $k ) && 1 === preg_match( '/^(_wds_[a-z0-9_-]+|_wp_attachment_image_alt|_seo_autopilot_test[0-9]*)$/D', $k );
	}

	function seo_ap_optkey_ok( $k ) {
		return is_string( $k ) && 1 === preg_match( '/^[A-Za-z0-9_-]+$/D', $k );
	}

	/**
	 * @param array  $a               Arguments after "wp".
	 * @param array  $allowed_options Option names that may be read or patched.
	 * @param string $posts_table     The site's posts table name.
	 * @return array|null Operation descriptor, or null when the command is not allowed.
	 */
	function seo_ap_parse( $a, $allowed_options, $posts_table ) {
		if ( ! is_array( $a ) || ! $a || array_values( $a ) !== $a ) {
			return null;
		}
		foreach ( $a as $x ) {
			if ( ! is_string( $x ) ) {
				return null;
			}
		}
		$n      = count( $a );
		$read_f = array( 'post_title', 'post_excerpt', 'post_author', 'post_name', 'post_status', 'post_type', 'post_content' );
		$h3     = array_slice( $a, 0, 3 );
		$h2     = array_slice( $a, 0, 2 );

		if ( array( 'post', 'meta', 'update' ) === $h3 && 6 === $n ) {
			return ( seo_ap_digits( $a[3] ) && seo_ap_key_ok( $a[4] ) && seo_ap_val_ok( $a[5] ) )
				? array( 'op' => 'meta_update', 'id' => (int) $a[3], 'key' => $a[4], 'value' => $a[5] ) : null;
		}
		if ( ( array( 'post', 'meta', 'delete' ) === $h3 || array( 'post', 'meta', 'get' ) === $h3 ) && 5 === $n ) {
			return ( seo_ap_digits( $a[3] ) && seo_ap_key_ok( $a[4] ) )
				? array( 'op' => 'meta_' . $a[2], 'id' => (int) $a[3], 'key' => $a[4] ) : null;
		}
		if ( array( 'post', 'get' ) === $h2 && 4 === $n ) {
			$f = 0 === strpos( $a[3], '--field=' ) ? substr( $a[3], 8 ) : '';
			return ( seo_ap_digits( $a[2] ) && in_array( $f, $read_f, true ) ) ? array( 'op' => 'post_get', 'id' => (int) $a[2], 'field' => $f ) : null;
		}
		if ( array( 'post', 'update' ) === $h2 && $n >= 4 && seo_ap_digits( $a[2] ) ) {
			$fields = array();
			foreach ( array_slice( $a, 3 ) as $x ) {
				$p = strpos( $x, '=' );
				if ( false === $p ) {
					return null;
				}
				$name = substr( $x, 0, $p );
				$val  = substr( $x, $p + 1 );
				if ( ! in_array( $name, array( '--post_title', '--post_excerpt', '--post_author' ), true ) || isset( $fields[ substr( $name, 2 ) ] ) ) {
					return null;
				}
				if ( '--post_author' === $name ? ! seo_ap_digits( $val ) : ! seo_ap_val_ok( $val ) ) {
					return null;
				}
				$fields[ substr( $name, 2 ) ] = $val;
			}
			return array( 'op' => 'post_update', 'id' => (int) $a[2], 'fields' => $fields );
		}
		if ( array( 'term', 'get', 'category' ) === $h3 && 5 === $n ) {
			return ( seo_ap_digits( $a[3] ) && in_array( $a[4], array( '--field=slug', '--field=description' ), true ) )
				? array( 'op' => 'term_get', 'id' => (int) $a[3], 'field' => substr( $a[4], 8 ) ) : null;
		}
		if ( array( 'term', 'update', 'category' ) === $h3 && 5 === $n ) {
			return ( seo_ap_digits( $a[3] ) && 0 === strpos( $a[4], '--description=' ) && seo_ap_val_ok( substr( $a[4], 14 ) ) )
				? array( 'op' => 'term_update', 'id' => (int) $a[3], 'description' => substr( $a[4], 14 ) ) : null;
		}
		if ( array( 'option', 'get' ) === $h2 && 3 === $n ) {
			return in_array( $a[2], $allowed_options, true ) ? array( 'op' => 'option_get', 'name' => $a[2] ) : null;
		}
		if ( array( 'option', 'pluck' ) === $h2 && $n >= 4 ) {
			$keys = array_slice( $a, 3 );
			if ( ! in_array( $a[2], $allowed_options, true ) || count( array_filter( $keys, 'seo_ap_optkey_ok' ) ) !== count( $keys ) ) {
				return null;
			}
			return array( 'op' => 'option_pluck', 'name' => $a[2], 'keys' => $keys );
		}
		if ( array( 'option', 'patch', 'update' ) === $h3 && $n >= 6 ) {
			$keys = array_slice( $a, 4, -1 );
			if ( ! in_array( $a[3], $allowed_options, true ) || count( array_filter( $keys, 'seo_ap_optkey_ok' ) ) !== count( $keys ) || ! seo_ap_val_ok( $a[ $n - 1 ] ) ) {
				return null;
			}
			return array( 'op' => 'option_patch', 'name' => $a[3], 'keys' => $keys, 'value' => $a[ $n - 1 ] );
		}
		if ( 'search-replace' === $a[0] && ( 5 === $n || 6 === $n ) ) {
			$flags = array_slice( $a, 4 );
			foreach ( $flags as $f ) {
				if ( '--include-columns=post_content' !== $f && '--dry-run' !== $f ) {
					return null;
				}
			}
			if ( count( array_unique( $flags ) ) !== count( $flags ) || ! in_array( '--include-columns=post_content', $flags, true ) ) {
				return null;
			}
			if ( '' === (string) $posts_table || $a[3] !== $posts_table || seo_ap_len( $a[1] ) < 12 || $a[1] === $a[2] || ! seo_ap_val_ok( $a[1] ) || ! seo_ap_val_ok( $a[2] ) ) {
				return null;
			}
			return array( 'op' => 'search_replace', 'old' => $a[1], 'new' => $a[2], 'dry' => in_array( '--dry-run', $flags, true ) );
		}
		if ( 'redirect' === $a[0] && $n >= 3 ) {
			if ( 'get' === $a[1] && 3 === $n ) {
				return seo_ap_source_ok( $a[2] ) ? array( 'op' => 'redirect_get', 'source' => $a[2] ) : null;
			}
			if ( 'delete' === $a[1] && 3 === $n ) {
				return seo_ap_source_ok( $a[2] ) ? array( 'op' => 'redirect_delete', 'source' => $a[2] ) : null;
			}
			if ( 'add' === $a[1] && ( 4 === $n || 5 === $n ) ) {
				$code = '301';
				if ( 5 === $n ) {
					if ( ! in_array( $a[4], array( '--code=301', '--code=302', '--code=307', '--code=308' ), true ) ) {
						return null;
					}
					$code = substr( $a[4], 7 );
				}
				if ( ! seo_ap_source_ok( $a[2] ) || ! seo_ap_target_ok( $a[3] ) || $a[2] === $a[3] ) {
					return null;
				}
				return array( 'op' => 'redirect_add', 'source' => $a[2], 'target' => $a[3], 'code' => (int) $code );
			}
			return null;
		}
		return null;
	}

	/** A redirect source: a path on this site, never an admin or system path, never a pattern. */
	function seo_ap_source_ok( $s ) {
		if ( ! is_string( $s ) || strlen( $s ) < 2 || strlen( $s ) > 500 || 0 === strpos( $s, '//' ) || 1 !== preg_match( '#^/[A-Za-z0-9._~%/-]*(\?[A-Za-z0-9._~%&=+-]*)?$#D', $s ) ) {
			return false;
		}
		return 1 !== preg_match( '#^/+(wp-admin|wp-login|wp-json|wp-content|wp-includes|xmlrpc)#i', $s );
	}

	/** A redirect target: a path on this site or a full https address. */
	function seo_ap_target_ok( $t ) {
		if ( ! is_string( $t ) || '' === $t || strlen( $t ) > 1000 ) {
			return false;
		}
		if ( 0 !== strpos( $t, '//' ) && 1 === preg_match( '#^/[A-Za-z0-9._~%/-]*(\?[A-Za-z0-9._~%&=+-]*)?(\#[A-Za-z0-9._~%-]*)?$#D', $t ) ) {
			return true;
		}
		return 1 === preg_match( '#^https://[A-Za-z0-9.-]+\.[A-Za-z]{2,}(/[A-Za-z0-9._~%/&=+?\#:@,;!$()*-]*)?$#D', $t );
	}
}
