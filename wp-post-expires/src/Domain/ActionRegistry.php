<?php
/**
 * Collection of the available expiration actions.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Domain;

/**
 * Immutable map of slug => ActionInterface.
 */
final class ActionRegistry {

	/**
	 * Registered actions, keyed by slug.
	 *
	 * @var array<string,ActionInterface>
	 */
	private $actions = array();

	/**
	 * Constructor.
	 *
	 * The incoming array may be a plain list or already keyed; the slug
	 * reported by each action always wins, so a third-party action cannot be
	 * registered under a key that does not match its own slug().
	 *
	 * @param array<int|string,ActionInterface> $actions Actions to register.
	 */
	public function __construct( array $actions = array() ) {
		foreach ( $actions as $action ) {
			if ( $action instanceof ActionInterface ) {
				$this->actions[ $action->slug() ] = $action;
			}
		}
	}

	/**
	 * Register an action after construction, for modules loaded once the
	 * `wppe_actions` filter has already run. An existing slug is replaced.
	 *
	 * @param ActionInterface $action Action.
	 * @return void
	 */
	public function add( ActionInterface $action ): void {
		$this->actions[ $action->slug() ] = $action;
	}

	/**
	 * Fetch one action.
	 *
	 * @param string $slug Action slug.
	 * @return ActionInterface|null
	 */
	public function get( string $slug ): ?ActionInterface {
		return isset( $this->actions[ $slug ] ) ? $this->actions[ $slug ] : null;
	}

	/**
	 * Every registered action.
	 *
	 * @return array<string,ActionInterface>
	 */
	public function all(): array {
		return $this->actions;
	}

	/**
	 * Slug => translated label, for building select fields.
	 *
	 * @return array<string,string>
	 */
	public function labels(): array {
		$labels = array();

		foreach ( $this->actions as $slug => $action ) {
			$labels[ $slug ] = $action->label();
		}

		return $labels;
	}
}
