<?php
/**
 * Plugin Name: WP Agentra
 * Description: Turns this WordPress site into a full self-hosted MCP server — edit theme AND plugin files, create plugins, activate themes/plugins, draft preview, cache flush, PLUS complete WordPress + WooCommerce control via a generic REST proxy. Connects to MCP clients via OAuth using WordPress's native, revocable Application Passwords, or a scoped static Bearer token sent in the Authorization header. Ships a cookbook of ready-to-paste recipes shown right on the WordPress Dashboard, and exposes several fallback connection modes (REST, admin-ajax, query-var; JSON or SSE) so it can still connect when a host or security layer blocks one path.
 * Version: 3.10.1
 * Author: Account City
 * License: GPLv2 or later
 * Text Domain: wp-claude-bridge
 * Domain Path: /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( defined( 'CB_VERSION' ) ) {
	return;
}
if ( ! defined( 'CB_PLUGIN_FILE' ) ) {
	define( 'CB_PLUGIN_FILE', __FILE__ );
}
define( 'CB_VERSION', '3.10.1' );
define( 'CB_TOKEN_OPTION', 'cb_mcp_token' ); // Legacy plaintext option.
define( 'CB_TOKEN_HASH_OPTION', 'cb_mcp_token_sha256' );
define( 'CB_SCOPE_OPTION', 'cb_mcp_token_scope' );
define( 'CB_AUTH_ALERT_OPTION', 'cb_mcp_auth_alert' );
define( 'CB_PREVIEW_TRANSIENT', 'cb_preview_theme' );
define( 'CB_CLIENTS_OPTION', 'cb_oauth_clients' );
define( 'CB_CONNECTOR_OPTION', 'cb_connector' ); // Hub-connector pairing: server URL + shared secret.
define( 'CB_ACTIVITY_OPTION', 'cb_activity_log' );      // Ring buffer of recent tool calls.
define( 'CB_ACTIVITY_OPTION_ON', 'cb_activity_on' );    // "1" = log calls (default), "0" = off.
define( 'CB_ACTIVITY_MAX', 40 );                        // Entries kept.
define( 'CB_LASTSEEN_OPTION', 'cb_last_seen' );         // Unix time of the last authorized call.

/*
 * Translations. English is the source language; bundled catalogs live in
 * /languages. Loaded on init (not earlier) because WordPress 6.7+ warns when a
 * text domain is touched before init, and nothing user-facing runs sooner.
 */
add_action( 'init', 'cb_load_textdomain' );
function cb_load_textdomain() {
	load_plugin_textdomain( 'wp-claude-bridge', false, dirname( plugin_basename( CB_PLUGIN_FILE ) ) . '/languages' );
}

/* ============================================================================
 * 0. FILESYSTEM
 * ----------------------------------------------------------------------------
 * WordPress wants file access to go through WP_Filesystem rather than PHP's
 * own functions, so that a host using FTP or SSH credentials still works and
 * so that ownership of written files stays consistent. Plugin Check enforces
 * it, and for a plugin whose whole job is editing files that is not a rule to
 * argue with.
 *
 * It does not cover everything. WP_Filesystem reads and writes whole files
 * only — there is no streaming and no byte range — so the database dump, the
 * dump restore, and the log tail keep using fopen/fread/fwrite and say why at
 * the call site. Loading a multi-gigabyte SQL file into memory to satisfy a
 * sniff would trade a warning for an out-of-memory crash.
 * ========================================================================== */

/**
 * The WP_Filesystem instance, or null when it cannot be initialised.
 *
 * Null is a real outcome, not a failure to handle later: on a host that needs
 * FTP credentials there is nobody to ask for them during a REST request. The
 * callers below turn it into an ordinary "could not read/write" result.
 */
function cb_fs() {
	global $wp_filesystem;

	if ( $wp_filesystem instanceof WP_Filesystem_Base ) {
		return $wp_filesystem;
	}
	if ( ! function_exists( 'WP_Filesystem' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}
	// Empty credentials: succeeds outright on the direct transport, which is
	// what almost every host uses, and fails cleanly on the others.
	if ( ! WP_Filesystem() ) {
		// WP_Filesystem() assigns the global before it tries to connect and returns
		// before defining FS_CHMOD_* when the connection fails. Left in place, that
		// half-built instance satisfies the check at the top on the next call and
		// the first write dies on an undefined constant.
		$wp_filesystem = null;
		return null;
	}

	return $wp_filesystem instanceof WP_Filesystem_Base ? $wp_filesystem : null;
}

/**
 * Read a file. Returns false when it cannot be read — same contract as
 * file_get_contents(), so call sites did not have to change shape.
 */
function cb_get_contents( $path ) {
	$fs = cb_fs();
	if ( ! $fs ) {
		return false;
	}
	$out = $fs->get_contents( $path );

	return false === $out ? false : (string) $out;
}

/** Write a file. Returns true on success, false otherwise. */
function cb_put_contents( $path, $content ) {
	$fs = cb_fs();
	if ( ! $fs ) {
		return false;
	}

	return (bool) $fs->put_contents( $path, (string) $content, FS_CHMOD_FILE );
}

/** Delete a file. Returns true when the file is gone afterwards. */
function cb_delete_file( $path ) {
	$fs = cb_fs();
	if ( ! $fs ) {
		return false;
	}

	return (bool) $fs->delete( $path, false, 'f' );
}

/* ============================================================================
 * 1. PATH SANDBOX
 * ========================================================================== */

/** Resolve & sandbox a path inside a single theme directory. */
function cb_resolve_theme_path( $theme, $rel = '' ) {
	$theme = trim( (string) $theme );
	if ( $theme === '' || strpos( $theme, '..' ) !== false || strpos( $theme, '/' ) !== false ) {
		return new WP_Error( 'cb_bad_theme', 'Invalid theme slug.' );
	}
	$root = realpath( trailingslashit( get_theme_root( $theme ) ) . $theme );
	if ( ! $root || ! is_dir( $root ) ) {
		return new WP_Error( 'cb_no_theme', "Theme '$theme' not found." );
	}
	return cb_join_sandboxed( $root, $rel );
}

/** Resolve & sandbox a path relative to wp-content (themes, plugins, uploads…). */
function cb_resolve_content_path( $rel ) {
	return cb_join_sandboxed( realpath( WP_CONTENT_DIR ), $rel );
}

function cb_join_sandboxed( $root, $rel ) {
	if ( ! $root ) {
		return new WP_Error( 'cb_no_root', 'Base directory not found.' );
	}
	$rel = ltrim( str_replace( '\\', '/', (string) $rel ), '/' );
	if ( $rel === '' ) {
		return array( 'root' => $root, 'path' => $root );
	}
	foreach ( explode( '/', $rel ) as $seg ) {
		if ( $seg === '..' || $seg === '.' ) {
			return new WP_Error( 'cb_traversal', 'Path traversal is not allowed.' );
		}
	}
	$target = $root . '/' . $rel;
	$real   = realpath( $target );
	if ( $real !== false && strpos( $real, $root ) !== 0 ) {
		return new WP_Error( 'cb_escape', 'Path escapes the allowed directory.' );
	}
	return array( 'root' => $root, 'path' => $target );
}

/** Pick theme-relative resolution when "theme" is given, else wp-content-relative. */
function cb_resolve( $args ) {
	if ( ! empty( $args['theme'] ) ) {
		return cb_resolve_theme_path( $args['theme'], isset( $args['path'] ) ? $args['path'] : '' );
	}
	$rel = isset( $args['path'] ) ? $args['path'] : ( isset( $args['dir'] ) ? $args['dir'] : '' );
	return cb_resolve_content_path( $rel );
}

/* ============================================================================
 * 2. CORE OPERATIONS  (shared by the REST layer and the MCP layer)
 * Each returns an array on success or a WP_Error on failure.
 * ========================================================================== */

/* ---- Files (themes + plugins + anything under wp-content) ---- */

function cb_op_list_files( $args ) {
	$r = cb_resolve( $args );
	if ( is_wp_error( $r ) ) {
		return $r;
	}
	$base = $r['path'];
	if ( ! is_dir( $base ) ) {
		return new WP_Error( 'cb_no_dir', 'Directory does not exist.' );
	}
	$files = array();
	$it    = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ) );
	foreach ( $it as $file ) {
		$p = str_replace( '\\', '/', $file->getPathname() );
		if ( strpos( $p, '/node_modules/' ) !== false || strpos( $p, '/.git/' ) !== false ) {
			continue;
		}
		if ( $file->isFile() ) {
			$files[] = array(
				'path'  => str_replace( $base . '/', '', $p ),
				'bytes' => $file->getSize(),
			);
			if ( count( $files ) >= 5000 ) {
				break;
			}
		}
	}
	sort( $files );
	return array( 'files' => $files, 'count' => count( $files ) );
}

function cb_op_read_file( $args ) {
	$r = cb_resolve( $args );
	if ( is_wp_error( $r ) ) {
		return $r;
	}
	if ( ! is_file( $r['path'] ) ) {
		return new WP_Error( 'cb_no_file', 'File does not exist.' );
	}
	return array( 'path' => isset( $args['path'] ) ? $args['path'] : '', 'content' => cb_get_contents( $r['path'] ) );
}

function cb_op_write_file( $args ) {
	$r = cb_resolve( $args );
	if ( is_wp_error( $r ) ) {
		return $r;
	}
	$dir = dirname( $r['path'] );
	if ( ! is_dir( $dir ) ) {
		wp_mkdir_p( $dir );
	}
	$bytes = cb_put_contents( $r['path'], (string) $args['content'] );
	if ( $bytes === false ) {
		return new WP_Error( 'cb_write_failed', 'Could not write file (check permissions).' );
	}
	return array( 'path' => isset( $args['path'] ) ? $args['path'] : '', 'bytes' => $bytes, 'written' => true );
}

function cb_op_edit_file( $args ) {
	$r = cb_resolve( $args );
	if ( is_wp_error( $r ) ) {
		return $r;
	}
	if ( ! is_file( $r['path'] ) ) {
		return new WP_Error( 'cb_no_file', 'File does not exist.' );
	}
	$content = cb_get_contents( $r['path'] );
	if ( false === $content ) {
		return new WP_Error( 'cb_read_failed', 'Could not read file.' );
	}
	$edit = cb_file_replacement( $content, $args );
	if ( is_wp_error( $edit ) ) {
		return $edit;
	}
	if ( ! cb_put_contents( $r['path'], $edit['content'] ) ) {
		return new WP_Error( 'cb_write_failed', 'Could not write file.' );
	}
	return array( 'path' => isset( $args['path'] ) ? $args['path'] : '', 'replaced' => $edit['count'] );
}

function cb_file_replacement( $content, $args, $max_bytes = null ) {
	$search  = $args['search'] ?? null;
	$replace = $args['replace'] ?? null;
	if ( array_key_exists( 'replace_all', $args ) && ! is_bool( $args['replace_all'] ) ) {
		return new WP_Error( 'cb_bad_edit', 'replace_all must be a boolean.' );
	}
	if ( ! is_string( $search ) || '' === $search || ! is_string( $replace ) ) {
		return new WP_Error( 'cb_bad_edit', 'Read the file first. Pass a non-empty exact string in search and a string in replace (use "" to remove the match).' );
	}
	$count   = substr_count( $content, $search );
	if ( $count === 0 ) {
		return new WP_Error( 'cb_no_match', 'Search string not found in file.' );
	}
	if ( empty( $args['replace_all'] ) && $count > 1 ) {
		return new WP_Error( 'cb_multi_match', "Search string is not unique ($count matches). Set replace_all=true or refine it." );
	}
	if ( null !== $max_bytes && strlen( $content ) + $count * ( strlen( $replace ) - strlen( $search ) ) > $max_bytes ) {
		return new WP_Error( 'cb_edit_size', 'The edited file would exceed the 1 MiB backup limit.' );
	}
	return array( 'content' => str_replace( $search, $replace, $content ), 'count' => $count );
}

/**
 * Scoped edits use exact wp-content-relative paths. Reject symlink aliases so
 * a grant for one path cannot authorize a different file on the same host.
 */
function cb_guarded_edit_target( $path ) {
	if ( ! is_string( $path ) || strlen( $path ) > 512 ||
		! preg_match( '~\A(plugins|themes|mu-plugins)(/[A-Za-z0-9_-][A-Za-z0-9_.-]*)+\z~', $path ) ) {
		return new WP_Error( 'cb_edit_path', 'Use an exact plugin or theme file path relative to wp-content.' );
	}
	$root = realpath( WP_CONTENT_DIR );
	if ( false === $root ) {
		return new WP_Error( 'cb_edit_path', 'The wp-content directory is unavailable.' );
	}
	$target = wp_normalize_path( $root ) . '/' . $path;
	clearstatcache( true, $target );
	$real = realpath( $target );
	if ( false === $real || wp_normalize_path( $real ) !== $target || ! is_file( $target ) ) {
		return new WP_Error( 'cb_edit_path', 'The allowed file must exist and have no symlink aliases.' );
	}
	return $target;
}

/** Serializes guarded edits and restores of the same file across workers. */
function cb_with_file_edit_lock( $path, $operation ) {
	global $wpdb;
	$target = cb_guarded_edit_target( $path );
	if ( is_wp_error( $target ) ) {
		return $target;
	}
	$lock = 'cb_edit_' . substr( hash( 'sha256', $target ), 0, 56 );
	if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
		return new WP_Error( 'cb_edit_busy', 'Could not lock the file for editing.' );
	}
	try {
		$target = cb_guarded_edit_target( $path );
		return is_wp_error( $target ) ? $target : $operation( $target );
	} finally {
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
	}
}

function cb_file_edit_staging_root( $path, $configured ) {
	$normalized = is_string( $path ) ? wp_normalize_path( $path ) : '';
	if ( ! preg_match( '~\A(?:[A-Za-z]:)?/~', $normalized ) || false !== strpos( $normalized, "\0" ) ) {
		return new WP_Error( 'cb_edit_staging', 'Use an absolute path for private file-edit storage.' );
	}
	clearstatcache( true, $path );
	$temp_dir = @realpath( $path );
	if ( false === $temp_dir || ! is_dir( $temp_dir ) || ! is_writable( $temp_dir ) ) {
		return new WP_Error( 'cb_edit_staging', 'Private temporary storage must exist and be writable by PHP.' );
	}
	$roots = array( ! empty( $_SERVER['DOCUMENT_ROOT'] ) ? $_SERVER['DOCUMENT_ROOT'] : ABSPATH, ABSPATH, WP_CONTENT_DIR );
	$uploads = wp_get_upload_dir();
	if ( ! empty( $uploads['basedir'] ) && is_dir( $uploads['basedir'] ) ) {
		$roots[] = $uploads['basedir'];
	}
	$windows = '\\' === DIRECTORY_SEPARATOR;
	$directory = rtrim( wp_normalize_path( $temp_dir ), '/' ) . '/';
	foreach ( $roots as $root ) {
		$resolved = realpath( $root );
		if ( false === $resolved ) {
			return new WP_Error( 'cb_edit_staging', 'Could not verify the web roots for private file-edit storage.' );
		}
		$prefix = rtrim( wp_normalize_path( $resolved ), '/' ) . '/';
		if ( 0 === strpos( $windows ? strtolower( $directory ) : $directory, $windows ? strtolower( $prefix ) : $prefix ) ) {
			return new WP_Error( 'cb_edit_staging', 'Private temporary storage must be outside the web document root, WordPress, and uploads.' );
		}
	}
	if ( $configured && ! $windows ) {
		$mode = @fileperms( $temp_dir );
		if ( false === $mode || 0 !== ( $mode & 0077 ) ) {
			return new WP_Error( 'cb_edit_staging', 'Private temporary storage must deny group and other access. Use directory mode 0700.' );
		}
	}
	return $temp_dir;
}

/**
 * Select a private stage for this particular file. Never silently bypass
 * storage pinned by an admin. Automatic candidates are parents only: create
 * a fresh 0700 child, never reuse an existing staging folder.
 */
function cb_file_edit_stage( $target, $device ) {
	$configured = defined( 'CB_FILE_EDIT_STAGING_DIR' ) ? CB_FILE_EDIT_STAGING_DIR : get_option( 'cb_file_edit_staging_dir', '' );
	$pinned = '' !== $configured;
	$paths = $pinned ? array( $configured ) : array( sys_get_temp_dir() );
	if ( ! $pinned ) {
		if ( defined( 'WP_TEMP_DIR' ) ) {
			$paths[] = WP_TEMP_DIR;
		}
		// Shared hosting commonly mounts /home separately from /tmp.
		// ABSPATH may be a subdirectory, so never guess the public boundary.
		$web = ! empty( $_SERVER['DOCUMENT_ROOT'] ) ? @realpath( $_SERVER['DOCUMENT_ROOT'] ) : false;
		if ( $web && is_dir( $web ) && dirname( $web ) !== $web ) {
			$parent = dirname( $web );
			if ( @is_dir( $parent . '/tmp' ) && ! @is_link( $parent . '/tmp' ) ) {
				$paths[] = $parent . '/tmp';
			}
			$paths[] = $parent;
		}
	}

	$error = null;
	foreach ( $paths as $path ) {
		$root = cb_file_edit_staging_root( $path, $pinned );
		if ( is_wp_error( $root ) ) {
			$error = $error ?? $root;
			continue;
		}
		$storage = @stat( $root );
		if ( ! $storage || ( '\\' !== DIRECTORY_SEPARATOR && ( $storage['mode'] & 0022 ) && ! ( $storage['mode'] & 01000 ) ) ) {
			$error = $error ?? new WP_Error( 'cb_edit_staging', 'Could not verify private temporary storage permissions.' );
			continue;
		}
		if ( $device !== $storage['dev'] ) {
			$error = new WP_Error( 'cb_edit_mount', 'Private temporary storage must be on the same filesystem as the file. Set a private folder on that mount in DigiWP Bridge settings.' );
			continue;
		}
		$stage = $root . '/cb-edit-' . wp_generate_uuid4();
		if ( ! @mkdir( $stage, 0700 ) ) {
			$error = $error ?? new WP_Error( 'cb_edit_staging', 'Could not stage the file.' );
			continue;
		}
		// Device IDs alone cannot distinguish separate bind mounts. Verify
		// with a hard link before writing any replacement bytes.
		$probe = $stage . '/mount-check';
		if ( ! function_exists( 'link' ) || ! @link( $target, $probe ) ) {
			@rmdir( $stage );
			$error = new WP_Error( 'cb_edit_mount', 'Could not verify atomic replacement on the same mount. Check the private folder mount and PHP hard-link permissions.' );
			continue;
		}
		if ( ! @unlink( $probe ) ) {
			@unlink( $probe );
			@rmdir( $stage );
			return new WP_Error( 'cb_edit_staging', 'Could not clean up the private file-edit mount check.' );
		}
		return $stage;
	}
	return $error;
}

/** Stage privately, then replace in one rename on the same mount. */
function cb_replace_file_atomically( $target, $before, $after ) {
	clearstatcache( true, $target );
	$original = @stat( $target );
	if ( ! $original ) {
		return new WP_Error( 'cb_edit_target_stat', 'Could not inspect the destination file before replacing it.' );
	}
	$stage = cb_file_edit_stage( $target, $original['dev'] );
	if ( is_wp_error( $stage ) ) {
		return $stage;
	}
	$temp = $stage . '/file';
	try {
		if ( strlen( $after ) !== @file_put_contents( $temp, $after ) ||
			! @chmod( $temp, $original['mode'] & 0777 ) ) {
			return new WP_Error( 'cb_edit_staging', 'Could not stage the new contents with the file permissions.' );
		}
		$staged = @stat( $temp );
		if ( ! $staged ||
			( $staged['uid'] !== $original['uid'] && ! @chown( $temp, $original['uid'] ) ) ||
			( $staged['gid'] !== $original['gid'] && ! @chgrp( $temp, $original['gid'] ) ) ) {
			return new WP_Error( 'cb_edit_staging', 'Could not preserve file ownership.' );
		}
		clearstatcache( true, $target );
		if ( wp_normalize_path( (string) realpath( $target ) ) !== $target || cb_get_contents( $target ) !== $before ) {
			return new WP_Error( 'cb_edit_changed', 'The file changed during the operation. Read it again before editing.' );
		}
		if ( ! @rename( $temp, $target ) ) {
			return new WP_Error( 'cb_write_failed', 'Could not replace the file.' );
		}
		if ( function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( $target, true );
		}
		return true;
	} finally {
		if ( is_file( $temp ) ) {
			@unlink( $temp );
		}
		@rmdir( $stage );
	}
}

function cb_op_edit_file_with_backup( $args ) {
	$path = $args['path'] ?? '';
	return cb_with_file_edit_lock( $path, function ( $target ) use ( $path, $args ) {
		$size = @filesize( $target );
		if ( false === $size || $size > 1048576 ) {
			return new WP_Error( 'cb_edit_size', 'Backed-up file edits support files up to 1 MiB.' );
		}
		$before = cb_get_contents( $target );
		if ( false === $before || strlen( $before ) > 1048576 ) {
			return new WP_Error( 'cb_read_failed', 'Could not read the file for a backup.' );
		}
		$edit = cb_file_replacement( $before, $args, 1048576 );
		if ( is_wp_error( $edit ) ) {
			return $edit;
		}
		$after = $edit['content'];
		if ( 'php' === strtolower( pathinfo( $target, PATHINFO_EXTENSION ) ) ) {
			try {
				token_get_all( $after, TOKEN_PARSE );
			} catch ( ParseError $error ) {
				return new WP_Error( 'cb_edit_syntax', 'PHP syntax check failed: ' . $error->getMessage() );
			}
		}
		$id = str_replace( '-', '', wp_generate_uuid4() );
		// Private and non-autoloaded. Encoding preserves arbitrary bytes.
		$snapshot = array(
			'path' => $path,
			'before' => base64_encode( $before ),
			'before_hash' => hash( 'sha256', $before ),
			'after_hash' => hash( 'sha256', $after ),
		);
		if ( ! add_option( 'cb_file_edit_' . $id, $snapshot, '', false ) ) {
			return new WP_Error( 'cb_edit_backup', 'Could not save a backup. The file was not edited.' );
		}
		$written = cb_replace_file_atomically( $target, $before, $after );
		if ( is_wp_error( $written ) ) {
			delete_option( 'cb_file_edit_' . $id );
			return $written;
		}
		return array( 'path' => $path, 'replaced' => $edit['count'], 'backup_id' => $id );
	} );
}

function cb_op_restore_file_edit( $args ) {
	$id = $args['backup_id'] ?? '';
	$snapshot = is_string( $id ) && preg_match( '/\A[a-f0-9]{32}\z/', $id ) ? get_option( 'cb_file_edit_' . $id ) : false;
	if ( ! is_array( $snapshot ) ) {
		return new WP_Error( 'cb_edit_backup', 'File edit backup was not found.' );
	}
	$before = base64_decode( $snapshot['before'] ?? '', true );
	if ( false === $before || hash( 'sha256', $before ) !== ( $snapshot['before_hash'] ?? '' ) ) {
		return new WP_Error( 'cb_edit_backup', 'File edit backup failed its integrity check.' );
	}
	return cb_with_file_edit_lock( $snapshot['path'], function ( $target ) use ( $snapshot, $id, $before ) {
		$size = @filesize( $target );
		$current = false !== $size && $size <= 1048576 ? cb_get_contents( $target ) : false;
		if ( false === $current || hash( 'sha256', $current ) !== $snapshot['after_hash'] ) {
			return new WP_Error( 'cb_edit_changed', 'The file no longer matches this edit. Undo later edits first or restore it manually.' );
		}
		$written = cb_replace_file_atomically( $target, $current, $before );
		return is_wp_error( $written ) ? $written : array( 'path' => $snapshot['path'], 'restored' => true, 'backup_id' => $id );
	} );
}

function cb_op_delete_file( $args ) {
	$r = cb_resolve( $args );
	if ( is_wp_error( $r ) ) {
		return $r;
	}
	if ( ! is_file( $r['path'] ) ) {
		return new WP_Error( 'cb_no_file', 'File does not exist.' );
	}
	cb_delete_file( $r['path'] );
	return array( 'path' => isset( $args['path'] ) ? $args['path'] : '', 'deleted' => true );
}

/* ---- Themes ---- */

function cb_op_list_themes() {
	$out = array();
	foreach ( wp_get_themes() as $slug => $theme ) {
		$out[] = array(
			'stylesheet' => $slug,
			'name'       => $theme->get( 'Name' ),
			'version'    => $theme->get( 'Version' ),
			'active'     => ( get_stylesheet() === $slug ),
		);
	}
	return array( 'themes' => $out, 'active' => get_stylesheet() );
}

function cb_op_activate_theme( $args ) {
	$theme = $args['theme'];
	if ( ! wp_get_theme( $theme )->exists() ) {
		return new WP_Error( 'cb_no_theme', "Theme '$theme' not found." );
	}
	switch_theme( $theme );
	cb_op_flush_cache();
	return array( 'activated' => $theme, 'active' => get_stylesheet() );
}

function cb_op_preview_url( $args ) {
	if ( ! wp_get_theme( $args['theme'] )->exists() ) {
		return new WP_Error( 'cb_no_theme', "Theme '{$args['theme']}' not found." );
	}
	$token = wp_generate_password( 20, false );
	set_transient( CB_PREVIEW_TRANSIENT . '_' . $token, $args['theme'], 2 * HOUR_IN_SECONDS );
	return array(
		'preview_url' => add_query_arg( 'cb_preview', $token, home_url( '/' ) ),
		'expires_in'  => '2 hours',
		'session'     => 'Opening the link starts a preview session in that browser: every page shows this theme until "Exit preview" is pressed or the link expires.',
		'exit_url'    => add_query_arg( 'cb_preview_exit', '1', home_url( '/' ) ),
	);
}

/* ---- Plugins ---- */

function cb_load_plugin_fns() {
	if ( ! function_exists( 'get_plugins' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
}

function cb_op_list_plugins() {
	cb_load_plugin_fns();
	$active = (array) get_option( 'active_plugins', array() );
	$out    = array();
	foreach ( get_plugins() as $file => $data ) {
		$out[] = array(
			'plugin'  => $file,
			'name'    => $data['Name'],
			'version' => $data['Version'],
			'active'  => in_array( $file, $active, true ),
		);
	}
	return array( 'plugins' => $out, 'count' => count( $out ) );
}

function cb_op_create_plugin( $args ) {
	$slug = sanitize_key( isset( $args['slug'] ) ? $args['slug'] : '' );
	if ( $slug === '' ) {
		return new WP_Error( 'cb_no_slug', 'slug is required (letters, numbers, hyphens).' );
	}
	$name = isset( $args['name'] ) ? sanitize_text_field( $args['name'] ) : $slug;
	$desc = isset( $args['description'] ) ? sanitize_text_field( $args['description'] ) : '';
	$rel  = 'plugins/' . $slug . '/' . $slug . '.php';
	$r    = cb_resolve_content_path( $rel );
	if ( is_wp_error( $r ) ) {
		return $r;
	}
	if ( is_file( $r['path'] ) ) {
		return new WP_Error( 'cb_exists', 'A plugin with that slug already exists. Use write_file/edit_file instead.' );
	}
	$header = "<?php\n/**\n * Plugin Name: {$name}\n * Description: {$desc}\n * Version: 1.0.0\n */\n\nif ( ! defined( 'ABSPATH' ) ) { exit; }\n\n";
	$body   = isset( $args['code'] ) ? (string) $args['code'] : "// Your code here.\n";
	wp_mkdir_p( dirname( $r['path'] ) );
	if ( ! cb_put_contents( $r['path'], $header . $body ) ) {
		return new WP_Error( 'cb_write_failed', 'Could not create plugin file.' );
	}
	$result = array( 'plugin' => $slug . '/' . $slug . '.php', 'path' => $rel, 'created' => true );
	if ( ! empty( $args['activate'] ) ) {
		cb_load_plugin_fns();
		$act = activate_plugin( $result['plugin'] );
		$result['activated'] = is_wp_error( $act ) ? $act->get_error_message() : true;
	}
	return $result;
}

function cb_op_set_plugin_state( $args ) {
	cb_load_plugin_fns();
	$plugin = isset( $args['plugin'] ) ? $args['plugin'] : '';
	if ( $plugin === '' ) {
		return new WP_Error( 'cb_no_plugin', 'plugin is required, e.g. "my-plugin/my-plugin.php".' );
	}
	if ( ! empty( $args['active'] ) ) {
		$res = activate_plugin( $plugin );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return array( 'plugin' => $plugin, 'active' => true );
	}
	deactivate_plugins( array( $plugin ) );
	return array( 'plugin' => $plugin, 'active' => false );
}

/* ---- Cache ---- */

function cb_op_flush_cache() {
	$done = array( 'object-cache' );
	wp_cache_flush();
	if ( function_exists( 'w3tc_flush_all' ) ) {
		w3tc_flush_all();
		$done[] = 'w3-total-cache';
	}
	if ( function_exists( 'rocket_clean_domain' ) ) {
		rocket_clean_domain();
		$done[] = 'wp-rocket';
	}
	if ( cb_cache_settings()['enabled'] ) {
		cb_cache_purge_all();
		$done[] = 'html-page-cache';
	}
	if ( function_exists( 'opcache_reset' ) ) {
		@opcache_reset();
		$done[] = 'opcache';
	}
	return array( 'flushed' => $done );
}

/* ============================================================================
 * HTML PAGE CACHE
 * ----------------------------------------------------------------------------
 * A visitor who is not signed in and has an empty cart sees the same HTML as
 * every other such visitor, so it only has to be rendered once. The saved copy
 * is served by wp-content/advanced-cache.php, which WordPress loads before the
 * database, the plugins and the theme.
 *
 * What keeps it correct:
 *  - a request with any cookie that could change the page is never served from
 *    the cache and never stored;
 *  - a response that sets a cookie, asks not to be stored, or is not a complete
 *    200 HTML page is never stored;
 *  - a change to content, prices, stock status, menus, theme or plugins makes
 *    every older copy unusable at once, through one timestamp. Copies are then
 *    rebuilt for the pages visitors had actually opened.
 * ========================================================================== */

define( 'CB_PAGE_CACHE_OPTION', 'cb_page_cache' );

/** Settings: enabled, ttl (minutes), cron recency. */
function cb_cache_settings() {
	$s = get_option( CB_PAGE_CACHE_OPTION, array() );
	$s = is_array( $s ) ? $s : array();
	return array_merge( array( 'enabled' => false, 'ttl' => 60, 'warmed_at' => 0 ), $s );
}

function cb_cache_dir() {
	return WP_CONTENT_DIR . '/cache/digiwp-html';
}

function cb_cache_dropin_path() {
	return WP_CONTENT_DIR . '/advanced-cache.php';
}

/** True when the drop-in on disk was written by this plugin. */
function cb_cache_dropin_is_ours() {
	$p = cb_cache_dropin_path();
	return is_file( $p ) && false !== strpos( (string) @file_get_contents( $p ), 'DIGIWP_PAGE_CACHE' );
}

/** True when the drop-in is byte for byte what this version would write. */
function cb_cache_dropin_is_exact() {
	$s = cb_cache_settings();
	return is_file( cb_cache_dropin_path() ) && @file_get_contents( cb_cache_dropin_path() ) === cb_cache_dropin_code( (int) $s['ttl'] );
}

/** Values the drop-in needs before WordPress can answer questions. */
function cb_cache_dropin_config( $ttl ) {
	$home = wp_parse_url( home_url( '/' ) );
	$skip = array();
	if ( function_exists( 'wc_get_page_id' ) ) {
		foreach ( array( 'cart', 'checkout', 'myaccount' ) as $page ) {
			$id   = (int) wc_get_page_id( $page );
			$path = $id > 0 ? (string) wp_parse_url( (string) get_permalink( $id ), PHP_URL_PATH ) : '';
			$path = rtrim( rawurldecode( $path ), '/' );
			// A page set as the front page has the path "/": matching it as a
			// prefix would switch the whole site off.
			if ( '' !== $path && rtrim( isset( $home['path'] ) ? rawurldecode( $home['path'] ) : '', '/' ) !== $path ) {
				$skip[] = $path;
			}
		}
	}
	return array(
		'dir'     => cb_cache_dir(),
		'plugin'  => CB_PLUGIN_FILE,
		'host'    => strtolower( $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) ),
		'ttl'     => 60 * max( 5, min( 600, (int) $ttl ) ),
		'skip'    => array_values( array_unique( $skip ) ),
		'cookies' => array_values( array_filter( array_map( 'strval', (array) apply_filters( 'digiwp_cache_bypass_cookies', array() ) ) ) ),
		// Cookies this site sets on every page from its address alone.
		'harmless' => array_values( array_filter( array_map( 'strval', (array) apply_filters( 'digiwp_cache_harmless_cookies', array() ) ) ) ),
		'vary'    => cb_cache_vary_rule(),
	);
}

/**
 * A site that shows each country its own currency needs one saved page per
 * currency. The site describes its own rule through `digiwp_cache_vary`:
 *
 *   'values'  => every possible answer, for example OMR, AED, USD
 *   'cookie'  => cookie holding the visitor's own choice; it wins
 *   'header'  => $_SERVER key used without that choice, for example HTTP_CF_IPCOUNTRY
 *   'map'     => header value => answer
 *   'default' => answer for any other header value
 *
 * Null without a rule. False for an incomplete one, which switches the cache off:
 * half a rule would show one country's prices to another.
 */
function cb_cache_vary_rule() {
	$r = apply_filters( 'digiwp_cache_vary', null );
	if ( null === $r ) { return null; }
	if ( ! is_array( $r ) || empty( $r['values'] ) || empty( $r['cookie'] ) || empty( $r['header'] ) || empty( $r['default'] ) ) { return false; }
	$values = array_values( array_unique( array_map( 'strtoupper', array_map( 'strval', (array) $r['values'] ) ) ) );
	$map    = array_change_key_case( array_map( 'strtoupper', array_map( 'strval', isset( $r['map'] ) ? (array) $r['map'] : array() ) ), CASE_UPPER );
	$all    = array_merge( $map, array( strtoupper( (string) $r['default'] ) ) );
	if ( count( $values ) > 30 || array_diff( $all, $values ) ) { return false; }
	return array( 'values' => $values, 'cookie' => (string) $r['cookie'], 'header' => (string) $r['header'], 'map' => $map, 'default' => strtoupper( (string) $r['default'] ) );
}

function cb_cache_dropin_code( $ttl ) {
	$code = <<<'DROPIN'
<?php
/**
 * DigiWP HTML page cache. Written by the plugin; changes here are overwritten.
 * Turn it off from the site's Speed page or by deactivating the plugin.
 */
defined( 'ABSPATH' ) || exit;
define( 'DIGIWP_PAGE_CACHE', '__VERSION__' );
$GLOBALS['digiwp_pc'] = __CONFIG__;
digiwp_pc_start();

/** The request as a cache key, or the reason it must not touch the cache. */
function digiwp_pc_request( $c, $server, $cookies ) {
	$method = isset( $server['REQUEST_METHOD'] ) ? $server['REQUEST_METHOD'] : '';
	if ( 'GET' !== $method && 'HEAD' !== $method ) { return 'method'; }
	if ( ! empty( $server['HTTP_AUTHORIZATION'] ) || ! empty( $server['REDIRECT_HTTP_AUTHORIZATION'] ) || isset( $server['PHP_AUTH_USER'] ) ) { return 'auth'; }
	$host = strtolower( isset( $server['HTTP_HOST'] ) ? $server['HTTP_HOST'] : '' );
	if ( $host !== $c['host'] ) { return 'host'; }
	$forwarded = strtolower( isset( $server['HTTP_X_FORWARDED_HOST'] ) ? $server['HTTP_X_FORWARDED_HOST'] : '' );
	if ( '' !== $forwarded && $forwarded !== $host ) { return 'host'; }
	// Uptime checks, update health gates and WordPress loopbacks must see the
	// real site. A saved page would report a dead database as healthy.
	$ua = isset( $server['HTTP_USER_AGENT'] ) ? $server['HTTP_USER_AGENT'] : '';
	if ( preg_match( '~^(WordPress/|Digi[W]P|WP[A]gentra)~i', $ua ) ) { return 'monitor'; }
	foreach ( array_keys( $cookies ) as $name ) {
		if ( digiwp_pc_cookie_matters( $c, (string) $name ) ) { return 'visitor'; }
	}
	$uri   = explode( '?', isset( $server['REQUEST_URI'] ) ? $server['REQUEST_URI'] : '', 2 );
	$path  = rawurldecode( $uri[0] );
	$query = isset( $uri[1] ) ? $uri[1] : '';
	if ( '' === $path || '/' !== $path[0] || strlen( $path ) > 1000 || preg_match( '~[\x00-\x1f\\\\]|/\.\.?(/|$)|//~', $path ) ) { return 'path'; }
	if ( preg_match( '~\.(php|xml|txt|xsl|json|ico)(/|$)|/wp-(admin|json|login|content|includes)(/|$)|/feed/?$~i', $path ) ) { return 'path'; }
	foreach ( $c['skip'] as $skip ) {
		if ( $path === $skip || 0 === strpos( $path, $skip . '/' ) ) { return 'path'; }
	}
	// Campaign tags do not change the page, so they may receive a saved copy.
	// They never create one: a theme may print the address it was asked for.
	$tagged = false;
	if ( '' !== $query ) {
		foreach ( explode( '&', $query ) as $pair ) {
			if ( ! preg_match( '~^(utm_[a-z_]+|gclid|gbraid|wbraid|gad_source|gad_campaignid|fbclid|msclkid|yclid|ttclid|srsltid|_ga|_gl|mc_cid|mc_eid)(=|$)~', $pair ) ) { return 'query'; }
		}
		$tagged = true;
	}
	$https  = ( ! empty( $server['HTTPS'] ) && 'off' !== strtolower( $server['HTTPS'] ) ) || ( isset( $server['HTTP_X_FORWARDED_PROTO'] ) && 'https' === strtolower( $server['HTTP_X_FORWARDED_PROTO'] ) );
	$vary   = digiwp_pc_variant( $c, $server, $cookies );
	if ( null === $vary ) { return 'variant'; }
	$mobile = (bool) preg_match( '~Mobile|Android|Silk/|Kindle|BlackBerry|Opera Mini|Opera Mobi~', $ua );
	return array(
		'key'    => md5( ( $https ? 'https' : 'http' ) . '|' . $host . '|' . ( $mobile ? 'm' : 'd' ) . '|' . $path . $vary ),
		'vary'   => ltrim( $vary, '|' ),
		'url'    => ( $https ? 'https' : 'http' ) . '://' . $host . $uri[0],
		'path'   => $path,
		'mobile' => $mobile,
		'store'  => 'GET' === $method && ! $tagged,
		'head'   => 'HEAD' === $method,
	);
}

/** Which version of the page this visitor gets: '', or '|OMR'. Null when it cannot be told. */
function digiwp_pc_variant( $c, $server, $cookies ) {
	$v = $c['vary'];
	if ( null === $v ) { return ''; }
	if ( ! is_array( $v ) ) { return null; }
	$own = isset( $cookies[ $v['cookie'] ] ) && is_string( $cookies[ $v['cookie'] ] ) ? strtoupper( $cookies[ $v['cookie'] ] ) : '';
	if ( in_array( $own, $v['values'], true ) ) { return '|' . $own; }
	$from = strtoupper( isset( $server[ $v['header'] ] ) ? $server[ $v['header'] ] : '' );
	// Without the header the site guesses in its own way. Let it.
	if ( '' === $from || '' !== $own ) { return null; }
	return '|' . ( isset( $v['map'][ $from ] ) ? $v['map'][ $from ] : $v['default'] );
}

/** Cookies that mean this visitor's page may differ from everybody else's. */
function digiwp_pc_cookie_matters( $c, $name ) {
	if ( 'wordpress_test_cookie' === $name ) { return false; }
	if ( in_array( $name, $c['cookies'], true ) ) { return true; }
	return (bool) preg_match( '~^(wordpress_|wp-postpass_|comment_author_|wp_woocommerce_session_|woocommerce_|wc_|edd_|PHPSESSID|wmc_|woocs|aelia_|yith_|wcml_|currency|dokan_|affwp_|wcfm)~i', $name );
}

/** Cookies a response may set without the page being personal. */
function digiwp_pc_cookie_harmless( $c, $name ) {
	return in_array( $name, array_merge( array( 'wordpress_test_cookie', 'pll_language', 'wp-wpml_current_language' ), $c['harmless'] ), true );
}

function digiwp_pc_file( $c, $key ) {
	return $c['dir'] . '/' . substr( $key, 0, 2 ) . '/' . $key . '.html';
}

/** When the copies of this page were last declared out of date. */
function digiwp_pc_purged_at( $c, $key ) {
	$all = (float) @file_get_contents( $c['dir'] . '/purged-at' );
	$one = (float) @file_get_contents( substr( digiwp_pc_file( $c, $key ), 0, -5 ) . '.purged' );
	return max( $all, $one );
}

function digiwp_pc_read( $file ) {
	$raw = @file_get_contents( $file );
	$cut = is_string( $raw ) ? strpos( $raw, "\n" ) : false;
	$meta = false !== $cut ? json_decode( substr( $raw, 0, $cut ), true ) : null;
	if ( ! is_array( $meta ) || empty( $meta['created'] ) || ! isset( $meta['headers'], $meta['size'] ) ) { return null; }
	$meta['body'] = substr( $raw, $cut + 1 );
	return strlen( $meta['body'] ) === $meta['size'] ? $meta : null;
}

/** One request at a time rebuilds an expired page; the others keep the old one. */
function digiwp_pc_lock( $file ) {
	$lock = substr( $file, 0, -5 ) . '.lock';
	if ( is_file( $lock ) && time() - (int) @filemtime( $lock ) > 30 ) { @unlink( $lock ); }
	$h = @fopen( $lock, 'x' );
	if ( $h ) { fclose( $h ); }
	return (bool) $h;
}

function digiwp_pc_start() {
	$c = $GLOBALS['digiwp_pc'];
	if ( 'cli' === PHP_SAPI || ! is_file( $c['plugin'] ) || headers_sent() ) { return; }
	$r = digiwp_pc_request( $c, $_SERVER, $_COOKIE );
	if ( ! is_array( $r ) ) { header( 'X-DigiWP-Cache: bypass' ); return; }

	$file = digiwp_pc_file( $c, $r['key'] );
	$hit  = digiwp_pc_read( $file );
	if ( $hit && $hit['created'] > digiwp_pc_purged_at( $c, $r['key'] ) ) {
		$age = microtime( true ) - $hit['created'];
		if ( $age < $c['ttl'] || ( $age < $c['ttl'] + 600 && ! ( $r['store'] && digiwp_pc_lock( $file ) ) ) ) {
			digiwp_pc_send( $hit, $r['head'] );
			exit;
		}
	}
	header( 'X-DigiWP-Cache: miss' );
	if ( $r['store'] ) {
		$r['started'] = microtime( true );
		$GLOBALS['digiwp_pc_request'] = $r;
		ob_start( 'digiwp_pc_output' );
	}
}

function digiwp_pc_send( $hit, $head ) {
	foreach ( $hit['headers'] as $line ) { header( $line, false ); }
	$etag = '"' . $hit['etag'] . '"';
	header( 'X-DigiWP-Cache: hit' );
	header( 'Cache-Control: no-cache, must-revalidate, max-age=0' );
	header( 'ETag: ' . $etag );
	$asked = isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) ? $_SERVER['HTTP_IF_NONE_MATCH'] : '';
	if ( '' !== $asked && false !== strpos( $asked, $hit['etag'] ) ) { http_response_code( 304 ); return; }
	if ( ! $head ) { echo $hit['body']; }
}

/** Passes the page through unchanged and saves it once it is complete. */
function digiwp_pc_output( $html, $phase ) {
	static $page = '';
	if ( $phase & PHP_OUTPUT_HANDLER_CLEAN ) { $page = ''; return $html; }
	$page .= $html;
	if ( $phase & PHP_OUTPUT_HANDLER_FINAL ) {
		try { digiwp_pc_store( $page ); } catch ( \Throwable $e ) { unset( $e ); }
		$page = '';
	}
	return $html;
}

/** Why this response must not be saved; '' when it may be. '-' is not worth reporting. */
function digiwp_pc_refusal( $c, $html, $status, $headers ) {
	if ( 200 !== $status || ! function_exists( 'did_action' ) || ! did_action( 'template_redirect' ) ) { return '-'; }
	if ( is_user_logged_in() || is_404() || is_search() || is_feed() || is_preview() || is_customize_preview() || is_robots() ) { return '-'; }
	foreach ( array( 'is_cart', 'is_checkout', 'is_account_page', 'is_wc_endpoint_url' ) as $private ) {
		if ( function_exists( $private ) && $private() ) { return '-'; }
	}
	if ( is_singular() && ! empty( get_queried_object()->post_password ) ) { return '-'; }
	if ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) { return 'donotcache'; }
	$type = '';
	foreach ( $headers as $line ) {
		$part  = explode( ':', $line, 2 );
		$name  = strtolower( trim( $part[0] ) );
		$value = isset( $part[1] ) ? trim( $part[1] ) : '';
		if ( 'content-type' === $name ) { $type = strtolower( $value ); }
		if ( 'content-encoding' === $name ) { return 'compressed'; }
		if ( 'cache-control' === $name && preg_match( '~no-store|private~i', $value ) ) { return 'no-store'; }
		if ( 'set-cookie' === $name ) {
			$cookie = trim( substr( $value, 0, (int) strpos( $value . '=', '=' ) ) );
			if ( ! digiwp_pc_cookie_harmless( $c, $cookie ) ) { return 'cookie:' . substr( preg_replace( '~[^A-Za-z0-9_.-]~', '', $cookie ), 0, 60 ); }
		}
	}
	if ( 0 !== strpos( $type, 'text/html' ) ) { return '-'; }
	$error = error_get_last();
	if ( $error && ( $error['type'] & ( E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR ) ) ) { return 'incomplete'; }
	if ( strlen( $html ) < 255 || false === stripos( substr( $html, -4096 ), '</html>' ) ) { return 'incomplete'; }
	return apply_filters( 'digiwp_cache_page', true ) ? '' : 'donotcache';
}

function digiwp_pc_store( $html ) {
	$c    = $GLOBALS['digiwp_pc'];
	$r    = $GLOBALS['digiwp_pc_request'];
	$file = digiwp_pc_file( $c, $r['key'] );
	$lock = substr( $file, 0, -5 ) . '.lock';
	$why  = digiwp_pc_refusal( $c, $html, (int) http_response_code(), headers_list() );
	if ( '' !== $why ) {
		$note = $c['dir'] . '/last-skip.json';
		if ( '-' !== $why && time() - (int) @filemtime( $note ) > 60 ) {
			@file_put_contents( $note, json_encode( array( 'reason' => $why, 'url' => $r['url'], 'at' => time() ) ), LOCK_EX );
		}
		if ( is_file( $lock ) ) { @unlink( $lock ); }
		return false;
	}
	$keep = array();
	foreach ( headers_list() as $line ) {
		if ( ! preg_match( '~^(set-cookie|date|content-length|transfer-encoding|connection|cache-control|expires|pragma|etag|last-modified|x-digiwp-cache|x-powered-by)\s*:~i', $line ) ) { $keep[] = $line; }
	}
	$meta = json_encode( array(
		'created' => $r['started'], 'url' => $r['url'], 'mobile' => $r['mobile'], 'vary' => $r['vary'],
		'etag' => md5( $html ), 'size' => strlen( $html ), 'headers' => $keep,
	) );
	$dir = dirname( $file );
	if ( ! $meta || ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) ) { return false; }
	$tmp = $file . '.' . bin2hex( random_bytes( 6 ) ) . '.tmp';
	$all = $meta . "\n" . $html;
	$ok  = strlen( $all ) === @file_put_contents( $tmp, $all )
		// A change saved while this page was being rendered wins over it.
		&& $r['started'] > digiwp_pc_purged_at( $c, $r['key'] )
		&& @rename( $tmp, $file );
	if ( ! $ok ) { @unlink( $tmp ); }
	if ( is_file( $lock ) ) { @unlink( $lock ); }
	return $ok;
}
DROPIN;
	return strtr( $code, array(
		'__VERSION__' => CB_VERSION,
		'__CONFIG__'  => var_export( cb_cache_dropin_config( $ttl ), true ),
	) ) . "\n";
}

/** What stops this site from using the cache: array( code, detail ), or null. */
function cb_cache_blocker() {
	if ( is_multisite() ) { return array( 'multisite', '' ); }
	if ( ! get_option( 'permalink_structure' ) ) { return array( 'permalinks', '' ); }
	$known = array(
		'wp-rocket/wp-rocket.php' => 'WP Rocket', 'w3-total-cache/w3-total-cache.php' => 'W3 Total Cache',
		'litespeed-cache/litespeed-cache.php' => 'LiteSpeed Cache', 'wp-super-cache/wp-cache.php' => 'WP Super Cache',
		'wp-fastest-cache/wpFastestCache.php' => 'WP Fastest Cache', 'cache-enabler/cache-enabler.php' => 'Cache Enabler',
		'surge/surge.php' => 'Surge', 'nabux-cache/nabux-cache.php' => 'Nabux Cache', 'breeze/breeze.php' => 'Breeze',
		'hummingbird-performance/wp-hummingbird.php' => 'Hummingbird', 'sg-cachepress/sg-cachepress.php' => 'SiteGround Optimizer',
		'wp-optimize/wp-optimize.php' => 'WP-Optimize', 'comet-cache/comet-cache.php' => 'Comet Cache', 'hyper-cache/plugin.php' => 'Hyper Cache',
	);
	foreach ( (array) get_option( 'active_plugins', array() ) as $plugin ) {
		if ( isset( $known[ $plugin ] ) ) { return array( 'other_cache', $known[ $plugin ] ); }
	}
	if ( is_file( cb_cache_dropin_path() ) && ! cb_cache_dropin_is_ours() && '' !== trim( (string) @file_get_contents( cb_cache_dropin_path() ) ) ) {
		return array( 'other_cache', 'advanced-cache.php' );
	}
	// These change the price by visitor, which one saved page cannot do.
	if ( class_exists( 'WOOCS' ) || defined( 'WOOMULTI_CURRENCY_VERSION' ) || defined( 'WOOMULTI_CURRENCY_F_VERSION' ) || class_exists( 'WC_Aelia_CurrencySwitcher' ) || defined( 'YITH_WCMCS_VERSION' ) ) {
		return array( 'currency', '' );
	}
	if ( function_exists( 'WC' ) && 'geolocation' === get_option( 'woocommerce_default_customer_address' ) ) {
		return array( 'geolocation', '' );
	}
	return null;
}

function cb_cache_blocker_message( $blocker ) {
	switch ( $blocker[0] ) {
		case 'multisite':
			return __( 'The page cache does not support WordPress multisite.', 'wp-claude-bridge' );
		case 'permalinks':
			return __( 'Choose a permalink structure other than “Plain” first.', 'wp-claude-bridge' );
		case 'other_cache':
			/* translators: %s: name of the other cache. */
			return sprintf( __( 'Another page cache is already in use: %s. Two page caches serve each other’s old pages, so turn that one off first.', 'wp-claude-bridge' ), $blocker[1] );
		case 'currency':
			return __( 'A currency switcher shows different prices to different visitors, so one saved page cannot be correct for all of them.', 'wp-claude-bridge' );
		default:
			return __( 'WooCommerce sets the customer location from the visitor’s IP address, so prices can differ per visitor. Choose another default customer location first.', 'wp-claude-bridge' );
	}
}

/** The wp-config.php this site loads: beside WordPress, or one level up. */
function cb_cache_config_path() {
	$p = ABSPATH . 'wp-config.php';
	if ( ! is_file( $p ) && is_file( dirname( ABSPATH ) . '/wp-config.php' ) ) { $p = dirname( ABSPATH ) . '/wp-config.php'; }
	return is_file( $p ) ? realpath( $p ) : '';
}

/** wp-config.php source with WP_CACHE switched, or null when it cannot be done safely. */
function cb_cache_config_edit( $src, $on ) {
	$mark = '// DigiWP page cache';
	if ( $on ) {
		if ( preg_match( '~^[ \t]*define\(\s*([\'"])WP_CACHE\1\s*,\s*true\s*\)\s*;~mi', $src ) ) { return $src; }
		$n   = 0;
		$out = preg_replace( '~^([ \t]*)define\(\s*([\'"])WP_CACHE\2\s*,\s*false\s*\)\s*;~mi', "$1define( 'WP_CACHE', true ); " . $mark . ' (was false)' . "\n", $src, 1, $n );
		if ( ! $n ) { $out = preg_replace( '~\A(\s*<\?php)(\s)~', "$1\ndefine( 'WP_CACHE', true ); " . $mark . "\n$2", $src, 1, $n ); }
		if ( ! $n || ! is_string( $out ) ) { return null; }
	} else {
		$out = preg_replace( '~define\( \'WP_CACHE\', true \); ' . preg_quote( $mark, '~' ) . ' \(was false\)\n~', "define( 'WP_CACHE', false );", $src );
		$out = preg_replace( '~\ndefine\( \'WP_CACHE\', true \); ' . preg_quote( $mark, '~' ) . '\n~', '', (string) $out );
		if ( ! is_string( $out ) || '' === $out ) { return null; }
	}
	try {
		token_get_all( $out, TOKEN_PARSE );
	} catch ( \Throwable $e ) {
		return null;
	}
	return $out;
}

/**
 * Replace a file so that no request ever reads half of it. A copy of
 * wp-config.php is never left in the web root: it holds the database password.
 */
function cb_cache_replace_file( $path, $content ) {
	$old  = is_file( $path ) ? (string) file_get_contents( $path ) : null;
	$mine = null === $old || ! function_exists( 'posix_geteuid' ) || fileowner( $path ) === posix_geteuid();
	$done = false;
	if ( $mine && is_writable( dirname( $path ) ) ) {
		$tmp = dirname( $path ) . '/.digiwp-' . bin2hex( random_bytes( 8 ) ) . '.php';
		if ( strlen( $content ) === @file_put_contents( $tmp, $content ) ) {
			@chmod( $tmp, null === $old ? 0644 : ( fileperms( $path ) & 0777 ) );
			$done = @rename( $tmp, $path );
		}
		if ( ! $done ) { @unlink( $tmp ); }
	}
	if ( ! $done && ( null === $old || is_writable( $path ) ) ) {
		$done = strlen( $content ) === @file_put_contents( $path, $content, LOCK_EX );
		if ( ! $done && null !== $old ) { @file_put_contents( $path, $old, LOCK_EX ); }
	}
	clearstatcache( true, $path );
	if ( function_exists( 'opcache_invalidate' ) ) { @opcache_invalidate( $path, true ); }
	return $done && @file_get_contents( $path ) === $content;
}

/** One request to the front page: status and what the cache said about it. */
function cb_cache_probe( $ua ) {
	$res = wp_remote_get( home_url( '/' ), array(
		'timeout' => 20, 'redirection' => 0, 'user-agent' => $ua,
		'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
	) );
	if ( is_wp_error( $res ) ) { return array( 0, '' ); }
	return array( (int) wp_remote_retrieve_response_code( $res ), (string) wp_remote_retrieve_header( $res, 'x-digiwp-cache' ) );
}

const CB_CACHE_WARM_UA = 'Mozilla/5.0 (compatible; DigiWP-Warm/1.0)';

function cb_op_page_cache_set( $args = array() ) {
	$args = is_array( $args ) ? $args : array();
	$s    = cb_cache_settings();
	$on   = array_key_exists( 'enabled', $args ) ? (bool) $args['enabled'] : (bool) $s['enabled'];
	if ( isset( $args['ttl_minutes'] ) ) { $s['ttl'] = max( 5, min( 600, (int) $args['ttl_minutes'] ) ); }

	if ( ! $on ) {
		$left = cb_cache_turn_off();
		$s['enabled'] = false;
		update_option( CB_PAGE_CACHE_OPTION, $s, true );
		return array_merge( cb_op_page_cache_status(), array(
			'ok'      => ! $left,
			'message' => $left ? $left : __( 'The page cache is off and its saved pages were removed.', 'wp-claude-bridge' ),
		) );
	}

	$blocker = cb_cache_blocker();
	if ( $blocker ) { return new WP_Error( 'cb_cache_blocked', cb_cache_blocker_message( $blocker ) ); }
	$dir = cb_cache_dir();
	if ( ! wp_mkdir_p( $dir ) || ! is_writable( $dir ) ) {
		return new WP_Error( 'cb_cache_dir', __( 'wp-content/cache is not writable.', 'wp-claude-bridge' ) );
	}
	@file_put_contents( $dir . '/index.html', '' );
	@file_put_contents( $dir . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n" );

	$before = cb_cache_probe( 'WordPress/DigiWP-check' );
	$had    = cb_cache_dropin_is_ours() ? (string) file_get_contents( cb_cache_dropin_path() ) : null;
	if ( ! cb_cache_replace_file( cb_cache_dropin_path(), cb_cache_dropin_code( $s['ttl'] ) ) ) {
		return new WP_Error( 'cb_cache_dropin', __( 'wp-content/advanced-cache.php could not be written.', 'wp-claude-bridge' ) );
	}
	$config = cb_cache_config_path();
	$src    = $config ? (string) file_get_contents( $config ) : '';
	$undo   = function () use ( $config, $src, $had ) {
		if ( $config && file_get_contents( $config ) !== $src ) { cb_cache_replace_file( $config, $src ); }
		if ( null === $had ) { @unlink( cb_cache_dropin_path() ); } else { cb_cache_replace_file( cb_cache_dropin_path(), $had ); }
	};
	if ( ! defined( 'WP_CACHE' ) || ! WP_CACHE ) {
		$new = '' !== $src ? cb_cache_config_edit( $src, true ) : null;
		if ( null === $new || ( $new !== $src && ! cb_cache_replace_file( $config, $new ) ) ) {
			$undo();
			return new WP_Error( 'cb_cache_config', __( 'wp-config.php could not be changed. Add this line to it after <?php and try again: define( \'WP_CACHE\', true );', 'wp-claude-bridge' ) );
		}
	}
	$s['enabled'] = true;
	update_option( CB_PAGE_CACHE_OPTION, $s, true );
	cb_cache_stamp();

	$first  = cb_cache_probe( CB_CACHE_WARM_UA );
	$second = cb_cache_probe( CB_CACHE_WARM_UA );
	$bad    = function ( $p ) { return 0 === $p[0] || $p[0] >= 500; };
	if ( ! $bad( $before ) && ( $bad( $first ) || $bad( $second ) ) ) {
		$undo();
		$s['enabled'] = false;
		update_option( CB_PAGE_CACHE_OPTION, $s, true );
		return new WP_Error( 'cb_cache_health', __( 'The front page stopped answering after the cache was turned on, so everything was put back.', 'wp-claude-bridge' ) );
	}
	if ( ! wp_next_scheduled( 'cb_cache_gc' ) ) { wp_schedule_event( time() + 3600, 'hourly', 'cb_cache_gc' ); }
	$working = 'hit' === $second[1];
	return array_merge( cb_op_page_cache_status(), array(
		'ok'       => true,
		'verified' => $working,
		'message'  => $working
			? __( 'The page cache is on. The front page was requested twice and the second answer came from the cache.', 'wp-claude-bridge' )
			: __( 'The page cache is on, but the test request did not receive a saved page yet. See the reason in the status.', 'wp-claude-bridge' ),
	) );
}

/** Remove what was added. Returns '' or what could not be undone. */
function cb_cache_turn_off() {
	wp_clear_scheduled_hook( 'cb_cache_gc' );
	wp_clear_scheduled_hook( 'cb_cache_warm' );
	$left = '';
	if ( cb_cache_dropin_is_ours() ) {
		@unlink( cb_cache_dropin_path() );
		clearstatcache( true, cb_cache_dropin_path() );
		if ( function_exists( 'opcache_invalidate' ) ) { @opcache_invalidate( cb_cache_dropin_path(), true ); }
		if ( is_file( cb_cache_dropin_path() ) ) { $left = __( 'wp-content/advanced-cache.php could not be removed.', 'wp-claude-bridge' ); }
	}
	$config = cb_cache_config_path();
	$src    = $config ? (string) file_get_contents( $config ) : '';
	$new    = '' !== $src ? cb_cache_config_edit( $src, false ) : null;
	// Without the drop-in WP_CACHE does nothing, so a read-only wp-config.php is
	// not a failure to report.
	if ( null !== $new && $new !== $src ) { cb_cache_replace_file( $config, $new ); }
	cb_cache_sweep( true );
	return $left;
}

/** Every saved file as path => modified time. */
function cb_cache_files( $ext = 'html' ) {
	$out = array();
	foreach ( (array) glob( cb_cache_dir() . '/[0-9a-f][0-9a-f]/*.' . $ext ) as $f ) { $out[ $f ] = (int) @filemtime( $f ); }
	return $out;
}

/** Remove copies nobody can receive any more; with $all, every copy. */
function cb_cache_sweep( $all = false ) {
	$s    = cb_cache_settings();
	$now  = time();
	$html = cb_cache_files();
	arsort( $html );
	$n = 0;
	foreach ( $html as $f => $at ) {
		// Out-of-date copies stay for a day: they list the pages visitors open.
		if ( $all || ++$n > 20000 || $now - $at > 60 * (int) $s['ttl'] + DAY_IN_SECONDS ) { @unlink( $f ); }
	}
	foreach ( array( 'tmp', 'lock', 'purged' ) as $ext ) {
		foreach ( cb_cache_files( $ext ) as $f => $at ) {
			if ( $all || $now - $at > ( 'purged' === $ext ? 60 * (int) $s['ttl'] + DAY_IN_SECONDS : 3600 ) ) { @unlink( $f ); }
		}
	}
	if ( $all ) { @unlink( cb_cache_dir() . '/last-skip.json' ); }
}

function cb_op_page_cache_status() {
	$s       = cb_cache_settings();
	$dir     = cb_cache_dir();
	$stamp   = (float) @file_get_contents( $dir . '/purged-at' );
	$blocker = cb_cache_blocker();
	$pages   = 0;
	$bytes   = 0;
	foreach ( cb_cache_files() as $f => $at ) {
		if ( $at > $stamp && time() - $at < 60 * (int) $s['ttl'] ) { $pages++; $bytes += (int) @filesize( $f ); }
	}
	$skip  = json_decode( (string) @file_get_contents( $dir . '/last-skip.json' ), true );
	$state = 'off';
	if ( $s['enabled'] ) { $state = ! $blocker && cb_cache_dropin_is_ours() && defined( 'WP_CACHE' ) && WP_CACHE ? 'on' : 'broken'; }
	// Just switched on: this request began before WP_CACHE was written.
	if ( 'broken' === $state && ! $blocker && cb_cache_dropin_is_ours() && preg_match( '~define\(\s*[\'"]WP_CACHE[\'"]\s*,\s*true~i', (string) @file_get_contents( cb_cache_config_path() ) ) ) { $state = 'on'; }
	return array(
		'ok'            => true,
		'state'         => $state,
		'blocked_by'    => $blocker ? $blocker[0] : null,
		'blocked_name'  => $blocker ? $blocker[1] : null,
		'blocked_why'   => $blocker ? cb_cache_blocker_message( $blocker ) : null,
		'ttl_minutes'   => (int) $s['ttl'],
		'pages'         => $pages,
		'bytes'         => $bytes,
		'refreshed_at'  => $stamp ? (int) $stamp : null,
		'last_skip'     => is_array( $skip ) ? $skip : null,
		'woocommerce'   => function_exists( 'WC' ),
	);
}

function cb_op_page_cache_purge( $args = array() ) {
	$s = cb_cache_settings();
	if ( ! $s['enabled'] ) { return new WP_Error( 'cb_cache_off', __( 'The page cache is off.', 'wp-claude-bridge' ) ); }
	$url = isset( $args['url'] ) ? trim( (string) $args['url'] ) : '';
	if ( '' !== $url ) {
		if ( ! cb_cache_purge_url( $url ) ) { return new WP_Error( 'cb_cache_url', __( 'That address is not on this site.', 'wp-claude-bridge' ) ); }
		return array( 'ok' => true, 'message' => __( 'The saved copy of that page was dropped.', 'wp-claude-bridge' ) );
	}
	cb_cache_purge_all();
	return array( 'ok' => true, 'message' => __( 'Every saved page was dropped and the most visited ones are being rebuilt.', 'wp-claude-bridge' ) );
}

/* ---- Keeping it up to date ---- */

/** Everything rendered before this moment is out of date. */
function cb_cache_stamp() {
	return false !== @file_put_contents( cb_cache_dir() . '/purged-at', sprintf( '%.6F', microtime( true ) ), LOCK_EX );
}

/**
 * Drop every saved page. An import that saves a thousand products calls this a
 * thousand times, so the stamp is written at most once a second and once more
 * when the request ends, after the last change.
 */
function cb_cache_purge_all() {
	static $last = 0.0, $closing = false;
	$s = cb_cache_settings();
	if ( ! $s['enabled'] ) { return; }
	if ( microtime( true ) - $last > 1 ) {
		cb_cache_stamp();
		$last = microtime( true );
	}
	if ( $closing ) { return; }
	$closing = true;
	add_action( 'shutdown', 'cb_cache_stamp', 99 );
	// Rebuilding costs the processor time the cache exists to save. A shop with
	// constant changes gets at most one rebuild in five minutes.
	if ( ! wp_next_scheduled( 'cb_cache_warm' ) ) {
		wp_schedule_single_event( max( time() + 20, (int) $s['warmed_at'] + 300 ), 'cb_cache_warm' );
	}
}

/** Drop one page: both schemes, both device kinds, with and without the slash. */
function cb_cache_purge_url( $url ) {
	$s    = cb_cache_settings();
	$c    = cb_cache_dropin_config( $s['ttl'] );
	$u    = wp_parse_url( $url );
	$host = is_array( $u ) && isset( $u['host'] ) ? strtolower( $u['host'] . ( isset( $u['port'] ) ? ':' . $u['port'] : '' ) ) : '';
	if ( $host !== $c['host'] ) { return false; }
	if ( ! $s['enabled'] ) { return true; }
	// A site with one address per language adds the other addresses here.
	$paths = array();
	foreach ( array_merge( array( $url ), (array) apply_filters( 'digiwp_cache_same_page_urls', array(), $url ) ) as $same ) {
		$path  = rawurldecode( (string) wp_parse_url( (string) $same, PHP_URL_PATH ) );
		$paths = array_merge( $paths, array( $path, untrailingslashit( $path ), trailingslashit( $path ) ) );
	}
	$versions = $c['vary'] ? $c['vary']['values'] : array( '' );
	foreach ( array_unique( $paths ) as $p ) {
		if ( '' === $p ) { continue; }
		foreach ( array( 'https|' . $host . '|m|', 'https|' . $host . '|d|', 'http|' . $host . '|m|', 'http|' . $host . '|d|' ) as $kind ) {
			foreach ( $versions as $version ) {
				$key = md5( $kind . $p . ( '' === $version ? '' : '|' . $version ) );
				$dir = $c['dir'] . '/' . substr( $key, 0, 2 );
				// The mark also stops a page that is being rendered right now.
				if ( is_dir( $dir ) || wp_mkdir_p( $dir ) ) { @file_put_contents( $dir . '/' . $key . '.purged', sprintf( '%.6F', microtime( true ) ), LOCK_EX ); }
				@unlink( $dir . '/' . $key . '.html' );
			}
		}
	}
	return true;
}

/** Rebuild the front page and the pages visitors opened most recently. */
function cb_cache_warm_run() {
	$s = cb_cache_settings();
	if ( ! $s['enabled'] ) { return; }
	$s['warmed_at'] = time();
	update_option( CB_PAGE_CACHE_OPTION, $s, true );
	$stamp = (float) @file_get_contents( cb_cache_dir() . '/purged-at' );
	$files = cb_cache_files();
	arsort( $files );
	$rule = cb_cache_vary_rule();
	$jobs = null !== $rule ? array() : array( home_url( '/' ) . '|0|' => array( home_url( '/' ), false, '' ) );
	foreach ( array_slice( $files, 0, 200, true ) as $f => $at ) {
		if ( count( $jobs ) >= 30 ) { break; }
		$h    = @fopen( $f, 'r' );
		$meta = $h ? json_decode( (string) fgets( $h, 65536 ), true ) : null;
		if ( $h ) { fclose( $h ); }
		if ( is_array( $meta ) && ! empty( $meta['url'] ) && $meta['created'] <= $stamp ) {
			$version = isset( $meta['vary'] ) ? (string) $meta['vary'] : '';
			$jobs[ $meta['url'] . '|' . (int) $meta['mobile'] . '|' . $version ] = array( $meta['url'], (bool) $meta['mobile'], $version );
		}
	}
	$until = microtime( true ) + 25;
	foreach ( $jobs as $job ) {
		if ( microtime( true ) > $until ) { break; }
		if ( '' !== $job[2] && ! $rule ) { continue; }
		wp_remote_get( $job[0], array(
			'timeout' => 15, 'redirection' => 0,
			'headers' => '' !== $job[2] ? array( 'Cookie' => $rule['cookie'] . '=' . $job[2] ) : array(),
			'user-agent' => $job[1] ? str_replace( 'compatible;', 'Android; Mobile; compatible;', CB_CACHE_WARM_UA ) : CB_CACHE_WARM_UA,
			'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
		) );
	}
}
add_action( 'cb_cache_warm', 'cb_cache_warm_run' );
add_action( 'cb_cache_gc', 'cb_cache_sweep', 10, 0 );

/** Content a visitor can see, as opposed to orders, logs and revisions. */
function cb_cache_type_is_public( $type ) {
	return in_array( $type, array( 'nav_menu_item', 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_global_styles', 'custom_css', 'elementor_library', 'product_variation' ), true )
		|| ( post_type_exists( $type ) && is_post_type_viewable( $type ) );
}

add_action( 'transition_post_status', function ( $new, $old, $post ) {
	if ( ( 'publish' === $new || 'publish' === $old ) && cb_cache_type_is_public( $post->post_type ) ) { cb_cache_purge_all(); }
}, 10, 3 );
add_action( 'before_delete_post', function ( $id ) {
	if ( 'publish' === get_post_status( $id ) && cb_cache_type_is_public( get_post_type( $id ) ) ) { cb_cache_purge_all(); }
} );
foreach ( array( 'created_term', 'edited_term', 'delete_term' ) as $cb_hook ) {
	add_action( $cb_hook, function ( $term, $tt, $taxonomy ) {
		if ( is_taxonomy_viewable( $taxonomy ) || 'nav_menu' === $taxonomy ) { cb_cache_purge_all(); }
	}, 10, 3 );
}
foreach ( array( 'switch_theme', 'customize_save_after', 'wp_update_nav_menu', 'activated_plugin', 'deactivated_plugin', 'upgrader_process_complete', 'woocommerce_settings_saved', 'woocommerce_product_set_stock_status', 'woocommerce_variation_set_stock_status', 'permalink_structure_changed' ) as $cb_hook ) {
	add_action( $cb_hook, 'cb_cache_purge_all', 10, 0 );
}
unset( $cb_hook );
add_action( 'updated_option', function ( $name ) {
	if ( preg_match( '~^(theme_mods_.+|widget_.+|sidebars_widgets|blogname|blogdescription|site_icon|show_on_front|page_on_front|page_for_posts|posts_per_page|WPLANG|date_format|time_format|home|siteurl|woocommerce_currency|woocommerce_currency_pos|woocommerce_store_notice|woocommerce_demo_store)$~', (string) $name ) ) { cb_cache_purge_all(); }
} );

/** A product's own page; for a variation, its parent's. */
function cb_cache_purge_product( $product ) {
	if ( ! is_object( $product ) || ! method_exists( $product, 'get_id' ) ) { return; }
	$parent = method_exists( $product, 'get_parent_id' ) ? (int) $product->get_parent_id() : 0;
	$url    = get_permalink( $parent ? $parent : $product->get_id() );
	if ( $url ) { cb_cache_purge_url( $url ); }
}
// Every order changes a stock count. Only the product's own page shows it, so
// an order does not throw the whole shop away; selling the last one does,
// through the stock status hooks above.
add_action( 'woocommerce_product_set_stock', 'cb_cache_purge_product' );
add_action( 'woocommerce_variation_set_stock', 'cb_cache_purge_product' );
add_action( 'woocommerce_product_object_updated_props', function ( $product, $props ) {
	$props = (array) $props;
	if ( ! $props ) { return; }
	$own = array( 'stock_quantity', 'total_sales', 'average_rating', 'rating_counts', 'review_count', 'date_modified' );
	if ( array_diff( $props, $own ) ) { cb_cache_purge_all(); } else { cb_cache_purge_product( $product ); }
}, 10, 2 );

/** A comment or review that became visible, or stopped being visible. */
function cb_cache_comment_changed( $comment ) {
	$comment = get_comment( $comment );
	if ( $comment && cb_cache_type_is_public( get_post_type( $comment->comment_post_ID ) ) ) { cb_cache_purge_url( (string) get_permalink( $comment->comment_post_ID ) ); }
}
add_action( 'wp_insert_comment', function ( $id, $comment ) {
	if ( '1' === (string) $comment->comment_approved ) { cb_cache_comment_changed( $comment ); }
}, 10, 2 );
add_action( 'transition_comment_status', function ( $new, $old, $comment ) { cb_cache_comment_changed( $comment ); }, 10, 3 );
add_action( 'edit_comment', 'cb_cache_comment_changed' );

// After an update the drop-in on disk belongs to the previous version, and the
// cart or checkout page may have a new address.
add_action( 'init', function () {
	$s = cb_cache_settings();
	if ( ! $s['enabled'] || ! cb_cache_dropin_is_ours() ) { return; }
	if ( ! defined( 'DIGIWP_PAGE_CACHE' ) || CB_VERSION !== DIGIWP_PAGE_CACHE || ( is_admin() && ! wp_doing_ajax() && ! cb_cache_dropin_is_exact() ) ) {
		cb_cache_replace_file( cb_cache_dropin_path(), cb_cache_dropin_code( $s['ttl'] ) );
	}
}, 99 );
if ( function_exists( 'register_deactivation_hook' ) ) {
	register_deactivation_hook( CB_PLUGIN_FILE, function () {
		$s = cb_cache_settings();
		if ( ! $s['enabled'] ) { return; }
		cb_cache_turn_off();
		$s['enabled'] = false;
		update_option( CB_PAGE_CACHE_OPTION, $s, true );
	} );
}

/** Tools that change what visitors see without passing through a hook above. */
function cb_cache_after_tool( $name ) {
	$writes = array( 'edit_file', 'edit_file_with_backup', 'restore_file_edit', 'write_file', 'delete_file', 'update_option', 'update_settings', 'restore_revision', 'update_meta', 'delete_meta', 'append_blocks', 'elementor_section_append', 'update_rollback' );
	if ( in_array( $name, $writes, true ) ) { cb_cache_purge_all(); }
}

/* ---- Generic WordPress + WooCommerce (the "do anything" engine) ---- */

function cb_become_admin() {
	if ( is_user_logged_in() && current_user_can( 'manage_options' ) ) {
		return;
	}
	$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
	if ( ! empty( $admins ) ) {
		wp_set_current_user( (int) $admins[0] );
	}
}

function cb_op_wp_rest( $args ) {
	$method = strtoupper( isset( $args['method'] ) ? $args['method'] : 'GET' );
	$route  = isset( $args['route'] ) ? '/' . ltrim( (string) $args['route'], '/' ) : '';
	if ( $route === '' ) {
		return new WP_Error( 'cb_no_route', 'route is required, e.g. "/wc/v3/products".' );
	}
	if ( ! in_array( $method, array( 'GET', 'POST', 'PUT', 'PATCH', 'DELETE' ), true ) ) {
		return new WP_Error( 'cb_bad_method', 'method must be GET/POST/PUT/PATCH/DELETE.' );
	}
	cb_become_admin();
	$params = ( isset( $args['params'] ) && is_array( $args['params'] ) ) ? $args['params'] : array();
	$req    = new WP_REST_Request( $method, $route );
	if ( $method === 'GET' ) {
		$req->set_query_params( $params );
	} else {
		$req->set_header( 'Content-Type', 'application/json' );
		$req->set_body_params( $params );
	}
	$res    = rest_do_request( $req );
	$server = rest_get_server();
	return array( 'status' => $res->get_status(), 'data' => $server->response_to_data( $res, false ) );
}

function cb_op_get_option( $args ) {
	if ( empty( $args['name'] ) ) {
		return new WP_Error( 'cb_no_name', 'name is required.' );
	}
	return array( 'name' => $args['name'], 'value' => get_option( $args['name'] ) );
}

function cb_op_update_option( $args ) {
	if ( empty( $args['name'] ) ) {
		return new WP_Error( 'cb_no_name', 'name is required.' );
	}
	return array( 'name' => $args['name'], 'updated' => (bool) update_option( $args['name'], $args['value'] ) );
}

/* ============================================================================
 * 3. DRAFT PREVIEW  — swap to the target theme for a single tokened request.
 * ========================================================================== */

/**
 * A preview is a session: opening the tokened link stores the token in a cookie, so the previewed theme follows the
 * visitor to every page they open until they press "Exit preview" or the token expires (2 hours).
 *
 * The cookie name starts with "comment_author_" on purpose. Every common page cache (WP Fastest Cache, WP Rocket,
 * LiteSpeed Cache, W3 Total Cache, WP Super Cache) serves no cached page to a visitor holding such a cookie, so a
 * previewer never gets the live theme from the cache. WordPress itself only reads comment_author_{COOKIEHASH}.
 * Pages rendered in preview are also marked not cacheable, so the preview never reaches other visitors.
 */
define( 'CB_PREVIEW_COOKIE', 'comment_author_cb_preview' );

/** A preview token as cb_op_preview_url() makes it (20 letters/digits), or '' for anything else. */
function cb_preview_token_clean( $raw ) {
	return is_string( $raw ) && preg_match( '/^[A-Za-z0-9]{20}$/', $raw ) ? $raw : '';
}

/** Requests the preview session may change: site pages and their front-end calls; never wp-admin, REST, cron or XML-RPC. */
function cb_preview_cookie_scope() {
	if ( is_admin() || wp_doing_cron() || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
		return false;
	}
	$path = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
	return false === strpos( $path, '/' . rest_get_url_prefix() . '/' ) && false === strpos( $path, 'rest_route=' );
}

/** The token this request previews with: the link's own token first, else the session cookie. */
function cb_preview_token() {
	if ( isset( $_GET['cb_preview_exit'] ) ) {
		return '';
	}
	if ( isset( $_GET['cb_preview'] ) ) {
		return cb_preview_token_clean( wp_unslash( $_GET['cb_preview'] ) );
	}
	if ( isset( $_COOKIE[ CB_PREVIEW_COOKIE ] ) && cb_preview_cookie_scope() ) {
		return cb_preview_token_clean( wp_unslash( $_COOKIE[ CB_PREVIEW_COOKIE ] ) );
	}
	return '';
}

/** The theme being previewed on this request, or false. */
function cb_preview_target() {
	static $seen = array();
	$token = cb_preview_token();
	if ( '' === $token ) {
		return false;
	}
	if ( ! array_key_exists( $token, $seen ) ) {
		$seen[ $token ] = get_transient( CB_PREVIEW_TRANSIENT . '_' . $token );
	}
	return $seen[ $token ];
}

function cb_preview_set_cookie( $value, $expires ) {
	setcookie( CB_PREVIEW_COOKIE, $value, array(
		'expires'  => $expires,
		'path'     => COOKIEPATH ? COOKIEPATH : '/',
		'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
		'secure'   => is_ssl(),
		'httponly' => true,
		'samesite' => 'Lax',
	) );
}

/** Starts, keeps or ends the preview session before the theme loads. */
function cb_preview_session() {
	if ( ! cb_preview_cookie_scope() || headers_sent() ) {
		return;
	}
	if ( isset( $_GET['cb_preview_exit'] ) ) {
		cb_preview_set_cookie( '', time() - YEAR_IN_SECONDS );
		nocache_headers();
		$here = ( is_ssl() ? 'https://' : 'http://' ) . ( isset( $_SERVER['HTTP_HOST'] ) ? wp_unslash( $_SERVER['HTTP_HOST'] ) : '' ) . ( isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/' );
		wp_safe_redirect( remove_query_arg( array( 'cb_preview_exit', 'cb_preview' ), $here ) );
		exit;
	}
	$token = cb_preview_token();
	if ( '' === $token ) {
		return;
	}
	if ( ! cb_preview_target() ) {
		// The link expired or was never valid: a leftover cookie is dropped and the live theme shows.
		if ( isset( $_COOKIE[ CB_PREVIEW_COOKIE ] ) ) {
			cb_preview_set_cookie( '', time() - YEAR_IN_SECONDS );
		}
		return;
	}
	if ( isset( $_GET['cb_preview'] ) ) {
		$until = (int) get_option( '_transient_timeout_' . CB_PREVIEW_TRANSIENT . '_' . $token );
		cb_preview_set_cookie( $token, $until > time() ? $until : time() + 2 * HOUR_IN_SECONDS );
	}
	if ( ! defined( 'DONOTCACHEPAGE' ) ) {
		define( 'DONOTCACHEPAGE', true );
	}
	nocache_headers();
	header( 'X-LiteSpeed-Cache-Control: no-cache' );
}
add_action( 'plugins_loaded', 'cb_preview_session', 1 );

/** The bar a previewer sees on every page, with the way out. */
function cb_preview_bar() {
	$theme = cb_preview_target();
	if ( ! $theme || ! cb_preview_cookie_scope() ) {
		return;
	}
	$fa   = 0 === strpos( determine_locale(), 'fa' );
	$name = wp_get_theme( $theme )->get( 'Name' );
	$exit = add_query_arg( 'cb_preview_exit', '1', remove_query_arg( 'cb_preview' ) );
	$says = $fa ? 'پیش‌نمایش قالب' : __( 'Theme preview', 'wp-claude-bridge' );
	$out  = $fa ? 'خروج از پیش‌نمایش' : __( 'Exit preview', 'wp-claude-bridge' );
	echo '<div id="cb-preview-bar" role="region" aria-label="' . esc_attr( $says ) . '" dir="auto" style="position:fixed;top:8px;left:50%;transform:translateX(-50%);z-index:2147483647;display:flex;align-items:center;gap:10px;max-width:calc(100vw - 16px);padding:5px 5px 5px 14px;border-radius:999px;background:#111;color:#fff;font:600 13px/1.5 system-ui,Tahoma,sans-serif;box-shadow:0 6px 20px rgba(0,0,0,.35)">'
		. '<span style="white-space:nowrap;overflow:hidden;text-overflow:ellipsis">' . esc_html( $says . ': ' . $name ) . '</span>'
		. '<a href="' . esc_url( $exit ) . '" style="flex:none;padding:4px 14px;border-radius:999px;background:#fff;color:#111;text-decoration:none">' . esc_html( $out ) . '</a></div>';
}
add_action( 'wp_footer', 'cb_preview_bar', 9999 );
add_filter( 'stylesheet', function ( $s ) {
	$t = cb_preview_target();
	return $t ? $t : $s;
} );
add_filter( 'template', function ( $tpl ) {
	$t = cb_preview_target();
	if ( ! $t ) {
		return $tpl;
	}
	$parent = wp_get_theme( $t )->get( 'Template' );
	return $parent ? $parent : $t;
} );

/* ============================================================================
 * 4. TOOL REGISTRY  (one definition reused by REST + MCP)
 * ========================================================================== */

/* -----------------------------------------------------------------
 * Core integrity — the strongest signal we have.
 *
 * You cannot prove a PHP file is clean; a good backdoor is indistinguishable
 * from legitimate code. But WordPress publishes an md5 for every file it ships,
 * so you CAN prove a file is byte-identical to the official release — and core
 * files have no legitimate reason to differ. One modified file in wp-includes
 * is worth more than any number of heuristic signature matches.
 *
 * The check that actually catches backdoors is the third one: a file present in
 * wp-admin/ or wp-includes/ that the manifest does not list at all. Malware
 * rarely edits core, because that breaks on the next update; it drops a new
 * file somewhere nobody looks.
 *
 * Key-free and unmetered — api.wordpress.org serves this to every WordPress
 * install in the world.
 * -------------------------------------------------------------- */

/** Official md5 for every file of this exact version+locale. Cached 12h. */
function cb_core_checksums( $version = '', $locale = '' ) {
	$version = $version ?: get_bloginfo( 'version' );
	$locale  = $locale ?: get_locale();
	$key     = 'cb_checksums_' . md5( $version . '|' . $locale );

	$cached = get_transient( $key );
	if ( is_array( $cached ) ) {
		return $cached;
	}

	$res = wp_remote_get(
		add_query_arg(
			array( 'version' => $version, 'locale' => $locale ),
			'https://api.wordpress.org/core/checksums/1.0/'
		),
		array( 'timeout' => 20 )
	);
	if ( is_wp_error( $res ) ) {
		return new WP_Error( 'cb_checksums', $res->get_error_message() );
	}
	$body = json_decode( wp_remote_retrieve_body( $res ), true );
	$sums = isset( $body['checksums'] ) ? $body['checksums'] : null;
	// The API nests one level under the version for some locales and not others.
	if ( is_array( $sums ) && isset( $sums[ $version ] ) && is_array( $sums[ $version ] ) ) {
		$sums = $sums[ $version ];
	}
	if ( ! is_array( $sums ) || ! $sums ) {
		return new WP_Error( 'cb_checksums', 'wordpress.org returned no checksums for ' . $version . ' / ' . $locale );
	}

	set_transient( $key, $sums, 12 * HOUR_IN_SECONDS );
	return $sums;
}

/**
 * Compare every core file against the official manifest.
 *
 * Returns modified, missing and — the one that matters — unexpected files
 * sitting inside core directories.
 */
function cb_core_integrity() {
	$version = get_bloginfo( 'version' );
	$locale  = get_locale();
	$sums    = cb_core_checksums( $version, $locale );

	// en_US always exists; a locale build occasionally does not.
	if ( is_wp_error( $sums ) && 'en_US' !== $locale ) {
		$sums   = cb_core_checksums( $version, 'en_US' );
		$locale = 'en_US';
	}
	if ( is_wp_error( $sums ) ) {
		return array( 'ok' => false, 'error' => $sums->get_error_message() );
	}

	$root     = untrailingslashit( ABSPATH );
	$modified = array();
	$missing  = array();

	foreach ( $sums as $rel => $md5 ) {
		// wp-content is the site's own; the manifest only ships defaults for it.
		if ( 0 === strpos( $rel, 'wp-content/' ) ) {
			continue;
		}
		$path = $root . '/' . $rel;
		if ( ! file_exists( $path ) ) {
			$missing[] = $rel;
			continue;
		}
		if ( md5_file( $path ) !== $md5 ) {
			$modified[] = $rel;
		}
	}

	// Anything in a core directory that the manifest never mentions.
	$unexpected = array_merge(
		cb_core_strays( $root . '/wp-admin', $root, $sums ),
		cb_core_strays( $root . '/wp-includes', $root, $sums )
	);

	// The document root itself: only *.php, because a site legitimately keeps
	// robots.txt, favicons and host control files next to index.php.
	foreach ( (array) glob( $root . '/*.php' ) as $path ) {
		$rel = basename( $path );
		if ( ! isset( $sums[ $rel ] ) && ! in_array( $rel, array( 'wp-config.php', 'wp-config-docker.php' ), true ) && @file_get_contents( $path ) !== cb_guard_stub() ) {
			$unexpected[] = $rel;
		}
	}

	sort( $modified );
	sort( $missing );
	sort( $unexpected );

	return array(
		'ok'          => true,
		'version'     => $version,
		'locale'      => $locale,
		'files_known' => count( $sums ),
		'modified'    => $modified,
		'missing'     => $missing,
		'unexpected'  => $unexpected,
		// A clean core is all three empty. Anything else needs a human.
		'clean'       => ! $modified && ! $missing && ! $unexpected,
		'checked_at'  => time(),
	);
}

/** Files under $dir that the official manifest does not list. */
function cb_core_strays( $dir, $root, $sums ) {
	if ( ! is_dir( $dir ) ) {
		return array();
	}
	$out = array();
	$it  = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::LEAVES_ONLY,
		RecursiveIteratorIterator::CATCH_GET_CHILD
	);
	foreach ( $it as $file ) {
		if ( ! $file->isFile() ) {
			continue;
		}
		$rel = ltrim( str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root ) ) ), '/' );
		if ( ! isset( $sums[ $rel ] ) && ( ! cb_guard_executable( $rel ) || @file_get_contents( $file->getPathname() ) !== cb_guard_stub() ) ) {
			$out[] = $rel;
			if ( count( $out ) >= 500 ) {
				break; // a core dir full of strays is already answered
			}
		}
	}
	return $out;
}

function cb_op_core_integrity() {
	return cb_core_integrity();
}

/* -----------------------------------------------------------------
 * BACKUP — real snapshots, taken by this plugin.
 *
 * The panel used to show a backup history that did not exist. Rather than
 * removing the screen, the feature is built: the connector already has database
 * and filesystem access, which is everything a backup needs.
 *
 * Deliberately simple and dependency-free. A backup system that needs an
 * extension the host does not have is a backup system that silently never runs
 * — and you discover that on the day you need it.
 * -------------------------------------------------------------- */

/** Where snapshots live: outside the document root when the host allows it. */
function cb_backup_dir() {
	$up = wp_get_upload_dir();
	// Uploads only. There used to be a WP_CONTENT_DIR fallback, which put
	// database dumps somewhere unpredictable on the one kind of host where
	// uploads is unavailable — and that is also the host least likely to be
	// keeping wp-content away from the web. Returning empty is the safer
	// answer, and it drops a Plugin Check finding that read the constant as a
	// write into the plugin's own folder.
	if ( empty( $up['basedir'] ) ) {
		return '';
	}

	// Prefer storage outside the document root. If ABSPATH is /var/www/html/,
	// dirname() is /var/www/ and nginx will not serve that path by default.
	// We hash ABSPATH so multiple sites on one host do not share a directory.
	$parent = rtrim( dirname( ABSPATH ), '/\\' );
	$abspath_trimmed = rtrim( ABSPATH, '/\\' );
	if ( $parent && $parent !== $abspath_trimmed && '/' !== $parent && '\\' !== $parent && is_dir( $parent ) && wp_is_writable( $parent ) ) {
		$outside = $parent . '/cb-backups-' . substr( md5( ABSPATH ), 0, 8 );
		if ( ! is_dir( $outside ) ) {
			wp_mkdir_p( $outside );
		}
		if ( is_dir( $outside ) && wp_is_writable( $outside ) ) {
			// Belt and braces: a misconfigured Apache alias could still expose it.
			cb_put_contents( $outside . '/.htaccess', "Require all denied\nDeny from all\n" );
			cb_put_contents( $outside . '/index.php', "<?php // Silence is golden.\n" );
			return $outside;
		}
	}

	// Fallback to uploads with explicit web-server protection. .htaccess helps
	// Apache; nginx ignores it, so this is only a fallback when outside storage
	// is impossible.
	$dir = $up['basedir'] . '/cb-backups';
	if ( ! is_dir( $dir ) ) {
		wp_mkdir_p( $dir );
		cb_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" );
		cb_put_contents( $dir . '/index.php', "<?php // Silence is golden.\n" );
	}
	return $dir;
}

/** All backup directories: current preferred dir first, legacy uploads dir last. */
function cb_backup_dirs() {
	$dirs = array();
	$preferred = cb_backup_dir();
	if ( $preferred ) {
		$dirs[] = $preferred;
	}
	$up = wp_get_upload_dir();
	if ( ! empty( $up['basedir'] ) ) {
		$legacy = $up['basedir'] . '/cb-backups';
		if ( $legacy !== $preferred && is_dir( $legacy ) ) {
			$dirs[] = $legacy;
		}
	}
	return $dirs;
}

/** Locate a backup's meta file across all known backup directories. */
function cb_backup_find_meta( $id ) {
	$id = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $id );
	if ( '' === $id ) {
		return null;
	}
	foreach ( cb_backup_dirs() as $dir ) {
		$path = $dir . "/meta-{$id}.json";
		if ( file_exists( $path ) ) {
			return array( 'dir' => $dir, 'path' => $path );
		}
	}
	return null;
}

/**
 * Dump the database with mysqldump if it exists, and in pure PHP if it does not.
 *
 * The PHP path is the one that matters: most shared hosts disable exec(), and a
 * backup that only works on good hosting is not a backup.
 */
function cb_backup_database( $path ) {
	global $wpdb;

	/*
	 * Streamed on purpose. WP_Filesystem has put_contents() and nothing else:
	 * no append, no handle. Building the dump in memory first would mean
	 * holding the entire database as a PHP string before a single byte is
	 * written, which on any site worth backing up is an out-of-memory crash
	 * instead of a backup.
	 */
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.WP.AlternativeFunctions.file_system_operations_fwrite,WordPress.WP.AlternativeFunctions.file_system_operations_fclose,WordPress.WP.AlternativeFunctions.file_system_operations_fread,WordPress.WP.AlternativeFunctions.file_system_operations_fgets -- streamed; see the note above.
	$fh = @fopen( $path, 'w' );
	if ( ! $fh ) {
		return new WP_Error( 'cb_backup', 'could not open ' . $path . ' for writing' );
	}

	fwrite( $fh, "-- DigiWP backup of {$wpdb->dbname} at " . gmdate( 'c' ) . "\n" );
	fwrite( $fh, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n" );

	$tables = $wpdb->get_col( 'SHOW TABLES' );
	$rows_total = 0;

	foreach ( (array) $tables as $table ) {
		/*
		 * $table comes from the database's own table list, and $page/$offset
		 * are integers this loop sets and increments itself — 500 and 0 to
		 * start. Nothing here is caller input, and an identifier cannot be
		 * bound with prepare() in any case.
		 */
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- see above.
		$create = $wpdb->get_row( "SHOW CREATE TABLE `{$table}`", ARRAY_N );
		if ( ! $create ) {
			continue;
		}
		fwrite( $fh, "\nDROP TABLE IF EXISTS `{$table}`;\n" . $create[1] . ";\n" );

		// Paged, because a large table read in one go is how a backup OOMs the
		// site it is meant to protect.
		$offset = 0;
		$page   = 500;
		while ( true ) {
			$rows = $wpdb->get_results( "SELECT * FROM `{$table}` LIMIT {$page} OFFSET {$offset}", ARRAY_A );
			if ( ! $rows ) {
				break;
			}
			foreach ( $rows as $row ) {
				$vals = array();
				foreach ( $row as $v ) {
					$vals[] = null === $v ? 'NULL' : "'" . esc_sql( $v ) . "'";
				}
				fwrite( $fh, "INSERT INTO `{$table}` VALUES (" . implode( ',', $vals ) . ");\n" );
				$rows_total++;
			}
			$offset += $page;
			if ( count( $rows ) < $page ) {
				break;
			}
		}
	}

	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
	fwrite( $fh, "\nSET FOREIGN_KEY_CHECKS=1;\n" );
	fclose( $fh );
	// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.WP.AlternativeFunctions.file_system_operations_fwrite,WordPress.WP.AlternativeFunctions.file_system_operations_fclose,WordPress.WP.AlternativeFunctions.file_system_operations_fread,WordPress.WP.AlternativeFunctions.file_system_operations_fgets
	return array( 'tables' => count( (array) $tables ), 'rows' => $rows_total, 'bytes' => filesize( $path ) );
}

/**
 * Take a snapshot.
 *
 * Database always; files optionally, because wp-content on a media-heavy site
 * can be gigabytes and a rescue only strictly needs the database plus a fresh
 * copy of everything else.
 */
function cb_backup_run( $args = array() ) {
	$want_files = ! empty( $args['files'] );
	$sections   = isset( $args['sections'] ) && is_array( $args['sections'] ) && ! empty( $args['sections'] )
		? $args['sections']
		: ( $want_files ? array( 'db', 'plugins', 'themes', 'uploads' ) : array( 'db' ) );
	$label      = isset( $args['label'] ) ? sanitize_text_field( $args['label'] ) : 'manual';

	@set_time_limit( 0 );
	$dir = cb_backup_dir();
	// cb_backup_dir() is empty when uploads is unavailable; without this the
	// paths below would resolve against the filesystem root.
	if ( '' === $dir ) {
		return array( 'ok' => false, 'message' => __( 'The uploads directory is not available; the backup could not be made.', 'wp-claude-bridge' ) );
	}

	// Host Disk Space Preflight Check
	$free_bytes = @disk_free_space( $dir );
	if ( false === $free_bytes || null === $free_bytes ) {
		$free_bytes = @disk_free_space( ABSPATH );
	}
	if ( false !== $free_bytes && $free_bytes < ( 50 * 1024 * 1024 ) ) {
		return array( 'ok' => false, 'message' => __( 'Less than 50 MB of free disk space is left on the host; the backup was stopped so it would not fill the disk.', 'wp-claude-bridge' ) );
	}

	$stamp = gmdate( 'Ymd-His' );
	$id    = $stamp . '-' . wp_generate_password( 6, false, false );
	$sql   = $dir . "/db-{$id}.sql";

	$db = null;
	if ( in_array( 'db', $sections, true ) ) {
		$db = cb_backup_database( $sql );
		if ( is_wp_error( $db ) ) {
			return array( 'ok' => false, 'message' => $db->get_error_message() );
		}
	}

	$zip_path = null;
	$zip_size = 0;
	$file_sections = array_intersect( $sections, array( 'plugins', 'themes', 'uploads' ) );
	if ( ! empty( $file_sections ) && class_exists( 'ZipArchive' ) ) {
		$zip_path = $dir . "/files-{$id}.zip";
		$zip      = new ZipArchive();
		if ( true === $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			$upload_dir = wp_upload_dir();
			$targets = array();
			if ( in_array( 'plugins', $file_sections, true ) ) {
				$targets['plugins'] = WP_PLUGIN_DIR;
			}
			if ( in_array( 'themes', $file_sections, true ) ) {
				$targets['themes'] = get_theme_root();
			}
			if ( in_array( 'uploads', $file_sections, true ) ) {
				$targets['uploads'] = $upload_dir['basedir'];
			}

			foreach ( $targets as $prefix => $target_dir ) {
				if ( ! is_dir( $target_dir ) ) continue;
				$it = new RecursiveIteratorIterator(
					new RecursiveDirectoryIterator( $target_dir, FilesystemIterator::SKIP_DOTS ),
					RecursiveIteratorIterator::LEAVES_ONLY,
					RecursiveIteratorIterator::CATCH_GET_CHILD
				);
				foreach ( $it as $f ) {
					if ( ! $f->isFile() ) continue;
					$p = str_replace( '\\', '/', $f->getPathname() );
					// Never back the backups up into themselves.
					if ( false !== strpos( $p, '/cb-backups/' ) ) continue;
					$zip->addFile( $p, $prefix . '/' . ltrim( substr( $p, strlen( $target_dir ) ), '/' ) );
				}
			}
			$zip->close();
			$zip_size = (int) @filesize( $zip_path );
		} else {
			$zip_path = null;
		}
	}

	$meta = array(
		'id'         => $id,
		'label'      => $label,
		'sections'   => $sections,
		'created_at' => time(),
		'db_file'    => $db ? basename( $sql ) : null,
		'db_bytes'   => $db ? (int) $db['bytes'] : 0,
		'tables'     => $db ? (int) $db['tables'] : 0,
		'rows'       => $db ? (int) $db['rows'] : 0,
		'files_file' => $zip_path ? basename( $zip_path ) : null,
		'files_bytes'=> $zip_size,
		'wp_version' => get_bloginfo( 'version' ),
		// Verified means: the dump is present, non-empty, and ends the way a
		// complete dump ends. An unverified backup is a guess about the future.
		'verified'   => $db ? cb_backup_verify_file( $sql ) : ( $zip_size > 0 ),
	);
	cb_put_contents( $dir . "/meta-{$id}.json", wp_json_encode( $meta ) );

	$policy_info = cb_backup_policy_get();
	$policy = $policy_info['policy'];
	$prune_result = cb_backup_prune( array(
		'keep'    => isset( $args['keep'] ) ? (int) $args['keep'] : 10,
		'days'    => (int) ( isset( $policy['retention_days'] ) ? $policy['retention_days'] : 30 ),
		'max_mb'  => (int) ( isset( $policy['max_storage_mb'] ) ? $policy['max_storage_mb'] : 2048 ),
	) );
	$meta['pruned'] = $prune_result;
	return array( 'ok' => true, 'backup' => $meta );
}

/** A dump that does not end with our terminator was cut short. */
function cb_backup_verify_file( $path ) {
	if ( ! file_exists( $path ) || filesize( $path ) < 100 ) {
		return false;
	}
	/*
	 * A 200-byte peek at the end of a file that can be very large.
	 * WP_Filesystem reads whole files only, so the alternative here is loading
	 * the whole log to look at its tail.
	 */
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.WP.AlternativeFunctions.file_system_operations_fwrite,WordPress.WP.AlternativeFunctions.file_system_operations_fclose,WordPress.WP.AlternativeFunctions.file_system_operations_fread,WordPress.WP.AlternativeFunctions.file_system_operations_fgets -- streamed; see the note above.
	$fh = @fopen( $path, 'r' );
	if ( ! $fh ) {
		return false;
	}
	fseek( $fh, max( 0, filesize( $path ) - 200 ) );
	$tail = fread( $fh, 200 );
	fclose( $fh );
	// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.WP.AlternativeFunctions.file_system_operations_fwrite,WordPress.WP.AlternativeFunctions.file_system_operations_fclose,WordPress.WP.AlternativeFunctions.file_system_operations_fread,WordPress.WP.AlternativeFunctions.file_system_operations_fgets
	return false !== strpos( $tail, 'FOREIGN_KEY_CHECKS=1' );
}

function cb_backup_policy_get() {
	$policy = get_option( 'cb_backup_policy', array() );
	if ( ! is_array( $policy ) ) {
		$policy = array();
	}
	$defaults = array(
		'destination'        => 'local', // 'local' (host) or 'hub' (our server)
		'max_daily_backups'  => 5,
		'retention_days'     => 30,
		'max_storage_mb'     => 2048,
		'auto_prune_on_full' => true,
		'scheduled_enabled'  => true,
	);
	$policy = array_merge( $defaults, $policy );

	$list = cb_backup_list();
	$today_start = strtotime( 'today midnight' );
	$today_count = 0;
	foreach ( (array) $list['backups'] as $b ) {
		if ( isset( $b['created_at'] ) && $b['created_at'] >= $today_start ) {
			$today_count++;
		}
	}

	return array(
		'policy'             => $policy,
		'backups_today'      => $today_count,
		'storage_used_bytes' => isset( $list['bytes'] ) ? (int) $list['bytes'] : 0,
		'total_backups'      => isset( $list['total'] ) ? (int) $list['total'] : 0,
		'free_disk_bytes'    => (int) @disk_free_space( cb_backup_dir() ),
	);
}

function cb_backup_policy_set( $args ) {
	if ( ! is_array( $args ) ) {
		return new WP_Error( 'cb_invalid_args', __( 'Invalid settings.', 'wp-claude-bridge' ) );
	}
	$cur_info = cb_backup_policy_get();
	$current = $cur_info['policy'];
	$updated = array(
		'destination'        => isset( $args['destination'] ) && in_array( $args['destination'], array( 'local', 'hub', 's3' ), true ) ? $args['destination'] : $current['destination'],
		'max_daily_backups'  => isset( $args['max_daily_backups'] ) ? max( 1, min( 50, (int) $args['max_daily_backups'] ) ) : $current['max_daily_backups'],
		'retention_days'     => isset( $args['retention_days'] ) ? max( 1, min( 365, (int) $args['retention_days'] ) ) : $current['retention_days'],
		'max_storage_mb'     => isset( $args['max_storage_mb'] ) ? max( 100, (int) $args['max_storage_mb'] ) : $current['max_storage_mb'],
		'auto_prune_on_full' => isset( $args['auto_prune_on_full'] ) ? (bool) $args['auto_prune_on_full'] : $current['auto_prune_on_full'],
		'scheduled_enabled'  => isset( $args['scheduled_enabled'] ) ? (bool) $args['scheduled_enabled'] : $current['scheduled_enabled'],
	);
	update_option( 'cb_backup_policy', $updated );
	return cb_backup_policy_get();
}

function cb_backup_list() {
	$dirs = cb_backup_dirs();
	$out = array();
	// cb_backup_dir() is empty when uploads is unavailable; without this the
	// paths below would resolve against the filesystem root.
	if ( ! $dirs ) {
		return array( 'backups' => $out );
	}
	foreach ( $dirs as $dir ) {
		foreach ( (array) glob( $dir . '/meta-*.json' ) as $m ) {
			$meta = json_decode( (string) cb_get_contents( $m ), true );
			if ( is_array( $meta ) ) {
				$meta['db_present'] = file_exists( $dir . '/' . $meta['db_file'] );
				$meta['_dir']       = $dir;
				$out[] = $meta;
			}
		}
	}
	usort( $out, function ( $a, $b ) { return $b['created_at'] <=> $a['created_at']; } );
	$preferred = $dirs[0];
	$dir_label = ( 0 === strpos( $preferred, ABSPATH ) ) ? str_replace( ABSPATH, '', $preferred ) : 'OUTSIDE_DOCROOT';
	return array(
		'backups'  => $out,
		'dir'      => $dir_label,
		'total'    => count( $out ),
		'bytes'    => array_sum( array_map( function ( $b ) { return ( isset( $b['db_bytes'] ) ? $b['db_bytes'] : 0 ) + ( isset( $b['files_bytes'] ) ? $b['files_bytes'] : 0 ); }, $out ) ),
	);
}

/** Keep newest backups; delete older than retention days or when storage limit is exceeded. */
function cb_backup_prune( $args = 7 ) {
	$keep   = is_array( $args ) && isset( $args['keep'] ) ? (int) $args['keep'] : ( is_numeric( $args ) ? (int) $args : 10 );
	$days   = is_array( $args ) && isset( $args['days'] ) ? (int) $args['days'] : 30;
	$max_mb = is_array( $args ) && isset( $args['max_mb'] ) ? (int) $args['max_mb'] : 2048;
	$keep   = max( 1, $keep );
	$max_bytes = $max_mb > 0 ? ( $max_mb * 1024 * 1024 ) : 0;
	$now    = time();
	$cutoff = $days > 0 ? ( $now - ( $days * 86400 ) ) : 0;

	$pruned_count = 0;
	$freed_bytes  = 0;

	foreach ( cb_backup_dirs() as $dir ) {
		$metas = (array) glob( $dir . '/meta-*.json' );
		$backups = array();
		foreach ( $metas as $m ) {
			$meta = json_decode( (string) cb_get_contents( $m ), true );
			if ( is_array( $meta ) && ! empty( $meta['id'] ) && isset( $meta['created_at'] ) ) {
				$meta['_path']  = $m;
				$meta['_bytes'] = ( isset( $meta['db_bytes'] ) ? (int) $meta['db_bytes'] : 0 ) + ( isset( $meta['files_bytes'] ) ? (int) $meta['files_bytes'] : 0 );
				$backups[]      = $meta;
			}
		}
		usort( $backups, function ( $a, $b ) { return $b['created_at'] <=> $a['created_at']; } );

		$total_size = 0;
		$i = 0;
		foreach ( $backups as $b ) {
			$i++;
			// Never prune the newest single backup
			if ( 1 === $i ) {
				$total_size += $b['_bytes'];
				continue;
			}

			$should_delete = false;
			if ( $i > $keep ) {
				$should_delete = true;
			} elseif ( $cutoff > 0 && $b['created_at'] < $cutoff ) {
				$should_delete = true;
			} elseif ( $max_bytes > 0 && ( $total_size + $b['_bytes'] ) > $max_bytes ) {
				$should_delete = true;
			}

			if ( $should_delete ) {
				if ( ! empty( $b['db_file'] ) ) {
					$f = $dir . '/' . $b['db_file'];
					if ( file_exists( $f ) ) {
						$freed_bytes += (int) @filesize( $f );
						cb_delete_file( $f );
					}
				}
				if ( ! empty( $b['files_file'] ) ) {
					$f = $dir . '/' . $b['files_file'];
					if ( file_exists( $f ) ) {
						$freed_bytes += (int) @filesize( $f );
						cb_delete_file( $f );
					}
				}
				cb_delete_file( $b['_path'] );
				$pruned_count++;
			} else {
				$total_size += $b['_bytes'];
			}
		}
	}

	return array(
		'ok'          => true,
		'pruned'      => $pruned_count,
		'freed_bytes' => $freed_bytes,
	);
}

// Nightly snapshot, so the history the panel shows is one the site really has.
add_action( 'cb_backup_cron', 'cb_backup_cron_run' );
function cb_backup_cron_run() {
	cb_backup_run( array( 'label' => 'scheduled', 'files' => false ) );
}
add_action( 'init', function () {
	if ( ! wp_next_scheduled( 'cb_backup_cron' ) ) {
		wp_schedule_event( time() + 3600, 'daily', 'cb_backup_cron' );
	}
} );

function cb_op_backup_run( $args )        { return cb_backup_run( is_array( $args ) ? $args : array() ); }
function cb_op_backup_list()              { return cb_backup_list(); }
function cb_op_backup_preflight()         { return cb_backup_preflight(); }
function cb_op_backup_policy_get()        { return cb_backup_policy_get(); }
function cb_op_backup_policy_set( $args ) { return cb_backup_policy_set( is_array( $args ) ? $args : array() ); }
function cb_op_backup_prune( $args )      { return cb_backup_prune( is_array( $args ) ? $args : array() ); }

/** Read-only: the four gate probes, on demand. */
function cb_op_update_health() {
	$h = cb_update_health_checks();
	return array(
		'ok'         => true,
		'checked_at' => time(),
		'pass'       => cb_update_health_pass( null, $h ),
		'health'     => $h,
	);
}

/** Read-only: the latest safe-update journal (or one run's, by id). */
function cb_op_update_journal( $args ) {
	$args   = is_array( $args ) ? $args : array();
	$run_id = isset( $args['run_id'] ) ? sanitize_text_field( (string) $args['run_id'] ) : '';
	if ( '' !== $run_id ) {
		$dir = cb_safe_update_run_dir( $run_id );
		$j   = cb_update_journal_read( $dir );
		if ( ! is_array( $j ) ) {
			return array( 'ok' => false, 'message' => __( 'No journal was found for this run ID.', 'wp-claude-bridge' ) );
		}
		return array( 'ok' => true, 'journal' => $j );
	}
	$latest = cb_update_journal_latest_run();
	if ( null === $latest ) {
		return array( 'ok' => false, 'message' => __( 'No wave-by-wave update run has been recorded yet.', 'wp-claude-bridge' ) );
	}
	$j = cb_update_journal_read( $latest['dir'] );
	if ( ! is_array( $j ) ) {
		return array( 'ok' => false, 'message' => __( 'The journal of the latest run could not be read.', 'wp-claude-bridge' ) );
	}
	return array( 'ok' => true, 'journal' => $j );
}

/**
 * Manual rollback of one wave from its snapshot — the undo window for the
 * site that broke a day after a clean-looking update. Plugins and themes
 * only; core is a human decision with the safety backup, not a zip.
 */
function cb_op_update_rollback( $args ) {
	$args   = is_array( $args ) ? $args : array();
	$run_id = isset( $args['run_id'] ) ? sanitize_text_field( (string) $args['run_id'] ) : '';

	$latest = null;
	if ( '' !== $run_id ) {
		$dir = cb_safe_update_run_dir( $run_id );
		if ( '' !== $dir && file_exists( cb_update_journal_path( $dir ) ) ) {
			$latest = array( 'run_id' => $run_id, 'dir' => $dir );
		}
	} else {
		$latest = cb_update_journal_latest_run();
	}
	if ( null === $latest ) {
		return array( 'ok' => false, 'message' => __( 'No run was found to roll back.', 'wp-claude-bridge' ) );
	}
	$journal = cb_update_journal_read( $latest['dir'] );
	if ( ! is_array( $journal ) || empty( $journal['items'] ) ) {
		return array( 'ok' => false, 'message' => __( 'The journal of this run could not be read, or it has no waves.', 'wp-claude-bridge' ) );
	}

	// Default: the newest wave that actually has a snapshot to come back to.
	$idx    = isset( $args['index'] ) && is_numeric( $args['index'] ) ? (int) $args['index'] : null;
	$choice = null;
	if ( null !== $idx && isset( $journal['items'][ $idx ] ) ) {
		$choice = $journal['items'][ $idx ];
	} else {
		for ( $k = count( $journal['items'] ) - 1; $k >= 0; $k-- ) {
			if ( ! empty( $journal['items'][ $k ]['snapshot'] ) && 'core' !== $journal['items'][ $k ]['type'] ) {
				$choice = $journal['items'][ $k ];
				break;
			}
		}
	}
	if ( null === $choice || empty( $choice['snapshot'] ) || 'core' === $choice['type'] ) {
		return array( 'ok' => false, 'message' => __( 'This run has no wave with a restorable snapshot (core has no snapshot).', 'wp-claude-bridge' ) );
	}

	$snapshot_path = $latest['dir'] . '/' . preg_replace( '/[^A-Za-z0-9_.-]/', '', (string) $choice['snapshot'] );
	$rb = cb_update_rollback_item( $choice['type'], $choice['name'], $snapshot_path );
	$health = cb_update_health_checks();

	if ( ! isset( $journal['manual_rollbacks'] ) || ! is_array( $journal['manual_rollbacks'] ) ) {
		$journal['manual_rollbacks'] = array();
	}
	$journal['manual_rollbacks'][] = array(
		'at'     => time(),
		'name'   => $choice['name'],
		'type'   => $choice['type'],
		'ok'     => ! is_wp_error( $rb ),
		'error'  => is_wp_error( $rb ) ? $rb->get_error_message() : null,
		'health' => cb_update_health_summary( $health ),
	);
	cb_update_journal_write( $latest['dir'], $journal );

	if ( is_wp_error( $rb ) ) {
		return array( 'ok' => false, 'message' => $rb->get_error_message(), 'run_id' => $latest['run_id'] );
	}
	return array(
		'ok'         => true,
		'message'    => __( 'The wave was rolled back and site health was measured again.', 'wp-claude-bridge' ),
		'run_id'     => $latest['run_id'],
		'item'       => array( 'type' => $choice['type'], 'name' => $choice['name'] ),
		'health'     => cb_update_health_summary( $health ),
		'health_pass'=> cb_update_health_pass( null, $health ),
	);
}

function cb_dir_size_quick( $dir ) {
	if ( ! is_dir( $dir ) ) {
		return 0;
	}
	$size = 0;
	$count = 0;
	try {
		$it = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::LEAVES_ONLY,
			RecursiveIteratorIterator::CATCH_GET_CHILD
		);
		foreach ( $it as $f ) {
			if ( $f->isFile() ) {
				$size += (int) $f->getSize();
				$count++;
				if ( $count > 30000 ) {
					break;
				}
			}
		}
	} catch ( Throwable $e ) {
		// ignore traversal error
	}
	return $size;
}

function cb_backup_preflight( $args = array() ) {
	global $wpdb;

	$free_bytes = @disk_free_space( WP_CONTENT_DIR );
	if ( false === $free_bytes || null === $free_bytes ) {
		$free_bytes = @disk_free_space( ABSPATH );
	}

	// 1. DB Size estimate
	$db_size_row = $wpdb->get_row( "SELECT SUM(data_length + index_length) as db_size FROM information_schema.TABLES WHERE table_schema = DATABASE()", ARRAY_A );
	$db_bytes = ! empty( $db_size_row['db_size'] ) ? (int) $db_size_row['db_size'] : 15 * 1024 * 1024;

	// 2. Plugins Size
	$plugins_bytes = cb_dir_size_quick( WP_PLUGIN_DIR );

	// 3. Themes Size
	$themes_bytes = cb_dir_size_quick( get_theme_root() );

	// 4. Uploads Size
	$upload_dir = wp_upload_dir();
	$uploads_bytes = cb_dir_size_quick( $upload_dir['basedir'] );

	$total_full_bytes = $db_bytes + $plugins_bytes + $themes_bytes + $uploads_bytes;

	$est_duration = function( $bytes ) {
		return max( 3, (int) ceil( $bytes / (8 * 1024 * 1024) ) );
	};

	$sections = array(
		'db' => array(
			'key'         => 'db',
			'title'       => _x( 'Database (SQL)', 'backup component', 'wp-claude-bridge' ),
			'description' => __( 'Includes the posts, users, settings and orders tables', 'wp-claude-bridge' ),
			'bytes'       => $db_bytes,
			'formatted'   => size_format( $db_bytes, 1 ),
			'duration_sec'=> $est_duration( $db_bytes ),
			'required'    => true,
		),
		'plugins' => array(
			'key'         => 'plugins',
			'title'       => _x( 'Plugins', 'backup component', 'wp-claude-bridge' ),
			'description' => __( 'The folder of every plugin installed on WordPress', 'wp-claude-bridge' ),
			'bytes'       => $plugins_bytes,
			'formatted'   => size_format( $plugins_bytes, 1 ),
			'duration_sec'=> $est_duration( $plugins_bytes ),
			'required'    => false,
		),
		'themes' => array(
			'key'         => 'themes',
			'title'       => _x( 'Themes', 'backup component', 'wp-claude-bridge' ),
			'description' => __( 'The active theme folder and every other installed theme', 'wp-claude-bridge' ),
			'bytes'       => $themes_bytes,
			'formatted'   => size_format( $themes_bytes, 1 ),
			'duration_sec'=> $est_duration( $themes_bytes ),
			'required'    => false,
		),
		'uploads' => array(
			'key'         => 'uploads',
			'title'       => _x( 'Media and uploads', 'backup component', 'wp-claude-bridge' ),
			'description' => __( 'Images, videos and Media Library files', 'wp-claude-bridge' ),
			'bytes'       => $uploads_bytes,
			'formatted'   => size_format( $uploads_bytes, 1 ),
			'duration_sec'=> $est_duration( $uploads_bytes ),
			'required'    => false,
		),
	);

	$safety_margin = 1.25;
	$can_full = ( false !== $free_bytes && $free_bytes > ( $total_full_bytes * $safety_margin ) );
	$can_db   = ( false !== $free_bytes && $free_bytes > ( $db_bytes * $safety_margin ) );

	return array(
		'ok'                  => true,
		'free_disk_bytes'     => $free_bytes,
		'free_disk_formatted' => false !== $free_bytes ? size_format( $free_bytes, 1 ) : __( 'Unknown', 'wp-claude-bridge' ),
		'total_full_bytes'    => $total_full_bytes,
		'total_full_formatted'=> size_format( $total_full_bytes, 1 ),
		'total_full_duration' => $est_duration( $total_full_bytes ),
		'can_full_backup'     => $can_full,
		'can_db_backup'       => $can_db,
		'sections'            => $sections,
	);
}

/**
 * Read a slice of a snapshot file, base64-encoded.
 *
 * Downloads go through here rather than a public URL because the alternative is
 * a guessable link to a full database dump sitting in uploads/ — the single
 * worst file to leak on a WordPress site. This path is signed like every other
 * tool call, so the file never becomes web-reachable at all.
 *
 * Sliced because a dump is routinely larger than a PHP response: the caller
 * walks `offset` forward until `eof`, and memory use stays flat regardless of
 * how big the backup is.
 */
function cb_op_backup_read( $args ) {
	$id   = isset( $args['id'] ) ? preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $args['id'] ) : '';
	$what = isset( $args['what'] ) && 'files' === $args['what'] ? 'files' : 'db';
	if ( '' === $id ) {
		return new WP_Error( 'cb_backup_read', __( 'A backup ID is required.', 'wp-claude-bridge' ) );
	}
	$found = cb_backup_find_meta( $id );
	if ( ! $found ) {
		return new WP_Error( 'cb_backup_read', __( 'This backup was not found.', 'wp-claude-bridge' ) );
	}
	$dir  = $found['dir'];
	$meta = json_decode( (string) cb_get_contents( $found['path'] ), true );
	if ( ! is_array( $meta ) ) {
		return new WP_Error( 'cb_backup_read', __( 'This backup was not found.', 'wp-claude-bridge' ) );
	}
	$name = 'files' === $what ? ( isset( $meta['files_file'] ) ? $meta['files_file'] : null ) : $meta['db_file'];
	if ( ! $name ) {
		return new WP_Error( 'cb_backup_read', __( 'This backup has no such file.', 'wp-claude-bridge' ) );
	}

	// basename() on the stored name, then a realpath check: the id is already
	// sanitised, but the filename comes from a JSON file on disk and a path
	// escape here would turn a download button into arbitrary file read.
	$path = $dir . '/' . basename( $name );
	$real = realpath( $path );
	if ( ! $real || 0 !== strpos( $real, realpath( $dir ) ) || ! is_readable( $real ) ) {
		return new WP_Error( 'cb_backup_read', __( 'The backup file could not be read.', 'wp-claude-bridge' ) );
	}

	$size   = (int) filesize( $real );
	$offset = isset( $args['offset'] ) ? max( 0, (int) $args['offset'] ) : 0;
	// 2MB raw ≈ 2.7MB base64. Fast throughput while remaining well below PHP memory limits.
	$length = isset( $args['length'] ) ? (int) $args['length'] : 2097152;
	$length = max( 65536, min( 8388608, $length ) );

	if ( $offset >= $size ) {
		return array( 'id' => $id, 'what' => $what, 'offset' => $offset, 'size' => $size,
			'eof' => true, 'chunk' => '' );
	}

	/*
	 * Serves a byte range out of a backup archive, which is how a large
	 * download is fetched in pieces. Whole-file reads cannot express this.
	 */
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.WP.AlternativeFunctions.file_system_operations_fwrite,WordPress.WP.AlternativeFunctions.file_system_operations_fclose,WordPress.WP.AlternativeFunctions.file_system_operations_fread,WordPress.WP.AlternativeFunctions.file_system_operations_fgets -- streamed; see the note above.
	$fh = fopen( $real, 'rb' );
	if ( ! $fh ) {
		return new WP_Error( 'cb_backup_read', __( 'The backup file could not be opened.', 'wp-claude-bridge' ) );
	}
	fseek( $fh, $offset );
	$raw = (string) fread( $fh, $length );
	fclose( $fh );
	// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.WP.AlternativeFunctions.file_system_operations_fwrite,WordPress.WP.AlternativeFunctions.file_system_operations_fclose,WordPress.WP.AlternativeFunctions.file_system_operations_fread,WordPress.WP.AlternativeFunctions.file_system_operations_fgets

	return array(
		'id'       => $id,
		'what'     => $what,
		'filename' => basename( $real ),
		'offset'   => $offset,
		'read'     => strlen( $raw ),
		'size'     => $size,
		'eof'      => ( $offset + strlen( $raw ) ) >= $size,
		'chunk'    => base64_encode( $raw ),
	);
}

/* -----------------------------------------------------------------
 * RESCUE — recovering a site compromised past the point where any scanner can
 * vouch for its files. Full design in docs/RESCUE.md.
 *
 * The premise: you cannot prove a PHP file is clean, but you can prove it is
 * identical to the official release. So rescue does not clean files, it
 * replaces them — and whatever has no official source becomes a decision the
 * owner makes, not a silent deletion.
 *
 * Every stage runs and stops on its own. A rescue that dies halfway and leaves
 * a site part-replaced is worse than one never started.
 * -------------------------------------------------------------- */

/**
 * Stage 1 — inventory. Read-only.
 *
 * Three buckets, because each needs a different answer:
 *   repo    — wordpress.org has it, so it can be replaced automatically.
 *   foreign — commercial or custom; the owner must supply a clean copy.
 *   orphan  — a directory in plugins/ that is not a plugin at all. Often the
 *             backdoor itself, which is exactly why it is reported and not
 *             deleted: being wrong here destroys a working site.
 */
function cb_rescue_inventory() {
	if ( ! function_exists( 'get_plugins' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	$repo = array(); $foreign = array(); $orphan = array();
	$by_dir = array();

	foreach ( get_plugins() as $file => $data ) {
		$dir = strpos( $file, '/' ) !== false ? dirname( $file ) : '';
		if ( '' === $dir ) {
			$foreign[] = array(
				'slug' => basename( $file, '.php' ), 'name' => $data['Name'],
				'version' => $data['Version'], 'kind' => 'plugin', 'file' => $file,
				'why' => 'single-file plugin — no directory to replace wholesale',
			);
			continue;
		}
		$by_dir[ $dir ] = array(
			'slug' => $dir, 'name' => $data['Name'], 'version' => $data['Version'],
			'kind' => 'plugin', 'file' => $file, 'active' => is_plugin_active( $file ),
		);
	}

	foreach ( $by_dir as $slug => $info ) {
		if ( cb_rescue_in_repo( $slug, 'plugin' ) ) {
			$repo[] = $info;
		} else {
			$info['why'] = 'not in the wordpress.org repository — commercial or custom';
			$foreign[] = $info;
		}
	}

	// Directories with no plugin header at all. A real plugin always has one.
	foreach ( (array) glob( WP_PLUGIN_DIR . '/*', GLOB_ONLYDIR ) as $path ) {
		$name = basename( $path );
		if ( isset( $by_dir[ $name ] ) ) { continue; }
		$orphan[] = array(
			'slug' => $name, 'kind' => 'plugin-dir',
			'php_files' => cb_rescue_count_php( $path ),
			'why' => 'directory in plugins/ with no plugin header',
		);
	}

	foreach ( wp_get_themes() as $slug => $theme ) {
		$info = array(
			'slug' => $slug, 'name' => $theme->get( 'Name' ),
			'version' => $theme->get( 'Version' ), 'kind' => 'theme',
			'active' => get_stylesheet() === $slug,
		);
		if ( cb_rescue_in_repo( $slug, 'theme' ) ) {
			$repo[] = $info;
		} else {
			$info['why'] = 'not in the wordpress.org repository — commercial or custom';
			$foreign[] = $info;
		}
	}

	return array(
		'repo' => $repo, 'foreign' => $foreign, 'orphan' => $orphan,
		'counts' => array( 'repo' => count( $repo ), 'foreign' => count( $foreign ), 'orphan' => count( $orphan ) ),
		'needs_upload' => array_values( array_map( function ( $f ) { return $f['slug']; }, $foreign ) ),
		'note' => __( 'Always download commercial plugin files from the vendor site, not from this infected server — otherwise the same backdoor comes back.', 'wp-claude-bridge' ),
		'checked_at' => time(),
	);
}

/** Does wordpress.org publish this slug? Cached; rescue asks repeatedly. */
function cb_rescue_in_repo( $slug, $kind = 'plugin' ) {
	$key = 'cb_repo_' . $kind . '_' . md5( $slug );
	$cached = get_transient( $key );
	if ( false !== $cached ) { return 'yes' === $cached; }
	$url = 'plugin' === $kind
		? "https://api.wordpress.org/plugins/info/1.0/{$slug}.json"
		: "https://api.wordpress.org/themes/info/1.2/?action=theme_information&request[slug]={$slug}";
	$res = wp_remote_get( $url, array( 'timeout' => 15 ) );
	$ok = false;
	if ( ! is_wp_error( $res ) && 200 === wp_remote_retrieve_response_code( $res ) ) {
		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		$ok = is_array( $body ) && empty( $body['error'] ) && ! empty( $body['slug'] );
	}
	set_transient( $key, $ok ? 'yes' : 'no', 6 * HOUR_IN_SECONDS );
	return $ok;
}

function cb_rescue_count_php( $dir ) {
	if ( ! is_dir( $dir ) ) { return 0; }
	$n = 0;
	$it = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD );
	foreach ( $it as $f ) {
		if ( $f->isFile() && 'php' === strtolower( $f->getExtension() ) ) { $n++; }
	}
	return $n;
}

/**
 * Stage 4 — the places core replacement cannot reach.
 *
 * Replacing wp-admin and wp-includes leaves a backdoor untouched if it lives
 * anywhere else. Reported, never auto-deleted: uploads holds real media and a
 * drop-in may be a legitimate caching plugin.
 */
function cb_rescue_leftovers() {
	$found = array();
	$content = untrailingslashit( WP_CONTENT_DIR );

	// A PHP file under uploads/ has no innocent explanation. This one check
	// catches most uploaded shells with no signature involved at all.
	$up = wp_get_upload_dir();
	if ( ! empty( $up['basedir'] ) && is_dir( $up['basedir'] ) ) {
		$it = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $up['basedir'], FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD );
		foreach ( $it as $f ) {
			if ( ! $f->isFile() ) { continue; }
			if ( false !== strpos( $f->getPathname(), '/cb-backups/' ) ) { continue; }
			if ( in_array( strtolower( $f->getExtension() ), array( 'php', 'phtml', 'php5', 'phar' ), true ) && @file_get_contents( $f->getPathname() ) !== cb_guard_stub() ) {
				$found[] = array( 'path' => str_replace( ABSPATH, '', $f->getPathname() ),
					'severity' => 'critical', 'why' => 'executable PHP inside the media library' );
			}
		}
	}

	// Drop-ins run before almost everything and never appear in the plugin list.
	foreach ( array( 'advanced-cache.php', 'object-cache.php', 'db.php', 'maintenance.php', 'install.php' ) as $drop ) {
		$p = $content . '/' . $drop;
		if ( 'advanced-cache.php' === $drop && cb_cache_dropin_is_exact() ) { continue; }
		if ( file_exists( $p ) ) {
			$found[] = array( 'path' => str_replace( ABSPATH, '', $p ), 'severity' => 'review',
				'why' => 'drop-in: runs early, invisible on the plugins screen' );
		}
	}

	// Must-use plugins execute without ever being activated.
	if ( defined( 'WPMU_PLUGIN_DIR' ) && is_dir( WPMU_PLUGIN_DIR ) ) {
		foreach ( (array) glob( WPMU_PLUGIN_DIR . '/*.php' ) as $p ) {
			$found[] = array( 'path' => str_replace( ABSPATH, '', $p ), 'severity' => 'review',
				'why' => 'must-use plugin: runs on every request, cannot be deactivated' );
		}
	}

	// Loose PHP straight in wp-content, which ships with none of its own.
	foreach ( (array) glob( $content . '/*.php' ) as $p ) {
		if ( in_array( basename( $p ), array( 'advanced-cache.php', 'object-cache.php', 'db.php', 'maintenance.php', 'install.php', 'index.php' ), true ) || @file_get_contents( $p ) === cb_guard_stub() ) { continue; }
		$found[] = array( 'path' => str_replace( ABSPATH, '', $p ), 'severity' => 'critical',
			'why' => 'stray PHP at the root of wp-content' );
	}

	return array(
		'findings' => $found,
		'counts' => array(
			'critical' => count( array_filter( $found, function ( $f ) { return 'critical' === $f['severity']; } ) ),
			'review'   => count( array_filter( $found, function ( $f ) { return 'review' === $f['severity']; } ) ),
		),
		'note' => __( 'Report only. Nothing is deleted automatically — uploads also holds real media.', 'wp-claude-bridge' ),
	);
}

/**
 * Stage 5 — database audit. REPORT ONLY, and that is the whole design.
 *
 * Automatically deleting a "suspicious admin" can lock the owner out of their
 * own site, and telling an attacker's account from a forgotten developer's is a
 * judgement only the owner can make.
 */
function cb_rescue_db_audit() {
	global $wpdb;

	$admins = array();
	foreach ( get_users( array( 'role' => 'administrator' ) ) as $u ) {
		$admins[] = array(
			'id' => $u->ID, 'login' => $u->user_login, 'email' => $u->user_email,
			'registered' => $u->user_registered, 'posts' => (int) count_user_posts( $u->ID ),
		);
	}

	// A subscriber holding administrator capabilities is a privilege escalation
	// the users screen does not show.
	$hidden = array();
	foreach ( get_users() as $u ) {
		if ( in_array( 'administrator', (array) $u->roles, true ) ) { continue; }
		if ( user_can( $u->ID, 'manage_options' ) ) {
			$hidden[] = array( 'id' => $u->ID, 'login' => $u->user_login, 'roles' => (array) $u->roles,
				'why' => 'has administrator capabilities without the administrator role' );
		}
	}

	// Autoloaded options run on every page load — a favourite hiding place.
	$suspect = array();
	$rows = $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE autoload = 'yes' AND LENGTH(option_value) > 200 LIMIT 500" );
	foreach ( (array) $rows as $r ) {
		foreach ( array( 'eval(', 'base64_decode', 'gzinflate', '<script', 'system(', 'shell_exec' ) as $needle ) {
			if ( false !== stripos( $r->option_value, $needle ) ) {
				$suspect[] = array( 'option' => $r->option_name, 'marker' => $needle, 'length' => strlen( $r->option_value ) );
				break;
			}
		}
	}

	$cron = array();
	foreach ( (array) _get_cron_array() as $ts => $hooks ) {
		foreach ( (array) $hooks as $hook => $_ ) {
			if ( preg_match( '/(eval|base64|assert|passthru|system|exec)/i', $hook ) ) {
				$cron[] = array( 'hook' => $hook, 'next' => (int) $ts );
			}
		}
	}

	return array(
		'admins' => $admins, 'hidden_admins' => $hidden,
		'suspect_options' => $suspect,
		'urls' => array( 'siteurl' => get_option( 'siteurl' ), 'home' => get_option( 'home' ) ),
		'suspect_cron' => $cron,
		'note' => __( 'This is a report, not an action. Deleting a user needs the site owner’s approval — an automatic deletion could lock the owner out.', 'wp-claude-bridge' ),
		'checked_at' => time(),
	);
}

/**
 * Stage 6 — rotate the secrets.
 *
 * If the attacker reached the database they hold password hashes and session
 * tokens, so every earlier stage is undone by tomorrow without this. Writes to
 * wp-config.php, so it demands an explicit confirm and keeps a copy.
 */
function cb_rescue_rotate_keys( $args = array() ) {
	if ( empty( $args['confirm'] ) ) {
		return array( 'ok' => false, 'message' => __( 'Rotating the keys requires confirm=true. It logs every user out of the site.', 'wp-claude-bridge' ) );
	}
	$config = ABSPATH . 'wp-config.php';
	// Asked before touching wp-config.php: a rescue that half-writes it takes
	// the site down. WP_Filesystem's is_writable() would need the filesystem
	// initialised just to answer a question PHP can answer directly.
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- cheap pre-flight check; see above.
	if ( ! is_writable( $config ) ) {
		return array( 'ok' => false, 'message' => __( 'wp-config.php is not writable.', 'wp-claude-bridge' ) );
	}
	$res = wp_remote_get( 'https://api.wordpress.org/secret-key/1.1/salt/', array( 'timeout' => 20 ) );
	if ( is_wp_error( $res ) ) {
		return array( 'ok' => false, 'message' => $res->get_error_message() );
	}
	$salts = trim( wp_remote_retrieve_body( $res ) );
	if ( ! $salts || false === strpos( $salts, 'AUTH_KEY' ) ) {
		return array( 'ok' => false, 'message' => __( 'Fetching new keys failed.', 'wp-claude-bridge' ) );
	}

	$src = cb_get_contents( $config );
	cb_put_contents( $config . '.pre-rescue.bak', $src ); // a broken wp-config takes the site down

	$keys = array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT' );
	$out = preg_replace( "/^[ \t]*define\(\s*'(" . implode( '|', $keys ) . ")'.*\R/m", '', $src );
	$out = preg_replace( '/(<\?php)/', "$1\n" . $salts . "\n", $out, 1 );

	if ( ! $out || false === strpos( $out, 'AUTH_KEY' ) ) {
		return array( 'ok' => false, 'message' => __( 'The edit failed; wp-config.php was left untouched.', 'wp-claude-bridge' ) );
	}
	cb_put_contents( $config, $out );
	return array( 'ok' => true, 'backup' => 'wp-config.php.pre-rescue.bak',
		'message' => __( 'The keys were rotated. Every session was invalidated — including the attacker’s.', 'wp-claude-bridge' ) );
}

/**
 * Stage 7 — verification. The only evidence rescue worked.
 *
 * Core matches the manifest again, the malware scan is empty, and no critical
 * leftover remains. Anything short of all three is a claim, not a result.
 */
function cb_rescue_verify() {
	$integrity = cb_core_integrity();
	$scan      = cb_op_security_scan( array() );
	$leftovers = cb_rescue_leftovers();

	$clean = ! empty( $integrity['clean'] )
		&& empty( $scan['hits'] )
		&& 0 === $leftovers['counts']['critical'];

	return array(
		'clean' => $clean, 'integrity' => $integrity, 'scan' => $scan, 'leftovers' => $leftovers,
		'verdict' => $clean
			? __( 'Core matches the official release, the malware scan is empty, and no critical file remains.', 'wp-claude-bridge' )
			: __( 'Something still remains — until it is fixed, do not consider the site clean.', 'wp-claude-bridge' ),
	);
}

function cb_op_rescue_inventory()  { return cb_rescue_inventory(); }
function cb_op_rescue_leftovers()  { return cb_rescue_leftovers(); }
function cb_op_rescue_db_audit()   { return cb_rescue_db_audit(); }
function cb_op_rescue_rotate_keys( $args ) { return cb_rescue_rotate_keys( is_array( $args ) ? $args : array() ); }
function cb_op_rescue_verify()     { return cb_rescue_verify(); }

/**
 * Real malware scan of wp-content: greps PHP/JS for known webshell + EtherHiding
 * campaign signatures and generic obfuscation, and checks the served robots.txt
 * for trailing <script> injection. Read-only. Returns findings with severity.
 */
/**
 * The shell bank lives on the DigiWP server; the connector pulls it (cached 6h)
 * and applies it locally. Adding a signature on the server upgrades detection on
 * every site with no plugin update. A tiny built-in fallback keeps scanning
 * working if the server is unreachable.
 */
function cb_fetch_signatures() {
	static $cache = null;
	if ( is_array( $cache ) ) {
		return $cache;
	}
	$t = get_transient( 'cb_shell_signatures' );
	if ( is_array( $t ) && ! empty( $t['signatures'] ) ) {
		return $cache = $t['signatures'];
	}
	$base = cb_service_base();
	if ( '' !== $base ) {
		$resp = wp_remote_get( $base . '/security/signatures', array( 'timeout' => 12 ) );
		if ( ! is_wp_error( $resp ) && 200 === (int) wp_remote_retrieve_response_code( $resp ) ) {
			$data = json_decode( (string) wp_remote_retrieve_body( $resp ), true );
			if ( is_array( $data ) && ! empty( $data['signatures'] ) ) {
				set_transient( 'cb_shell_signatures', $data, 6 * HOUR_IN_SECONDS );
				return $cache = $data['signatures'];
			}
		}
	}
	return $cache = array(
		array( 'id' => 'EtherHiding', 'severity' => 'critical', 'type' => 'any_string', 'strings' => array( '_f9c0dcf695', 'polygon-bor-rpc.publicnode', 'new Function(new TextDecoder' ) ),
		array( 'id' => 'DirectExecFromRequest', 'severity' => 'critical', 'type' => 'regex', 'pattern' => '(system|exec|shell_exec|passthru|proc_open|popen|eval|assert)\\s*\\(\\s*\\$_(GET|POST|REQUEST|COOKIE|SERVER)\\s*\\[' ),
	);
}

/** Apply one shell-bank signature to file contents. */
function cb_match_signature( $c, $sig ) {
	$type = isset( $sig['type'] ) ? $sig['type'] : 'any_string';
	if ( 'any_string' === $type ) {
		foreach ( (array) $sig['strings'] as $s ) {
			if ( '' !== (string) $s && strpos( $c, $s ) !== false ) { return true; }
		}
		return false;
	}
	if ( 'all_strings' === $type ) {
		foreach ( (array) $sig['strings'] as $s ) {
			if ( strpos( $c, $s ) === false ) { return false; }
		}
		return true;
	}
	if ( 'regex' === $type ) {
		return (bool) @preg_match( '/' . str_replace( '/', '\\/', (string) $sig['pattern'] ) . '/', $c );
	}
	if ( 'count' === $type ) {
		$n = 0;
		foreach ( (array) $sig['strings'] as $s ) {
			if ( strpos( $c, $s ) !== false ) { $n++; }
		}
		if ( $n < (int) $sig['min'] ) { return false; }
		if ( empty( $sig['also_any'] ) ) { return true; }
		foreach ( (array) $sig['also_any'] as $s ) {
			if ( strpos( $c, $s ) !== false ) { return true; }
		}
		return false;
	}
	if ( 'combo' === $type ) {
		foreach ( (array) ( isset( $sig['all'] ) ? $sig['all'] : array() ) as $s ) {
			if ( strpos( $c, $s ) === false ) { return false; }
		}
		foreach ( (array) ( isset( $sig['any_groups'] ) ? $sig['any_groups'] : array() ) as $group ) {
			$ok = false;
			foreach ( (array) $group as $s ) {
				if ( strpos( $c, $s ) !== false ) { $ok = true; break; }
			}
			if ( ! $ok ) { return false; }
		}
		return true;
	}
	return false;
}

/** Match file contents against the server-provided shell bank; first hit wins. */
/**
 * Rule-based signatures from the server, honouring each rule's threshold.
 *
 * Preferred over the flat list because the threshold is what keeps a rule
 * precise: many webshell rules match on short base64 fragments — "ZXhlY" is
 * just base64 for "exec" — which mean nothing alone and appear constantly in
 * ordinary encoded data. Matching them independently turns a good rule into a
 * false-positive generator.
 */
function cb_fetch_signature_rules() {
	static $cache = null;
	if ( is_array( $cache ) ) {
		return $cache;
	}
	$t = get_transient( 'cb_shell_rules' );
	if ( is_array( $t ) ) {
		return $cache = $t;
	}
	$base = cb_service_base();
	$rules = array();
	if ( '' !== $base ) {
		$resp = wp_remote_get( rtrim( $base, '/' ) . '/signatures', array( 'timeout' => 15 ) );
		if ( ! is_wp_error( $resp ) && 200 === (int) wp_remote_retrieve_response_code( $resp ) ) {
			$data = json_decode( (string) wp_remote_retrieve_body( $resp ), true );
			if ( ! empty( $data['rules'] ) && is_array( $data['rules'] ) ) {
				$rules = $data['rules'];
			}
		}
	}
	set_transient( 'cb_shell_rules', $rules, 6 * HOUR_IN_SECONDS );
	return $cache = $rules;
}

/** Does a rule fire on this file? Counts hits until the threshold is reached. */
function cb_rule_matches( $rule, $c, $lower ) {
	$need = isset( $rule['min_hits'] ) ? max( 1, (int) $rule['min_hits'] ) : 1;
	$hits = 0;
	foreach ( (array) $rule['strings'] as $s ) {
		$needle = isset( $s['v'] ) ? $s['v'] : '';
		if ( '' === $needle ) {
			continue;
		}
		$found = ! empty( $s['i'] )
			? ( false !== strpos( $lower, strtolower( $needle ) ) )
			: ( false !== strpos( $c, $needle ) );
		if ( $found && ++$hits >= $need ) {
			return true;
		}
	}
	return false;
}

function cb_scan_signature( $c ) {
	if ( in_array( hash( 'sha256', $c ), cb_guard_known_hashes(), true ) ) { return array( 'severity' => 'critical', 'signature' => 'ConfirmedMalwareSHA256' ); }
	if ( strpos( $c, 'cb_scan_signature' ) !== false || strpos( $c, 'cb_match_signature' ) !== false || strpos( $c, 'cb_op_security_scan' ) !== false || strpos( $c, 'cb_rule_matches' ) !== false ) {
		return null; // never flag our own detector
	}
	// Rule-based first: it carries the thresholds, so it is both stricter and
	// more accurate than the flat list.
	$rules = cb_fetch_signature_rules();
	if ( $rules ) {
		$lower = strtolower( $c );
		foreach ( $rules as $rule ) {
			if ( empty( $rule['strings'] ) ) {
				continue;
			}
			if ( cb_rule_matches( $rule, $c, $lower ) ) {
				return array(
					'severity'  => isset( $rule['severity'] ) ? $rule['severity'] : 'suspicious',
					'signature' => isset( $rule['name'] ) ? $rule['name'] : 'rule',
				);
			}
		}
	}
	foreach ( cb_fetch_signatures() as $sig ) {
		if ( cb_match_signature( $c, $sig ) ) {
			return array(
				'severity'  => isset( $sig['severity'] ) ? $sig['severity'] : 'suspicious',
				'signature' => isset( $sig['id'] ) ? $sig['id'] : 'match',
			);
		}
	}
	return null;
}

// DigiWP Guard: report unexpected executable files and automatically contain
// high-confidence isolated backdoors without deleting evidence.
function cb_guard_stub() {
	return "<?php\n// DigiWP Guard: quarantined executable.\nhttp_response_code(403);\nexit;\n";
}
function cb_guard_known_hashes() {
	return array(
		'c578fb9a8efefc5b6489a82a200c55a57bc3114dae2d0c34da9bd81ef04b71e3',
		'e4400fabd3b3a43f74e57067e4cd36c0742394f89f2026f82a3c7b2ec15d844a',
		'65ec30a2e34759ef9abffcc5786496c075f85b43d9ef29a62230869a1e30a3b7',
		'b1153f84e2ae9732e3da167758e485dbe9a1453d5c111a166a570b4788f19868',
		'205d412c3b2636d923db26607ed3517113c42e1d3be985af879cdae1bff2895f',
		'a32d8a7c076095f192c58a288fbe4550d47e1ce95899151d6b3d9bcd06dda920',
		'432c8d7ec6843b1c517c1ca66997423fa815592e51fec9395e2b3483694b9153',
	);
}
function cb_guard_classify( $rel, $body, $unexpected = true ) {
	if ( $body === cb_guard_stub() ) { return null; }
	$hash = hash( 'sha256', $body );
	if ( in_array( $hash, cb_guard_known_hashes(), true ) ) {
		return array( 'severity' => 'critical', 'signature' => 'ConfirmedMalwareSHA256', 'auto' => true );
	}
	if ( ! $unexpected ) { return null; }
	$php = preg_match( '/<\?(?:php\b|=)/i', $body );
	if ( ! $php ) { return null; }
	// A packed executable outside normal plugin/theme/core files. Do not
	// quarantine legitimate custom PHP just for using a single encoder.
	$code = '';
	foreach ( token_get_all( $body ) as $token ) {
		if ( is_array( $token ) ) {
			$code .= in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML ), true ) ? ' ' : $token[1];
		} else { $code .= $token; }
	}
	$packed = preg_match( '/\b(?:base64_decode|gzinflate|gzuncompress|gzdecode)\s*\(/i', $code );
	$exec = preg_match( '/\b(?:eval|assert)\s*\(/i', $code );
	$direct = preg_match( '/\b(?:eval|assert|system|exec|shell_exec|passthru)\s*\(\s*\$_(?:GET|POST|REQUEST|COOKIE)\s*\[/i', $code );
	$spam = preg_match( '/(?:sitemap|<urlset)/i', $body ) && preg_match( '/(?:googlebot|robots\.txt)/i', $body ) && preg_match( '/(?:file_put_contents|curl_exec|base64_decode)/i', $body );
	if ( ( $packed && $exec ) || $direct ) {
		return array( 'severity' => 'critical', 'signature' => 'UnexpectedExecutableMalware', 'auto' => true );
	}
	if ( $spam ) { return array( 'severity' => 'suspicious', 'signature' => 'PossibleSeoSpam', 'auto' => false ); }
	// A normal empty media index or a custom integration is not automatically
	// quarantined on path alone.
	if ( preg_match( '/^\s*<\?php\s*(?:\/\/[^\r\n]*\s*)?(?:\?>)?\s*$/i', $body ) ) { return null; }
	return array( 'severity' => 'suspicious', 'signature' => 'UnexpectedExecutable', 'auto' => false );
}
function cb_guard_executable( $p ) {
	return (bool) preg_match( '/\.(?:php[0-9]*|phtml|pht|phar)$/i', $p );
}
function cb_guard_findings() {
	$root = rtrim( ABSPATH, '/\\' );
	$sum = cb_core_checksums( get_bloginfo( 'version' ), get_locale() );
	if ( is_wp_error( $sum ) && 'en_US' !== get_locale() ) { $sum = cb_core_checksums( get_bloginfo( 'version' ), 'en_US' ); }
	$manifest_ok = is_array( $sum ) && ! empty( $sum );
	$paths = array();
	$exclude = array( 'wp-config.php', 'wp-config-docker.php', 'wp-config-sample.php' );
	foreach ( (array) glob( $root . '/*' ) as $p ) {
		$r = basename( $p );
		if ( cb_guard_executable( $r ) && ! in_array( $r, $exclude, true ) && ( ! $manifest_ok || ! isset( $sum[$r] ) ) ) { $paths[$p] = $manifest_ok; }
	}
	$upload = wp_get_upload_dir();
	$upload_dir = ! empty( $upload['basedir'] ) ? rtrim( $upload['basedir'], '/\\' ) : WP_CONTENT_DIR . '/uploads';
	foreach ( array( $root . '/wp-admin', $root . '/wp-includes', $upload_dir ) as $dir ) {
		if ( ! is_dir( $dir ) || is_link( $dir ) ) { continue; }
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD );
		foreach ( $it as $f ) {
			if ( ! $f->isFile() || $f->isLink() || ! cb_guard_executable( $f->getFilename() ) ) { continue; }
			$p = $f->getPathname();
			if ( strpos( $p, '/cb-backups/' ) !== false ) { continue; }
			$r = ltrim( substr( $p, strlen( $root ) ), '/' );
			$uploads = strpos( $p, $upload_dir . '/' ) === 0;
			if ( $uploads || ! $manifest_ok || ! isset( $sum[$r] ) ) { $paths[$p] = $uploads || $manifest_ok; }
		}
	}
	$dropins = array( 'index.php', 'advanced-cache.php', 'object-cache.php', 'db.php', 'maintenance.php', 'install.php', 'sunrise.php', 'fatal-error-handler.php', 'php-error.php' );
	foreach ( (array) glob( WP_CONTENT_DIR . '/*' ) as $p ) {
		if ( cb_guard_executable( $p ) && ! in_array( basename( $p ), $dropins, true ) ) { $paths[$p] = true; }
	}
	$hits = array(); $errors = array();
	foreach ( $paths as $p => $unexpected ) {
		if ( ! is_file( $p ) || is_link( $p ) ) { continue; }
		$real = realpath( $p );
		if ( ! $real || strpos( $real, $root . '/' ) !== 0 ) { continue; }
		$r = substr( $real, strlen( $root ) + 1 );
		if ( filesize( $real ) > 3000000 ) {
			if ( $unexpected ) { $errors[] = $r . ': size limit'; }
			continue;
		}
		$body = @file_get_contents( $real );
		if ( false === $body ) { $errors[] = $r . ': unreadable'; continue; }
		$m = cb_guard_classify( $r, $body, $unexpected );
		if ( $m ) {
			$hits[] = array_merge( $m, array( 'file' => $r, 'path' => $r, 'sha256' => hash( 'sha256', $body ), 'bytes' => strlen( $body ), 'modified' => gmdate( 'c', filemtime( $real ) ), 'source' => 'integrity_guard' ) );
		}
	}
	return array( 'findings' => $hits, 'manifest_ok' => $manifest_ok, 'errors' => $errors );
}
function cb_guard_contain( $hit ) {
	if ( empty( $hit['auto'] ) || 'critical' !== $hit['severity'] ) { return 'review'; }
	$root = rtrim( ABSPATH, '/\\' );
	$rel = $hit['path'];
	if ( ! cb_guard_executable( $rel ) || preg_match( '~(?:^|/)\.\.(?:/|$)~', $rel ) ) { return 'invalid_path'; }
	$p = $root . '/' . $rel;
	if ( is_link( $p ) || realpath( $p ) !== $p || ! is_file( $p ) ) { return 'path_changed'; }
	$body = @file_get_contents( $p );
	if ( false === $body || ! hash_equals( $hit['sha256'], hash( 'sha256', $body ) ) ) { return 'changed_since_scan'; }
	// Keep non-executable evidence in a non-autoloaded private database option.
	// Do not expose the original code in the scan result or a public directory.
	$key = 'cb_guard_evidence_' . $hit['sha256'];
	$encoded = base64_encode( $body );
	add_option( $key, $encoded, '', false );
	if ( get_option( $key, '' ) !== $encoded ) { return 'evidence_write_failed'; }
	$tmp = @tempnam( dirname( $p ), '.cbguard-' );
	if ( ! $tmp || dirname( $tmp ) !== dirname( $p ) ) { if ( $tmp ) { @unlink( $tmp ); } return 'directory_not_writable'; }
	$stub = cb_guard_stub();
	if ( strlen( $stub ) !== @file_put_contents( $tmp, $stub, LOCK_EX ) || ! @chmod( $tmp, 0644 ) || is_link( $p ) || ! hash_equals( $hit['sha256'], (string) @hash_file( 'sha256', $p ) ) || ! @rename( $tmp, $p ) ) {
		@unlink( $tmp ); return 'containment_failed';
	}
	if ( function_exists( 'opcache_invalidate' ) ) { @opcache_invalidate( $p, true ); }
	return preg_match( '/\.php$/i', $rel ) ? 'blocked_403' : 'contained_inert';
}
function cb_guard_run() {
	$lock = 'cb_guard_lock';
	if ( ! add_option( $lock, time(), '', false ) ) {
		if ( (int) get_option( $lock ) > time() - 900 ) { return array( 'running' => true ); }
		delete_option( $lock );
		if ( ! add_option( $lock, time(), '', false ) ) { return array( 'running' => true ); }
	}
	try {
		$out = cb_guard_findings();
		$out['actions'] = array();
		foreach ( $out['findings'] as $hit ) {
			if ( empty( $hit['auto'] ) ) { continue; }
			$out['actions'][] = array( 'path' => $hit['path'], 'sha256' => $hit['sha256'], 'result' => cb_guard_contain( $hit ), 'at' => gmdate( 'c' ) );
		}
		$out['scanned_at'] = gmdate( 'c' );
		$history = get_option( 'cb_guard_history', array() );
		if ( ! is_array( $history ) ) { $history = array(); }
		update_option( 'cb_guard_history', array_slice( array_merge( $out['actions'], $history ), 0, 200 ), false );
		update_option( 'cb_guard_last_run', $out, false );
		return $out;
	} finally { delete_option( $lock ); }
}
add_filter( 'cron_schedules', function ( $schedules ) {
	$schedules['cb_guard_5min'] = array( 'interval' => 300, 'display' => 'DigiWP Guard (5 minutes)' );
	return $schedules;
} );
add_action( 'init', function () {
	if ( ! wp_next_scheduled( 'cb_guard_cron' ) ) { wp_schedule_event( time() + 60, 'cb_guard_5min', 'cb_guard_cron' ); }
} );
add_action( 'cb_guard_cron', 'cb_guard_run' );
if ( function_exists( 'register_deactivation_hook' ) ) { register_deactivation_hook( CB_PLUGIN_FILE, function () { wp_clear_scheduled_hook( 'cb_guard_cron' ); } ); }
function cb_guard_robots_warning( $body ) {
	if ( stripos( $body, '<script' ) !== false ) { return 'robots.txt contains an injected <script> tag'; }
	if ( preg_match_all( '~^\s*sitemap:\s*https?://[^\s]+/sitemap[0-9]+\.xml\s*$~im', $body, $m ) >= 2 ) { return 'robots.txt contains multiple numbered sitemaps; verify provenance'; }
	return null;
}


function cb_op_security_scan( $args = array() ) {
	$limit = isset( $args['max_files'] ) ? max( 1000, (int) $args['max_files'] ) : 60000;

	$guard = cb_guard_findings();
	$hits = $guard['findings'];
	$scanned = 0;
	if ( is_dir( WP_CONTENT_DIR ) ) {
		$it = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( WP_CONTENT_DIR, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::LEAVES_ONLY,
			RecursiveIteratorIterator::CATCH_GET_CHILD
		);
		foreach ( $it as $file ) {
			if ( ! $file->isFile() ) {
				continue;
			}
			$p = str_replace( '\\', '/', $file->getPathname() );
			if ( strpos( $p, '/node_modules/' ) !== false || strpos( $p, '/.git/' ) !== false || strpos( $p, '/vendor/' ) !== false || strpos( $p, '/cb-backups/' ) !== false ) {
				continue;
			}
			$ext = strtolower( $file->getExtension() );
			if ( ! in_array( $ext, array( 'php', 'phtml', 'inc', 'js', 'txt', 'html' ), true ) ) {
				continue;
			}
			if ( $file->getSize() > 3000000 ) {
				continue;
			}
			if ( ++$scanned > $limit ) {
				break;
			}
			$c = cb_get_contents( $p );
			if ( false === $c ) {
				continue;
			}
			$m   = cb_scan_signature( $c );
			$sev = $m ? $m['severity'] : null;
			$sig = $m ? $m['signature'] : null;
			if ( $sev ) {
				$hits[] = array(
					'file'      => str_replace( WP_CONTENT_DIR . '/', '', $p ),
					'severity'  => $sev,
					'signature' => $sig,
					'bytes'     => $file->getSize(),
					'modified'  => gmdate( 'c', $file->getMTime() ),
				);
			}
		}
	}

	// Check the live robots.txt for the trailing-<script> injection this campaign uses.
	$robots_injection = null;
	$resp             = wp_remote_get( home_url( '/robots.txt' ), array( 'timeout' => 10 ) );
	if ( ! is_wp_error( $resp ) ) {
		$body = (string) wp_remote_retrieve_body( $resp );
		$robots_injection = cb_guard_robots_warning( $body );
	}

	$critical   = 0;
	$suspicious = 0;
	foreach ( $hits as $h ) {
		if ( 'critical' === $h['severity'] ) {
			$critical++;
		} else {
			$suspicious++;
		}
	}

	return array(
		'scanned_files'    => $scanned,
		'critical'         => $critical,
		'suspicious'       => $suspicious,
		'clean'            => ( 0 === $critical && 0 === $suspicious && ! $robots_injection && $guard['manifest_ok'] && ! $guard['errors'] && $scanned <= $limit && ! is_wp_error( $resp ) && 200 === (int) wp_remote_retrieve_response_code( $resp ) ),
		'guard' => array( 'manifest_ok' => $guard['manifest_ok'], 'errors' => $guard['errors'], 'last_run' => get_option( 'cb_guard_last_run', array() ), 'history' => get_option( 'cb_guard_history', array() ) ),
		'robots_injection' => $robots_injection,
		'findings'         => array_slice( $hits, 0, 100 ),
		'scanned_at'       => gmdate( 'c' ),
	);
}

function cb_tools() {
	$theme = array( 'type' => 'string', 'description' => 'Theme slug. Optional — if set, "path" is relative to that theme.' );
	$path  = array( 'type' => 'string', 'description' => 'Path relative to wp-content, e.g. "themes/my-theme/style.css" or "plugins/my-plugin/my-plugin.php". (Or relative to the theme when "theme" is given.)' );
	$dir   = array( 'type' => 'string', 'description' => 'Directory relative to wp-content, e.g. "themes/my-theme" or "plugins/my-plugin".' );
	$tools = array(
		array(
			'name' => 'list_themes', 'description' => 'List all installed themes and which is active.',
			'inputSchema' => array( 'type' => 'object', 'properties' => new stdClass() ), 'op' => 'cb_op_list_themes', 'noargs' => true,
		),
		array(
			'name' => 'list_plugins', 'description' => 'List all installed plugins and which are active.',
			'inputSchema' => array( 'type' => 'object', 'properties' => new stdClass() ), 'op' => 'cb_op_list_plugins', 'noargs' => true,
		),
		array(
			'name' => 'list_files', 'description' => 'List files in a theme or plugin directory.',
			'inputSchema' => array( 'type' => 'object', 'properties' => array( 'theme' => $theme, 'dir' => $dir, 'path' => $dir ) ), 'op' => 'cb_op_list_files',
		),
		array(
			'name' => 'read_file', 'description' => 'Read a theme or plugin file.',
			'inputSchema' => array( 'type' => 'object', 'properties' => array( 'theme' => $theme, 'path' => $path ), 'required' => array( 'path' ) ), 'op' => 'cb_op_read_file',
		),
		array(
			'name' => 'write_file', 'description' => 'Create or overwrite any file under wp-content (theme or plugin). Parent folders are created automatically.',
			'inputSchema' => array( 'type' => 'object', 'properties' => array( 'theme' => $theme, 'path' => $path, 'content' => array( 'type' => 'string' ) ), 'required' => array( 'path', 'content' ) ), 'op' => 'cb_op_write_file',
		),
		array(
			'name' => 'edit_file', 'description' => 'Replace a unique search string in a file. Set replace_all=true to replace every occurrence.',
			'inputSchema' => array( 'type' => 'object', 'properties' => array( 'theme' => $theme, 'path' => $path, 'search' => array( 'type' => 'string', 'minLength' => 1, 'description' => 'Exact text from read_file.' ), 'replace' => array( 'type' => 'string', 'description' => 'Replacement text. Use an empty string to remove the match.' ), 'replace_all' => array( 'type' => 'boolean' ) ), 'required' => array( 'path', 'search', 'replace' ) ), 'op' => 'cb_op_edit_file',
		),
		array(
			'name' => 'delete_file', 'description' => 'Delete a theme or plugin file.',
			'inputSchema' => array( 'type' => 'object', 'properties' => array( 'theme' => $theme, 'path' => $path ), 'required' => array( 'path' ) ), 'op' => 'cb_op_delete_file',
		),
		array(
			'name' => 'create_plugin', 'description' => 'Scaffold a new plugin at plugins/<slug>/<slug>.php with a proper header, then optionally activate it.',
			'inputSchema' => array( 'type' => 'object', 'properties' => array(
				'slug' => array( 'type' => 'string' ), 'name' => array( 'type' => 'string' ),
				'description' => array( 'type' => 'string' ), 'code' => array( 'type' => 'string', 'description' => 'PHP body after the header.' ),
				'activate' => array( 'type' => 'boolean' ),
			), 'required' => array( 'slug' ) ), 'op' => 'cb_op_create_plugin',
		),
		array(
			'name' => 'set_plugin_state', 'description' => 'Activate or deactivate a plugin.',
			'inputSchema' => array( 'type' => 'object', 'properties' => array( 'plugin' => array( 'type' => 'string', 'description' => 'Plugin file, e.g. "my-plugin/my-plugin.php".' ), 'active' => array( 'type' => 'boolean' ) ), 'required' => array( 'plugin', 'active' ) ), 'op' => 'cb_op_set_plugin_state',
		),
		array(
			'name' => 'activate_theme', 'description' => 'Activate (publish) a theme and flush caches.',
			'inputSchema' => array( 'type' => 'object', 'properties' => array( 'theme' => $theme ), 'required' => array( 'theme' ) ), 'op' => 'cb_op_activate_theme',
		),
		array(
			'name' => 'preview_url', 'description' => 'Get a tokened preview URL that renders an inactive theme for 2 hours. Opening it starts a preview session in that browser (a cookie): every page shows the theme until the visitor presses "Exit preview" in the bar at the top, or the link expires.',
			'inputSchema' => array( 'type' => 'object', 'properties' => array( 'theme' => $theme ), 'required' => array( 'theme' ) ), 'op' => 'cb_op_preview_url',
		),
		array(
			'name' => 'flush_cache', 'description' => 'Flush object cache, W3 Total Cache, WP Rocket, and OPcache.',
			'inputSchema' => array( 'type' => 'object', 'properties' => new stdClass() ), 'op' => 'cb_op_flush_cache', 'noargs' => true,
		),
		array(
			'name' => 'wp_rest', 'description' => 'Call ANY WordPress or WooCommerce REST route with full admin rights — the do-anything tool. WP: "/wp/v2/posts", "/wp/v2/pages", "/wp/v2/media", "/wp/v2/users", "/wp/v2/plugins". WooCommerce: "/wc/v3/products", "/wc/v3/orders", "/wc/v3/coupons", "/wc/v3/customers", "/wc/v3/reports/sales", "/wc/v3/settings".',
			'inputSchema' => array( 'type' => 'object', 'properties' => array(
				'method' => array( 'type' => 'string', 'enum' => array( 'GET', 'POST', 'PUT', 'PATCH', 'DELETE' ) ),
				'route'  => array( 'type' => 'string' ),
				'params' => array( 'type' => 'object', 'description' => 'Query params for GET, or body fields for writes.' ),
			), 'required' => array( 'route' ) ), 'op' => 'cb_op_wp_rest',
		),
		array(
			'name' => 'get_option', 'description' => 'Read any WordPress/plugin/WooCommerce option.',
			'inputSchema' => array( 'type' => 'object', 'properties' => array( 'name' => array( 'type' => 'string' ) ), 'required' => array( 'name' ) ), 'op' => 'cb_op_get_option',
		),
		array(
			'name' => 'update_option', 'description' => 'Create or update any option. value may be a string, number, boolean, object, or array.',
			'inputSchema' => array( 'type' => 'object', 'properties' => array( 'name' => array( 'type' => 'string' ), 'value' => array( 'description' => 'Any JSON value.' ) ), 'required' => array( 'name', 'value' ) ), 'op' => 'cb_op_update_option',
		),
		array(
			'name' => 'render_page', 'description' => 'Render a same-site page server-side and return its HTML (headless view-source), to inspect layout/markup. Optionally extract one selector: a bare tag ("header"), one .class, or one #id. Use max_length/offset to page through large output.',
			'inputSchema' => array( 'type' => 'object', 'properties' => array(
				'url'        => array( 'type' => 'string', 'description' => 'Full same-site URL to render (e.g. https://site.com/product/x/). Defaults to the home page.' ),
				'selector'   => array( 'type' => 'string', 'description' => 'Optional: a bare tag, one .class, or one #id to extract.' ),
				'max_length' => array( 'type' => 'integer', 'description' => 'Max characters to return (default 60000).' ),
				'offset'     => array( 'type' => 'integer', 'description' => 'Character offset to start from (for paging).' ),
			) ), 'op' => 'cb_op_render_page',
		),
		array(
			'name' => 'screenshot', 'description' => 'Take a real screenshot of a public URL via WordPress.com mShots (free, no key needed). Returns a screenshot_url you can open plus the PNG byte size; add inline=true to also get a base64 PNG (large). Desktop viewport only. mShots renders async - if ready=false, call again in a few seconds.',
			'inputSchema' => array( 'type' => 'object', 'properties' => array(
				'url'    => array( 'type' => 'string', 'description' => 'Full public URL to screenshot. Defaults to the home page.' ),
				'width'  => array( 'type' => 'integer', 'description' => 'Output width in px (default 1200).' ),
				'height' => array( 'type' => 'integer', 'description' => 'Optional max height in px.' ),
				'inline' => array( 'type' => 'boolean', 'description' => 'If true, include a base64 PNG in the response (large).' ),
			) ), 'op' => 'cb_op_screenshot',
		),
	);

	// ---- Auto-generated CRUD tools (WordPress + WooCommerce content) ----
	$nocreate = array( 'media' ); // media is created via upload_media_from_url
	$list_schema = array( 'type' => 'object', 'properties' => array( 'per_page' => array( 'type' => 'integer' ), 'page' => array( 'type' => 'integer' ), 'search' => array( 'type' => 'string' ) ) );
	foreach ( cb_rest_resources() as $r => $route ) {
		$tools[] = array( 'name' => "list_$r", 'description' => "List $r (filters: per_page, page, search, etc.).",
			'inputSchema' => $list_schema,
			'rest' => array( 'kind' => 'list', 'route' => $route ) );
		$content_item = in_array( $r, array( 'posts', 'pages' ), true );
		$get_schema = array( 'type' => 'object', 'properties' => array( 'id' => array( 'type' => 'integer' ) ), 'required' => array( 'id' ) );
		if ( $content_item ) {
			$get_schema = $list_schema;
			$get_schema['properties']['id'] = array( 'type' => 'integer', 'minimum' => 1 );
		}
		$tools[] = array( 'name' => "get_$r", 'description' => $content_item ? "Get one item by positive id. Without id, lists items like list_$r." : "Get a single $r by id.",
			'inputSchema' => $get_schema,
			'rest' => array( 'kind' => 'item', 'route' => $route ) );
		if ( ! in_array( $r, $nocreate, true ) ) {
			$tools[] = array( 'name' => "create_$r", 'description' => "Create a $r. Pass resource fields directly as arguments (e.g. title, content, status, name, price, meta…).",
				'inputSchema' => array( 'type' => 'object', 'properties' => new stdClass() ),
				'rest' => array( 'kind' => 'create', 'route' => $route ) );
		}
		$tools[] = array( 'name' => "update_$r", 'description' => "Update a $r. Requires id plus the fields to change.",
			'inputSchema' => array( 'type' => 'object', 'properties' => array( 'id' => array( 'type' => 'integer' ) ), 'required' => array( 'id' ) ),
			'rest' => array( 'kind' => 'update', 'route' => $route ) );
		$tools[] = array( 'name' => "delete_$r", 'description' => "Delete a $r by id (add force=true to delete permanently).",
			'inputSchema' => array( 'type' => 'object', 'properties' => array( 'id' => array( 'type' => 'integer' ), 'force' => array( 'type' => 'boolean' ) ), 'required' => array( 'id' ) ),
			'rest' => array( 'kind' => 'delete', 'route' => $route ) );
	}

	// ---- Extra named tools ----
	$tools[] = array( 'name' => 'get_settings', 'description' => 'Get WordPress site settings.', 'inputSchema' => array( 'type' => 'object', 'properties' => new stdClass() ), 'rest' => array( 'kind' => 'list', 'route' => '/wp/v2/settings' ) );
	$tools[] = array( 'name' => 'update_settings', 'description' => 'Update site settings (title, description, posts_per_page…).', 'inputSchema' => array( 'type' => 'object', 'properties' => new stdClass() ), 'rest' => array( 'kind' => 'create', 'route' => '/wp/v2/settings' ) );
	$tools[] = array( 'name' => 'list_post_types', 'description' => 'List registered post types.', 'inputSchema' => array( 'type' => 'object', 'properties' => new stdClass() ), 'rest' => array( 'kind' => 'list', 'route' => '/wp/v2/types' ) );
	$tools[] = array( 'name' => 'list_taxonomies', 'description' => 'List taxonomies.', 'inputSchema' => array( 'type' => 'object', 'properties' => new stdClass() ), 'rest' => array( 'kind' => 'list', 'route' => '/wp/v2/taxonomies' ) );
	$tools[] = array( 'name' => 'list_statuses', 'description' => 'List post statuses.', 'inputSchema' => array( 'type' => 'object', 'properties' => new stdClass() ), 'rest' => array( 'kind' => 'list', 'route' => '/wp/v2/statuses' ) );
	$tools[] = array( 'name' => 'search', 'description' => 'Site-wide search. Pass {search:"..."}.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'search' => array( 'type' => 'string' ) ), 'required' => array( 'search' ) ), 'rest' => array( 'kind' => 'list', 'route' => '/wp/v2/search' ) );
	$tools[] = array( 'name' => 'upload_media_from_url', 'description' => 'Download a file from a URL into the Media Library.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'url' => array( 'type' => 'string' ), 'title' => array( 'type' => 'string' ) ), 'required' => array( 'url' ) ), 'op' => 'cb_op_upload_media_from_url' );
	$tools[] = array( 'name' => 'count_posts', 'description' => 'Count posts by status for a post type (default "post").', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'post_type' => array( 'type' => 'string' ) ) ), 'op' => 'cb_op_count_posts' );
	$tools[] = array( 'name' => 'count_terms', 'description' => 'Count terms in a taxonomy.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'taxonomy' => array( 'type' => 'string' ) ), 'required' => array( 'taxonomy' ) ), 'op' => 'cb_op_count_terms' );

	// ---- Site / system ----
	$tools[] = array( 'name' => 'site_info', 'description' => 'WordPress version, PHP version, active theme, active plugins, WooCommerce status, language.', 'inputSchema' => array( 'type' => 'object', 'properties' => new stdClass() ), 'op' => 'cb_op_site_info', 'noargs' => true );
	$tools[] = array( 'name' => 'security_scan', 'description' => 'Scan wp-content, unexpected document-root/core executables and robots.txt for malware, SEO spam and Guard containment history. Read-only; the local Guard automatically quarantines high-confidence isolated executables on its own schedule.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'max_files' => array( 'type' => 'integer', 'description' => 'Cap on files scanned (default 60000).' ) ) ), 'op' => 'cb_op_security_scan' );
	$tools[] = array( 'name' => 'db_query', 'description' => 'Run a read-only SELECT query. Use {prefix} for the table prefix, e.g. "SELECT * FROM {prefix}posts LIMIT 5".', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'sql' => array( 'type' => 'string' ) ), 'required' => array( 'sql' ) ), 'op' => 'cb_op_db_query' );

	// ---- Install / delete plugins & themes ----
	$tools[] = array( 'name' => 'install_plugin', 'description' => 'Install a plugin from a wp.org slug, a zip URL, or a zip sent through request_upload (upload_id); optionally activate it.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'slug' => array( 'type' => 'string' ), 'zip_url' => array( 'type' => 'string' ), 'upload_id' => array( 'type' => 'string', 'description' => 'upload_id from request_upload, once the zip has been sent to its upload_url.' ), 'activate' => array( 'type' => 'boolean' ) ) ), 'op' => 'cb_op_install_plugin' );
	$tools[] = array( 'name' => 'install_theme', 'description' => 'Install a theme from a wp.org slug, a zip URL, or a zip sent through request_upload (upload_id); optionally activate it.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'slug' => array( 'type' => 'string' ), 'zip_url' => array( 'type' => 'string' ), 'upload_id' => array( 'type' => 'string', 'description' => 'upload_id from request_upload, once the zip has been sent to its upload_url.' ), 'activate' => array( 'type' => 'boolean' ) ) ), 'op' => 'cb_op_install_theme' );
	$tools[] = array( 'name' => 'request_upload', 'description' => 'Get a one-time upload URL for a plugin or theme zip that is on a computer rather than at a public URL. Send the file to upload_url with HTTP PUT within 15 minutes (the result includes a ready curl command), then pass upload_id to install_theme or install_plugin. The zip is checked against the size and SHA-256 given here and is kept in private storage until it is installed.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'filename' => array( 'type' => 'string', 'description' => 'File name ending in .zip.' ), 'bytes' => array( 'type' => 'integer', 'description' => 'Exact size of the zip in bytes.' ), 'sha256' => array( 'type' => 'string', 'description' => 'SHA-256 of the zip, 64 hex characters.' ) ), 'required' => array( 'filename', 'bytes', 'sha256' ) ), 'op' => 'cb_op_request_upload' );
	$tools[] = array( 'name' => 'delete_plugin', 'description' => 'Deactivate and delete a plugin.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'plugin' => array( 'type' => 'string' ) ), 'required' => array( 'plugin' ) ), 'op' => 'cb_op_delete_plugin' );
	$tools[] = array( 'name' => 'delete_theme', 'description' => 'Delete an inactive theme.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'theme' => array( 'type' => 'string' ) ), 'required' => array( 'theme' ) ), 'op' => 'cb_op_delete_theme' );

	// ---- Revisions ----
	$tools[] = array( 'name' => 'list_revisions', 'description' => 'List revisions of a post/page.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'post_id' => array( 'type' => 'integer' ) ), 'required' => array( 'post_id' ) ), 'op' => 'cb_op_list_revisions' );
	$tools[] = array( 'name' => 'restore_revision', 'description' => 'Restore a post/page to a revision.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'revision_id' => array( 'type' => 'integer' ) ), 'required' => array( 'revision_id' ) ), 'op' => 'cb_op_restore_revision' );

	// ---- Metadata ----
	$meta_props = array( 'object_type' => array( 'type' => 'string', 'description' => 'post | term | user | comment (default post).' ), 'object_id' => array( 'type' => 'integer' ), 'key' => array( 'type' => 'string' ) );
	$tools[] = array( 'name' => 'get_meta', 'description' => 'Get metadata for a post/term/user/comment. Omit key to get all meta.', 'inputSchema' => array( 'type' => 'object', 'properties' => $meta_props, 'required' => array( 'object_id' ) ), 'op' => 'cb_op_get_meta' );
	$tools[] = array( 'name' => 'update_meta', 'description' => 'Set a metadata value.', 'inputSchema' => array( 'type' => 'object', 'properties' => $meta_props + array( 'value' => array( 'description' => 'Any JSON value.' ) ), 'required' => array( 'object_id', 'key', 'value' ) ), 'op' => 'cb_op_update_meta' );
	$tools[] = array( 'name' => 'delete_meta', 'description' => 'Delete a metadata key.', 'inputSchema' => array( 'type' => 'object', 'properties' => $meta_props, 'required' => array( 'object_id', 'key' ) ), 'op' => 'cb_op_delete_meta' );

	// ---- AI design: Gutenberg blocks + Elementor ----
	// Reads inspect/preview, creates land as drafts for human review, appends
	// edit live content in place (the edit_file precedent). Registrations stay
	// one line each on purpose: plugin-tool-dispatch.test.js reads them line by line.
	$block_spec_prop    = array( 'type' => 'object', 'properties' => array( 'name' => array( 'type' => 'string', 'description' => 'Registered block name, e.g. "core/heading".' ), 'attributes' => array( 'type' => 'object', 'description' => 'Block attributes; encoded into the block comment by the plugin.' ), 'content' => array( 'type' => 'string', 'description' => 'Optional saved HTML of the block (wp_kses_post applies). A string attributes.content is promoted to the block body when this is absent, and never kept inside the comment JSON.' ), 'inner' => array( 'type' => 'array', 'description' => 'Nested child block specs.', 'items' => array( 'type' => 'object' ) ) ), 'required' => array( 'name' ) );
	$elementor_widget_prop = array( 'type' => 'object', 'properties' => array( 'widget' => array( 'type' => 'string', 'description' => 'Registered Elementor widget name, e.g. "heading" (see list_elementor_widgets).' ), 'settings' => array( 'type' => 'object', 'description' => 'Widget settings; content fields may carry HTML.' ) ), 'required' => array( 'widget' ) );
	$elementor_section_prop = array( 'type' => 'object', 'properties' => array( 'settings' => array( 'type' => 'object', 'description' => 'Section settings (background, padding…).' ), 'columns' => array( 'type' => 'array', 'description' => 'Columns of this section.', 'items' => array( 'type' => 'object', 'properties' => array( 'settings' => array( 'type' => 'object', 'description' => 'Column settings (width…).' ), 'widgets' => array( 'type' => 'array', 'description' => 'Widgets placed in this column.', 'items' => $elementor_widget_prop ) ), 'required' => array( 'widgets' ) ) ) ), 'required' => array( 'columns' ) );
	$tools[] = array( 'name' => 'list_block_types', 'description' => 'List every block type registered on this site (name, title, category) — the palette an AI designer may compose with. About Gutenberg content blocks, not reusable-block posts (that is list_blocks). Read-only; pass search to filter by substring.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'search' => array( 'type' => 'string', 'description' => 'Optional case-insensitive substring filter on name/title.' ) ) ), 'op' => 'cb_op_list_block_types' );
	$tools[] = array( 'name' => 'render_blocks', 'description' => 'Pure preview: compile JSON block specs (name + attributes + content + inner) into valid Gutenberg block markup and RETURN it — nothing is saved. Check a spec compiles here before passing it to create_block_page or append_blocks; both write exactly what this shows. Not the same as render_page, which renders a live URL.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'specs' => array( 'type' => 'array', 'description' => 'Ordered top-level block specs.', 'items' => $block_spec_prop ) ), 'required' => array( 'specs' ) ), 'op' => 'cb_op_render_blocks' );
	$tools[] = array( 'name' => 'create_block_page', 'description' => 'Create a new page or post whose content is compiled from JSON block specs (same specs as render_blocks — markup is generated by the plugin, never pasted in). Defaults to draft so a human reviews before it goes live. Only block names registered on this site are accepted.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'title' => array( 'type' => 'string' ), 'post_type' => array( 'type' => 'string', 'enum' => array( 'page', 'post' ), 'description' => 'Default "page".' ), 'status' => array( 'type' => 'string', 'enum' => array( 'draft', 'pending', 'private', 'publish' ), 'description' => 'Default "draft" — a human reviews before publishing.' ), 'specs' => array( 'type' => 'array', 'items' => $block_spec_prop ) ), 'required' => array( 'title', 'specs' ) ), 'op' => 'cb_op_create_block_page' );
	$tools[] = array( 'name' => 'append_blocks', 'description' => 'Append blocks to the END of an existing post/page\'s content (block specs as in render_blocks; appended markup is plugin-generated). This edits live content in place — revisions keep the history, but the live version changes immediately — so treat it like edit_file, not like creating a draft. Validate the specs with render_blocks first.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'post_id' => array( 'type' => 'integer' ), 'specs' => array( 'type' => 'array', 'items' => $block_spec_prop ) ), 'required' => array( 'post_id', 'specs' ) ), 'op' => 'cb_op_append_blocks' );
	$tools[] = array( 'name' => 'list_elementor_widgets', 'description' => 'List the Elementor widget types registered on this site (name, title, categories) — the palette for elementor_page_create and elementor_section_append. Read-only. If Elementor is not active, returns an honest "not available" instead of anything made up.', 'inputSchema' => array( 'type' => 'object', 'properties' => new stdClass() ), 'op' => 'cb_op_list_elementor_widgets', 'noargs' => true );
	$tools[] = array( 'name' => 'elementor_page_create', 'description' => 'Create a new page rendered by Elementor: builds a valid _elementor_data document from section→column→widget JSON specs (fresh unique element ids), sets the builder metas, and clears stale Elementor CSS so it regenerates. Defaults to draft for human review. Requires Elementor active; refuses honestly otherwise.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'title' => array( 'type' => 'string' ), 'status' => array( 'type' => 'string', 'enum' => array( 'draft', 'pending', 'private', 'publish' ), 'description' => 'Default "draft".' ), 'sections' => array( 'type' => 'array', 'description' => 'Ordered sections; each column carries widgets.', 'items' => $elementor_section_prop ) ), 'required' => array( 'title', 'sections' ) ), 'op' => 'cb_op_elementor_page_create' );
	$tools[] = array( 'name' => 'elementor_section_append', 'description' => 'Append sections (section→column→widget specs) to the END of an existing Elementor page\'s _elementor_data, with fresh unique element ids and stale CSS cleared so it regenerates. Edits the live page in place, like append_blocks. If the page was not built with Elementor, says so honestly and changes nothing.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'post_id' => array( 'type' => 'integer' ), 'sections' => array( 'type' => 'array', 'items' => $elementor_section_prop ) ), 'required' => array( 'post_id', 'sections' ) ), 'op' => 'cb_op_elementor_section_append' );

	// WordPress playbooks are loaded on demand from the configured DigiWP server,
	// or from an operator-provided local directory. Release packages intentionally
	// keep the source documents out of the site's executable webroot.
	if ( cb_skill_list() ) {
		$tools[] = array( 'name' => 'list_wp_skills', 'description' => 'List the available WordPress engineering playbooks (security, performance, blocks, themes, WooCommerce, REST, testing, operations, and more). Call this first, then get_wp_skill to load the matching one before doing WordPress work.', 'inputSchema' => array( 'type' => 'object', 'properties' => new stdClass() ), 'op' => 'cb_op_list_wp_skills', 'noargs' => true );
		$tools[] = array( 'name' => 'get_wp_skill', 'description' => 'Load an available WordPress playbook or one of its reference files on demand.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'name' => array( 'type' => 'string', 'description' => 'Playbook name, e.g. "wp-security-review".' ), 'file' => array( 'type' => 'string', 'description' => 'Optional file within the playbook, e.g. "references/escaping-guide.md". Defaults to SKILL.md.' ) ), 'required' => array( 'name' ) ), 'op' => 'cb_op_get_wp_skill' );
	}

	$tools[] = array( 'name' => 'core_integrity', 'description' => 'Verify every WordPress core file against the official md5 manifest from api.wordpress.org for this exact version and locale. Reports modified core files, missing ones, and — the finding that actually catches backdoors — files sitting inside wp-admin/ or wp-includes/ that WordPress never shipped. Read-only. A clean core has all three lists empty.', 'inputSchema' => array( 'type' => 'object', 'properties' => new stdClass() ), 'op' => 'cb_op_core_integrity', 'noargs' => true );

	// Backups, taken by this plugin. Real snapshots, not a status screen.
	$tools[] = array( 'name' => 'backup_run', 'description' => 'Take a snapshot of this site now: full database dump always, and optionally a zip of wp-content or selected sections. The dump is written in pure PHP so it works on hosts where exec() is disabled, and is verified complete before being recorded. Old snapshots beyond `keep` are pruned.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'files' => array( 'type' => 'boolean', 'description' => 'Also archive wp-content. Slow and large on media-heavy sites.' ), 'sections' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => 'Selectable sections: db, plugins, themes, uploads.' ), 'label' => array( 'type' => 'string' ), 'keep' => array( 'type' => 'integer', 'description' => 'How many snapshots to retain (default 7).' ) ) ), 'op' => 'cb_op_backup_run' );
	$tools[] = array( 'name' => 'edit_file_with_backup', 'description' => 'Edit an existing wp-content-relative plugin or theme file and save its previous contents in a private backup.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'path' => $path, 'search' => array( 'type' => 'string', 'minLength' => 1, 'description' => 'Exact text from read_file.' ), 'replace' => array( 'type' => 'string', 'description' => 'Replacement text. Use an empty string to remove the match.' ), 'replace_all' => array( 'type' => 'boolean' ) ), 'required' => array( 'path', 'search', 'replace' ) ), 'op' => 'cb_op_edit_file_with_backup' );
	$tools[] = array( 'name' => 'restore_file_edit', 'description' => 'Restore a backed-up file edit by backup ID if the file still matches that edit.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'backup_id' => array( 'type' => 'string' ) ), 'required' => array( 'backup_id' ) ), 'op' => 'cb_op_restore_file_edit' );
	$tools[] = array( 'name' => 'backup_list', 'description' => 'Every snapshot this site actually holds, with size, table and row counts, and whether the dump was verified complete. Read-only.', 'inputSchema' => array( 'type' => 'object', 'properties' => new stdClass() ), 'op' => 'cb_op_backup_list', 'noargs' => true );
	$tools[] = array( 'name' => 'backup_preflight', 'description' => 'Check free host disk space and estimate backup size and duration per section (db, plugins, themes, uploads). Read-only.', 'inputSchema' => array( 'type' => 'object', 'properties' => new stdClass() ), 'op' => 'cb_op_backup_preflight', 'noargs' => true );
	$tools[] = array( 'name' => 'backup_policy_get', 'description' => 'Get current backup configuration policy: storage destination (local host or hub server), retention days, max daily backups limit, and storage capacity limit in MB. Read-only.', 'inputSchema' => array( 'type' => 'object', 'properties' => new stdClass() ), 'op' => 'cb_op_backup_policy_get', 'noargs' => true );
	$tools[] = array( 'name' => 'backup_policy_set', 'description' => 'Update backup policy: destination (local, hub), max_daily_backups, retention_days, max_storage_mb, auto_prune_on_full.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'destination' => array( 'type' => 'string', 'enum' => array( 'local', 'hub', 's3' ) ), 'max_daily_backups' => array( 'type' => 'integer' ), 'retention_days' => array( 'type' => 'integer' ), 'max_storage_mb' => array( 'type' => 'integer' ), 'auto_prune_on_full' => array( 'type' => 'boolean' ) ) ), 'op' => 'cb_op_backup_policy_set' );
	$tools[] = array( 'name' => 'backup_prune', 'description' => 'Prune old backups according to retention days, max storage capacity, or minimum count to retain. Frees host disk space immediately.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'keep' => array( 'type' => 'integer' ), 'days' => array( 'type' => 'integer' ), 'max_mb' => array( 'type' => 'integer' ) ) ), 'op' => 'cb_op_backup_prune' );
	// Performance. perf_report measures; perf_clean_transients is the only fix
	// here safe enough to run without a human deciding.
	$tools[] = array( 'name' => 'page_cache_status', 'description' => 'State of the HTML page cache for visitors who are not signed in: on, off or broken, what blocks it (another cache plugin, a currency switcher), saved pages and size, and why a page was last not saved. Read-only.', 'inputSchema' => array( 'type' => 'object', 'properties' => new stdClass() ), 'op' => 'cb_op_page_cache_status', 'noargs' => true );
	$tools[] = array( 'name' => 'page_cache_set', 'description' => 'Turn the HTML page cache on or off, or change how long a page may be kept. Serves saved HTML only to visitors with no login, cart or session cookie. Turning it on writes wp-content/advanced-cache.php and WP_CACHE in wp-config.php, tests the front page and puts everything back if it stops answering. Refuses when another page cache is active.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'enabled' => array( 'type' => 'boolean' ), 'ttl_minutes' => array( 'type' => 'integer', 'minimum' => 5, 'maximum' => 600, 'description' => 'Longest age of a saved page. Default 60. Changes to content, prices and stock refresh pages at once regardless.' ) ) ), 'op' => 'cb_op_page_cache_set' );
	$tools[] = array( 'name' => 'page_cache_purge', 'description' => 'Drop every saved HTML page and rebuild the recently visited ones, or drop one page by url. Happens by itself after content, price, stock, menu, theme and plugin changes.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'url' => array( 'type' => 'string' ) ) ), 'op' => 'cb_op_page_cache_purge' );
	$tools[] = array( 'name' => 'perf_clean_transients', 'description' => 'Delete transients that have already expired. Safe: nothing relies on an expired transient, and anything that needs one rebuilds it. Batched, so run again while `remaining` is above zero.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'limit' => array( 'type' => 'integer' ) ) ), 'op' => 'cb_op_perf_clean_transients' );
	$tools[] = array( 'name' => 'backup_read', 'description' => 'Read one slice of a snapshot file (base64). Walk `offset` forward until `eof` is true. Downloads go through this signed path so a database dump is never a web-reachable URL. Read-only.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'id' => array( 'type' => 'string' ), 'what' => array( 'type' => 'string', 'enum' => array( 'db', 'files' ) ), 'offset' => array( 'type' => 'integer' ), 'length' => array( 'type' => 'integer' ) ), 'required' => array( 'id' ) ), 'op' => 'cb_op_backup_read' );

	// Rescue: recovering a site too compromised to trust any of its files.
	$tools[] = array( 'name' => 'rescue_inventory', 'description' => 'Sort everything installed into three buckets: plugins/themes wordpress.org can replace automatically, commercial or custom ones whose clean copy the owner must supply from the vendor, and directories in plugins/ with no plugin header at all — which are frequently the backdoor. Read-only.', 'inputSchema' => array( 'type' => 'object', 'properties' => new stdClass() ), 'op' => 'cb_op_rescue_inventory', 'noargs' => true );
	$tools[] = array( 'name' => 'rescue_leftovers', 'description' => 'Find backdoors in the places a core reinstall cannot reach: PHP files inside uploads/, drop-ins like advanced-cache.php and object-cache.php, must-use plugins, and stray PHP at the root of wp-content. Reports only — uploads/ holds real media and is never auto-deleted.', 'inputSchema' => array( 'type' => 'object', 'properties' => new stdClass() ), 'op' => 'cb_op_rescue_leftovers', 'noargs' => true );
	$tools[] = array( 'name' => 'rescue_db_audit', 'description' => 'Audit the database for compromise: administrator accounts with registration dates, users holding admin capabilities without the admin role, autoloaded options containing eval/base64/script markers, altered siteurl or home, and scheduled cron hooks that execute code. REPORT ONLY — deleting a suspicious admin automatically can lock the real owner out.', 'inputSchema' => array( 'type' => 'object', 'properties' => new stdClass() ), 'op' => 'cb_op_rescue_db_audit', 'noargs' => true );
	$tools[] = array( 'name' => 'rescue_rotate_keys', 'description' => 'Replace every authentication salt in wp-config.php with fresh ones from wordpress.org, invalidating every existing session including the attacker\'s. Requires confirm=true and keeps wp-config.php.pre-rescue.bak. Without this step, an attacker who reached the database walks back in tomorrow with the hashes and tokens they already hold.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'confirm' => array( 'type' => 'boolean' ) ), 'required' => array( 'confirm' ) ), 'op' => 'cb_op_rescue_rotate_keys' );
	$tools[] = array( 'name' => 'rescue_verify', 'description' => 'The proof a rescue worked: re-runs core integrity, the malware scan and the leftover hunt together, and reports clean only when all three come back empty. Anything less is a claim rather than a result.', 'inputSchema' => array( 'type' => 'object', 'properties' => new stdClass() ), 'op' => 'cb_op_rescue_verify', 'noargs' => true );

	// Update policy: the panel writes it, the site obeys it, and update_status
	// reports what is genuinely still pending rather than echoing the switches.
	$tools[] = array( 'name' => 'set_update_policy', 'description' => 'Set whether WordPress core, plugins and themes keep themselves up to date on this site. Sent by the DigiWP panel. When safe_mode is true the three switches are forced on and cannot be turned off — there is no secure configuration that is also out of date.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'auto_core' => array( 'type' => 'boolean' ), 'auto_plugins' => array( 'type' => 'boolean' ), 'auto_themes' => array( 'type' => 'boolean' ), 'safe_mode' => array( 'type' => 'boolean' ) ) ), 'op' => 'cb_op_set_update_policy' );
	$tools[] = array( 'name' => 'update_status', 'description' => 'What is actually pending on this site right now: current WordPress version vs latest, and every plugin and theme with an update waiting, with from/to versions. Forces a fresh check against wordpress.org rather than trusting cached transients. This is measured state, not the configured intent.', 'inputSchema' => array( 'type' => 'object', 'properties' => new stdClass() ), 'op' => 'cb_op_update_status' );
	$tools[] = array( 'name' => 'update_health_check', 'description' => 'Run the four safe-update health probes right now (homepage, wp-login, REST root, cron) with status codes and timings. Read-only. This is the same gate the update pipeline runs after every wave, available on its own so health can be verified independently of any update.', 'inputSchema' => array( 'type' => 'object', 'properties' => new stdClass() ), 'op' => 'cb_op_update_health', 'noargs' => true );
	$tools[] = array( 'name' => 'update_journal_get', 'description' => 'Read the safe-update journal: the last transactional update run, wave by wave — old/new versions, health verdicts before and after, rollback outcomes, and any manual rollbacks. Read-only. Pass run_id for a specific past run; omit it for the latest.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'run_id' => array( 'type' => 'string', 'description' => 'Optional run id from a previous update result.' ) ) ), 'op' => 'cb_op_update_journal' );
	$tools[] = array( 'name' => 'update_rollback', 'description' => 'Manually restore one wave of a past update run from its file snapshot (plugins and themes only; core is excluded on purpose). Destructive: it replaces the item\'s current files with the pre-update snapshot and records the rollback in the journal. Defaults to the latest run\'s newest snapshot-backed wave.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'run_id' => array( 'type' => 'string', 'description' => 'Optional run id; defaults to the latest run.' ), 'index' => array( 'type' => 'number', 'description' => 'Optional wave index in that run\'s journal; defaults to the newest snapshot-backed wave.' ) ) ), 'op' => 'cb_op_update_rollback' );

	// Cookbook: the same recipes the site owner sees in wp-admin.
	$tools[] = array( 'name' => 'list_recipes', 'description' => 'List the cookbook recipes bundled with this plugin — ready-made playbooks for the jobs people hand to an AI on a WordPress site (security audit, speed audit, plugin conflict hunt, child theme, alt text sweep, content calendar, WooCommerce restock/sale/checkout review, Elementor header & footer, theme.json rebrand, and more). Each returns an id; call get_recipe for the full prompt. Set for_this_site=true to see only the recipes whose stack this site actually has.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'tag' => array( 'type' => 'string', 'description' => 'Filter by tag, e.g. "WooCommerce", "Security", "Performance".' ), 'search' => array( 'type' => 'string' ), 'for_this_site' => array( 'type' => 'boolean', 'description' => 'Only recipes matching this site (WooCommerce, Elementor, block theme, …).' ) ) ), 'op' => 'cb_op_list_recipes' );
	$tools[] = array( 'name' => 'get_recipe', 'description' => 'Load one cookbook recipe in full: what it does, which bridge tools it uses, and the complete prompt with its [bracketed] placeholders. Call list_recipes first for valid ids. Use a recipe as the plan when the user asks for something it covers.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'id' => array( 'type' => 'string', 'description' => 'Recipe id, e.g. "security-audit".' ) ), 'required' => array( 'id' ) ), 'op' => 'cb_op_get_recipe' );

	// Jobs. Anything that walks the filesystem, dumps the database, or flips
	// plugins goes through here — running those inside a request ties up a PHP
	// worker for minutes, which on a shared host IS the customer's site
	// getting slow because we are looking at it.
	$tools[] = array( 'name' => 'job_start', 'description' => 'Queue heavy work and return immediately with a job id. Types: ' . implode( ', ', array_keys( cb_job_types() ) ) . '. The work runs in a background loopback request, in chunks against a time budget, saving progress between chunks so a 30-second max_execution_time is survivable rather than fatal. Poll job_status for progress and the result.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'type' => array( 'type' => 'string', 'enum' => array_keys( cb_job_types() ) ), 'url' => array( 'type' => 'string', 'description' => 'For conflict_hunt: the broken page.' ), 'expect' => array( 'type' => 'string' ), 'forbid' => array( 'type' => 'string' ), 'files' => array( 'type' => 'boolean', 'description' => 'For backup: also archive wp-content.' ) ), 'required' => array( 'type' ) ), 'op' => 'cb_op_job_start' );
	$tools[] = array( 'name' => 'job_status', 'description' => 'Progress and result of a queued job. Give id for one job, type for the newest of a kind, or neither to list recent jobs. State is queued, running, done or failed; progress is a percentage and message describes the current chunk.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'id' => array( 'type' => 'string' ), 'type' => array( 'type' => 'string', 'description' => 'Return the newest job of this type instead of one by id; running jobs win over finished ones.' ) ) ), 'op' => 'cb_op_job_status' );

	$tools[] = array( 'name' => 'conflict_hunt', 'description' => 'Find what breaks a page — theme first, then plugins by binary search. Tests the theme against a bundled default in one round, because a theme fault otherwise makes every plugin look innocent. Then disables half the plugins at a time rather than one at a time: about six rounds on a forty-plugin site instead of forty, which matters because every round is a window where a real visitor hits the site mid-flip. Restores the original plugin set and theme unconditionally, including if a step throws.', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'url' => array( 'type' => 'string', 'description' => 'Same-site page URL that is broken.' ), 'expect' => array( 'type' => 'string', 'description' => 'Substring that must appear when the page is healthy.' ), 'forbid' => array( 'type' => 'string', 'description' => 'Substring that marks the page as broken.' ) ), 'required' => array( 'url' ) ), 'op' => 'cb_op_conflict_hunt' );

	$tools[] = array(
		'name'        => 'conflict_scan',
		'description' => 'Find which active plugin breaks a page (white screen / fatal error / "critical error"). It deactivates each active plugin ONE AT A TIME, reloads the URL server-side, checks health, then IMMEDIATELY reactivates it — stopping at the first plugin whose removal fixes the page. It never deactivates this bridge plugin, and fully restores every plugin before returning. Params: url (required, same-site page to test), expect (optional string that must appear when the page is healthy), forbid (optional extra error signature to treat as broken), only (optional array of plugin files to limit the scan to), skip (optional array of plugin files to never touch, e.g. ["woocommerce/woocommerce.php"]). NOTE: it tests page-LOAD health as an anonymous request; interaction/AJAX bugs (like a fatal only when removing a cart item) will not reproduce unless the URL itself fatals on load. Run during low traffic — each plugin is briefly off while its test request runs.',
		'inputSchema' => array(
			'type'       => 'object',
			'properties' => array(
				'url'    => array( 'type' => 'string', 'description' => 'Same-site page URL to test.' ),
				'expect' => array( 'type' => 'string', 'description' => 'Substring that must be present when the page is healthy.' ),
				'forbid' => array( 'type' => 'string', 'description' => 'Extra substring that marks the page as broken if present.' ),
				'only'   => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => 'Only test these plugin files.' ),
				'skip'   => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => 'Never deactivate these plugin files.' ),
			),
			'required'   => array( 'url' ),
		),
		'op'          => 'cb_op_conflict_scan',
	);

	return $tools;
}

function cb_op_render_page( $args ) {
	$url = isset( $args['url'] ) ? esc_url_raw( (string) $args['url'] ) : '';
	if ( '' === $url ) { $url = home_url( '/' ); }
	$home = home_url();
	$site = site_url();
	if ( 0 !== strpos( $url, $home ) && 0 !== strpos( $url, $site ) ) {
		return new WP_Error( 'cb_render_scope', 'Only same-site URLs are allowed.' );
	}
	$selector = isset( $args['selector'] ) ? trim( (string) $args['selector'] ) : '';
	$max      = isset( $args['max_length'] ) ? (int) $args['max_length'] : 0;
	if ( $max <= 0 ) { $max = 60000; }
	$offset = isset( $args['offset'] ) ? max( 0, (int) $args['offset'] ) : 0;
	$fetch = add_query_arg( 'cb_r', time(), $url );
	$resp  = wp_remote_get( $fetch, array(
		'timeout'     => 30,
		'sslverify'   => false,
		'redirection' => 3,
		'headers'     => array( 'User-Agent' => 'WPAgentraRender/1.0', 'Cache-Control' => 'no-cache' ),
	) );
	if ( is_wp_error( $resp ) ) {
		return new WP_Error( 'cb_render_fetch', $resp->get_error_message() );
	}
	$code = (int) wp_remote_retrieve_response_code( $resp );
	$html = (string) wp_remote_retrieve_body( $resp );
	if ( '' !== $selector ) {
		$html = cb_render_extract( $html, $selector );
	}
	$total = strlen( $html );
	$html  = substr( $html, $offset, $max );
	return array( 'status' => $code, 'total_length' => $total, 'html' => $html );
}

function cb_render_extract( $html, $sel ) {
	if ( ! class_exists( 'DOMDocument' ) ) { return $html; }
	libxml_use_internal_errors( true );
	$doc = new DOMDocument();
	$doc->loadHTML( '<?xml encoding="utf-8" ?>' . $html );
	libxml_clear_errors();
	$xp = new DOMXPath( $doc );
	if ( 0 === strpos( $sel, '.' ) ) {
		$c = substr( $sel, 1 );
		$q = "//*[contains(concat(' ', normalize-space(@class), ' '), ' " . $c . " ')]";
	} elseif ( 0 === strpos( $sel, '#' ) ) {
		$q = "//*[@id='" . substr( $sel, 1 ) . "']";
	} else {
		$q = '//' . preg_replace( '/[^a-zA-Z0-9]/', '', $sel );
	}
	$nodes = $xp->query( $q );
	if ( ! $nodes || 0 === $nodes->length ) {
		return "[selector '" . $sel . "' matched nothing - full page follows]\n" . $html;
	}
	$out = '';
	foreach ( $nodes as $n ) {
		$out .= $doc->saveHTML( $n ) . "\n";
	}
	return $out;
}

function cb_op_screenshot( $args ) {
	$url = isset( $args['url'] ) ? esc_url_raw( (string) $args['url'] ) : '';
	if ( '' === $url ) { $url = home_url( '/' ); }
	$w = isset( $args['width'] ) ? (int) $args['width'] : 0;
	if ( $w <= 0 ) { $w = 1200; }
	$h    = isset( $args['height'] ) ? (int) $args['height'] : 0;
	$shot = 'https://s.wordpress.com/mshots/v1/' . rawurlencode( $url ) . '?w=' . $w . ( $h > 0 ? '&h=' . $h : '' );
	$png  = '';
	for ( $i = 0; $i < 4; $i++ ) {
		$r = wp_remote_get( $shot, array( 'timeout' => 18, 'sslverify' => false ) );
		if ( ! is_wp_error( $r ) ) {
			$body = (string) wp_remote_retrieve_body( $r );
			$ct   = (string) wp_remote_retrieve_header( $r, 'content-type' );
			if ( false !== strpos( $ct, 'image' ) && strlen( $body ) > 25000 ) {
				$png = $body;
				break;
			}
		}
		sleep( 3 );
	}
	if ( '' === $png ) {
		return array( 'ready' => false, 'screenshot_url' => $shot, 'note' => 'Still generating; call again in a few seconds or open the URL.' );
	}
	$out = array( 'ready' => true, 'mime' => 'image/png', 'bytes' => strlen( $png ), 'width' => $w, 'screenshot_url' => $shot );
	$inline = isset( $args['inline'] ) ? $args['inline'] : false;
	if ( true === $inline || 'true' === $inline || '1' === (string) $inline ) {
		$out['base64'] = base64_encode( $png );
	}
	return $out;
}

/** Fetch a same-site URL server-side and judge whether it loaded healthy. */
function cb_conflict_health( $url, $expect, $forbid ) {
	$fetch = add_query_arg( 'cb_cs', time() . '-' . wp_rand( 100, 999 ), $url );
	$resp  = wp_remote_get( $fetch, array(
		'timeout'     => 25,
		'sslverify'   => false,
		'redirection' => 3,
		'headers'     => array( 'User-Agent' => 'WPAgentraConflictScan/1.0', 'Cache-Control' => 'no-cache' ),
	) );
	if ( is_wp_error( $resp ) ) {
		return array( 'healthy' => false, 'code' => 0, 'reason' => 'fetch_error: ' . $resp->get_error_message(), 'len' => 0 );
	}
	$code = (int) wp_remote_retrieve_response_code( $resp );
	$body = (string) wp_remote_retrieve_body( $resp );
	$len  = strlen( $body );
	$sigs = array( 'There has been a critical error', 'critical error on this website', 'Fatal error', 'Parse error', 'Uncaught Error', 'Uncaught Exception', 'Notice: Undefined' );
	if ( '' !== $forbid ) { $sigs[] = $forbid; }
	$hit = '';
	foreach ( $sigs as $s ) {
		if ( '' !== $s && false !== stripos( $body, $s ) ) { $hit = $s; break; }
	}
	$healthy = true;
	$reason  = 'ok';
	if ( $code >= 500 ) {
		$healthy = false;
		$reason  = 'http_' . $code;
	} elseif ( '' !== $hit ) {
		$healthy = false;
		$reason  = 'error_signature: ' . $hit;
	} elseif ( $len < 200 ) {
		$healthy = false;
		$reason  = 'blank_page (' . $len . ' bytes)';
	} elseif ( '' !== $expect && false === stripos( $body, $expect ) ) {
		$healthy = false;
		$reason  = 'missing_expected_content';
	}
	return array( 'healthy' => $healthy, 'code' => $code, 'reason' => $reason, 'len' => $len );
}

/* -----------------------------------------------------------------
 * Conflict hunt: bisection, and the theme.
 *
 * The one-at-a-time scan below works, but costs one deactivate/reactivate cycle
 * per plugin. On a forty-plugin site that is forty rounds of flipping things on
 * a LIVE site — forty windows in which a visitor hits it mid-flip.
 *
 * Binary search finds the same culprit in about six. Disable half, test, keep
 * whichever half still breaks. That is a difference in exposure, not just speed.
 *
 * Themes are checked too, and first, because a broken page is at least as often
 * the theme — and the existing scan never looked, so a theme fault would
 * exhaust every plugin and confidently report "no culprit found".
 * -------------------------------------------------------------- */

/** Narrow a set of plugins to the one that breaks the page. */
function cb_conflict_bisect( $url, $expect, $forbid, $candidates, $original, $self ) {
	$rounds     = array();
	$suspect    = array_values( array_diff( $candidates, array( $self ) ) );
	$known_good = array();

	while ( count( $suspect ) > 1 ) {
		$half  = (int) ceil( count( $suspect ) / 2 );
		$testA = array_slice( $suspect, 0, $half );
		$testB = array_slice( $suspect, $half );

		// Everything except group A stays ON, so a conflict BETWEEN two plugins
		// still reproduces instead of being masked by switching the site off.
		$keep = array_values( array_unique( array_merge( $known_good, $testB, array( $self ) ) ) );
		update_option( 'active_plugins', $keep );
		$health = cb_conflict_health( $url, $expect, $forbid );

		$rounds[] = array(
			'disabled' => array_values( $testA ),
			'healthy'  => ! empty( $health['healthy'] ),
			'status'   => isset( $health['status'] ) ? $health['status'] : null,
		);

		if ( ! empty( $health['healthy'] ) ) {
			$suspect = $testA;                                    // culprit is inside A
		} else {
			$known_good = array_merge( $known_good, $testA );      // A is innocent
			$suspect    = $testB;
		}
	}

	update_option( 'active_plugins', $original );
	return array(
		'culprit' => $suspect ? reset( $suspect ) : null,
		'rounds'  => $rounds,
		'tested'  => count( $rounds ),
	);
}

/** Is the theme responsible? One round, so it goes before the plugin hunt. */
function cb_conflict_check_theme( $url, $expect, $forbid ) {
	$current  = get_stylesheet();
	$fallback = '';
	foreach ( array( 'twentytwentyfive', 'twentytwentyfour', 'twentytwentythree', 'twentytwentytwo' ) as $slug ) {
		if ( wp_get_theme( $slug )->exists() ) {
			$fallback = $slug;
			break;
		}
	}
	if ( '' === $fallback || $fallback === $current ) {
		return array( 'tested' => false, 'current' => $current,
			'reason' => 'no bundled default theme available to compare against' );
	}

	switch_theme( $fallback );
	$health = cb_conflict_health( $url, $expect, $forbid );
	switch_theme( $current ); // back, whatever the outcome

	return array(
		'tested'   => true,
		'current'  => $current,
		'compared' => $fallback,
		'is_cause' => ! empty( $health['healthy'] ), // healthy on default = the theme
		'status'   => isset( $health['status'] ) ? $health['status'] : null,
	);
}

/**
 * The whole hunt: baseline, theme, then plugins by bisection.
 *
 * Restores every original setting on the way out, including when a step throws.
 * Leaving a live site with half its plugins off is a worse outcome than never
 * having diagnosed it at all.
 */
function cb_op_conflict_hunt( $args ) {
	cb_become_admin();
	cb_load_plugin_fns();
	@set_time_limit( 0 );

	$url = isset( $args['url'] ) ? esc_url_raw( (string) $args['url'] ) : '';
	if ( '' === $url ) {
		return new WP_Error( 'cb_no_url', 'url is required (a same-site page to test).' );
	}
	if ( 0 !== strpos( $url, home_url() ) && 0 !== strpos( $url, site_url() ) ) {
		return new WP_Error( 'cb_scope', 'Only same-site URLs are allowed.' );
	}

	$expect         = isset( $args['expect'] ) ? (string) $args['expect'] : '';
	$forbid         = isset( $args['forbid'] ) ? (string) $args['forbid'] : '';
	$self           = plugin_basename( CB_PLUGIN_FILE );
	$original       = (array) get_option( 'active_plugins', array() );
	$original_theme = get_stylesheet();

	$baseline = cb_conflict_health( $url, $expect, $forbid );
	if ( ! empty( $baseline['healthy'] ) ) {
		return array(
			'url' => $url, 'baseline' => $baseline, 'restored' => true,
			'verdict' => __( 'The page is healthy right now — there is nothing to find.', 'wp-claude-bridge' ),
		);
	}

	$result = array( 'url' => $url, 'baseline' => $baseline );

	try {
		$theme           = cb_conflict_check_theme( $url, $expect, $forbid );
		$result['theme'] = $theme;

		if ( ! empty( $theme['is_cause'] ) ) {
			$result['culprit'] = array( 'kind' => 'theme', 'name' => $theme['current'] );
			$result['verdict'] = sprintf( /* translators: %s: theme stylesheet (folder name). */ __( 'The theme “%s” is the cause — the page was healthy with the default theme.', 'wp-claude-bridge' ), $theme['current'] );
		} else {
			$candidates = array_values( array_diff( $original, array( $self ) ) );
			if ( ! $candidates ) {
				$result['verdict'] = __( 'There was no active plugin to check, and the theme is not the cause.', 'wp-claude-bridge' );
			} else {
				$bisect           = cb_conflict_bisect( $url, $expect, $forbid, $candidates, $original, $self );
				$result['bisect'] = $bisect;
				if ( $bisect['culprit'] ) {
					$result['culprit'] = array( 'kind' => 'plugin', 'name' => $bisect['culprit'] );
					$result['verdict'] = sprintf(
						/* translators: 1: plugin file, 2: number of bisection steps taken, 3: number of active plugins (one-by-one toggles avoided). */
						__( 'The plugin “%1$s” is the cause. Found in %2$d steps instead of switching plugins off and on %3$d times.', 'wp-claude-bridge' ),
						$bisect['culprit'], $bisect['tested'], count( $candidates )
					);
				} else {
					$result['verdict'] = __( 'Switching plugins off did not fix the page — the problem is probably in core, the host or the database.', 'wp-claude-bridge' );
				}
			}
		}
	} catch ( Throwable $e ) {
		$result['error'] = $e->getMessage();
	}

	// Unconditional restore. Whatever happened above, the site goes back.
	update_option( 'active_plugins', $original );
	if ( get_stylesheet() !== $original_theme ) {
		switch_theme( $original_theme );
	}

	// Read it back rather than assume. This ran on someone's live site and
	// switched their plugins off; "we put it back" is the one claim here that
	// must not be a guess. A failed write — a filter pinning active_plugins, a
	// theme that refuses to activate — has to reach the operator as a warning,
	// not be papered over by a hardcoded true.
	$now_plugins = (array) get_option( 'active_plugins', array() );
	sort( $now_plugins );
	$want_plugins = $original;
	sort( $want_plugins );
	$plugins_back = ( $now_plugins === $want_plugins );
	$theme_back   = ( get_stylesheet() === $original_theme );

	$result['restored'] = ( $plugins_back && $theme_back );
	if ( ! $result['restored'] ) {
		$result['restore_error'] = ! $plugins_back
			/* translators: %s: comma-separated list of plugin files that are not active again. */
			? sprintf( __( 'The active plugins do not match the original state: %s', 'wp-claude-bridge' ), implode( ', ', array_values( array_diff( $want_plugins, $now_plugins ) ) ) )
			/* translators: 1: theme that is active now, 2: theme that should have been restored. */
			: sprintf( __( 'The theme stayed on “%1$s”, not “%2$s”.', 'wp-claude-bridge' ), get_stylesheet(), $original_theme );
	}
	$result['final_health'] = cb_conflict_health( $url, $expect, $forbid );

	return $result;
}

/* -----------------------------------------------------------------
 * JOBS — nothing heavy runs inside a request.
 *
 * Every expensive operation here used to run synchronously: a database dump, an
 * md5 of four thousand core files, a walk of sixty thousand files in
 * wp-content, a conflict hunt that flips plugins and makes HTTP calls. On a
 * shared host with two or four PHP workers, one of those ties up a worker for
 * minutes — which is the customer's site getting slow because we are looking at
 * it. A monitoring tool that degrades the thing it monitors is not acceptable.
 *
 * So work is queued and run in the background:
 *
 *   start  → record the job, spawn a non-blocking loopback request, return an id
 *   run    → process in chunks against a time budget, save progress, reschedule
 *   status → poll; the panel shows progress instead of hanging on a request
 *
 * The chunking matters as much as the backgrounding. A background task that
 * still tries to do everything in one PHP execution just moves the timeout
 * somewhere less visible; these save state and pick up where they left off, so
 * a 30-second max_execution_time is survivable rather than fatal.
 *
 * wp-cron alone is not enough: it only fires when someone visits, so on a quiet
 * site a job would sit for hours. The loopback starts it immediately and cron
 * is the safety net that resumes anything interrupted.
 * -------------------------------------------------------------- */

if ( ! defined( 'CB_JOBS_OPTION' ) ) {
	define( 'CB_JOBS_OPTION', 'cb_jobs' );
	// Leave headroom under max_execution_time so a chunk always gets to save
	// its progress rather than being killed mid-write.
	define( 'CB_JOB_BUDGET', 15 );
	define( 'CB_JOB_KEEP', 20 );
}

function cb_jobs_all() {
	$j = get_option( CB_JOBS_OPTION );
	return is_array( $j ) ? $j : array();
}

function cb_jobs_save( $jobs ) {
	// Newest first, trimmed — an unbounded option row is loaded on every
	// request once it autoloads, which is its own performance problem.
	uasort( $jobs, function ( $a, $b ) { return $b['created_at'] <=> $a['created_at']; } );
	update_option( CB_JOBS_OPTION, array_slice( $jobs, 0, CB_JOB_KEEP, true ), false );
}

function cb_job_get( $id ) {
	$jobs = cb_jobs_all();
	return isset( $jobs[ $id ] ) ? $jobs[ $id ] : null;
}

function cb_job_put( $id, $patch ) {
	$jobs = cb_jobs_all();
	$job  = isset( $jobs[ $id ] ) ? $jobs[ $id ] : array();
	$jobs[ $id ] = array_merge( $job, $patch, array( 'updated_at' => time() ) );
	cb_jobs_save( $jobs );
	return $jobs[ $id ];
}

/** Queue a job and kick it off without making the caller wait. */
function cb_job_start( $type, $args = array() ) {
	if ( ! in_array( $type, array_keys( cb_job_types() ), true ) ) {
		return new WP_Error( 'cb_job_type', 'unknown job type: ' . $type );
	}
	$id = 'job_' . wp_generate_password( 12, false, false );
	cb_job_put( $id, array(
		'id'         => $id,
		'type'       => $type,
		'args'       => $args,
		'state'      => 'queued',
		'progress'   => 0,
		'message'    => __( 'Queued', 'wp-claude-bridge' ),
		'cursor'     => null,
		'result'     => null,
		'created_at' => time(),
	) );
	cb_job_spawn( $id );
	return cb_job_get( $id );
}

/**
 * Start the runner without blocking.
 *
 * A loopback POST with blocking=false returns as soon as the request is
 * written, so the caller is not waiting on the work. Cron is scheduled too, as
 * the safety net for hosts that refuse loopback connections — which is common
 * enough that relying on loopback alone would leave those sites silently stuck.
 */
function cb_job_spawn( $id ) {
	$url = add_query_arg(
		array( 'action' => 'cb_run_job', 'job' => $id, 'key' => cb_job_key( $id ) ),
		admin_url( 'admin-ajax.php' )
	);
	wp_remote_post( $url, array(
		'timeout'   => 0.01,
		'blocking'  => false,
		'sslverify' => false,
	) );
	if ( ! wp_next_scheduled( 'cb_job_cron', array( $id ) ) ) {
		wp_schedule_single_event( time() + 60, 'cb_job_cron', array( $id ) );
	}
}

/** A per-job token, so the public runner endpoint cannot be driven by anyone. */
function cb_job_key( $id ) {
	return substr( hash_hmac( 'sha256', $id, wp_salt( 'auth' ) ), 0, 24 );
}

add_action( 'cb_job_cron', 'cb_job_run' );
add_action( 'wp_ajax_nopriv_cb_run_job', 'cb_job_ajax' );
add_action( 'wp_ajax_cb_run_job', 'cb_job_ajax' );
function cb_job_ajax() {
	$id  = isset( $_GET['job'] ) ? sanitize_text_field( wp_unslash( $_GET['job'] ) ) : '';
	$key = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
	if ( ! $id || ! hash_equals( cb_job_key( $id ), $key ) ) {
		wp_die( '', '', array( 'response' => 403 ) );
	}
	// Close the connection first: the caller of a loopback should never wait,
	// and some hosts keep the socket open until the handler returns.
	if ( function_exists( 'fastcgi_finish_request' ) ) {
		echo 'ok';
		fastcgi_finish_request();
	}
	cb_job_run( $id );
	wp_die( '', '', array( 'response' => 200 ) );
}

/**
 * Run one chunk of a job, then reschedule if there is more.
 *
 * Deliberately does NOT loop until done. Each pass gets a time budget and saves
 * its cursor; anything left resumes in a fresh request with a fresh execution
 * limit. That is what makes this survive a 30-second cap instead of dying at
 * 29 seconds with nothing written.
 */
function cb_job_run( $id ) {
	$job = cb_job_get( $id );
	if ( ! $job || in_array( $job['state'], array( 'done', 'failed' ), true ) ) {
		return;
	}
	// One runner at a time. Two loopbacks arriving together would otherwise
	// both process the same chunk and double the load we are trying to avoid.
	$lock = 'cb_job_lock_' . $id;
	if ( get_transient( $lock ) ) {
		return;
	}
	set_transient( $lock, 1, 120 );

	cb_job_put( $id, array( 'state' => 'running' ) );
	$types = cb_job_types();
	$fn    = $types[ $job['type'] ];

	try {
		$out = call_user_func( $fn, $job );
		if ( ! empty( $out['done'] ) ) {
			cb_job_put( $id, array(
				'state'    => 'done',
				'progress' => 100,
				'message'  => isset( $out['message'] ) ? $out['message'] : __( 'Done', 'wp-claude-bridge' ),
				'result'   => isset( $out['result'] ) ? $out['result'] : null,
			) );
		} else {
			cb_job_put( $id, array(
				'progress' => isset( $out['progress'] ) ? (int) $out['progress'] : $job['progress'],
				'message'  => isset( $out['message'] ) ? $out['message'] : $job['message'],
				'cursor'   => isset( $out['cursor'] ) ? $out['cursor'] : $job['cursor'],
				'result'   => isset( $out['result'] ) ? $out['result'] : $job['result'],
			) );
			delete_transient( $lock );
			cb_job_spawn( $id ); // pick up the next chunk in a fresh request
			return;
		}
	} catch ( Throwable $e ) {
		cb_job_put( $id, array( 'state' => 'failed', 'message' => $e->getMessage() ) );
	}
	delete_transient( $lock );
}

/** Has this chunk used its share of the request? */
function cb_job_over_budget( $started ) {
	return ( microtime( true ) - $started ) > CB_JOB_BUDGET;
}

/** Job type → handler. Each returns done/progress/cursor and never loops forever. */
function cb_job_types() {
	return array(
		'backup'          => 'cb_job_backup',
		'core_integrity'  => 'cb_job_integrity',
		'security_scan'   => 'cb_job_scan',
		'conflict_hunt'   => 'cb_job_conflict',
		'backup_restore'  => 'cb_job_backup_restore',
		'update_apply'    => 'cb_job_update_apply',
		'perf'            => 'cb_job_perf',
	);
}

/** Backup: one pass, but off the request path so nobody waits on the dump. */
function cb_job_backup( $job ) {
	$out = cb_backup_run( is_array( $job['args'] ) ? $job['args'] : array() );
	return array( 'done' => true, 'result' => $out,
		'message' => ! empty( $out['ok'] ) ? __( 'Backup created', 'wp-claude-bridge' ) : __( 'Backup failed', 'wp-claude-bridge' ) );
}

/* -----------------------------------------------------------------
 * PERFORMANCE — measuring what makes a page slow, per page.
 *
 * The premise is the same one the rest of this plugin runs on: do not guess.
 * "Your site is slow, install a cache plugin" is advice anyone can give
 * without looking. What a page actually spends its time on — which plugin
 * fired 340 queries, which option table row is 4MB and loaded on every single
 * request, which query runs eleven times identically — is knowable, and the
 * fix follows from it.
 *
 * Two things are measured separately because they fail differently:
 *
 *   site-wide  — autoloaded options, object cache, cron backlog, table sizes.
 *                Cheap, safe to read any time, and the source of the most
 *                common real problem on a WordPress site.
 *   per-page   — the query log for one URL, with each query attributed to the
 *                plugin or theme that issued it.
 *
 * Profiling genuinely slows the request being profiled: SAVEQUERIES makes wpdb
 * store a backtrace for every query. So it is opt-in, aimed at one URL, armed
 * for a single request by a one-shot token, and disarmed the moment that
 * request finishes. It is never left on.
 * -------------------------------------------------------------- */

/**
 * Site-wide readings. Read-only and cheap enough to run whenever.
 *
 * Autoloaded options first, because it is the most under-diagnosed slowdown in
 * WordPress: every one of these rows is fetched and unserialised on every
 * request, including admin-ajax and REST calls. A plugin that stores a cache
 * in an autoloaded option — and many do — quietly taxes every page on the site
 * forever, including after the plugin is deleted, because uninstall routines
 * rarely clean up.
 */
function cb_perf_site() {
	global $wpdb;
	$out = array();

	$autoload = $wpdb->get_results(
		"SELECT option_name, LENGTH(option_value) AS bytes
		   FROM {$wpdb->options}
		  WHERE autoload IN ('yes','on','auto','auto-on')
		  ORDER BY bytes DESC
		  LIMIT 25",
		ARRAY_A
	);
	$total = (int) $wpdb->get_var(
		"SELECT SUM(LENGTH(option_value)) FROM {$wpdb->options} WHERE autoload IN ('yes','on','auto','auto-on')"
	);
	$count = (int) $wpdb->get_var(
		"SELECT COUNT(*) FROM {$wpdb->options} WHERE autoload IN ('yes','on','auto','auto-on')"
	);

	$out['autoload'] = array(
		'bytes'   => $total,
		'count'   => $count,
		// WordPress core itself warns above 800KB in Site Health. Past ~1MB the
		// unserialise cost alone is measurable on every request.
		'verdict' => $total > 1048576 ? 'bad' : ( $total > 512000 ? 'warn' : 'ok' ),
		'largest' => array_map( function ( $r ) {
			return array(
				'name'  => $r['option_name'],
				'bytes' => (int) $r['bytes'],
				// Naming the owner is what turns a number into an action. An
				// orphan — a big autoloaded row whose plugin is long gone — is
				// the single safest performance win on most sites.
				'owner' => cb_perf_guess_owner( $r['option_name'] ),
			);
		}, (array) $autoload ),
	);

	// Transients that expired but were never collected. On a site without an
	// external object cache these live in the options table forever.
	$out['transients'] = array(
		'total'   => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_%'" ),
		'expired' => (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->options} o
			  WHERE o.option_name LIKE '\_transient\_timeout\_%'
			    AND o.option_value < UNIX_TIMESTAMP()"
		),
	);

	$out['object_cache'] = array(
		'external' => (bool) wp_using_ext_object_cache(),
		'dropin'   => file_exists( WP_CONTENT_DIR . '/object-cache.php' ),
	);

	// A cron backlog means scheduled work is not running — and on a site with
	// no real cron, that work fires on visitors' page loads instead.
	$crons = _get_cron_array();
	$overdue = 0;
	$now = time();
	if ( is_array( $crons ) ) {
		foreach ( $crons as $ts => $hooks ) {
			if ( $ts < $now - 3600 ) {
				$overdue += is_array( $hooks ) ? count( $hooks ) : 0;
			}
		}
	}
	$out['cron'] = array(
		'overdue'  => $overdue,
		'disabled' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
	);

	// Post revisions and spam are the two tables that grow without limit and
	// are never queried by visitors.
	$out['bloat'] = array(
		'revisions'   => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'revision'" ),
		'spam'        => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_approved = 'spam'" ),
		'trash_posts' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'trash'" ),
		'orphan_meta' => (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->postmeta} pm
			  LEFT JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			  WHERE p.ID IS NULL"
		),
	);

	$out['php'] = array(
		'version'       => PHP_VERSION,
		'memory_limit'  => ini_get( 'memory_limit' ),
		'opcache'       => function_exists( 'opcache_get_status' ) && @opcache_get_status( false ) !== false,
	);

	$out['plugins_active'] = count( (array) get_option( 'active_plugins', array() ) );

	return $out;
}

/**
 * Whose option is this?
 *
 * Prefix matching against installed plugin and theme slugs. Deliberately
 * conservative: a wrong owner sends someone to delete a working plugin's data,
 * so anything unrecognised is reported as unknown rather than guessed at.
 */
function cb_perf_guess_owner( $option_name ) {
	static $slugs = null;
	if ( null === $slugs ) {
		$slugs = array();
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		foreach ( array_keys( get_plugins() ) as $file ) {
			$dir = strpos( $file, '/' ) !== false ? dirname( $file ) : basename( $file, '.php' );
			$slugs[ str_replace( '-', '_', $dir ) ] = $dir;
			$slugs[ $dir ] = $dir;
		}
		foreach ( array_keys( wp_get_themes() ) as $theme ) {
			$slugs[ str_replace( '-', '_', $theme ) ] = $theme;
			$slugs[ $theme ] = $theme;
		}
	}
	$name = ltrim( (string) $option_name, '_' );
	foreach ( $slugs as $key => $slug ) {
		if ( strlen( $key ) >= 4 && 0 === stripos( $name, $key ) ) {
			return $slug;
		}
	}
	// Core's own big ones, named so they are not mistaken for orphans.
	foreach ( array( 'rewrite_rules', 'cron', 'active_plugins', 'wp_user_roles', 'uninstall_plugins' ) as $core ) {
		if ( 0 === stripos( $name, $core ) ) {
			return 'wordpress';
		}
	}
	return null;
}

/* --- Per-page profiling ------------------------------------------------- */

/**
 * Arm the profiler for exactly one request.
 *
 * A one-shot token in a transient, not a setting. If the profiled request
 * never arrives — a firewall blocks the loopback, the URL 404s — the token
 * expires on its own and nothing is left switched on. There is no state that
 * can be forgotten in the on position.
 */
function cb_perf_arm() {
	$token = wp_generate_password( 20, false, false );
	set_transient( 'cb_perf_arm_' . $token, 1, 300 );
	return $token;
}

/**
 * Turn on query logging if this request is the armed one.
 *
 * Runs on plugins_loaded. SAVEQUERIES is read by wpdb per query rather than
 * once at boot, so setting it here captures everything from this point on —
 * which is every plugin, the theme, and the main query. A handful of very
 * early core queries are missed; the report says so rather than pretending
 * the count is complete.
 */
function cb_perf_maybe_start() {
	if ( empty( $_GET['cb_perf'] ) ) {
		return;
	}
	// Stripped to alphanumerics and used only as a transient key. No nonce:
	// this is a one-shot link the plugin itself generated.
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- self-issued token, key lookup only.
	$token = preg_replace( '/[^A-Za-z0-9]/', '', (string) wp_unslash( $_GET['cb_perf'] ) );
	if ( ! $token || ! get_transient( 'cb_perf_arm_' . $token ) ) {
		return;
	}
	// One shot. Even if this exact URL is fetched again by a crawler that
	// picked the link up, profiling does not happen twice.
	delete_transient( 'cb_perf_arm_' . $token );

	if ( ! defined( 'SAVEQUERIES' ) ) {
		define( 'SAVEQUERIES', true );
	}
	$GLOBALS['cb_perf_token'] = $token;
	$GLOBALS['cb_perf_start'] = microtime( true );
	add_action( 'shutdown', 'cb_perf_capture', PHP_INT_MAX );
}
add_action( 'plugins_loaded', 'cb_perf_maybe_start', 1 );

/**
 * At the end of the profiled request, summarise and store.
 *
 * Stores a summary, never the raw log: a query log on a busy page is megabytes
 * and can contain user data in WHERE clauses. What is kept is shapes and
 * totals — enough to act on, small enough to hand back over the API.
 */
function cb_perf_capture() {
	global $wpdb;
	$token = isset( $GLOBALS['cb_perf_token'] ) ? $GLOBALS['cb_perf_token'] : '';
	if ( ! $token || empty( $wpdb->queries ) ) {
		return;
	}

	$by_source = array();
	$shapes    = array();
	$slow      = array();
	$total_ms  = 0.0;

	foreach ( $wpdb->queries as $q ) {
		$sql   = isset( $q[0] ) ? (string) $q[0] : '';
		$ms    = isset( $q[1] ) ? (float) $q[1] * 1000 : 0.0;
		$stack = isset( $q[2] ) ? (string) $q[2] : '';
		$total_ms += $ms;

		$src = cb_perf_attribute( $stack );
		if ( ! isset( $by_source[ $src ] ) ) {
			$by_source[ $src ] = array( 'source' => $src, 'queries' => 0, 'ms' => 0.0 );
		}
		$by_source[ $src ]['queries']++;
		$by_source[ $src ]['ms'] += $ms;

		// Normalise so the same query with different ids collapses together —
		// that is how N+1 patterns become visible instead of looking like 340
		// unrelated queries.
		$shape = cb_perf_shape( $sql );
		if ( ! isset( $shapes[ $shape ] ) ) {
			$shapes[ $shape ] = array( 'shape' => $shape, 'count' => 0, 'ms' => 0.0, 'source' => $src );
		}
		$shapes[ $shape ]['count']++;
		$shapes[ $shape ]['ms'] += $ms;

		if ( $ms >= 50 ) {
			$slow[] = array( 'ms' => round( $ms, 1 ), 'source' => $src, 'sql' => substr( $sql, 0, 240 ) );
		}
	}

	usort( $by_source, function ( $a, $b ) { return $b['ms'] <=> $a['ms']; } );
	uasort( $shapes, function ( $a, $b ) { return $b['count'] <=> $a['count']; } );
	usort( $slow, function ( $a, $b ) { return $b['ms'] <=> $a['ms']; } );

	$repeated = array_values( array_filter( array_slice( array_values( $shapes ), 0, 40 ), function ( $s ) {
		return $s['count'] >= 5;
	} ) );

	$result = array(
		'url'          => home_url( add_query_arg( array() ) ),
		'queries'      => count( $wpdb->queries ),
		'query_ms'     => round( $total_ms, 1 ),
		'generated_ms' => round( ( microtime( true ) - $GLOBALS['cb_perf_start'] ) * 1000, 1 ),
		'peak_memory'  => size_format( memory_get_peak_usage( true ) ),
		'by_source'    => array_map( function ( $s ) {
			$s['ms'] = round( $s['ms'], 1 );
			return $s;
		}, array_slice( $by_source, 0, 12 ) ),
		'repeated'     => array_map( function ( $s ) {
			$s['ms'] = round( $s['ms'], 1 );
			return $s;
		}, array_slice( $repeated, 0, 10 ) ),
		'slow'         => array_slice( $slow, 0, 10 ),
		// Said plainly rather than left for someone to discover: the count is a
		// floor, not an exact total.
		'note'         => __( 'Counting starts when plugins load; a few early core queries are not included.', 'wp-claude-bridge' ),
	);

	set_transient( 'cb_perf_result_' . $token, $result, 900 );
}

/** Which plugin or theme issued this query, from its backtrace. */
function cb_perf_attribute( $stack ) {
	if ( preg_match( '#wp-content/plugins/([^/]+)/#', $stack, $m ) ) {
		return 'plugin: ' . $m[1];
	}
	if ( preg_match( '#wp-content/(?:themes|mu-plugins)/([^/]+)#', $stack, $m ) ) {
		return 'theme/mu: ' . $m[1];
	}
	// Everything that never left core. Not "fast" — just not attributable to
	// anything the owner installed.
	return 'wordpress core';
}

/** Collapse literals so identical query shapes group together. */
function cb_perf_shape( $sql ) {
	$s = preg_replace( '/\s+/', ' ', trim( (string) $sql ) );
	$s = preg_replace( "/'[^']*'/", "'?'", $s );
	$s = preg_replace( '/\b\d+\b/', '?', $s );
	$s = preg_replace( '/IN \([^)]*\)/i', 'IN (?)', $s );
	return substr( $s, 0, 200 );
}

/**
 * Delete expired transients.
 *
 * The one performance fix here that is genuinely safe to automate: these rows
 * have already passed their own expiry, so nothing is relying on them and
 * anything that needs one will simply rebuild it. Deleted in bounded batches
 * so a site with half a million of them does not time out mid-delete.
 */
function cb_op_perf_clean_transients( $args = array() ) {
	global $wpdb;
	$limit = isset( $args['limit'] ) ? max( 100, min( 20000, (int) $args['limit'] ) ) : 5000;

	$names = $wpdb->get_col( $wpdb->prepare(
		"SELECT option_name FROM {$wpdb->options}
		  WHERE option_name LIKE %s
		    AND option_value < UNIX_TIMESTAMP()
		  LIMIT %d",
		$wpdb->esc_like( '_transient_timeout_' ) . '%',
		$limit
	) );

	$deleted = 0;
	foreach ( (array) $names as $timeout_name ) {
		// delete_transient rather than a DELETE, so object-cache backends and
		// any hooks on the option see it happen.
		$key = substr( $timeout_name, strlen( '_transient_timeout_' ) );
		if ( delete_transient( $key ) ) {
			$deleted++;
		} else {
			// Orphaned timeout with no value row. Remove it directly.
			delete_option( $timeout_name );
			$deleted++;
		}
	}

	$left = (int) $wpdb->get_var(
		"SELECT COUNT(*) FROM {$wpdb->options}
		  WHERE option_name LIKE '\_transient\_timeout\_%'
		    AND option_value < UNIX_TIMESTAMP()"
	);

	/* translators: %d: number of expired transients deleted. */
	$message = sprintf( _n( '%d expired transient deleted.', '%d expired transients deleted.', $deleted, 'wp-claude-bridge' ), $deleted );
	if ( $left ) {
		/* translators: %d: number of expired transients still left. */
		$message .= ' ' . sprintf( _n( '%d remains — run it again.', '%d remain — run it again.', $left, 'wp-claude-bridge' ), $left );
	}

	return array(
		'ok'        => true,
		'deleted'   => $deleted,
		'remaining' => $left,
		'message'   => $message,
	);
}

/**
 * The job: read the site, then profile one page.
 *
 * Two passes so neither is rushed — the site-wide read is one pass, the page
 * fetch is another, and the fetch is a plain loopback request that waits for
 * the profiled page to store its own summary.
 */
function cb_job_perf( $job ) {
	$args  = is_array( $job['args'] ) ? $job['args'] : array();
	$state = is_array( $job['cursor'] ) ? $job['cursor'] : array();

	if ( empty( $state['site'] ) ) {
		$state['site'] = cb_perf_site();
		return array( 'cursor' => $state, 'progress' => 40, 'message' => __( 'Site-wide check done', 'wp-claude-bridge' ) );
	}

	$url = isset( $args['url'] ) && $args['url'] ? esc_url_raw( (string) $args['url'] ) : home_url( '/' );
	$token = cb_perf_arm();
	$fetch = add_query_arg( 'cb_perf', $token, $url );

	$resp = wp_remote_get( $fetch, array(
		'timeout'     => 45,
		'sslverify'   => false,
		'redirection' => 3,
		'headers'     => array( 'User-Agent' => 'WPAgentraPerf/1.0', 'Cache-Control' => 'no-cache' ),
	) );

	$page = get_transient( 'cb_perf_result_' . $token );
	delete_transient( 'cb_perf_result_' . $token );
	delete_transient( 'cb_perf_arm_' . $token );

	$result = array( 'site' => $state['site'], 'url' => $url );

	if ( is_wp_error( $resp ) ) {
		$result['page_error'] = sprintf( /* translators: %s: error message. */ __( 'The page did not load: %s', 'wp-claude-bridge' ), $resp->get_error_message() );
	} elseif ( ! $page ) {
		// A cache plugin serving a static file never reaches PHP, so no queries
		// run. That is not a failure — it is the answer.
		$result['page_error'] = __( 'No page report was recorded. This usually means the page was served from cache and never reached PHP — which is good news in itself.', 'wp-claude-bridge' );
		$result['http_code']  = (int) wp_remote_retrieve_response_code( $resp );
	} else {
		$result['page'] = $page;
	}

	return array( 'done' => true, 'message' => __( 'Speed check done', 'wp-claude-bridge' ), 'result' => $result );
}

/**
 * Apply pending updates, one item per pass.
 *
 * One at a time on purpose. Updating six plugins in a single request is how a
 * site ends up half-updated when the third one fatals: WordPress leaves the
 * upgrade folder behind and the remaining five never run. One per pass means
 * a failure stops exactly one item and the rest still get their turn.
 *
 * A snapshot is taken first, once, before anything is touched — because the
 * honest answer to "what if this update breaks the site" is a database you can
 * put back, not a promise that it will not.
 */
/* -----------------------------------------------------------------
 * SAFE UPDATE PIPELINE
 *
 * "The update broke the site" is the oldest failure in WordPress, and a
 * database dump taken before it does not undo it: plugins and themes are
 * files, and the broken thing is a file. This pipeline makes the manual
 * update job transactional the way P0.4 asked for:
 *
 *   preflight  — disk space for snapshots, a database safety backup, and a
 *                health baseline measured BEFORE anything changes. A site
 *                whose REST was already broken must not be "rolled back"
 *                for staying exactly as broken as it was.
 *   waves      — one item per chunk. Before each upgrade the item's current
 *                files are zipped into the run directory.
 *   gate       — after each upgrade the same probes run again. Anything that
 *                worked at baseline and fails now rolls that item back from
 *                its snapshot, and the queue STOPS: after one bad wave the
 *                honest move is to stop, not to keep going.
 *   journal    — every run writes journal.json next to its snapshots and a
 *                summary into an option: old/new version, health verdicts,
 *                rollback outcome. "Updated" and "still works" are recorded
 *                as separate facts because they are.
 *
 * Core is deliberately NOT auto-rolled-back. A WordPress upgrade migrates
 * the database schema forward; putting old files over a migrated database
 * is how a half-broken site becomes a fully broken one. For core the gate
 * stops the queue and the journal says so in plain words — recovery is a
 * human decision with the safety backup in hand.
 * -------------------------------------------------------------- */

/** Run artifacts live under the protected backup dir: safe-updates/<run_id>/. */
function cb_safe_update_root() {
	$base = cb_backup_dir();
	if ( '' === $base ) {
		return '';
	}
	$dir = $base . '/safe-updates';
	if ( ! is_dir( $dir ) ) {
		wp_mkdir_p( $dir );
		cb_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" );
		cb_put_contents( $dir . '/index.php', "<?php // Silence is golden.\n" );
	}
	return is_dir( $dir ) ? $dir : '';
}

function cb_safe_update_run_dir( $run_id ) {
	$root = cb_safe_update_root();
	if ( '' === $root ) {
		return '';
	}
	$run_id = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $run_id );
	if ( '' === $run_id ) {
		return '';
	}
	$dir = $root . '/' . $run_id;
	if ( ! is_dir( $dir ) ) {
		wp_mkdir_p( $dir );
	}
	return $dir;
}

/** Current version of one queue item, or null when it cannot be read. */
function cb_update_item_version( $type, $name ) {
	if ( 'core' === $type ) {
		return get_bloginfo( 'version' );
	}
	if ( 'theme' === $type ) {
		if ( function_exists( 'wp_get_themes' ) ) {
			$themes = wp_get_themes();
			if ( isset( $themes[ $name ] ) ) {
				return $themes[ $name ]->get( 'Version' );
			}
			foreach ( $themes as $stylesheet => $t ) {
				if ( strtolower( $t->get( 'Name' ) ) === strtolower( $name ) ) {
					return $t->get( 'Version' );
				}
			}
		}
		return null;
	}
	if ( function_exists( 'get_plugins' ) ) {
		$all = get_plugins();
		if ( isset( $all[ $name ] ) ) {
			return isset( $all[ $name ]['Version'] ) ? $all[ $name ]['Version'] : null;
		}
		foreach ( $all as $file => $info ) {
			if ( strtolower( $info['Name'] ) === strtolower( $name ) || strpos( $file, $name . '/' ) === 0 ) {
				return isset( $info['Version'] ) ? $info['Version'] : null;
			}
		}
	}
	return null;
}

/**
 * Resolve a queue item to the path the snapshot and the rollback both touch.
 *
 * Matching mirrors the apply step (stylesheet / plugin file, then a name
 * match fallback), and the result is validated to sit inside WP_PLUGIN_DIR
 * or a theme root — a rollback deletes what this returns, so it may never
 * point anywhere else.
 *
 * @return array|array{dir:string,slug:string,single_file:bool}|WP_Error
 */
function cb_update_resolve_item( $type, $name ) {
	if ( 'core' === $type ) {
		return new WP_Error( 'cb_update', __( 'Core has no per-item files to snapshot.', 'wp-claude-bridge' ) );
	}
	if ( 'theme' === $type ) {
		$target = $name;
		if ( function_exists( 'wp_get_themes' ) ) {
			$themes = wp_get_themes();
			if ( ! isset( $themes[ $target ] ) ) {
				foreach ( $themes as $stylesheet => $t ) {
					if ( strtolower( $t->get( 'Name' ) ) === strtolower( $target ) ) {
						$target = $stylesheet;
						break;
					}
				}
			}
		}
		$root = function_exists( 'get_theme_root' ) ? get_theme_root( $target ) : WP_CONTENT_DIR . '/themes';
		$dir  = rtrim( $root, '/\\' ) . '/' . ltrim( $target, '/\\' );
		if ( ! is_dir( $dir ) ) {
			return new WP_Error( 'cb_update', sprintf( /* translators: %s: plugin or theme slug. */ __( 'Theme folder not found: %s', 'wp-claude-bridge' ), $target ) );
		}
		return array( 'dir' => $dir, 'slug' => basename( $dir ), 'single_file' => false );
	}

	$target = $name;
	if ( function_exists( 'get_plugins' ) ) {
		$all_plugins = get_plugins();
		if ( ! isset( $all_plugins[ $target ] ) ) {
			foreach ( $all_plugins as $file => $info ) {
				if ( strtolower( $info['Name'] ) === strtolower( $target ) || strpos( $file, $target . '/' ) === 0 ) {
					$target = $file;
					break;
				}
			}
		}
	}
	$target = str_replace( '\\', '/', $target );
	if ( false !== strpos( $target, '../' ) ) {
		return new WP_Error( 'cb_update', __( 'Invalid plugin name.', 'wp-claude-bridge' ) );
	}
	$parent = dirname( WP_PLUGIN_DIR . '/' . ltrim( $target, '/' ) );
	if ( $parent === rtrim( WP_PLUGIN_DIR, '/\\' ) ) {
		// A single-file plugin: the "folder" is one PHP file inside WP_PLUGIN_DIR.
		$file = WP_PLUGIN_DIR . '/' . ltrim( $target, '/' );
		if ( ! is_file( $file ) ) {
			return new WP_Error( 'cb_update', sprintf( /* translators: %s: plugin or theme slug. */ __( 'Plugin file not found: %s', 'wp-claude-bridge' ), $target ) );
		}
		return array( 'dir' => $file, 'slug' => basename( $file ), 'single_file' => true );
	}
	if ( ! is_dir( $parent ) ) {
		return new WP_Error( 'cb_update', sprintf( /* translators: %s: plugin or theme slug. */ __( 'Plugin folder not found: %s', 'wp-claude-bridge' ), $target ) );
	}
	return array( 'dir' => $parent, 'slug' => basename( $parent ), 'single_file' => false );
}

/** Zip one item's current files into the run directory. Returns the zip path or WP_Error. */
function cb_update_snapshot_item( $type, $name, $run_dir, $i ) {
	if ( '' === $run_dir || ! class_exists( 'ZipArchive' ) ) {
		return new WP_Error( 'cb_snapshot', __( 'ZipArchive or the run directory is not available.', 'wp-claude-bridge' ) );
	}
	$r = cb_update_resolve_item( $type, $name );
	if ( is_wp_error( $r ) ) {
		return $r;
	}
	$slug     = preg_replace( '/[^A-Za-z0-9_.-]/', '-', $r['slug'] );
	$zip_path = $run_dir . '/snap-' . (int) $i . '-' . ( 'theme' === $type ? 'theme' : 'plugin' ) . '-' . $slug . '.zip';
	$zip      = new ZipArchive();
	if ( true !== $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
		return new WP_Error( 'cb_snapshot', __( 'Opening the zip for the snapshot failed.', 'wp-claude-bridge' ) );
	}
	if ( $r['single_file'] ) {
		$zip->addFile( $r['dir'], basename( $r['dir'] ) );
	} else {
		$it = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $r['dir'], FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::LEAVES_ONLY,
			RecursiveIteratorIterator::CATCH_GET_CHILD
		);
		$base = rtrim( $r['dir'], '/\\' ) . '/';
		foreach ( $it as $f ) {
			if ( $f->isFile() ) {
				$zip->addFile( $f->getPathname(), ltrim( substr( str_replace( '\\', '/', $f->getPathname() ), strlen( $base ) ), '/' ) );
			}
		}
	}
	$zip->close();
	if ( ! file_exists( $zip_path ) || (int) @filesize( $zip_path ) < 100 ) {
		return new WP_Error( 'cb_snapshot', __( 'The snapshot was written empty.', 'wp-claude-bridge' ) );
	}
	return $zip_path;
}

/** Recursive delete for a validated item directory only. Never called on anything else. */
function cb_update_rrmdir( $dir ) {
	if ( ! is_dir( $dir ) ) {
		return false;
	}
	$it = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST,
		RecursiveIteratorIterator::CATCH_GET_CHILD
	);
	foreach ( $it as $f ) {
		if ( $f->isDir() ) {
			@rmdir( $f->getPathname() );
		} else {
			@unlink( $f->getPathname() );
		}
	}
	return @rmdir( $dir );
}

/**
 * Put one item back exactly as the snapshot found it.
 *
 * The item is deleted and re-extracted, which is why the directory comes
 * from cb_update_resolve_item() and never from the caller's string.
 */
function cb_update_rollback_item( $type, $name, $snapshot_path ) {
	if ( ! class_exists( 'ZipArchive' ) || ! $snapshot_path || ! file_exists( $snapshot_path ) ) {
		return new WP_Error( 'cb_rollback', __( 'The snapshot is not available; the rollback could not be done.', 'wp-claude-bridge' ) );
	}
	$r = cb_update_resolve_item( $type, $name );
	if ( is_wp_error( $r ) ) {
		return $r;
	}
	if ( $r['single_file'] ) {
		// Extract next to the live file, swap in, keep the broken one for inspection.
		$tmp = rtrim( dirname( $r['dir'] ), '/\\' ) . '/.cb-rollback-' . wp_generate_password( 6, false, false );
		if ( ! wp_mkdir_p( $tmp ) ) {
			return new WP_Error( 'cb_rollback', __( 'Creating the temporary rollback folder failed.', 'wp-claude-bridge' ) );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $snapshot_path ) ) {
			return new WP_Error( 'cb_rollback', __( 'Opening the snapshot failed.', 'wp-claude-bridge' ) );
		}
		$ok = $zip->extractTo( $tmp );
		$zip->close();
		if ( ! $ok || ! file_exists( $tmp . '/' . basename( $r['dir'] ) ) ) {
			return new WP_Error( 'cb_rollback', __( 'Extracting the snapshot failed.', 'wp-claude-bridge' ) );
		}
		@rename( $r['dir'], rtrim( dirname( $r['dir'] ), '/\\' ) . '/.broken-' . basename( $r['dir'] ) . '-' . wp_generate_password( 4, false, false ) );
		$moved = @rename( $tmp . '/' . basename( $r['dir'] ), $r['dir'] );
		cb_update_rrmdir( $tmp );
		return $moved ? true : new WP_Error( 'cb_rollback', __( 'Replacing the files with the restored copy failed.', 'wp-claude-bridge' ) );
	}

	$zip = new ZipArchive();
	if ( true !== $zip->open( $snapshot_path ) ) {
		return new WP_Error( 'cb_rollback', __( 'Opening the snapshot failed.', 'wp-claude-bridge' ) );
	}
	$entries = array();
	for ( $zi = 0; $zi < $zip->numFiles; $zi++ ) {
		$e = $zip->getNameIndex( $zi );
		if ( is_string( $e ) ) {
			$entries[] = $e;
		}
	}
	$zip->close();
	if ( empty( $entries ) ) {
		return new WP_Error( 'cb_rollback', __( 'The snapshot is empty.', 'wp-claude-bridge' ) );
	}
	if ( ! cb_update_rrmdir( $r['dir'] ) && is_dir( $r['dir'] ) ) {
		return new WP_Error( 'cb_rollback', __( 'Removing the broken version failed.', 'wp-claude-bridge' ) );
	}
	if ( ! wp_mkdir_p( $r['dir'] ) ) {
		return new WP_Error( 'cb_rollback', __( 'Creating the rollback folder failed.', 'wp-claude-bridge' ) );
	}
	$zip = new ZipArchive();
	if ( true !== $zip->open( $snapshot_path ) ) {
		return new WP_Error( 'cb_rollback', __( 'Opening the snapshot failed.', 'wp-claude-bridge' ) );
	}
	$ok = $zip->extractTo( $r['dir'] );
	$zip->close();
	if ( ! $ok || ! is_file( $r['dir'] . '/' . $entries[0] ) ) {
		return new WP_Error( 'cb_rollback', __( 'Extracting the snapshot did not complete.', 'wp-claude-bridge' ) );
	}
	return true;
}

/** One loopback probe. sslverify off on purpose: this is the site talking to itself. */
function cb_update_probe( $label, $url, $expect_body = '' ) {
	$start = microtime( true );
	$res   = wp_remote_get( $url, array( 'timeout' => 10, 'redirection' => 2, 'sslverify' => false ) );
	$ms    = (int) round( ( microtime( true ) - $start ) * 1000 );
	if ( is_wp_error( $res ) ) {
		return array( 'label' => $label, 'ok' => false, 'code' => 0, 'ms' => $ms, 'error' => $res->get_error_message() );
	}
	$code = (int) wp_remote_retrieve_response_code( $res );
	$body = wp_remote_retrieve_body( $res );
	$ok   = ( $code >= 200 && $code < 400 && ( '' === $expect_body || false !== strpos( $body, $expect_body ) ) );
	return array( 'label' => $label, 'ok' => (bool) $ok, 'code' => $code, 'ms' => $ms );
}

/** The four probes the gate runs: homepage, login, REST root, cron. */
function cb_update_health_checks() {
	return array(
		'home'  => cb_update_probe( 'home', home_url( '/' ) ),
		'login' => cb_update_probe( 'login', home_url( '/wp-login.php' ) ),
		'rest'  => cb_update_probe( 'rest', esc_url_raw( rest_url( '/' ) ), '"name"' ),
		'cron'  => cb_update_probe( 'cron', site_url( '/wp-cron.php?doing_wp_cron=' . time() ) ),
	);
}

/** Compact verdict for the journal: full probe payloads stay out of it. */
function cb_update_health_summary( $h ) {
	if ( ! is_array( $h ) ) {
		return null;
	}
	$out = array();
	foreach ( array( 'home', 'login', 'rest', 'cron' ) as $k ) {
		if ( isset( $h[ $k ] ) && is_array( $h[ $k ] ) ) {
			$out[ $k ] = array(
				'ok'   => ! empty( $h[ $k ]['ok'] ),
				'code' => isset( $h[ $k ]['code'] ) ? (int) $h[ $k ]['code'] : 0,
				'ms'   => isset( $h[ $k ]['ms'] ) ? (int) $h[ $k ]['ms'] : 0,
			);
		}
	}
	return $out;
}

/**
 * The gate: nothing that worked before the wave may be broken after it.
 *
 * Without a baseline (the standalone health tool), the gate is the stricter
 * absolute form — home and REST must answer. With one, a probe that was
 * already broken stays broken without failing the run, because "unchanged"
 * is not damage the update caused.
 */
function cb_update_health_pass( $baseline, $current ) {
	if ( ! is_array( $baseline ) ) {
		return ! empty( $current['home']['ok'] ) && ! empty( $current['rest']['ok'] );
	}
	foreach ( array( 'home', 'login', 'rest', 'cron' ) as $k ) {
		$was = ! empty( $baseline[ $k ]['ok'] );
		$now = ! empty( $current[ $k ]['ok'] );
		if ( $was && ! $now ) {
			return false;
		}
	}
	return true;
}

function cb_update_journal_path( $run_dir ) {
	return $run_dir . '/journal.json';
}

function cb_update_journal_read( $run_dir ) {
	if ( '' === $run_dir || ! file_exists( cb_update_journal_path( $run_dir ) ) ) {
		return null;
	}
	$j = json_decode( (string) cb_get_contents( cb_update_journal_path( $run_dir ) ), true );
	return is_array( $j ) ? $j : null;
}

function cb_update_journal_write( $run_dir, $journal ) {
	if ( '' === $run_dir || ! is_array( $journal ) ) {
		return false;
	}
	$ok = cb_put_contents( cb_update_journal_path( $run_dir ), wp_json_encode( $journal ) );
	// A small mirror in the options table so the read tool does not have to
	// guess which run directory was the latest one.
	if ( ! empty( $journal['run_id'] ) ) {
		update_option( 'cb_safe_update_last', array(
			'run_id'  => $journal['run_id'],
			'started' => isset( $journal['started_at'] ) ? (int) $journal['started_at'] : 0,
			'state'   => isset( $journal['state'] ) ? $journal['state'] : 'running',
		), false );
	}
	return $ok;
}

/** The latest run directory: the option's pointer first, newest on disk second. */
function cb_update_journal_latest_run() {
	$root = cb_safe_update_root();
	if ( '' === $root || ! is_dir( $root ) ) {
		return null;
	}
	$last = get_option( 'cb_safe_update_last' );
	if ( is_array( $last ) && ! empty( $last['run_id'] ) ) {
		$dir = $root . '/' . preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $last['run_id'] );
		if ( is_dir( $dir ) ) {
			return array( 'run_id' => $last['run_id'], 'dir' => $dir );
		}
	}
	$best = null;
	foreach ( scandir( $root ) as $d ) {
		if ( '.' === $d || '..' === $d ) {
			continue;
		}
		$dir = $root . '/' . $d;
		if ( is_dir( $dir ) && file_exists( cb_update_journal_path( $dir ) ) ) {
			$m = (int) @filemtime( cb_update_journal_path( $dir ) );
			if ( null === $best || $m > $best[0] ) {
				$best = array( $m, $d, $dir );
			}
		}
	}
	return $best ? array( 'run_id' => $best[1], 'dir' => $best[2] ) : null;
}

/** Snapshots are rollback artifacts, not archives: old runs go after a week. */
function cb_safe_update_prune( $days = 7 ) {
	$root = cb_safe_update_root();
	if ( '' === $root || ! is_dir( $root ) ) {
		return 0;
	}
	$removed = 0;
	$limit   = time() - ( DAY_IN_SECONDS * max( 1, (int) $days ) );
	foreach ( scandir( $root ) as $d ) {
		if ( '.' === $d || '..' === $d ) {
			continue;
		}
		$dir = $root . '/' . $d;
		if ( is_dir( $dir ) && (int) @filemtime( $dir ) < $limit ) {
			if ( cb_update_rrmdir( $dir ) ) {
				$removed++;
			}
		}
	}
	return $removed;
}

/**
 * The manual update job: preflight, then one wave per item, each gated.
 */
function cb_job_update_apply( $job ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	require_once ABSPATH . 'wp-admin/includes/theme.php';
	require_once ABSPATH . 'wp-admin/includes/update.php';

	$args  = is_array( $job['args'] ) ? $job['args'] : array();
	$state = is_array( $job['cursor'] ) ? $job['cursor'] : array();

	if ( ! isset( $state['phase'] ) ) {
		// An explicit list, or everything pending. Explicit wins so the panel's
		// "update this one" button does not quietly update eleven things.
		$queue = array();
		if ( ! empty( $args['items'] ) && is_array( $args['items'] ) ) {
			foreach ( $args['items'] as $it ) {
				if ( ! empty( $it['type'] ) && ! empty( $it['name'] ) ) {
					$queue[] = array( 'type' => (string) $it['type'], 'name' => (string) $it['name'] );
				}
			}
		} else {
			wp_update_plugins();
			wp_update_themes();
			$pl = get_site_transient( 'update_plugins' );
			if ( $pl && ! empty( $pl->response ) ) {
				foreach ( array_keys( $pl->response ) as $file ) {
					$queue[] = array( 'type' => 'plugin', 'name' => $file );
				}
			}
			$th = get_site_transient( 'update_themes' );
			if ( $th && ! empty( $th->response ) ) {
				foreach ( array_keys( $th->response ) as $stylesheet ) {
					$queue[] = array( 'type' => 'theme', 'name' => $stylesheet );
				}
			}
		}

		if ( ! $queue ) {
			return array( 'done' => true, 'message' => __( 'There was nothing to update.', 'wp-claude-bridge' ),
				'result' => array( 'ok' => true, 'applied' => array(), 'failed' => array() ) );
		}

		$run_id  = gmdate( 'Ymd-His' ) . '-' . wp_generate_password( 6, false, false );
		$run_dir = cb_safe_update_run_dir( $run_id );
		$state   = array(
			'phase'      => 'init',
			'run_id'     => $run_id,
			'queue'      => $queue,
			'i'          => 0,
			'applied'    => array(),
			'failed'     => array(),
			'rolled_back'=> array(),
			'skipped'    => 0,
			'safety'     => null,
		);
		cb_update_journal_write( $run_dir, array(
			'run_id'      => $run_id,
			'started_at'  => time(),
			'wp_version'  => get_bloginfo( 'version' ),
			'queue'       => count( $queue ),
			'state'       => 'preflight',
			'snapshot_capable' => ( '' !== $run_dir && class_exists( 'ZipArchive' ) ),
			'items'       => array(),
		) );
	}

	$run_dir = cb_safe_update_run_dir( $state['run_id'] );
	$journal = cb_update_journal_read( $run_dir );
	if ( ! is_array( $journal ) ) {
		$journal = array( 'run_id' => $state['run_id'], 'items' => array() );
	}

	// ---- preflight: disk, database safety backup, health baseline --------
	if ( 'init' === $state['phase'] ) {
		$free = @disk_free_space( '' !== $run_dir ? $run_dir : ABSPATH );
		if ( false === $free || null === $free ) {
			$free = @disk_free_space( ABSPATH );
		}
		if ( false !== $free && $free < ( 100 * 1024 * 1024 ) ) {
			$journal['state'] = 'aborted';
			$journal['abort'] = __( 'Less than 100 MB of free disk space is left on the host; the run was stopped because snapshots and rollback need room.', 'wp-claude-bridge' );
			cb_update_journal_write( $run_dir, $journal );
			return array( 'done' => true, 'message' => $journal['abort'],
				'result' => array( 'ok' => false, 'applied' => array(), 'failed' => array(), 'run_id' => $state['run_id'] ) );
		}

		$safety = cb_backup_run( array( 'label' => 'pre-update', 'files' => false ) );
		$state['safety'] = ! empty( $safety['ok'] ) ? $safety['backup']['id'] : null;
		$journal['safety_backup']   = $state['safety'];
		$journal['baseline_health'] = cb_update_health_summary( cb_update_health_checks() );
		$journal['state']           = 'waves';
		$state['phase']             = 'items';
		cb_update_journal_write( $run_dir, $journal );
		return array(
			'cursor'   => $state,
			'progress' => 5,
			'message'  => __( 'Preflight complete; the wave-by-wave update is starting.', 'wp-claude-bridge' ),
		);
	}

	$n = count( $state['queue'] );

	// ---- finish ----------------------------------------------------------
	if ( $state['i'] >= $n ) {
		wp_update_plugins();
		wp_update_themes();
		wp_version_check();
		$journal['state']       = 'done';
		$journal['finished_at'] = time();
		cb_update_journal_write( $run_dir, $journal );
		cb_safe_update_prune( 7 );

		$n_applied = count( $state['applied'] );
		$n_failed  = count( $state['failed'] );
		/* translators: %d: number of items updated. */
		$parts   = array( sprintf( _n( '%d item updated', '%d items updated', $n_applied, 'wp-claude-bridge' ), $n_applied ) );
		/* translators: %d: number of items whose update failed. */
		$parts[] = sprintf( _n( '%d failed', '%d failed', $n_failed, 'wp-claude-bridge' ), $n_failed );
		if ( $state['rolled_back'] ) {
			$n_rolled = count( $state['rolled_back'] );
			/* translators: %d: number of updates that broke the site and were rolled back. */
			$parts[] = sprintf( _n( '%d update broke the site and was rolled back', '%d updates broke the site and were rolled back', $n_rolled, 'wp-claude-bridge' ), $n_rolled );
		}
		if ( $state['skipped'] ) {
			/* translators: %d: number of queued items not run because the queue stopped. */
			$parts[] = sprintf( _n( '%d item was not run after the queue stopped', '%d items were not run after the queue stopped', $state['skipped'], 'wp-claude-bridge' ), $state['skipped'] );
		}
		return array(
			'done'    => true,
			/* translators: Ends the update summary sentence; %s is the comma-joined list of counts. */
			'message' => sprintf( _x( '%s.', 'update summary', 'wp-claude-bridge' ), implode( _x( ', ', 'list separator', 'wp-claude-bridge' ), $parts ) ),
			'result'  => array(
				'ok'             => empty( $state['failed'] ) && empty( $state['rolled_back'] ),
				'applied'        => $state['applied'],
				'failed'         => $state['failed'],
				'rolled_back'    => $state['rolled_back'],
				'skipped'        => $state['skipped'],
				'safety_backup'  => $state['safety'],
				'run_id'         => $state['run_id'],
				'health_gated'   => true,
			),
		);
	}

	// ---- one wave: snapshot → upgrade → gate → maybe rollback ------------
	$item = $state['queue'][ $state['i'] ];
	$i    = (int) $state['i'];
	$from = cb_update_item_version( $item['type'], $item['name'] );

	$snapshot = null;
	$snap_err = null;
	if ( 'core' !== $item['type'] ) {
		$s = cb_update_snapshot_item( $item['type'], $item['name'], $run_dir, $i );
		if ( is_wp_error( $s ) ) {
			$snap_err = $s->get_error_message();
		} else {
			$snapshot = $s;
		}
	}

	$skin = cb_upgrader_skin();
	$res  = null;
	try {
		ob_start();
		if ( 'core' === $item['type'] ) {
			$up = new Core_Upgrader( $skin );
			$core_updates = get_core_updates();
			$target_update = ( is_array( $core_updates ) && ! empty( $core_updates ) ) ? $core_updates[0] : false;
			if ( $target_update ) {
				$res = $up->upgrade( $target_update );
			} else {
				$res = new WP_Error( 'no_core_update', __( 'No core update is available', 'wp-claude-bridge' ) );
			}
		} elseif ( 'theme' === $item['type'] ) {
			$target = $item['name'];
			if ( function_exists( 'wp_get_themes' ) ) {
				$themes = wp_get_themes();
				if ( ! isset( $themes[ $target ] ) ) {
					foreach ( $themes as $stylesheet => $t ) {
						if ( strtolower( $t->get( 'Name' ) ) === strtolower( $target ) ) {
							$target = $stylesheet;
							break;
						}
					}
				}
			}
			$up  = new Theme_Upgrader( $skin );
			$res = $up->upgrade( $target );
		} else {
			$target = $item['name'];
			if ( function_exists( 'get_plugins' ) ) {
				$all_plugins = get_plugins();
				if ( ! isset( $all_plugins[ $target ] ) ) {
					foreach ( $all_plugins as $file => $info ) {
						if ( strtolower( $info['Name'] ) === strtolower( $target ) || strpos( $file, $target . '/' ) === 0 ) {
							$target = $file;
							break;
						}
					}
				}
			}
			$up  = new Plugin_Upgrader( $skin );
			$res = $up->upgrade( $target );
		}
		$captured_output = ob_get_clean();

		if ( is_wp_error( $res ) ) {
			$state['failed'][] = array( 'name' => $item['name'], 'type' => $item['type'], 'error' => $res->get_error_message() );
		} elseif ( false === $res ) {
			$state['failed'][] = array( 'name' => $item['name'], 'type' => $item['type'], 'error' => __( 'The update did not complete', 'wp-claude-bridge' ) );
		} else {
			$state['applied'][] = array( 'name' => $item['name'], 'type' => $item['type'] );
		}
	} catch ( Throwable $e ) {
		if ( ob_get_level() ) {
			ob_end_clean();
		}
		$state['failed'][] = array( 'name' => $item['name'], 'type' => $item['type'], 'error' => $e->getMessage() );
	}

	$to      = cb_update_item_version( $item['type'], $item['name'] );
	$health  = cb_update_health_checks();
	// The gate compares against the measured baseline, probe by probe.
	$baseline_probes = isset( $journal['baseline_health'] ) && is_array( $journal['baseline_health'] )
		? $journal['baseline_health']
		: null;
	$pass = cb_update_health_pass( $baseline_probes, $health );

	$entry = array(
		'index'   => $i,
		'type'    => $item['type'],
		'name'    => $item['name'],
		'from'    => $from,
		'to'      => $to,
		'outcome' => 'applied',
		'health'  => cb_update_health_summary( $health ),
		'snapshot'=> is_string( $snapshot ) ? basename( $snapshot ) : null,
	);

	if ( ! empty( $snap_err ) ) {
		$entry['snapshot_error'] = $snap_err;
	}

	$stop = false;
	$applied_ok = in_array( true, array_map( function ( $a ) use ( $item ) {
		return $a['name'] === $item['name'];
	}, $state['applied'] ), true );

	if ( $applied_ok && ! $pass ) {
		if ( 'core' === $item['type'] ) {
			// Core rollback is deliberately manual: the upgrade already moved
			// the database schema forward, and old files over a new schema is
			// worse than a stopped queue. The safety backup is the way back.
			$entry['outcome'] = 'applied_health_failed';
			$entry['note']    = __( 'Site health dropped after the core update. Core is not rolled back automatically (the database schema has already moved forward); the safety backup exists and the decision is a human one.', 'wp-claude-bridge' );
			$stop = true;
		} elseif ( is_string( $snapshot ) && file_exists( $snapshot ) ) {
			$rb = cb_update_rollback_item( $item['type'], $item['name'], $snapshot );
			$health_after = cb_update_health_checks();
			$entry['health_after_rollback'] = cb_update_health_summary( $health_after );
			if ( is_wp_error( $rb ) ) {
				$entry['outcome']        = 'rollback_failed';
				$entry['rollback_error'] = $rb->get_error_message();
			} else {
				$entry['outcome'] = 'rolled_back';
			}
			$state['rolled_back'][] = array( 'name' => $item['name'], 'type' => $item['type'],
				'rollback_ok' => ! is_wp_error( $rb ) );
			$stop = true;
		} else {
			$entry['outcome']        = 'applied_health_failed';
			$entry['rollback_error'] = __( 'No snapshot was available; automatic rollback was not possible.', 'wp-claude-bridge' );
			$state['rolled_back'][]  = array( 'name' => $item['name'], 'type' => $item['type'], 'rollback_ok' => false );
			$stop = true;
		}
		// The wave that broke the site is the last one this run attempts.
		$state['skipped'] = max( 0, $n - $state['i'] - 1 );
		// Keep the applied entry honest: it updated, and then it was undone.
		if ( 'rolled_back' === $entry['outcome'] ) {
			$state['applied'] = array_values( array_filter( $state['applied'], function ( $a ) use ( $item ) {
				return $a['name'] !== $item['name'];
			} ) );
		}
	} elseif ( ! $applied_ok ) {
		$entry['outcome'] = 'failed';
	}

	$journal['items'][] = $entry;
	$state['i']         = $i + 1;
	if ( $stop ) {
		$journal['state'] = 'stopped_after_rollback';
		$state['i']       = $n; // finish on the next pass with an honest summary
	}
	cb_update_journal_write( $run_dir, $journal );

	if ( $stop ) {
		return array( 'cursor' => $state, 'progress' => 95,
			'message' => sprintf( /* translators: %s: plugin, theme or core item name. */ __( 'Site health dropped after this wave and the queue was stopped: %s', 'wp-claude-bridge' ), $item['name'] ) );
	}

	return array(
		'cursor'   => $state,
		'progress' => (int) ( 5 + 90 * $state['i'] / max( 1, $n ) ),
		'message'  => sprintf( /* translators: 1: position in the queue, 2: queue length, 3: item name. */ __( 'Updating %1$d of %2$d: %3$s', 'wp-claude-bridge' ), $state['i'], $n, $item['name'] ),
	);
}

/**
 * Restore a snapshot's database, in chunks.
 *
 * Chunked for the same reason the dump is: a 200MB SQL file cannot be replayed
 * inside one PHP request on shared hosting, and a restore that dies at 60%
 * leaves a database that is neither the old one nor the new one. The cursor is
 * a byte offset into the dump, so a slow host takes more passes rather than
 * timing out — and each pass commits whole statements only.
 *
 * Before touching anything it takes its own snapshot. Restoring the wrong
 * backup is a mistake people make under pressure, and the way back has to
 * already exist by the time they notice.
 */
function cb_job_backup_restore( $job ) {
	$args  = is_array( $job['args'] ) ? $job['args'] : array();
	$state = is_array( $job['cursor'] ) ? $job['cursor'] : array();
	$id    = isset( $args['id'] ) ? preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $args['id'] ) : '';

	if ( '' === $id ) {
		return array( 'done' => true, 'message' => __( 'A backup ID is required.', 'wp-claude-bridge' ),
			'result' => array( 'ok' => false, 'error' => 'missing id' ) );
	}

	$found = cb_backup_find_meta( $id );
	if ( ! $found ) {
		return array( 'done' => true, 'message' => __( 'This backup was not found.', 'wp-claude-bridge' ),
			'result' => array( 'ok' => false, 'error' => 'backup not found' ) );
	}
	$dir  = $found['dir'];
	$meta = json_decode( (string) cb_get_contents( $found['path'] ), true );
	if ( ! is_array( $meta ) || empty( $meta['db_file'] ) ) {
		return array( 'done' => true, 'message' => __( 'This backup was not found.', 'wp-claude-bridge' ),
			'result' => array( 'ok' => false, 'error' => 'backup not found' ) );
	}
	$sql = $dir . '/' . $meta['db_file'];
	if ( ! is_readable( $sql ) ) {
		return array( 'done' => true, 'message' => __( 'The database file of this backup could not be read.', 'wp-claude-bridge' ),
			'result' => array( 'ok' => false, 'error' => 'dump unreadable' ) );
	}

	// First pass: safety net, then start reading.
	if ( ! isset( $state['offset'] ) ) {
		$safety = cb_backup_run( array( 'label' => 'pre-restore', 'files' => false ) );
		$state = array(
			'offset'     => 0,
			'statements' => 0,
			'errors'     => array(),
			'safety'     => ! empty( $safety['ok'] ) ? $safety['backup']['id'] : null,
			'total'      => (int) @filesize( $sql ),
		);
		if ( empty( $safety['ok'] ) ) {
			// No way back means no restore. Refusing here is the whole point of
			// taking the safety snapshot first.
			return array( 'done' => true, 'message' => __( 'The safety backup before the restore could not be taken — the restore was not performed.', 'wp-claude-bridge' ),
				'result' => array( 'ok' => false, 'error' => 'pre-restore backup failed' ) );
		}
	}

	global $wpdb;
	/*
	 * Replays the dump one statement at a time, resuming from a stored offset
	 * across several requests. Reading it whole would put the entire dump in
	 * memory and give up the resume point that makes a large restore possible
	 * at all.
	 */
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.WP.AlternativeFunctions.file_system_operations_fwrite,WordPress.WP.AlternativeFunctions.file_system_operations_fclose,WordPress.WP.AlternativeFunctions.file_system_operations_fread,WordPress.WP.AlternativeFunctions.file_system_operations_fgets -- streamed; see the note above.
	$fh = fopen( $sql, 'rb' );
	if ( ! $fh ) {
		return array( 'done' => true, 'message' => __( 'The backup file could not be opened.', 'wp-claude-bridge' ),
			'result' => array( 'ok' => false, 'error' => 'open failed' ) );
	}
	fseek( $fh, (int) $state['offset'] );

	$started = time();
	$buffer  = '';
	$done    = false;

	// Statement-at-a-time. A dump is split on ";\n" rather than every ";" so
	// semicolons inside post content do not tear a statement in half.
	while ( true ) {
		if ( time() - $started >= CB_JOB_BUDGET ) {
			break;
		}
		$line = fgets( $fh, 1048576 );
		if ( false === $line ) {
			$done = true;
			break;
		}
		$buffer .= $line;
		if ( substr( rtrim( $line ), -1 ) !== ';' ) {
			continue;
		}
		$stmt = trim( $buffer );
		$buffer = '';
		if ( '' === $stmt || 0 === strpos( $stmt, '--' ) || 0 === strpos( $stmt, '/*' ) ) {
			continue;
		}
		// suppress_errors so one bad statement does not print SQL into the
		// response; it is collected and reported instead.
		$prev = $wpdb->suppress_errors( true );
		/*
		 * $stmt is one statement out of a dump this plugin wrote itself, read
		 * back line by line. prepare() has nothing to bind: a restore replays
		 * whole DDL and DML statements, and there is no form of the query with
		 * placeholders in it. The file is written to and read from the uploads
		 * directory the plugin created, which is denied to the web.
		 */
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- replaying our own dump; see above.
		$ok   = $wpdb->query( $stmt );
		$wpdb->suppress_errors( $prev );
		$state['statements']++;
		if ( false === $ok && $wpdb->last_error && count( $state['errors'] ) < 20 ) {
			$state['errors'][] = substr( $wpdb->last_error, 0, 200 );
		}
	}

	$state['offset'] = ftell( $fh );
	fclose( $fh );
	// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.WP.AlternativeFunctions.file_system_operations_fwrite,WordPress.WP.AlternativeFunctions.file_system_operations_fclose,WordPress.WP.AlternativeFunctions.file_system_operations_fread,WordPress.WP.AlternativeFunctions.file_system_operations_fgets

	if ( ! $done ) {
		$total = max( 1, (int) $state['total'] );
		return array(
			'cursor'   => $state,
			'progress' => (int) ( 95 * $state['offset'] / $total ),
			'message'  => sprintf( /* translators: %d: number of SQL statements replayed so far. */ _n( 'Restore: %d statement executed', 'Restore: %d statements executed', $state['statements'], 'wp-claude-bridge' ), $state['statements'] ),
		);
	}

	// The caches now describe a database that no longer exists.
	wp_cache_flush();

	return array(
		'done'    => true,
		'message' => $state['errors']
			? sprintf( /* translators: %d: number of SQL errors during the restore. */ _n( 'Restore finished with %d error', 'Restore finished with %d errors', count( $state['errors'] ), 'wp-claude-bridge' ), count( $state['errors'] ) )
			: __( 'Restore complete', 'wp-claude-bridge' ),
		'result'  => array(
			'ok'         => empty( $state['errors'] ),
			'backup_id'  => $id,
			'statements' => $state['statements'],
			'errors'     => $state['errors'],
			// The snapshot taken before this ran. Named so the operator can
			// undo the undo without hunting for it.
			'safety_backup' => $state['safety'],
		),
	);
}

/**
 * Core integrity, in chunks.
 *
 * Four thousand md5s is the part that hurts; the cursor is simply how far
 * through the manifest we are, so a slow host takes more passes instead of
 * timing out and reporting nothing.
 */
function cb_job_integrity( $job ) {
	$started = microtime( true );
	$state   = is_array( $job['cursor'] ) ? $job['cursor'] : array( 'i' => 0, 'modified' => array(), 'missing' => array() );

	$version = get_bloginfo( 'version' );
	$locale  = get_locale();
	$sums    = cb_core_checksums( $version, $locale );
	if ( is_wp_error( $sums ) && 'en_US' !== $locale ) {
		$sums   = cb_core_checksums( $version, 'en_US' );
		$locale = 'en_US';
	}
	if ( is_wp_error( $sums ) ) {
		return array( 'done' => true, 'result' => array( 'ok' => false, 'error' => $sums->get_error_message() ) );
	}

	$files = array_keys( $sums );
	$root  = untrailingslashit( ABSPATH );
	$n     = count( $files );

	for ( $i = $state['i']; $i < $n; $i++ ) {
		$rel = $files[ $i ];
		if ( 0 !== strpos( $rel, 'wp-content/' ) ) {
			$path = $root . '/' . $rel;
			if ( ! file_exists( $path ) ) {
				$state['missing'][] = $rel;
			} elseif ( md5_file( $path ) !== $sums[ $rel ] ) {
				$state['modified'][] = $rel;
			}
		}
		if ( cb_job_over_budget( $started ) ) {
			$state['i'] = $i + 1;
			return array(
				'done'     => false,
				'cursor'   => $state,
				'progress' => (int) ( 90 * ( $i + 1 ) / max( 1, $n ) ),
				'message'  => sprintf( /* translators: 1: current file number, 2: total files. */ __( 'Checking file %1$d of %2$d', 'wp-claude-bridge' ), $i + 1, $n ),
			);
		}
	}

	// Stray hunt is the cheap part; done in the final pass.
	$unexpected = array_merge(
		cb_core_strays( $root . '/wp-admin', $root, $sums ),
		cb_core_strays( $root . '/wp-includes', $root, $sums )
	);
	foreach ( (array) glob( $root . '/*.php' ) as $path ) {
		$rel = basename( $path );
		if ( ! isset( $sums[ $rel ] ) && ! in_array( $rel, array( 'wp-config.php', 'wp-config-docker.php' ), true ) && @file_get_contents( $path ) !== cb_guard_stub() ) {
			$unexpected[] = $rel;
		}
	}
	sort( $state['modified'] ); sort( $state['missing'] ); sort( $unexpected );

	return array( 'done' => true, 'message' => __( 'Integrity check complete', 'wp-claude-bridge' ), 'result' => array(
		'ok' => true, 'version' => $version, 'locale' => $locale,
		'files_known' => count( $sums ),
		'modified' => $state['modified'], 'missing' => $state['missing'], 'unexpected' => $unexpected,
		'clean' => ! $state['modified'] && ! $state['missing'] && ! $unexpected,
		'checked_at' => time(),
	) );
}

/** Malware scan: same idea, cursor is the file index within wp-content. */
function cb_job_scan( $job ) {
	$started = microtime( true );
	$state   = is_array( $job['cursor'] ) ? $job['cursor'] : array( 'i' => 0, 'hits' => array(), 'list' => null );

	if ( null === $state['list'] ) {
		$list = array();
		if ( is_dir( WP_CONTENT_DIR ) ) {
			$it = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( WP_CONTENT_DIR, FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD );
			foreach ( $it as $f ) {
				if ( ! $f->isFile() ) { continue; }
				$p = str_replace( '\\', '/', $f->getPathname() );
				if ( strpos( $p, '/node_modules/' ) !== false || strpos( $p, '/.git/' ) !== false
					|| strpos( $p, '/vendor/' ) !== false || strpos( $p, '/cb-backups/' ) !== false ) { continue; }
				if ( ! in_array( strtolower( $f->getExtension() ), array( 'php','phtml','inc','js','txt','html' ), true ) ) { continue; }
				if ( $f->getSize() > 3000000 ) { continue; }
				$list[] = $p;
			}
		}
		$state['list'] = $list;
		$guard = cb_guard_findings();
		$state['hits'] = array_merge( $state['hits'], $guard['findings'] );
		$state['guard'] = array( 'manifest_ok' => $guard['manifest_ok'], 'errors' => $guard['errors'], 'last_run' => get_option( 'cb_guard_last_run', array() ), 'history' => get_option( 'cb_guard_history', array() ) );
		$robots = wp_remote_get( home_url( '/robots.txt' ), array( 'timeout' => 8 ) );
		if ( is_wp_error( $robots ) ) { $state['guard']['errors'][] = 'robots.txt: unreachable'; }
		else { $warning = cb_guard_robots_warning( (string) wp_remote_retrieve_body( $robots ) ); if ( $warning ) { $state['hits'][] = array( 'file' => 'robots.txt', 'severity' => 'suspicious', 'signature' => $warning ); } }
	}

	$n = count( $state['list'] );
	for ( $i = $state['i']; $i < $n; $i++ ) {
		$p = $state['list'][ $i ];
		$c = cb_get_contents( $p );
		if ( false !== $c ) {
			$m = cb_scan_signature( $c );
			if ( $m && ! empty( $m['severity'] ) ) {
				$state['hits'][] = array(
					'file' => str_replace( WP_CONTENT_DIR . '/', '', $p ),
					'severity' => $m['severity'], 'signature' => $m['signature'],
				);
			}
		}
		if ( cb_job_over_budget( $started ) ) {
			$state['i'] = $i + 1;
			return array( 'done' => false, 'cursor' => $state,
				'progress' => (int) ( 100 * ( $i + 1 ) / max( 1, $n ) ),
				'message' => sprintf( /* translators: 1: current file number, 2: total files. */ __( 'Scanning file %1$d of %2$d', 'wp-claude-bridge' ), $i + 1, $n ) );
		}
	}

	return array( 'done' => true, 'message' => __( 'Scan complete', 'wp-claude-bridge' ),
		'result' => array( 'hits' => $state['hits'], 'scanned' => $n, 'guard' => isset( $state['guard'] ) ? $state['guard'] : array() ) );
}

/** Conflict hunt: long by nature, and must never hold a visitor's request. */
function cb_job_conflict( $job ) {
	$out = cb_op_conflict_hunt( is_array( $job['args'] ) ? $job['args'] : array() );
	if ( is_wp_error( $out ) ) {
		return array( 'done' => true, 'message' => $out->get_error_message(),
			'result' => array( 'error' => $out->get_error_message() ) );
	}
	return array( 'done' => true, 'result' => $out,
		'message' => isset( $out['verdict'] ) ? $out['verdict'] : __( 'Check finished', 'wp-claude-bridge' ) );
}

function cb_op_job_start( $args ) {
	$type = isset( $args['type'] ) ? (string) $args['type'] : '';
	$rest = $args; unset( $rest['type'] );
	$job  = cb_job_start( $type, $rest );
	return is_wp_error( $job ) ? array( 'ok' => false, 'message' => $job->get_error_message() ) : $job;
}

function cb_op_job_status( $args ) {
	$id = isset( $args['id'] ) ? (string) $args['id'] : '';
	if ( '' !== $id ) {
		$job = cb_job_get( $id );
		return $job ? $job : array( 'ok' => false, 'message' => 'job not found' );
	}

	// By type: the newest job of that kind, so a panel can ask "how did the last
	// security scan go" without having remembered an id from days ago. Running
	// jobs win over finished ones — a scan in progress is the more useful answer
	// than the result it is about to replace.
	$type = isset( $args['type'] ) ? (string) $args['type'] : '';
	if ( '' !== $type ) {
		$best = null;
		foreach ( cb_jobs_all() as $job ) {
			if ( ! isset( $job['type'] ) || $job['type'] !== $type ) {
				continue;
			}
			$live = in_array( $job['state'], array( 'queued', 'running' ), true );
			if ( ! $best ) {
				$best = $job;
				continue;
			}
			$best_live = in_array( $best['state'], array( 'queued', 'running' ), true );
			if ( $live && ! $best_live ) {
				$best = $job;
			} elseif ( $live === $best_live && $job['created_at'] > $best['created_at'] ) {
				$best = $job;
			}
		}
		// No job of that type has ever run. Said plainly, because an empty
		// result would read like a completed scan that found nothing.
		return $best ? $best : array( 'state' => 'never', 'type' => $type );
	}

	return array( 'jobs' => array_values( cb_jobs_all() ) );
}

/** Bisect active plugins to find which one breaks a page. Always restores state. */
function cb_op_conflict_scan( $args ) {
	cb_become_admin();
	cb_load_plugin_fns();
	@set_time_limit( 0 );
	$url = isset( $args['url'] ) ? esc_url_raw( (string) $args['url'] ) : '';
	if ( '' === $url ) {
		return new WP_Error( 'cb_no_url', 'url is required (a same-site page to test).' );
	}
	$home = home_url();
	$site = site_url();
	if ( 0 !== strpos( $url, $home ) && 0 !== strpos( $url, $site ) ) {
		return new WP_Error( 'cb_scope', 'Only same-site URLs are allowed.' );
	}
	$expect = isset( $args['expect'] ) ? (string) $args['expect'] : '';
	$forbid = isset( $args['forbid'] ) ? (string) $args['forbid'] : '';
	$only   = ( isset( $args['only'] ) && is_array( $args['only'] ) ) ? array_map( 'strval', $args['only'] ) : array();
	$skip   = ( isset( $args['skip'] ) && is_array( $args['skip'] ) ) ? array_map( 'strval', $args['skip'] ) : array();

	$self     = plugin_basename( CB_PLUGIN_FILE ); // never deactivate the bridge itself
	$original = (array) get_option( 'active_plugins', array() );

	$base = cb_conflict_health( $url, $expect, $forbid );
	if ( ! empty( $base['healthy'] ) ) {
		return array(
			'url'      => $url,
			'baseline' => $base,
			'scanned'  => 0,
			'culprit'  => null,
			'note'     => 'The page loads healthy on a plain anonymous server-side request, so a load-time scan cannot reproduce the fault. This usually means the bug only happens during an interaction (AJAX/POST such as removing a cart item), or only inside a logged-in / cart session. Point url at a page that actually fatals on load, or pass an expect/forbid string that captures the broken state.',
		);
	}

	$candidates = $only ? $only : $original;
	$results    = array();
	$culprit    = null;

	foreach ( $candidates as $plugin ) {
		if ( $plugin === $self ) {
			continue;
		}
		if ( in_array( $plugin, $skip, true ) ) {
			$results[] = array( 'plugin' => $plugin, 'skipped' => true );
			continue;
		}
		if ( ! in_array( $plugin, $original, true ) ) {
			continue; // only toggle plugins that were active to begin with
		}
		deactivate_plugins( array( $plugin ), true ); // silent: don't fire deactivation hooks
		$h = cb_conflict_health( $url, $expect, $forbid );
		activate_plugin( $plugin, '', false, true );  // silent restore
		$fixed     = ( empty( $base['healthy'] ) && ! empty( $h['healthy'] ) );
		$results[] = array(
			'plugin'          => $plugin,
			'healthy_without' => ! empty( $h['healthy'] ),
			'code'            => $h['code'],
			'reason'          => $h['reason'],
			'fixed_it'        => $fixed,
		);
		if ( $fixed && null === $culprit ) {
			$culprit = $plugin;
			break; // stop at the first culprit
		}
	}

	// Belt-and-suspenders: guarantee the original active set is fully restored.
	$now = (array) get_option( 'active_plugins', array() );
	foreach ( $original as $p ) {
		if ( $p !== $self && ! in_array( $p, $now, true ) ) {
			activate_plugin( $p, '', false, true );
		}
	}

	return array(
		'url'      => $url,
		'baseline' => $base,
		'scanned'  => count( $results ),
		'culprit'  => $culprit,
		'results'  => $results,
		'restored' => true,
		'note'     => $culprit
			? ( 'Deactivating "' . $culprit . '" fixed the page — it is the likely conflict. It has been reactivated. Update, replace, or keep it off to resolve the issue.' )
			: 'No single plugin fixed the page. The cause may be the active theme, a must-use plugin, a combination of plugins, or server config — try skip-listing WooCommerce/currency plugins, or test a different URL.',
	);
}

/** Run a tool and record the call, so the dashboard can show what happened. */
function cb_run_tool( $name, $args ) {
	$started = microtime( true );
	$res     = cb_mcp_tool_allowed( $name ) ? cb_run_tool_dispatch( $name, $args ) : new WP_Error( 'cb_scope_denied', 'Tool unavailable with audit-only credentials.' );
	cb_activity_record( $name, ! is_wp_error( $res ), (int) round( ( microtime( true ) - $started ) * 1000 ) );
	if ( ! is_wp_error( $res ) ) { cb_cache_after_tool( $name ); }
	return $res;
}

function cb_run_tool_dispatch( $name, $args ) {
	foreach ( cb_tools() as $t ) {
		if ( $t['name'] === $name ) {
			if ( isset( $t['rest'] ) ) {
				return cb_run_rest_tool( $t['rest'], (array) $args );
			}
			// noargs means the caller's arguments are ignored, not that the op is
			// called with nothing. Calling with nothing made an op that declares a
			// parameter throw ArgumentCountError, which is uncatchable here and took
			// the entire REST request down as a WordPress critical error — every
			// nightly security_scan, for as long as it had been registered noargs.
			// PHP ignores surplus arguments to a user function, so an empty array is
			// safe for the ops that take none and removes the failure class.
			return ! empty( $t['noargs'] )
				? call_user_func( $t['op'], array() )
				: call_user_func( $t['op'], (array) $args );
		}
	}
	return new WP_Error( 'cb_unknown_tool', "Unknown tool: $name" );
}

/** Dispatch an auto-generated CRUD tool to the right REST route/method. */
function cb_run_rest_tool( $meta, $args ) {
	$route = $meta['route'];
	$kind  = $meta['kind'];
	$content_item = 'item' === $kind && in_array( $route, array( '/wp/v2/posts', '/wp/v2/pages' ), true );
	if ( $content_item && ! array_key_exists( 'id', $args ) ) {
		$kind = 'list';
	} elseif ( $content_item && ! ( ( is_int( $args['id'] ) && $args['id'] > 0 ) ||
		( is_string( $args['id'] ) && preg_match( '/^[1-9][0-9]*$/D', $args['id'] ) ) ) ) {
		return new WP_Error( 'cb_no_id', 'Use a positive integer id for a single item or omit id to list items.' );
	}
	if ( $kind === 'list' ) {
		return cb_op_wp_rest( array( 'method' => 'GET', 'route' => $route, 'params' => $args ) );
	}
	if ( $kind === 'create' ) {
		return cb_op_wp_rest( array( 'method' => 'POST', 'route' => $route, 'params' => $args ) );
	}
	$id = isset( $args['id'] ) ? $args['id'] : 0;
	if ( ! $id ) {
		return new WP_Error( 'cb_no_id', 'id is required.' );
	}
	unset( $args['id'] );
	if ( $kind === 'item' ) {
		return cb_op_wp_rest( array( 'method' => 'GET', 'route' => $route . '/' . $id ) );
	}
	if ( $kind === 'update' ) {
		return cb_op_wp_rest( array( 'method' => 'PUT', 'route' => $route . '/' . $id, 'params' => $args ) );
	}
	if ( $kind === 'delete' ) {
		return cb_op_wp_rest( array( 'method' => 'DELETE', 'route' => $route . '/' . $id, 'params' => $args ) );
	}
	return new WP_Error( 'cb_bad_kind', 'Unknown REST tool kind.' );
}

/** Resources exposed as auto-generated list/get/create/update/delete tools. */
function cb_rest_resources() {
	return array(
		'posts'              => '/wp/v2/posts',
		'pages'              => '/wp/v2/pages',
		'media'              => '/wp/v2/media',
		'categories'         => '/wp/v2/categories',
		'tags'               => '/wp/v2/tags',
		'comments'           => '/wp/v2/comments',
		'users'              => '/wp/v2/users',
		'menus'              => '/wp/v2/menus',
		'menu_items'         => '/wp/v2/menu-items',
		'blocks'             => '/wp/v2/blocks',
		'templates'          => '/wp/v2/templates',
		'products'           => '/wc/v3/products',
		'orders'             => '/wc/v3/orders',
		'coupons'            => '/wc/v3/coupons',
		'customers'          => '/wc/v3/customers',
		'product_categories' => '/wc/v3/products/categories',
	);
}

function cb_op_upload_media_from_url( $args ) {
	$url = isset( $args['url'] ) ? esc_url_raw( $args['url'] ) : '';
	if ( ! $url ) {
		return new WP_Error( 'cb_no_url', 'url is required.' );
	}
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';
	cb_become_admin();
	$tmp = download_url( $url );
	if ( is_wp_error( $tmp ) ) {
		return $tmp;
	}
	$file = array( 'name' => basename( wp_parse_url( $url, PHP_URL_PATH ) ), 'tmp_name' => $tmp );
	$id   = media_handle_sideload( $file, 0, isset( $args['title'] ) ? $args['title'] : '' );
	if ( is_wp_error( $id ) ) {
		cb_delete_file( $tmp );
		return $id;
	}
	return array( 'id' => $id, 'url' => wp_get_attachment_url( $id ) );
}

function cb_op_count_posts( $args ) {
	$type = isset( $args['post_type'] ) ? $args['post_type'] : 'post';
	return array( 'post_type' => $type, 'counts' => (array) wp_count_posts( $type ) );
}

function cb_op_count_terms( $args ) {
	if ( empty( $args['taxonomy'] ) ) {
		return new WP_Error( 'cb_no_tax', 'taxonomy is required.' );
	}
	$n = wp_count_terms( array( 'taxonomy' => $args['taxonomy'], 'hide_empty' => false ) );
	return array( 'taxonomy' => $args['taxonomy'], 'count' => is_wp_error( $n ) ? 0 : (int) $n );
}

/* ---- Site info ---- */

function cb_op_site_info() {
	global $wp_version;
	return array(
		// The bridge's own version. Without it the server can learn every
		// version on the site except the one that decides whether a fix has
		// landed — it was reduced to whatever the plugin last volunteered at
		// registration, which on a live site here was five days stale and on
		// another was absent entirely.
		'bridge_version' => CB_VERSION,
		'wp_version'     => $wp_version,
		'php_version'    => phpversion(),
		'site_url'       => site_url(),
		'home_url'       => home_url(),
		'active_theme'   => get_stylesheet(),
		'active_plugins' => array_values( (array) get_option( 'active_plugins', array() ) ),
		'woocommerce'    => class_exists( 'WooCommerce' ),
		'language'       => get_locale(),
	);
}

/* ---- Read-only SQL ---- */

function cb_op_db_query( $args ) {
	global $wpdb;
	$sql = isset( $args['sql'] ) ? trim( (string) $args['sql'] ) : '';
	if ( $sql === '' ) {
		return new WP_Error( 'cb_no_sql', 'sql is required.' );
	}
	if ( ! preg_match( '/^select\s/i', $sql ) ) {
		return new WP_Error( 'cb_readonly', 'Only SELECT queries are allowed.' );
	}
	if ( preg_match( '/;\s*\S/', $sql ) ) {
		return new WP_Error( 'cb_multi', 'Only a single statement is allowed.' );
	}
	$sql  = str_replace( '{prefix}', $wpdb->prefix, $sql );
	/*
	 * Here the SQL is the input — this tool exists so an administrator can run
	 * a SELECT, the way `wp db query` does. There are no parameters to bind,
	 * so prepare() does not apply. What bounds it instead: the REST route is
	 * behind cb_rest_permission(), which requires edit_themes, and the two
	 * checks above reject anything that is not a single SELECT.
	 */
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- caller-supplied SELECT, admin-gated; see above.
	$rows = $wpdb->get_results( $sql, ARRAY_A );
	return array( 'rows' => $rows, 'count' => is_array( $rows ) ? count( $rows ) : 0 );
}

/* ---- Install / delete plugins & themes ---- */

function cb_upgrader_skin() {
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/misc.php';
	require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
	return new WP_Ajax_Upgrader_Skin();
}

/* ---- Direct zip upload: request_upload -> PUT upload_url -> install_*( upload_id ) ----
 *
 * install_plugin and install_theme could only fetch a zip from a public URL, so
 * a build sitting on someone's computer had to be published somewhere first.
 * request_upload mints a one-time URL on this site instead. The URL is the
 * credential: it is created by an authorized tool call, holds a 256-bit token
 * of which only the hash is stored, accepts one upload of the declared size and
 * SHA-256, and expires after 15 minutes. Nothing is unpacked or run on upload;
 * that still takes an authorized install_* call.
 */
define( 'CB_UPLOAD_TTL', 900 ); // 15 minutes; a literal so the file loads without WordPress time constants.
define( 'CB_UPLOAD_MAX_BYTES', 64 * 1024 * 1024 );

function cb_upload_id( $id ) {
	$id = strtolower( (string) $id );
	return preg_match( '/^[a-f0-9]{32}$/', $id ) ? $id : '';
}

function cb_upload_path( $id ) {
	$dir = cb_backup_dir();
	return $dir ? $dir . '/cb-upload-' . $id . '.zip' : '';
}

/** Remove uploads whose record has expired, so an abandoned zip does not stay on disk. */
function cb_upload_sweep() {
	$dir = cb_backup_dir();
	if ( ! $dir ) {
		return;
	}
	$files = glob( $dir . '/cb-upload-*.zip' );
	foreach ( is_array( $files ) ? $files : array() as $file ) {
		$id = cb_upload_id( substr( basename( $file ), 10, 32 ) );
		if ( ! $id || false === get_transient( 'cb_upload_' . $id ) ) {
			cb_delete_file( $file );
		}
	}
}

function cb_upload_discard( $id ) {
	$id = cb_upload_id( $id );
	if ( ! $id ) {
		return;
	}
	$path = cb_upload_path( $id );
	if ( $path && file_exists( $path ) ) {
		cb_delete_file( $path );
	}
	delete_transient( 'cb_upload_' . $id );
}

function cb_op_request_upload( $args ) {
	$filename = isset( $args['filename'] ) ? sanitize_file_name( (string) $args['filename'] ) : '';
	$bytes    = isset( $args['bytes'] ) ? (int) $args['bytes'] : 0;
	$sha256   = isset( $args['sha256'] ) ? strtolower( trim( (string) $args['sha256'] ) ) : '';
	if ( ! preg_match( '/\.zip$/i', $filename ) ) {
		return new WP_Error( 'cb_upload_type', 'filename must end in .zip.' );
	}
	if ( $bytes < 22 || $bytes > CB_UPLOAD_MAX_BYTES ) {
		return new WP_Error( 'cb_upload_size', 'bytes must be the exact zip size, at most ' . CB_UPLOAD_MAX_BYTES . '.' );
	}
	if ( ! preg_match( '/^[a-f0-9]{64}$/', $sha256 ) ) {
		return new WP_Error( 'cb_upload_hash', 'sha256 must be the 64-character hex SHA-256 of the zip.' );
	}
	if ( ! cb_backup_dir() ) {
		return new WP_Error( 'cb_upload_storage', 'This site has no writable private storage for uploads.' );
	}
	cb_upload_sweep();
	$id    = bin2hex( random_bytes( 16 ) );
	$token = bin2hex( random_bytes( 32 ) );
	set_transient( 'cb_upload_' . $id, array(
		'token'    => hash( 'sha256', $token ),
		'filename' => $filename,
		'bytes'    => $bytes,
		'sha256'   => $sha256,
		'status'   => 'pending',
		'failures' => 0,
	), CB_UPLOAD_TTL );
	$url = add_query_arg( 'token', $token, rest_url( 'claude-bridge/v1/upload/' . $id ) );
	return array(
		'upload_id'  => $id,
		'upload_url' => $url,
		'method'     => 'PUT',
		'expires_in' => CB_UPLOAD_TTL,
		'curl'       => 'curl -fsS -X PUT -H "Content-Type: application/zip" --data-binary @' . $filename . ' "' . $url . '"',
		'next'       => 'After the upload answers ok, call install_theme or install_plugin with this upload_id.',
	);
}

/** REST callback for the one-time upload URL. The token in the URL is the only credential. */
function cb_upload_receive( $req ) {
	$fail = function ( $code, $message, $status ) {
		return new WP_REST_Response( array( 'ok' => false, 'error' => $code, 'message' => $message ), $status );
	};
	$id  = cb_upload_id( $req['id'] );
	$rec = $id ? get_transient( 'cb_upload_' . $id ) : false;
	if ( ! is_array( $rec ) ) {
		return $fail( 'cb_upload_unknown', 'Unknown or expired upload.', 404 );
	}
	$token = (string) $req->get_param( 'token' );
	if ( ! hash_equals( $rec['token'], hash( 'sha256', $token ) ) ) {
		$rec['failures'] = (int) $rec['failures'] + 1;
		if ( $rec['failures'] >= 5 ) {
			cb_upload_discard( $id );
		} else {
			set_transient( 'cb_upload_' . $id, $rec, CB_UPLOAD_TTL );
		}
		return $fail( 'cb_upload_token', 'Upload token does not match.', 403 );
	}
	if ( 'pending' !== $rec['status'] ) {
		return $fail( 'cb_upload_used', 'This upload URL has already been used.', 409 );
	}
	$declared = isset( $_SERVER['CONTENT_LENGTH'] ) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
	if ( $declared && $declared !== (int) $rec['bytes'] ) {
		return $fail( 'cb_upload_size', 'Body size differs from the size given to request_upload.', 400 );
	}
	$path = cb_upload_path( $id );
	$in   = fopen( 'php://input', 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streamed binary body.
	$out  = $path ? fopen( $path, 'wb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streamed to private storage.
	if ( ! $in || ! $out ) {
		return $fail( 'cb_upload_storage', 'Could not open private storage for the upload.', 500 );
	}
	// One byte over the declared size is enough to know the body is wrong.
	$written = stream_copy_to_stream( $in, $out, (int) $rec['bytes'] + 1 );
	fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	$head = (string) file_get_contents( $path, false, null, 0, 4 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file, 4 bytes.
	if ( (int) $written !== (int) $rec['bytes'] || "PK\x03\x04" !== $head || ! hash_equals( $rec['sha256'], (string) hash_file( 'sha256', $path ) ) ) {
		// A wrong body spends the URL: the caller asks for a new one.
		cb_upload_discard( $id );
		return $fail( 'cb_upload_mismatch', 'The body is not the zip described to request_upload (size, SHA-256 or format). Request a new upload.', 400 );
	}
	$rec['status'] = 'ready';
	set_transient( 'cb_upload_' . $id, $rec, CB_UPLOAD_TTL );
	return rest_ensure_response( array( 'ok' => true, 'upload_id' => $id, 'bytes' => (int) $written ) );
}

/** Path of a completed upload, or a WP_Error that says what is missing. */
function cb_upload_ready_path( $id ) {
	$id  = cb_upload_id( $id );
	$rec = $id ? get_transient( 'cb_upload_' . $id ) : false;
	if ( ! is_array( $rec ) ) {
		return new WP_Error( 'cb_upload_unknown', 'Unknown or expired upload_id. Call request_upload again.' );
	}
	$path = cb_upload_path( $id );
	if ( 'ready' !== $rec['status'] || ! $path || ! file_exists( $path ) ) {
		return new WP_Error( 'cb_upload_pending', 'The zip has not been sent to upload_url yet.' );
	}
	return $path;
}

function cb_op_install_plugin( $args ) {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
	$skin   = cb_upgrader_skin();
	$slug   = isset( $args['slug'] ) ? sanitize_key( $args['slug'] ) : '';
	$zip    = isset( $args['zip_url'] ) ? esc_url_raw( $args['zip_url'] ) : '';
	$source = $zip;
	$upload = null;
	if ( ! empty( $args['upload_id'] ) ) {
		$upload = cb_upload_ready_path( $args['upload_id'] );
		if ( is_wp_error( $upload ) ) {
			return $upload;
		}
		$source = $upload;
	}
	if ( ! $source && $slug ) {
		$api = plugins_api( 'plugin_information', array( 'slug' => $slug, 'fields' => array( 'sections' => false ) ) );
		if ( is_wp_error( $api ) ) {
			return $api;
		}
		$source = $api->download_link;
	}
	if ( ! $source ) {
		return new WP_Error( 'cb_need', 'Provide slug (wp.org), zip_url, or upload_id from request_upload.' );
	}
	$upgrader = new Plugin_Upgrader( $skin );
	ob_start();
	$res      = $upgrader->install( $source );
	$captured = ob_get_clean();
	if ( $upload ) {
		// The upgrader leaves a local package in place; an uploaded zip is single-use.
		cb_upload_discard( $args['upload_id'] );
	}
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	$out = array( 'installed' => (bool) $res, 'plugin' => $upgrader->plugin_info(), 'output' => $captured );
	if ( ! empty( $args['activate'] ) && $out['plugin'] ) {
		$act = activate_plugin( $out['plugin'] );
		$out['activated'] = is_wp_error( $act ) ? $act->get_error_message() : true;
	}
	return $out;
}

function cb_op_install_theme( $args ) {
	require_once ABSPATH . 'wp-admin/includes/theme.php';
	$skin   = cb_upgrader_skin();
	$slug   = isset( $args['slug'] ) ? sanitize_key( $args['slug'] ) : '';
	$zip    = isset( $args['zip_url'] ) ? esc_url_raw( $args['zip_url'] ) : '';
	$source = $zip;
	$upload = null;
	if ( ! empty( $args['upload_id'] ) ) {
		$upload = cb_upload_ready_path( $args['upload_id'] );
		if ( is_wp_error( $upload ) ) {
			return $upload;
		}
		$source = $upload;
	}
	if ( ! $source && $slug ) {
		$api = themes_api( 'theme_information', array( 'slug' => $slug, 'fields' => array( 'sections' => false ) ) );
		if ( is_wp_error( $api ) ) {
			return $api;
		}
		$source = $api->download_link;
	}
	if ( ! $source ) {
		return new WP_Error( 'cb_need', 'Provide slug (wp.org), zip_url, or upload_id from request_upload.' );
	}
	$upgrader = new Theme_Upgrader( $skin );
	ob_start();
	$res      = $upgrader->install( $source );
	$captured = ob_get_clean();
	if ( $upload ) {
		// The upgrader leaves a local package in place; an uploaded zip is single-use.
		cb_upload_discard( $args['upload_id'] );
	}
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	$out = array( 'installed' => (bool) $res, 'theme' => $upgrader->theme_info() ? $upgrader->theme_info()->get_stylesheet() : null, 'output' => $captured );
	if ( ! empty( $args['activate'] ) && $out['theme'] ) {
		switch_theme( $out['theme'] );
		$out['activated'] = true;
	}
	return $out;
}

function cb_op_delete_plugin( $args ) {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	require_once ABSPATH . 'wp-admin/includes/file.php';
	$plugin = isset( $args['plugin'] ) ? $args['plugin'] : '';
	if ( ! $plugin ) {
		return new WP_Error( 'cb_no_plugin', 'plugin is required, e.g. "my-plugin/my-plugin.php".' );
	}
	deactivate_plugins( array( $plugin ) );
	$res = delete_plugins( array( $plugin ) );
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	return array( 'plugin' => $plugin, 'deleted' => true );
}

function cb_op_delete_theme( $args ) {
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/theme.php';
	$theme = isset( $args['theme'] ) ? $args['theme'] : '';
	if ( ! $theme ) {
		return new WP_Error( 'cb_no_theme', 'theme is required.' );
	}
	if ( get_stylesheet() === $theme ) {
		return new WP_Error( 'cb_active', 'Cannot delete the active theme.' );
	}
	$res = delete_theme( $theme );
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	return array( 'theme' => $theme, 'deleted' => true );
}

/* ---- Revisions ---- */

function cb_op_list_revisions( $args ) {
	$pid = isset( $args['post_id'] ) ? (int) $args['post_id'] : 0;
	if ( ! $pid ) {
		return new WP_Error( 'cb_no_post', 'post_id is required.' );
	}
	$out = array();
	foreach ( wp_get_post_revisions( $pid, array( 'posts_per_page' => 25 ) ) as $r ) {
		$out[] = array( 'id' => $r->ID, 'modified' => $r->post_modified, 'author' => $r->post_author );
	}
	return array( 'post_id' => $pid, 'revisions' => $out );
}

function cb_op_restore_revision( $args ) {
	$rid = isset( $args['revision_id'] ) ? (int) $args['revision_id'] : 0;
	if ( ! $rid ) {
		return new WP_Error( 'cb_no_rev', 'revision_id is required.' );
	}
	$res = wp_restore_post_revision( $rid );
	return array( 'restored' => (bool) $res, 'post_id' => $res );
}

/* ---- Metadata (post / term / user / comment) ---- */

function cb_op_get_meta( $args ) {
	$type = isset( $args['object_type'] ) ? $args['object_type'] : 'post';
	$id   = isset( $args['object_id'] ) ? (int) $args['object_id'] : 0;
	$key  = isset( $args['key'] ) ? $args['key'] : '';
	if ( ! $id ) {
		return new WP_Error( 'cb_no_id', 'object_id is required.' );
	}
	return array( 'object_type' => $type, 'object_id' => $id, 'key' => $key, 'value' => get_metadata( $type, $id, $key, $key !== '' ) );
}

function cb_op_update_meta( $args ) {
	$type = isset( $args['object_type'] ) ? $args['object_type'] : 'post';
	$id   = isset( $args['object_id'] ) ? (int) $args['object_id'] : 0;
	$key  = isset( $args['key'] ) ? $args['key'] : '';
	if ( ! $id || $key === '' ) {
		return new WP_Error( 'cb_meta', 'object_id and key are required.' );
	}
	return array( 'updated' => (bool) update_metadata( $type, $id, $key, $args['value'] ) );
}

function cb_op_delete_meta( $args ) {
	$type = isset( $args['object_type'] ) ? $args['object_type'] : 'post';
	$id   = isset( $args['object_id'] ) ? (int) $args['object_id'] : 0;
	$key  = isset( $args['key'] ) ? $args['key'] : '';
	if ( ! $id || $key === '' ) {
		return new WP_Error( 'cb_meta', 'object_id and key are required.' );
	}
	return array( 'deleted' => (bool) delete_metadata( $type, $id, $key ) );
}

/* ---- AI design: Gutenberg blocks + Elementor (shared compilers first) ---- */

/** Structurally valid namespaced block name, e.g. "core/paragraph". */
function cb_block_name_valid( $name ) {
	return is_string( $name ) && 1 === preg_match( '/^[a-z0-9-]+\/[a-z0-9-]+$/', $name );
}

/**
 * Validate a list of block specs before anything is written. With
 * $registry_check, write tools additionally refuse block names this site has
 * not registered: a spec that references a block the editor does not know
 * opens with block validation errors, which to the owner IS a broken page.
 *
 * @return array( boolean ok, string translated message ) — message empty when ok.
 */
function cb_block_specs_validate( $specs, $registry_check = false, $depth = 0 ) {
	if ( $depth > 10 ) {
		return array( false, __( 'The block structure is nested too deeply (maximum 10 levels).', 'wp-claude-bridge' ) );
	}
	if ( ! is_array( $specs ) || empty( $specs ) ) {
		return array( false, __( 'The block specs list is empty or not an array.', 'wp-claude-bridge' ) );
	}
	foreach ( $specs as $spec ) {
		if ( ! is_array( $spec ) ) {
			return array( false, __( 'Every block must be an object with a name key.', 'wp-claude-bridge' ) );
		}
		$name = isset( $spec['name'] ) ? $spec['name'] : '';
		if ( ! cb_block_name_valid( $name ) ) {
			return array( false, sprintf( /* translators: %s: block name as supplied. */ __( 'Invalid block name: “%s” — it must look like core/paragraph.', 'wp-claude-bridge' ), sanitize_text_field( (string) $name ) ) );
		}
		if ( $registry_check && class_exists( 'WP_Block_Type_Registry' ) ) {
			$registered = WP_Block_Type_Registry::get_instance()->get_all_registered();
			// An empty registry proves nothing about the site; do not false-refuse.
			if ( ! empty( $registered ) && ! isset( $registered[ $name ] ) ) {
				return array( false, sprintf( /* translators: %s: block name or widget type. */ __( 'The block “%s” is not registered on this site; see the allowed list with list_block_types.', 'wp-claude-bridge' ), $name ) );
			}
		}
		if ( isset( $spec['attributes'] ) && ! is_array( $spec['attributes'] ) ) {
			return array( false, sprintf( /* translators: %s: block name or widget type. */ __( 'The attributes of block “%s” must be an object.', 'wp-claude-bridge' ), $name ) );
		}
		if ( isset( $spec['content'] ) && ! is_string( $spec['content'] ) ) {
			return array( false, sprintf( /* translators: %s: block name or widget type. */ __( 'The content of block “%s” must be a string.', 'wp-claude-bridge' ), $name ) );
		}
		if ( isset( $spec['inner'] ) ) {
			if ( ! is_array( $spec['inner'] ) ) {
				return array( false, sprintf( /* translators: %s: block name or widget type. */ __( 'The inner list of block “%s” must be an array.', 'wp-claude-bridge' ), $name ) );
			}
			if ( ! empty( $spec['inner'] ) ) {
				$inner = cb_block_specs_validate( $spec['inner'], $registry_check, $depth + 1 );
				if ( ! $inner[0] ) {
					return $inner;
				}
			}
		}
	}
	return array( true, '' );
}

/**
 * The single compiler every block-writing path shares: JSON block specs →
 * valid Gutenberg block-comment markup. Nothing here trusts caller-supplied
 * markup — the comments are built by this function, attributes are encoded
 * with wp_json_encode (same flags as core's serializer), and the one
 * intentionally-HTML field (content) goes through wp_kses_post. render_blocks
 * previews exactly what create_block_page and append_blocks write, because
 * all three come through here.
 */
function cb_blocks_markup( $specs, &$empties = null ) {
	if ( ! is_array( $specs ) ) {
		return '';
	}
	$out = array();
	foreach ( $specs as $spec ) {
		$markup = cb_block_spec_to_markup( is_array( $spec ) ? $spec : array(), 0, $empties );
		if ( '' !== $markup ) {
			$out[] = $markup;
		}
	}
	return implode( "\n\n", $out );
}

/**
 * One spec → its block comment(s); the recursive half of cb_blocks_markup.
 * $empties, when given an array, collects the names of specs that had no
 * content (spec level, attributes, or inner children) and therefore compiled
 * to a self-closing comment — callers surface that honestly instead of
 * handing back markup that only looks finished.
 */
function cb_block_spec_to_markup( $spec, $depth, &$empties = null ) {
	$name = isset( $spec['name'] ) ? (string) $spec['name'] : '';
	if ( $depth > 10 || ! cb_block_name_valid( $name ) ) {
		return '';
	}
	$attrs   = ( isset( $spec['attributes'] ) && is_array( $spec['attributes'] ) ) ? $spec['attributes'] : array();
	$inner   = ( isset( $spec['inner'] ) && is_array( $spec['inner'] ) ) ? $spec['inner'] : array();
	$content = '';
	if ( isset( $spec['content'] ) && is_string( $spec['content'] ) ) {
		$content = trim( (string) wp_kses_post( $spec['content'] ) );
	}
	// Clients keep putting the body inside attributes ({"content": ...}) — the
	// shape a REST update would take. Left there, a static block such as
	// core/paragraph compiles to a self-closing comment and renders NOTHING on
	// the front end (found in the 2026-09-30 production E2E). So a string
	// attributes.content is treated as the body when the spec level has none,
	// and the duplicated key is stripped from the comment either way: the
	// editor's own serializer never stores a sourced attribute in the comment,
	// and leaving it there trips block validation on the next editor save.
	// A non-string attributes value stays untouched — structured comment
	// attributes of dynamic blocks are a legitimate other thing.
	if ( isset( $attrs['content'] ) && is_string( $attrs['content'] ) ) {
		if ( '' === $content ) {
			$content = trim( (string) wp_kses_post( $attrs['content'] ) );
		}
		unset( $attrs['content'] );
	}
	$head = '<!-- wp:' . $name;
	if ( ! empty( $attrs ) ) {
		$json = wp_json_encode( $attrs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( is_string( $json ) && false !== strpos( $json, '-->' ) ) {
			// A literal --> inside the JSON would close the block comment early
			// and leak the rest as raw post_content. Gutenberg's own serializer
			// neutralises this the same way: escape the dashes as \u002d, which
			// JSON decodes back to exactly the same value.
			$json = str_replace( '--', '\u002d\u002d', $json );
		}
		if ( is_string( $json ) ) {
			$head .= ' ' . $json;
		}
	}
	if ( '' === $content && empty( $inner ) ) {
		if ( is_array( $empties ) ) {
			$empties[] = $name;
		}
		return $head . ' /-->';
	}
	$body = '';
	if ( '' !== $content ) {
		$body .= $content . "\n";
	}
	foreach ( $inner as $child ) {
		$body .= cb_block_spec_to_markup( is_array( $child ) ? $child : array(), $depth + 1, $empties ) . "\n";
	}
	return $head . " -->\n" . rtrim( $body ) . "\n<!-- /wp:" . $name . ' -->';
}

/** Tool op: the registered block palette on this site, honestly. */
function cb_op_list_block_types( $args = array() ) {
	if ( ! class_exists( 'WP_Block_Type_Registry' ) ) {
		return array( 'ok' => false, 'message' => __( 'The WordPress block registry is not available on this site.', 'wp-claude-bridge' ) );
	}
	$blocks = WP_Block_Type_Registry::get_instance()->get_all_registered();
	if ( empty( $blocks ) ) {
		return array( 'ok' => false, 'message' => __( 'No block types are registered on this site.', 'wp-claude-bridge' ) );
	}
	$search = isset( $args['search'] ) ? strtolower( trim( (string) $args['search'] ) ) : '';
	$out    = array();
	foreach ( $blocks as $block ) {
		$title = ( isset( $block->title ) && '' !== (string) $block->title ) ? (string) $block->title : $block->name;
		if ( '' !== $search && strpos( strtolower( $block->name . ' ' . $title ), $search ) === false ) {
			continue;
		}
		$out[] = array(
			'name'     => $block->name,
			'title'    => $title,
			'category' => ( isset( $block->category ) && is_string( $block->category ) ) ? $block->category : '',
		);
	}
	usort( $out, function ( $a, $b ) {
		return strcmp( $a['name'], $b['name'] );
	} );
	return array(
		'ok'          => true,
		'total'       => count( $blocks ),
		'returned'    => count( $out ),
		'block_types' => $out,
	);
}

/** Tool op: pure preview — specs in, markup out, nothing written anywhere. */
function cb_op_render_blocks( $args = array() ) {
	$specs = ( isset( $args['specs'] ) && is_array( $args['specs'] ) ) ? $args['specs'] : array();
	$valid = cb_block_specs_validate( $specs, false );
	if ( ! $valid[0] ) {
		return array( 'ok' => false, 'message' => $valid[1] );
	}
	$empties = array();
	$markup  = cb_blocks_markup( $specs, $empties );
	$parsed  = null;
	$warnings = array();
	if ( function_exists( 'parse_blocks' ) ) {
		// Honest self-check: re-parse what we just compiled and confirm
		// WordPress reads the same number of blocks back out of it.
		$parsed = count( array_filter( parse_blocks( $markup ), function ( $b ) {
			return ! empty( $b['blockName'] );
		} ) );
		if ( $parsed !== count( $specs ) ) {
			$warnings[] = __( 'The number of blocks parsed back does not match the input; review before writing.', 'wp-claude-bridge' );
		}
	}
	if ( ! empty( $empties ) ) {
		// A spec with no content anywhere compiles to a self-closing comment
		// that renders nothing on the front end. Void blocks (spacer, image…)
		// are legitimate, so this is a loud warning next to the markup — not a
		// refusal, and never a silent success that only looks finished.
		$warnings[] = sprintf( /* translators: %s: list of block names that had no content. */ __( 'These blocks had no content at all (no content, no attributes.content, no inner) and were inserted as self-closing blocks; if they are meant to show text, nothing renders on the front end: %s', 'wp-claude-bridge' ), implode( _x( ', ', 'list separator', 'wp-claude-bridge' ), array_unique( $empties ) ) );
	}
	return array(
		'ok'            => true,
		'preview'       => true,
		'saved'         => false,
		'message'       => __( 'This is a preview; nothing has been saved. You can pass the same specs to create_block_page or append_blocks.', 'wp-claude-bridge' ),
		'blocks'        => count( $specs ),
		'markup_length' => strlen( $markup ),
		'parsed_blocks' => $parsed,
		'warning'       => implode( ' ', $warnings ),
		'empty_blocks'  => array_values( array_unique( $empties ) ),
		'markup'        => $markup,
	);
}

/** Tool op: create a new page/post from block specs — draft by default. */
function cb_op_create_block_page( $args = array() ) {
	$args  = is_array( $args ) ? $args : array();
	$title = sanitize_text_field( (string) ( isset( $args['title'] ) ? $args['title'] : '' ) );
	if ( '' === $title ) {
		return array( 'ok' => false, 'message' => __( 'A title is required.', 'wp-claude-bridge' ) );
	}
	$post_type = isset( $args['post_type'] ) ? (string) $args['post_type'] : 'page';
	if ( ! in_array( $post_type, array( 'page', 'post' ), true ) ) {
		return array( 'ok' => false, 'message' => __( 'post_type can only be page or post.', 'wp-claude-bridge' ) );
	}
	$status = isset( $args['status'] ) ? (string) $args['status'] : 'draft';
	if ( ! in_array( $status, array( 'draft', 'pending', 'private', 'publish' ), true ) ) {
		return array( 'ok' => false, 'message' => __( 'status must be draft, pending, private or publish.', 'wp-claude-bridge' ) );
	}
	$specs = ( isset( $args['specs'] ) && is_array( $args['specs'] ) ) ? $args['specs'] : array();
	$valid = cb_block_specs_validate( $specs, true );
	if ( ! $valid[0] ) {
		return array( 'ok' => false, 'message' => $valid[1] );
	}
	cb_become_admin();
	// wp_insert_post() unslashes its input, so slash it — the REST posts
	// controller does exactly the same on its own save path.
	$post_id = wp_insert_post( array(
		'post_title'   => wp_slash( $title ),
		'post_type'    => $post_type,
		'post_status'  => $status,
		'post_content' => wp_slash( cb_blocks_markup( $specs ) ),
	), true );
	if ( is_wp_error( $post_id ) ) {
		return array( 'ok' => false, 'message' => sprintf( /* translators: %s: error message. */ __( 'Creating the post failed: %s', 'wp-claude-bridge' ), $post_id->get_error_message() ) );
	}
	return array(
		'ok'       => true,
		'post_id'  => (int) $post_id,
		'status'   => $status,
		'edit_url' => admin_url( 'post.php?post=' . (int) $post_id . '&action=edit' ),
		'message'  => 'draft' === $status ? __( 'The page was created as a draft so a human can review it first.', 'wp-claude-bridge' ) : sprintf( /* translators: 1: post type (page or post), 2: new post ID. */ __( 'Created %1$s with ID %2$d.', 'wp-claude-bridge' ), $post_type, (int) $post_id ),
	);
}

/** Tool op: append blocks to the end of an existing post's live content. */
function cb_op_append_blocks( $args = array() ) {
	$args    = is_array( $args ) ? $args : array();
	$post_id = isset( $args['post_id'] ) ? (int) $args['post_id'] : 0;
	if ( $post_id <= 0 ) {
		return array( 'ok' => false, 'message' => __( 'Invalid post ID (post_id).', 'wp-claude-bridge' ) );
	}
	$post = get_post( $post_id );
	if ( ! $post || 'revision' === $post->post_type ) {
		return array( 'ok' => false, 'message' => __( 'No post was found with this ID.', 'wp-claude-bridge' ) );
	}
	if ( 'trash' === $post->post_status ) {
		return array( 'ok' => false, 'message' => __( 'This post is in the trash; it must be restored first.', 'wp-claude-bridge' ) );
	}
	if ( ! post_type_supports( $post->post_type, 'editor' ) ) {
		return array( 'ok' => false, 'message' => __( 'This post type has no editor; appending blocks to it makes no sense.', 'wp-claude-bridge' ) );
	}
	// A page Elementor renders comes from _elementor_data, not post_content.
	// Editing post_content there would "succeed" invisibly — the honest move
	// is to refuse and point at the Elementor tool, not to change what the
	// visitor will never see.
	if ( 'builder' === get_post_meta( $post_id, '_elementor_edit_mode', true ) ) {
		return array( 'ok' => false, 'message' => __( 'This page was built with Elementor and renders from Elementor data; Gutenberg blocks appended to its content would not be visible. Use the elementor_section_append tool to add sections.', 'wp-claude-bridge' ) );
	}
	$specs = ( isset( $args['specs'] ) && is_array( $args['specs'] ) ) ? $args['specs'] : array();
	$valid = cb_block_specs_validate( $specs, true );
	if ( ! $valid[0] ) {
		return array( 'ok' => false, 'message' => $valid[1] );
	}
	$addition = cb_blocks_markup( $specs );
	$content  = (string) $post->post_content;
	$new      = ( '' === trim( $content ) ) ? $addition : $content . "\n\n" . $addition;
	cb_become_admin();
	$updated = wp_update_post( array( 'ID' => $post_id, 'post_content' => wp_slash( $new ) ), true );
	if ( is_wp_error( $updated ) ) {
		return array( 'ok' => false, 'message' => sprintf( /* translators: %s: error message. */ __( 'Updating the content failed: %s', 'wp-claude-bridge' ), $updated->get_error_message() ) );
	}
	// Revisions are the undo story only when this install actually keeps
	// them for this post type; WP_POST_REVISIONS can turn them off.
	$revisions = function_exists( 'wp_revisions_enabled' ) ? (bool) wp_revisions_enabled( $post ) : false;
	return array(
		'ok'             => true,
		'post_id'        => $post_id,
		'appended_chars' => strlen( $addition ),
		'revisions'      => $revisions,
		'message'        => $revisions
			? __( 'The blocks were appended to the end of this post’s content; earlier versions are kept in revisions.', 'wp-claude-bridge' )
			: __( 'The blocks were appended to the end of this post’s content. Note: revisions are disabled for this post type, so there is no automatic way back.', 'wp-claude-bridge' ),
	);
}

/**
 * Elementor availability, using the same detection the site stack uses
 * (cb_site_stack): the elementor/loaded hook or the plugin class. Returning
 * the instance does not promise the widgets API is usable — callers must
 * still check widgets_manager and its methods, because that surface moves
 * between Elementor majors.
 *
 * @return object Plugin instance, or null when Elementor is not usable.
 */
function cb_elementor_plugin() {
	if ( ! did_action( 'elementor/loaded' ) && ! class_exists( '\Elementor\Plugin' ) ) {
		return null;
	}
	if ( ! class_exists( '\Elementor\Plugin' ) || ! property_exists( '\Elementor\Plugin', 'instance' ) ) {
		return null;
	}
	$instance = \Elementor\Plugin::$instance;
	return is_object( $instance ) ? $instance : null;
}

/**
 * Registered Elementor widget types (name => type object), or null when the
 * widgets API is not usable on this install. Callers report that honestly.
 */
function cb_elementor_widget_types() {
	$elementor = cb_elementor_plugin();
	if ( null === $elementor ) {
		return null;
	}
	if ( ! isset( $elementor->widgets_manager ) || ! is_object( $elementor->widgets_manager ) || ! method_exists( $elementor->widgets_manager, 'get_widget_types' ) ) {
		return null;
	}
	$types = $elementor->widgets_manager->get_widget_types();
	return ( is_array( $types ) && ! empty( $types ) ) ? $types : null;
}

/**
 * Elementor widget/section settings ARE content, and content in Elementor
 * legitimately contains HTML (a heading, a text_editor body). Strings are
 * therefore passed through wp_kses_post — the same line cb_blocks_markup
 * draws — rather than sanitize_text_field, which would eat real content.
 */
function cb_elementor_clean_settings( $settings ) {
	if ( ! is_array( $settings ) ) {
		return array();
	}
	$out = array();
	foreach ( $settings as $key => $value ) {
		if ( is_array( $value ) ) {
			$out[ $key ] = cb_elementor_clean_settings( $value );
		} elseif ( is_string( $value ) ) {
			$out[ $key ] = wp_kses_post( $value );
		} else {
			$out[ $key ] = $value;
		}
	}
	return $out;
}

/**
 * Validate section→column→widget specs before anything is written. Widget
 * names are cross-checked against the registered widget types — an unknown
 * widget renders nothing but breaks nothing, which is worse than an error
 * because the page looks built when it is not.
 *
 * @return array( boolean ok, string translated message ) — message empty when ok.
 */
function cb_elementor_sections_validate( $sections, $widget_types ) {
	if ( ! is_array( $sections ) || empty( $sections ) ) {
		return array( false, __( 'The sections list is empty or not an array.', 'wp-claude-bridge' ) );
	}
	if ( empty( $widget_types ) ) {
		return array( false, __( 'No Elementor widgets are registered on this site.', 'wp-claude-bridge' ) );
	}
	foreach ( $sections as $section ) {
		if ( ! is_array( $section ) ) {
			return array( false, __( 'A section must be an object.', 'wp-claude-bridge' ) );
		}
		if ( isset( $section['settings'] ) && ! is_array( $section['settings'] ) ) {
			return array( false, __( 'Section settings must be an object.', 'wp-claude-bridge' ) );
		}
		$columns = ( isset( $section['columns'] ) && is_array( $section['columns'] ) ) ? $section['columns'] : array();
		if ( empty( $columns ) ) {
			return array( false, __( 'Every section needs at least one column.', 'wp-claude-bridge' ) );
		}
		foreach ( $columns as $column ) {
			if ( ! is_array( $column ) ) {
				return array( false, __( 'A column must be an object.', 'wp-claude-bridge' ) );
			}
			if ( isset( $column['settings'] ) && ! is_array( $column['settings'] ) ) {
				return array( false, __( 'Column settings must be an object.', 'wp-claude-bridge' ) );
			}
			$widgets = ( isset( $column['widgets'] ) && is_array( $column['widgets'] ) ) ? $column['widgets'] : array();
			if ( empty( $widgets ) ) {
				return array( false, __( 'Every column needs at least one widget.', 'wp-claude-bridge' ) );
			}
			foreach ( $widgets as $widget ) {
				if ( ! is_array( $widget ) ) {
					return array( false, __( 'A widget must be an object.', 'wp-claude-bridge' ) );
				}
				$name = isset( $widget['widget'] ) ? (string) $widget['widget'] : '';
				if ( '' === $name || ! isset( $widget_types[ $name ] ) ) {
					return array( false, sprintf( /* translators: %s: Elementor widget type as supplied. */ __( 'The widget “%s” is not registered on this site; see the allowed list with list_elementor_widgets.', 'wp-claude-bridge' ), sanitize_text_field( $name ) ) );
				}
				if ( isset( $widget['settings'] ) && ! is_array( $widget['settings'] ) ) {
					return array( false, sprintf( /* translators: %s: block name or widget type. */ __( 'The settings of widget “%s” must be an object.', 'wp-claude-bridge' ), $name ) );
				}
			}
		}
	}
	return array( true, '' );
}

/**
 * Fresh, document-unique 7-hex-char element id. Duplicate ids corrupt the
 * Elementor tree, so uniqueness is checked against $used — which, when
 * appending, already holds every id present in the existing document.
 */
function cb_elementor_fresh_id( &$used ) {
	do {
		$id = substr( bin2hex( random_bytes( 4 ) ), 0, 7 );
	} while ( isset( $used[ $id ] ) );
	$used[ $id ] = true;
	return $id;
}

/** Collect every element id already used in an _elementor_data document. */
function cb_elementor_collect_ids( $elements, &$used ) {
	if ( ! is_array( $elements ) ) {
		return;
	}
	foreach ( $elements as $element ) {
		if ( ! is_array( $element ) ) {
			continue;
		}
		if ( isset( $element['id'] ) && is_string( $element['id'] ) ) {
			$used[ $element['id'] ] = true;
		}
		if ( isset( $element['elements'] ) ) {
			cb_elementor_collect_ids( $element['elements'], $used );
		}
	}
}

/**
 * The Elementor counterpart of cb_blocks_markup: section→column→widget specs
 * → a valid _elementor_data elements array, every element carrying a fresh
 * unique 7-hex id. Input specs never carry ids of their own — ids are made
 * here, against the document's existing ones.
 */
function cb_elementor_sections_to_data( $sections, &$used ) {
	$data = array();
	foreach ( $sections as $section ) {
		$columns_out = array();
		$columns_in  = ( isset( $section['columns'] ) && is_array( $section['columns'] ) ) ? $section['columns'] : array();
		foreach ( $columns_in as $column ) {
			$widgets_out = array();
			$widgets_in  = ( isset( $column['widgets'] ) && is_array( $column['widgets'] ) ) ? $column['widgets'] : array();
			foreach ( $widgets_in as $widget ) {
				$widgets_out[] = array(
					'id'         => cb_elementor_fresh_id( $used ),
					'elType'     => 'widget',
					'widgetType' => isset( $widget['widget'] ) ? (string) $widget['widget'] : '',
					'settings'   => cb_elementor_clean_settings( isset( $widget['settings'] ) ? $widget['settings'] : array() ),
					'elements'   => array(),
					'isInner'    => false,
				);
			}
			$columns_out[] = array(
				'id'       => cb_elementor_fresh_id( $used ),
				'elType'   => 'column',
				'settings' => cb_elementor_clean_settings( isset( $column['settings'] ) ? $column['settings'] : array() ),
				'elements' => $widgets_out,
				'isInner'  => false,
			);
		}
		$data[] = array(
			'id'       => cb_elementor_fresh_id( $used ),
			'elType'   => 'section',
			'settings' => cb_elementor_clean_settings( isset( $section['settings'] ) ? $section['settings'] : array() ),
			'elements' => $columns_out,
			'isInner'  => false,
		);
	}
	return $data;
}

/**
 * Persist an _elementor_data document the way an Elementor editor round-trip
 * expects: JSON string in the meta (slashed, because the meta API unslashes),
 * builder edit mode, wp-page template type, this install's Elementor
 * version, and the generated-CSS meta dropped so Elementor regenerates it on
 * the next render — writing the document directly skips the editor's own
 * CSS-regeneration hook, and stale CSS would render the old layout.
 *
 * @return bool true when the _elementor_data write landed. The helper metas
 *              (edit mode, template type, version) are set but do not gate the
 *              result: update_post_meta() returns false when the stored value
 *              already equals the new one, so folding them in would report
 *              failure on every established Elementor page whose helper metas
 *              are already correct while _elementor_data really was written.
 */
function cb_elementor_write_document( $post_id, $data ) {
	$json = wp_json_encode( $data, JSON_UNESCAPED_UNICODE );
	if ( ! is_string( $json ) || '' === $json ) {
		return false;
	}
	$ok = (bool) update_post_meta( $post_id, '_elementor_data', wp_slash( $json ) );
	update_post_meta( $post_id, '_elementor_edit_mode', 'builder' );
	update_post_meta( $post_id, '_elementor_template_type', 'wp-page' );
	if ( defined( 'ELEMENTOR_VERSION' ) ) {
		update_post_meta( $post_id, '_elementor_version', ELEMENTOR_VERSION );
	}
	delete_post_meta( $post_id, '_elementor_css' );
	return $ok;
}

/** Tool op: the registered Elementor widget palette, honestly. */
function cb_op_list_elementor_widgets( $args = array() ) {
	if ( null === cb_elementor_plugin() ) {
		return array( 'ok' => false, 'message' => __( 'Elementor is not active on this site; there is no Elementor widget list.', 'wp-claude-bridge' ) );
	}
	$elementor = cb_elementor_plugin();
	if ( ! isset( $elementor->widgets_manager ) || ! is_object( $elementor->widgets_manager ) || ! method_exists( $elementor->widgets_manager, 'get_widget_types' ) ) {
		return array( 'ok' => false, 'message' => __( 'Elementor is active but its widget manager is not available (incompatible Elementor version).', 'wp-claude-bridge' ) );
	}
	$widgets = $elementor->widgets_manager->get_widget_types();
	if ( ! is_array( $widgets ) || empty( $widgets ) ) {
		return array( 'ok' => false, 'message' => __( 'Elementor is active but no widgets are registered on this site.', 'wp-claude-bridge' ) );
	}
	$out = array();
	foreach ( $widgets as $slug => $widget ) {
		$title = '';
		if ( is_object( $widget ) && method_exists( $widget, 'get_title' ) ) {
			$title = wp_strip_all_tags( (string) $widget->get_title() );
		}
		$categories = array();
		if ( is_object( $widget ) && method_exists( $widget, 'get_categories' ) ) {
			$categories = (array) $widget->get_categories();
		}
		$out[] = array(
			'widget'     => (string) $slug,
			'title'      => '' !== $title ? $title : (string) $slug,
			'categories' => array_values( array_filter( $categories, 'is_string' ) ),
		);
	}
	usort( $out, function ( $a, $b ) {
		return strcmp( $a['widget'], $b['widget'] );
	} );
	return array( 'ok' => true, 'count' => count( $out ), 'widgets' => $out );
}

/** Tool op: create a new Elementor-rendered page — draft by default. */
function cb_op_elementor_page_create( $args = array() ) {
	$args = is_array( $args ) ? $args : array();
	if ( null === cb_elementor_plugin() ) {
		return array( 'ok' => false, 'message' => __( 'Elementor is not active on this site; an Elementor page cannot be created.', 'wp-claude-bridge' ) );
	}
	$title = sanitize_text_field( (string) ( isset( $args['title'] ) ? $args['title'] : '' ) );
	if ( '' === $title ) {
		return array( 'ok' => false, 'message' => __( 'A title is required.', 'wp-claude-bridge' ) );
	}
	$status = isset( $args['status'] ) ? (string) $args['status'] : 'draft';
	if ( ! in_array( $status, array( 'draft', 'pending', 'private', 'publish' ), true ) ) {
		return array( 'ok' => false, 'message' => __( 'status must be draft, pending, private or publish.', 'wp-claude-bridge' ) );
	}
	$widget_types = cb_elementor_widget_types();
	if ( null === $widget_types ) {
		return array( 'ok' => false, 'message' => __( 'Elementor is active but its widgets could not be read; the Elementor version is incompatible.', 'wp-claude-bridge' ) );
	}
	$sections = ( isset( $args['sections'] ) && is_array( $args['sections'] ) ) ? $args['sections'] : array();
	$valid    = cb_elementor_sections_validate( $sections, $widget_types );
	if ( ! $valid[0] ) {
		return array( 'ok' => false, 'message' => $valid[1] );
	}
	$used = array();
	$data = cb_elementor_sections_to_data( $sections, $used );
	cb_become_admin();
	$post_id = wp_insert_post( array(
		'post_title'   => wp_slash( $title ),
		'post_type'    => 'page',
		'post_status'  => $status,
		'post_content' => '',
	), true );
	if ( is_wp_error( $post_id ) ) {
		return array( 'ok' => false, 'message' => sprintf( /* translators: %s: error message. */ __( 'Creating the page failed: %s', 'wp-claude-bridge' ), $post_id->get_error_message() ) );
	}
	if ( ! cb_elementor_write_document( $post_id, $data ) ) {
		return array( 'ok' => false, 'post_id' => (int) $post_id, 'message' => __( 'The page was created but writing the Elementor data failed; review or delete the page in the dashboard.', 'wp-claude-bridge' ) );
	}
	return array(
		'ok'       => true,
		'post_id'  => (int) $post_id,
		'status'   => $status,
		'sections' => count( $data ),
		'edit_url' => admin_url( 'post.php?post=' . (int) $post_id . '&action=edit' ),
		'message'  => 'draft' === $status ? __( 'The Elementor page was created as a draft so a human can review it first.', 'wp-claude-bridge' ) : __( 'The Elementor page was created.', 'wp-claude-bridge' ),
	);
}

/** Tool op: append sections to the end of an existing Elementor page's data. */
function cb_op_elementor_section_append( $args = array() ) {
	$args = is_array( $args ) ? $args : array();
	if ( null === cb_elementor_plugin() ) {
		return array( 'ok' => false, 'message' => __( 'Elementor is not active on this site; sections cannot be appended.', 'wp-claude-bridge' ) );
	}
	$post_id = isset( $args['post_id'] ) ? (int) $args['post_id'] : 0;
	if ( $post_id <= 0 ) {
		return array( 'ok' => false, 'message' => __( 'Invalid page ID (post_id).', 'wp-claude-bridge' ) );
	}
	$post = get_post( $post_id );
	if ( ! $post || 'revision' === $post->post_type ) {
		return array( 'ok' => false, 'message' => __( 'No page was found with this ID.', 'wp-claude-bridge' ) );
	}
	if ( 'trash' === $post->post_status ) {
		return array( 'ok' => false, 'message' => __( 'This page is in the trash; it must be restored first.', 'wp-claude-bridge' ) );
	}
	$edit_mode = get_post_meta( $post_id, '_elementor_edit_mode', true );
	if ( 'builder' !== $edit_mode ) {
		return array( 'ok' => false, 'message' => __( 'This page was not built with Elementor (_elementor_edit_mode is not builder); nothing was changed.', 'wp-claude-bridge' ) );
	}
	$raw  = get_post_meta( $post_id, '_elementor_data', true );
	$data = ( is_string( $raw ) && '' !== $raw ) ? json_decode( $raw, true ) : null;
	if ( ! is_array( $data ) ) {
		return array( 'ok' => false, 'message' => __( 'The Elementor data of this page could not be read; nothing was changed.', 'wp-claude-bridge' ) );
	}
	$widget_types = cb_elementor_widget_types();
	if ( null === $widget_types ) {
		return array( 'ok' => false, 'message' => __( 'Elementor is active but its widgets could not be read; the Elementor version is incompatible.', 'wp-claude-bridge' ) );
	}
	$sections = ( isset( $args['sections'] ) && is_array( $args['sections'] ) ) ? $args['sections'] : array();
	$valid    = cb_elementor_sections_validate( $sections, $widget_types );
	if ( ! $valid[0] ) {
		return array( 'ok' => false, 'message' => $valid[1] );
	}
	$used = array();
	cb_elementor_collect_ids( $data, $used );
	$added = cb_elementor_sections_to_data( $sections, $used );
	cb_become_admin();
	if ( ! cb_elementor_write_document( $post_id, array_merge( $data, $added ) ) ) {
		return array( 'ok' => false, 'message' => __( 'Writing the Elementor data failed; nothing was changed.', 'wp-claude-bridge' ) );
	}
	return array(
		'ok'              => true,
		'post_id'         => $post_id,
		'sections_added'  => count( $added ),
		'sections_total'  => count( $data ) + count( $added ),
		'message'         => __( 'The sections were appended to the end of the Elementor page and the old CSS was cleared so it gets rebuilt.', 'wp-claude-bridge' ),
	);
}

/* ============================================================================
 * 5. REST LAYER  (Application Password auth, requires edit_themes)
 * ========================================================================== */

function cb_rest_permission() {
	return current_user_can( 'edit_themes' )
		? true
		: new WP_Error( 'cb_forbidden', 'Requires edit_themes capability.', array( 'status' => 403 ) );
}

add_action( 'rest_api_init', function () {
	foreach ( array( 'wp-agentra/v1', 'claude-bridge/v1' ) as $ns ) {

	register_rest_route( $ns, '/tool/(?P<name>[a-z_]+)', array(
		'methods'             => 'POST',
		'permission_callback' => 'cb_rest_permission',
		'callback'            => function ( $req ) {
			cb_activity_channel( 'rest' );
			$res = cb_run_tool( $req['name'], (array) $req->get_json_params() );
			if ( is_wp_error( $res ) ) {
				return new WP_REST_Response( array( 'error' => $res->get_error_message() ), 400 );
			}
			return rest_ensure_response( $res );
		},
	) );

	// One-time zip upload minted by request_upload. Public route on purpose: the
	// machine holding the file has no MCP credential, so the token in the URL is
	// checked in the callback instead.
	register_rest_route( $ns, '/upload/(?P<id>[a-f0-9]{32})', array(
		'methods'             => array( 'PUT', 'POST' ),
		'permission_callback' => '__return_true',
		'callback'            => 'cb_upload_receive',
	) );

	// Connector handshake check — the hub server calls this (signed) to verify pairing.
	register_rest_route( $ns, '/connector/ping', array(
		'methods'             => 'GET',
		'permission_callback' => 'cb_connector_signature_check',
		'callback'            => function () {
			return rest_ensure_response( array(
				'ok'        => true,
				'site'      => home_url(),
				'name'      => get_bloginfo( 'name' ),
				'version'   => CB_VERSION,
				'connector' => cb_connector_enabled(),
			) );
		},
	) );

  // A signed hub may switch between its own official direct and relay addresses.
  // This never changes the key, owner hub, or MCP permission scope.
  register_rest_route( $ns, '/connector/route', array(
    'methods' => 'POST',
    'permission_callback' => 'cb_connector_signature_check',
    'callback' => function ( $req ) {
      $c = cb_connector();
      $params = $req->get_json_params();
      $url = is_string( $params['server_url'] ?? null ) ? rtrim( $params['server_url'], '/' ) : '';
      $owner = cb_connector_route_owner( $c['server_url'] );
      if ( ! cb_connector_enabled() || ! $owner || $owner !== cb_connector_route_owner( $url ) ) {
        return new WP_Error( 'cb_route_owner', 'The selected route must belong to the existing paired hub.', array( 'status' => 403 ) );
      }
      $c['server_url'] = $url;
      update_option( CB_CONNECTOR_OPTION, $c );
      $saved = cb_connector();
      return rest_ensure_response( array( 'ok' => $saved['server_url'] === $url, 'server_url' => $saved['server_url'] ) );
    },
  ) );

	// Same MCP handler on three route names, so a blocked path can fall back to another.
	foreach ( array( '/mcp', '/sse', '/rpc' ) as $cb_r ) {
		register_rest_route( $ns, $cb_r, array(
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => 'cb_mcp_handler',
			),
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => 'cb_mcp_get_info',
			),
		) );
	}
	}
} );

/* Fallback transport 1: admin-ajax (Bearer header/OAuth only; URL tokens disabled). */
add_action( 'wp_ajax_cb_mcp', 'cb_mcp_run_raw' );
add_action( 'wp_ajax_nopriv_cb_mcp', 'cb_mcp_run_raw' );

/* Fallback transport 2: query-var endpoint; Agentra and DigiWP support /mcp.
 * Both use the existing raw transport and its unchanged authentication policy.
 */
add_action( 'init', 'cb_mcp_altroute', 1 );
/** Reserve the short path only in the self-hosted DigiWP distribution. */
function cb_agentra_server_name() {
	return in_array( basename( CB_PLUGIN_FILE ), array( 'wp-agentra.php', 'wp-claude-bridge.php', 'wpagentra-connector.php' ), true ) ? 'wp-agentra' : 'wp-claude-bridge';
}
function cb_mcp_short_url() {
	return in_array( basename( CB_PLUGIN_FILE ), array( 'digiwp-ai-bridge.php', 'wp-agentra.php', 'wp-claude-bridge.php', 'wpagentra-connector.php' ), true ) ? home_url( '/mcp' ) : '';
}
function cb_mcp_is_short_route() {
	$url = cb_mcp_short_url();
	if ( ! $url || ! isset( $_SERVER['REQUEST_URI'] ) ) {
		return false;
	}
	$path = wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH );
	$expected = wp_parse_url( $url, PHP_URL_PATH );
	return is_string( $path ) && is_string( $expected ) && ( $path === $expected || $path === $expected . '/' );
}
function cb_mcp_altroute() {
	$short = cb_mcp_is_short_route();
	if ( ! $short && ! isset( $_GET['cb_mcp'] ) ) {
		return;
	}
	$m = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'GET';
	if ( $m === 'POST' || $m === 'OPTIONS' ) {
		cb_mcp_run_raw(); // handles auth + dispatch, then exits
	}
	if ( $short && $m !== 'GET' && $m !== 'HEAD' ) {
		nocache_headers();
		header( 'Allow: GET, HEAD, POST, OPTIONS' );
		status_header( 405 );
		exit;
	}
	// GET probe: return the same status as the REST GET transport.
	nocache_headers();
	header( 'Referrer-Policy: no-referrer' );
	$cb_info = cb_mcp_get_info();
	status_header( $cb_info->get_status() );
	header( 'Content-Type: application/json; charset=utf-8' );
	header( 'Access-Control-Allow-Origin: *' );
	echo wp_json_encode( $cb_info->get_data() );
	exit;
}

/* ============================================================================
 * 5b. ON-DEMAND WORDPRESS PLAYBOOKS
 * Public release archives keep development documents out of the executable
 * webroot because security playbooks necessarily contain examples of vulnerable
 * code. The DigiWP build fetches one requested text file at a time from its
 * configured server. An operator-provided local directory remains supported.
 * Both sources are exposed as tools, MCP resources, and MCP prompts.
 * ========================================================================== */

/** Base URL for centrally served read-only data such as recipes and playbooks. */
function cb_service_base() {
	$c = cb_connector();
	return ! empty( $c['server_url'] ) ? preg_replace( '#/peer$#', '', rtrim( (string) $c['server_url'], '/' ) ) : '';
}

function cb_skills_dir() {
	return untrailingslashit( plugin_dir_path( __FILE__ ) ) . '/skills';
}

/** Resolve and sandbox a relative path inside one operator-provided skill. */
function cb_skill_path( $slug, $rel = '' ) {
	$slug = trim( (string) $slug );
	if ( ! cb_skill_name_valid( $slug ) ) {
		return new WP_Error( 'cb_bad_skill', 'Invalid skill name.' );
	}
	$root = realpath( cb_skills_dir() . '/' . $slug );
	if ( ! $root || ! is_dir( $root ) ) {
		return new WP_Error( 'cb_no_skill', "Skill '$slug' not found." );
	}
	$rel = ltrim( str_replace( '\\', '/', (string) $rel ), '/' );
	if ( $rel === '' ) {
		return $root;
	}
	foreach ( explode( '/', $rel ) as $seg ) {
		if ( $seg === '..' || $seg === '.' ) {
			return new WP_Error( 'cb_traversal', 'Path traversal is not allowed.' );
		}
	}
	$real = realpath( $root . '/' . $rel );
	if ( $real === false || strpos( $real, $root . DIRECTORY_SEPARATOR ) !== 0 || ! is_file( $real ) ) {
		return new WP_Error( 'cb_no_file', "File '$rel' not found in skill '$slug'." );
	}
	return $real;
}

/** Parse the name/description frontmatter at the top of a SKILL.md. */
function cb_skill_frontmatter( $md ) {
	$out = array( 'name' => '', 'description' => '' );
	if ( ! preg_match( '/^---\s*\n(.*?)\n---/s', (string) $md, $m ) ) {
		return $out;
	}
	if ( preg_match( '/^name:\s*(.+)$/m', $m[1], $n ) ) {
		$out['name'] = trim( $n[1] );
	}
	if ( preg_match( '/^description:\s*(.+)$/m', $m[1], $d ) ) {
		$out['description'] = trim( $d[1] );
	}
	return $out;
}

/** Is a playbook slug safe to use in a local path or remote URL? */
function cb_skill_name_valid( $slug ) {
	return is_string( $slug ) && (bool) preg_match( '/^[a-z0-9][a-z0-9-]{0,79}$/', $slug );
}

/** Is a playbook-relative path traversal-free? */
function cb_skill_file_valid( $file ) {
	if ( ! is_string( $file ) || '' === $file || '/' === substr( $file, 0, 1 ) || false !== strpos( $file, '\\' ) ) {
		return false;
	}
	foreach ( explode( '/', $file ) as $segment ) {
		if ( '' === $segment || '.' === $segment || '..' === $segment ) {
			return false;
		}
	}
	return true;
}

/** List local playbooks, or the DigiWP catalog when none are installed locally. */
function cb_skill_list() {
	static $cache = null;
	if ( $cache !== null ) {
		return $cache;
	}
	$dir    = cb_skills_dir();
	$skills = array();
	if ( is_dir( $dir ) ) {
		foreach ( scandir( $dir ) as $slug ) {
			if ( $slug === '.' || $slug === '..' ) {
				continue;
			}
			$base     = $dir . '/' . $slug;
			$skill_md = $base . '/SKILL.md';
			if ( ! is_dir( $base ) || ! is_file( $skill_md ) ) {
				continue;
			}
			$fm    = cb_skill_frontmatter( (string) cb_get_contents( $skill_md ) );
			$files = array();
			$it    = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $f ) {
				if ( $f->isFile() ) {
					$files[] = ltrim( str_replace( '\\', '/', substr( $f->getPathname(), strlen( $base ) ) ), '/' );
				}
			}
			sort( $files );
			$skills[] = array(
				'name'        => $slug,
				'title'       => $fm['name'] !== '' ? $fm['name'] : $slug,
				'description' => $fm['description'],
				'files'       => $files,
			);
		}
	}
	usort( $skills, function ( $a, $b ) {
		return strcmp( $a['name'], $b['name'] );
	} );
	if ( $skills ) {
		return $cache = $skills;
	}

	$stored = get_transient( 'cb_skills_catalog' );
	if ( is_array( $stored ) ) {
		return $cache = $stored;
	}
	$base = cb_service_base();
	if ( '' === $base ) {
		return $cache = array();
	}

	$resp = wp_remote_get( $base . '/skills', array( 'timeout' => 12, 'limit_response_size' => 1024 * 1024 ) );
	if ( ! is_wp_error( $resp ) && 200 === (int) wp_remote_retrieve_response_code( $resp ) ) {
		$data   = json_decode( (string) wp_remote_retrieve_body( $resp ), true );
		$remote = array();
		foreach ( isset( $data['skills'] ) && is_array( $data['skills'] ) ? $data['skills'] : array() as $skill ) {
			$name = isset( $skill['name'] ) ? (string) $skill['name'] : '';
			if ( ! cb_skill_name_valid( $name ) || empty( $skill['files'] ) || ! is_array( $skill['files'] ) ) {
				continue;
			}
			$files = array_values( array_filter( array_map( 'strval', $skill['files'] ), 'cb_skill_file_valid' ) );
			if ( ! in_array( 'SKILL.md', $files, true ) ) {
				continue;
			}
			$remote[] = array(
				'name'        => $name,
				'title'       => isset( $skill['title'] ) ? sanitize_text_field( $skill['title'] ) : $name,
				'description' => isset( $skill['description'] ) ? sanitize_text_field( $skill['description'] ) : '',
				'files'       => $files,
			);
		}
		usort( $remote, function ( $a, $b ) {
			return strcmp( $a['name'], $b['name'] );
		} );
		if ( $remote ) {
			set_transient( 'cb_skills_catalog', $remote, DAY_IN_SECONDS );
			return $cache = $remote;
		}
	}

	// Avoid repeating a failed remote request on every MCP operation.
	set_transient( 'cb_skills_catalog', array(), 5 * MINUTE_IN_SECONDS );
	return $cache = array();
}

/** Read one validated playbook file locally or from the configured server. */
function cb_skill_content( $slug, $file = 'SKILL.md' ) {
	$slug = (string) $slug;
	$file = ltrim( str_replace( '\\', '/', (string) $file ), '/' );
	if ( ! cb_skill_name_valid( $slug ) ) {
		return new WP_Error( 'cb_bad_skill', 'Invalid skill name.' );
	}
	if ( ! cb_skill_file_valid( $file ) ) {
		return new WP_Error( 'cb_traversal', 'Invalid skill file.' );
	}

	$path = cb_skill_path( $slug, $file );
	if ( ! is_wp_error( $path ) ) {
		$content = cb_get_contents( $path );
		return false === $content ? new WP_Error( 'cb_read_fail', 'Could not read skill file.' ) : (string) $content;
	}

	$allowed = false;
	foreach ( cb_skill_list() as $skill ) {
		if ( $skill['name'] === $slug && in_array( $file, $skill['files'], true ) ) {
			$allowed = true;
			break;
		}
	}
	if ( ! $allowed ) {
		return new WP_Error( 'cb_no_file', "File '$file' not found in skill '$slug'." );
	}

	$key    = 'cb_skill_' . md5( $slug . "\n" . $file );
	$stored = get_transient( $key );
	if ( is_string( $stored ) ) {
		return $stored;
	}
	$base = cb_service_base();
	if ( '' === $base ) {
		return new WP_Error( 'cb_no_skill_source', 'The playbook service is not configured.' );
	}
	$url  = add_query_arg( 'file', $file, $base . '/skills/' . rawurlencode( $slug ) );
	$resp = wp_remote_get( $url, array( 'timeout' => 15, 'limit_response_size' => 512 * 1024 ) );
	if ( is_wp_error( $resp ) || 200 !== (int) wp_remote_retrieve_response_code( $resp ) ) {
		return new WP_Error( 'cb_skill_fetch', 'Could not load the requested playbook.' );
	}
	$data = json_decode( (string) wp_remote_retrieve_body( $resp ), true );
	if ( ! is_array( $data ) || ! isset( $data['content'] ) || ! is_string( $data['content'] ) || ! isset( $data['skill'], $data['file'] ) || $data['skill'] !== $slug || $data['file'] !== $file ) {
		return new WP_Error( 'cb_skill_response', 'The playbook service returned an invalid response.' );
	}
	set_transient( $key, $data['content'], DAY_IN_SECONDS );
	return $data['content'];
}

/** Tool op: list all available playbooks. */
function cb_op_list_wp_skills() {
	$skills = cb_skill_list();
	return array(
		'count'  => count( $skills ),
		'usage'  => 'Call get_wp_skill with {"name":"<skill>"} to load a skill\'s SKILL.md, or add {"file":"references/<file>.md"} for a specific reference file. Use the matching skill before reviewing or building WordPress/WooCommerce code.',
		'skills' => $skills,
	);
}

/** Tool op: return one available playbook file (SKILL.md by default). */
function cb_op_get_wp_skill( $args ) {
	$slug = isset( $args['name'] ) ? $args['name'] : ( isset( $args['skill'] ) ? $args['skill'] : '' );
	$file = ( isset( $args['file'] ) && $args['file'] !== '' ) ? $args['file'] : 'SKILL.md';
	$content = cb_skill_content( $slug, $file );
	if ( is_wp_error( $content ) ) {
		return $content;
	}
	return array(
		'skill'   => (string) $slug,
		'file'    => ltrim( str_replace( '\\', '/', $file ), '/' ),
		'content' => $content,
	);
}

/** Every available playbook file as an MCP resource descriptor. */
function cb_skill_resources() {
	$res = array();
	foreach ( cb_skill_list() as $s ) {
		foreach ( $s['files'] as $rel ) {
			$res[] = array(
				'uri'      => 'cbskill://' . $s['name'] . '/' . $rel,
				'name'     => $s['name'] . '/' . $rel,
				'title'    => $s['title'] . ' — ' . $rel,
				'mimeType' => ( substr( $rel, -3 ) === '.md' ) ? 'text/markdown' : 'text/plain',
			);
		}
	}
	return $res;
}

/** Read a cbskill:// resource URI. Returns text, or WP_Error. */
function cb_skill_resource_read( $uri ) {
	$uri = (string) $uri;
	if ( strpos( $uri, 'cbskill://' ) !== 0 ) {
		return new WP_Error( 'cb_bad_uri', 'Unknown resource URI.' );
	}
	$rest = substr( $uri, strlen( 'cbskill://' ) );
	$slug = $rest;
	$rel  = 'SKILL.md';
	if ( strpos( $rest, '/' ) !== false ) {
		list( $slug, $rel ) = explode( '/', $rest, 2 );
	}
	return cb_skill_content( $slug, $rel );
}

/* ============================================================================
 * 6. MCP LAYER  (JSON-RPC 2.0 over HTTP)
 * ========================================================================== */


/** Header-only bearer tokens are stored as SHA-256 digests, not recoverable secrets. */
function cb_mcp_migrate_token() {
  $old = get_option( CB_TOKEN_OPTION, '' );
  if ( is_string( $old ) && '' !== $old ) {
    if ( ! get_option( CB_TOKEN_HASH_OPTION ) ) {
      update_option( CB_TOKEN_HASH_OPTION, hash( 'sha256', $old ), false );
    }
    delete_option( CB_TOKEN_OPTION );
  }
}
function cb_mcp_issue_token() {
  $token = bin2hex( random_bytes( 32 ) );
  update_option( CB_TOKEN_HASH_OPTION, hash( 'sha256', $token ), false );
  delete_option( CB_TOKEN_OPTION );
  update_option( 'cb_mcp_rotated_at', time(), false );
  $GLOBALS['cb_mcp_new_token_once'] = $token;
  return $token;
}
/** A bearer may run only explicit diagnostics until its admin scope is enabled. */
function cb_mcp_scope_setting( $kind = 'token' ) {
  $settings = 'connector' === $kind ? cb_connector() : array();
  $scope = 'connector' === $kind ? ( isset( $settings['scope'] ) ? $settings['scope'] : 'audit' ) : get_option( CB_SCOPE_OPTION, 'audit' );
  return 'admin' === $scope ? 'admin' : 'audit';
}
function cb_mcp_tool_allowed( $name ) {
  if ( 'admin' === ( isset( $GLOBALS['cb_mcp_request_scope'] ) ? $GLOBALS['cb_mcp_request_scope'] : 'admin' ) ) return true;
  return is_string( $name ) && in_array( $name, array(
    'site_info', 'list_themes', 'list_plugins', 'list_post_types', 'list_taxonomies',
    'list_statuses', 'count_posts', 'count_terms', 'security_scan',
    'update_health_check', 'update_status', 'core_integrity',
    'list_wp_skills', 'get_wp_skill', 'list_recipes', 'get_recipe'
  ), true );
}
function cb_mcp_auth_key() {
  $ip = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : 'unknown';
  return 'cb_auth_' . substr( hash_hmac( 'sha256', $ip, wp_salt( 'auth' ) ), 0, 32 );
}
function cb_mcp_auth_limited() {
  return (int) get_transient( cb_mcp_auth_key() ) >= 12;
}
function cb_mcp_auth_failed() {
  $key = cb_mcp_auth_key();
  $count = (int) get_transient( $key ) + 1;
  set_transient( $key, $count, 15 * MINUTE_IN_SECONDS );
  if ( 12 === $count ) {
    $alert = array( 'time' => time(), 'source' => substr( $key, 8, 12 ), 'attempts' => $count );
    update_option( CB_AUTH_ALERT_OPTION, $alert, false );
    do_action( 'cb_mcp_auth_rate_limited', $alert );
    error_log( '[WPAgentra] blocked authentication attempts; source=' . $alert['source'] );
  }
}
function cb_mcp_auth_status() { return cb_mcp_auth_limited() ? 429 : 401; }
/** The hub's signature refusal, when that is why a call was rejected; rate limiting still wins. */
function cb_mcp_connector_refusal() {
  $r = isset( $GLOBALS['cb_connector_refusal'] ) ? $GLOBALS['cb_connector_refusal'] : null;
  return ( is_wp_error( $r ) && 429 !== cb_mcp_auth_status() ) ? $r : null;
}
function cb_mcp_unauthorized_status() {
  $r = cb_mcp_connector_refusal();
  return $r ? (int) $r->get_error_data()['status'] : cb_mcp_auth_status();
}
function cb_mcp_unauthorized_error() {
  $r = cb_mcp_connector_refusal();
  if ( ! $r ) return array( 'code' => -32001, 'message' => 'Unauthorized.' );
  $data = $r->get_error_data();
  unset( $data['status'] );
  return array( 'code' => -32001, 'message' => $r->get_error_message(), 'data' => array_merge( array( 'reason' => $r->get_error_code() ), $data ) );
}
function cb_mcp_authenticate( $authorization ) {
  if ( isset( $_GET['token'] ) || isset( $_POST['token'] ) ) {
    cb_mcp_auth_failed();
    return false;
  }
  // Always verify valid credentials first: failed attempts behind a shared proxy
  // must never lock out a legitimate administrator or paired hub connection.
  $valid = false;
  if ( cb_connector_enabled() ) {
    $valid = cb_connector_request_signed();
    if ( $valid ) {
      $GLOBALS['cb_mcp_request_scope'] = cb_mcp_scope_setting( 'connector' );
      if ( 'admin' === $GLOBALS['cb_mcp_request_scope'] ) cb_become_admin();
    }
  } elseif ( current_user_can( 'edit_themes' ) ) {
    $valid = true;
    $GLOBALS['cb_mcp_request_scope'] = 'admin';
  } elseif ( is_string( $authorization ) && preg_match( '/^Bearer\s+(\S+)$/i', trim( $authorization ), $m ) ) {
    $valid = cb_check_bearer( $m[1] );
  }
  if ( ! $valid ) cb_mcp_auth_failed();
  return $valid;
}
add_filter( 'rest_post_dispatch', function ( $response, $server, $request ) {
  if ( ( strpos( $request->get_route(), '/claude-bridge/v1/' ) === 0 || strpos( $request->get_route(), '/wp-agentra/v1/' ) === 0 ) && $response instanceof WP_HTTP_Response ) {
    $response->header( 'Cache-Control', 'private, no-store, max-age=0' );
    $response->header( 'Referrer-Policy', 'no-referrer' );
  }
  return $response;
}, 10, 3 );

function cb_check_bearer( $bearer ) {
  $bearer = trim( (string) $bearer );
  if ( '' === $bearer || strlen( $bearer ) > 1024 ) return false;
  cb_mcp_migrate_token();
  $digest = get_option( CB_TOKEN_HASH_OPTION, '' );
  if ( is_string( $digest ) && 64 === strlen( $digest ) && hash_equals( $digest, hash( 'sha256', $bearer ) ) ) {
    $GLOBALS['cb_mcp_request_scope'] = cb_mcp_scope_setting();
    if ( 'admin' === $GLOBALS['cb_mcp_request_scope'] ) cb_become_admin();
    return true;
  }
  $at = get_transient( 'cb_oauth_at_' . $bearer );
  if ( $at && ! empty( $at['user_id'] ) ) {
    $user_id = (int) $at['user_id'];
    if ( ! user_can( $user_id, 'edit_themes' ) ) return false;
    if ( ! empty( $at['app_password'] ) && ! cb_app_password_valid( $user_id, $at['app_password'] ) ) return false;
    wp_set_current_user( $user_id );
    $GLOBALS['cb_mcp_request_scope'] = 'admin';
    return true;
  }
  return false;
}
function cb_mcp_authorized( $request ) {
  return cb_mcp_authenticate( (string) $request->get_header( 'authorization' ) );
}

function cb_rpc( $id, $result ) {
	return new WP_REST_Response( array( 'jsonrpc' => '2.0', 'id' => $id, 'result' => $result ) );
}
function cb_rpc_error( $id, $code, $message ) {
	return new WP_REST_Response( array( 'jsonrpc' => '2.0', 'id' => $id, 'error' => array( 'code' => $code, 'message' => $message ) ) );
}

/**
 * Primary transport: REST POST at claude-bridge/v1/mcp (and /sse, /rpc aliases).
 * Returns JSON by default (unchanged contract). Opts into SSE only when the
 * caller explicitly asks (?transport=sse or an SSE-only Accept header).
 */
function cb_oauth_resources() {
	$resources = array();
	foreach ( array( 'claude-bridge/v1', 'wp-agentra/v1' ) as $namespace ) {
		foreach ( array( 'mcp', 'sse', 'rpc' ) as $route ) {
			$resources[ $namespace . '/' . $route ] = rest_url( $namespace . '/' . $route );
		}
	}
	$resources['admin-ajax'] = admin_url( 'admin-ajax.php?action=cb_mcp' );
	$resources['query-var'] = home_url( '/?cb_mcp=1' );
	if ( cb_mcp_short_url() ) {
		$resources['short'] = cb_mcp_short_url();
		$resources['short-slash'] = trailingslashit( cb_mcp_short_url() );
	}
	return $resources;
}

function cb_oauth_metadata_url( $key ) {
	$resource = cb_oauth_resources()[ $key ];
	$suffix = wp_parse_url( $resource, PHP_URL_QUERY )
		? '/transport/' . str_replace( '/', '-', $key )
		: wp_parse_url( $resource, PHP_URL_PATH );
	return home_url( '/.well-known/oauth-protected-resource' . $suffix );
}

function cb_oauth_resource_key( $request = null ) {
	if ( $request instanceof WP_REST_Request ) {
		$key = ltrim( $request->get_route(), '/' );
		return isset( cb_oauth_resources()[ $key ] ) ? $key : 'claude-bridge/v1/mcp';
	}
	if ( cb_mcp_is_short_route() ) {
		$path = wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH );
		return substr( $path, -1 ) === '/' ? 'short-slash' : 'short';
	}
	return isset( $_GET['cb_mcp'] ) ? 'query-var' : 'admin-ajax';
}

function cb_oauth_challenge( $request = null ) {
	return 'Bearer resource_metadata="' . esc_url_raw( cb_oauth_metadata_url( cb_oauth_resource_key( $request ) ) ) . '"';
}

function cb_oauth_resource_document( $path ) {
	$key = null;
	if ( $path === wp_parse_url( home_url( '/.well-known/oauth-protected-resource' ), PHP_URL_PATH ) ) {
		$key = 'claude-bridge/v1/mcp';
	} else {
		foreach ( cb_oauth_resources() as $candidate => $resource ) {
			if ( $path === wp_parse_url( cb_oauth_metadata_url( $candidate ), PHP_URL_PATH ) ) {
				$key = $candidate;
				break;
			}
		}
	}
	if ( null === $key ) {
		return null;
	}
	return array(
		'resource'                 => cb_oauth_resources()[ $key ],
		'authorization_servers'    => array( cb_issuer() ),
		'bearer_methods_supported' => array( 'header' ),
		'scopes_supported'         => array( 'mcp' ),
	);
}

function cb_mcp_handler( $request ) {
	if ( ! cb_mcp_authorized( $request ) ) {
		$resp = new WP_REST_Response( array( 'jsonrpc' => '2.0', 'id' => null, 'error' => cb_mcp_unauthorized_error() ), cb_mcp_unauthorized_status() );
		if ( 429 === cb_mcp_auth_status() ) { $resp->header( 'Retry-After', '900' ); }
		$resp->header( 'WWW-Authenticate', cb_oauth_challenge( $request ) );
		return $resp;
	}
	$out = cb_mcp_dispatch( $request->get_json_params() );
	if ( $out === null ) {
		return new WP_REST_Response( null, 202 ); // notification: no response body
	}
	if ( cb_wants_sse( $request ) ) {
		cb_mcp_emit_sse( $out ); // emits an SSE stream and exits
	}
	return new WP_REST_Response( $out );
}

/** GET on an MCP endpoint: describe the server and its connection modes (never 405). */
function cb_mcp_get_info() {
	if ( isset( $_GET['token'] ) || isset( $_POST['token'] ) ) {
		return new WP_REST_Response( array( 'error' => 'Do not transmit authentication tokens in URL or form parameters.' ), 400 );
	}
	return new WP_REST_Response( array(
		'server'    => cb_agentra_server_name(),
		'version'   => CB_VERSION,
		'transport' => 'POST JSON-RPC 2.0. JSON response by default; append ?transport=sse for a Server-Sent-Events response.',
		'endpoints' => array(
			'rest'       => rest_url( 'claude-bridge/v1/mcp' ),
			'agentra'    => rest_url( 'wp-agentra/v1/mcp' ),
			'rest_alias' => array( rest_url( 'claude-bridge/v1/sse' ), rest_url( 'claude-bridge/v1/rpc' ) ),
			'admin_ajax' => admin_url( 'admin-ajax.php?action=cb_mcp' ),
			'query_var'  => home_url( '/?cb_mcp=1' ),
		) + ( cb_mcp_short_url() ? array( 'short' => cb_mcp_short_url() ) : array() ),
		'auth'      => array( 'Authorization: Bearer <token>', 'OAuth (Application Passwords)', 'logged-in admin cookie', 'Hub HMAC signature' ),
	), 200 );
}

/** True when the caller explicitly opts into an SSE (text/event-stream) response. */
function cb_wants_sse( $request = null ) {
	if ( isset( $_GET['transport'] ) && strtolower( sanitize_text_field( wp_unslash( $_GET['transport'] ) ) ) === 'sse' ) {
		return true;
	}
	$accept = '';
	if ( $request instanceof WP_REST_Request ) {
		$accept = (string) $request->get_header( 'accept' );
	} elseif ( isset( $_SERVER['HTTP_ACCEPT'] ) ) {
		$accept = (string) sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT'] ) );
	}
	// Only for SSE-only clients (accept event-stream but not plain JSON), so the
	// existing JSON contract used by current connectors is never altered.
	return ( stripos( $accept, 'text/event-stream' ) !== false && stripos( $accept, 'application/json' ) === false );
}

/** Emit one JSON-RPC payload as a single-event SSE stream, then exit. */
function cb_mcp_emit_sse( $payload ) {
	if ( function_exists( 'nocache_headers' ) ) {
		nocache_headers();
	}
	while ( ob_get_level() > 0 ) {
		ob_end_clean();
	}
	header( 'Content-Type: text/event-stream; charset=utf-8' );
	header( 'Cache-Control: private, no-store, no-transform' );
	header( 'Connection: keep-alive' );
	header( 'X-Accel-Buffering: no' );
	header( 'Referrer-Policy: no-referrer' );
	echo 'event: message' . "\n";
	echo 'data: ' . wp_json_encode( $payload ) . "\n\n";
	@ob_flush();
	@flush();
	exit;
}

/**
 * Transport-agnostic JSON-RPC 2.0 dispatcher. Assumes the caller is already
 * authorized. Returns the response array, or null for a notification.
 */
function cb_mcp_dispatch( $body ) {
	$id     = ( is_array( $body ) && isset( $body['id'] ) ) ? $body['id'] : null;
	$method = ( is_array( $body ) && isset( $body['method'] ) ) ? $body['method'] : '';
	$params = ( is_array( $body ) && isset( $body['params'] ) && is_array( $body['params'] ) ) ? $body['params'] : array();

	if ( is_string( $method ) && strpos( $method, 'notifications/' ) === 0 ) {
		return null;
	}

	switch ( $method ) {
		case 'initialize':
			$ver = ( isset( $params['protocolVersion'] ) && is_string( $params['protocolVersion'] ) && $params['protocolVersion'] !== '' )
				? $params['protocolVersion'] : '2024-11-05';
			return array(
				'jsonrpc' => '2.0',
				'id'      => $id,
				'result'  => array(
					'protocolVersion' => $ver,
					'capabilities'    => array(
						'tools'     => new stdClass(),
						'resources' => new stdClass(),
						'prompts'   => new stdClass(),
					),
					'serverInfo'      => array( 'name' => cb_agentra_server_name(), 'version' => CB_VERSION ),
				),
			);

		case 'ping':
			return array( 'jsonrpc' => '2.0', 'id' => $id, 'result' => new stdClass() );

		case 'tools/list':
			$tools = array();
			foreach ( cb_tools() as $t ) {
				if ( ! cb_mcp_tool_allowed( $t['name'] ) ) { continue; }
				$tools[] = array( 'name' => $t['name'], 'description' => $t['description'], 'inputSchema' => $t['inputSchema'] );
			}
			return array( 'jsonrpc' => '2.0', 'id' => $id, 'result' => array( 'tools' => $tools ) );

		case 'tools/call':
			$name = isset( $params['name'] ) ? $params['name'] : '';
			$args = isset( $params['arguments'] ) ? (array) $params['arguments'] : array();
			cb_activity_channel( 'mcp' );
			$res  = cb_run_tool( $name, $args );
			if ( is_wp_error( $res ) ) {
				return array( 'jsonrpc' => '2.0', 'id' => $id, 'result' => array( 'isError' => true, 'content' => array( array( 'type' => 'text', 'text' => $res->get_error_message() ) ) ) );
			}
			return array( 'jsonrpc' => '2.0', 'id' => $id, 'result' => array( 'content' => array( array( 'type' => 'text', 'text' => wp_json_encode( $res, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) ) ) );

		case 'resources/list':
			return array( 'jsonrpc' => '2.0', 'id' => $id, 'result' => array( 'resources' => cb_skill_resources() ) );

		case 'resources/read':
			$uri = isset( $params['uri'] ) ? $params['uri'] : '';
			$txt = cb_skill_resource_read( $uri );
			if ( is_wp_error( $txt ) ) {
				return array( 'jsonrpc' => '2.0', 'id' => $id, 'error' => array( 'code' => -32602, 'message' => $txt->get_error_message() ) );
			}
			return array( 'jsonrpc' => '2.0', 'id' => $id, 'result' => array( 'contents' => array( array( 'uri' => (string) $uri, 'mimeType' => 'text/markdown', 'text' => $txt ) ) ) );

		case 'prompts/list':
			$prompts = array();
			foreach ( cb_skill_list() as $s ) {
				$prompts[] = array( 'name' => $s['name'], 'title' => $s['title'], 'description' => $s['description'] );
			}
			return array( 'jsonrpc' => '2.0', 'id' => $id, 'result' => array( 'prompts' => $prompts ) );

		case 'prompts/get':
			$pname = isset( $params['name'] ) ? $params['name'] : '';
			$text  = cb_skill_content( $pname, 'SKILL.md' );
			if ( is_wp_error( $text ) ) {
				return array( 'jsonrpc' => '2.0', 'id' => $id, 'error' => array( 'code' => -32602, 'message' => $text->get_error_message() ) );
			}
			return array( 'jsonrpc' => '2.0', 'id' => $id, 'result' => array(
				'description' => 'WordPress skill: ' . (string) $pname,
				'messages'    => array( array(
					'role'    => 'user',
					'content' => array( 'type' => 'text', 'text' => (string) $text ),
				) ),
			) );
	}

	return array( 'jsonrpc' => '2.0', 'id' => $id, 'error' => array( 'code' => -32601, 'message' => "Unknown method: $method" ) );
}

/** Read the Authorization header across SAPIs (for the non-REST transports). */
function cb_raw_auth_header() {
	if ( ! empty( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
		return sanitize_text_field( wp_unslash( $_SERVER['HTTP_AUTHORIZATION'] ) );
	}
	if ( ! empty( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
		return sanitize_text_field( wp_unslash( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) );
	}
	if ( function_exists( 'getallheaders' ) ) {
		foreach ( (array) getallheaders() as $k => $v ) {
			if ( strtolower( $k ) === 'authorization' ) {
				return $v;
			}
		}
	}
	return '';
}

/** Authorize a request that did NOT arrive through the REST controller. */
function cb_mcp_authorized_any() {
  return cb_mcp_authenticate( cb_raw_auth_header() );
}

/* ============================================================================
 * 5c. HUB CONNECTOR MODE  (optional; OFF by default)
 * ----------------------------------------------------------------------------
 * When enabled, this plugin stops being a directly-operable MCP endpoint.
 * Every MCP request must be signed by the paired hub server (HMAC-SHA256 over
 * timestamp + raw body with a shared secret); direct token / Application
 * Password / logged-in access is refused. The plugin becomes a pure bridge:
 * things only happen through YOUR server (the "relay"), never on the site
 * directly. Backward-compatible — existing installs are unaffected until an
 * admin turns it on under Tools -> WP Agentra.
 * ========================================================================== */

/** Current connector config, with defaults. */
/* wporg:strip-start — self-updater
 *
 * Everything between these markers is removed by
 * scripts/build-wporg-bridge.sh. A plugin hosted in the WordPress.org
 * directory must take its updates from the directory: shipping a second
 * update channel is grounds for rejection, and a plugin that answered both
 * would fight itself over which version is current.
 *
 * The self-hosted DigiWP build keeps this block — that build is distributed
 * as a zip from ai.digiwp.com and has no directory to update from.
 */
/* -------------------------------------------------------------------------
 * Self-update from the DigiWP server. When a connector server URL is set
 * (the DigiWp Ai Bridge build bakes in https://api.digiwp.com/v1), the plugin
 * checks {server}/plugin/manifest for a newer version and lets WordPress
 * update — and auto-update — it straight from the server. Standalone installs
 * with no server URL are unaffected.
 * ---------------------------------------------------------------------- */
function cb_update_slug() {
	$basename = plugin_basename( CB_PLUGIN_FILE );
	foreach ( array( 'digiwp-ai-bridge', 'wpagentra-connector' ) as $slug ) {
		if ( $basename === $slug . '/' . $slug . '.php' ) {
			return $slug;
		}
	}
	return '';
}

function cb_update_server_base() {
	return cb_update_slug() ? cb_service_base() : '';
}

function cb_update_manifest_valid( $data, $slug ) {
	return is_array( $data )
		&& isset( $data['slug'], $data['version'], $data['download_url'] )
		&& $data['slug'] === $slug
		&& is_string( $data['version'] ) && preg_match( '/^\d+\.\d+\.\d+$/D', $data['version'] )
		&& is_string( $data['download_url'] ) && 'https' === wp_parse_url( $data['download_url'], PHP_URL_SCHEME )
		&& basename( (string) wp_parse_url( $data['download_url'], PHP_URL_PATH ) ) === $slug . '.zip';
}

function cb_update_manifest() {
	$base = cb_update_server_base();
	$slug = cb_update_slug();
	if ( '' === $base || '' === $slug ) {
		return null;
	}
	$cache_key = 'cb_update_manifest_' . md5( $base . '|' . $slug );
	$cached = get_transient( $cache_key );
	if ( cb_update_manifest_valid( $cached, $slug ) ) {
		return $cached;
	}
	$path = 'wpagentra-connector' === $slug ? '/plugin/manifest/wpagentra-connector' : '/plugin/manifest';
	$resp = wp_remote_get( $base . $path, array( 'timeout' => 12 ) );
	if ( is_wp_error( $resp ) || 200 !== (int) wp_remote_retrieve_response_code( $resp ) ) {
		return null;
	}
	$data = json_decode( (string) wp_remote_retrieve_body( $resp ), true );
	if ( ! cb_update_manifest_valid( $data, $slug ) ) {
		return null;
	}
	set_transient( $cache_key, $data, 6 * HOUR_IN_SECONDS );
	return $data;
}

add_filter( 'pre_set_site_transient_update_plugins', 'cb_inject_update' );
function cb_inject_update( $transient ) {
	if ( ! is_object( $transient ) ) {
		return $transient;
	}
	$m = cb_update_manifest();
	if ( ! $m || version_compare( (string) $m['version'], CB_VERSION, '<=' ) ) {
		return $transient;
	}
	$basename = plugin_basename( CB_PLUGIN_FILE );
	if ( ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
		$transient->response = array();
	}
	$transient->response[ $basename ] = (object) array(
		'slug'        => dirname( $basename ),
		'plugin'      => $basename,
		'new_version' => (string) $m['version'],
		'package'     => (string) $m['download_url'],
		'url'         => isset( $m['homepage'] ) ? (string) $m['homepage'] : 'https://ai.digiwp.com',
		'tested'      => isset( $m['tested'] ) ? (string) $m['tested'] : '',
		'icons'       => array(),
	);
	return $transient;
}

add_filter( 'plugins_api', 'cb_update_info', 20, 3 );
function cb_update_info( $res, $action, $args ) {
	if ( 'plugin_information' !== $action ) {
		return $res;
	}
	$basename = plugin_basename( CB_PLUGIN_FILE );
	if ( ! isset( $args->slug ) || $args->slug !== dirname( $basename ) ) {
		return $res;
	}
	$m = cb_update_manifest();
	if ( ! $m ) {
		return $res;
	}
	return (object) array(
		'name'          => isset( $m['name'] ) ? (string) $m['name'] : 'DigiWp Ai Bridge',
		'slug'          => dirname( $basename ),
		'version'       => (string) $m['version'],
		'author'        => 'DigiWP',
		'homepage'      => isset( $m['homepage'] ) ? (string) $m['homepage'] : 'https://ai.digiwp.com',
		'download_link' => (string) $m['download_url'],
		'sections'      => array( 'description' => isset( $m['notes'] ) ? (string) $m['notes'] : __( 'Update from the DigiWP server.', 'wp-claude-bridge' ) ),
	);
}

// Let WordPress auto-update it in the background (wp-cron) when server updates are on.
add_filter( 'auto_update_plugin', 'cb_auto_update', 10, 2 );
function cb_auto_update( $update, $item ) {
	$basename = plugin_basename( CB_PLUGIN_FILE );
	if ( isset( $item->plugin ) && $item->plugin === $basename && '' !== cb_update_server_base() ) {
		$c = cb_connector();
		return ! array_key_exists( 'auto_update', $c ) || false !== $c['auto_update'];
	}
	return $update;
}
/* wporg:strip-end */

/* -----------------------------------------------------------------
 * Update policy — core, plugins and themes keeping themselves current.
 *
 * The panel owns the three switches; this side obeys them. The policy is stored
 * locally so updates keep running on schedule even when our server is
 * unreachable — an update that only happens while a SaaS is up is a dependency,
 * not a security guarantee.
 *
 * WordPress's own auto-updater does the work, through wp-cron. That is
 * deliberate: it is the path core tests, it retries, it emails on failure, and
 * it already refuses updates the site's PHP cannot run. Driving each update
 * over the connector instead would be more code doing the same job worse, and
 * it would stop the moment our server had a bad day.
 * -------------------------------------------------------------- */

if ( ! defined( 'CB_POLICY_OPTION' ) ) {
	define( 'CB_POLICY_OPTION', 'cb_update_policy' );
}

/** The stored policy, with safe defaults for a site nobody has configured yet. */
function cb_update_policy() {
	$d = array( 'auto_core' => true, 'auto_plugins' => true, 'auto_themes' => true, 'safe_mode' => true );
	$p = get_option( CB_POLICY_OPTION );
	return is_array( $p ) ? array_merge( $d, $p ) : $d;
}

/** Store a policy pushed from the panel. Booleans only; nothing else is kept. */
function cb_set_update_policy( $in ) {
	$p = cb_update_policy();
	foreach ( array( 'auto_core', 'auto_plugins', 'auto_themes', 'safe_mode' ) as $k ) {
		if ( isset( $in[ $k ] ) ) {
			$p[ $k ] = (bool) $in[ $k ];
		}
	}
	// Safe mode is a lock, not a preset: it cannot coexist with a switch that is
	// off. The server enforces this too — on both sides, because either one can
	// be the copy that is wrong.
	if ( $p['safe_mode'] ) {
		$p['auto_core']    = true;
		$p['auto_plugins'] = true;
		$p['auto_themes']  = true;
	}
	update_option( CB_POLICY_OPTION, $p, false );
	return $p;
}

// Core. Major releases too, not only security patches — a site parked on an old
// major branch eventually stops receiving security fixes at all.
add_filter( 'allow_major_auto_core_updates', 'cb_policy_core' );
add_filter( 'allow_minor_auto_core_updates', 'cb_policy_core' );
add_filter( 'auto_update_core', 'cb_policy_core' );
function cb_policy_core( $update ) {
	$p = cb_update_policy();
	return $p['auto_core'] ? true : $update;
}

// Every plugin except this one, which has its own server-driven path above.
/*
 * Site auto-update policy, driven from the panel — not a self-updater. The two
 * callbacks below decide whether the site's OTHER plugins and themes update
 * themselves, and cb_policy_plugins() returns $update unchanged for this
 * plugin, so it can never put itself on a different update track than the one
 * the directory gives it.
 */
add_filter( 'auto_update_plugin', 'cb_policy_plugins', 20, 2 );
function cb_policy_plugins( $update, $item ) {
	if ( isset( $item->plugin ) && plugin_basename( CB_PLUGIN_FILE ) === $item->plugin ) {
		return $update;
	}
	$p = cb_update_policy();
	return $p['auto_plugins'] ? true : $update;
}

add_filter( 'auto_update_theme', 'cb_policy_themes', 20, 2 );
function cb_policy_themes( $update, $item ) {
	$p = cb_update_policy();
	return $p['auto_themes'] ? true : $update;
}

// Hosts commonly switch the updater off wholesale in wp-config.php. A site
// cannot be kept current and also have that set, so an active policy wins.
add_filter( 'automatic_updater_disabled', 'cb_policy_updater_enabled' );
function cb_policy_updater_enabled( $disabled ) {
	$p = cb_update_policy();
	return ( $p['auto_core'] || $p['auto_plugins'] || $p['auto_themes'] ) ? false : $disabled;
}

/**
 * What is actually still pending, for the panel to report instead of assume.
 *
 * Zero pending is the only evidence the policy is working; anything else is a
 * claim. This is why the panel shows counts from here rather than echoing the
 * switches back.
 */
function cb_update_status() {
	if ( ! function_exists( 'get_plugin_updates' ) ) {
		require_once ABSPATH . 'wp-admin/includes/update.php';
	}
	if ( ! function_exists( 'get_plugins' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	wp_update_plugins();
	wp_update_themes();
	wp_version_check();

	$core     = get_site_transient( 'update_core' );
	$core_new = '';
	if ( $core && ! empty( $core->updates ) ) {
		foreach ( $core->updates as $u ) {
			if ( isset( $u->response ) && 'upgrade' === $u->response ) {
				$core_new = (string) $u->current;
				break;
			}
		}
	}
	$plugins = function_exists( 'get_plugin_updates' ) ? get_plugin_updates() : array();
	$themes  = function_exists( 'get_theme_updates' ) ? get_theme_updates() : array();

	$plugins_pending = array();
	if ( is_array( $plugins ) ) {
		foreach ( $plugins as $file => $p ) {
			$plugins_pending[] = array(
				'file' => (string) $file,
				'name' => isset( $p->Name ) && '' !== $p->Name ? (string) $p->Name : (string) $file,
				'from' => isset( $p->Version ) ? (string) $p->Version : '',
				'to'   => isset( $p->update->new_version ) ? (string) $p->update->new_version : '',
			);
		}
	}

	$themes_pending = array();
	if ( is_array( $themes ) ) {
		foreach ( $themes as $stylesheet => $t ) {
			$themes_pending[] = array(
				'file' => (string) $stylesheet,
				'name' => is_object( $t ) && method_exists( $t, 'get' ) ? (string) $t->get( 'Name' ) : (string) $stylesheet,
				'from' => is_object( $t ) && method_exists( $t, 'get' ) ? (string) $t->get( 'Version' ) : '',
				'to'   => isset( $t->update['new_version'] ) ? (string) $t->update['new_version'] : '',
			);
		}
	}

	return array(
		'policy'          => cb_update_policy(),
		'wp_version'      => get_bloginfo( 'version' ),
		'wp_latest'       => '' !== $core_new ? $core_new : get_bloginfo( 'version' ),
		'core_outdated'   => '' !== $core_new,
		'plugins_pending' => $plugins_pending,
		'themes_pending'  => $themes_pending,
		'php_version'     => PHP_VERSION,
		'checked_at'      => time(),
	);
}

function cb_connector_route_owner( $url ) {
  $url = rtrim( (string) $url, '/' );
  if ( in_array( $url, array( 'https://api.digiwp.com/v1', 'https://ai.digiwp.com/api', 'https://wp.nabuxai.ir/api/peer' ), true ) ) return 'intl';
  if ( in_array( $url, array( 'https://wp.nabuxai.ir/api', 'https://ai.digiwp.com/api/peer', 'https://api.digiwp.com/v1/peer' ), true ) ) return 'ir';
  return '';
}
function cb_connector_route_presets() {
  return array(
    'intl' => 'https://api.digiwp.com/v1',
    'ir' => 'https://wp.nabuxai.ir/api',
    'ir_to_intl' => 'https://wp.nabuxai.ir/api/peer',
    'intl_to_ir' => 'https://ai.digiwp.com/api/peer',
  );
}

function cb_connector() {
	$d = array( 'enabled' => false, 'server_url' => '', 'secret' => '', 'site_id' => '', 'paired_at' => 0, 'scope' => 'audit' );
	$c = get_option( CB_CONNECTOR_OPTION );
	return is_array( $c ) ? array_merge( $d, $c ) : $d;
}

/** True when connector mode is active and a shared secret is present. */
function cb_connector_enabled() {
	$c = cb_connector();
	return ! empty( $c['enabled'] ) && ! empty( $c['secret'] );
}

/** Read a request header across SAPIs. */
function cb_connector_header( $name ) {
	$key = 'HTTP_' . strtoupper( str_replace( '-', '_', $name ) );
	if ( ! empty( $_SERVER[ $key ] ) ) {
		return trim( sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ) );
	}
	if ( function_exists( 'getallheaders' ) ) {
		foreach ( getallheaders() as $k => $v ) {
			if ( strtolower( $k ) === strtolower( $name ) ) {
				return trim( (string) $v );
			}
		}
	}
	return '';
}

/**
 * Check a signed hub request: true, or a WP_Error that says which part failed.
 *
 * Every reason is safe to tell the caller. None reveals the secret, the clock
 * reason only shows this site's own time, and the storage reason is reached
 * only after the signature itself proved correct, so an unsigned caller cannot
 * use it to probe the database. One identical 401 for all of them left a
 * broken pairing indistinguishable from a full disk.
 */
function cb_connector_signature_check() {
  $c = cb_connector();
  if ( empty( $c['secret'] ) ) {
    return cb_connector_refusal( 'cb_connector_unpaired', __( 'Hub Connector Mode has no connection key on this site.', 'wp-claude-bridge' ), 401 );
  }
  $ts = cb_connector_header( 'X-DigiWP-Timestamp' );
  $nonce = cb_connector_header( 'X-DigiWP-Nonce' );
  $sig = cb_connector_header( 'X-DigiWP-Signature' );
  if ( ! preg_match( '/^[0-9]{10,12}$/', $ts ) ||
       ! preg_match( '/^[a-f0-9]{32}$/', $nonce ) ||
       ! preg_match( '/^[a-f0-9]{64}$/', $sig ) ) {
    return cb_connector_refusal( 'cb_signature_missing', __( 'The request reached WordPress without complete signature headers.', 'wp-claude-bridge' ), 401 );
  }
  if ( abs( time() - (int) $ts ) > 300 ) {
    return cb_connector_refusal( 'cb_signature_expired', __( 'The request time differs from this site\'s clock by more than five minutes.', 'wp-claude-bridge' ), 401, array( 'site_time' => time() ) );
  }

  // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
  $body = file_get_contents( 'php://input' );
  $expected = hash_hmac( 'sha256', $ts . "\n" . $nonce . "\n" . $body, $c['secret'] );
  if ( ! hash_equals( $expected, $sig ) ) {
    return cb_connector_refusal( 'cb_signature_invalid', __( 'The connection key on this site does not match the hub.', 'wp-claude-bridge' ), 401 );
  }
  $key = 'cb_mcp_nonce_' . hash( 'sha256', (string) $c['site_id'] . ':' . $nonce );
  // add_option is atomic on the unique option_name key; a transient read + set is not.
  if ( add_option( $key, (string) time(), '', false ) ) {
    return true;
  }
  if ( false !== get_option( $key ) ) {
    return cb_connector_refusal( 'cb_nonce_replayed', __( 'This signed request was already used once.', 'wp-claude-bridge' ), 401 );
  }
  return cb_connector_refusal( 'cb_nonce_store_failed', __( 'The signature is valid, but WordPress could not write to its database. Check the host\'s disk space and database.', 'wp-claude-bridge' ), 503 );
}

function cb_connector_refusal( $code, $message, $status, $extra = array() ) {
  $GLOBALS['cb_connector_refusal'] = new WP_Error( $code, $message, array_merge( array( 'status' => $status ), $extra ) );
  return $GLOBALS['cb_connector_refusal'];
}

/** Verify a request using a nonce-bound HMAC and reject each nonce after first use. */
function cb_connector_request_signed() {
  return true === cb_connector_signature_check();
}
add_action( 'init', function () {
  if ( ! wp_next_scheduled( 'cb_mcp_nonce_cleanup' ) ) {
    wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'cb_mcp_nonce_cleanup' );
  }
} );
add_action( 'cb_mcp_nonce_cleanup', function () {
  global $wpdb;
  $like = $wpdb->esc_like( 'cb_mcp_nonce_' ) . '%';
  // Only nonce records created by this plugin and older than the replay window.
  $wpdb->query( $wpdb->prepare(
    "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value REGEXP '^[0-9]+$' AND CAST(option_value AS UNSIGNED) < %d",
    $like, time() - 900
  ) );
} );

/** Sign outbound hub updates with a unique, unpredictable nonce (HMAC v2). */
function cb_connector_sign( $body ) {
  $c = cb_connector();
  $ts = (string) time();
  $nonce = bin2hex( random_bytes( 16 ) );
  return array(
    'X-DigiWP-Timestamp' => $ts,
    'X-DigiWP-Nonce' => $nonce,
    'X-DigiWP-Signature' => hash_hmac( 'sha256', $ts . "\n" . $nonce . "\n" . $body, $c['secret'] ),
    'X-DigiWP-Site' => $c['site_id'],
  );
}

/** Announce this site to the hub server (opt-in, best-effort). */
function cb_connector_register() {
	$c = cb_connector();
	if ( empty( $c['enabled'] ) || empty( $c['server_url'] ) || empty( $c['secret'] ) ) {
		return new WP_Error( 'cb_connector', 'Connector not configured.' );
	}
	$payload = wp_json_encode( array(
		'site_id'  => $c['site_id'],
		'site_url' => home_url(),
		'name'     => get_bloginfo( 'name' ),
		'version'  => CB_VERSION,
		'wp'       => get_bloginfo( 'version' ),
	) );
	$res = wp_remote_post( untrailingslashit( $c['server_url'] ) . '/connector/register', array(
		'timeout' => 15,
        'redirection' => 0,
		'headers' => array_merge( array( 'Content-Type' => 'application/json' ), cb_connector_sign( $payload ) ),
		'body'    => $payload,
	) );
	return is_wp_error( $res ) ? $res : array( 'status' => wp_remote_retrieve_response_code( $res ) );
}

/** A WordPress administrator can approve a read-only Hub account on an eligible site. */
function cb_connector_wordpress_access_supported() {
	$url = wp_parse_url( home_url() );
	$host = strtolower( rtrim( $url['host'] ?? '', '.' ) );
	$host = preg_replace( '/^www\./', '', $host );
	return empty( $url['port'] ) && '' === trim( $url['path'] ?? '', '/' )
		&& in_array( $host, array( 'clashroyale.ir', 'bodogame.com' ), true );
}

function cb_connector_wordpress_access_notice() {
	if ( ! isset( $_POST['cb_wordpress_access'] ) || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	check_admin_referer( 'cb_wordpress_access' );
	$code = isset( $_POST['cb_access_code'] ) && is_string( $_POST['cb_access_code'] ) ? trim( wp_unslash( $_POST['cb_access_code'] ) ) : '';
	$email = isset( $_POST['cb_access_email'] ) && is_string( $_POST['cb_access_email'] ) ? sanitize_email( wp_unslash( $_POST['cb_access_email'] ) ) : '';
	$conn = cb_connector();
	$status = 0;
	if ( preg_match( '/\Adwp_join_[a-f0-9]{48}\z/', $code ) && is_email( $email )
		&& cb_connector_enabled() && 'https' === wp_parse_url( $conn['server_url'], PHP_URL_SCHEME ) ) {
		$payload = wp_json_encode( array( 'code' => $code, 'email' => $email ) );
		$result = wp_safe_remote_post( untrailingslashit( $conn['server_url'] ) . '/connector/wordpress-access', array(
			'timeout'     => 15,
			'redirection' => 0,
			'headers'     => array_merge( array( 'Content-Type' => 'application/json' ), cb_connector_sign( $payload ) ),
			'body'        => $payload,
		) );
		if ( ! is_wp_error( $result ) ) {
			$status = wp_remote_retrieve_response_code( $result );
			$body = json_decode( wp_remote_retrieve_body( $result ), true );
			if ( 200 === $status && empty( $body['ok'] ) ) {
				$status = 0;
			}
		}
	}
	if ( 200 === $status ) {
		echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Account approved. Return to DigiWP to open this site.', 'wp-claude-bridge' ) . '</p></div>';
	} elseif ( 409 === $status ) {
		echo '<div class="notice notice-error inline"><p>' . esc_html__( 'This site already has two DigiWP accounts.', 'wp-claude-bridge' ) . '</p></div>';
	} else {
		echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Could not verify access. Check the code, the DigiWP account email, and the HTTPS connector address.', 'wp-claude-bridge' ) . '</p></div>';
	}
}

/**
 * Tell the hub what an automatic update run actually did.
 *
 * Without this the panel can only report intent — "auto-updates are on" — and
 * never outcome. A plugin that silently fails to update for three weeks looks
 * identical to one that updates nightly, which is the failure this whole
 * feature exists to prevent.
 *
 * Best-effort and non-fatal by design: a hub that is down must never turn a
 * successful update into a PHP error on someone's site.
 */
function cb_report_update_run( $results ) {
	$c = cb_connector();
	if ( empty( $c['enabled'] ) || empty( $c['server_url'] ) || empty( $c['secret'] ) ) {
		return;
	}

	$summary = array( 'core' => array(), 'plugin' => array(), 'theme' => array() );
	foreach ( array( 'core', 'plugin', 'theme' ) as $type ) {
		if ( empty( $results[ $type ] ) || ! is_array( $results[ $type ] ) ) {
			continue;
		}
		foreach ( $results[ $type ] as $item ) {
			// WP_Upgrader hands back the item plus a `result` that is true, a
			// WP_Error, or null. All three are reported: a null result means the
			// update was attempted and we genuinely do not know how it ended,
			// and flattening that into "failed" or "ok" would be a guess.
			$name = '';
			if ( isset( $item->item->slug ) ) {
				$name = $item->item->slug;
			} elseif ( isset( $item->item->theme ) ) {
				$name = $item->item->theme;
			} elseif ( 'core' === $type ) {
				$name = 'wordpress';
			}
			$ok = ( true === $item->result || ( ! is_wp_error( $item->result ) && $item->result ) );
			$summary[ $type ][] = array(
				'name'    => $name,
				'from'    => isset( $item->item->current_version ) ? $item->item->current_version : null,
				'to'      => isset( $item->item->new_version ) ? $item->item->new_version : null,
				'ok'      => $ok,
				'error'   => is_wp_error( $item->result ) ? $item->result->get_error_message() : null,
				'unknown' => ( null === $item->result ),
			);
		}
	}

	if ( ! $summary['core'] && ! $summary['plugin'] && ! $summary['theme'] ) {
		return;
	}

	$payload = wp_json_encode( array(
		'site_id' => $c['site_id'],
		'kind'    => 'update_run',
		'at'      => time(),
		'summary' => $summary,
	) );

	wp_remote_post( untrailingslashit( $c['server_url'] ) . '/connector/report', array(
		'timeout'  => 15,
        'redirection' => 0,
		'blocking' => false,
		'headers'  => array_merge( array( 'Content-Type' => 'application/json' ), cb_connector_sign( $payload ) ),
		'body'     => $payload,
	) );
}
add_action( 'automatic_updates_complete', 'cb_report_update_run' );

/**
 * Shared entry point for the fallback transports (admin-ajax action and the
 * query-var endpoint). Reads the raw JSON-RPC body, authorizes, dispatches,
 * and prints the response as JSON (or SSE on request), then exits.
 */
function cb_mcp_run_raw() {
	nocache_headers();
	header( 'Referrer-Policy: no-referrer' );
	if ( ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'GET' ) === 'OPTIONS' ) {
		header( 'Access-Control-Allow-Origin: *' );
		header( 'Access-Control-Allow-Methods: GET, POST, OPTIONS' );
		header( 'Access-Control-Allow-Headers: Authorization, Content-Type, Accept' );
		status_header( 204 );
		exit;
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- php://input is a stream, not a file; WP_Filesystem cannot read it.
	$raw  = file_get_contents( 'php://input' );
	$body = json_decode( $raw, true );
	$id   = ( is_array( $body ) && isset( $body['id'] ) ) ? $body['id'] : null;

	if ( ! cb_mcp_authorized_any() ) {
		status_header( cb_mcp_unauthorized_status() );
		if ( 429 === cb_mcp_auth_status() ) { header( 'Retry-After: 900' ); }
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'WWW-Authenticate: ' . cb_oauth_challenge() );
		echo wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => $id, 'error' => cb_mcp_unauthorized_error() ) );
		exit;
	}

	if ( ! is_array( $body ) ) {
		status_header( 400 );
		header( 'Content-Type: application/json; charset=utf-8' );
		echo wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => null, 'error' => array( 'code' => -32700, 'message' => 'Parse error.' ) ) );
		exit;
	}

	$out = cb_mcp_dispatch( $body );
	if ( $out === null ) {
		status_header( 202 );
		exit;
	}
	if ( cb_wants_sse() ) {
		cb_mcp_emit_sse( $out );
	}
	status_header( 200 );
	header( 'Content-Type: application/json; charset=utf-8' );
	header( 'Cache-Control: private, no-store, max-age=0' );
	echo wp_json_encode( $out );
	exit;
}

/* ============================================================================
 * 7. OAUTH 2.1 + PKCE + DYNAMIC CLIENT REGISTRATION  (connector login flow)
 * The client only needs the MCP URL: it discovers the auth server, registers,
 * sends you through wp-login + a consent screen, and receives an access token.
 * ========================================================================== */

function cb_b64url( $bin ) {
	return rtrim( strtr( base64_encode( $bin ), '+/', '-_' ), '=' );
}
function cb_issuer() {
	return untrailingslashit( home_url() );
}
function cb_oauth_json( $data, $status = 200 ) {
	status_header( $status );
	header( 'Content-Type: application/json; charset=utf-8' );
	header( 'Access-Control-Allow-Origin: *' );
	header( 'Cache-Control: no-store' );
	echo wp_json_encode( $data );
	exit;
}
function cb_request_url() {
	$scheme = is_ssl() ? 'https' : 'http';
	return $scheme . '://' . ( isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '' ) . ( isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '' );
}

add_action( 'init', 'cb_oauth_router', 1 );
function cb_oauth_router() {
	$path = wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '', PHP_URL_PATH );
	if ( ! $path ) {
		return;
	}
	$document = cb_oauth_resource_document( $path );
	if ( null !== $document ) {
		cb_oauth_json( $document );
	}
	$path = '/' . trim( $path, '/' );
	$home_path = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
	if ( '' !== $home_path && 0 === strpos( $path, $home_path . '/' ) ) {
		$path = substr( $path, strlen( $home_path ) );
	}

	if ( $path === '/.well-known/oauth-authorization-server' ) {
		cb_oauth_json( array(
			'issuer'                                => cb_issuer(),
			'authorization_endpoint'                => home_url( '/claude-bridge-oauth/authorize' ),
			'token_endpoint'                        => home_url( '/claude-bridge-oauth/token' ),
			'registration_endpoint'                 => home_url( '/claude-bridge-oauth/register' ),
			'response_types_supported'              => array( 'code' ),
			'grant_types_supported'                 => array( 'authorization_code', 'refresh_token' ),
			'code_challenge_methods_supported'      => array( 'S256' ),
			'token_endpoint_auth_methods_supported' => array( 'none', 'client_secret_post' ),
			'scopes_supported'                      => array( 'mcp' ),
		) );
	}

	if ( strpos( $path, '/claude-bridge-oauth/' ) === 0 ) {
		if ( ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'GET' ) === 'OPTIONS' ) {
			header( 'Access-Control-Allow-Origin: *' );
			header( 'Access-Control-Allow-Methods: GET, POST, OPTIONS' );
			header( 'Access-Control-Allow-Headers: Authorization, Content-Type' );
			status_header( 204 );
			exit;
		}
		$ep = substr( $path, strlen( '/claude-bridge-oauth/' ) );
		if ( $ep === 'register' ) {
			cb_oauth_register();
		} elseif ( $ep === 'authorize' ) {
			cb_oauth_authorize();
		} elseif ( $ep === 'app-return' ) {
			cb_oauth_app_return();
		} elseif ( $ep === 'token' ) {
			cb_oauth_token();
		}
	}
}

function cb_oauth_register() {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- php://input is a stream, not a file; WP_Filesystem cannot read it.
	$raw       = file_get_contents( 'php://input' );
	$body      = json_decode( $raw, true );
	$redirects = ( $body && ! empty( $body['redirect_uris'] ) ) ? (array) $body['redirect_uris'] : array();
	if ( empty( $redirects ) ) {
		cb_oauth_json( array( 'error' => 'invalid_client_metadata', 'error_description' => 'redirect_uris required' ), 400 );
	}
	$client_id = 'cb_' . wp_generate_password( 24, false );
	$clients   = get_option( CB_CLIENTS_OPTION, array() );
	$clients[ $client_id ] = array(
		'redirect_uris' => array_map( 'esc_url_raw', $redirects ),
		'name'          => isset( $body['client_name'] ) ? sanitize_text_field( $body['client_name'] ) : 'MCP Client',
		'created'       => time(),
	);
	update_option( CB_CLIENTS_OPTION, $clients, false );
	cb_oauth_json( array(
		'client_id'                  => $client_id,
		'redirect_uris'              => $clients[ $client_id ]['redirect_uris'],
		'token_endpoint_auth_method' => 'none',
		'grant_types'                => array( 'authorization_code', 'refresh_token' ),
		'response_types'             => array( 'code' ),
		'client_name'                => $clients[ $client_id ]['name'],
	), 201 );
}

function cb_oauth_authorize() {
	$client_id = isset( $_REQUEST['client_id'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['client_id'] ) ) : '';
	$redirect  = isset( $_REQUEST['redirect_uri'] ) ? esc_url_raw( wp_unslash( $_REQUEST['redirect_uri'] ) ) : '';
	$state     = isset( $_REQUEST['state'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['state'] ) ) : '';
	$challenge = isset( $_REQUEST['code_challenge'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['code_challenge'] ) ) : '';
	$cmethod   = isset( $_REQUEST['code_challenge_method'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['code_challenge_method'] ) ) : '';

	$clients = get_option( CB_CLIENTS_OPTION, array() );
	if ( ! $client_id || ! isset( $clients[ $client_id ] ) ) {
		wp_die( esc_html__( 'Unknown client_id.', 'wp-claude-bridge' ) );
	}
	if ( ! in_array( $redirect, $clients[ $client_id ]['redirect_uris'], true ) ) {
		wp_die( esc_html__( 'redirect_uri does not match the registered client.', 'wp-claude-bridge' ) );
	}
	$redir_err = function ( $code ) use ( $redirect, $state ) {
		$sep = ( strpos( $redirect, '?' ) !== false ) ? '&' : '?';
	/*
	 * wp_redirect(), not wp_safe_redirect(): this is an OAuth callback, so the
	 * destination is the client's host by definition and restricting it to
	 * this site would break the flow entirely. The check that matters is a few
	 * lines up — $redirect must appear verbatim in the redirect_uris the
	 * client registered, or the request is refused with wp_die().
	 */
		wp_redirect( $redirect . $sep . 'error=' . rawurlencode( $code ) . '&state=' . rawurlencode( $state ) );
		exit;
	};
	if ( $cmethod !== 'S256' || ! $challenge ) {
		$redir_err( 'invalid_request' );
	}

	// Preferred consent: delegate to WordPress's native Application Passwords screen
	// (the same structure WPVibe uses). Access becomes a real, revocable Application
	// Password. Falls back to the built-in consent screen below if unavailable.
	if ( function_exists( 'wp_is_application_passwords_available' ) && wp_is_application_passwords_available() ) {
		$ap = wp_generate_password( 32, false );
		set_transient( 'cb_oauth_pending_' . $ap, array(
			'client_id' => $client_id,
			'redirect'  => $redirect,
			'state'     => $state,
			'challenge' => $challenge,
		), 15 * MINUTE_IN_SECONDS );
		$return  = add_query_arg( 'cb_ap', $ap, home_url( '/claude-bridge-oauth/app-return' ) );
		$connect = add_query_arg( array(
			'app_name'    => 'Claude (' . $clients[ $client_id ]['name'] . ')',
			'success_url' => $return,
			'reject_url'  => add_query_arg( 'cb_denied', '1', $return ),
		), admin_url( 'authorize-application.php' ) );
		wp_redirect( $connect );
		exit;
	}

	if ( ! is_user_logged_in() ) {
		wp_redirect( wp_login_url( cb_request_url() ) );
		exit;
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You must be logged in as an administrator to authorize this connection.', 'wp-claude-bridge' ) );
	}

	if ( ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' ) === 'POST' && isset( $_POST['cb_consent'] ) ) {
		check_admin_referer( 'cb_oauth_consent' );
		if ( $_POST['cb_consent'] === 'approve' ) {
			$code = wp_generate_password( 40, false );
			set_transient( 'cb_oauth_code_' . $code, array(
				'client_id'    => $client_id,
				'redirect_uri' => $redirect,
				'challenge'    => $challenge,
				'user_id'      => get_current_user_id(),
			), 300 );
			$sep = ( strpos( $redirect, '?' ) !== false ) ? '&' : '?';
			wp_redirect( $redirect . $sep . 'code=' . rawurlencode( $code ) . '&state=' . rawurlencode( $state ) );
			exit;
		}
		$redir_err( 'access_denied' );
	}

	$user = wp_get_current_user();
	nocache_headers();
	?>
	<!doctype html><html <?php language_attributes(); ?>><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title><?php esc_html_e( 'Connect to Claude', 'wp-claude-bridge' ); ?></title>
	<style>body{font-family:Tahoma,system-ui,sans-serif;background:#f3f4f6;display:flex;min-height:100vh;align-items:center;justify-content:center;margin:0}
	.box{background:#fff;max-width:420px;width:90%;padding:32px;border-radius:16px;box-shadow:0 10px 40px rgba(0,0,0,.12);text-align:center}
	h1{font-size:20px;margin:0 0 10px}p{color:#555;font-size:14px;line-height:1.8}
	.who{background:#f3f4f6;border-radius:10px;padding:10px;margin:18px 0;font-size:13px}
	button{font:inherit;border:0;border-radius:10px;padding:12px 22px;cursor:pointer;font-weight:700;margin:4px}
	.ok{background:#2563eb;color:#fff}.no{background:#e5e7eb;color:#333}</style></head>
	<body><form class="box" method="post">
	<?php wp_nonce_field( 'cb_oauth_consent' ); ?>
	<h1><?php esc_html_e( 'Allow this connection', 'wp-claude-bridge' ); ?></h1>
	<p><?php
		printf(
			/* translators: %s: name of the client application asking for access. */
			esc_html__( 'The application %s wants to connect to your site with administrator access (themes, plugins, products, orders and settings).', 'wp-claude-bridge' ),
			'<b>' . esc_html( $clients[ $client_id ]['name'] ) . '</b>'
		);
	?></p>
	<div class="who"><?php
		printf(
			/* translators: %s: login name of the signed-in administrator. */
			esc_html__( 'Signed in as: %s', 'wp-claude-bridge' ),
			'<b>' . esc_html( $user->user_login ) . '</b>'
		);
	?></div>
	<button class="ok" name="cb_consent" value="approve" type="submit"><?php esc_html_e( 'Approve and connect', 'wp-claude-bridge' ); ?></button>
	<button class="no" name="cb_consent" value="deny" type="submit"><?php esc_html_e( 'Deny', 'wp-claude-bridge' ); ?></button>
	</form></body></html>
	<?php
	exit;
}

/**
 * Return point for WordPress's native Application Passwords screen. WordPress sends
 * the approving user + a freshly minted application password here; we verify it, then
 * hand Claude a normal OAuth authorization code bound to that user.
 */
function cb_oauth_app_return() {
	$ap      = isset( $_GET['cb_ap'] ) ? sanitize_text_field( wp_unslash( $_GET['cb_ap'] ) ) : '';
	$pending = $ap ? get_transient( 'cb_oauth_pending_' . $ap ) : false;
	if ( ! $pending ) {
		wp_die( esc_html__( 'This authorization request has expired. Please start the connection from Claude again.', 'wp-claude-bridge' ) );
	}
	delete_transient( 'cb_oauth_pending_' . $ap );

	$redirect = $pending['redirect'];
	$state    = $pending['state'];
	/*
	 * Same reasoning, one step later: $redirect here is read back out of the
	 * server-side transient that cb_oauth_authorize() wrote after checking it
	 * against the client's registered redirect_uris. It never came from this
	 * request.
	 */
	$sep      = ( strpos( $redirect, '?' ) !== false ) ? '&' : '?';
	$fail     = function ( $err ) use ( $redirect, $sep, $state ) {
		wp_redirect( $redirect . $sep . 'error=' . rawurlencode( $err ) . '&state=' . rawurlencode( $state ) );
		exit;
	};

	if ( ! empty( $_GET['cb_denied'] ) || empty( $_GET['password'] ) || empty( $_GET['user_login'] ) ) {
		$fail( 'access_denied' );
	}

	$user = get_user_by( 'login', sanitize_user( wp_unslash( $_GET['user_login'] ) ) );
	if ( ! $user || ! user_can( $user, 'edit_themes' ) ) {
		$fail( 'access_denied' );
	}

	// Verify the application password really belongs to this user (prevents forgery).
	// Deliberately not sanitize_text_field()'d: this is an application
	// password being checked against the user's stored hashes, and altering
	// the characters would break a valid one. It is verified, never stored
	// or echoed. Nonce does not apply — the OAuth return is authenticated by
	// the pending transient.
	// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified credential; see above.
	$raw = str_replace( ' ', '', (string) wp_unslash( $_GET['password'] ) );
	if ( ! cb_app_password_valid( $user->ID, $raw ) ) {
		$fail( 'access_denied' );
	}

	$code = wp_generate_password( 40, false );
	set_transient( 'cb_oauth_code_' . $code, array(
		'client_id'    => $pending['client_id'],
		'redirect_uri' => $redirect,
		'challenge'    => $pending['challenge'],
		'user_id'      => $user->ID,
		'app_password' => $raw,
	), 300 );

	wp_redirect( $redirect . $sep . 'code=' . rawurlencode( $code ) . '&state=' . rawurlencode( $state ) );
	exit;
}

/** True if $raw is currently a valid Application Password for the user (honours revocation). */
function cb_app_password_valid( $user_id, $raw ) {
	if ( ! class_exists( 'WP_Application_Passwords' ) ) {
		return true; // Can't verify on very old cores; don't lock the user out.
	}
	$raw = str_replace( ' ', '', (string) $raw );
	foreach ( WP_Application_Passwords::get_user_application_passwords( (int) $user_id ) as $item ) {
		if ( ! empty( $item['password'] ) && wp_check_password( $raw, $item['password'], $user_id ) ) {
			return true;
		}
	}
	return false;
}

function cb_oauth_token() {
	/*
	 * OAuth token endpoint. A WordPress nonce has no place here — the caller
	 * is a machine that has never seen one of our pages, and what authorises
	 * the exchange is the authorization code plus PKCE, verified with
	 * hash_equals() below. The whole array is taken because the body arrives
	 * form-encoded or as JSON; every field is checked where it is used, and
	 * none of them reaches SQL or output.
	 */
	// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- OAuth token exchange; see above.
	$p = $_POST;
	if ( empty( $p ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- php://input is a stream, not a file; WP_Filesystem cannot read it.
		$raw = file_get_contents( 'php://input' );
		parse_str( $raw, $p );
		if ( empty( $p['grant_type'] ) ) {
			$j = json_decode( $raw, true );
			if ( is_array( $j ) ) {
				$p = $j;
			}
		}
	}
	$grant = isset( $p['grant_type'] ) ? $p['grant_type'] : '';

	if ( $grant === 'authorization_code' ) {
		$code     = isset( $p['code'] ) ? $p['code'] : '';
		$verifier = isset( $p['code_verifier'] ) ? $p['code_verifier'] : '';
		$client   = isset( $p['client_id'] ) ? $p['client_id'] : '';
		$data     = get_transient( 'cb_oauth_code_' . $code );
		if ( ! $data ) {
			cb_oauth_json( array( 'error' => 'invalid_grant' ), 400 );
		}
		delete_transient( 'cb_oauth_code_' . $code );
		if ( $data['client_id'] !== $client ) {
			cb_oauth_json( array( 'error' => 'invalid_client' ), 400 );
		}
		if ( ! hash_equals( $data['challenge'], cb_b64url( hash( 'sha256', $verifier, true ) ) ) ) {
			cb_oauth_json( array( 'error' => 'invalid_grant', 'error_description' => 'PKCE verification failed' ), 400 );
		}
		cb_oauth_issue( $data['user_id'], $client, isset( $data['app_password'] ) ? $data['app_password'] : '' );
	} elseif ( $grant === 'refresh_token' ) {
		$rt = isset( $p['refresh_token'] ) ? $p['refresh_token'] : '';
		$rd = get_transient( 'cb_oauth_rt_' . $rt );
		if ( ! $rd ) {
			cb_oauth_json( array( 'error' => 'invalid_grant' ), 400 );
		}
		delete_transient( 'cb_oauth_rt_' . $rt );
		cb_oauth_issue( $rd['user_id'], $rd['client_id'], isset( $rd['app_password'] ) ? $rd['app_password'] : '' );
	}
	cb_oauth_json( array( 'error' => 'unsupported_grant_type' ), 400 );
}

function cb_oauth_issue( $user_id, $client_id, $app_password = '' ) {
	$at   = wp_generate_password( 64, false );
	$rt   = wp_generate_password( 64, false );
	$ttl  = 30 * DAY_IN_SECONDS;
	$meta = array( 'user_id' => (int) $user_id, 'client_id' => $client_id );
	if ( $app_password !== '' ) {
		$meta['app_password'] = $app_password;
	}
	set_transient( 'cb_oauth_at_' . $at, $meta, $ttl );
	set_transient( 'cb_oauth_rt_' . $rt, $meta, 90 * DAY_IN_SECONDS );
	cb_oauth_json( array(
		'access_token'  => $at,
		'token_type'    => 'Bearer',
		'expires_in'    => $ttl,
		'refresh_token' => $rt,
		'scope'         => 'mcp',
	) );
}

/* ============================================================================
 * 8. ADMIN SETTINGS PAGE
 * ========================================================================== */

add_action( 'admin_menu', function () {
	add_management_page( 'WP Agentra', 'WP Agentra', 'manage_options', 'claude-bridge', 'cb_settings_page' );
} );

add_action( 'admin_init', function () {
	if ( isset( $_POST['cb_regen'] ) && check_admin_referer( 'cb_regen' ) && current_user_can( 'manage_options' ) ) {
		cb_mcp_issue_token();
	}
	if ( isset( $_POST['cb_mcp_scope_save'] ) && check_admin_referer( 'cb_mcp_scope' ) && current_user_can( 'manage_options' ) ) {
		$scope = isset( $_POST['cb_mcp_scope'] ) ? sanitize_key( wp_unslash( $_POST['cb_mcp_scope'] ) ) : 'audit';
		update_option( CB_SCOPE_OPTION, 'admin' === $scope ? 'admin' : 'audit', false );
	}
	if ( isset( $_POST['cb_connector_save'] ) && check_admin_referer( 'cb_connector' ) && current_user_can( 'manage_options' ) ) {
		$c            = cb_connector();
		$c['enabled'] = ! empty( $_POST['cb_conn_enabled'] );
		$c['scope'] = ( isset( $_POST['cb_conn_scope'] ) && 'admin' === sanitize_key( wp_unslash( $_POST['cb_conn_scope'] ) ) ) ? 'admin' : 'audit';
		$c['server_url'] = isset( $_POST['cb_conn_server'] ) ? esc_url_raw( wp_unslash( $_POST['cb_conn_server'] ) ) : '';
        $route = isset( $_POST['cb_conn_route'] ) ? sanitize_key( wp_unslash( $_POST['cb_conn_route'] ) ) : '';
        $presets = cb_connector_route_presets();
        if ( isset( $presets[ $route ] ) ) {
            $c['server_url'] = $presets[ $route ];
        }
		$secret = isset( $_POST['cb_conn_secret'] ) ? sanitize_text_field( wp_unslash( $_POST['cb_conn_secret'] ) ) : '';
		if ( $secret !== '' ) {
			$c['secret'] = $secret;
		}
		if ( empty( $c['site_id'] ) ) {
			$c['site_id'] = wp_generate_password( 20, false );
		}
		if ( $c['enabled'] && empty( $c['paired_at'] ) ) {
			$c['paired_at'] = time();
		}
		update_option( CB_CONNECTOR_OPTION, $c );

		// Optional: announce this site to the hub right away.
		if ( ! empty( $_POST['cb_conn_register'] ) ) {
			cb_connector_register();
		}
	}
	if ( isset( $_POST['cb_activity_save'] ) && check_admin_referer( 'cb_activity' ) && current_user_can( 'manage_options' ) ) {
		update_option( CB_ACTIVITY_OPTION_ON, empty( $_POST['cb_activity_on'] ) ? '0' : '1', false );
		if ( ! empty( $_POST['cb_activity_clear'] ) ) {
			cb_activity_clear();
		}
	}
	if ( isset( $_POST['cb_edit_staging_save'] ) && current_user_can( 'manage_options' ) && ! defined( 'CB_FILE_EDIT_STAGING_DIR' ) ) {
		check_admin_referer( 'cb_edit_staging' );
		$submitted = $_POST['cb_edit_staging_dir'] ?? '';
		$path = is_string( $submitted ) ? trim( wp_unslash( $submitted ) ) : null;
		$directory = '' === $path ? '' : cb_file_edit_staging_root( $path, true );
		if ( is_wp_error( $directory ) ) {
			add_settings_error( 'cb_edit_staging', $directory->get_error_code(), $directory->get_error_message() );
		} else {
			update_option( 'cb_file_edit_staging_dir', $directory, false );
			add_settings_error( 'cb_edit_staging', 'cb_edit_staging_saved', __( 'Private file-edit storage settings saved.', 'wp-claude-bridge' ), 'success' );
		}
	}
} );

function cb_settings_page() {
	cb_mcp_migrate_token();
	if ( ! get_option( CB_TOKEN_HASH_OPTION ) ) cb_mcp_issue_token();
	$token_once = isset( $GLOBALS['cb_mcp_new_token_once'] ) ? $GLOBALS['cb_mcp_new_token_once'] : '';
	$mcp = rest_url( 'wp-agentra/v1/mcp' );
	?>
	<div class="wrap">
		<h1>WP Agentra <span style="font-size:13px;color:#888">v<?php echo esc_html( CB_VERSION ); ?></span></h1>
		<p><?php esc_html_e( 'This site is now a self-hosted MCP server: theme & plugin file editing, plugin creation, theme/plugin activation, preview, cache, and full WordPress + WooCommerce control (90+ tools).', 'wp-claude-bridge' ); ?></p>

    <h2 style="margin-top:24px"><?php esc_html_e( 'Secure MCP connection: Bearer header or OAuth', 'wp-claude-bridge' ); ?></h2>
    <p><code><?php echo esc_html( $mcp ); ?></code></p>
    <p class="description"><?php esc_html_e( 'Never put authentication tokens in URLs. Use Authorization: Bearer or OAuth.', 'wp-claude-bridge' ); ?></p>
    <?php if ( '' !== $token_once ) : ?>
      <div class="notice notice-warning inline"><p><strong><?php esc_html_e( 'Copy your newly issued secret now; it cannot be shown again.', 'wp-claude-bridge' ); ?></strong></p>
      <input type="text" readonly autocomplete="off" onclick="this.select()" style="width:100%;max-width:760px;font-family:monospace" value="<?php echo esc_attr( $token_once ); ?>"></div>
    <?php else : ?>
      <p class="description"><?php esc_html_e( 'Only the SHA-256 digest is stored. Rotate your token if you no longer have the secret.', 'wp-claude-bridge' ); ?></p>
    <?php endif; ?>
    <?php $alert = get_option( CB_AUTH_ALERT_OPTION, array() ); if ( ! empty( $alert['time'] ) ) : ?>
      <div class="notice notice-warning inline"><p><?php echo esc_html( sprintf( 'Recent authentication rate-limit: %s UTC; source %s; attempts %d.', gmdate( 'Y-m-d H:i', (int) $alert['time'] ), $alert['source'], (int) $alert['attempts'] ) ); ?></p></div>
    <?php endif; ?>
    <form method="post">
      <?php wp_nonce_field( 'cb_mcp_scope' ); ?>
      <input type="hidden" name="cb_mcp_scope_save" value="1">
      <h3><?php esc_html_e( 'Static token permissions', 'wp-claude-bridge' ); ?></h3>
      <select name="cb_mcp_scope">
        <option value="audit" <?php selected( cb_mcp_scope_setting(), 'audit' ); ?>>Audit-only (default)</option>
        <option value="admin" <?php selected( cb_mcp_scope_setting(), 'admin' ); ?>>Full administrator (high risk)</option>
      </select>
      <?php submit_button( __( 'Save token permissions', 'wp-claude-bridge' ), 'secondary' ); ?>
    </form>

		<h2 style="margin-top:24px"><?php esc_html_e( 'Alternative: OAuth via native Application Passwords', 'wp-claude-bridge' ); ?></h2>
		<p><?php echo wp_kses_post( __( 'Add a Custom Connector with the plain URL below. Claude sends you to WordPress’s own <b>Authorize Application</b> screen (one click, no header). Access is a standard Application Password you can revoke any time under <b>Users &rarr; Profile &rarr; Application Passwords</b>.', 'wp-claude-bridge' ) ); ?></p>
		<p><code style="font-size:13px;padding:6px;background:#f6f7f7;display:inline-block"><?php echo esc_html( $mcp ); ?></code></p>

		<h2 style="margin-top:24px"><?php esc_html_e( 'Alternative: Bearer header', 'wp-claude-bridge' ); ?></h2>
		<table class="form-table">
			<tr><th><?php esc_html_e( 'URL', 'wp-claude-bridge' ); ?></th><td><code><?php echo esc_html( $mcp ); ?></code></td></tr>
			<tr><th><?php esc_html_e( 'Header', 'wp-claude-bridge' ); ?></th><td><code>Authorization: Bearer &lt;secret-token&gt;</code></td></tr>
		</table>
		<?php $available_skills = cb_skill_list(); ?>
		<?php if ( $available_skills ) : ?>
			<h2 style="margin-top:24px"><?php esc_html_e( 'WordPress engineering playbooks', 'wp-claude-bridge' ); ?></h2>
			<p><?php
			$cb_skill_count = count( $available_skills );
			echo wp_kses_post( sprintf(
				/* translators: %s: number of playbooks, wrapped in bold. */
				_n(
					'%s playbook is available to the connected model as tools, MCP resources, and prompts. DigiWP installations load requested text on demand; the documents are not stored in this site’s webroot.',
					'%s playbooks are available to the connected model as tools, MCP resources, and prompts. DigiWP installations load requested text on demand; the documents are not stored in this site’s webroot.',
					$cb_skill_count,
					'wp-claude-bridge'
				),
				'<b>' . (int) $cb_skill_count . '</b>'
			) );
			?></p>
			<p class="description"><?php echo esc_html( implode( ', ', wp_list_pluck( $available_skills, 'name' ) ) ); ?></p>
		<?php else : ?>
			<h2 style="margin-top:24px"><?php esc_html_e( 'Engineering guidance', 'wp-claude-bridge' ); ?></h2>
			<p><?php esc_html_e( 'The playbook service is not configured or is temporarily unavailable. The built-in cookbook and all site-management tools remain available.', 'wp-claude-bridge' ); ?></p>
		<?php endif; ?>

		<h2 style="margin-top:24px">📕 <?php esc_html_e( 'Cookbook', 'wp-claude-bridge' ); ?></h2>
		<p><?php
		$cb_recipe_count = count( cb_cookbook_recipes() );
		echo wp_kses_post( sprintf(
			/* translators: %s: number of recipes, wrapped in bold. */
			_n(
				'The plugin ships %s ready-to-paste recipe — the jobs people actually hand to an AI on a WordPress site, each written for the tools above. The ones that fit this site’s stack also show on your <b>Dashboard</b>. The connected model can read them itself with <code>list_recipes</code> and <code>get_recipe</code>.',
				'The plugin ships %s ready-to-paste recipes — the jobs people actually hand to an AI on a WordPress site, each written for the tools above. The ones that fit this site’s stack also show on your <b>Dashboard</b>. The connected model can read them itself with <code>list_recipes</code> and <code>get_recipe</code>.',
				$cb_recipe_count,
				'wp-claude-bridge'
			),
			'<b>' . (int) $cb_recipe_count . '</b>'
		) );
		?></p>
		<p><a href="<?php echo esc_url( cb_cookbook_url() ); ?>" class="button"><?php esc_html_e( 'Browse the cookbook', 'wp-claude-bridge' ); ?></a></p>

		<h2 style="margin-top:24px"><?php esc_html_e( 'Connection modes (built-in fallback)', 'wp-claude-bridge' ); ?></h2>
		<p><?php esc_html_e( 'All fallback endpoints require secure Authorization or OAuth. URL and form tokens are rejected.', 'wp-claude-bridge' ); ?></p>
		<table class="form-table">
			<tr><th><?php esc_html_e( 'Primary (REST)', 'wp-claude-bridge' ); ?></th><td><code><?php echo esc_html( $mcp ); ?></code></td></tr>
			<?php if ( cb_mcp_short_url() ) : ?>
			<tr><th>/mcp</th><td><code><?php echo esc_html( cb_mcp_short_url() ); ?></code></td></tr>
			<?php endif; ?>
			<tr><th><?php esc_html_e( 'REST aliases', 'wp-claude-bridge' ); ?></th><td><code><?php echo esc_html( rest_url( 'claude-bridge/v1/sse' ) ); ?></code> · <code><?php echo esc_html( rest_url( 'claude-bridge/v1/rpc' ) ); ?></code></td></tr>
			<tr><th>admin-ajax</th><td><code><?php echo esc_html( admin_url( 'admin-ajax.php?action=cb_mcp' ) ); ?></code> <span class="description"><?php echo wp_kses_post( __( '— when <code>/wp-json/</code> REST routes are disabled', 'wp-claude-bridge' ) ); ?></span></td></tr>
			<tr><th><?php esc_html_e( 'Query-var', 'wp-claude-bridge' ); ?></th><td><code><?php echo esc_html( home_url( '/?cb_mcp=1' ) ); ?></code> <span class="description"><?php esc_html_e( '— when the REST API is fully off', 'wp-claude-bridge' ); ?></span></td></tr>
			<tr><th><?php esc_html_e( 'Response format', 'wp-claude-bridge' ); ?></th><td><?php echo wp_kses_post( __( 'JSON by default · append <code>&amp;transport=sse</code> for Server-Sent Events', 'wp-claude-bridge' ) ); ?></td></tr>
		</table>
		<p class="description"><?php esc_html_e( 'If your server drops Authorization headers, fix proxy forwarding or use OAuth. Query-string authentication is disabled.', 'wp-claude-bridge' ); ?></p>

		<form method="post"><?php wp_nonce_field( 'cb_regen' ); ?>
			<input type="hidden" name="cb_regen" value="1"><?php submit_button( __( 'Regenerate token', 'wp-claude-bridge' ), 'secondary' ); ?>
		</form>

		<hr style="margin:28px 0">
		<h2>🔗 <?php esc_html_e( 'Hub Connector Mode', 'wp-claude-bridge' ); ?> <span style="font-size:12px;color:#888"><?php esc_html_e( '— route everything through your server', 'wp-claude-bridge' ); ?></span></h2>
		<?php $conn = cb_connector(); ?>
		<p><?php echo wp_kses_post( __( 'Turn this plugin into a <b>bridge</b> instead of a directly-operable endpoint. When on, this site accepts MCP requests <b>only</b> when they are signed by your paired hub server — direct token, Application&nbsp;Password and logged-in access are refused. Nothing happens on the site except through <b>your</b> server (the relay).', 'wp-claude-bridge' ) ); ?></p>
		<?php if ( cb_connector_enabled() ) : ?>
			<div class="notice notice-success inline" style="margin:10px 0;padding:10px 12px"><?php
			echo wp_kses_post( sprintf(
				/* translators: %s: hub server URL, wrapped in <code>. */
				__( '<b>Connector mode is ON.</b> Direct MCP endpoints are locked; only %s can operate this site (HMAC-signed).', 'wp-claude-bridge' ),
				'<code>' . esc_html( $conn['server_url'] ? $conn['server_url'] : __( 'your hub server', 'wp-claude-bridge' ) ) . '</code>'
			) );
			?></div>
		<?php else : ?>
			<div class="notice notice-info inline" style="margin:10px 0;padding:10px 12px"><?php echo wp_kses_post( __( 'Connector mode is <b>off</b> — this site still works as a standalone MCP server via the URLs above.', 'wp-claude-bridge' ) ); ?></div>
		<?php endif; ?>
		<form method="post"><?php wp_nonce_field( 'cb_connector' ); ?>
			<input type="hidden" name="cb_connector_save" value="1">
			<table class="form-table">
				<tr><th scope="row"><?php esc_html_e( 'Enable connector mode', 'wp-claude-bridge' ); ?></th><td>
					<label><input type="checkbox" name="cb_conn_enabled" value="1" <?php checked( ! empty( $conn['enabled'] ) ); ?>> <?php esc_html_e( 'Only accept commands signed by my hub server', 'wp-claude-bridge' ); ?></label>
				</td></tr>
        <tr><th scope="row"><?php esc_html_e( 'Hub permissions', 'wp-claude-bridge' ); ?></th><td>
          <select name="cb_conn_scope">
            <option value="audit" <?php selected( cb_mcp_scope_setting( 'connector' ), 'audit' ); ?>>Audit-only (default)</option>
            <option value="admin" <?php selected( cb_mcp_scope_setting( 'connector' ), 'admin' ); ?>>Full administrator (high risk)</option>
          </select>
        </td></tr>
				<tr><th scope="row"><?php esc_html_e( 'Regional connection route', 'wp-claude-bridge' ); ?></th><td>
          <select name="cb_conn_route">
            <option value=""><?php esc_html_e( 'Use custom / panel-provided URL below', 'wp-claude-bridge' ); ?></option>
            <option value="intl"><?php esc_html_e( 'International hub — direct', 'wp-claude-bridge' ); ?></option>
            <option value="ir"><?php esc_html_e( 'Iran hub — direct', 'wp-claude-bridge' ); ?></option>
            <option value="ir_to_intl"><?php esc_html_e( 'International account — via Iran', 'wp-claude-bridge' ); ?></option>
            <option value="intl_to_ir"><?php esc_html_e( 'Iran account — via international server', 'wp-claude-bridge' ); ?></option>
          </select>
          <p class="description"><?php esc_html_e( 'Keep your current shared secret. Select the same region in the site Hosting settings; the pairing stays with your original hub.', 'wp-claude-bridge' ); ?></p>
        </td></tr>
        <tr><th scope="row"><?php esc_html_e( 'Hub server URL', 'wp-claude-bridge' ); ?></th><td>
					<input type="url" name="cb_conn_server" class="regular-text" placeholder="https://api.digiwp.com/v1" value="<?php echo esc_attr( $conn['server_url'] ); ?>">
					<p class="description"><?php esc_html_e( 'Your server’s API base — the only origin allowed to drive this site.', 'wp-claude-bridge' ); ?></p>
				</td></tr>
				<tr><th scope="row"><?php esc_html_e( 'Shared secret', 'wp-claude-bridge' ); ?></th><td>
					<input type="password" name="cb_conn_secret" class="regular-text" autocomplete="new-password" placeholder="<?php echo $conn['secret'] ? esc_attr__( '•••••••• (saved — leave blank to keep)', 'wp-claude-bridge' ) : esc_attr__( 'paste the secret generated by your hub', 'wp-claude-bridge' ); ?>">
					<p class="description"><?php esc_html_e( 'Used to HMAC-sign every request. Generate it on your hub and paste it here once.', 'wp-claude-bridge' ); ?></p>
				</td></tr>
				<tr><th scope="row"><?php esc_html_e( 'Site key', 'wp-claude-bridge' ); ?></th><td>
					<code><?php echo esc_html( $conn['site_id'] ? $conn['site_id'] : __( '— (created on save)', 'wp-claude-bridge' ) ); ?></code>
					<p class="description"><?php esc_html_e( 'Give this to your hub so it can address this site.', 'wp-claude-bridge' ); ?></p>
				</td></tr>
				<tr><th scope="row"><?php esc_html_e( 'On save', 'wp-claude-bridge' ); ?></th><td>
					<label><input type="checkbox" name="cb_conn_register" value="1"> <?php echo wp_kses_post( __( 'Announce this site to the hub now (POST <code>/connector/register</code>)', 'wp-claude-bridge' ) ); ?></label>
				</td></tr>
			</table>
			<?php submit_button( __( 'Save connector settings', 'wp-claude-bridge' ) ); ?>
		</form>

		<h2><?php esc_html_e( 'Private file-edit storage', 'wp-claude-bridge' ); ?></h2>
		<?php settings_errors( 'cb_edit_staging' ); ?>
		<p><?php esc_html_e( 'Use an existing directory on the same mount as the files being edited. It must be writable by PHP and outside every web-served path. On Unix, give the directory to the PHP user with permissions 0700.', 'wp-claude-bridge' ); ?></p>
		<?php if ( defined( 'CB_FILE_EDIT_STAGING_DIR' ) ) : ?>
			<p><?php esc_html_e( 'The host manages this setting through CB_FILE_EDIT_STAGING_DIR in wp-config.php.', 'wp-claude-bridge' ); ?></p>
		<?php else : ?>
			<form method="post">
				<?php wp_nonce_field( 'cb_edit_staging' ); ?>
				<input type="hidden" name="cb_edit_staging_save" value="1">
				<label for="cb-edit-staging-dir"><?php esc_html_e( 'Absolute private directory path', 'wp-claude-bridge' ); ?></label>
				<input type="text" id="cb-edit-staging-dir" name="cb_edit_staging_dir" class="large-text" value="<?php echo esc_attr( get_option( 'cb_file_edit_staging_dir', '' ) ); ?>">
				<p class="description"><?php esc_html_e( 'Leave blank to check PHP and WordPress temporary storage, then the tmp directory beside the document root and its parent. Only a private stage outside the web roots on the target mount can be used.', 'wp-claude-bridge' ); ?></p>
				<?php submit_button( __( 'Save private file-edit storage', 'wp-claude-bridge' ) ); ?>
			</form>
		<?php endif; ?>

		<?php if ( cb_connector_enabled() && cb_connector_wordpress_access_supported() && current_user_can( 'manage_options' ) ) : ?>
			<h3 id="cb-wordpress-access"><?php esc_html_e( 'Verify a DigiWP account', 'wp-claude-bridge' ); ?></h3>
			<p><?php esc_html_e( 'Approve read-only access on this site. Enter the email of the DigiWP account you intend to approve and its verification code.', 'wp-claude-bridge' ); ?></p>
			<?php cb_connector_wordpress_access_notice(); ?>
			<form method="post" action="#cb-wordpress-access">
				<?php wp_nonce_field( 'cb_wordpress_access' ); ?>
				<input type="hidden" name="cb_wordpress_access" value="1">
				<p><label for="cb-access-email"><?php esc_html_e( 'DigiWP account email', 'wp-claude-bridge' ); ?></label><br>
				<input id="cb-access-email" name="cb_access_email" type="email" class="regular-text" required></p>
				<p><label for="cb-access-code"><?php esc_html_e( 'Verification code', 'wp-claude-bridge' ); ?></label><br>
				<input id="cb-access-code" name="cb_access_code" type="text" dir="ltr" class="regular-text" maxlength="57" autocomplete="off" spellcheck="false" required></p>
				<?php submit_button( __( 'Approve read-only access', 'wp-claude-bridge' ) ); ?>
			</form>
		<?php endif; ?>

		<hr style="margin:28px 0">
		<h2 id="cb-activity">📓 <?php esc_html_e( 'Activity log', 'wp-claude-bridge' ); ?> <span style="font-size:12px;color:#888"><?php
		echo esc_html( sprintf(
			/* translators: %d: maximum number of log entries kept. */
			__( '— the last %d tool calls', 'wp-claude-bridge' ),
			(int) CB_ACTIVITY_MAX
		) );
		?></span></h2>
		<?php
		$cb_last = cb_last_seen();
		$cb_log  = cb_activity_entries();
		?>
		<p><?php esc_html_e( 'Last authorized call:', 'wp-claude-bridge' ); ?> <b><?php echo esc_html( $cb_last ? cb_time_ago( $cb_last ) . ' (' . wp_date( 'Y-m-d H:i', $cb_last ) . ')' : __( 'never', 'wp-claude-bridge' ) ); ?></b>.</p>
		<?php if ( $cb_log ) : ?>
			<table class="widefat striped" style="max-width:820px">
				<thead><tr><th><?php esc_html_e( 'When', 'wp-claude-bridge' ); ?></th><th><?php esc_html_e( 'Call', 'wp-claude-bridge' ); ?></th><th><?php esc_html_e( 'Result', 'wp-claude-bridge' ); ?></th><th style="text-align:right"><?php esc_html_e( 'Took', 'wp-claude-bridge' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( $cb_log as $cb_e ) : ?>
					<tr>
						<td style="white-space:nowrap"><?php echo esc_html( wp_date( 'Y-m-d H:i:s', $cb_e['t'] ) ); ?></td>
						<td><code style="font-size:12px"><?php echo esc_html( cb_activity_label( $cb_e ) ); ?></code></td>
						<td><?php echo empty( $cb_e['ok'] ) ? '<span style="color:#b32d2e">' . esc_html__( 'error', 'wp-claude-bridge' ) . '</span>' : esc_html__( 'ok', 'wp-claude-bridge' ); ?></td>
						<td style="text-align:right"><?php
						/* translators: %d: duration in milliseconds. */
						echo esc_html( sprintf( __( '%d ms', 'wp-claude-bridge' ), (int) $cb_e['ms'] ) );
						?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php else : ?>
			<p class="description"><?php esc_html_e( 'Nothing logged yet — the log fills up as Claude works on this site.', 'wp-claude-bridge' ); ?></p>
		<?php endif; ?>
		<form method="post" style="margin-top:12px"><?php wp_nonce_field( 'cb_activity' ); ?>
			<input type="hidden" name="cb_activity_save" value="1">
			<p><label><input type="checkbox" name="cb_activity_on" value="1" <?php checked( cb_activity_enabled() ); ?>> <?php esc_html_e( 'Log tool calls (tool name, transport, result and duration — never arguments or content)', 'wp-claude-bridge' ); ?></label></p>
			<p><label><input type="checkbox" name="cb_activity_clear" value="1"> <?php esc_html_e( 'Clear the log now', 'wp-claude-bridge' ); ?></label></p>
			<?php submit_button( __( 'Save log settings', 'wp-claude-bridge' ), 'secondary' ); ?>
		</form>
	</div>
	<?php
}

/* ============================================================================
 * 9. ACTIVITY LOG
 * A tiny ring buffer of what the connected model actually did on this site,
 * so the dashboard widget can show "Connected · active 2 hours ago" and the
 * last few calls. Stored in one non-autoloaded option; never grows.
 * ========================================================================== */

/** Is call logging on? (Option, default on.) */
function cb_activity_enabled() {
	return get_option( CB_ACTIVITY_OPTION_ON, '1' ) === '1';
}

/** Get (or set) the transport the current call arrived on: rest | mcp. */
function cb_activity_channel( $set = null ) {
	static $channel = 'rest';
	if ( $set !== null ) {
		$channel = $set;
	}
	return $channel;
}

/** Record one tool call. Keeps the newest CB_ACTIVITY_MAX entries. */
function cb_activity_record( $tool, $ok, $ms ) {
	// "Last seen" only needs minute accuracy — don't write it on every call.
	$now = time();
	if ( $now - cb_last_seen() > MINUTE_IN_SECONDS ) {
		update_option( CB_LASTSEEN_OPTION, $now, false );
	}
	if ( ! cb_activity_enabled() ) {
		return;
	}
	$log = get_option( CB_ACTIVITY_OPTION, array() );
	if ( ! is_array( $log ) ) {
		$log = array();
	}
	array_unshift( $log, array(
		't'    => $now,
		'tool' => (string) $tool,
		'ch'   => cb_activity_channel(),
		'ok'   => $ok ? 1 : 0,
		'ms'   => (int) $ms,
	) );
	if ( count( $log ) > CB_ACTIVITY_MAX ) {
		$log = array_slice( $log, 0, CB_ACTIVITY_MAX );
	}
	update_option( CB_ACTIVITY_OPTION, $log, false );
}

/** Newest-first log entries. */
function cb_activity_entries( $limit = 0 ) {
	$log = get_option( CB_ACTIVITY_OPTION, array() );
	if ( ! is_array( $log ) ) {
		return array();
	}
	return $limit > 0 ? array_slice( $log, 0, $limit ) : $log;
}

function cb_activity_clear() {
	update_option( CB_ACTIVITY_OPTION, array(), false );
}

/** Unix time of the last authorized call, or 0 if this site was never driven. */
function cb_last_seen() {
	return (int) get_option( CB_LASTSEEN_OPTION, 0 );
}

/** Render one entry the way it looked on the wire. */
function cb_activity_label( $entry ) {
	$tool = isset( $entry['tool'] ) ? $entry['tool'] : '?';
	$ch   = isset( $entry['ch'] ) ? $entry['ch'] : 'rest';
	if ( $ch === 'mcp' ) {
		return 'MCP tools/call → ' . $tool;
	}
	return 'POST /claude-bridge/v1/tool/' . $tool;
}

/* ============================================================================
 * 10. COOKBOOK
 * A library of ready-to-paste prompts — "recipes" — for the things people
 * actually ask an AI to do on a WordPress site. Each recipe knows which
 * stack it needs (WooCommerce, Elementor, a block theme…), so the dashboard
 * widget can surface the ones that fit THIS site.
 * ========================================================================== */

/** What this site is built on — the keys recipes match against. */
function cb_site_stack() {
	static $stack = null;
	if ( $stack !== null ) {
		return $stack;
	}
	$active = (array) get_option( 'active_plugins', array() );
	if ( is_multisite() ) {
		$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
	}
	$has = function ( $needles ) use ( $active ) {
		foreach ( (array) $needles as $n ) {
			foreach ( $active as $p ) {
				if ( strpos( $p, $n ) === 0 ) {
					return true;
				}
			}
		}
		return false;
	};

	$stack = array();
	if ( $has( 'woocommerce/' ) || class_exists( 'WooCommerce' ) ) {
		$stack[] = 'woocommerce';
	}
	if ( $has( array( 'elementor/', 'elementor-pro/' ) ) || did_action( 'elementor/loaded' ) ) {
		$stack[] = 'elementor';
	}
	if ( $has( array( 'seo-by-rank-math/', 'wordpress-seo/', 'all-in-one-seo-pack/', 'wp-seopress/' ) ) ) {
		$stack[] = 'seo';
	}
	if ( $has( array( 'advanced-custom-fields/', 'advanced-custom-fields-pro/', 'secure-custom-fields/' ) ) || class_exists( 'ACF' ) ) {
		$stack[] = 'acf';
	}
	if ( $has( array( 'contact-form-7/', 'wpforms-lite/', 'wpforms/', 'gravityforms/', 'fluentform/' ) ) ) {
		$stack[] = 'forms';
	}
	if ( $has( array( 'litespeed-cache/', 'wp-rocket/', 'w3-total-cache/', 'wp-super-cache/', 'wp-fastest-cache/' ) ) ) {
		$stack[] = 'cache';
	}
	if ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ) {
		$stack[] = 'block-theme';
	} else {
		$stack[] = 'classic-theme';
	}
	if ( is_multisite() ) {
		$stack[] = 'multisite';
	}
	return $stack;
}

/** Human labels for the stack keys, used on recipe cards. */
function cb_stack_labels() {
	return array(
		'woocommerce'   => 'WooCommerce',
		'elementor'     => 'Elementor',
		'seo'           => __( 'SEO plugin', 'wp-claude-bridge' ),
		'acf'           => 'ACF',
		'forms'         => __( 'Forms', 'wp-claude-bridge' ),
		'cache'         => __( 'Caching plugin', 'wp-claude-bridge' ),
		'block-theme'   => __( 'Block theme', 'wp-claude-bridge' ),
		'classic-theme' => __( 'Classic theme', 'wp-claude-bridge' ),
		'multisite'     => __( 'Multisite', 'wp-claude-bridge' ),
	);
}

/**
 * The cookbook itself.
 *
 * id       — stable slug, also the anchor on the cookbook page
 * title    — what the recipe does
 * tags     — browsing/filtering labels
 * requires — stack keys; the recipe is offered when the site has ANY of them.
 *            Empty means it fits every site.
 * time     — rough wall-clock estimate
 * summary  — one line, shown on the card
 * prompt   — the thing you paste into Claude; [brackets] are yours to fill in
 * tools    — bridge tools the model will reach for
 */
function cb_cookbook_recipes() {
	// Served centrally so a new or corrected recipe reaches every site the next
	// day, rather than whenever that site next updates this plugin — and the
	// sites running a year-old build are the ones whose owners most need one.
	//
	// The bundled copy below is the fallback, not the source. A site that cannot
	// reach our server still has its playbooks, which matters because losing
	// connectivity and needing a playbook tend to happen at the same time.
	$cached = get_transient( 'cb_cookbook' );
	if ( is_array( $cached ) && $cached ) {
		return $cached;
	}
	$base = cb_service_base();
	if ( $base ) {
		$res = wp_remote_get( rtrim( $base, '/' ) . '/cookbook', array( 'timeout' => 15 ) );
		if ( ! is_wp_error( $res ) && 200 === wp_remote_retrieve_response_code( $res ) ) {
			$body = json_decode( wp_remote_retrieve_body( $res ), true );
			if ( ! empty( $body['recipes'] ) && is_array( $body['recipes'] ) ) {
				set_transient( 'cb_cookbook', $body['recipes'], DAY_IN_SECONDS );
				return $body['recipes'];
			}
		}
	}
	return cb_cookbook_bundled();
}

/** The copy shipped with the plugin, used when the server is unreachable. */
function cb_cookbook_bundled() {
	$r = array();

	/* ---- Security, health, troubleshooting ------------------------------ */

	$r[] = array(
		'id'       => 'security-audit',
		'title'    => 'Run a Security Audit and Fix What It Finds',
		'tags'     => array( 'Security', 'Code review' ),
		'requires' => array(),
		'time'     => '20–40 min',
		'summary'  => 'Review every custom theme and plugin file for the vulnerabilities that actually get sites hacked, then patch them one at a time.',
		'tools'    => array( 'list_wp_skills', 'get_wp_skill', 'list_plugins', 'list_files', 'read_file', 'edit_file' ),
		'prompt'   => 'Audit this WordPress site for security problems in the code we control.

Before the numbered steps, load the on-demand wp-security-review playbook (list_wp_skills, then get_wp_skill) and follow it.

1. Scope: the active theme plus these custom plugins: [plugin folder names, or "every plugin not from wordpress.org"]. Skip well-known third-party plugins.
2. Look for missing capability checks, missing nonces on form/AJAX/REST handlers, unescaped output, unsanitized input, direct SQL without $wpdb->prepare, unrestricted file uploads, and dynamic code execution or unsafe deserialization on user input.
3. Report findings first, ranked by how exploitable they are, with file:line and a one-line proof of how it would be abused. Do not change anything yet.
4. Then fix them one file at a time, showing me the diff before each edit, starting with the worst.

Do not touch wp-config.php or core files.',
	);

	$r[] = array(
		'id'       => 'white-screen',
		'title'    => 'Track Down the Plugin Breaking a Page',
		'tags'     => array( 'Troubleshooting', 'Plugins' ),
		'requires' => array(),
		'time'     => '5–15 min',
		'summary'  => 'A page is white, fatal, or "critical error". Bisect the active plugins automatically and name the culprit.',
		'tools'    => array( 'conflict_scan', 'render_page', 'site_info', 'read_file' ),
		'prompt'   => 'This page is broken: [full URL of the broken page]. It shows [white screen / "There has been a critical error" / wrong layout].

Use the conflict_scan tool on that URL to find which active plugin causes it. Skip these plugins so the shop keeps working during the scan: [comma-separated plugin files, or "none"]. Run it now — I understand each plugin is briefly off during its own test.

When you have the culprit: explain what it collides with, check the debug log if one is readable, and propose the smallest safe fix (a snippet, a version pin, or a replacement plugin). Ask me before deactivating anything permanently.',
	);

	$r[] = array(
		'id'       => 'speed-audit',
		'title'    => 'Find What Is Actually Making This Site Slow',
		'tags'     => array( 'Performance' ),
		'requires' => array(),
		'time'     => '20–40 min',
		'summary'  => 'Hunt down slow queries, uncached loops, autoloaded option bloat and render-blocking assets — then fix the top offenders.',
		'tools'    => array( 'get_wp_skill', 'db_query', 'read_file', 'edit_file', 'render_page', 'flush_cache' ),
		'prompt'   => 'Find out why [page URL, e.g. the shop or homepage] is slow, and fix the top three causes.

Before the numbered steps, load the on-demand wp-performance-review playbook and follow it.

1. Check the size of autoloaded options with db_query (sum of option data where autoload = yes, plus the ten biggest rows) and tell me what is bloating it.
2. Read the active theme and our custom plugins for the classic offenders: queries inside loops, posts_per_page => -1, meta_query without an index, uncached remote requests, get_option in a loop, missing transients.
3. Render the page and list render-blocking scripts and styles that are loaded site-wide but only used on one template.
4. Report findings ranked by expected impact, then fix the top three, showing me each diff first. Flush caches when done.',
	);

	$r[] = array(
		'id'       => 'plugin-bloat',
		'title'    => 'Audit Plugin Bloat and Retire the Dead Weight',
		'tags'     => array( 'Maintenance', 'Plugins' ),
		'requires' => array(),
		'time'     => '15–30 min',
		'summary'  => 'Inventory every plugin, flag the abandoned and the redundant, and lay out a safe removal order.',
		'tools'    => array( 'list_plugins', 'site_info', 'db_query', 'set_plugin_state' ),
		'prompt'   => 'Give me an honest inventory of the plugins on this site.

List every installed plugin with version and active state. For each one tell me: what it does here, whether anything on the site still uses it, whether two plugins overlap (two SEO plugins, three caching plugins, four form plugins), and which look abandoned or superseded by core.

Then give me a removal plan in a safe order — deactivate first, what to watch after each removal, and what data each one leaves behind in the database. Do not deactivate or delete anything until I confirm the list.',
	);

	$r[] = array(
		'id'       => 'user-audit',
		'title'    => 'Audit Users, Roles and Admin Access',
		'tags'     => array( 'Security', 'Users' ),
		'requires' => array(),
		'time'     => '10–20 min',
		'summary'  => 'Find stale administrators, unexpected role grants and accounts nobody remembers creating.',
		'tools'    => array( 'list_users', 'get_users', 'db_query', 'update_users' ),
		'prompt'   => 'Audit who can get into this site.

List every user with the administrator or editor role, when they last posted, and their registration date. Use db_query to check usermeta for capability grants that do not match a normal role, and flag any account whose email domain is not [our domain].

Give me a table of "keep / downgrade / remove", with a reason per row. Do not change any account until I approve the table — then apply exactly what I approve.',
	);

	$r[] = array(
		'id'       => 'health-report',
		'title'    => 'Weekly Site Health Report',
		'tags'     => array( 'Reporting', 'Maintenance' ),
		'requires' => array(),
		'time'     => '5–10 min',
		'summary'  => 'One readable status page: versions, content counts, pending updates, database weight and anything that changed.',
		'tools'    => array( 'site_info', 'count_posts', 'count_terms', 'list_plugins', 'db_query', 'list_comments' ),
		'prompt'   => 'Write me a site health report for this WordPress install, in plain language, as a short markdown document.

Cover: WordPress and PHP versions, active theme, how many plugins are active vs installed and which are outdated, content counts by post type and status, pending comments and spam, the ten largest database tables, total autoloaded option size, and the last few things changed on the site.

End with a "what I would do this week" section: at most five concrete items, ordered by value. No filler.',
	);

	/* ---- Building things ------------------------------------------------- */

	$r[] = array(
		'id'       => 'build-plugin',
		'title'    => 'Turn a Plain-English Spec into a Real Plugin',
		'tags'     => array( 'Development', 'Plugins' ),
		'requires' => array(),
		'time'     => '30–60 min',
		'summary'  => 'Describe the behaviour you want; get a properly structured, escaped, nonce-checked plugin scaffolded and activated on the site.',
		'tools'    => array( 'get_wp_skill', 'create_plugin', 'write_file', 'edit_file', 'set_plugin_state' ),
		'prompt'   => 'Build me a small WordPress plugin on this site.

What it should do: [describe the behaviour in plain language — e.g. "add a Delivery Date field to the checkout, store it on the order, show it in the admin order screen and in the order confirmation email"].

Rules:
- Load the on-demand wp-plugin-development playbook first and follow it.
- Follow WordPress plugin structure and naming conventions; keep bootstrap, hooks, and business logic separated where the size warrants it.
- Prefix everything with [your prefix], text domain [your-text-domain].
- Escape all output, sanitize all input, check capabilities and nonces on every write path.
- Scaffold with create_plugin, then write the real files. Show me the plan and the file list before you write code.
- Activate it when it is done and tell me exactly how to test it.',
	);

	$r[] = array(
		'id'       => 'rest-endpoint',
		'title'    => 'Add a Custom REST Endpoint the Right Way',
		'tags'     => array( 'Development', 'REST API' ),
		'requires' => array(),
		'time'     => '20–40 min',
		'summary'  => 'A registered route with a real permission callback, an argument schema, and a response shape that will not drift.',
		'tools'    => array( 'get_wp_skill', 'write_file', 'edit_file', 'wp_rest' ),
		'prompt'   => 'Add a REST endpoint to this site.

Route: [namespace/v1/thing]. It should [what it returns or accepts]. Who may call it: [logged-out / logged-in / a specific capability].

Load the on-demand wp-rest-api-development playbook first and follow it. Use a real permission_callback (never __return_true unless the data is genuinely public and you say so out loud), an args schema with sanitize and validate callbacks, and a documented response shape.

Put it in [existing plugin folder, or scaffold a new one]. When it is live, call it through the bridge and show me the actual response.',
	);

	$r[] = array(
		'id'       => 'child-theme',
		'title'    => 'Restyle the Site Safely with a Child Theme',
		'tags'     => array( 'Theme', 'Design' ),
		'requires' => array(),
		'time'     => '20–40 min',
		'summary'  => 'Move custom CSS and template overrides out of the parent theme so the next update stops eating your work.',
		'tools'    => array( 'list_themes', 'list_files', 'read_file', 'write_file', 'preview_url', 'activate_theme' ),
		'prompt'   => 'Set up a proper child theme for the active theme on this site, then move my customizations into it.

1. Create the child theme (style.css header, functions.php enqueueing the parent stylesheet correctly, screenshot optional).
2. Find customizations that currently live in the parent theme or in Additional CSS and move them across, template overrides included.
3. Then make this design change: [describe the change — colors, spacing, header layout, fonts].
4. Give me a preview URL of the child theme before activating anything. I will tell you when to activate.',
	);

	$r[] = array(
		'id'       => 'preview-before-publish',
		'title'    => 'Redesign a Theme and Preview It Before Publishing',
		'tags'     => array( 'Theme', 'Design' ),
		'requires' => array(),
		'time'     => '30–60 min',
		'summary'  => 'Work on an inactive theme, look at it through a tokened preview URL, and only publish when it is right.',
		'tools'    => array( 'list_themes', 'read_file', 'write_file', 'edit_file', 'preview_url', 'render_page', 'activate_theme' ),
		'prompt'   => 'Redesign [theme slug] without touching the live site.

The theme is installed but not active. Work directly in its files, then give me a preview_url so I can see it while visitors still get the current design.

The brief: [what should change — "make it feel like [reference site]", brand colors [hex codes], the header should [ … ]].

Iterate with me on the preview. Render the page yourself between changes to check you did not break the layout. Only activate the theme when I say so.',
	);

	$r[] = array(
		'id'       => 'landing-page',
		'title'    => 'Build a Landing Page from a Brief',
		'tags'     => array( 'Content', 'Design' ),
		'requires' => array(),
		'time'     => '20–40 min',
		'summary'  => 'One paragraph of intent in, a complete published page with real sections and internal links out.',
		'tools'    => array( 'create_pages', 'update_pages', 'list_pages', 'upload_media_from_url', 'render_page' ),
		'prompt'   => 'Build a landing page on this site.

Goal: [what the page must get people to do]. Audience: [who they are]. Offer: [what we are selling or giving away]. Tone: [how it should read].

Structure it as hero, problem, solution, proof, objections, call to action — adapt if something else fits better and tell me why. Match the existing site voice: read two or three published pages first.

Create it as a draft at [/slug], link it from [where], and give me the preview link. Do not publish until I approve.',
	);

	$r[] = array(
		'id'       => 'block-landing-page',
		'title'    => 'Compose a Landing Page Out of Gutenberg Blocks',
		'tags'     => array( 'Content', 'Design' ),
		'requires' => array(),
		'time'     => '20–40 min',
		'summary'  => 'Design with the block palette this site actually has, preview the exact markup before writing, and land it as a draft for human review.',
		'tools'    => array( 'list_block_types', 'render_blocks', 'create_block_page', 'append_blocks', 'render_page' ),
		'prompt'   => 'Build a landing page on this site out of native Gutenberg blocks.

Brief: [what the page must get people to do], audience [who they are], tone [how it should read].

1. Call list_block_types to see the block palette actually registered here — theme blocks included. Design with what exists; do not invent block names.
2. Draft the section structure (hero, problem, solution, proof, objections, call to action — adapt when something fits better and tell me why) and each block\'s attributes.
3. Compile the specs with render_blocks and show me the markup before anything is created. Iterate there — that tool saves nothing.
4. Create the page with create_block_page as a DRAFT. Do not publish.
5. If I later ask for more sections on that page, use append_blocks — it edits the live page in place, so ask me first each time.

Match the voice of the existing site: read two or three published pages first. Never publish without my approval.',
	);

	$r[] = array(
		'id'       => 'navigation-rebuild',
		'title'    => 'Rebuild the Site Navigation',
		'tags'     => array( 'Content', 'UX' ),
		'requires' => array(),
		'time'     => '15–30 min',
		'summary'  => 'Audit the menus against what the site actually contains, then rebuild them so people can find things.',
		'tools'    => array( 'list_menus', 'list_menu_items', 'create_menu_items', 'update_menu_items', 'delete_menu_items', 'list_pages' ),
		'prompt'   => 'Fix this site\'s navigation.

List every menu and every menu item, and cross-check against the published pages and post types. Tell me which items point at missing or redirected pages, which important pages are unreachable from the menu, and where the hierarchy is confusing.

Then propose a new structure for [menu name] — maximum [number] top-level items — and once I approve it, build it. Keep the old menu intact until the new one is live.',
	);

	/* ---- Content, media, SEO --------------------------------------------- */

	$r[] = array(
		'id'       => 'alt-text-sweep',
		'title'    => 'Fill In Every Missing Image Alt Text',
		'tags'     => array( 'Media', 'Accessibility', 'SEO' ),
		'requires' => array(),
		'time'     => '15–30 min',
		'summary'  => 'Find media items with no alt text, write descriptive alternatives that fit the page they are used on, and save them.',
		'tools'    => array( 'list_media', 'get_media', 'update_media', 'db_query', 'get_meta', 'update_meta' ),
		'prompt'   => 'Fix the missing image alt text on this site.

Find attachments with an empty _wp_attachment_image_alt. For each one, look at the filename, caption and the post it is attached to, then write an alt text that describes what is in the image for someone who cannot see it — not a keyword list, and no "image of".

Do the first ten, show me the before/after table, and wait for my go-ahead before doing the rest. Skip purely decorative images and tell me which ones you skipped.',
	);

	$r[] = array(
		'id'       => 'content-calendar',
		'title'    => 'Draft and Schedule a Month of Posts',
		'tags'     => array( 'Content' ),
		'requires' => array(),
		'time'     => '30–60 min',
		'summary'  => 'Turn a list of topics into scheduled drafts with categories, tags, excerpts and internal links already in place.',
		'tools'    => array( 'list_posts', 'create_posts', 'update_posts', 'list_categories', 'create_tags' ),
		'prompt'   => 'Plan and draft a month of posts for this site.

Topics: [list them, or say "propose them from what already ranks here"]. Publishing rhythm: [e.g. every Tuesday and Thursday at 09:00]. Length: [words]. Voice: read the five most recent published posts and match them.

For each post: a working title, an excerpt, the right existing category (do not invent new ones without asking), tags, and two or three internal links to relevant existing posts. Create them as scheduled drafts. Give me the calendar as a table when you are done.',
	);

	$r[] = array(
		'id'       => 'bulk-find-replace',
		'title'    => 'Bulk Find-and-Replace Across Posts and Pages',
		'tags'     => array( 'Content', 'Maintenance' ),
		'requires' => array(),
		'time'     => '10–20 min',
		'summary'  => 'Change a name, a URL or a phone number everywhere it appears — with a dry run first and revisions to fall back on.',
		'tools'    => array( 'search', 'db_query', 'get_posts', 'update_posts', 'list_revisions', 'restore_revision' ),
		'prompt'   => 'Replace [old text] with [new text] across this site\'s content.

First, a dry run: use search and db_query to show me every post, page and custom post type item that contains it, with the surrounding sentence, and count them. Include post content, excerpts and titles. Flag anything inside a shortcode, a block attribute or a URL, because those need care.

After I approve the list, apply the change post by post so WordPress records a revision each time, and give me the list of edited IDs so we can roll back.',
	);

	$r[] = array(
		'id'       => 'media-cleanup',
		'title'    => 'Spring-Clean the Media Library',
		'tags'     => array( 'Media', 'Performance' ),
		'requires' => array(),
		'time'     => '20–40 min',
		'summary'  => 'Find oversized, duplicated and completely unused uploads, and get the disk back without breaking a page.',
		'tools'    => array( 'list_media', 'db_query', 'delete_media', 'get_posts' ),
		'prompt'   => 'Clean up the media library on this site.

Report, do not delete yet: the 30 largest files with their dimensions, images wider than 2500px that are only ever displayed small, obvious duplicates (same name with -1, -2 suffixes), and attachments that no post, page, meta field or theme option references.

For the unused list, be conservative and say how you checked. Then propose what to delete and what to regenerate at a sane size. I will approve in batches.',
	);

	$r[] = array(
		'id'       => 'broken-links',
		'title'    => 'Find Broken Links and Fix the 404s',
		'tags'     => array( 'SEO', 'Maintenance' ),
		'requires' => array(),
		'time'     => '20–40 min',
		'summary'  => 'Crawl your own content for dead internal links, missing images and old URLs, then repair or redirect them.',
		'tools'    => array( 'db_query', 'search', 'get_posts', 'update_posts', 'render_page', 'preview_url' ),
		'prompt'   => 'Find and fix broken links on this site.

Pull every internal link and image URL out of published content, check which ones resolve, and give me a table of broken targets with the posts that link to them.

For each broken link, propose the fix: the correct current URL, a redirect, or removal. Apply the ones I approve, editing the content directly. List anything that needs a redirect rule I have to add at the server or plugin level.',
	);

	$r[] = array(
		'id'       => 'accessibility-pass',
		'title'    => 'Accessibility Pass on the Templates People Actually Use',
		'tags'     => array( 'Accessibility', 'Theme' ),
		'requires' => array(),
		'time'     => '30–60 min',
		'summary'  => 'Keyboard traps, unlabelled controls, heading order and focus states — reviewed in the markup and fixed at the source.',
		'tools'    => array( 'get_wp_skill', 'render_page', 'read_file', 'edit_file' ),
		'prompt'   => 'Do an accessibility pass on this site.

Load the on-demand wp-accessibility-review playbook and follow it. Templates to review: [homepage, single post, the main archive, checkout — adjust to this site].

Render each one and check the real markup: heading order, landmarks, form labels, alt text, focus styles, keyboard operability of menus and modals, ARIA that contradicts the element it sits on, and controls that are only reachable with a mouse.

Report issues grouped by template with the offending markup, then fix them in the theme files, showing me each diff. Do not add an accessibility overlay.',
	);

	/* ---- Stack-specific: block themes ------------------------------------ */

	$r[] = array(
		'id'       => 'theme-json-rebrand',
		'title'    => 'Rebrand the Whole Site from theme.json',
		'tags'     => array( 'Block theme', 'Design' ),
		'requires' => array( 'block-theme' ),
		'time'     => '20–40 min',
		'summary'  => 'Set real design tokens once — palette, type scale, spacing — instead of sprinkling CSS overrides everywhere.',
		'tools'    => array( 'get_wp_skill', 'read_file', 'write_file', 'edit_file', 'render_page' ),
		'prompt'   => 'Rebrand this block theme through theme.json instead of custom CSS.

Brand colors: [hex codes and what each is for]. Heading font: [font]. Body font: [font]. Feel: [tight and technical / soft and editorial / …].

Load the on-demand wp-theme-development playbook first. Read the current theme.json, then set the palette, gradients, font families and sizes, and spacing scale as proper presets. Replace hardcoded colors and font sizes in templates and CSS with the presets you just defined.

Work in a child theme if the active theme is from wordpress.org. Render the homepage and a single post before and after, and tell me what still needs manual attention.',
	);

	$r[] = array(
		'id'       => 'reusable-pattern',
		'title'    => 'Turn a Page Section into a Reusable Pattern',
		'tags'     => array( 'Block theme', 'Content' ),
		'requires' => array( 'block-theme' ),
		'time'     => '15–30 min',
		'summary'  => 'Stop rebuilding the same call-to-action by hand: register it as a real pattern editors can drop in.',
		'tools'    => array( 'get_pages', 'get_posts', 'write_file', 'list_blocks', 'create_blocks' ),
		'prompt'   => 'Turn the [name the section — e.g. "book a call" band at the bottom of the services page] into a reusable block pattern.

Read the block markup from [page URL or ID], clean it up (no leftover inline styles, use theme.json presets, keep it responsive), and register it as a pattern in the active theme with a sensible title, category and keywords.

Then show me which existing pages contain a hand-built copy of that section, so I can decide whether to swap them over.',
	);

	/* ---- Stack-specific: classic themes ---------------------------------- */

	$r[] = array(
		'id'       => 'classic-to-block',
		'title'    => 'Plan the Move from a Classic Theme to a Block Theme',
		'tags'     => array( 'Theme', 'Migration' ),
		'requires' => array( 'classic-theme' ),
		'time'     => '30–60 min',
		'summary'  => 'An honest inventory of what a full-site-editing migration would cost here, before anyone commits to it.',
		'tools'    => array( 'get_wp_skill', 'list_themes', 'list_files', 'read_file', 'site_info' ),
		'prompt'   => 'Tell me what it would really take to move this site from its classic theme to a block theme.

Load the on-demand wp-theme-development playbook. Then inventory the active theme: template files and what each does, custom template tags, widget areas, menus, customizer settings, shortcodes, custom post types tied to templates, and anything that depends on the loop being classic.

Give me a migration plan in phases with an effort estimate per phase, what breaks if we do nothing, and what could move to a hybrid setup first. Be blunt about the parts that are not worth migrating. Do not change anything yet.',
	);

	/* ---- Stack-specific: WooCommerce ------------------------------------- */

	$r[] = array(
		'id'       => 'woo-noindex-categories',
		'title'    => 'Bulk Noindex WooCommerce Product Categories',
		'tags'     => array( 'WooCommerce', 'SEO' ),
		'requires' => array( 'woocommerce' ),
		'time'     => '10–20 min',
		'summary'  => 'Thin and duplicate category archives quietly eat your crawl budget. Mark the right ones noindex in one pass.',
		'tools'    => array( 'list_product_categories', 'get_meta', 'update_meta', 'db_query', 'count_terms' ),
		'prompt'   => 'Set the right WooCommerce product categories to noindex.

List every product category with its product count, whether it has a description, and its current index setting from the SEO plugin\'s term meta. Recommend noindex for: categories with fewer than [number] products, categories with no description, and [any other rule you want].

Show me the table with your recommendation per category first. After I approve, write the noindex term meta for exactly the approved ones and confirm what changed. Do not touch categories that receive traffic — flag those instead.',
	);

	$r[] = array(
		'id'       => 'woo-low-stock',
		'title'    => 'Low-Stock Report and Restock Plan',
		'tags'     => array( 'WooCommerce', 'Reporting' ),
		'requires' => array( 'woocommerce' ),
		'time'     => '10–20 min',
		'summary'  => 'What is nearly out, what sells fastest, and what to order first — from the real order data.',
		'tools'    => array( 'list_products', 'get_products', 'list_orders', 'db_query', 'update_products' ),
		'prompt'   => 'Give me a restock plan for this shop.

List products at or below their low-stock threshold, and for each one work out how many units sold in the last [30/60/90] days from completed orders, so I can see how long the remaining stock lasts.

Sort by urgency (days of cover remaining, revenue at risk). Include out-of-stock products that still get orders attempted. Present it as a table I can hand to a supplier. Do not change any stock levels.',
	);

	$r[] = array(
		'id'       => 'woo-sale',
		'title'    => 'Launch a Seasonal Sale: Coupons and Scheduled Prices',
		'tags'     => array( 'WooCommerce', 'Marketing' ),
		'requires' => array( 'woocommerce' ),
		'time'     => '20–40 min',
		'summary'  => 'Set sale prices with real start and end dates, generate the coupons, and check nothing sells below cost.',
		'tools'    => array( 'list_products', 'update_products', 'create_coupons', 'list_coupons', 'create_pages' ),
		'prompt'   => 'Set up a [occasion] sale on this shop.

Scope: [which categories or products]. Discount: [percentage or amount]. Runs from [date] to [date].

1. Show me the affected products with current price, proposed sale price, and margin if cost data exists. Flag anything that would sell at a loss.
2. After I approve, set scheduled sale prices with the exact start and end dates so they expire on their own.
3. Create a coupon: code [CODE], [restrictions — minimum spend, one per customer, excluded categories].
4. Draft a sale landing page listing the discounted products, and tell me what to check on the day the sale ends.',
	);

	$r[] = array(
		'id'       => 'woo-failed-orders',
		'title'    => 'Investigate Failed and Stuck Orders',
		'tags'     => array( 'WooCommerce', 'Troubleshooting' ),
		'requires' => array( 'woocommerce' ),
		'time'     => '15–30 min',
		'summary'  => 'Money that never arrived: group the failures by cause, and separate the payment problems from the site problems.',
		'tools'    => array( 'list_orders', 'get_orders', 'db_query', 'get_meta', 'render_page' ),
		'prompt'   => 'Work out why orders are failing on this shop.

Pull orders with status failed, pending or on-hold from the last [30] days. Group them by payment method, error note, product, country and total value, and tell me which pattern accounts for most of the lost revenue.

Separate gateway declines (the customer\'s bank) from site-side failures (fatal errors, timeouts, a plugin conflict at checkout). For the site-side ones, dig into the order notes and reproduce what you can. Give me the top three causes and the fix for each.',
	);

	$r[] = array(
		'id'       => 'woo-product-copy',
		'title'    => 'Rewrite Thin Product Descriptions',
		'tags'     => array( 'WooCommerce', 'Content', 'SEO' ),
		'requires' => array( 'woocommerce' ),
		'time'     => '30–60 min',
		'summary'  => 'Find products with copy pasted from the manufacturer or no copy at all, and give them something worth reading.',
		'tools'    => array( 'list_products', 'get_products', 'update_products', 'db_query' ),
		'prompt'   => 'Improve the product copy in this shop.

Find products whose description is empty, under [80] words, or identical to another product\'s. Start with the [20] that sell best.

For each: a short description that leads with the benefit and the one fact that decides the purchase, and a long description covering what it is, who it is for, specifications, and what is in the box. Keep our voice — read three of the best existing descriptions first. Never invent specifications; if you need a fact I have not given you, leave a clearly marked [TO CONFIRM].

Show me the first five before continuing, then update the products.',
	);

	$r[] = array(
		'id'       => 'woo-checkout-review',
		'title'    => 'Review a Customized Checkout Before It Costs You Sales',
		'tags'     => array( 'WooCommerce', 'Code review' ),
		'requires' => array( 'woocommerce' ),
		'time'     => '30–60 min',
		'summary'  => 'Custom checkout code is where HPOS breakage, security holes and silent order failures hide.',
		'tools'    => array( 'get_wp_skill', 'list_plugins', 'list_files', 'read_file', 'edit_file' ),
		'prompt'   => 'Review every customization we have made to the WooCommerce checkout and cart.

Load the on-demand wp-woocommerce-dev playbook and follow it. Look in the active theme (including any woocommerce/ template overrides) and in our custom plugins.

I want to know: which template overrides are outdated compared to the plugin\'s current versions, any direct post-meta access that breaks under HPOS, missing nonce or capability checks on checkout hooks, anything doing remote requests during checkout, and cart fragment abuse.

Report first, with file:line and impact. Then fix in order of risk, one diff at a time.',
	);

	/* ---- Stack-specific: Elementor --------------------------------------- */

	$r[] = array(
		'id'       => 'elementor-header-footer',
		'title'    => 'Create a Global Elementor Header and Footer',
		'tags'     => array( 'Elementor', 'Design' ),
		'requires' => array( 'elementor' ),
		'time'     => '20–40 min',
		'summary'  => 'One header and one footer applied everywhere, instead of a slightly different copy on each page.',
		'tools'    => array( 'list_templates', 'get_templates', 'create_templates', 'list_pages', 'update_pages', 'render_page' ),
		'prompt'   => 'Build a global header and footer for this Elementor site.

First tell me what exists today: theme header/footer, Elementor templates, and any per-page overrides that would fight a global one.

Header should contain: [logo, menu, phone number, call-to-action button — adjust]. Footer should contain: [columns, links, contact details, copyright].

Build them as templates applied site-wide, match the existing brand colors and fonts (read them from the site, do not guess), and make sure they work on mobile. Then list the pages that still carry their own copy so I can clear them out.',
	);

	$r[] = array(
		'id'       => 'elementor-slim-down',
		'title'    => 'Slim Down a Bloated Elementor Page',
		'tags'     => array( 'Elementor', 'Performance' ),
		'requires' => array( 'elementor' ),
		'time'     => '20–40 min',
		'summary'  => 'Nested sections, unused widgets and five font weights: find the weight and take it out without changing the design.',
		'tools'    => array( 'get_pages', 'db_query', 'render_page', 'list_plugins', 'flush_cache' ),
		'prompt'   => 'Make [page URL] lighter without changing how it looks.

Render it and analyze what is actually loaded: Elementor widget CSS and JS files, Google Fonts and their weights, icon libraries, images served far larger than displayed, and third-party embeds.

Read the page\'s Elementor data and tell me about deeply nested sections, empty containers, widgets that are hidden on every breakpoint, and animations nobody sees. Give me a ranked list of what to remove or replace with the expected saving, then apply the ones I approve and flush the cache.',
	);

	$r[] = array(
		'id'       => 'elementor-hero-section',
		'title'    => 'Add a Hero Section to an Existing Elementor Page',
		'tags'     => array( 'Elementor', 'Design' ),
		'requires' => array( 'elementor' ),
		'time'     => '15–30 min',
		'summary'  => 'One section→column→widget spec appended to the page\'s real Elementor document, with fresh element ids and regenerated CSS.',
		'tools'    => array( 'list_elementor_widgets', 'elementor_section_append', 'render_page' ),
		'prompt'   => 'Add a hero section to the Elementor page [page URL or id].

1. Confirm the page really is an Elementor page and tell me its post id. If it is not, say so and stop — do not build a parallel page next to it.
2. Call list_elementor_widgets to see the widget palette registered on this site, and use only those widget names.
3. Propose the section spec: heading, subheading, call-to-action button, background [color/gradient/image URL], and how it should behave on mobile [stack/keep columns]. Wait for my confirmation.
4. Apply it with elementor_section_append. It edits the live page in place, so it waits for my explicit go-ahead.
5. Render the page afterwards with render_page and show me what actually changed. If the section looks wrong, say so honestly instead of stacking more sections on top.',
	);

	/* ---- Stack-specific: SEO plugin, ACF, forms, multisite --------------- */

	$r[] = array(
		'id'       => 'seo-meta-sweep',
		'title'    => 'Fix Missing SEO Titles and Meta Descriptions',
		'tags'     => array( 'SEO', 'Content' ),
		'requires' => array( 'seo' ),
		'time'     => '20–40 min',
		'summary'  => 'Every page that leaves it to the plugin default gets a written title and description that matches its content.',
		'tools'    => array( 'db_query', 'list_posts', 'list_pages', 'get_meta', 'update_meta' ),
		'prompt'   => 'Fill in the missing SEO titles and meta descriptions on this site.

Find published posts, pages and product pages with no custom SEO title or description in the SEO plugin\'s meta (check what this site actually uses first). Start with the [30] that get the most internal links.

Write a title under 60 characters and a description between 140 and 160 that reflects what is really on the page — read the content, do not pattern-match the title. No clickbait, no keyword stuffing.

Show me the first ten as a table, then write the rest after I approve the style.',
	);

	$r[] = array(
		'id'       => 'acf-content-model',
		'title'    => 'Model a New Content Type with ACF',
		'tags'     => array( 'ACF', 'Development' ),
		'requires' => array( 'acf' ),
		'time'     => '30–60 min',
		'summary'  => 'Design the fields before building the templates, and keep the definitions in version control where they belong.',
		'tools'    => array( 'get_wp_skill', 'list_post_types', 'write_file', 'read_file', 'list_files' ),
		'prompt'   => 'Design and build a content type on this site: [e.g. "case studies", "team members", "properties"].

Load the on-demand wp-acf-and-content-modeling playbook and follow it. Look at how existing post types and field groups are defined here and stay consistent.

Give me the model first: post type, taxonomies, every field with its type, name, and why it exists — plus what should NOT be a field. Point out anything that will be slow to query later.

After I approve the model: register the post type in a plugin (not the theme), create the field group, save it as ACF JSON in the repo, and build the template that renders it.',
	);

	$r[] = array(
		'id'       => 'forms-review',
		'title'    => 'Audit the Forms People Actually Submit',
		'tags'     => array( 'Forms', 'Security' ),
		'requires' => array( 'forms' ),
		'time'     => '15–30 min',
		'summary'  => 'Check that submissions arrive, that notifications work, and that the form is not leaking or storing what it should not.',
		'tools'    => array( 'list_plugins', 'db_query', 'get_posts', 'render_page', 'get_settings' ),
		'prompt'   => 'Audit the forms on this site.

List every form, where it is embedded, where its submissions go (email, database, external service), and when it last received one. Flag forms with no recent submissions — they are usually broken, not unpopular.

Check the notification addresses still exist, whether the site can send mail at all, whether spam protection is active, and whether any form stores personal data it does not need or exposes entries to the wrong role.

Give me the problems with a fix for each, worst first.',
	);

	$r[] = array(
		'id'       => 'multisite-plugin-audit',
		'title'    => 'Network-Wide Plugin and Theme Audit',
		'tags'     => array( 'Multisite', 'Maintenance' ),
		'requires' => array( 'multisite' ),
		'time'     => '20–40 min',
		'summary'  => 'See what every site in the network is running, and where the versions have drifted apart.',
		'tools'    => array( 'list_plugins', 'list_themes', 'db_query', 'site_info' ),
		'prompt'   => 'Audit this multisite network.

For every site: active theme, active plugins, WordPress version state, and anything network-activated but disabled locally. Show me where the drift is — plugins active on some sites and not others, themes nobody uses, sites left on abandoned plugins.

Then recommend what to network-activate, what to remove, and what needs a per-site decision. Be explicit about which changes touch every site at once. Change nothing until I approve.',
	);

	/* ---- Working with the bridge itself ---------------------------------- */

	$r[] = array(
		'id'       => 'onboard-site',
		'title'    => 'Onboard: Tell Me What This Site Even Is',
		'tags'     => array( 'Onboarding', 'Reporting' ),
		'requires' => array(),
		'time'     => '10–20 min',
		'summary'  => 'You just inherited a WordPress site. Get an orientation before you touch anything.',
		'tools'    => array( 'get_wp_skill', 'site_info', 'list_plugins', 'list_themes', 'list_files', 'count_posts', 'db_query' ),
		'prompt'   => 'I just inherited this WordPress site and know nothing about it. Orient me.

Load the on-demand wp-site-audit-and-onboarding playbook and follow it.

Tell me: what the site is for, what stack it runs (page builder, shop, headless, multisite, custom plugins), which code is custom and therefore ours to maintain, where the customizations live, what looks abandoned, and what would scare you if you had to deploy a change tomorrow.

Finish with the three things I should look at first, and which of this cookbook\'s recipes fit this site.',
	);

	return $r;
}

/** One recipe by id, or null. */
function cb_cookbook_recipe( $id ) {
	foreach ( cb_cookbook_recipes() as $r ) {
		if ( $r['id'] === $id ) {
			return $r;
		}
	}
	return null;
}

/** Every tag in the cookbook, sorted, for the filter bar. */
function cb_cookbook_tags() {
	$tags = array();
	foreach ( cb_cookbook_recipes() as $r ) {
		foreach ( $r['tags'] as $t ) {
			$tags[ $t ] = isset( $tags[ $t ] ) ? $tags[ $t ] + 1 : 1;
		}
	}
	ksort( $tags );
	return $tags;
}

/** Does this recipe fit this site? (No requirements = fits everything.) */
function cb_recipe_fits( $recipe, $stack = null ) {
	if ( empty( $recipe['requires'] ) ) {
		return true;
	}
	$stack = $stack === null ? cb_site_stack() : $stack;
	return (bool) array_intersect( (array) $recipe['requires'], $stack );
}

/**
 * The recipes to show on the dashboard: ones that need something this site
 * actually has come first, then the universal ones. Rotates daily so the
 * widget is not the same three cards forever.
 */
function cb_cookbook_picks( $count = 3 ) {
	$stack    = cb_site_stack();
	$specific = array();
	$general  = array();
	foreach ( cb_cookbook_recipes() as $r ) {
		if ( ! cb_recipe_fits( $r, $stack ) ) {
			continue;
		}
		if ( empty( $r['requires'] ) ) {
			$general[] = $r;
		} else {
			$specific[] = $r;
		}
	}
	// Deterministic per site per day — no randomness, so the widget is stable
	// while you read it but different tomorrow.
	$seed = abs( (int) floor( time() / DAY_IN_SECONDS ) + (int) sprintf( '%u', crc32( home_url() ) ) );
	$rot  = function ( $list ) use ( $seed ) {
		$n = count( $list );
		if ( $n < 2 ) {
			return $list;
		}
		$k = $seed % $n;
		return array_merge( array_slice( $list, $k ), array_slice( $list, 0, $k ) );
	};
	$picks = array_merge( $rot( $specific ), $rot( $general ) );
	return array_slice( $picks, 0, $count );
}

/** Admin URL of the cookbook page, optionally anchored on one recipe. */
function cb_cookbook_url( $recipe_id = '' ) {
	$url = admin_url( 'tools.php?page=claude-bridge-cookbook' );
	if ( $recipe_id !== '' ) {
		$url = add_query_arg( 'recipe', $recipe_id, $url ) . '#recipe-' . $recipe_id;
	}
	return $url;
}

/** What lands on the clipboard: the prompt plus a link back to the recipe. */
function cb_recipe_clipboard( $recipe ) {
	return $recipe['prompt'] . "\n\n— " . $recipe['title'] . ': ' . cb_cookbook_url( $recipe['id'] );
}

/** Tool op: list cookbook recipes (optionally filtered). */
/** Panel → site: store the three switches. Returns the policy as stored. */
function cb_op_set_update_policy( $args ) {
	return cb_set_update_policy( is_array( $args ) ? $args : array() );
}

/** Site → panel: what is genuinely still pending. */
function cb_op_update_status() {
	return cb_update_status();
}

function cb_op_list_recipes( $args ) {
	$tag   = isset( $args['tag'] ) ? strtolower( (string) $args['tag'] ) : '';
	$q     = isset( $args['search'] ) ? strtolower( (string) $args['search'] ) : '';
	$mine  = ! empty( $args['for_this_site'] );
	$stack = cb_site_stack();
	$out   = array();
	foreach ( cb_cookbook_recipes() as $r ) {
		if ( $mine && ! cb_recipe_fits( $r, $stack ) ) {
			continue;
		}
		if ( $tag !== '' ) {
			$hit = false;
			foreach ( $r['tags'] as $t ) {
				if ( strtolower( $t ) === $tag ) {
					$hit = true;
				}
			}
			if ( ! $hit ) {
				continue;
			}
		}
		if ( $q !== '' && strpos( strtolower( $r['title'] . ' ' . $r['summary'] . ' ' . implode( ' ', $r['tags'] ) ), $q ) === false ) {
			continue;
		}
		$out[] = array(
			'id'        => $r['id'],
			'title'     => $r['title'],
			'tags'      => $r['tags'],
			'requires'  => $r['requires'],
			'time'      => $r['time'],
			'summary'   => $r['summary'],
			'fits_site' => cb_recipe_fits( $r, $stack ),
		);
	}
	return array(
		'count'   => count( $out ),
		'stack'   => $stack,
		'usage'   => 'Call get_recipe with {"id":"<id>"} for the full prompt and the tools it uses.',
		'recipes' => $out,
	);
}

/** Tool op: one recipe, in full. */
function cb_op_get_recipe( $args ) {
	$id = isset( $args['id'] ) ? (string) $args['id'] : '';
	$r  = cb_cookbook_recipe( $id );
	if ( ! $r ) {
		return new WP_Error( 'cb_no_recipe', 'Unknown recipe id: ' . $id . '. Call list_recipes for valid ids.' );
	}
	$r['fits_site'] = cb_recipe_fits( $r );
	$r['url']       = cb_cookbook_url( $r['id'] );
	return $r;
}

/* ============================================================================
 * 11. COOKBOOK IN WP-ADMIN  (dashboard widget + full recipe browser)
 * ========================================================================== */

add_action( 'admin_menu', function () {
	add_management_page( __( 'Claude Cookbook', 'wp-claude-bridge' ), __( 'Claude Cookbook', 'wp-claude-bridge' ), 'manage_options', 'claude-bridge-cookbook', 'cb_cookbook_page' );
} );

add_action( 'wp_dashboard_setup', function () {
	if ( current_user_can( 'manage_options' ) ) {
		wp_add_dashboard_widget( 'cb_dashboard_widget', 'WP Agentra', 'cb_dashboard_widget' );
	}
} );

/** Shared styles for the widget and the cookbook page. Printed once. */
function cb_print_ui_css() {
	static $done = false;
	if ( $done ) {
		return;
	}
	$done = true;
	?>
	<style>
	.cb-ui-hd{font-size:11px;font-weight:600;letter-spacing:.06em;text-transform:uppercase;color:#646970;margin:14px 0 6px}
	.cb-ui-row{display:flex;align-items:center;gap:10px;padding:6px 0;border-top:1px solid #f0f0f1}
	.cb-ui-row:first-of-type{border-top:0}
	.cb-ui-grow{flex:1;min-width:0}
	.cb-ui-mono{font-family:Consolas,Monaco,monospace;font-size:12px;color:#1d2327;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
	.cb-ui-when{color:#787c82;font-size:12px;white-space:nowrap}
	.cb-ui-dot{display:inline-block;width:9px;height:9px;border-radius:50%;background:#00a32a;margin-right:7px;vertical-align:middle}
	.cb-ui-dot.cb-idle{background:#dba617}
	.cb-ui-dot.cb-off{background:#c3c4c7}
	.cb-ui-chip{display:inline-block;padding:1px 9px;border:1px solid #dcdcde;border-radius:999px;font-size:11px;line-height:18px;color:#50575e;background:#fff;white-space:nowrap}
	.cb-ui-chip.cb-fit{border-color:#a7d5b0;background:#f2fbf4;color:#1f6f39}
	.cb-ui-note{color:#787c82;font-size:12px;margin:10px 0 4px}
	.cb-ui-foot{margin-top:12px;padding-top:10px;border-top:1px solid #f0f0f1;font-size:12px}
	.cb-ui-fail{color:#b32d2e}
	.cb-card{background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:16px 18px;margin:0 0 14px}
	.cb-card h2{margin:0 0 4px;font-size:15px}
	.cb-card .cb-meta{color:#787c82;font-size:12px;margin:0 0 8px}
	.cb-card .cb-sum{margin:0 0 10px;color:#3c434a}
	.cb-card pre{background:#f6f7f7;border:1px solid #e0e0e0;border-radius:4px;padding:12px;margin:8px 0 0;white-space:pre-wrap;font-size:12.5px;line-height:1.55;max-height:420px;overflow:auto}
	.cb-card summary{cursor:pointer;color:#2271b1;font-size:13px}
	.cb-filters{margin:12px 0 18px}
	.cb-filters a{display:inline-block;margin:0 6px 6px 0;padding:3px 11px;border:1px solid #dcdcde;border-radius:999px;background:#fff;text-decoration:none;font-size:12px;color:#50575e}
	.cb-filters a.cb-on{background:#2271b1;border-color:#2271b1;color:#fff}
	.cb-cols{display:grid;grid-template-columns:repeat(auto-fill,minmax(420px,1fr));gap:14px}
	@media (max-width:782px){.cb-cols{grid-template-columns:1fr}}
	</style>
	<?php
}

/** Clipboard helper used by every "Copy prompt" button. Printed once. */
function cb_print_copy_js() {
	static $done = false;
	if ( $done ) {
		return;
	}
	$done = true;
	?>
	<script>
	(function(){
		function flash(btn){
			var old = btn.getAttribute('data-cb-label') || btn.textContent;
			btn.setAttribute('data-cb-label', old);
			btn.textContent = <?php echo wp_json_encode( __( 'Copied ✓', 'wp-claude-bridge' ) ); ?>;
			setTimeout(function(){ btn.textContent = old; }, 1800);
		}
		document.addEventListener('click', function(e){
			var btn = e.target.closest ? e.target.closest('[data-cb-copy]') : null;
			if (!btn) { return; }
			e.preventDefault();
			var src = document.getElementById(btn.getAttribute('data-cb-copy'));
			if (!src) { return; }
			var text = ('value' in src) ? src.value : src.textContent;
			if (navigator.clipboard && window.isSecureContext) {
				navigator.clipboard.writeText(text).then(function(){ flash(btn); });
				return;
			}
			var ta = document.createElement('textarea');
			ta.value = text;
			ta.style.position = 'fixed';
			ta.style.opacity = '0';
			document.body.appendChild(ta);
			ta.select();
			try { document.execCommand('copy'); flash(btn); } catch (err) {}
			document.body.removeChild(ta);
		});
	})();
	</script>
	<?php
}

/** "2 hours ago" / "never" — for display only. */
function cb_time_ago( $ts ) {
	if ( ! $ts ) {
		return __( 'never', 'wp-claude-bridge' );
	}
	/* translators: %s: human-readable time difference, e.g. "2 hours". */
	return sprintf( __( '%s ago', 'wp-claude-bridge' ), human_time_diff( $ts, time() ) );
}

/** The Dashboard widget: connection state, what ran, and recipes for this site. */
function cb_dashboard_widget() {
	cb_print_ui_css();
	cb_print_copy_js();

	$last   = cb_last_seen();
	$recent = cb_activity_entries( 3 );
	$picks  = cb_cookbook_picks( 3 );
	$fresh  = $last && ( time() - $last ) < WEEK_IN_SECONDS;
	$dot    = $last ? ( $fresh ? '' : ' cb-idle' ) : ' cb-off';
	$state  = $last ? ( $fresh ? __( 'Connected', 'wp-claude-bridge' ) : __( 'Idle', 'wp-claude-bridge' ) ) : __( 'Not connected yet', 'wp-claude-bridge' );
	?>
	<p style="margin:0 0 4px">
		<span class="cb-ui-dot<?php echo esc_attr( $dot ); ?>"></span>
		<b><?php echo esc_html( $state ); ?></b>
		<?php if ( $last ) : ?>
			<span style="color:#787c82">&middot; <?php
			/* translators: %s: relative time, e.g. "2 hours ago". */
			echo esc_html( sprintf( __( 'active %s', 'wp-claude-bridge' ), cb_time_ago( $last ) ) );
			?></span>
		<?php else : ?>
			<span style="color:#787c82">&middot; <a href="<?php echo esc_url( admin_url( 'tools.php?page=claude-bridge' ) ); ?>"><?php esc_html_e( 'connect Claude to this site', 'wp-claude-bridge' ); ?></a></span>
		<?php endif; ?>
		<?php if ( cb_connector_enabled() ) : ?>
			<span class="cb-ui-chip" style="margin-left:6px"><?php esc_html_e( 'Hub connector', 'wp-claude-bridge' ); ?></span>
		<?php endif; ?>
	</p>

	<?php if ( $recent ) : ?>
		<div class="cb-ui-hd"><?php esc_html_e( 'Recent activity', 'wp-claude-bridge' ); ?></div>
		<?php foreach ( $recent as $e ) : ?>
			<div class="cb-ui-row">
				<span class="cb-ui-grow cb-ui-mono<?php echo empty( $e['ok'] ) ? ' cb-ui-fail' : ''; ?>"><?php echo esc_html( cb_activity_label( $e ) ); ?></span>
				<span class="cb-ui-when"><?php echo esc_html( cb_time_ago( $e['t'] ) ); ?></span>
			</div>
		<?php endforeach; ?>
	<?php endif; ?>

	<div class="cb-ui-hd"><?php esc_html_e( 'Recipes picked for this site', 'wp-claude-bridge' ); ?></div>
	<?php foreach ( $picks as $i => $r ) : $tid = 'cb-w-prompt-' . $r['id']; ?>
		<div class="cb-ui-row">
			<span class="cb-ui-grow">
				<a href="<?php echo esc_url( cb_cookbook_url( $r['id'] ) ); ?>"><?php echo esc_html( $r['title'] ); ?></a>
				<?php foreach ( array_slice( $r['tags'], 0, 1 ) as $t ) : ?>
					<span class="cb-ui-chip" style="margin-left:6px"><?php echo esc_html( $t ); ?></span>
				<?php endforeach; ?>
			</span>
			<button type="button" class="button button-small" data-cb-copy="<?php echo esc_attr( $tid ); ?>"><?php esc_html_e( 'Copy prompt', 'wp-claude-bridge' ); ?></button>
			<textarea id="<?php echo esc_attr( $tid ); ?>" readonly hidden><?php echo esc_textarea( cb_recipe_clipboard( $r ) ); ?></textarea>
		</div>
	<?php endforeach; ?>

	<p class="cb-ui-note"><?php esc_html_e( 'Prompts copy with the recipe link. Fill the [bracketed] parts, or let your AI ask.', 'wp-claude-bridge' ); ?></p>
	<p style="margin:0"><a href="<?php echo esc_url( cb_cookbook_url() ); ?>"><?php
	$cb_n_recipes = count( cb_cookbook_recipes() );
	/* translators: %d: number of recipes in the cookbook. */
	echo esc_html( sprintf( _n( 'Browse all %d recipe', 'Browse all %d recipes', $cb_n_recipes, 'wp-claude-bridge' ), $cb_n_recipes ) );
	?> &rarr;</a></p>

	<div class="cb-ui-foot">
		<a href="<?php echo esc_url( admin_url( 'tools.php?page=claude-bridge#cb-activity' ) ); ?>"><?php esc_html_e( 'Activity log', 'wp-claude-bridge' ); ?></a> &middot;
		<a href="<?php echo esc_url( admin_url( 'tools.php?page=claude-bridge' ) ); ?>"><?php esc_html_e( 'Connection', 'wp-claude-bridge' ); ?></a> &middot;
		<a href="<?php echo esc_url( cb_cookbook_url() ); ?>"><?php esc_html_e( 'Cookbook', 'wp-claude-bridge' ); ?></a>
	</div>
	<?php
}

/** Tools &rarr; Claude Cookbook: every recipe, filterable, with copy buttons. */
function cb_cookbook_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Insufficient permissions.', 'wp-claude-bridge' ) );
	}
	cb_print_ui_css();
	cb_print_copy_js();

	$tag    = isset( $_GET['tag'] ) ? sanitize_text_field( wp_unslash( $_GET['tag'] ) ) : '';
	$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
	$only   = ! empty( $_GET['fits'] );
	$single = isset( $_GET['recipe'] ) ? sanitize_key( wp_unslash( $_GET['recipe'] ) ) : '';
	$stack  = cb_site_stack();
	$labels = cb_stack_labels();
	$base   = admin_url( 'tools.php?page=claude-bridge-cookbook' );

	$recipes = array();
	foreach ( cb_cookbook_recipes() as $r ) {
		$fits = cb_recipe_fits( $r, $stack );
		if ( $only && ! $fits ) {
			continue;
		}
		if ( $tag !== '' && ! in_array( $tag, $r['tags'], true ) ) {
			continue;
		}
		if ( $search !== '' ) {
			$hay = strtolower( $r['title'] . ' ' . $r['summary'] . ' ' . $r['prompt'] . ' ' . implode( ' ', $r['tags'] ) );
			if ( strpos( $hay, strtolower( $search ) ) === false ) {
				continue;
			}
		}
		$r['fits'] = $fits;
		$recipes[] = $r;
	}
	// A direct link to one recipe opens it expanded, at the top.
	if ( $single !== '' ) {
		usort( $recipes, function ( $a, $b ) use ( $single ) {
			return ( $a['id'] === $single ? 0 : 1 ) - ( $b['id'] === $single ? 0 : 1 );
		} );
	}

	$stack_names = array();
	foreach ( $stack as $k ) {
		$stack_names[] = esc_html( isset( $labels[ $k ] ) ? $labels[ $k ] : $k );
	}
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Claude Cookbook', 'wp-claude-bridge' ); ?></h1>
		<p style="max-width:820px"><?php esc_html_e( 'Prompts for the jobs people actually hand to an AI on a WordPress site. Copy one, fill in the [bracketed] parts, and paste it into Claude with this site connected — every recipe is written for the tools this bridge exposes.', 'wp-claude-bridge' ); ?></p>
		<p class="cb-ui-note"><?php esc_html_e( 'This site looks like:', 'wp-claude-bridge' ); ?> <?php echo wp_kses_post( implode( ' &middot; ', $stack_names ) ); // Parts are esc_html'd above; wp_kses_post keeps the &middot; separators. ?>

		<form method="get" action="<?php echo esc_url( admin_url( 'tools.php' ) ); ?>" style="margin:14px 0 0">
			<input type="hidden" name="page" value="claude-bridge-cookbook">
			<?php if ( $tag !== '' ) : ?><input type="hidden" name="tag" value="<?php echo esc_attr( $tag ); ?>"><?php endif; ?>
			<input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search recipes…', 'wp-claude-bridge' ); ?>" style="width:280px">
			<label style="margin-left:10px"><input type="checkbox" name="fits" value="1" <?php checked( $only ); ?>> <?php esc_html_e( 'Only what fits this site', 'wp-claude-bridge' ); ?></label>
			<?php submit_button( __( 'Filter', 'wp-claude-bridge' ), 'secondary', '', false ); ?>
			<?php if ( $search !== '' || $only || $tag !== '' ) : ?>
				<a href="<?php echo esc_url( $base ); ?>" style="margin-left:8px"><?php esc_html_e( 'Reset', 'wp-claude-bridge' ); ?></a>
			<?php endif; ?>
		</form>

		<div class="cb-filters">
			<a href="<?php echo esc_url( add_query_arg( array( 's' => $search ? $search : null, 'fits' => $only ? 1 : null ), $base ) ); ?>" class="<?php echo $tag === '' ? 'cb-on' : ''; ?>"><?php esc_html_e( 'All', 'wp-claude-bridge' ); ?></a>
			<?php foreach ( cb_cookbook_tags() as $t => $n ) : ?>
				<a href="<?php echo esc_url( add_query_arg( array( 'tag' => $t, 's' => $search ? $search : null, 'fits' => $only ? 1 : null ), $base ) ); ?>" class="<?php echo $tag === $t ? 'cb-on' : ''; ?>"><?php echo esc_html( $t ); ?> <span style="opacity:.6"><?php echo (int) $n; ?></span></a>
			<?php endforeach; ?>
		</div>

		<?php if ( ! $recipes ) : ?>
			<p><?php esc_html_e( 'No recipe matches that.', 'wp-claude-bridge' ); ?> <a href="<?php echo esc_url( $base ); ?>"><?php esc_html_e( 'Show everything', 'wp-claude-bridge' ); ?></a>.</p>
		<?php endif; ?>

		<div class="cb-cols">
		<?php foreach ( $recipes as $r ) :
			$tid  = 'cb-prompt-' . $r['id'];
			$open = ( $single !== '' && $r['id'] === $single );
			$need = array();
			foreach ( (array) $r['requires'] as $k ) {
				$need[] = isset( $labels[ $k ] ) ? $labels[ $k ] : $k;
			}
			?>
			<div class="cb-card" id="recipe-<?php echo esc_attr( $r['id'] ); ?>">
				<h2><?php echo esc_html( $r['title'] ); ?></h2>
				<p class="cb-meta">
					<?php foreach ( $r['tags'] as $t ) : ?>
						<span class="cb-ui-chip"><?php echo esc_html( $t ); ?></span>
					<?php endforeach; ?>
					<?php if ( $need ) : ?>
						<span class="cb-ui-chip<?php echo $r['fits'] ? ' cb-fit' : ''; ?>"><?php
						/* translators: %s: required stack components, e.g. "WooCommerce / Elementor". */
						echo esc_html( sprintf( __( 'Needs %s', 'wp-claude-bridge' ), implode( ' / ', $need ) ) );
						echo $r['fits'] ? ' &check;' : ' &mdash; ' . esc_html__( 'not installed', 'wp-claude-bridge' );
						?></span>
					<?php endif; ?>
					<span style="margin-left:6px"><?php echo esc_html( $r['time'] ); ?></span>
				</p>
				<p class="cb-sum"><?php echo esc_html( $r['summary'] ); ?></p>
				<p style="margin:0 0 6px">
					<button type="button" class="button button-primary button-small" data-cb-copy="<?php echo esc_attr( $tid ); ?>"><?php esc_html_e( 'Copy prompt', 'wp-claude-bridge' ); ?></button>
					<span class="cb-ui-note" style="margin-left:8px"><?php esc_html_e( 'Tools:', 'wp-claude-bridge' ); ?> <code style="font-size:11px"><?php echo esc_html( implode( ', ', $r['tools'] ) ); ?></code></span>
				</p>
				<details<?php echo $open ? ' open' : ''; ?>>
					<summary><?php esc_html_e( 'Show the prompt', 'wp-claude-bridge' ); ?></summary>
					<pre><?php echo esc_html( $r['prompt'] ); ?></pre>
				</details>
				<textarea id="<?php echo esc_attr( $tid ); ?>" readonly hidden><?php echo esc_textarea( cb_recipe_clipboard( $r ) ); ?></textarea>
			</div>
		<?php endforeach; ?>
		</div>

		<p style="margin-top:18px"><?php echo wp_kses_post( __( 'Connected model? It can read this cookbook itself with the <code>list_recipes</code> and <code>get_recipe</code> tools — ask Claude “what recipes fit this site?”', 'wp-claude-bridge' ) ); ?></p>
	</div>
	<?php
}
