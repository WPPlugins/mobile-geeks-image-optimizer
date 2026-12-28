<?php
/**
 * Private copies of originals, made right before an image is overwritten.
 *
 * Originals can hold details that the optimized image no longer has (camera data, GPS position),
 * so visitors must not be able to open them. They are kept in
 * uploads/mobile-geeks-image-optimizer/backups-<32 random characters>/<same path as the image>:
 * the random folder name cannot be guessed, index.php stops folder listings, and .htaccess
 * refuses every request on servers that read it.
 *
 * Up to 1.2.6 the folder was uploads/mgio-backups. Its files are moved to the private folder, and
 * the move is tried again until that old folder is gone.
 *
 * @package MGIO
 */

namespace MGIO;

defined( 'ABSPATH' ) || exit;

final class Backups {

	/** This plugin's own folder in uploads. */
	public const FOLDER = 'mobile-geeks-image-optimizer';

	private const PREFIX = 'backups-';

	/** Folder used up to 1.2.6, with a fixed name. */
	private const OLD_FOLDER = 'mgio-backups';

	/** @var array<string,string[]> Plugin folder => its backup folders. */
	private static array $dirs = [];

	/**
	 * Copy a file before it is overwritten. The first copy is the original, so it is never replaced.
	 *
	 * @throws \RuntimeException When the copy failed, so the image is left alone.
	 */
	public static function create( string $file ): void {
		$relative = self::relative( $file );
		if ( '' === $relative || '' !== self::find( $file ) ) {
			return;
		}
		$dir = self::dirs()[0] ?? self::make_dir();
		if ( '' !== $dir ) {
			$dest = $dir . '/' . $relative;
			$fs   = Fs::get();
			// Some hosts turn copy() off.
			$copied = wp_mkdir_p( dirname( $dest ) )
				&& ( $fs->copy( $file, $dest, false, Fs::file_mode() ) || $fs->put_contents( $dest, (string) $fs->get_contents( $file ), Fs::file_mode() ) );
			clearstatcache( true, $dest );
			if ( $copied && filesize( $dest ) === filesize( $file ) ) {
				return;
			}
			// Half a copy must never count as a backup.
			if ( is_file( $dest ) ) {
				wp_delete_file( $dest );
			}
		}
		throw new \RuntimeException( esc_html( 'Could not create a backup in uploads/' . self::FOLDER . '. Check folder permissions.' ) );
	}

	/**
	 * Backup of this file, or '' when there is none.
	 */
	public static function find( string $file ): string {
		$relative = self::relative( $file );
		if ( '' === $relative ) {
			return '';
		}
		// The old folder is still there when it could not be moved.
		foreach ( array_merge( self::dirs(), [ self::base() . self::OLD_FOLDER ] ) as $dir ) {
			if ( is_file( $dir . '/' . $relative ) ) {
				return $dir . '/' . $relative;
			}
		}
		return '';
	}

	public static function delete( string $file ): void {
		$backup = self::find( $file );
		if ( '' !== $backup ) {
			wp_delete_file( $backup );
		}
	}

	/**
	 * Move backups made by 1.2.6 and older out of the folder with the fixed name, into the private
	 * folder with the random name.
	 *
	 * First the whole folder is moved at once. Where that is not possible (the private folder is
	 * already there, or the host refuses to rename folders) the files are moved one by one, for a few
	 * seconds per run, and the next run carries on.
	 *
	 * @return bool False while files are still left in the old folder, so the caller tries again.
	 */
	public static function upgrade(): bool {
		$old = self::base() . self::OLD_FOLDER;
		if ( ! is_dir( $old ) ) {
			return true;
		}
		$fs = Fs::get();
		if ( ! self::dirs() ) {
			$new = self::new_dir();
			if ( wp_mkdir_p( dirname( $new ) ) && $fs->move( $old, $new ) ) {
				self::$dirs = [];
				self::protect( $new );
				self::protect_listing( dirname( $new ) );
				return true;
			}
		}
		$target = self::dirs()[0] ?? self::make_dir();
		if ( '' !== $target ) {
			self::move_files( $old, $target, time() + 5 );
		}
		clearstatcache();
		if ( ! is_dir( $old ) ) {
			return true;
		}
		// Until the next try the files stay refused to visitors.
		self::protect( $old );
		return false;
	}

	/**
	 * Move every file below $from to the same place below $to, then remove the emptied folders.
	 * The copy in the old folder is the older one, so it is the original and replaces a newer copy.
	 */
	private static function move_files( string $from, string $to, int $deadline ): void {
		$fs    = Fs::get();
		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $from, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $items as $item ) {
			if ( time() > $deadline ) {
				return;
			}
			$path     = $item->getPathname();
			$relative = substr( $path, strlen( $from ) + 1 );
			if ( $item->isDir() ) {
				if ( 2 === count( (array) scandir( $path ) ) ) {
					$fs->rmdir( $path );
				}
				continue;
			}
			// The old folder's own guard files are not backups.
			if ( in_array( $relative, [ '.htaccess', 'index.php', 'index.html' ], true ) ) {
				continue;
			}
			if ( wp_mkdir_p( dirname( $to . '/' . $relative ) ) ) {
				$fs->move( $path, $to . '/' . $relative, true );
			}
		}
		// Nothing but the guard files left: the old folder can go.
		$left = array_diff( (array) scandir( $from ), [ '.', '..', '.htaccess', 'index.php', 'index.html' ] );
		if ( ! $left ) {
			$fs->delete( $from, true );
		}
	}

	/**
	 * True while backups are still in the old folder.
	 */
	public static function has_old(): bool {
		return is_dir( self::base() . self::OLD_FOLDER );
	}

	private static function base(): string {
		return trailingslashit( wp_get_upload_dir()['basedir'] );
	}

	private static function relative( string $file ): string {
		$base = self::base();
		return str_starts_with( $file, $base ) && ! str_contains( $file, '..' ) ? substr( $file, strlen( $base ) ) : '';
	}

	/**
	 * Backup folders on disk. Read from disk, not from an option, so backups are found again after
	 * the plugin was deleted and installed once more.
	 *
	 * @return string[]
	 */
	private static function dirs(): array {
		$root = self::base() . self::FOLDER;
		if ( ! isset( self::$dirs[ $root ] ) ) {
			$dirs = [];
			foreach ( is_dir( $root ) ? (array) scandir( $root ) : [] as $name ) {
				if ( preg_match( '/^' . self::PREFIX . '[a-f0-9]{32}$/', (string) $name ) && is_dir( "$root/$name" ) ) {
					$dirs[] = "$root/$name";
				}
			}
			self::$dirs[ $root ] = $dirs;
		}
		return self::$dirs[ $root ];
	}

	private static function new_dir(): string {
		return self::base() . self::FOLDER . '/' . self::PREFIX . bin2hex( random_bytes( 16 ) );
	}

	private static function make_dir(): string {
		$dir = self::new_dir();
		if ( ! wp_mkdir_p( $dir ) ) {
			return '';
		}
		self::protect( $dir );
		self::protect_listing( dirname( $dir ) );
		self::$dirs = [];
		return $dir;
	}

	private static function protect( string $dir ): void {
		self::protect_listing( $dir );
		Fs::get()->put_contents(
			$dir . '/.htaccess',
			"<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n",
			Fs::file_mode()
		);
	}

	private static function protect_listing( string $dir ): void {
		if ( ! is_file( $dir . '/index.php' ) ) {
			Fs::get()->put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n", Fs::file_mode() );
		}
	}
}
