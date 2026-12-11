<?php
/**
 * Plugin Name: SEO Autopilot Connector
 * Description: Lets the H2O IT Solutions SEO tool apply approved SEO fixes to this site through one signed endpoint. Only a short fixed list of operations is accepted; every change is logged and can be undone.
 * Version: 1.3.1
 * Author: H2O IT Solutions
 * Requires at least: 5.8
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/allowlist.php';

final class SEO_Autopilot_Connector {
	const VERSION   = '1.3.1';
	const DB_VER    = '2';
	const WINDOW    = 120;   // seconds a signed request stays valid
	const RATE      = 120;   // requests a minute
	const KEEP_DAYS = 30;    // undo log retention
	const UPDATE_PUBKEY = 'bbdaa7eac1e8bedc76481a1a59064c6c2943058fc448f3a2860608d67c395a62'; // Ed25519 public key; updates must be signed with the matching release key, which exists only in the GitHub release environment
	const DEFAULT_OPTIONS = array( 'wds_sitemap_options', 'wds_onpage_options' );

	public static function init() {
		register_activation_hook( __FILE__, array( __CLASS__, 'activate' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'plugins_loaded', array( __CLASS__, 'maybe_upgrade' ) );
	}

	// ------------------------------------------------------------------ setup
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'seo_autopilot_log';
	}

	public static function activate() {
		self::install_table();
		self::adopt_key();
		if ( ! get_option( 'seo_autopilot_secret' ) ) {
			add_option( 'seo_autopilot_secret', bin2hex( random_bytes( 32 ) ), '', 'no' );
		}
		if ( false === get_option( 'seo_autopilot_allowed_options' ) ) {
			add_option( 'seo_autopilot_allowed_options', self::DEFAULT_OPTIONS, '', 'no' );
		}
	}

	/**
	 * A zip downloaded from the SEO tool carries site-key.php: the secret and the one site address it was built for.
	 * Take the key into the database and delete the file. A newer keyed zip installed over this one replaces the key.
	 */
	public static function adopt_key() {
		$f = __DIR__ . '/site-key.php';
		if ( ! is_file( $f ) ) {
			return;
		}
		$k = include $f;
		if ( is_array( $k ) && isset( $k['secret'], $k['host'] ) && is_string( $k['secret'] ) && preg_match( '/^[0-9a-f]{64}$/D', $k['secret'] ) && is_string( $k['host'] ) ) {
			update_option( 'seo_autopilot_secret', $k['secret'], false );
			update_option( 'seo_autopilot_host', self::norm_host( $k['host'] ), false );
			delete_option( 'seo_autopilot_secret_prev' );
		}
		if ( ! @unlink( $f ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			update_option( 'seo_autopilot_keyfile_left', 1, false );
		} else {
			delete_option( 'seo_autopilot_keyfile_left' );
		}
		if ( function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( $f, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
	}

	private static function norm_host( $h ) {
		return preg_replace( '/^www\./', '', strtolower( trim( (string) $h ) ) );
	}

	/** True when this install is on the site address the key was issued for (or the key is not tied to an address). */
	private static function host_ok() {
		$bound = (string) get_option( 'seo_autopilot_host' );
		return '' === $bound || self::norm_host( wp_parse_url( home_url(), PHP_URL_HOST ) ) === $bound;
	}

	public static function maybe_upgrade() {
		self::adopt_key();
		if ( get_option( 'seo_autopilot_db' ) !== self::DB_VER ) {
			self::install_table();
		}
	}

	private static function install_table() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		dbDelta(
			"CREATE TABLE $t (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			ts datetime NOT NULL,
			batch varchar(64) NOT NULL DEFAULT '',
			argv longtext NOT NULL,
			rc int NOT NULL DEFAULT 0,
			out_text text NOT NULL,
			undo_data longtext NOT NULL,
			undone tinyint(1) NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY batch (batch),
			KEY ts (ts)
			) " . $wpdb->get_charset_collate() . ';'
		);
		if ( self::table_ok() ) {
			update_option( 'seo_autopilot_db', self::DB_VER, false );
		}
	}

	private static function table_ok() {
		global $wpdb;
		$t = self::table();
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ) === $t;
	}

	// ------------------------------------------------------------------ request checking
	public static function routes() {
		register_rest_route(
			'seo-autopilot/v1',
			'/exec',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle' ),
				'permission_callback' => array( __CLASS__, 'authorised' ),
			)
		);
	}

	/** Signature, time window, replay and rate checks. No WordPress user is involved. */
	public static function authorised( WP_REST_Request $req ) {
		if ( ! is_ssl() && ! ( defined( 'SEO_AUTOPILOT_ALLOW_HTTP' ) && SEO_AUTOPILOT_ALLOW_HTTP ) ) {
			return new WP_Error( 'seo_ap_https', 'HTTPS is required.', array( 'status' => 403 ) );
		}
		if ( ! self::host_ok() ) {
			return new WP_Error( 'seo_ap_host', 'This copy of the plugin was issued for a different site address. Download a new one from the SEO tool.', array( 'status' => 403 ) );
		}
		$body = $req->get_body();
		$sig  = (string) $req->get_header( 'x_seo_signature' );
		if ( '' === $sig || strlen( $body ) > 1500000 ) {
			return new WP_Error( 'seo_ap_auth', 'Not authorised.', array( 'status' => 401 ) );
		}
		$ok      = false;
		$secrets = array( (string) get_option( 'seo_autopilot_secret' ) );
		$prev    = get_option( 'seo_autopilot_secret_prev' );
		if ( is_array( $prev ) && ! empty( $prev['secret'] ) && time() < (int) $prev['until'] ) {
			$secrets[] = (string) $prev['secret'];
		}
		foreach ( $secrets as $s ) {
			if ( strlen( $s ) >= 32 && hash_equals( hash_hmac( 'sha256', $body, $s ), strtolower( $sig ) ) ) {
				$ok = true;
			}
		}
		if ( ! $ok ) {
			return new WP_Error( 'seo_ap_auth', 'Not authorised.', array( 'status' => 401 ) );
		}
		$d = json_decode( $body, true );
		if ( ! is_array( $d ) || ! isset( $d['ts'], $d['nonce'] ) || ! is_string( $d['nonce'] ) || ! preg_match( '/^[A-Za-z0-9]{16,64}$/D', $d['nonce'] ) ) {
			return new WP_Error( 'seo_ap_auth', 'Malformed request.', array( 'status' => 400 ) );
		}
		if ( abs( time() - (int) $d['ts'] ) > self::WINDOW ) {
			return new WP_Error( 'seo_ap_time', 'Request is too old or the clocks differ.', array( 'status' => 401 ) );
		}
		$nk = 'seo_ap_n_' . md5( $d['nonce'] );
		if ( get_transient( $nk ) ) {
			return new WP_Error( 'seo_ap_replay', 'Request was already used.', array( 'status' => 401 ) );
		}
		set_transient( $nk, 1, self::WINDOW * 3 );
		$rk = 'seo_ap_r_' . floor( time() / 60 );
		$c  = (int) get_transient( $rk );
		if ( $c >= self::RATE ) {
			return new WP_Error( 'seo_ap_rate', 'Too many requests.', array( 'status' => 429 ) );
		}
		set_transient( $rk, $c + 1, 120 );
		return true;
	}

	public static function handle( WP_REST_Request $req ) {
		$d     = json_decode( $req->get_body(), true );
		$kind  = isset( $d['op'] ) ? (string) $d['op'] : '';
		$batch = ( isset( $d['batch'] ) && is_string( $d['batch'] ) && preg_match( '/^[A-Za-z0-9_-]{8,64}$/D', $d['batch'] ) ) ? $d['batch'] : '';
		nocache_headers();
		if ( 'ping' === $kind ) {
			global $wpdb, $wp_version;
			return array( 'rc' => 0, 'out' => 'pong', 'version' => self::VERSION, 'wp' => $wp_version, 'php' => PHP_VERSION, 'posts_table' => $wpdb->posts, 'log_ok' => self::table_ok(), 'redirection' => self::redirection_state(), 'allowed_options' => self::allowed_options() );
		}
		if ( 'read' === $kind ) {
			return self::read( isset( $d['name'] ) ? (string) $d['name'] : '' );
		}
		if ( 'update' === $kind ) {
			return self::self_update( $d );
		}
		if ( 'undo' === $kind ) {
			return self::undo_batch( $batch );
		}
		if ( 'exec' !== $kind ) {
			return array( 'rc' => 2, 'out' => 'Error: unknown operation.' );
		}
		global $wpdb;
		$argv = isset( $d['argv'] ) ? $d['argv'] : null;
		$op   = seo_ap_parse( $argv, self::allowed_options(), $wpdb->posts );
		if ( null === $op ) {
			self::log( $batch, $argv, 2, 'refused: not on the allowlist', '' );
			return array( 'rc' => 2, 'out' => 'Error: not on the allowlist.' );
		}
		$is_write = ! in_array( $op['op'], array( 'meta_get', 'post_get', 'term_get', 'option_get', 'option_pluck', 'redirect_get' ), true ) && empty( $op['dry'] );
		if ( $is_write && ! self::table_ok() ) {
			self::install_table();
			if ( ! self::table_ok() ) {
				return array( 'rc' => 1, 'out' => 'Error: the connector cannot create its undo log table, so it will not change anything.' );
			}
		}
		$undo = array();
		try {
			list( $rc, $out ) = self::run( $op, $undo );
		} catch ( Throwable $e ) {
			$rc  = 1;
			$out = 'Error: ' . $e->getMessage();
		}
		$id    = $is_write ? self::log( $batch, $argv, $rc, $out, $undo ? wp_json_encode( $undo ) : '' ) : 0;
		$cache = ( $is_write && 0 === $rc && $undo ) ? self::purge( $undo ) : '';
		return array( 'rc' => $rc, 'out' => $out, 'id' => $id, 'cache' => $cache );
	}

	private static function allowed_options() {
		$o = get_option( 'seo_autopilot_allowed_options' );
		return is_array( $o ) ? array_values( array_filter( $o, 'is_string' ) ) : array();
	}

	private static function log( $batch, $argv, $rc, $out, $undo ) {
		global $wpdb;
		$wpdb->insert(
			self::table(),
			array(
				'ts'       => gmdate( 'Y-m-d H:i:s' ),
				'batch'    => (string) $batch,
				'argv'     => (string) wp_json_encode( $argv ),
				'rc'       => (int) $rc,
				'out_text' => substr( (string) $out, 0, 1000 ),
				'undo_data' => (string) $undo,
			)
		);
		$id = (int) $wpdb->insert_id;
		if ( 0 === $id % 50 ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE ts < %s', gmdate( 'Y-m-d H:i:s', time() - self::KEEP_DAYS * DAY_IN_SECONDS ) ) );
		}
		return $id;
	}

	// ------------------------------------------------------------------ self-update (pushed by the SEO tool, signed with the release key)
	private static function self_update( array $d ) {
		$ver  = isset( $d['version'] ) && is_string( $d['version'] ) ? $d['version'] : '';
		$fail = function ( $m ) use ( $ver ) {
			self::update_log( $ver, false, 'refused: ' . $m );
			return array( 'rc' => 1, 'out' => 'Error: update refused: ' . $m );
		};
		if ( ! preg_match( '/^[0-9]+\.[0-9]+\.[0-9]+$/D', $ver ) ) {
			$ver = '(bad)';
			return $fail( 'bad version.' );
		}
		if ( ! version_compare( $ver, self::VERSION, '>' ) ) { // never the same version again, never a downgrade
			return $fail( 'not newer than the installed version ' . self::VERSION . '.' );
		}
		if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
			return $fail( 'this PHP has no sodium extension, so the signature cannot be checked.' );
		}
		$zip = base64_decode( isset( $d['zip'] ) && is_string( $d['zip'] ) ? $d['zip'] : '', true );
		$sig = base64_decode( isset( $d['sig'] ) && is_string( $d['sig'] ) ? $d['sig'] : '', true );
		if ( false === $zip || false === $sig || 64 !== strlen( $sig ) || '' === $zip ) {
			return $fail( 'malformed package.' );
		}
		if ( ! sodium_crypto_sign_verify_detached( $sig, "seo-autopilot-connector\n" . $ver . "\n" . hash( 'sha256', $zip ), hex2bin( self::UPDATE_PUBKEY ) ) ) {
			return $fail( 'the signature does not match the release key.' );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';
		$tmp = wp_tempnam( 'seo-ap-update' );
		if ( ! $tmp || false === file_put_contents( $tmp, $zip ) ) {
			return $fail( 'cannot write a temporary file.' );
		}
		$arc  = new PclZip( $tmp );
		$list = $arc->extract( PCLZIP_OPT_EXTRACT_AS_STRING );
		@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! is_array( $list ) || ! $list ) {
			return $fail( 'cannot read the package.' );
		}
		$files = array();
		foreach ( $list as $e ) {
			if ( ! empty( $e['folder'] ) ) {
				continue;
			}
			if ( ! preg_match( '#^seo-autopilot-connector/([a-z0-9-]+\.php)$#D', $e['filename'], $m ) || 'site-key.php' === $m[1] ) {
				return $fail( 'unexpected file in the package.' );
			}
			try {
				token_get_all( $e['content'], TOKEN_PARSE );
			} catch ( Throwable $x ) {
				return $fail( $m[1] . ' does not parse: ' . $x->getMessage() );
			}
			$files[ $m[1] ] = $e['content'];
		}
		$main = 'seo-autopilot-connector.php';
		if ( ! isset( $files[ $main ], $files['allowlist.php'] ) || false === strpos( $files[ $main ], "const VERSION   = '" . $ver . "';" ) || false === strpos( $files[ $main ], ' * Version: ' . $ver ) ) {
			return $fail( 'the package is incomplete or its version does not match.' );
		}
		foreach ( $files as $name => $code ) {
			$t = __DIR__ . '/' . $name;
			if ( ! is_writable( __DIR__ ) || ( file_exists( $t ) && ! is_writable( $t ) ) ) {
				return $fail( 'the plugin folder is not writable by WordPress.' );
			}
		}
		uksort(
			$files,
			function ( $a, $b ) use ( $main ) {
				return ( $a === $main ) <=> ( $b === $main ); // main file last
			}
		);
		foreach ( $files as $name => $code ) {
			$t = __DIR__ . '/' . $name;
			if ( false === file_put_contents( $t . '.new', $code ) || ! rename( $t . '.new', $t ) ) {
				@unlink( $t . '.new' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				return $fail( 'could not write ' . $name . '.' );
			}
			if ( function_exists( 'opcache_invalidate' ) ) {
				@opcache_invalidate( $t, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
		}
		$out = 'Success: Updated the connector from ' . self::VERSION . ' to ' . $ver . '.';
		self::update_log( $ver, true, 'installed' );
		if ( self::table_ok() ) {
			self::log( '', array( 'self-update', $ver ), 0, $out, '' );
		}
		return array( 'rc' => 0, 'out' => $out, 'version' => $ver );
	}

	// Every update attempt that carried a valid site key is recorded here, installed or refused (newest first, last 50).
	private static function update_log( $ver, $ok, $note ) {
		$log = get_option( 'seo_autopilot_update_log' );
		$log = is_array( $log ) ? $log : array();
		array_unshift(
			$log,
			array(
				't'    => gmdate( 'Y-m-d H:i:s' ),
				'from' => self::VERSION,
				'to'   => substr( (string) $ver, 0, 20 ),
				'ok'   => $ok ? 1 : 0,
				'note' => substr( (string) $note, 0, 200 ),
				'ip'   => isset( $_SERVER['REMOTE_ADDR'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ), 0, 45 ) : '',
			)
		);
		update_option( 'seo_autopilot_update_log', array_slice( $log, 0, 50 ), false );
	}

	// ------------------------------------------------------------------ the operations (output wording follows WP-CLI)
	private static function pack( $v ) {
		return base64_encode( serialize( $v ) );
	}

	private static function unpack( $s ) {
		return unserialize( base64_decode( (string) $s ), array( 'allowed_classes' => array( 'stdClass' ) ) );
	}

	private static function show( $v ) {
		return is_scalar( $v ) || null === $v ? (string) $v : var_export( $v, true );
	}

	private static function need_post( $id ) {
		$p = get_post( $id );
		if ( ! $p ) {
			throw new RuntimeException( "Could not find the post with ID $id." );
		}
		return $p;
	}

	private static function run( array $op, array &$undo ) {
		global $wpdb;
		switch ( $op['op'] ) {
			case 'meta_get':
				self::need_post( $op['id'] );
				$v = get_post_meta( $op['id'], $op['key'], true );
				return '' === $v ? array( 1, '' ) : array( 0, self::show( $v ) );

			case 'meta_update':
				self::need_post( $op['id'] );
				$old = get_post_meta( $op['id'], $op['key'], true );
				if ( $old === $op['value'] ) {
					return array( 0, "Success: Value passed for custom field '{$op['key']}' is unchanged." );
				}
				$undo[] = array( 't' => 'meta', 'id' => $op['id'], 'key' => $op['key'], 'old' => self::pack( get_post_meta( $op['id'], $op['key'], false ) ) );
				if ( false === update_post_meta( $op['id'], $op['key'], wp_slash( $op['value'] ) ) ) {
					$undo = array();
					return array( 1, 'Error: Failed to update custom field.' );
				}
				return array( 0, "Success: Updated custom field '{$op['key']}'." );

			case 'meta_delete':
				self::need_post( $op['id'] );
				$all = get_post_meta( $op['id'], $op['key'], false );
				if ( ! delete_post_meta( $op['id'], $op['key'] ) ) {
					return array( 1, 'Error: Failed to delete custom field.' );
				}
				$undo[] = array( 't' => 'meta', 'id' => $op['id'], 'key' => $op['key'], 'old' => self::pack( $all ) );
				return array( 0, 'Success: Deleted custom field.' );

			case 'post_get':
				$p = self::need_post( $op['id'] );
				return array( 0, (string) $p->{$op['field']} );

			case 'post_update':
				$p   = self::need_post( $op['id'] );
				$old = array();
				$new = array( 'ID' => $op['id'] );
				foreach ( $op['fields'] as $f => $v ) {
					$old[ $f ] = $p->$f;
					$new[ $f ] = 'post_author' === $f ? (int) $v : $v;
				}
				if ( isset( $new['post_author'] ) && ! get_userdata( $new['post_author'] ) ) {
					return array( 1, 'Error: Invalid user ID.' );
				}
				$r = wp_update_post( wp_slash( $new ), true );
				if ( is_wp_error( $r ) ) {
					return array( 1, 'Error: ' . $r->get_error_message() );
				}
				$undo[] = array( 't' => 'post', 'id' => $op['id'], 'old' => self::pack( $old ) );
				return array( 0, "Success: Updated post {$op['id']}." );

			case 'term_get':
			case 'term_update':
				$t = get_term( $op['id'], 'category' );
				if ( ! $t || is_wp_error( $t ) ) {
					return array( 1, "Error: Term doesn't exist." );
				}
				if ( 'term_get' === $op['op'] ) {
					return array( 0, (string) $t->{$op['field']} );
				}
				$r = wp_update_term( $op['id'], 'category', array( 'description' => wp_slash( $op['description'] ) ) );
				if ( is_wp_error( $r ) ) {
					return array( 1, 'Error: ' . $r->get_error_message() );
				}
				$undo[] = array( 't' => 'term', 'id' => $op['id'], 'old' => self::pack( $t->description ) );
				return array( 0, 'Success: Term updated.' );

			case 'option_get':
				$v = get_option( $op['name'] );
				return false === $v ? array( 1, "Error: Could not get '{$op['name']}' option. Does it exist?" ) : array( 0, self::show( $v ) );

			case 'option_pluck':
				$v = get_option( $op['name'] );
				foreach ( $op['keys'] as $k ) {
					if ( is_array( $v ) && array_key_exists( $k, $v ) ) {
						$v = $v[ $k ];
					} elseif ( is_object( $v ) && property_exists( $v, $k ) ) {
						$v = $v->$k;
					} else {
						return array( 1, '' );
					}
				}
				return array( 0, self::show( $v ) );

			case 'option_patch':
				$cur = get_option( $op['name'] );
				if ( false === $cur ) {
					return array( 1, "Error: Could not get '{$op['name']}' option. Does it exist?" );
				}
				$new = self::patch( $cur, $op['keys'], $op['value'], $found );
				if ( ! $found ) {
					return array( 1, 'Error: No data exists for key "' . end( $op['keys'] ) . '"' );
				}
				if ( $new === $cur ) {
					return array( 0, "Success: Value passed for '{$op['name']}' option is unchanged." );
				}
				$undo[] = array( 't' => 'option', 'name' => $op['name'], 'old' => self::pack( $cur ) );
				if ( ! update_option( $op['name'], $new ) ) {
					$undo = array();
					return array( 1, "Error: Could not update option '{$op['name']}'." );
				}
				return array( 0, "Success: Updated '{$op['name']}' option." );

			case 'search_replace':
				$like = '%' . $wpdb->esc_like( $op['old'] ) . '%';
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_content FROM {$wpdb->posts} WHERE post_content LIKE BINARY %s", $like ) );
				$n    = count( $rows );
				$head = "Table\tColumn\tReplacements\tType\n{$wpdb->posts}\tpost_content\t$n\tSQL\n";
				if ( $op['dry'] ) {
					return array( 0, $head . "Success: $n replacement" . ( 1 === $n ? '' : 's' ) . ' to be made.' );
				}
				$saved = array();
				foreach ( $rows as $r ) {
					$saved[] = array( 'id' => (int) $r->ID, 'c' => base64_encode( $r->post_content ) );
				}
				if ( $saved ) {
					$undo[] = array( 't' => 'sr', 'rows' => $saved );
				}
				foreach ( $rows as $r ) {
					$wpdb->update( $wpdb->posts, array( 'post_content' => str_replace( $op['old'], $op['new'], $r->post_content ) ), array( 'ID' => (int) $r->ID ) );
					clean_post_cache( (int) $r->ID );
				}
				return array( 0, $head . "Success: Made $n replacement" . ( 1 === $n ? '' : 's' ) . '.' );

			case 'redirect_get':
			case 'redirect_add':
			case 'redirect_delete':
				return self::redirect( $op, $undo );
		}
		return array( 2, 'Error: not on the allowlist.' );
	}

	/** Set a value at a key path that already exists (arrays and plain objects). */
	private static function patch( $data, array $keys, $value, &$found ) {
		$found = false;
		$k     = array_shift( $keys );
		if ( is_array( $data ) && array_key_exists( $k, $data ) ) {
			if ( ! $keys ) {
				$data[ $k ] = $value;
				$found      = true;
			} else {
				$data[ $k ] = self::patch( $data[ $k ], $keys, $value, $found );
			}
		} elseif ( is_object( $data ) && property_exists( $data, $k ) ) {
			$data = clone $data;
			if ( ! $keys ) {
				$data->$k = $value;
				$found    = true;
			} else {
				$data->$k = self::patch( $data->$k, $keys, $value, $found );
			}
		}
		return $data;
	}

	// ------------------------------------------------------------------ redirects (through the Redirection plugin)
	private static function redirection_state() {
		if ( class_exists( 'Red_Item' ) ) {
			return 'active';
		}
		return file_exists( WP_PLUGIN_DIR . '/redirection/redirection.php' ) ? 'inactive' : 'missing';
	}

	/** Make sure Redirection is installed, active, loaded and has its tables. Returns '' or an error message. */
	private static function ensure_redirection() {
		global $wpdb;
		if ( ! class_exists( 'Red_Item' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
			require_once ABSPATH . 'wp-admin/includes/file.php';
			$file = 'redirection/redirection.php';
			if ( ! file_exists( WP_PLUGIN_DIR . '/' . $file ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
				require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
				$api = plugins_api( 'plugin_information', array( 'slug' => 'redirection', 'fields' => array( 'sections' => false ) ) );
				if ( is_wp_error( $api ) || empty( $api->download_link ) ) {
					return 'Could not find the Redirection plugin on wordpress.org.';
				}
				$up = new Plugin_Upgrader( new Automatic_Upgrader_Skin() );
				$r  = $up->install( $api->download_link );
				if ( true !== $r || ! file_exists( WP_PLUGIN_DIR . '/' . $file ) ) {
					return 'Could not install the Redirection plugin' . ( is_wp_error( $r ) ? ': ' . $r->get_error_message() : '.' );
				}
			}
			$r = activate_plugin( $file );
			if ( is_wp_error( $r ) ) {
				return 'Could not activate the Redirection plugin: ' . $r->get_error_message();
			}
			if ( ! class_exists( 'Red_Item' ) ) {
				return 'Redirection is installed and active but not loaded yet; run the command again.';
			}
		}
		$t = $wpdb->prefix . 'redirection_items';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ) !== $t ) {
			if ( ! class_exists( '\Redirection\Database\Database' ) ) {
				return 'Redirection has no database tables yet; open its setup page once.';
			}
			\Redirection\Database\Database::apply_to_sites(
				function () {
					\Redirection\Database\Database::get_latest_database()->install();
				}
			);
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ) !== $t ) {
				return 'Could not create the Redirection tables.';
			}
		}
		return '';
	}

	private static function redirect_find( $source ) {
		global $wpdb;
		$id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}redirection_items WHERE url = %s AND regex = 0 ORDER BY id ASC LIMIT 1", $source ) );
		return $id ? Red_Item::get_by_id( (int) $id ) : false;
	}

	private static function redirect_group() {
		global $wpdb;
		$id = $wpdb->get_var( "SELECT id FROM {$wpdb->prefix}redirection_groups WHERE module_id = 1 AND status = 'enabled' ORDER BY position ASC, id ASC LIMIT 1" );
		if ( $id ) {
			return (int) $id;
		}
		$g = Red_Group::create( 'Redirections', 1 );
		return $g ? (int) $g->get_id() : 0;
	}

	private static function redirect( array $op, array &$undo ) {
		if ( 'redirect_get' === $op['op'] && 'active' !== self::redirection_state() ) {
			return array( 1, '' );
		}
		$err = self::ensure_redirection();
		if ( '' !== $err ) {
			return array( 1, 'Error: ' . $err );
		}
		$item = self::redirect_find( $op['source'] );
		if ( 'redirect_get' === $op['op'] ) {
			if ( ! $item ) {
				return array( 1, '' );
			}
			$data = $item->get_action_data();
			return array( 0, ( is_string( $data ) ? $data : wp_json_encode( $data ) ) . ' ' . $item->get_action_code() . ( $item->is_enabled() ? '' : ' disabled' ) );
		}
		if ( 'redirect_delete' === $op['op'] ) {
			if ( ! $item ) {
				return array( 1, 'Error: No redirect exists for ' . $op['source'] . '.' );
			}
			$undo[] = array( 't' => 'redirect_restore', 'item' => self::pack( $item->to_json() ) );
			$item->delete();
			return array( 0, 'Success: Deleted redirect ' . $op['source'] . '.' );
		}
		if ( $item ) {
			$data = $item->get_action_data();
			if ( $data === $op['target'] && (int) $item->get_action_code() === $op['code'] && $item->is_enabled() ) {
				return array( 0, 'Success: Redirect ' . $op['source'] . ' is unchanged.' );
			}
			return array( 1, 'Error: A redirect for ' . $op['source'] . ' already exists (to ' . ( is_string( $data ) ? $data : 'a conditional target' ) . ').' );
		}
		$group = self::redirect_group();
		if ( ! $group ) {
			return array( 1, 'Error: Could not find or create a Redirection group.' );
		}
		$new = Red_Item::create(
			array(
				'url'         => $op['source'],
				'action_data' => array( 'url' => $op['target'] ),
				'action_type' => 'url',
				'action_code' => $op['code'],
				'match_type'  => 'url',
				'group_id'    => $group,
				'regex'       => false,
			)
		);
		if ( is_wp_error( $new ) ) {
			return array( 1, 'Error: ' . $new->get_error_message() );
		}
		$undo[] = array( 't' => 'redirect_remove', 'id' => (int) $new->get_id() );
		return array( 0, 'Success: Added redirect ' . $op['source'] . ' -> ' . $op['target'] . ' (' . $op['code'] . ').' );
	}

	// ------------------------------------------------------------------ undo
	private static function undo_batch( $batch ) {
		global $wpdb;
		if ( '' === $batch ) {
			return array( 'rc' => 2, 'out' => 'Error: no batch given.' );
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, undo_data FROM ' . self::table() . " WHERE batch = %s AND undone = 0 AND undo_data <> '' ORDER BY id DESC", $batch ) );
		$n    = 0;
		$bad  = array();
		foreach ( $rows as $r ) {
			$steps = json_decode( $r->undo_data, true );
			try {
				foreach ( array_reverse( is_array( $steps ) ? $steps : array() ) as $s ) {
					self::undo_step( $s );
				}
				self::purge( is_array( $steps ) ? $steps : array() );
				$wpdb->update( self::table(), array( 'undone' => 1 ), array( 'id' => (int) $r->id ) );
				$n++;
			} catch ( Throwable $e ) {
				$bad[] = $r->id . ': ' . $e->getMessage();
			}
		}
		self::log( $batch, array( 'undo', $batch ), $bad ? 1 : 0, "undid $n change(s)" . ( $bad ? '; failed: ' . implode( '; ', $bad ) : '' ), '' );
		return array( 'rc' => $bad ? 1 : 0, 'out' => ( $bad ? 'Error: ' . implode( '; ', $bad ) . '. ' : 'Success: ' ) . "Undid $n change" . ( 1 === $n ? '' : 's' ) . '.', 'undone' => $n );
	}

	/**
	 * After a change, drop the cached copies of what changed, so visitors and search engines get the new page and not a stored old one.
	 * A change to one post clears that post; a change to an option, a category or a redirect clears the whole page cache.
	 * Only the public "clear cache" calls of the cache plugins are used; when none is installed this does nothing.
	 */
	private static function purge( array $steps ) {
		$ids = array();
		$all = false;
		foreach ( $steps as $s ) {
			$t = isset( $s['t'] ) ? $s['t'] : '';
			if ( 'meta' === $t || 'post' === $t ) {
				$ids[ (int) $s['id'] ] = 1;
			} elseif ( 'sr' === $t ) {
				foreach ( (array) $s['rows'] as $row ) {
					$ids[ (int) $row['id'] ] = 1;
				}
			} else {
				$all = true;
			}
		}
		try {
			if ( $all ) {
				wp_cache_flush();
				do_action( 'wphb_clear_page_cache' );             // Hummingbird
				do_action( 'litespeed_purge_all' );               // LiteSpeed Cache
				foreach ( array( 'rocket_clean_domain', 'w3tc_flush_all', 'wp_cache_clear_cache', 'sg_cachepress_purge_cache' ) as $f ) { // WP Rocket, W3 Total Cache, WP Super Cache, SiteGround
					if ( function_exists( $f ) ) {
						$f();
					}
				}
				if ( function_exists( 'wpfc_clear_all_cache' ) ) { // WP Fastest Cache
					wpfc_clear_all_cache( true );
				}
				return 'all';
			}
			foreach ( array_keys( $ids ) as $id ) {
				clean_post_cache( $id );
				do_action( 'wphb_clear_page_cache', $id );
				do_action( 'litespeed_purge_post', $id );
				foreach ( array( 'rocket_clean_post', 'w3tc_flush_post', 'wpsc_delete_post_cache', 'wpfc_clear_post_cache_by_id' ) as $f ) {
					if ( function_exists( $f ) ) {
						$f( $id );
					}
				}
			}
		} catch ( Throwable $e ) {
			return 'failed: ' . $e->getMessage();
		}
		return $ids ? 'posts ' . implode( ',', array_keys( $ids ) ) : '';
	}

	private static function undo_step( array $s ) {
		global $wpdb;
		switch ( $s['t'] ) {
			case 'meta':
				delete_post_meta( (int) $s['id'], $s['key'] );
				foreach ( (array) self::unpack( $s['old'] ) as $v ) {
					add_post_meta( (int) $s['id'], $s['key'], wp_slash( $v ) );
				}
				return;
			case 'post':
				$r = wp_update_post( wp_slash( array_merge( array( 'ID' => (int) $s['id'] ), (array) self::unpack( $s['old'] ) ) ), true );
				if ( is_wp_error( $r ) ) {
					throw new RuntimeException( $r->get_error_message() );
				}
				return;
			case 'term':
				wp_update_term( (int) $s['id'], 'category', array( 'description' => wp_slash( (string) self::unpack( $s['old'] ) ) ) );
				return;
			case 'option':
				update_option( $s['name'], self::unpack( $s['old'] ) );
				return;
			case 'sr':
				foreach ( $s['rows'] as $row ) {
					$wpdb->update( $wpdb->posts, array( 'post_content' => base64_decode( $row['c'] ) ), array( 'ID' => (int) $row['id'] ) );
					clean_post_cache( (int) $row['id'] );
				}
				return;
			case 'redirect_remove':
				if ( class_exists( 'Red_Item' ) ) {
					$i = Red_Item::get_by_id( (int) $s['id'] );
					if ( $i ) {
						$i->delete();
					}
				}
				return;
			case 'redirect_restore':
				if ( ! class_exists( 'Red_Item' ) ) {
					throw new RuntimeException( 'Redirection is not active.' );
				}
				$j = (array) self::unpack( $s['item'] );
				unset( $j['id'] );
				$r = Red_Item::create( $j );
				if ( is_wp_error( $r ) ) {
					throw new RuntimeException( $r->get_error_message() );
				}
				return;
		}
	}

	// ------------------------------------------------------------------ read-only site facts for the daily safety check
	private static function read( $name ) {
		if ( 'plugins' === $name ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
			$upd  = get_site_transient( 'update_plugins' );
			$rows = array( 'name,status,update,version' );
			foreach ( get_plugins() as $file => $p ) {
				$slug   = false === strpos( $file, '/' ) ? basename( $file, '.php' ) : dirname( $file );
				$status = is_plugin_active_for_network( $file ) ? 'active-network' : ( is_plugin_active( $file ) ? 'active' : 'inactive' );
				$rows[] = self::csv( array( $slug, $status, isset( $upd->response[ $file ] ) ? 'available' : 'none', $p['Version'] ) );
			}
			foreach ( get_mu_plugins() as $file => $p ) {
				$rows[] = self::csv( array( basename( $file, '.php' ), 'must-use', 'none', $p['Version'] ) );
			}
			foreach ( get_dropins() as $file => $p ) {
				$rows[] = self::csv( array( $file, 'dropin', 'none', '' ) );
			}
			return array( 'rc' => 0, 'out' => implode( "\n", $rows ) . "\n" );
		}
		if ( 'admins' === $name ) {
			$rows = array( 'ID,user_login' );
			foreach ( get_users( array( 'role' => 'administrator', 'fields' => array( 'ID', 'user_login' ), 'orderby' => 'ID' ) ) as $u ) {
				$rows[] = self::csv( array( $u->ID, $u->user_login ) );
			}
			return array( 'rc' => 0, 'out' => implode( "\n", $rows ) . "\n" );
		}
		if ( 'updates' === $name ) {
			$rows = array( 'time,from,to,ok,note' );
			$log  = get_option( 'seo_autopilot_update_log' );
			foreach ( is_array( $log ) ? $log : array() as $u ) {
				$rows[] = self::csv( array( $u['t'], $u['from'], $u['to'], $u['ok'], $u['note'] ) );
			}
			return array( 'rc' => 0, 'out' => implode( "\n", $rows ) . "\n" );
		}
		return array( 'rc' => 2, 'out' => 'Error: unknown read.' );
	}

	private static function csv( array $cells ) {
		$out = array();
		foreach ( $cells as $c ) {
			$c     = (string) $c;
			$out[] = preg_match( '/[",\n]/', $c ) ? '"' . str_replace( '"', '""', $c ) . '"' : $c;
		}
		return implode( ',', $out );
	}

	// ------------------------------------------------------------------ settings page (administrators only)
	public static function menu() {
		add_options_page( 'SEO Autopilot Connector', 'SEO Autopilot', 'manage_options', 'seo-autopilot-connector', array( __CLASS__, 'page' ) );
	}

	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		global $wpdb;
		$msg = '';
		if ( isset( $_POST['seo_ap_action'] ) && check_admin_referer( 'seo_ap_settings' ) ) {
			$act = sanitize_key( wp_unslash( $_POST['seo_ap_action'] ) );
			if ( 'rotate' === $act ) {
				update_option( 'seo_autopilot_secret_prev', array( 'secret' => get_option( 'seo_autopilot_secret' ), 'until' => time() + 600 ), false );
				update_option( 'seo_autopilot_secret', bin2hex( random_bytes( 32 ) ), false );
				$msg = 'New secret created. The old one keeps working for 10 minutes.';
			} elseif ( 'options' === $act ) {
				$names = array();
				foreach ( preg_split( '/\s+/', (string) wp_unslash( isset( $_POST['seo_ap_options'] ) ? $_POST['seo_ap_options'] : '' ) ) as $n ) {
					if ( preg_match( '/^[A-Za-z0-9_-]{1,100}$/D', $n ) ) {
						$names[] = $n;
					}
				}
				update_option( 'seo_autopilot_allowed_options', array_values( array_unique( $names ) ), false );
				$msg = 'Saved.';
			}
		}
		$secret = (string) get_option( 'seo_autopilot_secret' );
		$rows   = $wpdb->get_results( 'SELECT id, ts, batch, argv, rc, out_text, undone FROM ' . self::table() . ' ORDER BY id DESC LIMIT 50' );
		echo '<div class="wrap"><h1>SEO Autopilot Connector</h1>';
		if ( $msg ) {
			echo '<div class="notice notice-success"><p>' . esc_html( $msg ) . '</p></div>';
		}
		$bound = (string) get_option( 'seo_autopilot_host' );
		if ( '' !== $bound ) {
			echo '<div class="notice ' . ( self::host_ok() ? 'notice-info' : 'notice-error' ) . '"><p>' . esc_html( self::host_ok() ? 'Connected key: issued by the SEO tool for ' . $bound . '. Nothing needs copying.' : 'This copy was issued for ' . $bound . ', not for this site. It will refuse every request. Download a new copy from the SEO tool.' ) . '</p></div>';
		}
		if ( get_option( 'seo_autopilot_keyfile_left' ) ) {
			echo '<div class="notice notice-warning"><p>The file site-key.php in this plugin\'s folder could not be deleted automatically. Please delete it by hand.</p></div>';
		}
		echo '<p>Version ' . esc_html( self::VERSION ) . ' (no automatic updates: an update is installed only when the operator presses Update now in the SEO tool, and only if it is newer and signed with the release key). The SEO tool sends signed requests to <code>' . esc_html( rest_url( 'seo-autopilot/v1/exec' ) ) . '</code>. It can only change SEO meta fields, image alt text, post titles, excerpts and authors, category descriptions, the options named below, exact text in post content, and redirects. It cannot install plugins (other than Redirection, when a redirect is requested and it is missing), change users or run code.</p>';
		echo '<h2>Secret</h2><p>Give this to the SEO tool operator over a private channel. Anyone who has it can make the changes listed above.</p>';
		echo '<p><input type="password" readonly class="regular-text code" id="seo-ap-secret" value="' . esc_attr( $secret ) . '" style="width:44em"> <button type="button" class="button" onclick="var e=document.getElementById(\'seo-ap-secret\');e.type=e.type===\'password\'?\'text\':\'password\';">Show or hide</button></p>';
		echo '<form method="post">';
		wp_nonce_field( 'seo_ap_settings' );
		echo '<input type="hidden" name="seo_ap_action" value="rotate"><p><button class="button" onclick="return confirm(\'Create a new secret? The SEO tool must be given the new one.\')">Create a new secret</button></p></form>';
		echo '<h2>Options the tool may read and patch</h2><form method="post">';
		wp_nonce_field( 'seo_ap_settings' );
		echo '<input type="hidden" name="seo_ap_action" value="options"><p><textarea name="seo_ap_options" rows="4" cols="50" class="code">' . esc_textarea( implode( "\n", self::allowed_options() ) ) . '</textarea></p><p><button class="button button-primary">Save</button></p></form>';
		echo '<h2>Last 50 changes</h2><table class="widefat striped"><thead><tr><th>Time (UTC)</th><th>Command</th><th>Result</th><th>Batch</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$argv = json_decode( $r->argv, true );
			echo '<tr><td>' . esc_html( $r->ts ) . '</td><td><code>' . esc_html( substr( is_array( $argv ) ? implode( ' ', array_map( 'strval', $argv ) ) : (string) $r->argv, 0, 200 ) ) . '</code></td><td>' . esc_html( ( 0 === (int) $r->rc ? '' : '[' . (int) $r->rc . '] ' ) . substr( $r->out_text, 0, 160 ) . ( $r->undone ? ' (undone)' : '' ) ) . '</td><td>' . esc_html( $r->batch ) . '</td></tr>';
		}
		if ( ! $rows ) {
			echo '<tr><td colspan="4">Nothing yet.</td></tr>';
		}
		echo '</tbody></table>';
		echo '<h2>Update attempts</h2><table class="widefat striped"><thead><tr><th>Time (UTC)</th><th>From</th><th>To</th><th>Result</th><th>Sent from</th></tr></thead><tbody>';
		$ulog = get_option( 'seo_autopilot_update_log' );
		foreach ( is_array( $ulog ) ? $ulog : array() as $u ) {
			echo '<tr><td>' . esc_html( $u['t'] ) . '</td><td>' . esc_html( $u['from'] ) . '</td><td>' . esc_html( $u['to'] ) . '</td><td>' . esc_html( $u['note'] ) . '</td><td>' . esc_html( isset( $u['ip'] ) ? $u['ip'] : '' ) . '</td></tr>';
		}
		if ( ! is_array( $ulog ) || ! $ulog ) {
			echo '<tr><td colspan="5">None yet.</td></tr>';
		}
		echo '</tbody></table></div>';
	}
}

SEO_Autopilot_Connector::init();
