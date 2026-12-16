<?php
/**
 * Google Drive: OAuth 2.0 sign-in with the site owner's own Google Cloud client,
 * and resumable uploads in 8 MB pieces (one or more pieces per AJAX step).
 *
 * @package EHowMe_Migrate
 */

defined( 'ABSPATH' ) || exit;

final class EMG_GDrive {

	public const OPTION      = 'emg_gdrive';
	public const SCOPE       = 'https://www.googleapis.com/auth/drive.file';
	public const CHUNK_SIZE  = 8 * 1024 * 1024; // 8 MB, a multiple of 256 KB as Drive requires
	public const MAX_RETRIES = 10;

	private const AUTH_URL   = 'https://accounts.google.com/o/oauth2/v2/auth';
	private const TOKEN_URL  = 'https://oauth2.googleapis.com/token';
	private const REVOKE_URL = 'https://oauth2.googleapis.com/revoke';
	private const API        = 'https://www.googleapis.com/drive/v3';
	private const UPLOAD_API = 'https://www.googleapis.com/upload/drive/v3/files';
	private const FOLDER_MIME = 'application/vnd.google-apps.folder';

	// ------------------------------------------------------------ state

	private static function state(): array {
		$s = get_option( self::OPTION, array() );
		return is_array( $s ) ? $s : array();
	}

	private static function save_state( array $s ): void {
		update_option( self::OPTION, $s, false );
	}

	public static function forget_tokens(): void {
		delete_option( self::OPTION );
	}

	public static function has_client(): bool {
		return '' !== (string) EMG_Settings::get( 'client_id' ) && '' !== EMG_Settings::client_secret();
	}

	public static function is_connected(): bool {
		$s = self::state();
		return self::has_client() && '' !== EMG_Crypto::decrypt( (string) ( $s['refresh_token'] ?? '' ) );
	}

	public static function account_label(): string {
		$s = self::state();
		return (string) ( $s['email'] ?? '' );
	}

	/**
	 * The address Google sends the browser back to. Behind a Cloudflare Tunnel (or any HTTPS proxy)
	 * WordPress may think it runs on plain http, but Google only accepts https for public sites,
	 * so the https form is used whenever the site's address or the visitor's connection is https.
	 */
	public static function redirect_uri(): string {
		$url = admin_url( 'admin-post.php?action=emg_gdrive_callback' );
		if ( EMG_Env::public_https() ) {
			$url = set_url_scheme( $url, 'https' );
		}
		return (string) apply_filters( 'emg_gdrive_redirect_uri', $url );
	}

	// ------------------------------------------------------------ OAuth

	public static function auth_url(): string {
		$state    = bin2hex( random_bytes( 16 ) );
		$verifier = rtrim( strtr( base64_encode( random_bytes( 48 ) ), '+/', '-_' ), '=' );
		set_transient(
			'emg_oauth_' . get_current_user_id(),
			array(
				'state'    => $state,
				'verifier' => $verifier,
			),
			15 * MINUTE_IN_SECONDS
		);
		$challenge = rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );
		return add_query_arg(
			array(
				'client_id'              => rawurlencode( (string) EMG_Settings::get( 'client_id' ) ),
				'redirect_uri'           => rawurlencode( self::redirect_uri() ),
				'response_type'          => 'code',
				'scope'                  => rawurlencode( self::SCOPE ),
				'access_type'            => 'offline',
				'prompt'                 => 'consent',
				'include_granted_scopes' => 'true',
				'state'                  => $state,
				'code_challenge'         => $challenge,
				'code_challenge_method'  => 'S256',
			),
			self::AUTH_URL
		);
	}

	/**
	 * Handle Google's redirect back to the site. Returns an error message or '' on success.
	 */
	public static function handle_callback( array $query ): string {
		$saved = get_transient( 'emg_oauth_' . get_current_user_id() );
		delete_transient( 'emg_oauth_' . get_current_user_id() );
		if ( ! empty( $query['error'] ) ) {
			/* translators: %s: error code returned by Google */
			return sprintf( __( 'Google sign-in was cancelled or refused (%s).', 'ehowme-migrate' ), sanitize_text_field( (string) $query['error'] ) );
		}
		if ( ! is_array( $saved ) || empty( $query['state'] ) || ! hash_equals( (string) $saved['state'], (string) $query['state'] ) ) {
			return __( 'The sign-in link expired or did not match. Please click "Connect Google Drive" again.', 'ehowme-migrate' );
		}
		$code = (string) ( $query['code'] ?? '' );
		if ( '' === $code ) {
			return __( 'Google did not return an authorization code.', 'ehowme-migrate' );
		}
		$res = wp_remote_post(
			self::TOKEN_URL,
			array(
				'timeout' => 30,
				'body'    => array(
					'code'          => $code,
					'client_id'     => (string) EMG_Settings::get( 'client_id' ),
					'client_secret' => EMG_Settings::client_secret(),
					'redirect_uri'  => self::redirect_uri(),
					'grant_type'    => 'authorization_code',
					'code_verifier' => (string) $saved['verifier'],
				),
			)
		);
		$body = self::json( $res );
		if ( is_wp_error( $res ) || empty( $body['access_token'] ) ) {
			return self::error_message( $res, $body, __( 'Could not finish Google sign-in.', 'ehowme-migrate' ) );
		}
		if ( empty( $body['refresh_token'] ) ) {
			return __( 'Google did not grant offline access. Remove this app from your Google account permissions and connect again.', 'ehowme-migrate' );
		}
		$state = array(
			'refresh_token' => EMG_Crypto::encrypt( (string) $body['refresh_token'] ),
			'access_token'  => EMG_Crypto::encrypt( (string) $body['access_token'] ),
			'expires_at'    => time() + (int) ( $body['expires_in'] ?? 3600 ),
			'email'         => '',
		);
		self::save_state( $state );
		$about = self::api( 'GET', self::API . '/about?fields=user(displayName,emailAddress)' );
		if ( ! is_wp_error( $about ) ) {
			$state['email'] = (string) ( $about['user']['emailAddress'] ?? ( $about['user']['displayName'] ?? '' ) );
			self::save_state( $state );
		}
		return '';
	}

	public static function disconnect(): void {
		$s       = self::state();
		$refresh = EMG_Crypto::decrypt( (string) ( $s['refresh_token'] ?? '' ) );
		if ( '' !== $refresh ) {
			wp_remote_post(
				self::REVOKE_URL,
				array(
					'timeout' => 15,
					'body'    => array( 'token' => $refresh ),
				)
			);
		}
		self::forget_tokens();
	}

	/**
	 * A valid access token, refreshed when it is about to expire.
	 */
	public static function access_token(): string|WP_Error {
		$s      = self::state();
		$access = EMG_Crypto::decrypt( (string) ( $s['access_token'] ?? '' ) );
		if ( '' !== $access && (int) ( $s['expires_at'] ?? 0 ) > time() + 60 ) {
			return $access;
		}
		$refresh = EMG_Crypto::decrypt( (string) ( $s['refresh_token'] ?? '' ) );
		if ( '' === $refresh ) {
			return new WP_Error( 'emg_not_connected', __( 'Google Drive is not connected. Open Settings and connect it first.', 'ehowme-migrate' ) );
		}
		$res  = wp_remote_post(
			self::TOKEN_URL,
			array(
				'timeout' => 30,
				'body'    => array(
					'client_id'     => (string) EMG_Settings::get( 'client_id' ),
					'client_secret' => EMG_Settings::client_secret(),
					'refresh_token' => $refresh,
					'grant_type'    => 'refresh_token',
				),
			)
		);
		$body = self::json( $res );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( empty( $body['access_token'] ) ) {
			if ( 'invalid_grant' === ( $body['error'] ?? '' ) ) {
				self::forget_tokens();
				return new WP_Error( 'emg_revoked', __( 'Google Drive access was revoked or expired. Open Settings and connect Google Drive again.', 'ehowme-migrate' ) );
			}
			return new WP_Error( 'emg_token', self::error_message( $res, $body, __( 'Could not refresh the Google access token.', 'ehowme-migrate' ) ) );
		}
		$s['access_token'] = EMG_Crypto::encrypt( (string) $body['access_token'] );
		$s['expires_at']   = time() + (int) ( $body['expires_in'] ?? 3600 );
		self::save_state( $s );
		return (string) $body['access_token'];
	}

	// ------------------------------------------------------------ API

	private static function json( $res ): array {
		if ( is_wp_error( $res ) ) {
			return array();
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		return is_array( $data ) ? $data : array();
	}

	private static function error_message( $res, array $body, string $fallback ): string {
		if ( is_wp_error( $res ) ) {
			return $fallback . ' ' . $res->get_error_message();
		}
		$detail = $body['error_description'] ?? ( $body['error']['message'] ?? ( is_string( $body['error'] ?? null ) ? $body['error'] : '' ) );
		$code   = wp_remote_retrieve_response_code( $res );
		return trim( $fallback . ' ' . ( $detail ? $detail : 'HTTP ' . $code ) );
	}

	/**
	 * JSON API call with the bearer token.
	 */
	private static function api( string $method, string $url, ?array $json = null ): array|WP_Error {
		$token = self::access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$args = array(
			'method'  => $method,
			'timeout' => 30,
			'headers' => array( 'Authorization' => 'Bearer ' . $token ),
		);
		if ( null !== $json ) {
			$args['headers']['Content-Type'] = 'application/json; charset=UTF-8';
			$args['body']                    = (string) wp_json_encode( $json );
		}
		$res  = wp_remote_request( $url, $args );
		$body = self::json( $res );
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( is_wp_error( $res ) || $code >= 400 ) {
			return new WP_Error( 'emg_api', self::error_message( $res, $body, __( 'Google Drive request failed.', 'ehowme-migrate' ) ) );
		}
		return $body;
	}

	/**
	 * The id of the target folder (found or created), cached per folder name.
	 */
	public static function folder_id(): string|WP_Error {
		$name = EMG_Settings::folder_name();
		$s    = self::state();
		if ( ! empty( $s['folder_id'] ) && ( $s['folder_name'] ?? '' ) === $name ) {
			$check = self::api( 'GET', self::API . '/files/' . rawurlencode( (string) $s['folder_id'] ) . '?fields=id,trashed&supportsAllDrives=true' );
			if ( ! is_wp_error( $check ) && empty( $check['trashed'] ) ) {
				return (string) $s['folder_id'];
			}
		}
		$q     = sprintf( "name = '%s' and mimeType = '%s' and trashed = false and 'root' in parents", str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), $name ), self::FOLDER_MIME );
		$found = self::api( 'GET', self::API . '/files?pageSize=1&fields=files(id,name)&q=' . rawurlencode( $q ) );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		$id = (string) ( $found['files'][0]['id'] ?? '' );
		if ( '' === $id ) {
			$made = self::api(
				'POST',
				self::API . '/files?fields=id',
				array(
					'name'     => $name,
					'mimeType' => self::FOLDER_MIME,
				)
			);
			if ( is_wp_error( $made ) ) {
				return $made;
			}
			$id = (string) ( $made['id'] ?? '' );
		}
		if ( '' === $id ) {
			return new WP_Error( 'emg_folder', __( 'Could not create the Google Drive folder.', 'ehowme-migrate' ) );
		}
		$s                = self::state();
		$s['folder_id']   = $id;
		$s['folder_name'] = $name;
		self::save_state( $s );
		return $id;
	}

	/**
	 * Open a resumable upload session. Returns the session URL.
	 */
	public static function start_upload( string $file_name, int $size, string $mime ): string|WP_Error {
		$folder = self::folder_id();
		if ( is_wp_error( $folder ) ) {
			return $folder;
		}
		$token = self::access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$res  = wp_remote_post(
			self::UPLOAD_API . '?uploadType=resumable&supportsAllDrives=true&fields=id,name,webViewLink,size',
			array(
				'timeout' => 30,
				'headers' => array(
					'Authorization'           => 'Bearer ' . $token,
					'Content-Type'            => 'application/json; charset=UTF-8',
					'X-Upload-Content-Type'   => $mime,
					'X-Upload-Content-Length' => (string) $size,
				),
				'body'    => (string) wp_json_encode(
					array(
						'name'        => $file_name,
						'parents'     => array( $folder ),
						'description' => sprintf( 'eHowMe Migrate backup of %s', home_url() ),
					)
				),
			)
		);
		$code = (int) wp_remote_retrieve_response_code( $res );
		$loc  = (string) wp_remote_retrieve_header( $res, 'location' );
		if ( is_wp_error( $res ) || 200 !== $code || '' === $loc ) {
			return new WP_Error( 'emg_session', self::error_message( $res, self::json( $res ), __( 'Could not start the Google Drive upload.', 'ehowme-migrate' ) ) );
		}
		return $loc;
	}

	/**
	 * Send one 8 MB piece starting at $offset.
	 *
	 * @return array{status:string,offset?:int,file?:array,message?:string}
	 *   status: 'more' (send next piece from offset), 'done', 'retry' (temporary problem), 'restart' (session gone)
	 */
	public static function upload_chunk( string $session, string $path, int $offset, int $size ): array {
		$token = self::access_token();
		if ( is_wp_error( $token ) ) {
			return array(
				'status'  => 'fatal',
				'message' => $token->get_error_message(),
			);
		}
		$fh = fopen( $path, 'rb' );
		if ( false === $fh ) {
			return array(
				'status'  => 'fatal',
				'message' => __( 'The backup file to upload is missing.', 'ehowme-migrate' ),
			);
		}
		fseek( $fh, $offset );
		$data = '';
		$want = (int) min( self::CHUNK_SIZE, $size - $offset );
		while ( strlen( $data ) < $want ) {
			$part = fread( $fh, $want - strlen( $data ) );
			if ( false === $part || '' === $part ) {
				break;
			}
			$data .= $part;
		}
		fclose( $fh );
		$len = strlen( $data );
		if ( $len !== $want ) {
			return array(
				'status'  => 'fatal',
				'message' => __( 'Could not read the backup file for upload.', 'ehowme-migrate' ),
			);
		}
		$res = wp_remote_request(
			$session,
			array(
				'method'  => 'PUT',
				'timeout' => 120,
				'headers' => array(
					'Authorization'  => 'Bearer ' . $token,
					'Content-Length' => (string) $len,
					'Content-Range'  => sprintf( 'bytes %d-%d/%d', $offset, $offset + $len - 1, $size ),
				),
				'body'    => $data,
			)
		);
		unset( $data );
		return self::read_upload_response( $res, $offset );
	}

	/**
	 * Ask Drive how much of the file it already has (after an error).
	 */
	public static function query_offset( string $session, int $size ): array {
		$token = self::access_token();
		if ( is_wp_error( $token ) ) {
			return array(
				'status'  => 'fatal',
				'message' => $token->get_error_message(),
			);
		}
		$res = wp_remote_request(
			$session,
			array(
				'method'  => 'PUT',
				'timeout' => 30,
				'headers' => array(
					'Authorization'  => 'Bearer ' . $token,
					'Content-Length' => '0',
					'Content-Range'  => sprintf( 'bytes */%d', $size ),
				),
				'body'    => '',
			)
		);
		return self::read_upload_response( $res, 0 );
	}

	private static function read_upload_response( $res, int $offset ): array {
		if ( is_wp_error( $res ) ) {
			return array(
				'status'  => 'retry',
				'message' => $res->get_error_message(),
			);
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 200 === $code || 201 === $code ) {
			return array(
				'status' => 'done',
				'file'   => self::json( $res ),
			);
		}
		if ( 308 === $code ) {
			$range = (string) wp_remote_retrieve_header( $res, 'range' );
			$next  = 0;
			if ( preg_match( '/bytes=\d+-(\d+)/', $range, $m ) ) {
				$next = (int) $m[1] + 1;
			}
			return array(
				'status' => 'more',
				'offset' => $next,
			);
		}
		if ( 404 === $code || 410 === $code ) {
			return array(
				'status'  => 'restart',
				'message' => __( 'The upload session expired; starting the upload again.', 'ehowme-migrate' ),
			);
		}
		$body = self::json( $res );
		$msg  = self::error_message( $res, $body, __( 'Google Drive upload error.', 'ehowme-migrate' ) );
		if ( 401 === $code ) {
			// token expired mid-upload: force a refresh next time
			$s               = self::state();
			$s['expires_at'] = 0;
			self::save_state( $s );
			return array(
				'status'  => 'retry',
				'message' => $msg,
			);
		}
		if ( 429 === $code || $code >= 500 || 403 === $code && str_contains( strtolower( $msg ), 'rate' ) ) {
			return array(
				'status'  => 'retry',
				'message' => $msg,
			);
		}
		return array(
			'status'  => 'fatal',
			'message' => $msg,
		);
	}
}
