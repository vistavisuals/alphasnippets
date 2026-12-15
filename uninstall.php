<?php
/**
 * Alpha Snippets Uninstaller
 *
 * Completely cleans up all stored snippets, directories, transients, and OPcache.
 * Leaves zero database footprints and zero file footprints.
 *
 * @package AlphaSnippets
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Recursively remove a directory and invalidate OPcache entries.
 *
 * @param string $directory Absolute path to the directory.
 * @return void
 */
function alpha_snippets_clean_dir( string $directory ): void {
	if ( ! is_dir( $directory ) ) {
		return;
	}

	try {
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $directory, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $iterator as $file ) {
			$path = $file->getPathname();
			if ( $file->isDir() ) {
				@rmdir( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			} else {
				if ( function_exists( 'opcache_invalidate' ) ) {
					@opcache_invalidate( $path, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				}
				wp_delete_file( $path );
				clearstatcache( true, $path );
			}
		}

		@rmdir( $directory ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		clearstatcache( true, $directory );
	} catch ( Throwable $e ) {
		// Fail-safe during uninstall.
	}
}

/**
 * Clean up snippet files and transients for the current site.
 *
 * @return void
 */
function alpha_snippets_uninstall_site(): void {
	$uploads  = wp_get_upload_dir();
	$main_dir = trailingslashit( $uploads['basedir'] ) . 'alphasnippets';
	alpha_snippets_clean_dir( $main_dir );
	delete_transient( 'alphasnippets_last_error' );
	delete_transient( 'alphasnippets_flash_error' );
}

if ( is_multisite() ) {
	$alpha_snippets_sites = get_sites( array( 'fields' => 'ids' ) );
	if ( is_array( $alpha_snippets_sites ) ) {
		foreach ( $alpha_snippets_sites as $alpha_snippets_site_id ) {
			switch_to_blog( (int) $alpha_snippets_site_id );
			alpha_snippets_uninstall_site();
			restore_current_blog();
		}
	}
} else {
	alpha_snippets_uninstall_site();
}
