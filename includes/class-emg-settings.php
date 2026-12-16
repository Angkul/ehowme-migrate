<?php
/**
 * Plugin settings (Google Drive client, folder name, archive format).
 *
 * @package EHowMe_Migrate
 */

defined( 'ABSPATH' ) || exit;

final class EMG_Settings {

	public const OPTION         = 'emg_settings';
	public const DEFAULT_FOLDER = 'eHowMe Backups';

	public static function defaults(): array {
		return array(
			'client_id'      => '',
			'client_secret'  => '', // encrypted
			'folder_name'    => self::DEFAULT_FOLDER,
			'keep_local'     => true,
			'archive_format' => 'zip',
		);
	}

	public static function all(): array {
		$saved = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
	}

	public static function get( string $key ): mixed {
		$all = self::all();
		return $all[ $key ] ?? null;
	}

	public static function client_secret(): string {
		return EMG_Crypto::decrypt( (string) self::get( 'client_secret' ) );
	}

	public static function folder_name(): string {
		$name = trim( (string) self::get( 'folder_name' ) );
		return '' === $name ? self::DEFAULT_FOLDER : $name;
	}

	public static function save( array $input ): void {
		$current = self::all();
		$new     = $current;

		$new['client_id'] = sanitize_text_field( (string) ( $input['client_id'] ?? '' ) );
		$secret           = trim( (string) ( $input['client_secret'] ?? '' ) );
		if ( '' !== $secret ) {
			$new['client_secret'] = EMG_Crypto::encrypt( sanitize_text_field( $secret ) );
		}
		if ( ! empty( $input['clear_secret'] ) ) {
			$new['client_secret'] = '';
		}
		$folder = sanitize_text_field( (string) ( $input['folder_name'] ?? '' ) );
		$folder = trim( str_replace( array( '/', '\\', "'" ), ' ', $folder ) );
		$new['folder_name']    = '' === $folder ? self::DEFAULT_FOLDER : mb_substr( $folder, 0, 120 );
		$new['keep_local']     = ! empty( $input['keep_local'] );
		$new['archive_format'] = 'tar' === ( $input['archive_format'] ?? '' ) ? 'tar' : 'zip';

		// A different Google client means the old sign-in no longer applies.
		if ( $new['client_id'] !== $current['client_id'] ) {
			EMG_GDrive::forget_tokens();
		}
		update_option( self::OPTION, $new, false );
	}
}
