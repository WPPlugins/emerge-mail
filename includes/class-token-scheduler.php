<?php

namespace Emerge_Mail;

use Emerge_Mail\Providers\Provider_Factory;

defined( 'ABSPATH' ) || exit;

/**
 * Background token maintenance via Action Scheduler (or WP-Cron fallback).
 */
class Token_Scheduler {

	public const HOOK = 'emerge_mail_maintain_tokens';
	public const GROUP = 'emerge-mail';

	/** Direct connections that sign in through Emerge's legacy OAuth proxy. */
	private const PROXY_PROVIDERS = array( 'gmail', 'microsoft' );

	public function __construct(
		private readonly Settings $settings,
		private readonly Connection_Store $connections,
		private readonly Provider_Factory $providers,
		private readonly ?Platform $platform = null,
	) {}

	public function register(): void {
		add_action( self::HOOK, array( $this, 'run' ) );
		add_action( 'init', array( $this, 'schedule' ) );
	}

	public function schedule(): void {
		if ( $this->is_scheduled() ) {
			return;
		}

		if ( function_exists( 'as_schedule_recurring_action' ) ) {
			as_schedule_recurring_action(
				time() + HOUR_IN_SECONDS,
				HOUR_IN_SECONDS,
				self::HOOK,
				array(),
				self::GROUP
			);
			return;
		}

		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::HOOK );
		}
	}

	public function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, array(), self::GROUP );
		}
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * A site connected to Emerge sends through its Emerge senders, so a direct
	 * Gmail or Microsoft connection set up before 2.0 is only a fallback there
	 * — and the last thing still using Emerge's legacy OAuth proxy. Removes
	 * them (the same mailbox can be added as a sender in Emerge). Runs on
	 * update to 2.6.1 and on every maintenance run, so a site that connects
	 * later is covered too. API-key connections are left alone.
	 *
	 * @return int How many connections were removed.
	 */
	public function retire_proxy_connections(): int {
		if ( ! $this->platform || ! $this->platform->is_linked() ) {
			return 0;
		}
		$removed = 0;
		foreach ( $this->connections->all() as $connection ) {
			if ( in_array( (string) ( $connection['provider'] ?? '' ), self::PROXY_PROVIDERS, true ) ) {
				$this->connections->delete( (string) ( $connection['id'] ?? '' ) );
				++$removed;
			}
		}
		return $removed;
	}

	public function run(): void {
		$this->retire_proxy_connections();

		foreach ( $this->connections->all() as $connection ) {
			if ( ( $connection['status'] ?? '' ) !== 'active' ) {
				continue;
			}

			$provider_id = (string) ( $connection['provider'] ?? '' );

			// API-key providers have no token to refresh — the credential
			// is whatever key the operator pasted at connect time, with no
			// expiry. Skip them entirely so the scheduler stays focused on
			// OAuth connections that actually need maintenance.
			if ( Provider_Factory::is_api_key_provider( $provider_id ) ) {
				continue;
			}

			$provider = $this->providers->make( $provider_id );
			if ( ! $provider ) {
				continue;
			}

			$expiry = (int) ( $connection['expiry'] ?? 0 );
			/**
			 * Filters how far before expiry the scheduler proactively refreshes
			 * an access token. Sites with infrequent cron runs may want a wider
			 * buffer to avoid sends arriving on an already-expired token.
			 *
			 * @param int $seconds Lead time in seconds.
			 */
			$lead = (int) apply_filters( 'emerge_mail_token_refresh_lead_time', 15 * MINUTE_IN_SECONDS );
			if ( $expiry > time() + max( 0, $lead ) ) {
				continue;
			}

			$refreshed = $provider->refresh_token( $connection );
			if ( is_wp_error( $refreshed ) ) {
				$this->connections->set_status( (string) $connection['id'], 'expired' );
				continue;
			}

			$this->connections->update_tokens( $connection, $refreshed );
		}
	}

	private function is_scheduled(): bool {
		if ( function_exists( 'as_next_scheduled_action' ) ) {
			return (bool) as_next_scheduled_action( self::HOOK, array(), self::GROUP );
		}
		return (bool) wp_next_scheduled( self::HOOK );
	}
}
