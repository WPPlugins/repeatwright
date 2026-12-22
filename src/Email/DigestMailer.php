<?php
/**
 * Weekly summary email to the store owner.
 *
 * @package Repeatwright
 */

namespace Repeatwright\Email;

use Repeatwright\Admin\Menu;
use Repeatwright\Services\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Builds and sends the weekly summary: HTML with a plain-text alternative, inline styles only, no
 * remote images or tracking, counts and money totals only. Links lead into wp-admin.
 *
 * @since 1.1.0
 */
class DigestMailer {

	/**
	 * Segments highlighted as the ones to act on.
	 */
	const FOCUS = array( 'risk', 'cant_lose' );

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Plain-text body of the message being sent (read by the phpmailer_init callback).
	 *
	 * @var string
	 */
	private $alt_body = '';

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Recipients: the saved addresses, or the site admin email when none are saved; filtered, then
	 * cleaned again (malformed addresses dropped, each address once).
	 *
	 * @return string[]
	 */
	public function recipients(): array {
		$list = Settings::email_list( (string) $this->settings->get( 'digest_recipients', '' ) );
		if ( ! $list ) {
			$list = Settings::email_list( (string) get_option( 'admin_email', '' ) );
		}
		/**
		 * Filters the weekly summary recipients.
		 *
		 * @since 1.1.0
		 *
		 * @param string[] $list Email addresses.
		 */
		return Settings::email_list( apply_filters( 'repeatwright_digest_recipients', $list ) );
	}

	/**
	 * Subject, HTML and plain-text bodies for the digest data.
	 *
	 * @param array $data WeeklyDigest::data() output.
	 * @return array{subject:string,html:string,text:string}
	 */
	public function compose( array $data ): array {
		/**
		 * Filters the data the weekly summary email renders (WeeklyDigest::data() output).
		 *
		 * @since 1.1.0
		 *
		 * @param array $data Period, counts, rates, revenue and segments.
		 */
		$data    = (array) apply_filters( 'repeatwright_digest_data', $data );
		$site    = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
		$subject = sprintf(
			/* translators: 1: site name, 2: new customers, 3: returning customers */
			__( '[%1$s] Repeatwright weekly summary: %2$d new, %3$d returning customers', 'repeatwright' ),
			$site,
			(int) ( $data['new'] ?? 0 ),
			(int) ( $data['returning'] ?? 0 )
		);
		/**
		 * Filters the weekly summary subject.
		 *
		 * @since 1.1.0
		 *
		 * @param string $subject Subject.
		 * @param array  $data Digest data.
		 */
		$subject = (string) apply_filters( 'repeatwright_digest_subject', $subject, $data );
		$view    = $this->view( $data, $site );
		return array(
			'subject' => $subject,
			'html'    => $this->html( $view ),
			'text'    => $this->text( $view ),
		);
	}

	/**
	 * Send one message per recipient through wp_mail(). Returns how many were accepted.
	 *
	 * @param array    $data WeeklyDigest::data() output.
	 * @param string[] $recipients Recipients.
	 */
	public function send( array $data, array $recipients ): int {
		$message        = $this->compose( $data );
		$this->alt_body = $message['text'];
		add_action( 'phpmailer_init', array( $this, 'add_alt_body' ) );
		$sent = 0;
		foreach ( Settings::email_list( $recipients ) as $to ) {
			if ( wp_mail( $to, $message['subject'], $message['html'], array( 'Content-Type: text/html; charset=UTF-8' ) ) ) {
				++$sent;
			}
		}
		remove_action( 'phpmailer_init', array( $this, 'add_alt_body' ) );
		$this->alt_body = '';
		return $sent;
	}

	/**
	 * Attach the plain-text alternative while our message is being sent.
	 *
	 * @param object $phpmailer PHPMailer instance.
	 */
	public function add_alt_body( $phpmailer ): void {
		if ( '' !== $this->alt_body && property_exists( $phpmailer, 'AltBody' ) ) {
			$phpmailer->AltBody = $this->alt_body; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
		}
	}

	/**
	 * Admin URL of a Customer Insights tab.
	 *
	 * @param string $tab Tab.
	 * @param array  $args Extra query args.
	 */
	public static function tab_url( string $tab, array $args = array() ): string {
		return add_query_arg( array_merge( array( 'tab' => $tab ), $args ), admin_url( 'admin.php?page=' . Menu::SLUG ) );
	}

	/**
	 * Signed change ("+3", "-2", "0"), or '' when unknown.
	 *
	 * @param int|null $change Change.
	 */
	public static function change( $change ): string {
		if ( null === $change ) {
			return '';
		}
		$change = (int) $change;
		return $change > 0 ? '+' . number_format_i18n( $change ) : ( $change < 0 ? '-' . number_format_i18n( abs( $change ) ) : '0' );
	}

	/**
	 * Money as HTML (WooCommerce currency settings).
	 *
	 * @param float $amount Amount.
	 */
	private static function money_html( float $amount ): string {
		return function_exists( 'wc_price' ) ? wc_price( $amount ) : esc_html( number_format_i18n( $amount, 2 ) );
	}

	/**
	 * Money as plain text.
	 *
	 * @param float $amount Amount.
	 */
	private static function money_text( float $amount ): string {
		$text = html_entity_decode( wp_strip_all_tags( self::money_html( $amount ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( str_replace( "\xC2\xA0", ' ', $text ) );
	}

	/**
	 * A Y-m-d day in the site's date format.
	 *
	 * @param string $day Y-m-d.
	 */
	private static function day( string $day ): string {
		$d = \DateTimeImmutable::createFromFormat( '!Y-m-d', $day, wp_timezone() );
		return $d ? (string) wp_date( (string) get_option( 'date_format', 'Y-m-d' ), $d->getTimestamp() ) : $day;
	}

	/**
	 * Formatted values shared by both bodies (all plain strings; escaped when rendered as HTML).
	 *
	 * @param array  $data Digest data.
	 * @param string $site Site name.
	 */
	private function view( array $data, string $site ): array {
		$period   = (array) ( $data['period'] ?? array() );
		$new      = (int) ( $data['new'] ?? 0 );
		$ret      = (int) ( $data['returning'] ?? 0 );
		$prev_new = (int) ( $data['prev_new'] ?? 0 );
		$prev_ret = (int) ( $data['prev_returning'] ?? 0 );
		$rows     = array();
		$focus    = array();
		foreach ( (array) ( $data['segments'] ?? array() ) as $s ) {
			$row    = array(
				'key'    => (string) ( $s['key'] ?? '' ),
				'label'  => (string) ( $s['label'] ?? '' ),
				'count'  => number_format_i18n( (int) ( $s['count'] ?? 0 ) ),
				'change' => self::change( isset( $s['change'] ) ? (int) $s['change'] : null ),
				'url'    => self::tab_url( 'customers', array( 'segment' => (string) ( $s['key'] ?? '' ) ) ),
			);
			$rows[] = $row;
			if ( in_array( $row['key'], self::FOCUS, true ) ) {
				$focus[] = $row;
			}
		}
		$share = $data['returning_revenue_share'] ?? null;
		$rate  = $data['repeat_rate'] ?? null;
		return array(
			'site'       => $site,
			'heading'    => __( 'Repeatwright weekly summary', 'repeatwright' ),
			'period'     => sprintf(
				/* translators: 1: first day, 2: last day, 3: previous first day, 4: previous last day */
				__( '%1$s – %2$s (compared with %3$s – %4$s)', 'repeatwright' ),
				self::day( (string) ( $period['from'] ?? '' ) ),
				self::day( (string) ( $period['to'] ?? '' ) ),
				self::day( (string) ( $period['prev_from'] ?? '' ) ),
				self::day( (string) ( $period['prev_to'] ?? '' ) )
			),
			'lines'      => array(
				array(
					__( 'New customers', 'repeatwright' ),
					number_format_i18n( $new ),
					sprintf(
						/* translators: 1: previous number, 2: change */
						__( 'previous 7 days: %1$s, %2$s', 'repeatwright' ),
						number_format_i18n( $prev_new ),
						self::change( $new - $prev_new )
					),
				),
				array(
					__( 'Returning customers', 'repeatwright' ),
					number_format_i18n( $ret ),
					sprintf(
						/* translators: 1: previous number, 2: change */
						__( 'previous 7 days: %1$s, %2$s', 'repeatwright' ),
						number_format_i18n( $prev_ret ),
						self::change( $ret - $prev_ret )
					),
				),
			),
			'rate'       => null === $rate ? '' : number_format_i18n( (float) $rate, 1 ) . '%',
			'rate_label' => $this->settings->get( 'repeat_rate_window', true ) ? __( 'Repeat purchase rate (customers whose first order was in these 7 days)', 'repeatwright' ) : __( 'Repeat purchase rate (all customers)', 'repeatwright' ),
			'share'      => null === $share ? '' : number_format_i18n( (float) $share, 1 ) . '%',
			'ret_html'   => self::money_html( (float) ( $data['returning_revenue'] ?? 0 ) ),
			'rev_html'   => self::money_html( (float) ( $data['revenue'] ?? 0 ) ),
			'ret_text'   => self::money_text( (float) ( $data['returning_revenue'] ?? 0 ) ),
			'rev_text'   => self::money_text( (float) ( $data['revenue'] ?? 0 ) ),
			'segments'   => $rows,
			'focus'      => $focus,
			'dashboard'  => self::tab_url( 'overview' ),
			'settings'   => self::tab_url( 'settings' ),
		);
	}

	/**
	 * Plain-text body.
	 *
	 * @param array $v View.
	 */
	private function text( array $v ): string {
		$out   = array();
		$out[] = $v['heading'] . ' — ' . $v['site'];
		$out[] = $v['period'];
		$out[] = '';
		foreach ( $v['lines'] as $line ) {
			$out[] = sprintf( '%1$s: %2$s (%3$s)', $line[0], $line[1], $line[2] );
		}
		if ( '' !== $v['rate'] ) {
			$out[] = $v['rate_label'] . ': ' . $v['rate'];
		}
		if ( '' !== $v['share'] ) {
			/* translators: 1: returning customers' revenue, 2: all revenue, 3: percentage */
			$out[] = sprintf( __( 'Revenue from returning customers: %1$s of %2$s (%3$s)', 'repeatwright' ), $v['ret_text'], $v['rev_text'], $v['share'] );
		}
		if ( $v['focus'] ) {
			$out[] = '';
			$out[] = __( 'Worth acting on', 'repeatwright' );
			foreach ( $v['focus'] as $f ) {
				$out[] = sprintf( '%1$s: %2$s%3$s — %4$s', $f['label'], $f['count'], '' !== $f['change'] ? ' (' . $f['change'] . ')' : '', $f['url'] );
			}
		}
		$out[] = '';
		$out[] = __( 'Segments (change since last week)', 'repeatwright' );
		foreach ( $v['segments'] as $s ) {
			$out[] = sprintf( '%1$s: %2$s%3$s', $s['label'], $s['count'], '' !== $s['change'] ? ' (' . $s['change'] . ')' : '' );
		}
		$out[] = '';
		/* translators: %s: URL */
		$out[] = sprintf( __( 'Dashboard: %s', 'repeatwright' ), $v['dashboard'] );
		/* translators: %s: URL */
		$out[] = sprintf( __( 'You get this email because the weekly summary is on in Repeatwright. Turn it off under Settings → Weekly summary: %s', 'repeatwright' ), $v['settings'] );
		return implode( "\n", $out ) . "\n";
	}

	/**
	 * HTML body (template file, inline styles only).
	 *
	 * @param array $v View.
	 */
	private function html( array $v ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- read by the included template.
		ob_start();
		include REPEATWRIGHT_DIR . 'templates/emails/weekly-digest.php';
		return (string) ob_get_clean();
	}
}
