<?php

namespace Emerge_Mail\Providers;

use Emerge_Mail\Mail_Provider_Interface;
use Emerge_Mail\OAuth_Client;
use Emerge_Mail\Settings;

defined( 'ABSPATH' ) || exit;

class Provider_Factory {

	public function __construct(
		private readonly Settings $settings,
		private readonly OAuth_Client $oauth,
	) {}

	public function make( string $provider ): ?Mail_Provider_Interface {
		return match ( $provider ) {
			'gmail'     => new Gmail_Provider( $this->settings, $this->oauth ),
			'microsoft' => new Microsoft_Provider( $this->settings, $this->oauth ),
			default     => null,
		};
	}
}
