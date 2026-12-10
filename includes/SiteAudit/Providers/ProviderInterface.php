<?php
/**
 * Site Audit data provider contract.
 */

namespace Forwp\SeoHelper\SiteAudit\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface ProviderInterface {
	public function id(): string;

	public function label(): string;

	/**
	 * @return list<string> 'manual' | 'api'
	 */
	public function modes(): array;

	public function is_available(): bool;

	public function description(): string;
}
