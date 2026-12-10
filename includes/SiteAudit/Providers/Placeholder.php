<?php
/**
 * Provider placeholder (coming soon).
 */

namespace Forwp\SeoHelper\SiteAudit\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Placeholder implements ProviderInterface {
	public function __construct( private string $id, private string $label ) {}

	public function id(): string {
		return $this->id;
	}

	public function label(): string {
		return $this->label;
	}

	public function modes(): array {
		return [ 'manual', 'api' ];
	}

	public function is_available(): bool {
		return false;
	}

	public function description(): string {
		return __( 'Coming soon.', '4wp-seo-helper' );
	}
}
