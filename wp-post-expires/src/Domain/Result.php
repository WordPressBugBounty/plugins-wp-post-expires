<?php
/**
 * Immutable outcome of an expiration attempt.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Domain;

/**
 * Value object describing the result of applying an expiration action.
 */
final class Result {

	const SUCCESS = 'success';
	const SKIPPED = 'skipped';
	const FAILED  = 'failed';

	/**
	 * One of the status constants.
	 *
	 * @var string
	 */
	private $status;

	/**
	 * Human readable, already translated message.
	 *
	 * @var string
	 */
	private $message;

	/**
	 * Private constructor: use the named constructors below.
	 *
	 * @param string $status  Status constant.
	 * @param string $message Message.
	 */
	private function __construct( string $status, string $message ) {
		$this->status  = $status;
		$this->message = $message;
	}

	/**
	 * Successful run.
	 *
	 * @param string $message Optional message.
	 * @return self
	 */
	public static function success( string $message = '' ): self {
		return new self( self::SUCCESS, $message );
	}

	/**
	 * Nothing was done; the message always explains why.
	 *
	 * @param string $message Reason.
	 * @return self
	 */
	public static function skipped( string $message ): self {
		return new self( self::SKIPPED, $message );
	}

	/**
	 * The action was attempted and failed.
	 *
	 * @param string $message Reason.
	 * @return self
	 */
	public static function failed( string $message ): self {
		return new self( self::FAILED, $message );
	}

	/**
	 * Status accessor.
	 *
	 * @return string
	 */
	public function status(): string {
		return $this->status;
	}

	/**
	 * Message accessor.
	 *
	 * @return string
	 */
	public function message(): string {
		return $this->message;
	}

	/**
	 * Whether the action was applied.
	 *
	 * @return bool
	 */
	public function isSuccess(): bool {
		return self::SUCCESS === $this->status;
	}
}
