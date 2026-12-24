<?php
/**
 * Activation and schema upgrades.
 *
 * @package Trade_Dispatch
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates custom tables and default options.
 */
class TRDSP_Activator {

	/**
	 * Run on plugin activation.
	 */
	public static function activate() {
		self::create_tables();
		add_option(
			'trdsp_settings',
			array(
				'delete_data_on_uninstall' => false,
				'notify_email'             => '',
				'business_name'            => '',
				'booking_hours_hint'       => '',
				'booking_open'             => '',
				'booking_close'            => '',
				'booking_days'             => array(),
			),
			'',
			false
		);
		add_option( 'trdsp_db_version', TRDSP_DB_VERSION );
		if ( ! wp_next_scheduled( 'trdsp_cron_recurring_jobs' ) ) {
			wp_schedule_event( time(), 'daily', 'trdsp_cron_recurring_jobs' );
		}
		TRDSP_Roles::register();
	}

	/**
	 * Create or upgrade custom tables with dbDelta.
	 */
	public static function create_tables() {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();
		$customers       = $wpdb->prefix . 'trdsp_customers';
		$jobs            = $wpdb->prefix . 'trdsp_jobs';
		$estimates       = $wpdb->prefix . 'trdsp_estimates';
		$notes           = $wpdb->prefix . 'trdsp_job_notes';
		$services        = $wpdb->prefix . 'trdsp_services';

		$sql = "CREATE TABLE {$customers} (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			wp_user_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
			name varchar(191) NOT NULL DEFAULT '',
			email varchar(191) NOT NULL DEFAULT '',
			phone varchar(50) NOT NULL DEFAULT '',
			address_1 varchar(191) NOT NULL DEFAULT '',
			city varchar(100) NOT NULL DEFAULT '',
			state varchar(100) NOT NULL DEFAULT '',
			postcode varchar(20) NOT NULL DEFAULT '',
			notes longtext NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY email (email),
			KEY wp_user_id (wp_user_id)
		) {$charset_collate};

		CREATE TABLE {$jobs} (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			customer_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
			assigned_user_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
			service_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
			title varchar(191) NOT NULL DEFAULT '',
			status varchar(32) NOT NULL DEFAULT 'scheduled',
			scheduled_at datetime NULL,
			address_1 varchar(191) NOT NULL DEFAULT '',
			city varchar(100) NOT NULL DEFAULT '',
			state varchar(100) NOT NULL DEFAULT '',
			postcode varchar(20) NOT NULL DEFAULT '',
			gate_notes text NULL,
			hazard_notes text NULL,
			office_brief text NULL,
			recurrence varchar(32) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY customer_id (customer_id),
			KEY assigned_user_id (assigned_user_id),
			KEY status (status),
			KEY scheduled_at (scheduled_at)
		) {$charset_collate};

		CREATE TABLE {$estimates} (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			customer_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
			job_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
			title varchar(191) NOT NULL DEFAULT '',
			amount decimal(12,2) NOT NULL DEFAULT 0.00,
			status varchar(32) NOT NULL DEFAULT 'draft',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY customer_id (customer_id),
			KEY job_id (job_id)
		) {$charset_collate};

		CREATE TABLE {$notes} (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			job_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
			user_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
			note longtext NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY job_id (job_id)
		) {$charset_collate};

		CREATE TABLE {$services} (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			name varchar(191) NOT NULL DEFAULT '',
			description text NOT NULL,
			default_minutes int(11) UNSIGNED NOT NULL DEFAULT 60,
			default_amount decimal(12,2) NOT NULL DEFAULT 0.00,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id)
		) {$charset_collate};";

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		dbDelta( $sql );

		self::maybe_backfill_portal_user_links();

		update_option( 'trdsp_db_version', TRDSP_DB_VERSION );
	}

	/**
	 * One-time: link existing Customer-role demo/office accounts created before wp_user_id.
	 */
	protected static function maybe_backfill_portal_user_links() {
		if ( get_option( 'trdsp_portal_uid_backfill_v1' ) ) {
			return;
		}
		if ( ! class_exists( 'TRDSP_Customers' ) ) {
			return;
		}
		$users = get_users(
			array(
				'role__in' => array( 'trdsp_customer' ),
				'fields'   => array( 'ID', 'user_email' ),
			)
		);
		foreach ( $users as $user ) {
			if ( ! $user instanceof WP_User ) {
				continue;
			}
			$uid = (int) $user->ID;
			if ( $uid < 1 || TRDSP_Customers::get_by_user_id( $uid ) ) {
				continue;
			}
			$customer = TRDSP_Customers::get_by_email( (string) $user->user_email );
			if ( ! $customer || (int) ( $customer['wp_user_id'] ?? 0 ) > 0 ) {
				continue;
			}
			TRDSP_Customers::link_wp_user( (int) $customer['id'], $uid );
		}
		update_option( 'trdsp_portal_uid_backfill_v1', '1', true );
	}
}
