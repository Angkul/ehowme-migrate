<?php
/**
 * A long task (export, import, Drive upload) split into short AJAX steps.
 * Its state lives in a JSON file so each request can pick up where the last stopped.
 *
 * @package EHowMe_Migrate
 */

defined( 'ABSPATH' ) || exit;

final class EMG_Job {

	/** Seconds of work per AJAX request before handing back to the browser. */
	public const DEFAULT_STEP_SECONDS = 10;

	public string $id;
	/** @var array<string, mixed> */
	public array $data;

	/** @var resource|null */
	private $lock = null;

	private float $started;
	private float $budget;

	private function __construct( string $id, array $data ) {
		$this->id      = $id;
		$this->data    = $data;
		$this->started = microtime( true );
		$this->budget  = self::step_seconds();
	}

	public static function valid_id( string $id ): bool {
		return (bool) preg_match( '/^[a-f0-9]{16}$/', $id );
	}

	public static function create( string $type, array $data = array() ): self {
		EMG_Storage::ensure();
		$id  = bin2hex( random_bytes( 8 ) );
		$job = new self(
			$id,
			array_merge(
				array(
					'type'     => $type,
					'step'     => 'init',
					'progress' => 0,
					'message'  => '',
					'created'  => time(),
					'user'     => get_current_user_id(),
					'warnings' => array(),
				),
				$data
			)
		);
		wp_mkdir_p( $job->work_dir() );
		$job->save();
		return $job;
	}

	public static function load( string $id ): ?self {
		if ( ! self::valid_id( $id ) ) {
			return null;
		}
		$file = EMG_Storage::jobs_dir() . '/' . $id . '.json';
		if ( ! is_file( $file ) ) {
			return null;
		}
		$data = json_decode( (string) file_get_contents( $file ), true );
		return is_array( $data ) ? new self( $id, $data ) : null;
	}

	public function save(): void {
		$file = EMG_Storage::jobs_dir() . '/' . $this->id . '.json';
		file_put_contents( $file, (string) wp_json_encode( $this->data, JSON_UNESCAPED_SLASHES ), LOCK_EX );
	}

	public function delete(): void {
		@unlink( EMG_Storage::jobs_dir() . '/' . $this->id . '.json' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		EMG_Storage::rrmdir( $this->work_dir() );
	}

	public function work_dir(): string {
		return EMG_Storage::work_dir( $this->id );
	}

	/**
	 * Only one request may work on a job at a time.
	 */
	public function lock(): bool {
		$handle = fopen( EMG_Storage::jobs_dir() . '/' . $this->id . '.lock', 'c' );
		if ( false === $handle ) {
			return true; // cannot lock on this host; carry on
		}
		if ( ! flock( $handle, LOCK_EX | LOCK_NB ) ) {
			fclose( $handle );
			return false;
		}
		$this->lock = $handle;
		return true;
	}

	public function unlock(): void {
		if ( is_resource( $this->lock ) ) {
			flock( $this->lock, LOCK_UN );
			fclose( $this->lock );
		}
		$this->lock = null;
	}

	public static function step_seconds(): float {
		$max = (int) ini_get( 'max_execution_time' );
		$sec = (float) self::DEFAULT_STEP_SECONDS;
		if ( $max > 0 ) {
			$sec = min( $sec, max( 3.0, $max / 3 ) );
		}
		return (float) apply_filters( 'emg_step_seconds', $sec );
	}

	public function elapsed(): float {
		return microtime( true ) - $this->started;
	}

	public function time_left(): float {
		return $this->budget - $this->elapsed();
	}

	public function out_of_time(): bool {
		return $this->elapsed() >= $this->budget;
	}

	public function status( string $message, ?int $progress = null ): void {
		$this->data['message'] = $message;
		if ( null !== $progress ) {
			$this->data['progress'] = max( 0, min( 100, $progress ) );
		}
	}

	public function warn( string $message ): void {
		$warnings = (array) ( $this->data['warnings'] ?? array() );
		if ( count( $warnings ) < 200 ) {
			$warnings[] = $message;
		}
		$this->data['warnings'] = $warnings;
	}

	/**
	 * What the browser sees after each step.
	 */
	public function public_state(): array {
		$d = $this->data;
		return array(
			'job'      => $this->id,
			'type'     => $d['type'] ?? '',
			'step'     => $d['step'] ?? '',
			'progress' => (int) ( $d['progress'] ?? 0 ),
			'message'  => (string) ( $d['message'] ?? '' ),
			'done'     => 'done' === ( $d['step'] ?? '' ),
			'error'    => (string) ( $d['error'] ?? '' ),
			'confirm'  => 'await_confirm' === ( $d['step'] ?? '' ) ? ( $d['confirm'] ?? array() ) : null,
			'result'   => $d['result'] ?? null,
			'retry_in' => (int) ( $d['retry_in'] ?? 0 ),
			'warnings' => array_slice( (array) ( $d['warnings'] ?? array() ), 0, 20 ),
		);
	}
}
