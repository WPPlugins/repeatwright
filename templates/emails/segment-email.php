<?php
/**
 * Segment email body (wrapped by the WooCommerce email template).
 *
 * @var string $body Rendered body HTML (already sanitised).
 * @package Repeatwright
 */

defined( 'ABSPATH' ) || exit;

echo wp_kses_post( $body );
