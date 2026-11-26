<?php
/**
 * Database schema.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Creates and upgrades the plugin tables.
 */
class Schema {

	const VERSION = '1.0.0';
	const OPTION  = 'repeatwright_db_version';

	/**
	 * Fully-qualified table name.
	 *
	 * @param string $name Short name (customers, products, coupons, months, segments, members, emails, email_log, cohorts).
	 */
	public static function table( string $name ): string {
		global $wpdb;
		$map = array(
			'customers' => 'repeatwright_customers',
			'products'  => 'repeatwright_customer_products',
			'coupons'   => 'repeatwright_customer_coupons',
			'months'    => 'repeatwright_customer_months',
			'segments'  => 'repeatwright_segments',
			'members'   => 'repeatwright_segment_members',
			'emails'    => 'repeatwright_emails',
			'email_log' => 'repeatwright_email_log',
			'cohorts'   => 'repeatwright_cohorts',
		);
		return $wpdb->prefix . ( $map[ $name ] ?? 'repeatwright_' . $name );
	}

	/**
	 * All table names.
	 *
	 * @return string[]
	 */
	public static function tables(): array {
		return array_map( array( __CLASS__, 'table' ), array( 'customers', 'products', 'coupons', 'months', 'segments', 'members', 'emails', 'email_log', 'cohorts' ) );
	}

	/**
	 * Create/upgrade tables.
	 */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$collate = $wpdb->get_charset_collate();
		$c       = self::table( 'customers' );
		$p       = self::table( 'products' );
		$cp      = self::table( 'coupons' );
		$m       = self::table( 'months' );
		$s       = self::table( 'segments' );
		$sm      = self::table( 'members' );
		$e       = self::table( 'emails' );
		$el      = self::table( 'email_log' );
		$co      = self::table( 'cohorts' );
		$sql     = "CREATE TABLE {$c} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NULL,
  email VARCHAR(191) NOT NULL,
  first_name VARCHAR(100) NULL,
  last_name VARCHAR(100) NULL,
  country CHAR(2) NULL,
  first_order_at DATETIME NULL,
  last_order_at DATETIME NULL,
  orders INT UNSIGNED NOT NULL DEFAULT 0,
  refunds INT UNSIGNED NOT NULL DEFAULT 0,
  total_spent DECIMAL(19,4) NOT NULL DEFAULT 0,
  aov DECIMAL(19,4) NOT NULL DEFAULT 0,
  days_since_last INT UNSIGNED NULL,
  avg_days_between DECIMAL(8,2) NULL,
  r_score TINYINT UNSIGNED NULL,
  f_score TINYINT UNSIGNED NULL,
  m_score TINYINT UNSIGNED NULL,
  segment VARCHAR(30) NULL,
  top_product_id BIGINT UNSIGNED NULL,
  top_category_id BIGINT UNSIGNED NULL,
  source VARCHAR(60) NULL,
  currency CHAR(3) NULL,
  mixed_currency TINYINT(1) NOT NULL DEFAULT 0,
  marketing_optin TINYINT(1) NULL,
  unsubscribed TINYINT(1) NOT NULL DEFAULT 0,
  tags VARCHAR(255) NULL,
  notes LONGTEXT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY email (email),
  KEY user (user_id),
  KEY segment (segment),
  KEY spent (total_spent),
  KEY last_order (last_order_at),
  KEY first_order (first_order_at),
  KEY country (country),
  KEY orders (orders)
) {$collate};
CREATE TABLE {$p} (
  customer_id BIGINT UNSIGNED NOT NULL,
  product_id BIGINT UNSIGNED NOT NULL,
  qty INT UNSIGNED NOT NULL DEFAULT 0,
  last_at DATETIME NOT NULL,
  PRIMARY KEY  (customer_id, product_id),
  KEY product (product_id)
) {$collate};
CREATE TABLE {$cp} (
  customer_id BIGINT UNSIGNED NOT NULL,
  coupon_code VARCHAR(100) NOT NULL,
  uses INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY  (customer_id, coupon_code(60)),
  KEY coupon (coupon_code(60))
) {$collate};
CREATE TABLE {$m} (
  customer_id BIGINT UNSIGNED NOT NULL,
  ym CHAR(7) NOT NULL,
  orders INT UNSIGNED NOT NULL DEFAULT 0,
  revenue DECIMAL(19,4) NOT NULL DEFAULT 0,
  PRIMARY KEY  (customer_id, ym),
  KEY ym (ym)
) {$collate};
CREATE TABLE {$s} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(100) NOT NULL,
  kind VARCHAR(10) NOT NULL DEFAULT 'custom',
  rules LONGTEXT NULL,
  last_count INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY  (id),
  KEY kind (kind)
) {$collate};
CREATE TABLE {$sm} (
  segment_id BIGINT UNSIGNED NOT NULL,
  customer_id BIGINT UNSIGNED NOT NULL,
  entered_at DATETIME NOT NULL,
  PRIMARY KEY  (segment_id, customer_id),
  KEY customer (customer_id)
) {$collate};
CREATE TABLE {$e} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  segment_id BIGINT UNSIGNED NULL,
  subject VARCHAR(255) NOT NULL,
  body LONGTEXT NULL,
  coupon_code VARCHAR(100) NULL,
  status VARCHAR(12) NOT NULL DEFAULT 'draft',
  total INT UNSIGNED NOT NULL DEFAULT 0,
  sent INT UNSIGNED NOT NULL DEFAULT 0,
  failed INT UNSIGNED NOT NULL DEFAULT 0,
  skipped INT UNSIGNED NOT NULL DEFAULT 0,
  recipients LONGTEXT NULL,
  scheduled_at DATETIME NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY  (id),
  KEY status (status),
  KEY scheduled (scheduled_at)
) {$collate};
CREATE TABLE {$el} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  email_id BIGINT UNSIGNED NOT NULL,
  customer_id BIGINT UNSIGNED NOT NULL,
  status VARCHAR(10) NOT NULL,
  reason VARCHAR(100) NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY  (id),
  KEY email (email_id),
  KEY customer (customer_id),
  KEY created (created_at)
) {$collate};
CREATE TABLE {$co} (
  cohort_month CHAR(7) NOT NULL,
  month_offset TINYINT UNSIGNED NOT NULL,
  customers INT UNSIGNED NOT NULL DEFAULT 0,
  revenue DECIMAL(19,4) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  PRIMARY KEY  (cohort_month, month_offset)
) {$collate};";
		dbDelta( $sql );
		update_option( self::OPTION, self::VERSION, true );
	}

	/**
	 * Upgrade when the stored version differs.
	 */
	public static function maybe_upgrade(): void {
		if ( get_option( self::OPTION ) !== self::VERSION ) {
			self::install();
		}
	}
}
