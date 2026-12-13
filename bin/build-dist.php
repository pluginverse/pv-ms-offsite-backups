<?php
/**
 * Builds a clean WordPress.org distribution directory and ZIP archive in dist/
 * using the exclusions declared in .distignore.
 *
 * Usage: php bin/build-dist.php [--no-zip]
 * Output:
 *   dist/pv-ms-offsite-backups/      Staged runtime plugin tree (for Plugin Check)
 *   dist/pv-ms-offsite-backups.zip   Installable WordPress plugin ZIP
 */

declare(strict_types=1);

$slug      = 'pv-ms-offsite-backups';
$root      = dirname( __DIR__ );
$dist_root = $root . '/dist';
$stage_dir = $dist_root . '/' . $slug;
$zip_path  = $dist_root . '/' . $slug . '.zip';
$no_zip    = in_array( '--no-zip', $argv, true );

$ignore_file = $root . '/.distignore';
if ( ! is_file( $ignore_file ) ) {
	fwrite( STDERR, ".distignore not found.\n" );
	exit( 1 );
}

/** @var list<string> $patterns */
$patterns = [];
foreach ( file( $ignore_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) ?: [] as $line ) {
	$trimmed = trim( $line );
	if ( '' === $trimmed || str_starts_with( $trimmed, '#' ) ) {
		continue;
	}
	$patterns[] = $trimmed;
}

/**
 * Matches a repository-relative path (POSIX slashes) against .distignore rules.
 *
 * @param list<string> $patterns
 */
function is_dist_ignored( string $rel_path, array $patterns ): bool {
	$basename = basename( $rel_path );

	foreach ( $patterns as $pattern ) {
		if ( str_starts_with( $pattern, '/' ) ) {
			$anchored = ltrim( $pattern, '/' );
			if ( $rel_path === $anchored || str_starts_with( $rel_path, $anchored . '/' ) ) {
				return true;
			}
			continue;
		}

		if ( fnmatch( $pattern, $basename ) || fnmatch( $pattern, $rel_path ) ) {
			return true;
		}
	}

	return false;
}

function remove_tree( string $dir ): void {
	if ( ! is_dir( $dir ) ) {
		return;
	}

	$iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);

	foreach ( $iterator as $item ) {
		/** @var SplFileInfo $item */
		if ( $item->isDir() ) {
			rmdir( $item->getPathname() );
		} else {
			unlink( $item->getPathname() );
		}
	}

	rmdir( $dir );
}

remove_tree( $stage_dir );
if ( is_file( $zip_path ) ) {
	unlink( $zip_path );
}

if ( ! is_dir( $stage_dir ) && ! mkdir( $stage_dir, 0777, true ) ) {
	fwrite( STDERR, "Could not create staging directory {$stage_dir}.\n" );
	exit( 1 );
}

$dir_iterator = new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS );
$filter       = new RecursiveCallbackFilterIterator(
	$dir_iterator,
	static function ( SplFileInfo $current ) use ( $root, $patterns ): bool {
		$rel = str_replace( '\\', '/', substr( $current->getPathname(), strlen( $root ) + 1 ) );

		return ! is_dist_ignored( $rel, $patterns );
	}
);

$copied = 0;
foreach ( new RecursiveIteratorIterator( $filter ) as $file ) {
	/** @var SplFileInfo $file */
	if ( ! $file->isFile() ) {
		continue;
	}

	$rel    = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root ) + 1 ) );
	$target = $stage_dir . '/' . $rel;
	$parent = dirname( $target );

	if ( ! is_dir( $parent ) && ! mkdir( $parent, 0777, true ) ) {
		fwrite( STDERR, "Could not create directory {$parent}.\n" );
		exit( 1 );
	}

	if ( ! copy( $file->getPathname(), $target ) ) {
		fwrite( STDERR, "Could not copy {$rel}.\n" );
		exit( 1 );
	}

	$copied++;
}

echo "Staged {$copied} runtime files in dist/{$slug}/.\n";

if ( $no_zip ) {
	exit( 0 );
}

if ( ! class_exists( ZipArchive::class ) ) {
	fwrite( STDERR, "PHP zip extension (ZipArchive) is required to build {$zip_path}.\n" );
	exit( 1 );
}

$zip = new ZipArchive();
if ( true !== $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
	fwrite( STDERR, "Could not open {$zip_path} for writing.\n" );
	exit( 1 );
}

$staged_files = new RecursiveIteratorIterator(
	new RecursiveDirectoryIterator( $stage_dir, FilesystemIterator::SKIP_DOTS )
);

$entries = [];
foreach ( $staged_files as $file ) {
	/** @var SplFileInfo $file */
	if ( $file->isFile() ) {
		$entries[] = $file->getPathname();
	}
}
sort( $entries );

foreach ( $entries as $path ) {
	$rel = str_replace( '\\', '/', substr( $path, strlen( $stage_dir ) + 1 ) );
	$zip->addFile( $path, $slug . '/' . $rel );
}

$zip->close();
echo "Wrote dist/{$slug}.zip (" . count( $entries ) . " files).\n";
