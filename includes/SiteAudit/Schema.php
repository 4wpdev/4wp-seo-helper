<?php
/**
 * Site Audit tables: snapshot → url / issue / link.
 */

namespace Forwp\SeoHelper\SiteAudit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Schema {
	public const DB_VERSION        = '1.2.0';
	public const OPTION_DB_VERSION = 'forwp_seo_site_audit_db_version';

	public static function snapshots_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'forwp_audit_snapshots';
	}

	public static function urls_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'forwp_audit_urls';
	}

	public static function issues_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'forwp_audit_issues';
	}

	public static function links_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'forwp_audit_links';
	}

	/** Persistent broken-link registry across imports: first seen / last seen / fixed. */
	public static function link_state_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'forwp_audit_link_state';
	}

	public static function install(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();

		dbDelta(
			'CREATE TABLE ' . self::snapshots_table() . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				provider varchar(32) NOT NULL,
				mode varchar(16) NOT NULL DEFAULT 'manual',
				kind varchar(16) NOT NULL,
				source_name varchar(255) NOT NULL DEFAULT '',
				row_count int(11) unsigned NOT NULL DEFAULT 0,
				columns_map longtext NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY provider_kind (provider, kind, created_at)
			) {$charset};"
		);

		dbDelta(
			'CREATE TABLE ' . self::urls_table() . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				snapshot_id bigint(20) unsigned NOT NULL,
				url varchar(2048) NOT NULL,
				url_hash char(32) NOT NULL,
				http_status int(11) NOT NULL DEFAULT 0,
				indexable tinyint(1) NOT NULL DEFAULT -1,
				canonical varchar(2048) NOT NULL DEFAULT '',
				title text NULL,
				description text NULL,
				h1 text NULL,
				object_id bigint(20) unsigned NOT NULL DEFAULT 0,
				object_kind varchar(8) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				KEY snapshot_hash (snapshot_id, url_hash),
				KEY object_id (object_id)
			) {$charset};"
		);

		dbDelta(
			'CREATE TABLE ' . self::issues_table() . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				snapshot_id bigint(20) unsigned NOT NULL,
				url varchar(2048) NOT NULL,
				url_hash char(32) NOT NULL,
				issue_code varchar(64) NOT NULL,
				severity varchar(16) NOT NULL DEFAULT 'unknown',
				raw_code varchar(255) NOT NULL DEFAULT '',
				object_id bigint(20) unsigned NOT NULL DEFAULT 0,
				object_kind varchar(8) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				KEY snapshot_issue (snapshot_id, issue_code),
				KEY snapshot_hash (snapshot_id, url_hash)
			) {$charset};"
		);

		dbDelta(
			'CREATE TABLE ' . self::links_table() . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				snapshot_id bigint(20) unsigned NOT NULL,
				from_url varchar(2048) NOT NULL,
				to_url varchar(2048) NOT NULL,
				pair_hash char(32) NOT NULL,
				to_status int(11) NOT NULL DEFAULT 0,
				anchor text NULL,
				nofollow tinyint(1) NOT NULL DEFAULT 0,
				is_internal tinyint(1) NOT NULL DEFAULT 0,
				from_object_id bigint(20) unsigned NOT NULL DEFAULT 0,
				from_object_kind varchar(8) NOT NULL DEFAULT '',
				checked_status int(11) NULL,
				checked_at datetime NULL,
				gsc_coverage varchar(255) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				KEY snapshot_pair (snapshot_id, pair_hash),
				KEY snapshot_object (snapshot_id, from_object_id)
			) {$charset};"
		);

		dbDelta(
			'CREATE TABLE ' . self::link_state_table() . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				pair_hash char(32) NOT NULL,
				provider varchar(32) NOT NULL DEFAULT '',
				from_url varchar(2048) NOT NULL,
				to_url varchar(2048) NOT NULL,
				to_status int(11) NOT NULL DEFAULT 0,
				anchor text NULL,
				nofollow tinyint(1) NOT NULL DEFAULT 0,
				is_internal tinyint(1) NOT NULL DEFAULT 0,
				from_object_id bigint(20) unsigned NOT NULL DEFAULT 0,
				from_object_kind varchar(8) NOT NULL DEFAULT '',
				first_seen datetime NOT NULL,
				last_seen datetime NOT NULL,
				first_snapshot_id bigint(20) unsigned NOT NULL DEFAULT 0,
				last_snapshot_id bigint(20) unsigned NOT NULL DEFAULT 0,
				resolved_at datetime NULL,
				resolved_by varchar(16) NOT NULL DEFAULT '',
				live_status int(11) NULL,
				live_error varchar(255) NOT NULL DEFAULT '',
				live_at datetime NULL,
				gsc_state varchar(255) NOT NULL DEFAULT '',
				gsc_at datetime NULL,
				marked_done_at datetime NULL,
				marked_done_by bigint(20) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY pair_hash (pair_hash),
				KEY resolved_at (resolved_at),
				KEY from_object_id (from_object_id)
			) {$charset};"
		);

		update_option( self::OPTION_DB_VERSION, self::DB_VERSION );
	}

	public static function maybe_upgrade(): void {
		$installed = (string) get_option( self::OPTION_DB_VERSION, '' );
		if ( self::DB_VERSION !== $installed ) {
			self::install();
			if ( '' !== $installed && version_compare( $installed, '1.1.0', '<' ) ) {
				LinkState::rebuild();
			}
		}
	}
}
