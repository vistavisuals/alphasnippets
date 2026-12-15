<?php
/**
 * Alpha Snippets Core Engine
 *
 * Production-grade snippet engine with OPcache atomic storage, exclusive manifest
 * locking, Safe Mode, fatal-error auto-recovery, PHP/HTML+PHP syntax validation,
 * tag-style groups, and WPCode-style conditional logic.
 *
 * @package AlphaSnippets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Alpha_Snippets_Core {

	/**
	 * Cached snippet storage directory.
	 *
	 * @var string|null
	 */
	private static ?string $dir = null;

	/**
	 * Cached list of all snippets.
	 *
	 * @var array|null
	 */
	private static ?array $all = null;

	/**
	 * Cached runtime snippet buckets keyed by type and context.
	 *
	 * @var array
	 */
	private static array $runtime = array();

	/**
	 * Cached required management capability.
	 *
	 * @var string|null
	 */
	private static ?string $capability = null;

	/**
	 * Currently executing snippet IDs for infinite recursion protection.
	 *
	 * @var array
	 */
	private static array $executing = array();

	/**
	 * Currently executing PHP snippet metadata for fatal shutdown auto-recovery.
	 *
	 * @var array|null
	 */
	private static ?array $fatal_guard_snippet = null;

	/**
	 * Whether the fatal shutdown handler has been registered.
	 *
	 * @var bool
	 */
	private static bool $shutdown_registered = false;

	/**
	 * Deferred PHP snippets that have Page conditions and must run on `wp`.
	 *
	 * @var array
	 */
	private static array $deferred_php = array();

	/**
	 * Get snippet storage directory inside uploads.
	 *
	 * @return string
	 */
	public static function dir(): string {
		if ( null !== self::$dir ) {
			return self::$dir;
		}

		$uploads   = wp_get_upload_dir();
		self::$dir = trailingslashit( $uploads['basedir'] ) . 'alphasnippets/';

		return self::$dir;
	}

	/**
	 * Required capability to manage snippets.
	 * Defaults to manage_network_options on Multisite to prevent untrusted sub-site admins executing PHP.
	 *
	 * @return string
	 */
	public static function capability(): string {
		if ( null !== self::$capability ) {
			return self::$capability;
		}

		$default          = is_multisite() ? 'manage_network_options' : 'manage_options';
		self::$capability = (string) apply_filters( 'alphasnippets_capability', $default );

		return self::$capability;
	}

	/**
	 * Check if current user can manage snippets.
	 * Safe to call even before pluggable.php is loaded.
	 *
	 * @return bool
	 */
	public static function can_manage(): bool {
		if ( ! function_exists( 'is_user_logged_in' ) || ! function_exists( 'current_user_can' ) ) {
			return false;
		}

		return is_user_logged_in() && current_user_can( self::capability() );
	}

	/**
	 * Check if the emergency Safe Mode query flag is present in the URL.
	 *
	 * @return bool
	 */
	private static function has_safe_mode_query(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Emergency read-only safe-mode flag.
		return isset( $_GET['alphasnippets_safe_mode'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['alphasnippets_safe_mode'] ) );
	}

	/**
	 * Check if Safe Mode is enabled.
	 * Can be enabled via ALPHA_SNIPPETS_SAFE_MODE constant or ?alphasnippets_safe_mode=1 by an authorized admin.
	 *
	 * @return bool
	 */
	public static function is_safe_mode(): bool {
		if ( defined( 'ALPHA_SNIPPETS_SAFE_MODE' ) && ALPHA_SNIPPETS_SAFE_MODE ) {
			return true;
		}

		if ( self::has_safe_mode_query() && self::can_manage() ) {
			return true;
		}

		return false;
	}

	/**
	 * Validate a snippet ID to prevent path traversal.
	 *
	 * @param mixed $id Snippet identifier.
	 * @return bool
	 */
	public static function is_valid_id( mixed $id ): bool {
		return is_string( $id ) && 1 === preg_match( '/^[a-z0-9_-]{4,64}$/', $id );
	}

	/**
	 * Generate a cryptographically secure snippet ID.
	 *
	 * @return string
	 */
	private static function generate_id(): string {
		try {
			return bin2hex( random_bytes( 6 ) );
		} catch ( Throwable $e ) {
			return strtolower( wp_generate_password( 12, false, false ) );
		}
	}

	/**
	 * Sanitize a list of tag-style group names.
	 *
	 * @param mixed $raw Array or comma-separated string of group names.
	 * @return array
	 */
	public static function sanitize_groups( mixed $raw ): array {
		if ( is_string( $raw ) ) {
			$decoded = json_decode( $raw, true );
			$raw     = is_array( $decoded ) ? $decoded : explode( ',', $raw );
		}

		if ( ! is_array( $raw ) ) {
			return array();
		}

		$clean = array();
		$seen  = array();

		foreach ( $raw as $item ) {
			$label = trim( preg_replace( '/\s+/', ' ', sanitize_text_field( (string) $item ) ) );
			if ( '' === $label ) {
				continue;
			}
			if ( function_exists( 'mb_substr' ) ) {
				$label = mb_substr( $label, 0, 40 );
			} else {
				$label = substr( $label, 0, 40 );
			}

			$key = strtolower( $label );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}

			$seen[ $key ] = true;
			$clean[]      = $label;

			if ( count( $clean ) >= 20 ) {
				break;
			}
		}

		return $clean;
	}

	/**
	 * Collect all distinct group tags with snippet counts and active counts.
	 *
	 * @return array<string, array{name:string, total:int, active:int}>
	 */
	public static function all_groups(): array {
		$groups = array();
		foreach ( self::all() as $snippet ) {
			$is_active = ! empty( $snippet['active'] );
			$tags      = isset( $snippet['groups'] ) && is_array( $snippet['groups'] ) ? $snippet['groups'] : array();
			foreach ( $tags as $tag ) {
				$key = strtolower( (string) $tag );
				if ( ! isset( $groups[ $key ] ) ) {
					$groups[ $key ] = array(
						'name'   => (string) $tag,
						'total'  => 0,
						'active' => 0,
					);
				}
				$groups[ $key ]['total']++;
				if ( $is_active ) {
					$groups[ $key ]['active']++;
				}
			}
		}

		uasort(
			$groups,
			static function ( array $a, array $b ): int {
				return strcasecmp( $a['name'], $b['name'] );
			}
		);

		return $groups;
	}

	/**
	 * Allowed snippet types.
	 *
	 * @return array
	 */
	public static function allowed_types(): array {
		return array( 'php', 'htmlphp', 'css', 'js' );
	}

	/**
	 * Allowed execution locations for a given snippet type.
	 *
	 * @param string $type Snippet type.
	 * @return array
	 */
	public static function allowed_locations( string $type ): array {
		if ( 'htmlphp' === $type ) {
			return array( 'shortcode', 'header', 'body_open', 'footer', 'before_content', 'after_content' );
		}
		if ( 'js' === $type ) {
			return array( 'header', 'footer', 'admin_header', 'admin_footer' );
		}
		return array( 'everywhere', 'frontend', 'admin' );
	}

	/**
	 * Default execution location for a snippet type.
	 *
	 * @param string $type Snippet type.
	 * @return string
	 */
	public static function default_location( string $type ): string {
		if ( 'htmlphp' === $type ) {
			return 'shortcode';
		}
		if ( 'js' === $type ) {
			return 'footer';
		}
		return 'everywhere';
	}

	/**
	 * Compute the absolute file path for a snippet.
	 *
	 * @param string $id   Snippet ID.
	 * @param string $type Snippet type.
	 * @return string|null
	 */
	public static function snippet_file( string $id, string $type ): ?string {
		if ( ! self::is_valid_id( $id ) ) {
			return null;
		}

		$ext = 'php';
		if ( 'css' === $type ) {
			$ext = 'css';
		} elseif ( 'js' === $type ) {
			$ext = 'js';
		}

		return self::dir() . 'snippet-' . $id . '.' . $ext;
	}

	/**
	 * Boot Alpha Snippets safely.
	 * Defers early PHP execution if ?alphasnippets_safe_mode=1 is present so pluggable.php
	 * can verify admin capabilities without triggering fatal errors.
	 *
	 * @return void
	 */
	public static function boot(): void {
		if ( is_admin() ) {
			add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
			add_action( 'admin_init', array( __CLASS__, 'post' ) );
			add_action( 'wp_ajax_as_toggle_edit', array( __CLASS__, 'ajax_toggle_edit' ) );
			add_action( 'wp_ajax_as_search_pages', array( __CLASS__, 'ajax_search_pages' ) );
			add_action( 'wp_ajax_as_group_action', array( __CLASS__, 'ajax_group_action' ) );
			add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_assets' ) );
			add_filter( 'plugin_row_meta', array( __CLASS__, 'plugin_row_meta' ), 10, 4 );
			add_filter( 'plugin_action_links_' . plugin_basename( ALPHA_SNIPPETS_FILE ), array( __CLASS__, 'plugin_action_links' ) );
		}

		// Constant Safe Mode halts all snippet execution immediately.
		if ( defined( 'ALPHA_SNIPPETS_SAFE_MODE' ) && ALPHA_SNIPPETS_SAFE_MODE ) {
			if ( is_admin() ) {
				add_action( 'admin_notices', array( __CLASS__, 'safe_mode_notice' ) );
			}
			return;
		}

		// If ?alphasnippets_safe_mode=1 is present before pluggable.php loads,
		// defer snippet boot to `init` priority 1 so current_user_can() is safe to call.
		if ( self::has_safe_mode_query() && ! function_exists( 'current_user_can' ) ) {
			add_action( 'init', array( __CLASS__, 'boot_runtime' ), 1 );
			return;
		}

		self::boot_runtime();
	}

	/**
	 * Execute and register runtime snippet hooks after Safe Mode verification.
	 *
	 * @return void
	 */
	public static function boot_runtime(): void {
		if ( self::is_safe_mode() ) {
			if ( is_admin() ) {
				add_action( 'admin_notices', array( __CLASS__, 'safe_mode_notice' ) );
			}
			return;
		}

		if ( is_admin() ) {
			if ( self::has_runtime( 'php', true ) ) {
				self::php();
			}
			if ( self::has_runtime( 'css', true ) ) {
				add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_inline_assets' ), 20 );
			}
			if ( self::has_runtime( 'js', true ) ) {
				add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_script_assets' ), 20 );
			}
			return;
		}

		if ( self::has_runtime( 'php', false ) ) {
			self::php();
		}
		if ( self::has_runtime( 'htmlphp', false ) ) {
			self::content_hooks();
		}
		if ( self::has_runtime( 'css', false ) ) {
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ), 20 );
		}
		if ( self::has_runtime( 'js', false ) ) {
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'script_assets' ), 20 );
		}
	}

	/**
	 * Plugin installation hook.
	 *
	 * @return void
	 */
	public static function install(): void {
		if ( ! self::ensure() ) {
			return;
		}

		if ( ! is_file( self::dir() . 'manifest.php' ) ) {
			self::manifest( array() );
		}
	}

	/**
	 * Ensure upload directory and security files exist.
	 *
	 * @return bool
	 */
	private static function ensure(): bool {
		$dir = self::dir();

		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return false;
		}

		$index_html = $dir . 'index.html';
		if ( ! is_file( $index_html ) ) {
			self::write_atomic( $index_html, '' );
		}

		$index_php = $dir . 'index.php';
		if ( ! is_file( $index_php ) ) {
			self::write_atomic( $index_php, "<?php\n// Silence is golden.\n" );
		}

		$htaccess = $dir . '.htaccess';
		if ( ! is_file( $htaccess ) ) {
			self::write_atomic(
				$htaccess,
				"Options -Indexes\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n"
			);
		}

		$webconfig = $dir . 'web.config';
		if ( ! is_file( $webconfig ) ) {
			self::write_atomic(
				$webconfig,
				"<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><directoryBrowse enabled=\"false\"/><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n"
			);
		}

		return is_dir( $dir ) && is_readable( $dir ) && wp_is_writable( $dir );
	}

	/**
	 * Execute a manifest read-modify-write operation under an exclusive file lock
	 * to prevent race conditions during concurrent AJAX/POST requests.
	 *
	 * @param callable $callback Receives current manifest array; returns modified array or null to abort.
	 * @return bool
	 */
	private static function with_manifest_lock( callable $callback ): bool {
		if ( ! self::ensure() ) {
			return false;
		}

		$lock_path = self::dir() . '.manifest.lock';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged
		$fp = @fopen( $lock_path, 'c+' );
		if ( ! $fp ) {
			// Fallback without lock if host disallows fopen on lockfile.
			self::$all = null;
			$updated   = $callback( self::all() );
			return is_array( $updated ) ? self::manifest( $updated ) : false;
		}

		$result = false;
		try {
			if ( flock( $fp, LOCK_EX ) ) {
				self::$all = null;
				$current   = self::all();
				$updated   = $callback( $current );
				if ( is_array( $updated ) ) {
					$result = self::manifest( $updated );
				}
				flock( $fp, LOCK_UN );
			}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $fp );
		}

		return $result;
	}

	/**
	 * Atomically write a file and invalidate OPcache and stat cache.
	 *
	 * @param string $path    Target file path.
	 * @param string $content File contents.
	 * @return bool
	 */
	private static function write_atomic( string $path, string $content ): bool {
		$tmp = $path . '.' . uniqid( 'as_', true ) . '.tmp';

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged
		$bytes = @file_put_contents( $tmp, $content, LOCK_EX );
		if ( false === $bytes ) {
			if ( is_file( $tmp ) ) {
				wp_delete_file( $tmp );
			}
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rename, WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! @rename( $tmp, $path ) ) {
			if ( is_file( $tmp ) ) {
				wp_delete_file( $tmp );
			}
			return false;
		}

		clearstatcache( true, $path );

		if ( function_exists( 'opcache_invalidate' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			@opcache_invalidate( $path, true );
		}

		return true;
	}

	/**
	 * Delete a file safely and invalidate OPcache and stat cache.
	 *
	 * @param string $path Absolute file path.
	 * @return void
	 */
	private static function delete_file( string $path ): void {
		if ( '' === $path || ! is_file( $path ) ) {
			return;
		}

		if ( function_exists( 'opcache_invalidate' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			@opcache_invalidate( $path, true );
		}

		wp_delete_file( $path );
		clearstatcache( true, $path );
	}

	/**
	 * Persist the snippet manifest atomically.
	 *
	 * @param array $snippets Array of snippet metadata arrays.
	 * @return bool
	 */
	private static function manifest( array $snippets ): bool {
		if ( ! self::ensure() ) {
			return false;
		}

		$clean = array();
		foreach ( $snippets as $item ) {
			if ( ! is_array( $item ) || empty( $item['id'] ) || ! self::is_valid_id( $item['id'] ) ) {
				continue;
			}
			$type = in_array( $item['type'] ?? '', self::allowed_types(), true ) ? (string) $item['type'] : 'php';
			$loc  = (string) ( $item['where'] ?? self::default_location( $type ) );
			if ( ! in_array( $loc, self::allowed_locations( $type ), true ) ) {
				$loc = self::default_location( $type );
			}

			$clean[] = array(
				'id'         => $item['id'],
				'name'       => (string) ( $item['name'] ?? '' ),
				'type'       => $type,
				'where'      => $loc,
				'priority'   => max( 1, min( 100, (int) ( $item['priority'] ?? 10 ) ) ),
				'active'     => ! empty( $item['active'] ),
				'groups'     => self::sanitize_groups( $item['groups'] ?? array() ),
				'conditions' => Alpha_Snippets_Conditions::sanitize( $item['conditions'] ?? array() ),
				'updated'    => (int) ( $item['updated'] ?? time() ),
			);
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Flat-file OPcache manifest serialization.
		$export  = var_export( $clean, true );
		$content = "<?php\nif ( ! defined( 'ABSPATH' ) ) {\n\texit;\n}\nreturn " . $export . ";\n";

		$written = self::write_atomic( self::dir() . 'manifest.php', $content );
		if ( $written ) {
			self::$all     = null;
			self::$runtime = array();
		}

		return $written;
	}

	/**
	 * Get all snippets ordered by priority ascending, then ID ascending.
	 * Protected against corrupted manifest files on disk.
	 *
	 * @return array
	 */
	public static function all(): array {
		if ( null !== self::$all ) {
			return self::$all;
		}

		$file = self::dir() . 'manifest.php';
		if ( ! is_file( $file ) || ! is_readable( $file ) ) {
			self::$all = array();
			return self::$all;
		}

		try {
			$data = include $file;
		} catch ( Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( '[Alpha Snippets] Failed to load manifest.php: ' . $e->getMessage() );
			}
			self::$all = array();
			return self::$all;
		}

		if ( ! is_array( $data ) ) {
			self::$all = array();
			return self::$all;
		}

		usort(
			$data,
			static function ( array $a, array $b ): int {
				$priority_a = (int) ( $a['priority'] ?? 10 );
				$priority_b = (int) ( $b['priority'] ?? 10 );

				if ( $priority_a === $priority_b ) {
					return strcmp( (string) ( $a['id'] ?? '' ), (string) ( $b['id'] ?? '' ) );
				}

				return $priority_a <=> $priority_b;
			}
		);

		self::$all = $data;
		return self::$all;
	}

	/**
	 * Get active snippets filtered by type and admin/frontend context.
	 *
	 * @param string $type  Snippet type.
	 * @param bool   $admin True if admin context, false if frontend.
	 * @return array
	 */
	public static function runtime( string $type, bool $admin ): array {
		$key = $type . ':' . ( $admin ? '1' : '0' );
		if ( array_key_exists( $key, self::$runtime ) ) {
			return self::$runtime[ $key ];
		}

		$runtime = array();
		foreach ( self::all() as $snippet ) {
			if ( empty( $snippet['active'] ) || ( $snippet['type'] ?? '' ) !== $type ) {
				continue;
			}

			if ( 'htmlphp' === $type ) {
				if ( ! $admin ) {
					$runtime[] = $snippet;
				}
				continue;
			}

			if ( 'js' === $type ) {
				$where   = $snippet['where'] ?? 'footer';
				$allowed = $admin
					? in_array( $where, array( 'admin_header', 'admin_footer', 'everywhere', 'admin' ), true )
					: in_array( $where, array( 'header', 'footer', 'everywhere', 'frontend' ), true );

				if ( $allowed ) {
					$runtime[] = $snippet;
				}
				continue;
			}

			$where = $snippet['where'] ?? 'everywhere';
			if ( 'everywhere' !== $where && ( $admin ? 'admin' !== $where : 'frontend' !== $where ) ) {
				continue;
			}

			$runtime[] = $snippet;
		}

		self::$runtime[ $key ] = $runtime;
		return self::$runtime[ $key ];
	}

	/**
	 * Check whether any active snippet exists for the given type and context.
	 *
	 * @param string $type  Snippet type.
	 * @param bool   $admin True if admin context.
	 * @return bool
	 */
	public static function has_runtime( string $type, bool $admin ): bool {
		return ! empty( self::runtime( $type, $admin ) );
	}

	/**
	 * Retrieve a single snippet metadata array by ID.
	 *
	 * @param string $id Snippet ID.
	 * @return array|null
	 */
	public static function one( string $id ): ?array {
		if ( ! self::is_valid_id( $id ) ) {
			return null;
		}

		foreach ( self::all() as $snippet ) {
			if ( ( $snippet['id'] ?? '' ) === $id ) {
				return $snippet;
			}
		}

		return null;
	}

	/**
	 * Read stored snippet source code for the editor (stripped of internal guard header).
	 *
	 * @param array $snippet Snippet metadata array.
	 * @return string
	 */
	public static function read_code( array $snippet ): string {
		if ( empty( $snippet['id'] ) || empty( $snippet['type'] ) ) {
			return '';
		}

		$path = self::snippet_file( (string) $snippet['id'], (string) $snippet['type'] );
		if ( ! $path || ! is_file( $path ) || ! is_readable( $path ) ) {
			return '';
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- Local flat-file read.
		$raw = @file_get_contents( $path );
		if ( false === $raw ) {
			return '';
		}

		return self::clean( $raw, (string) $snippet['type'] );
	}

	/**
	 * Sanitize and strip outer wrapper tags from snippet code before saving.
	 *
	 * @param string $code Raw snippet code.
	 * @param string $type Snippet type.
	 * @return string
	 */
	public static function clean( string $code, string $type ): string {
		$code = (string) preg_replace( '/^\xEF\xBB\xBF/', '', $code );

		if ( 'php' === $type ) {
			$code = (string) preg_replace( '/^\s*<\?php\s*/i', '', $code, 1 );
			$code = (string) preg_replace(
				'/^\s*(?:defined\s*\(\s*["\']ABSPATH["\']\s*\)\s*\|\|\s*exit\s*;|if\s*\(\s*!?\s*defined\s*\(\s*["\']ABSPATH["\']\s*\)\s*\)\s*\{?\s*exit\s*;\s*\}?)\s*/i',
				'',
				$code,
				1
			);
			$code = (string) preg_replace( '/\s*\?>\s*$/i', '', $code, 1 );
		} elseif ( 'htmlphp' === $type ) {
			$code = (string) preg_replace(
				'/^\s*<\?php\s*(?:defined\s*\(\s*["\']ABSPATH["\']\s*\)\s*\|\|\s*exit\s*;|if\s*\(\s*!\s*defined\s*\(\s*["\']ABSPATH["\']\s*\)\s*\)\s*\{?\s*exit\s*;\s*\}?)\s*\?>\s*/i',
				'',
				$code,
				1
			);
			$code = (string) preg_replace( '/^\s*<!--\s*begin content\s*-->\s*/i', '', $code, 1 );
			$code = (string) preg_replace( '/\s*<!--\s*end content\s*-->\s*$/i', '', $code, 1 );
		} elseif ( 'css' === $type ) {
			$code = (string) preg_replace( '/^\s*<style[^>]*>\s*/i', '', $code, 1 );
			$code = (string) preg_replace( '/\s*<\/style>\s*$/i', '', $code, 1 );
		} else {
			$code = (string) preg_replace( '/^\s*<script[^>]*>\s*/i', '', $code, 1 );
			$code = (string) preg_replace( '/\s*<\/script>\s*$/i', '', $code, 1 );
		}

		return $code;
	}

	/**
	 * Build the file payload stored on disk for a snippet.
	 *
	 * @param string $code Cleaned snippet code.
	 * @param string $type Snippet type.
	 * @return string
	 */
	private static function format_disk_code( string $code, string $type ): string {
		if ( 'php' === $type ) {
			return "<?php\nif ( ! defined( 'ABSPATH' ) ) {\n\texit;\n}\n" . $code . "\n";
		}

		if ( 'htmlphp' === $type ) {
			return "<?php if ( ! defined( 'ABSPATH' ) ) { exit; } ?>\n" . $code;
		}

		return $code;
	}

	/**
	 * Validate PHP syntax safely without executing code.
	 * Returns true if valid, or an error string if invalid.
	 *
	 * @param string $code Cleaned PHP code.
	 * @return true|string
	 */
	public static function validate_php( string $code ): true|string {
		$code = trim( $code );
		if ( '' === $code ) {
			return true;
		}

		$test_code = "<?php\n" . $code;

		if ( defined( 'TOKEN_PARSE' ) ) {
			try {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				@token_get_all( $test_code, TOKEN_PARSE );
			} catch ( ParseError $e ) {
				return $e->getMessage() . ' on line ' . max( 1, $e->getLine() - 1 );
			} catch ( Throwable $e ) {
				return $e->getMessage();
			}
			return true;
		}

		return self::validate_delimiters( $test_code );
	}

	/**
	 * Validate mixed HTML + PHP syntax safely without executing code.
	 * Returns true if valid, or an error string if invalid.
	 *
	 * @param string $code Cleaned HTML+PHP code.
	 * @return true|string
	 */
	public static function validate_htmlphp( string $code ): true|string {
		if ( '' === trim( $code ) || false === strpos( $code, '<?' ) ) {
			return true;
		}

		if ( defined( 'TOKEN_PARSE' ) ) {
			try {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				@token_get_all( $code, TOKEN_PARSE );
			} catch ( ParseError $e ) {
				return $e->getMessage() . ' on line ' . max( 1, $e->getLine() );
			} catch ( Throwable $e ) {
				return $e->getMessage();
			}
			return true;
		}

		return self::validate_delimiters( $code );
	}

	/**
	 * Fallback delimiter balance checker for environments without TOKEN_PARSE.
	 *
	 * @param string $source Full PHP source string.
	 * @return true|string
	 */
	private static function validate_delimiters( string $source ): true|string {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$tokens   = @token_get_all( $source );
		$braces   = 0;
		$parens   = 0;
		$brackets = 0;

		foreach ( $tokens as $token ) {
			if ( is_string( $token ) ) {
				if ( '{' === $token ) {
					$braces++;
				} elseif ( '}' === $token ) {
					$braces--;
					if ( $braces < 0 ) {
						return 'Unmatched closing brace }';
					}
				} elseif ( '(' === $token ) {
					$parens++;
				} elseif ( ')' === $token ) {
					$parens--;
					if ( $parens < 0 ) {
						return 'Unmatched closing parenthesis )';
					}
				} elseif ( '[' === $token ) {
					$brackets++;
				} elseif ( ']' === $token ) {
					$brackets--;
					if ( $brackets < 0 ) {
						return 'Unclosed bracket ]';
					}
				}
			}
		}

		if ( 0 !== $braces ) {
			return 'Unclosed brace {';
		}
		if ( 0 !== $parens ) {
			return 'Unclosed parenthesis (';
		}
		if ( 0 !== $brackets ) {
			return 'Unclosed bracket [';
		}

		return true;
	}

	/**
	 * Register the fatal-error shutdown guard once per request.
	 * If an active PHP snippet triggers an uncatchable fatal error, it is automatically
	 * deactivated so the administrator is never locked out of WordPress.
	 *
	 * @return void
	 */
	private static function register_fatal_guard(): void {
		if ( self::$shutdown_registered ) {
			return;
		}

		self::$shutdown_registered = true;

		register_shutdown_function(
			static function (): void {
				$snippet = self::$fatal_guard_snippet;
				if ( null === $snippet ) {
					return;
				}

				$error = error_get_last();
				if ( ! is_array( $error ) ) {
					return;
				}

				$fatal_types = array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR );
				if ( ! in_array( (int) ( $error['type'] ?? 0 ), $fatal_types, true ) ) {
					return;
				}

				$id = (string) ( $snippet['id'] ?? '' );
				if ( self::is_valid_id( $id ) ) {
					self::with_manifest_lock(
						static function ( array $all ) use ( $id ): array {
							foreach ( $all as $index => $item ) {
								if ( ( $item['id'] ?? '' ) === $id ) {
									$all[ $index ]['active']  = false;
									$all[ $index ]['updated'] = time();
									break;
								}
							}
							return $all;
						}
					);
				}

				$name = ! empty( $snippet['name'] ) ? (string) $snippet['name'] : $id;
				$msg  = sprintf(
					/* translators: 1: snippet name, 2: fatal error message */
					__( 'Snippet "%1$s" was automatically deactivated due to a fatal error: %2$s', 'alphasnippets' ),
					$name,
					(string) ( $error['message'] ?? 'Fatal error' )
				);

				set_transient( 'alphasnippets_last_error', $msg, 600 );
			}
		);
	}

	/**
	 * Execute active PHP snippets for the current context.
	 * PHP snippets with active Page conditions are automatically deferred to the `wp` hook.
	 *
	 * @return void
	 */
	public static function php(): void {
		$snippets = self::runtime( 'php', is_admin() );
		if ( empty( $snippets ) ) {
			return;
		}

		self::register_fatal_guard();

		foreach ( $snippets as $snippet ) {
			$conditions = $snippet['conditions'] ?? array();

			// If a frontend PHP snippet has a Page condition, defer execution to `wp`
			// so WordPress conditional tags (is_front_page, is_home, is_page) are available.
			if ( ! is_admin() && Alpha_Snippets_Conditions::has_page_condition( $conditions ) ) {
				self::$deferred_php[] = $snippet;
				continue;
			}

			if ( ! Alpha_Snippets_Conditions::matches( $conditions ) ) {
				continue;
			}

			self::execute_php_snippet( $snippet );
		}

		if ( ! empty( self::$deferred_php ) ) {
			add_action( 'wp', array( __CLASS__, 'run_deferred_php' ), 1 );
		}
	}

	/**
	 * Run PHP snippets that were deferred to the `wp` hook for Page condition evaluation.
	 *
	 * @return void
	 */
	public static function run_deferred_php(): void {
		if ( self::is_safe_mode() || empty( self::$deferred_php ) ) {
			return;
		}

		self::register_fatal_guard();

		foreach ( self::$deferred_php as $snippet ) {
			if ( ! Alpha_Snippets_Conditions::matches( $snippet['conditions'] ?? array() ) ) {
				continue;
			}

			self::execute_php_snippet( $snippet );
		}

		self::$deferred_php = array();
	}

	/**
	 * Safely include and execute a single PHP snippet file.
	 *
	 * @param array $snippet Snippet metadata.
	 * @return void
	 */
	private static function execute_php_snippet( array $snippet ): void {
		$id = (string) ( $snippet['id'] ?? '' );
		if ( '' === $id || ! empty( self::$executing[ $id ] ) ) {
			return;
		}

		$path = self::snippet_file( $id, 'php' );
		if ( ! $path || ! is_file( $path ) || ! is_readable( $path ) ) {
			return;
		}

		self::$executing[ $id ]    = true;
		self::$fatal_guard_snippet = $snippet;
		try {
			include $path;
		} catch ( Throwable $e ) {
			self::record_runtime_error( $snippet, $e );
		} finally {
			self::$fatal_guard_snippet = null;
			unset( self::$executing[ $id ] );
		}
	}

	/**
	 * Register HTML+PHP content hooks and shortcode on frontend.
	 *
	 * @return void
	 */
	public static function content_hooks(): void {
		add_shortcode( 'alpha_snippet', array( __CLASS__, 'shortcode' ) );

		$snippets = self::runtime( 'htmlphp', false );
		$by_where = array();
		foreach ( $snippets as $snippet ) {
			$where = $snippet['where'] ?? 'shortcode';
			if ( 'shortcode' === $where ) {
				continue;
			}
			$by_where[ $where ][] = $snippet;
		}

		if ( ! empty( $by_where['header'] ) ) {
			add_action(
				'wp_head',
				static function () use ( $by_where ): void {
					foreach ( $by_where['header'] as $s ) {
						if ( ! Alpha_Snippets_Conditions::matches( $s['conditions'] ?? array() ) ) {
							continue;
						}
						// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Intentional administrator-authored HTML/PHP snippet output.
						echo self::execute_htmlphp( $s );
					}
				},
				20
			);
		}

		if ( ! empty( $by_where['body_open'] ) ) {
			add_action(
				'wp_body_open',
				static function () use ( $by_where ): void {
					foreach ( $by_where['body_open'] as $s ) {
						if ( ! Alpha_Snippets_Conditions::matches( $s['conditions'] ?? array() ) ) {
							continue;
						}
						// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Intentional administrator-authored HTML/PHP snippet output.
						echo self::execute_htmlphp( $s );
					}
				},
				20
			);
		}

		if ( ! empty( $by_where['footer'] ) ) {
			add_action(
				'wp_footer',
				static function () use ( $by_where ): void {
					foreach ( $by_where['footer'] as $s ) {
						if ( ! Alpha_Snippets_Conditions::matches( $s['conditions'] ?? array() ) ) {
							continue;
						}
						// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Intentional administrator-authored HTML/PHP snippet output.
						echo self::execute_htmlphp( $s );
					}
				},
				20
			);
		}

		if ( ! empty( $by_where['before_content'] ) || ! empty( $by_where['after_content'] ) ) {
			add_filter(
				'the_content',
				static function ( string $content ) use ( $by_where ): string {
					if ( ! is_singular() || ! in_the_loop() || ! is_main_query() ) {
						return $content;
					}

					$before = '';
					if ( ! empty( $by_where['before_content'] ) ) {
						foreach ( $by_where['before_content'] as $s ) {
							if ( ! Alpha_Snippets_Conditions::matches( $s['conditions'] ?? array() ) ) {
								continue;
							}
							$before .= self::execute_htmlphp( $s );
						}
					}

					$after = '';
					if ( ! empty( $by_where['after_content'] ) ) {
						foreach ( $by_where['after_content'] as $s ) {
							if ( ! Alpha_Snippets_Conditions::matches( $s['conditions'] ?? array() ) ) {
								continue;
							}
							$after .= self::execute_htmlphp( $s );
						}
					}

					return $before . $content . $after;
				},
				20
			);
		}
	}

	/**
	 * Render [alpha_snippet id="..."] shortcode.
	 *
	 * @param array|string $atts Shortcode attributes.
	 * @return string
	 */
	public static function shortcode( array|string $atts ): string {
		$atts = shortcode_atts( array( 'id' => '' ), (array) $atts, 'alpha_snippet' );
		$id   = sanitize_key( (string) $atts['id'] );

		if ( ! self::is_valid_id( $id ) ) {
			return '';
		}

		$snippet = self::one( $id );
		if ( ! $snippet || empty( $snippet['active'] ) || 'htmlphp' !== ( $snippet['type'] ?? '' ) ) {
			return '';
		}

		if ( ! Alpha_Snippets_Conditions::matches( $snippet['conditions'] ?? array() ) ) {
			return '';
		}

		return self::execute_htmlphp( $snippet );
	}

	/**
	 * Execute a single HTML+PHP snippet with output buffering and recursion protection.
	 *
	 * @param array $snippet Snippet metadata.
	 * @return string
	 */
	private static function execute_htmlphp( array $snippet ): string {
		$id = (string) ( $snippet['id'] ?? '' );
		if ( '' === $id || ! empty( self::$executing[ $id ] ) ) {
			return '';
		}

		$path = self::snippet_file( $id, 'htmlphp' );
		if ( ! $path || ! is_file( $path ) || ! is_readable( $path ) ) {
			return '';
		}

		self::register_fatal_guard();
		self::$executing[ $id ]    = true;
		self::$fatal_guard_snippet = $snippet;
		ob_start();
		try {
			include $path;
			$output = (string) ob_get_clean();
		} catch ( Throwable $e ) {
			ob_end_clean();
			self::record_runtime_error( $snippet, $e );
			$output = '';
		} finally {
			self::$fatal_guard_snippet = null;
			unset( self::$executing[ $id ] );
		}

		return '' !== $output ? do_shortcode( $output ) : '';
	}

	/**
	 * Record a runtime snippet error for admin diagnostics without crashing the site.
	 *
	 * @param array     $snippet Snippet metadata.
	 * @param Throwable $e       Thrown error or exception.
	 * @return void
	 */
	private static function record_runtime_error( array $snippet, Throwable $e ): void {
		$name = ! empty( $snippet['name'] ) ? (string) $snippet['name'] : (string) ( $snippet['id'] ?? 'unknown' );
		$msg  = sprintf(
			/* translators: 1: snippet name, 2: error message */
			__( 'Snippet "%1$s" threw an error: %2$s', 'alphasnippets' ),
			$name,
			$e->getMessage()
		);

		set_transient( 'alphasnippets_last_error', $msg, 300 );

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Only logged when WP_DEBUG is active.
			error_log( '[Alpha Snippets] ' . $msg );
		}
	}

	/**
	 * Enqueue frontend CSS snippets cleanly via wp_add_inline_style.
	 *
	 * @return void
	 */
	public static function assets(): void {
		self::enqueue_inline_css( false );
	}

	/**
	 * Enqueue admin CSS snippets cleanly via wp_add_inline_style.
	 *
	 * @return void
	 */
	public static function admin_inline_assets(): void {
		self::enqueue_inline_css( true );
	}

	/**
	 * Helper to register and attach active inline CSS snippets.
	 *
	 * @param bool $admin True for admin context.
	 * @return void
	 */
	private static function enqueue_inline_css( bool $admin ): void {
		$snippets = self::runtime( 'css', $admin );
		if ( empty( $snippets ) ) {
			return;
		}

		$buffer = array();
		foreach ( $snippets as $snippet ) {
			if ( ! Alpha_Snippets_Conditions::matches( $snippet['conditions'] ?? array() ) ) {
				continue;
			}
			$code = trim( self::read_code( $snippet ) );
			if ( '' !== $code ) {
				$buffer[] = $code;
			}
		}

		if ( empty( $buffer ) ) {
			return;
		}

		$handle = $admin ? 'alphasnippets-inline-admin' : 'alphasnippets-inline-front';
		wp_register_style( $handle, false, array(), ALPHA_SNIPPETS_VERSION );
		wp_enqueue_style( $handle );
		wp_add_inline_style( $handle, implode( "\n", $buffer ) );
	}

	/**
	 * Enqueue frontend JS snippets cleanly via wp_add_inline_script.
	 *
	 * @return void
	 */
	public static function script_assets(): void {
		self::enqueue_inline_js( false );
	}

	/**
	 * Enqueue admin JS snippets cleanly via wp_add_inline_script.
	 *
	 * @return void
	 */
	public static function admin_script_assets(): void {
		self::enqueue_inline_js( true );
	}

	/**
	 * Helper to register and attach active inline JS snippets in header or footer.
	 *
	 * @param bool $admin True for admin context.
	 * @return void
	 */
	private static function enqueue_inline_js( bool $admin ): void {
		$snippets = self::runtime( 'js', $admin );
		if ( empty( $snippets ) ) {
			return;
		}

		$header = array();
		$footer = array();

		foreach ( $snippets as $snippet ) {
			if ( ! Alpha_Snippets_Conditions::matches( $snippet['conditions'] ?? array() ) ) {
				continue;
			}
			$code = trim( self::read_code( $snippet ) );
			if ( '' === $code ) {
				continue;
			}

			$where = $snippet['where'] ?? 'footer';
			if ( 'header' === $where || 'admin_header' === $where ) {
				$header[] = $code;
			} else {
				$footer[] = $code;
			}
		}

		$prefix = $admin ? 'alphasnippets-js-admin' : 'alphasnippets-js-front';

		if ( ! empty( $header ) ) {
			$handle = $prefix . '-header';
			wp_register_script( $handle, false, array(), ALPHA_SNIPPETS_VERSION, false );
			wp_enqueue_script( $handle );
			wp_add_inline_script( $handle, implode( "\n", $header ) );
		}

		if ( ! empty( $footer ) ) {
			$handle = $prefix . '-footer';
			wp_register_script( $handle, false, array(), ALPHA_SNIPPETS_VERSION, true );
			wp_enqueue_script( $handle );
			wp_add_inline_script( $handle, implode( "\n", $footer ) );
		}
	}

	/**
	 * Register the Alpha Snippets admin menu page.
	 *
	 * @return void
	 */
	public static function menu(): void {
		add_menu_page(
			__( 'Alpha Snippets', 'alphasnippets' ),
			__( 'Alpha Snippets', 'alphasnippets' ),
			self::capability(),
			'alphasnippets',
			array( __CLASS__, 'render' ),
			'dashicons-editor-code',
			80
		);
	}

	/**
	 * Enqueue admin UI CSS and JS exclusively on the Alpha Snippets page.
	 *
	 * @param string $hook Current admin page hook suffix.
	 * @return void
	 */
	public static function admin_assets( string $hook ): void {
		if ( 'toplevel_page_alphasnippets' !== $hook ) {
			return;
		}

		wp_enqueue_style(
			'alphasnippets-admin',
			ALPHA_SNIPPETS_URL . 'assets/admin.min.css',
			array(),
			ALPHA_SNIPPETS_VERSION
		);

		wp_add_inline_style(
			'alphasnippets-admin',
			'#wpcontent{padding-left:0!important}#wpbody-content{padding-bottom:0!important}#wpfooter,.update-nag,.notice:not(.as-safe-notice){display:none!important}'
		);

		wp_enqueue_script(
			'alphasnippets-admin',
			ALPHA_SNIPPETS_URL . 'assets/admin.min.js',
			array(),
			ALPHA_SNIPPETS_VERSION,
			true
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view routing parameter.
		$view    = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'list';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view routing parameter.
		$edit_id = isset( $_GET['id'] ) ? sanitize_key( wp_unslash( $_GET['id'] ) ) : '';

		$page_labels = array(
			'front_page' => __( 'Homepage / Front Page', 'alphasnippets' ),
			'blog_page'  => __( 'Blog / Posts Page', 'alphasnippets' ),
		);

		if ( 'edit' === $view && '' !== $edit_id ) {
			$editing = self::one( $edit_id );
			if ( $editing && ! empty( $editing['conditions'] ) ) {
				$page_labels = Alpha_Snippets_Conditions::resolve_page_labels( $editing['conditions'] );
			}
		}

		$existing_groups = array_values( array_column( self::all_groups(), 'name' ) );

		wp_localize_script(
			'alphasnippets-admin',
			'ASAdmin',
			array(
				'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
				'toggleNonce'    => wp_create_nonce( 'as_toggle_edit' ),
				'searchNonce'    => wp_create_nonce( 'as_search_pages' ),
				'groupNonce'     => wp_create_nonce( 'as_group_action' ),
				'timezone'       => wp_timezone_string(),
				'existingGroups' => $existing_groups,
				'pageLabels'     => $page_labels,
				'i18n'           => array(
					'confirmDelete'      => __( 'Delete this snippet permanently?', 'alphasnippets' ),
					'confirmRemoveGroup' => __( 'Remove this tag from all snippets? (Snippets themselves will NOT be deleted.)', 'alphasnippets' ),
					'searchPages'        => __( 'Search pages...', 'alphasnippets' ),
					'noPagesFound'       => __( 'No matching pages found.', 'alphasnippets' ),
					'loading'            => __( 'Searching...', 'alphasnippets' ),
					'dateLabel'          => __( 'Date & Time', 'alphasnippets' ),
					'pageLabel'          => __( 'Page', 'alphasnippets' ),
					'includeLabel'       => __( 'Include', 'alphasnippets' ),
					'excludeLabel'       => __( 'Exclude', 'alphasnippets' ),
					'dateRangeLabel'     => __( 'Date Range', 'alphasnippets' ),
					'timeRangeLabel'     => __( 'Time Range', 'alphasnippets' ),
					'dayOfWeekLabel'     => __( 'Day of the Week', 'alphasnippets' ),
					'addAndRule'         => __( '+ AND Rule', 'alphasnippets' ),
					'addOrGroup'         => __( '+ Add OR Group', 'alphasnippets' ),
					'orDivider'          => __( 'OR', 'alphasnippets' ),
					'fromLabel'          => __( 'From', 'alphasnippets' ),
					'toLabel'            => __( 'To', 'alphasnippets' ),
					'phpPageDeferNote'   => __( 'Note: PHP snippets with Page conditions automatically execute on the WordPress `wp` hook so the current page can be detected.', 'alphasnippets' ),
					'days'               => array(
						1 => __( 'Mon', 'alphasnippets' ),
						2 => __( 'Tue', 'alphasnippets' ),
						3 => __( 'Wed', 'alphasnippets' ),
						4 => __( 'Thu', 'alphasnippets' ),
						5 => __( 'Fri', 'alphasnippets' ),
						6 => __( 'Sat', 'alphasnippets' ),
						7 => __( 'Sun', 'alphasnippets' ),
					),
				),
			)
		);
	}

	/**
	 * Display admin notice when Safe Mode is active.
	 *
	 * @return void
	 */
	public static function safe_mode_notice(): void {
		if ( ! self::can_manage() ) {
			return;
		}

		$is_constant = defined( 'ALPHA_SNIPPETS_SAFE_MODE' ) && ALPHA_SNIPPETS_SAFE_MODE;
		$exit_url    = remove_query_arg( 'alphasnippets_safe_mode' );

		echo '<div class="notice notice-warning as-safe-notice"><p>';
		echo '<strong>' . esc_html__( 'Alpha Snippets Safe Mode is active.', 'alphasnippets' ) . '</strong> ';
		echo esc_html__( 'All snippets are temporarily paused.', 'alphasnippets' );
		if ( ! $is_constant ) {
			echo ' <a href="' . esc_url( $exit_url ) . '">' . esc_html__( 'Exit Safe Mode', 'alphasnippets' ) . '</a>';
		}
		echo '</p></div>';
	}

	/**
	 * Add Settings action link on the Plugins screen.
	 *
	 * @param array $links Existing action links.
	 * @return array
	 */
	public static function plugin_action_links( array $links ): array {
		$settings = '<a href="' . esc_url( admin_url( 'admin.php?page=alphasnippets' ) ) . '">' . esc_html__( 'Snippets', 'alphasnippets' ) . '</a>';
		array_unshift( $links, $settings );
		return $links;
	}

	/**
	 * Add helpful metadata links on the Plugins screen.
	 *
	 * @param array  $links Existing row meta links.
	 * @param string $file  Plugin basename.
	 * @return array
	 */
	public static function plugin_row_meta( array $links, string $file ): array {
		if ( plugin_basename( ALPHA_SNIPPETS_FILE ) !== $file ) {
			return $links;
		}

		$links[] = '<a href="' . esc_url( admin_url( 'admin.php?page=alphasnippets&alphasnippets_safe_mode=1' ) ) . '">' . esc_html__( 'Safe Mode', 'alphasnippets' ) . '</a>';
		$links[] = '<a href="https://github.com/vistavisuals/alphasnippets" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Contribute', 'alphasnippets' ) . '</a>';
		return $links;
	}

	/**
	 * Handle form POST actions (save, toggle, duplicate, delete).
	 *
	 * @return void
	 */
	public static function post(): void {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			return;
		}

		if ( empty( $_POST['as_action'] ) ) {
			return;
		}

		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to manage Alpha Snippets.', 'alphasnippets' ), 403 );
		}

		$action = sanitize_key( wp_unslash( $_POST['as_action'] ) );
		$nonce  = isset( $_POST['as_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['as_nonce'] ) ) : '';

		if ( ! wp_verify_nonce( $nonce, 'as_action_' . $action ) ) {
			wp_die( esc_html__( 'Security check failed. Please try again.', 'alphasnippets' ), 403 );
		}

		if ( 'save' === $action ) {
			self::handle_save();
		} elseif ( 'toggle' === $action ) {
			self::handle_toggle();
		} elseif ( 'duplicate' === $action ) {
			self::handle_duplicate();
		} elseif ( 'delete' === $action ) {
			self::handle_delete();
		}
	}

	/**
	 * Save (create or update) a snippet from POST data.
	 *
	 * @return void
	 */
	private static function handle_save(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified in self::post().
		$raw_id     = isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '';
		$id         = self::is_valid_id( $raw_id ) ? $raw_id : self::generate_id();
		$name       = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		$type       = isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : 'php';
		$where      = isset( $_POST['where'] ) ? sanitize_key( wp_unslash( $_POST['where'] ) ) : '';
		$priority   = isset( $_POST['priority'] ) ? max( 1, min( 100, absint( $_POST['priority'] ) ) ) : 10;
		$active     = isset( $_POST['active'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['active'] ) );
		$raw_groups = isset( $_POST['groups'] ) ? sanitize_text_field( wp_unslash( $_POST['groups'] ) ) : '';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON payload sanitized by Alpha_Snippets_Conditions::sanitize().
		$raw_conds  = isset( $_POST['conditions'] ) ? (string) wp_unslash( $_POST['conditions'] ) : '';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Code snippets intentionally contain raw PHP/HTML/CSS/JS authored by authorized administrators.
		$raw_code   = isset( $_POST['code'] ) ? (string) wp_unslash( $_POST['code'] ) : '';
		// phpcs:enable

		if ( ! in_array( $type, self::allowed_types(), true ) ) {
			$type = 'php';
		}

		if ( ! in_array( $where, self::allowed_locations( $type ), true ) ) {
			$where = self::default_location( $type );
		}

		if ( '' === trim( $name ) ) {
			$name = __( 'Untitled Snippet', 'alphasnippets' );
		}

		$groups     = self::sanitize_groups( $raw_groups );
		$conditions = Alpha_Snippets_Conditions::sanitize( $raw_conds );
		$code       = self::clean( $raw_code, $type );

		if ( 'php' === $type ) {
			$check = self::validate_php( $code );
			if ( true !== $check ) {
				set_transient( 'alphasnippets_flash_error', $check, 60 );
				$active = false;
			}
		} elseif ( 'htmlphp' === $type ) {
			$check = self::validate_htmlphp( $code );
			if ( true !== $check ) {
				set_transient( 'alphasnippets_flash_error', $check, 60 );
				$active = false;
			}
		}

		if ( ! self::ensure() ) {
			set_transient( 'alphasnippets_flash_error', __( 'Unable to write to uploads/alphasnippets directory.', 'alphasnippets' ), 60 );
			wp_safe_redirect( self::admin_url( array( 'view' => 'edit', 'id' => $id ) ) );
			exit;
		}

		$existing = self::one( $id );
		if ( $existing && ( $existing['type'] ?? '' ) !== $type ) {
			$old_file = self::snippet_file( $id, (string) $existing['type'] );
			$new_file = self::snippet_file( $id, $type );
			if ( $old_file && $old_file !== $new_file ) {
				self::delete_file( $old_file );
			}
		}

		$file = self::snippet_file( $id, $type );
		if ( ! $file || ! self::write_atomic( $file, self::format_disk_code( $code, $type ) ) ) {
			set_transient( 'alphasnippets_flash_error', __( 'Failed to save snippet file.', 'alphasnippets' ), 60 );
			wp_safe_redirect( self::admin_url( array( 'view' => 'edit', 'id' => $id ) ) );
			exit;
		}

		$entry = array(
			'id'         => $id,
			'name'       => $name,
			'type'       => $type,
			'where'      => $where,
			'priority'   => $priority,
			'active'     => $active,
			'groups'     => $groups,
			'conditions' => $conditions,
			'updated'    => time(),
		);

		self::with_manifest_lock(
			static function ( array $all ) use ( $id, $entry ): array {
				$updated = false;
				foreach ( $all as $index => $item ) {
					if ( ( $item['id'] ?? '' ) === $id ) {
						$all[ $index ] = $entry;
						$updated       = true;
						break;
					}
				}
				if ( ! $updated ) {
					$all[] = $entry;
				}
				return $all;
			}
		);

		$notice = get_transient( 'alphasnippets_flash_error' ) ? 'syntax_error' : 'saved';
		wp_safe_redirect(
			self::admin_url(
				array(
					'view'   => 'edit',
					'id'     => $id,
					'notice' => $notice,
				)
			)
		);
		exit;
	}

	/**
	 * Toggle snippet active state from list view POST fallback.
	 *
	 * @return void
	 */
	private static function handle_toggle(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in self::post().
		$id = isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '';
		if ( ! self::is_valid_id( $id ) ) {
			wp_safe_redirect( self::admin_url() );
			exit;
		}

		$syntax_err = null;
		self::with_manifest_lock(
			static function ( array $all ) use ( $id, &$syntax_err ): ?array {
				foreach ( $all as $index => $item ) {
					if ( ( $item['id'] ?? '' ) !== $id ) {
						continue;
					}

					$next = empty( $item['active'] );
					if ( $next && in_array( $item['type'] ?? '', array( 'php', 'htmlphp' ), true ) ) {
						$code  = self::read_code( $item );
						$check = ( 'php' === $item['type'] ) ? self::validate_php( $code ) : self::validate_htmlphp( $code );
						if ( true !== $check ) {
							$syntax_err = $check;
							return null;
						}
					}

					$all[ $index ]['active']  = $next;
					$all[ $index ]['updated'] = time();
					return $all;
				}
				return null;
			}
		);

		if ( null !== $syntax_err ) {
			set_transient( 'alphasnippets_flash_error', $syntax_err, 60 );
			wp_safe_redirect( self::admin_url( array( 'notice' => 'syntax_error' ) ) );
			exit;
		}

		wp_safe_redirect( self::admin_url( array( 'notice' => 'toggled' ) ) );
		exit;
	}

	/**
	 * Duplicate an existing snippet (created inactive for safety).
	 *
	 * @return void
	 */
	private static function handle_duplicate(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in self::post().
		$id      = isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '';
		$snippet = self::one( $id );
		if ( ! $snippet || ! self::ensure() ) {
			wp_safe_redirect( self::admin_url() );
			exit;
		}

		$new_id   = self::generate_id();
		$type     = (string) ( $snippet['type'] ?? 'php' );
		$code     = self::read_code( $snippet );
		$new_file = self::snippet_file( $new_id, $type );

		if ( $new_file && self::write_atomic( $new_file, self::format_disk_code( $code, $type ) ) ) {
			$copy = array(
				'id'         => $new_id,
				/* translators: %s: original snippet name */
				'name'       => sprintf( __( '%s (Copy)', 'alphasnippets' ), (string) $snippet['name'] ),
				'type'       => $type,
				'where'      => (string) ( $snippet['where'] ?? self::default_location( $type ) ),
				'priority'   => (int) ( $snippet['priority'] ?? 10 ),
				'active'     => false,
				'groups'     => $snippet['groups'] ?? array(),
				'conditions' => $snippet['conditions'] ?? Alpha_Snippets_Conditions::defaults(),
				'updated'    => time(),
			);

			self::with_manifest_lock(
				static function ( array $all ) use ( $copy ): array {
					$all[] = $copy;
					return $all;
				}
			);
		}

		wp_safe_redirect( self::admin_url( array( 'notice' => 'duplicated' ) ) );
		exit;
	}

	/**
	 * Delete a snippet permanently from disk and manifest.
	 *
	 * @return void
	 */
	private static function handle_delete(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in self::post().
		$id      = isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '';
		$snippet = self::one( $id );
		if ( ! $snippet ) {
			wp_safe_redirect( self::admin_url() );
			exit;
		}

		$file = self::snippet_file( $id, (string) ( $snippet['type'] ?? 'php' ) );
		if ( $file ) {
			self::delete_file( $file );
		}

		self::with_manifest_lock(
			static function ( array $all ) use ( $id ): array {
				$remaining = array();
				foreach ( $all as $item ) {
					if ( ( $item['id'] ?? '' ) !== $id ) {
						$remaining[] = $item;
					}
				}
				return $remaining;
			}
		);

		wp_safe_redirect( self::admin_url( array( 'notice' => 'deleted' ) ) );
		exit;
	}

	/**
	 * AJAX handler for toggling snippet status from list view or editor header switch.
	 *
	 * @return void
	 */
	public static function ajax_toggle_edit(): void {
		if ( ! self::can_manage() ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'alphasnippets' ) ), 403 );
		}

		if ( ! check_ajax_referer( 'as_toggle_edit', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid security token.', 'alphasnippets' ) ), 403 );
		}

		$id = isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '';
		if ( ! self::is_valid_id( $id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid snippet ID.', 'alphasnippets' ) ), 400 );
		}

		$found      = false;
		$state      = false;
		$syntax_err = null;

		$saved = self::with_manifest_lock(
			static function ( array $all ) use ( $id, &$found, &$state, &$syntax_err ): ?array {
				foreach ( $all as $index => $item ) {
					if ( ( $item['id'] ?? '' ) !== $id ) {
						continue;
					}

					$found = true;
					$next  = empty( $item['active'] );
					if ( $next && in_array( $item['type'] ?? '', array( 'php', 'htmlphp' ), true ) ) {
						$code  = self::read_code( $item );
						$check = ( 'php' === $item['type'] ) ? self::validate_php( $code ) : self::validate_htmlphp( $code );
						if ( true !== $check ) {
							$syntax_err = $check;
							return null;
						}
					}

					$all[ $index ]['active']  = $next;
					$all[ $index ]['updated'] = time();
					$state                    = $next;
					return $all;
				}
				return null;
			}
		);

		if ( null !== $syntax_err ) {
			wp_send_json_error( array( 'message' => $syntax_err ), 400 );
		}

		if ( ! $found ) {
			wp_send_json_error( array( 'message' => __( 'Snippet not found.', 'alphasnippets' ) ), 404 );
		}

		if ( ! $saved ) {
			wp_send_json_error( array( 'message' => __( 'Could not update snippet status.', 'alphasnippets' ) ), 500 );
		}

		wp_send_json_success( array( 'active' => $state ) );
	}

	/**
	 * AJAX handler for searchable WordPress Page selector in Conditional Logic.
	 *
	 * @return void
	 */
	public static function ajax_search_pages(): void {
		if ( ! self::can_manage() ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'alphasnippets' ) ), 403 );
		}

		if ( ! check_ajax_referer( 'as_search_pages', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid security token.', 'alphasnippets' ) ), 403 );
		}

		$term = isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( $_GET['q'] ) ) : '';

		$special = array(
			array(
				'id'    => 'front_page',
				'title' => __( 'Homepage / Front Page', 'alphasnippets' ),
				'meta'  => __( 'Special', 'alphasnippets' ),
			),
			array(
				'id'    => 'blog_page',
				'title' => __( 'Blog / Posts Page', 'alphasnippets' ),
				'meta'  => __( 'Special', 'alphasnippets' ),
			),
		);

		$results = array();
		foreach ( $special as $item ) {
			if ( '' === $term || false !== stripos( $item['title'], $term ) ) {
				$results[] = $item;
			}
		}

		$query_args = array(
			'post_type'      => 'page',
			'post_status'    => array( 'publish', 'private' ),
			'posts_per_page' => 25,
			'orderby'        => 'title',
			'order'          => 'ASC',
			'no_found_rows'  => true,
		);

		if ( '' !== $term ) {
			$query_args['s'] = $term;
		}

		$pages = get_posts( $query_args );
		foreach ( $pages as $page ) {
			$title     = '' !== trim( $page->post_title ) ? $page->post_title : sprintf( '#%d', $page->ID );
			$results[] = array(
				'id'    => (string) $page->ID,
				'title' => $title,
				'meta'  => '/' . $page->post_name,
			);
		}

		wp_send_json_success( array( 'pages' => $results ) );
	}

	/**
	 * AJAX handler for bulk group actions (enable all, disable all, remove group tag).
	 *
	 * @return void
	 */
	public static function ajax_group_action(): void {
		if ( ! self::can_manage() ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'alphasnippets' ) ), 403 );
		}

		if ( ! check_ajax_referer( 'as_group_action', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid security token.', 'alphasnippets' ) ), 403 );
		}

		$group = isset( $_POST['group'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['group'] ) ) ) : '';
		$op    = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';

		if ( '' === $group || ! in_array( $op, array( 'enable', 'disable', 'remove' ), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid group action.', 'alphasnippets' ) ), 400 );
		}

		$group_key = strtolower( $group );
		$affected  = 0;
		$skipped   = 0;

		$saved = self::with_manifest_lock(
			static function ( array $all ) use ( $group_key, $op, &$affected, &$skipped ): array {
				foreach ( $all as $index => $item ) {
					$tags    = isset( $item['groups'] ) && is_array( $item['groups'] ) ? $item['groups'] : array();
					$matches = false;
					foreach ( $tags as $tag ) {
						if ( strtolower( (string) $tag ) === $group_key ) {
							$matches = true;
							break;
						}
					}

					if ( ! $matches ) {
						continue;
					}

					if ( 'enable' === $op ) {
						if ( empty( $item['active'] ) ) {
							if ( in_array( $item['type'] ?? '', array( 'php', 'htmlphp' ), true ) ) {
								$code  = self::read_code( $item );
								$check = ( 'php' === $item['type'] ) ? self::validate_php( $code ) : self::validate_htmlphp( $code );
								if ( true !== $check ) {
									$skipped++;
									continue;
								}
							}
							$all[ $index ]['active']  = true;
							$all[ $index ]['updated'] = time();
							$affected++;
						}
					} elseif ( 'disable' === $op ) {
						if ( ! empty( $item['active'] ) ) {
							$all[ $index ]['active']  = false;
							$all[ $index ]['updated'] = time();
							$affected++;
						}
					} elseif ( 'remove' === $op ) {
						$new_tags = array();
						foreach ( $tags as $tag ) {
							if ( strtolower( (string) $tag ) !== $group_key ) {
								$new_tags[] = $tag;
							}
						}
						$all[ $index ]['groups']  = $new_tags;
						$all[ $index ]['updated'] = time();
						$affected++;
					}
				}
				return $all;
			}
		);

		if ( ! $saved ) {
			wp_send_json_error( array( 'message' => __( 'Could not update group.', 'alphasnippets' ) ), 500 );
		}

		wp_send_json_success(
			array(
				'affected' => $affected,
				'skipped'  => $skipped,
			)
		);
	}

	/**
	 * Build an admin URL for Alpha Snippets.
	 *
	 * @param array $args Query arguments.
	 * @return string
	 */
	private static function admin_url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => 'alphasnippets' ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Human-readable badge label for a snippet type.
	 *
	 * @param string $type Snippet type.
	 * @return string
	 */
	private static function type_label( string $type ): string {
		$labels = array(
			'php'     => 'PHP',
			'htmlphp' => 'HTML + PHP',
			'css'     => 'CSS',
			'js'      => 'JS',
		);

		return $labels[ $type ] ?? strtoupper( $type );
	}

	/**
	 * Human-readable label for a snippet location.
	 *
	 * @param string $where Location key.
	 * @return string
	 */
	private static function location_label( string $where ): string {
		$labels = array(
			'everywhere'     => __( 'Run Everywhere', 'alphasnippets' ),
			'frontend'       => __( 'Frontend Only', 'alphasnippets' ),
			'admin'          => __( 'Admin Only', 'alphasnippets' ),
			'header'         => __( 'Site Wide Header', 'alphasnippets' ),
			'body_open'      => __( 'Site Wide Body Open', 'alphasnippets' ),
			'footer'         => __( 'Site Wide Footer', 'alphasnippets' ),
			'admin_header'   => __( 'Admin Area Header', 'alphasnippets' ),
			'admin_footer'   => __( 'Admin Area Footer', 'alphasnippets' ),
			'shortcode'      => __( 'Shortcode', 'alphasnippets' ),
			'before_content' => __( 'Before Content', 'alphasnippets' ),
			'after_content'  => __( 'After Content', 'alphasnippets' ),
		);

		return $labels[ $where ] ?? $where;
	}

	/**
	 * Render the Alpha Snippets admin application.
	 *
	 * @return void
	 */
	public static function render(): void {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'alphasnippets' ), 403 );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only view routing parameters.
		$view   = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'list';
		$filter = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : 'all';
		$group  = isset( $_GET['group'] ) ? trim( sanitize_text_field( wp_unslash( $_GET['group'] ) ) ) : '';
		$id     = isset( $_GET['id'] ) ? sanitize_key( wp_unslash( $_GET['id'] ) ) : '';
		$notice = isset( $_GET['notice'] ) ? sanitize_key( wp_unslash( $_GET['notice'] ) ) : '';
		// phpcs:enable

		$flash_error = get_transient( 'alphasnippets_flash_error' );
		if ( $flash_error ) {
			delete_transient( 'alphasnippets_flash_error' );
		}

		$runtime_error = get_transient( 'alphasnippets_last_error' );
		if ( $runtime_error ) {
			delete_transient( 'alphasnippets_last_error' );
		}

		$logo_url = ALPHA_SNIPPETS_URL . 'assets/images/logo.svg';
		?>
		<div class="alphasnippets-admin">
			<div class="as-shell">
				<header class="as-header">
					<a class="as-brand" href="<?php echo esc_url( self::admin_url() ); ?>">
						<img src="<?php echo esc_url( $logo_url ); ?>" alt="<?php esc_attr_e( 'Alpha Snippets', 'alphasnippets' ); ?>" width="38" height="38" />
						<span><?php esc_html_e( 'Alpha Snippets', 'alphasnippets' ); ?></span>
					</a>
				</header>

				<main class="as-main">
					<?php self::render_alerts( $notice, $flash_error, $runtime_error ); ?>
					<?php
					if ( 'edit' === $view ) {
						self::render_editor( $id );
					} else {
						self::render_list( $filter, $group );
					}
					?>
				</main>

				<footer class="as-footer">
					<span>
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: plugin version */
								__( 'Alpha Snippets v%s', 'alphasnippets' ),
								ALPHA_SNIPPETS_VERSION
							)
						);
						?>
					</span>
					<span>
						<a href="<?php echo esc_url( self::admin_url( array( 'alphasnippets_safe_mode' => '1' ) ) ); ?>"><?php esc_html_e( 'Safe Mode', 'alphasnippets' ); ?></a>
						&middot;
						<a href="https://github.com/vistavisuals/alphasnippets" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Contribute', 'alphasnippets' ); ?></a>
						&middot;
						<a href="https://github.com/vistavisuals/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Vista Visuals', 'alphasnippets' ); ?></a>
					</span>
				</footer>
			</div>
		</div>
		<?php
	}

	/**
	 * Render contextual status alerts.
	 *
	 * @param string      $notice        Notice slug.
	 * @param string|bool $flash_error   Validation/save error.
	 * @param string|bool $runtime_error Last runtime error.
	 * @return void
	 */
	private static function render_alerts( string $notice, string|bool $flash_error, string|bool $runtime_error ): void {
		if ( self::is_safe_mode() ) {
			echo '<div class="as-alert as-alert-warning"><span>' . esc_html__( 'Safe Mode is active — snippet execution is paused.', 'alphasnippets' ) . '</span>';
			if ( ! ( defined( 'ALPHA_SNIPPETS_SAFE_MODE' ) && ALPHA_SNIPPETS_SAFE_MODE ) ) {
				echo '<a href="' . esc_url( remove_query_arg( 'alphasnippets_safe_mode' ) ) . '">' . esc_html__( 'Exit Safe Mode', 'alphasnippets' ) . '</a>';
			}
			echo '</div>';
		}

		if ( $flash_error ) {
			echo '<div class="as-alert as-alert-danger"><span>' . esc_html( (string) $flash_error ) . '</span></div>';
		} elseif ( $runtime_error ) {
			echo '<div class="as-alert as-alert-danger"><span>' . esc_html( (string) $runtime_error ) . '</span></div>';
		} elseif ( 'saved' === $notice ) {
			echo '<div class="as-alert as-alert-success"><span>' . esc_html__( 'Snippet saved successfully.', 'alphasnippets' ) . '</span></div>';
		} elseif ( 'toggled' === $notice ) {
			echo '<div class="as-alert as-alert-success"><span>' . esc_html__( 'Snippet status updated.', 'alphasnippets' ) . '</span></div>';
		} elseif ( 'duplicated' === $notice ) {
			echo '<div class="as-alert as-alert-success"><span>' . esc_html__( 'Snippet duplicated (inactive by default).', 'alphasnippets' ) . '</span></div>';
		} elseif ( 'deleted' === $notice ) {
			echo '<div class="as-alert as-alert-success"><span>' . esc_html__( 'Snippet deleted permanently.', 'alphasnippets' ) . '</span></div>';
		}
	}

	/**
	 * Render the snippet list view with type tabs, tag-style group filter bar, and bulk group controls.
	 *
	 * @param string $filter Active type filter.
	 * @param string $group  Active group tag filter.
	 * @return void
	 */
	private static function render_list( string $filter, string $group ): void {
		$all        = self::all();
		$all_groups = self::all_groups();
		$allowed    = array_merge( array( 'all' ), self::allowed_types() );
		$filter     = in_array( $filter, $allowed, true ) ? $filter : 'all';
		$group_key  = strtolower( $group );
		$filtered   = array();

		foreach ( $all as $snippet ) {
			if ( 'all' !== $filter && ( $snippet['type'] ?? '' ) !== $filter ) {
				continue;
			}
			if ( '' !== $group_key ) {
				$tags    = isset( $snippet['groups'] ) && is_array( $snippet['groups'] ) ? $snippet['groups'] : array();
				$matched = false;
				foreach ( $tags as $t ) {
					if ( strtolower( (string) $t ) === $group_key ) {
						$matched = true;
						break;
					}
				}
				if ( ! $matched ) {
					continue;
				}
			}
			$filtered[] = $snippet;
		}

		$tabs = array(
			'all'     => __( 'All', 'alphasnippets' ),
			'php'     => __( 'PHP', 'alphasnippets' ),
			'htmlphp' => __( 'HTML + PHP', 'alphasnippets' ),
			'css'     => __( 'CSS', 'alphasnippets' ),
			'js'      => __( 'JavaScript', 'alphasnippets' ),
		);

		$toggle_nonce    = wp_create_nonce( 'as_action_toggle' );
		$duplicate_nonce = wp_create_nonce( 'as_action_duplicate' );
		$delete_nonce    = wp_create_nonce( 'as_action_delete' );
		$pencil_url      = ALPHA_SNIPPETS_URL . 'assets/images/pencil.svg';
		$copy_url        = ALPHA_SNIPPETS_URL . 'assets/images/copy.svg';
		$bin_url         = ALPHA_SNIPPETS_URL . 'assets/images/bin.svg';
		?>
		<div class="as-home-panel">
			<div class="as-panel-head">
				<div class="as-head-left">
					<h1><?php esc_html_e( 'All Snippets', 'alphasnippets' ); ?></h1>
				</div>
				<div class="as-publish-actions">
					<a class="as-primary" href="<?php echo esc_url( self::admin_url( array( 'view' => 'edit' ) ) ); ?>">
						<?php esc_html_e( '+ Add Snippet', 'alphasnippets' ); ?>
					</a>
				</div>
			</div>

			<div class="as-filter-bar">
				<div class="as-tabs" role="tablist">
					<?php foreach ( $tabs as $key => $label ) : ?>
						<?php
						$tab_args = array( 'type' => $key );
						if ( '' !== $group ) {
							$tab_args['group'] = $group;
						}
						?>
						<a
							class="as-tab <?php echo $filter === $key ? 'active' : ''; ?>"
							href="<?php echo esc_url( self::admin_url( $tab_args ) ); ?>"
						>
							<?php echo esc_html( $label ); ?>
						</a>
					<?php endforeach; ?>
				</div>

				<div class="as-search-wrap">
					<span class="as-search-icon" aria-hidden="true">
						<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
					</span>
					<input
						type="search"
						id="as-search"
						class="as-search-input"
						placeholder="<?php esc_attr_e( 'Search snippets or tags...', 'alphasnippets' ); ?>"
						aria-label="<?php esc_attr_e( 'Search snippets or tags', 'alphasnippets' ); ?>"
					/>
				</div>
			</div>

			<?php if ( ! empty( $all_groups ) ) : ?>
				<div class="as-group-bar">
					<div class="as-group-pills">
						<a
							class="as-group-pill <?php echo '' === $group_key ? 'active' : ''; ?>"
							href="<?php echo esc_url( self::admin_url( array( 'type' => $filter ) ) ); ?>"
						>
							<?php esc_html_e( 'All Tags', 'alphasnippets' ); ?>
						</a>
						<?php foreach ( $all_groups as $gkey => $ginfo ) : ?>
							<a
								class="as-group-pill <?php echo $group_key === $gkey ? 'active' : ''; ?>"
								href="<?php echo esc_url( self::admin_url( array( 'type' => $filter, 'group' => $ginfo['name'] ) ) ); ?>"
							>
								<span>#<?php echo esc_html( $ginfo['name'] ); ?></span>
								<small><?php echo esc_html( (string) $ginfo['total'] ); ?></small>
							</a>
						<?php endforeach; ?>
					</div>

					<?php if ( '' !== $group_key && isset( $all_groups[ $group_key ] ) ) : ?>
						<?php $active_group_name = $all_groups[ $group_key ]['name']; ?>
						<div class="as-group-actions" data-group="<?php echo esc_attr( $active_group_name ); ?>">
							<button type="button" class="as-btn-ghost as-group-op" data-op="enable">
								<?php esc_html_e( 'Enable All', 'alphasnippets' ); ?>
							</button>
							<button type="button" class="as-btn-ghost as-group-op" data-op="disable">
								<?php esc_html_e( 'Disable All', 'alphasnippets' ); ?>
							</button>
							<button type="button" class="as-btn-ghost as-btn-danger as-group-op" data-op="remove">
								<?php esc_html_e( 'Remove Tag', 'alphasnippets' ); ?>
							</button>
						</div>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<div class="as-list">
				<?php if ( empty( $filtered ) ) : ?>
					<div class="as-empty">
						<?php esc_html_e( 'No snippets found. Click "+ Add Snippet" to create one.', 'alphasnippets' ); ?>
					</div>
				<?php else : ?>
					<?php foreach ( $filtered as $snippet ) : ?>
						<?php
						$sid        = (string) ( $snippet['id'] ?? '' );
						$stype      = (string) ( $snippet['type'] ?? 'php' );
						$sname      = (string) ( $snippet['name'] ?? __( 'Untitled Snippet', 'alphasnippets' ) );
						$swhere     = (string) ( $snippet['where'] ?? self::default_location( $stype ) );
						$sprio      = (int) ( $snippet['priority'] ?? 10 );
						$active     = ! empty( $snippet['active'] );
						$sgroups    = isset( $snippet['groups'] ) && is_array( $snippet['groups'] ) ? $snippet['groups'] : array();
						$rule_count = Alpha_Snippets_Conditions::count_rules( $snippet['conditions'] ?? array() );
						?>
						<div class="as-row" data-groups="<?php echo esc_attr( strtolower( implode( ' ', $sgroups ) ) ); ?>">
							<div class="as-row-name-wrap">
								<a class="as-row-name" href="<?php echo esc_url( self::admin_url( array( 'view' => 'edit', 'id' => $sid ) ) ); ?>">
									<?php echo esc_html( $sname ); ?>
								</a>
								<div class="as-row-meta">
									<span>
										<?php
										echo esc_html(
											sprintf(
												/* translators: 1: location label, 2: priority number */
												__( '%1$s · Priority %2$d', 'alphasnippets' ),
												self::location_label( $swhere ),
												$sprio
											)
										);
										?>
									</span>
									<?php if ( $rule_count > 0 ) : ?>
										<span class="as-cond-pill" title="<?php esc_attr_e( 'Advanced Conditional Logic enabled', 'alphasnippets' ); ?>">
											<?php
											echo esc_html(
												sprintf(
													/* translators: %d: number of conditional rules */
													_n( 'Logic: %d rule', 'Logic: %d rules', $rule_count, 'alphasnippets' ),
													$rule_count
												)
											);
											?>
										</span>
									<?php endif; ?>
									<?php if ( ! empty( $sgroups ) ) : ?>
										<span class="as-row-tags">
											<?php foreach ( $sgroups as $gtag ) : ?>
												<a
													class="as-row-tag"
													href="<?php echo esc_url( self::admin_url( array( 'type' => $filter, 'group' => $gtag ) ) ); ?>"
												>#<?php echo esc_html( $gtag ); ?></a>
											<?php endforeach; ?>
										</span>
									<?php endif; ?>
								</div>
							</div>

							<span class="as-badge as-<?php echo esc_attr( $stype ); ?>">
								<?php echo esc_html( self::type_label( $stype ) ); ?>
							</span>

							<div class="as-row-actions">
								<form class="as-inline as-toggle-form" method="post" action="<?php echo esc_url( self::admin_url() ); ?>">
									<input type="hidden" name="as_action" value="toggle" />
									<input type="hidden" name="as_nonce" value="<?php echo esc_attr( $toggle_nonce ); ?>" />
									<input type="hidden" name="id" value="<?php echo esc_attr( $sid ); ?>" />
									<button
										type="submit"
										class="as-switch as-ajax-toggle <?php echo $active ? 'on' : ''; ?>"
										data-id="<?php echo esc_attr( $sid ); ?>"
										aria-label="<?php echo esc_attr( $active ? __( 'Deactivate snippet', 'alphasnippets' ) : __( 'Activate snippet', 'alphasnippets' ) ); ?>"
										title="<?php echo esc_attr( $active ? __( 'Active', 'alphasnippets' ) : __( 'Inactive', 'alphasnippets' ) ); ?>"
									><i></i></button>
								</form>

								<a
									class="as-icon-btn"
									href="<?php echo esc_url( self::admin_url( array( 'view' => 'edit', 'id' => $sid ) ) ); ?>"
									title="<?php esc_attr_e( 'Edit snippet', 'alphasnippets' ); ?>"
									aria-label="<?php esc_attr_e( 'Edit snippet', 'alphasnippets' ); ?>"
								>
									<img src="<?php echo esc_url( $pencil_url ); ?>" alt="" width="18" height="18" />
								</a>

								<form class="as-inline" method="post" action="<?php echo esc_url( self::admin_url() ); ?>">
									<input type="hidden" name="as_action" value="duplicate" />
									<input type="hidden" name="as_nonce" value="<?php echo esc_attr( $duplicate_nonce ); ?>" />
									<input type="hidden" name="id" value="<?php echo esc_attr( $sid ); ?>" />
									<button
										type="submit"
										class="as-icon-btn"
										title="<?php esc_attr_e( 'Duplicate snippet', 'alphasnippets' ); ?>"
										aria-label="<?php esc_attr_e( 'Duplicate snippet', 'alphasnippets' ); ?>"
									>
										<img src="<?php echo esc_url( $copy_url ); ?>" alt="" width="18" height="18" />
									</button>
								</form>

								<form class="as-inline as-delete-form" method="post" action="<?php echo esc_url( self::admin_url() ); ?>">
									<input type="hidden" name="as_action" value="delete" />
									<input type="hidden" name="as_nonce" value="<?php echo esc_attr( $delete_nonce ); ?>" />
									<input type="hidden" name="id" value="<?php echo esc_attr( $sid ); ?>" />
									<button
										type="submit"
										class="as-icon-btn"
										title="<?php esc_attr_e( 'Delete snippet', 'alphasnippets' ); ?>"
										aria-label="<?php esc_attr_e( 'Delete snippet', 'alphasnippets' ); ?>"
									>
										<img src="<?php echo esc_url( $bin_url ); ?>" alt="" width="18" height="18" />
									</button>
								</form>
							</div>
						</div>
					<?php endforeach; ?>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the snippet editor view with Tag-Style Groups and Advanced Conditional Logic Builder.
	 *
	 * @param string $id Optional existing snippet ID.
	 * @return void
	 */
	private static function render_editor( string $id ): void {
		$snippet    = '' !== $id ? self::one( $id ) : null;
		$is_edit    = null !== $snippet;
		$sid        = $is_edit ? (string) $snippet['id'] : '';
		$name       = $is_edit ? (string) $snippet['name'] : '';
		$type       = $is_edit ? (string) $snippet['type'] : 'php';
		$where      = $is_edit ? (string) $snippet['where'] : self::default_location( $type );
		$priority   = $is_edit ? (int) $snippet['priority'] : 10;
		$active     = $is_edit ? ! empty( $snippet['active'] ) : true;
		$groups     = $is_edit && isset( $snippet['groups'] ) && is_array( $snippet['groups'] ) ? $snippet['groups'] : array();
		$conditions = $is_edit ? Alpha_Snippets_Conditions::sanitize( $snippet['conditions'] ?? array() ) : Alpha_Snippets_Conditions::defaults();
		$code       = $is_edit ? self::read_code( $snippet ) : '';

		$save_nonce      = wp_create_nonce( 'as_action_save' );
		$groups_json     = wp_json_encode( array_values( $groups ) );
		$conditions_json = wp_json_encode( $conditions );
		?>
		<form id="as-editor-form" method="post" action="<?php echo esc_url( self::admin_url() ); ?>">
			<input type="hidden" name="as_action" value="save" />
			<input type="hidden" name="as_nonce" value="<?php echo esc_attr( $save_nonce ); ?>" />
			<input type="hidden" name="id" value="<?php echo esc_attr( $sid ); ?>" />
			<input type="hidden" id="as-type" name="type" value="<?php echo esc_attr( $type ); ?>" />
			<input type="hidden" id="as-where" name="where" value="<?php echo esc_attr( $where ); ?>" />
			<input type="hidden" id="as-active" name="active" value="<?php echo $active ? '1' : '0'; ?>" />
			<input type="hidden" id="as-groups-value" name="groups" value="<?php echo esc_attr( (string) $groups_json ); ?>" />
			<input type="hidden" id="as-conditions-value" name="conditions" value="<?php echo esc_attr( (string) $conditions_json ); ?>" />

			<div class="as-panel-head">
				<div class="as-head-left">
					<a class="as-back-link" href="<?php echo esc_url( self::admin_url() ); ?>" aria-label="<?php esc_attr_e( 'Back to snippets', 'alphasnippets' ); ?>">&larr;</a>
					<h1><?php echo esc_html( $is_edit ? __( 'Edit Snippet', 'alphasnippets' ) : __( 'Add Snippet', 'alphasnippets' ) ); ?></h1>
				</div>

				<div class="as-publish-actions">
					<button
						type="button"
						id="as-edit-active"
						class="as-edit-switch <?php echo $active ? 'on' : ''; ?>"
						role="switch"
						aria-checked="<?php echo $active ? 'true' : 'false'; ?>"
					>
						<i></i>
						<span><?php echo esc_html( $active ? __( 'Active', 'alphasnippets' ) : __( 'Inactive', 'alphasnippets' ) ); ?></span>
					</button>

					<button type="submit" class="as-primary">
						<?php echo esc_html( $is_edit ? __( 'Update Snippet', 'alphasnippets' ) : __( 'Publish Snippet', 'alphasnippets' ) ); ?>
					</button>
				</div>
			</div>

			<div class="as-editor-grid">
				<div class="as-editor-left">
					<div class="as-tabs as-editor-tabs" role="tablist">
						<button type="button" class="as-tab <?php echo 'php' === $type ? 'active' : ''; ?>" data-type="php"><span class="as-badge as-php"><?php esc_html_e( 'PHP', 'alphasnippets' ); ?></span></button>
						<button type="button" class="as-tab <?php echo 'htmlphp' === $type ? 'active' : ''; ?>" data-type="htmlphp"><span class="as-badge as-htmlphp"><?php esc_html_e( 'HTML + PHP', 'alphasnippets' ); ?></span></button>
						<button type="button" class="as-tab <?php echo 'css' === $type ? 'active' : ''; ?>" data-type="css"><span class="as-badge as-css"><?php esc_html_e( 'CSS', 'alphasnippets' ); ?></span></button>
						<button type="button" class="as-tab <?php echo 'js' === $type ? 'active' : ''; ?>" data-type="js"><span class="as-badge as-js"><?php esc_html_e( 'JavaScript', 'alphasnippets' ); ?></span></button>
					</div>

					<div class="as-code-wrap">
						<div id="as-code-prefix" class="as-code-prefix">&lt;?php</div>
						<div class="as-code-scroll">
							<textarea
								id="as-code"
								name="code"
								spellcheck="false"
								autocomplete="off"
								autocorrect="off"
								autocapitalize="off"
							><?php echo esc_textarea( $code ); ?></textarea>
						</div>
						<div id="as-code-suffix" class="as-code-suffix"></div>
					</div>

					<!-- Advanced Conditional Logic Card -->
					<section class="as-logic-card" aria-label="<?php esc_attr_e( 'Smart Conditional Logic', 'alphasnippets' ); ?>">
						<div class="as-logic-head">
							<div class="as-logic-title-wrap">
								<h2><?php esc_html_e( 'Advanced Conditional Logic', 'alphasnippets' ); ?></h2>
								<p><?php esc_html_e( 'Control exactly when and where this snippet runs using Date, Time, Day, and Page rules.', 'alphasnippets' ); ?></p>
							</div>
							<button
								type="button"
								id="as-logic-toggle"
								class="as-edit-switch <?php echo ! empty( $conditions['enabled'] ) ? 'on' : ''; ?>"
								role="switch"
								aria-checked="<?php echo ! empty( $conditions['enabled'] ) ? 'true' : 'false'; ?>"
							>
								<i></i>
								<span><?php echo esc_html( ! empty( $conditions['enabled'] ) ? __( 'Enabled', 'alphasnippets' ) : __( 'Disabled', 'alphasnippets' ) ); ?></span>
							</button>
						</div>

						<div id="as-logic-body" class="as-logic-body" <?php echo empty( $conditions['enabled'] ) ? 'hidden' : ''; ?>>
							<div id="as-logic-php-note" class="as-logic-note" hidden></div>
							<div id="as-logic-groups" class="as-logic-groups"></div>
							<div class="as-logic-footer">
								<button type="button" id="as-add-or-group" class="as-btn-outline">
									<?php esc_html_e( '+ Add OR Group', 'alphasnippets' ); ?>
								</button>
								<span class="as-tz-hint">
									<?php
									echo esc_html(
										sprintf(
											/* translators: %s: WordPress site timezone */
											__( 'Site timezone: %s', 'alphasnippets' ),
											wp_timezone_string()
										)
									);
									?>
								</span>
							</div>
						</div>
					</section>
				</div>

				<div class="as-editor-right">
					<label class="as-field as-name-field">
						<span><?php esc_html_e( 'Snippet Name', 'alphasnippets' ); ?></span>
						<input
							type="text"
							name="name"
							value="<?php echo esc_attr( $name ); ?>"
							placeholder="<?php esc_attr_e( 'e.g. Disable XML-RPC', 'alphasnippets' ); ?>"
							required
						/>
					</label>

					<div class="as-field">
						<span><?php esc_html_e( 'Tags', 'alphasnippets' ); ?></span>
						<div id="as-tag-box" class="as-tag-box">
							<div id="as-tag-chips" class="as-tag-chips"></div>
							<input
								type="text"
								id="as-tag-input"
								class="as-tag-input"
								placeholder="<?php esc_attr_e( 'Type a tag & press Enter...', 'alphasnippets' ); ?>"
								autocomplete="off"
							/>
							<div id="as-tag-suggest" class="as-tag-suggest" hidden></div>
						</div>
					</div>

					<div class="as-field">
						<span><?php esc_html_e( 'Where to Run', 'alphasnippets' ); ?></span>
						<div id="as-dropdown" class="as-dropdown">
							<button type="button" class="as-dd-current" aria-expanded="false">
								<span>
									<strong><?php echo esc_html( self::location_label( $where ) ); ?></strong>
									<small></small>
								</span>
								<i></i>
							</button>
							<div class="as-dd-menu"></div>
						</div>

						<div id="as-shortcode-hint" class="as-shortcode-hint" hidden>
							<span><?php esc_html_e( 'Paste this shortcode into any post, page, or block:', 'alphasnippets' ); ?></span>
							<div class="as-shortcode-box">
								<code id="as-shortcode-value"></code>
								<button type="button" id="as-copy-shortcode" class="as-copy-btn"><?php esc_html_e( 'Copy', 'alphasnippets' ); ?></button>
							</div>
						</div>
					</div>

					<div class="as-field">
						<span><?php esc_html_e( 'Priority', 'alphasnippets' ); ?></span>
						<div class="as-stepper">
							<button type="button" data-step="-1" aria-label="<?php esc_attr_e( 'Decrease priority', 'alphasnippets' ); ?>">&minus;</button>
							<input type="number" id="as-priority" name="priority" min="1" max="100" value="<?php echo esc_attr( (string) $priority ); ?>" />
							<button type="button" data-step="1" aria-label="<?php esc_attr_e( 'Increase priority', 'alphasnippets' ); ?>">+</button>
						</div>
					</div>

					<div class="as-sidebar-actions">
						<button type="submit" class="as-primary as-btn-block">
							<?php echo esc_html( $is_edit ? __( 'Update Snippet', 'alphasnippets' ) : __( 'Publish Snippet', 'alphasnippets' ) ); ?>
						</button>
					</div>
				</div>
			</div>
		</form>
		<?php
	}
}
