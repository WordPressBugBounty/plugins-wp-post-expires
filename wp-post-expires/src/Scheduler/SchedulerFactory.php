<?php
/**
 * Picks the scheduling backend.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Scheduler;

/**
 * Resolves the best available backend, Action Scheduler first.
 */
final class SchedulerFactory {

	/**
	 * Not instantiable.
	 */
	private function __construct() {
	}

	/**
	 * Build the scheduler to use.
	 *
	 * @return SchedulerInterface
	 */
	public static function make(): SchedulerInterface {
		$actionScheduler = new ActionSchedulerAdapter();

		if ( $actionScheduler->isAvailable() ) {
			return $actionScheduler;
		}

		return new WpCronAdapter();
	}
}
