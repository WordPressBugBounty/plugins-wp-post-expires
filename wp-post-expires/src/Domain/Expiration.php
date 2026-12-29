<?php
/**
 * Expiration value object.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Domain;

/**
 * Immutable description of "what should happen to this post, and when".
 *
 * The timestamp is ALWAYS a UTC Unix timestamp. Local time only ever exists
 * in the presentation layer, built with wp_date()/wp_timezone().
 */
final class Expiration {

	/**
	 * Post identifier.
	 *
	 * @var int
	 */
	private $postId;

	/**
	 * UTC timestamp, or null when no date is set.
	 *
	 * @var int|null
	 */
	private $timestamp;

	/**
	 * Action slug.
	 *
	 * @var string
	 */
	private $action;

	/**
	 * Action arguments.
	 *
	 * @var array<string,mixed>
	 */
	private $args;

	/**
	 * Constructor.
	 *
	 * @param int                 $postId    Post identifier.
	 * @param int|null            $timestamp UTC timestamp or null.
	 * @param string              $action    Action slug.
	 * @param array<string,mixed> $args      Action arguments.
	 */
	public function __construct( int $postId, ?int $timestamp, string $action, array $args = array() ) {
		$this->postId    = $postId;
		$this->timestamp = $timestamp;
		$this->action    = $action;
		$this->args      = $args;
	}

	/**
	 * Empty expiration for a post, used when nothing is stored.
	 *
	 * @param int $postId Post identifier.
	 * @return self
	 */
	public static function none( int $postId ): self {
		return new self( $postId, null, '', array() );
	}

	/**
	 * Post identifier.
	 *
	 * @return int
	 */
	public function postId(): int {
		return $this->postId;
	}

	/**
	 * UTC timestamp.
	 *
	 * @return int|null
	 */
	public function timestamp(): ?int {
		return $this->timestamp;
	}

	/**
	 * Action slug.
	 *
	 * @return string
	 */
	public function action(): string {
		return $this->action;
	}

	/**
	 * Action arguments.
	 *
	 * @return array<string,mixed>
	 */
	public function args(): array {
		return $this->args;
	}

	/**
	 * Whether a date is set.
	 *
	 * @return bool
	 */
	public function hasDate(): bool {
		return null !== $this->timestamp && $this->timestamp > 0;
	}

	/**
	 * Whether the expiration date has been reached.
	 *
	 * @param int $now Reference UTC timestamp.
	 * @return bool
	 */
	public function isDue( int $now ): bool {
		return $this->hasDate() && $this->timestamp <= $now;
	}

	/**
	 * Copy with another timestamp.
	 *
	 * @param int|null $ts New UTC timestamp.
	 * @return self
	 */
	public function withTimestamp( ?int $ts ): self {
		return new self( $this->postId, $ts, $this->action, $this->args );
	}

	/**
	 * Copy with another action and arguments.
	 *
	 * @param string              $action New action slug.
	 * @param array<string,mixed> $args   New arguments.
	 * @return self
	 */
	public function withAction( string $action, array $args = array() ): self {
		return new self( $this->postId, $this->timestamp, $action, $args );
	}
}
