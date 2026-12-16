<?php
/**
 * Facts about where the site runs: proxies such as Cloudflare Tunnel, HTTPS, limits.
 *
 * @package EHowMe_Migrate
 */

defined( 'ABSPATH' ) || exit;

final class EMG_Env {

	/** Cloudflare proxy limits (Free/Pro plans): request body size and time to first response byte. */
	public const CLOUDFLARE_MAX_BODY    = 100 * 1024 * 1024;
	public const CLOUDFLARE_TIMEOUT_SEC = 100;

	private static function header( string $name ): string {
		$key = 'HTTP_' . strtoupper( str_replace( '-', '_', $name ) );
		return isset( $_SERVER[ $key ] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER[ $key ] ) ) : '';
	}

	/** Did this request pass through Cloudflare (proxy or tunnel)? */
	public static function via_cloudflare(): bool {
		return '' !== self::header( 'CF-Ray' ) || '' !== self::header( 'CF-Connecting-IP' ) || '' !== self::header( 'CF-Visitor' );
	}

	/** Did the visitor's browser use https, even if the proxy talks plain http to WordPress? */
	public static function visitor_https(): bool {
		if ( is_ssl() ) {
			return true;
		}
		if ( 'https' === strtolower( self::header( 'X-Forwarded-Proto' ) ) ) {
			return true;
		}
		return str_contains( self::header( 'CF-Visitor' ), '"https"' );
	}

	/** Should public links (like the Google redirect address) use https? */
	public static function public_https(): bool {
		return str_starts_with( (string) get_option( 'home' ), 'https://' )
			|| str_starts_with( (string) get_option( 'siteurl' ), 'https://' )
			|| self::visitor_https();
	}

	/** Visitor is on https but WordPress itself does not know it (typical tunnel setup without the wp-config fix). */
	public static function https_mismatch(): bool {
		return self::visitor_https() && ! is_ssl();
	}

	/** Is the admin opened through a private/LAN address instead of the public domain? */
	public static function opened_by_private_address(): bool {
		$host = strtolower( (string) wp_parse_url( 'http://' . self::header( 'Host' ), PHP_URL_HOST ) );
		if ( '' === $host ) {
			return false;
		}
		if ( 'localhost' === $host || str_ends_with( $host, '.local' ) || str_ends_with( $host, '.lan' ) ) {
			return true;
		}
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return ! filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		}
		return false;
	}

	public static function server_software(): string {
		return isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['SERVER_SOFTWARE'] ) ) : '';
	}

	/** nginx and Caddy ignore .htaccess, so the backups folder needs a server rule. */
	public static function htaccess_ignored(): bool {
		$s = strtolower( self::server_software() );
		return str_contains( $s, 'nginx' ) || str_contains( $s, 'caddy' );
	}

	/**
	 * Rows for the Help page "system check".
	 *
	 * @return array<int, array{label:string,value:string,ok:bool}>
	 */
	public static function report(): array {
		$max_exec = (int) ini_get( 'max_execution_time' );
		$free     = EMG_Storage::free_space( WP_CONTENT_DIR );
		$chunk    = EMG_Importer::upload_chunk_size();
		return array(
			array(
				'label' => 'ที่อยู่เว็บ (Site address)',
				'value' => (string) get_option( 'home' ),
				'ok'    => str_starts_with( (string) get_option( 'home' ), 'https://' ),
			),
			array(
				'label' => 'ผ่าน Cloudflare',
				'value' => self::via_cloudflare() ? 'ใช่' : 'ไม่ (เปิดตรงหรือผ่าน LAN)',
				'ok'    => true,
			),
			array(
				'label' => 'WordPress รู้ว่าเป็น HTTPS',
				'value' => is_ssl() ? 'ใช่' : ( self::visitor_https() ? 'ไม่ — ต้องแก้ wp-config.php (ดูด้านล่าง)' : 'ไม่' ),
				'ok'    => ! self::https_mismatch(),
			),
			array(
				'label' => 'Redirect URI สำหรับ Google',
				'value' => EMG_GDrive::redirect_uri(),
				'ok'    => str_starts_with( EMG_GDrive::redirect_uri(), 'https://' ),
			),
			array(
				'label' => 'ขนาดชิ้นอัปโหลด (Import)',
				'value' => size_format( $chunk ) . ' (Cloudflare รับได้ถึง ' . size_format( self::CLOUDFLARE_MAX_BODY ) . ')',
				'ok'    => $chunk < self::CLOUDFLARE_MAX_BODY,
			),
			array(
				'label' => 'เวลาทำงานต่อรอบ',
				'value' => sprintf( '%d วินาที (Cloudflare รอได้ %d วินาที; PHP max_execution_time = %s)', (int) round( EMG_Job::step_seconds() ), self::CLOUDFLARE_TIMEOUT_SEC, $max_exec > 0 ? $max_exec . ' s' : 'ไม่จำกัด' ),
				'ok'    => EMG_Job::step_seconds() < self::CLOUDFLARE_TIMEOUT_SEC,
			),
			array(
				'label' => 'ZipArchive',
				'value' => EMG_Archive::zip_available() ? 'มี (ใช้ไฟล์ .zip)' : 'ไม่มี (ใช้ไฟล์ .tar แทน)',
				'ok'    => true,
			),
			array(
				'label' => 'เว็บเซิร์ฟเวอร์',
				'value' => self::server_software() ?: '?',
				'ok'    => ! self::htaccess_ignored(),
			),
			array(
				'label' => 'พื้นที่ว่างในดิสก์',
				'value' => null === $free ? 'ไม่ทราบ' : size_format( $free, 1 ),
				'ok'    => null === $free || $free > EMG_Storage::DISK_SPACE_EXTRA,
			),
			array(
				'label' => 'PHP',
				'value' => PHP_VERSION,
				'ok'    => PHP_VERSION_ID >= 80100,
			),
		);
	}
}
