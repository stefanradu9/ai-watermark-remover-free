<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Project convention: class files carry the aiwmr- prefix.
/**
 * WordPress scheduled retention hook.
 *
 * @package AIWatermarkRemover
 */

namespace AIWatermarkRemover;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Schedules and runs the retention cleanup event, with bounded continuations.
 */
final class Cron {
	/**
	 * Daily event hook name.
	 *
	 * @var string
	 */
	const DAILY_HOOK = 'aiwmr_cleanup_expired_backups';

	/**
	 * Bounded continuation hook. It must differ from the daily hook, because
	 * wp_next_scheduled() on the daily hook would always find the daily event.
	 *
	 * @var string
	 */
	const CONTINUATION_HOOK = 'aiwmr_cleanup_continue';

	/**
	 * Maximum continuation events per UTC day.
	 *
	 * @var int
	 */
	const MAX_CONTINUATIONS = 24;

	/**
	 * Delay before the next continuation event.
	 *
	 * @var int
	 */
	const RETRY_DELAY = 5 * 60; // MINUTE_IN_SECONDS is unavailable outside WordPress.

	/**
	 * Retention service dependency.
	 *
	 * @var RetentionService
	 */
	private $retention;

	/**
	 * Wire dependencies.
	 *
	 * @param RetentionService $retention Retention service.
	 */
	public function __construct( $retention ) {
		$this->retention = $retention;
	}

	/**
	 * Register cron hooks.
	 *
	 * @return void
	 */
	public function register_hooks() {
		add_action( 'init', array( $this, 'schedule' ) );
		add_action( self::DAILY_HOOK, array( $this, 'cleanup' ) );
		add_action( self::CONTINUATION_HOOK, array( $this, 'cleanup' ) );
	}

	/**
	 * Schedule the daily cleanup event.
	 *
	 * @return void
	 */
	public function schedule() {
		if ( ! wp_next_scheduled( self::DAILY_HOOK, array() ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::DAILY_HOOK );
		}
	}

	/**
	 * Run the bounded retention cleanup and continue while backlog remains.
	 *
	 * @return void
	 */
	public function cleanup() {
		// Keep each request bounded while allowing abandoned operations and old run history to drain.
		$this->retention->cleanup( 100 );
		$this->schedule_continuation();
	}

	/**
	 * Schedule one bounded follow-up event when eligible work remains.
	 *
	 * Continuations are capped per UTC day so a persistently undeletable row
	 * cannot create an unbounded cron chain, and they reuse the single event
	 * that also drains the backlog.
	 *
	 * @return void
	 */
	private function schedule_continuation() {
		if ( ! $this->retention->has_pending_work() ) {
			update_option( 'aiwmr_retention_continuation_count', $this->fresh_counter(), false );
			return;
		}
		if ( wp_next_scheduled( self::CONTINUATION_HOOK, array() ) ) {
			return;
		}
		$stored = get_option( 'aiwmr_retention_continuation_count', array() );
		$stored = is_array( $stored ) ? $stored : array();
		$today  = gmdate( 'Y-m-d' );
		if ( isset( $stored['day'], $stored['count'] ) && $stored['day'] === $today ) {
			if ( (int) $stored['count'] >= self::MAX_CONTINUATIONS ) {
				return;
			}
		} else {
			$stored = $this->fresh_counter();
		}
		wp_schedule_single_event( time() + self::RETRY_DELAY, self::CONTINUATION_HOOK, array() );
		update_option(
			'aiwmr_retention_continuation_count',
			array(
				'day'   => $today,
				'count' => (int) $stored['count'] + 1,
			),
			false
		);
	}

	/**
	 * Return a same-day continuation counter at zero.
	 *
	 * @return array{day:string,count:int}
	 */
	private function fresh_counter() {
		return array(
			'day'   => gmdate( 'Y-m-d' ),
			'count' => 0,
		);
	}
}
