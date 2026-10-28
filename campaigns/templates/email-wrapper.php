<?php
/**
 * Outer email shell. Loaded by Template_Renderer::render() with three vars
 * in scope: $body (the merged & block-rendered HTML), $subject, $preheader.
 *
 * Inline styles only — email clients (Outlook in particular) don't reliably
 * support <style> blocks. A `<style>` block is kept in <head> for the few
 * clients that do, and the same rules are repeated inline on the relevant
 * elements.
 *
 * Themes / integrators can replace this entire template by hooking the
 * `emerge_campaigns_email_wrapper` filter from Template_Renderer.
 *
 * @var string $body
 * @var string $subject
 * @var string $preheader
 */

defined( 'ABSPATH' ) || exit;
?><!doctype html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
	<meta charset="<?php echo esc_attr( get_bloginfo( 'charset' ) ); ?>" />
	<meta name="viewport" content="width=device-width,initial-scale=1" />
	<meta name="x-apple-disable-message-reformatting" />
	<meta http-equiv="X-UA-Compatible" content="IE=edge" />
	<title><?php echo esc_html( $subject ); ?></title>
	<style>
		body { margin: 0; padding: 0; background: #f4f5f7; }
		table { border-collapse: collapse; }
		img { border: 0; line-height: 100%; outline: none; text-decoration: none; max-width: 100%; height: auto; }
		a { color: #2563eb; }
		.emerge-shell { background: #f4f5f7; padding: 24px 0; }
		.emerge-inner { background: #ffffff; max-width: 600px; margin: 0 auto; border-radius: 6px; }
		.emerge-body { padding: 32px 32px 16px; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; font-size: 16px; line-height: 1.6; color: #1f2937; }
		.emerge-footer { padding: 16px 32px 8px; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; font-size: 12px; line-height: 1.5; color: #6b7280; text-align: center; }
		.emerge-footer a { color: #6b7280; }
		.emerge-badge { padding: 12px 32px 28px; border-top: 1px solid #edeef0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; font-size: 11px; line-height: 1.5; color: #9ca3af; text-align: center; }
		.emerge-badge a { color: #9ca3af; text-decoration: underline; }
	</style>
</head>
<body style="margin:0; padding:0; background:#f4f5f7;">
	<?php if ( '' !== $preheader ) : ?>
		<div style="display:none; max-height:0; overflow:hidden; mso-hide:all; font-size:1px; line-height:1px; color:#f4f5f7;">
			<?php echo esc_html( $preheader ); ?>
		</div>
	<?php endif; ?>

	<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" class="emerge-shell" style="background:#f4f5f7; padding:24px 0;">
		<tr>
			<td align="center">
				<table role="presentation" width="600" cellspacing="0" cellpadding="0" border="0" class="emerge-inner" style="background:#ffffff; max-width:600px; margin:0 auto; border-radius:6px;">
					<tr>
						<td class="emerge-body" style="padding:32px 32px 16px; font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif; font-size:16px; line-height:1.6; color:#1f2937;">
							<?php echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $body is built by Template_Renderer from filtered post content + escaped merge tag values. ?>
						</td>
					</tr>
					<tr>
						<td class="emerge-footer" style="padding:16px 32px 8px; font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif; font-size:12px; line-height:1.5; color:#6b7280; text-align:center;">
							<a href="{{view_in_browser_url}}" style="color:#6b7280;"><?php esc_html_e( 'View in browser', 'emerge-mail' ); ?></a>
							&nbsp;·&nbsp;
							<a href="{{unsubscribe_url}}" style="color:#6b7280;"><?php esc_html_e( 'Unsubscribe', 'emerge-mail' ); ?></a>
							<br />
							&copy; {{current_year}} {{site_name}}
						</td>
					</tr>
				</table>
			</td>
		</tr>
	</table>
	{{tracking_pixel}}
</body>
</html>
