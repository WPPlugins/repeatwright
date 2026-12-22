<?php
/**
 * Weekly summary email body. Inline styles only, no images, no remote resources.
 *
 * @var array $v View values (plain strings, escaped here; *_html money values come from wc_price()).
 * @package Repeatwright
 */

defined( 'ABSPATH' ) || exit;

$repeatwright_td   = 'padding:8px 12px;border-bottom:1px solid #e5e7eb;font-size:14px;line-height:1.4;';
$repeatwright_link = 'color:#1d4ed8;text-decoration:underline;';
?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo esc_html( $v['heading'] ); ?></title>
</head>
<body style="margin:0;padding:0;background:#f3f4f6;color:#111827;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3f4f6;">
<tr><td align="center" style="padding:16px 8px;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#ffffff;border:1px solid #e5e7eb;border-radius:6px;">
<tr><td style="padding:20px 16px 8px;">
	<p style="margin:0 0 4px;font-size:13px;color:#4b5563;"><?php echo esc_html( $v['site'] ); ?></p>
	<h1 style="margin:0 0 6px;font-size:20px;line-height:1.3;color:#111827;"><?php echo esc_html( $v['heading'] ); ?></h1>
	<p style="margin:0;font-size:13px;color:#4b5563;"><?php echo esc_html( $v['period'] ); ?></p>
</td></tr>
<tr><td style="padding:8px 4px;">
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
	<?php foreach ( $v['lines'] as $repeatwright_line ) : ?>
		<tr>
			<td style="<?php echo esc_attr( $repeatwright_td ); ?>"><?php echo esc_html( $repeatwright_line[0] ); ?></td>
			<td style="<?php echo esc_attr( $repeatwright_td ); ?>text-align:right;white-space:nowrap;"><strong style="font-size:18px;"><?php echo esc_html( $repeatwright_line[1] ); ?></strong><br><span style="font-size:12px;color:#4b5563;"><?php echo esc_html( $repeatwright_line[2] ); ?></span></td>
		</tr>
	<?php endforeach; ?>
	<?php if ( '' !== $v['rate'] ) : ?>
		<tr>
			<td style="<?php echo esc_attr( $repeatwright_td ); ?>"><?php echo esc_html( $v['rate_label'] ); ?></td>
			<td style="<?php echo esc_attr( $repeatwright_td ); ?>text-align:right;"><strong><?php echo esc_html( $v['rate'] ); ?></strong></td>
		</tr>
	<?php endif; ?>
	<?php if ( '' !== $v['share'] ) : ?>
		<tr>
			<td style="<?php echo esc_attr( $repeatwright_td ); ?>"><?php esc_html_e( 'Revenue from returning customers', 'repeatwright' ); ?></td>
			<td style="<?php echo esc_attr( $repeatwright_td ); ?>text-align:right;"><strong><?php echo esc_html( $v['share'] ); ?></strong><br><span style="font-size:12px;color:#4b5563;">
			<?php
			echo wp_kses_post(
				sprintf(
					/* translators: 1: returning customers' revenue, 2: all revenue */
					__( '%1$s of %2$s', 'repeatwright' ),
					$v['ret_html'],
					$v['rev_html']
				)
			);
			?>
			</span></td>
		</tr>
	<?php endif; ?>
	</table>
</td></tr>
<?php if ( $v['focus'] ) : ?>
<tr><td style="padding:8px 16px;">
	<div style="background:#fef3c7;border-left:4px solid #b45309;padding:10px 12px;border-radius:4px;">
		<p style="margin:0 0 6px;font-size:14px;font-weight:bold;color:#78350f;"><?php esc_html_e( 'Worth acting on', 'repeatwright' ); ?></p>
		<?php foreach ( $v['focus'] as $repeatwright_f ) : ?>
			<p style="margin:0 0 4px;font-size:14px;color:#111827;"><a href="<?php echo esc_url( $repeatwright_f['url'] ); ?>" style="<?php echo esc_attr( $repeatwright_link ); ?>"><?php echo esc_html( $repeatwright_f['label'] ); ?></a>: <strong><?php echo esc_html( $repeatwright_f['count'] ); ?></strong><?php echo '' !== $repeatwright_f['change'] ? ' (' . esc_html( $repeatwright_f['change'] ) . ')' : ''; ?></p>
		<?php endforeach; ?>
	</div>
</td></tr>
<?php endif; ?>
<tr><td style="padding:8px 4px;">
	<h2 style="margin:8px 12px;font-size:15px;color:#111827;"><?php esc_html_e( 'Segments (change since last week)', 'repeatwright' ); ?></h2>
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
	<?php foreach ( $v['segments'] as $repeatwright_s ) : ?>
		<tr>
			<td style="<?php echo esc_attr( $repeatwright_td ); ?>"><?php echo esc_html( $repeatwright_s['label'] ); ?></td>
			<td style="<?php echo esc_attr( $repeatwright_td ); ?>text-align:right;"><?php echo esc_html( $repeatwright_s['count'] ); ?></td>
			<td style="<?php echo esc_attr( $repeatwright_td ); ?>text-align:right;color:#4b5563;width:56px;"><?php echo esc_html( $repeatwright_s['change'] ); ?></td>
		</tr>
	<?php endforeach; ?>
	</table>
</td></tr>
<tr><td style="padding:16px;">
	<p style="margin:0 0 12px;"><a href="<?php echo esc_url( $v['dashboard'] ); ?>" style="display:inline-block;background:#1d4ed8;color:#ffffff;text-decoration:none;padding:10px 16px;border-radius:4px;font-size:14px;"><?php esc_html_e( 'Open the dashboard', 'repeatwright' ); ?></a></p>
	<p style="margin:0;font-size:12px;line-height:1.5;color:#4b5563;"><?php esc_html_e( 'You get this email because the weekly summary is on in Repeatwright.', 'repeatwright' ); ?> <a href="<?php echo esc_url( $v['settings'] ); ?>" style="<?php echo esc_attr( $repeatwright_link ); ?>"><?php esc_html_e( 'Turn it off under Settings → Weekly summary.', 'repeatwright' ); ?></a></p>
</td></tr>
</table>
</td></tr>
</table>
</body>
</html>
