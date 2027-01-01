<?php
/**
 * Printable invoice page and invoice email.
 *
 * @package Helix
 */

namespace Helix\Features\Teams;

defined( 'ABSPATH' ) || exit;

/**
 * Renders a standalone, print-ready invoice (A4 / Letter, "Save as PDF" from the browser).
 * Admin copy: admin-post.php?action=helix_teams_invoice&id=N&_wpnonce=… (billing view permission).
 * Client copy: served by the portal with the client's token.
 */
final class Printer {

	/**
	 * Business details shown on invoices.
	 *
	 * @return array { name, email, address, tax_id, logo, accent, footer }
	 */
	public static function business() {
		$s     = Repo::settings();
		$brand = class_exists( '\Helix\Features\Agency\WhiteLabel' ) ? \Helix\Features\Agency\WhiteLabel::brand() : array();
		$name  = trim( (string) $s['business_name'] );
		if ( '' === $name ) {
			$name = ! empty( $brand['enabled'] ) && ! empty( $brand['name'] ) ? (string) $brand['name'] : (string) get_bloginfo( 'name' );
		}
		return array(
			'name'    => $name,
			'email'   => (string) $s['business_email'],
			'address' => (string) $s['business_address'],
			'tax_id'  => (string) $s['business_tax_id'],
			'logo'    => ! empty( $brand['logo'] ) ? (string) $brand['logo'] : '',
			'accent'  => ! empty( $brand['accent'] ) ? (string) $brand['accent'] : '',
			'footer'  => (string) $s['invoice_footer'],
		);
	}

	/**
	 * Nonce-protected admin URL of the printable invoice.
	 *
	 * @param int $id Invoice.
	 * @return string
	 */
	public static function admin_url( $id ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=helix_teams_invoice&id=' . (int) $id ), 'helix_teams_invoice_' . (int) $id );
	}

	/**
	 * admin-post handler.
	 *
	 * @return void
	 */
	public static function admin_print() {
		$id = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		check_admin_referer( 'helix_teams_invoice_' . $id );
		if ( ! Access::can( 'billing', 'view' ) ) {
			wp_die( esc_html__( 'Your Helix role does not allow viewing invoices.', 'helix' ), '', array( 'response' => 403 ) );
		}
		$invoice = Invoices::get( $id );
		if ( ! $invoice ) {
			wp_die( esc_html__( 'Invoice not found.', 'helix' ), '', array( 'response' => 404 ) );
		}
		nocache_headers();
		header( 'Content-Type: text/html; charset=UTF-8' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		echo self::document( $invoice, array( 'toolbar' => true ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
		exit;
	}

	/**
	 * Money helper (escaped).
	 *
	 * @param int    $minor    Minor.
	 * @param string $currency Currency.
	 * @return string
	 */
	private static function m( $minor, $currency ) {
		return esc_html( Calc::format( (int) $minor, $currency ) );
	}

	/**
	 * Status labels.
	 *
	 * @return array
	 */
	public static function status_labels() {
		return array(
			'draft'   => __( 'Draft', 'helix' ),
			'sent'    => __( 'Unpaid', 'helix' ),
			'paid'    => __( 'Paid', 'helix' ),
			'overdue' => __( 'Overdue', 'helix' ),
			'void'    => __( 'Void', 'helix' ),
		);
	}

	/**
	 * Date in the site's format.
	 *
	 * @param string|null $ymd Y-m-d.
	 * @return string
	 */
	private static function d( $ymd ) {
		if ( ! $ymd ) {
			return '—';
		}
		$ts = strtotime( $ymd . ' 12:00:00 UTC' );
		return $ts ? esc_html( wp_date( get_option( 'date_format' ), $ts, new \DateTimeZone( 'UTC' ) ) ) : esc_html( $ymd );
	}

	/**
	 * Inner invoice markup (escaped), shared by print view, portal and email.
	 *
	 * @param array $inv Full invoice.
	 * @return string
	 */
	public static function invoice_html( array $inv ) {
		$b      = self::business();
		$client = Clients::row( (int) $inv['client_id'] );
		$labels = self::status_labels();
		$cur    = (string) $inv['currency'];
		ob_start();
		?>
		<article class="hlx-inv" aria-labelledby="hlx-inv-title">
			<header class="hlx-inv__head">
				<div class="hlx-inv__from">
					<?php if ( $b['logo'] ) : ?>
						<img class="hlx-inv__logo" src="<?php echo esc_url( $b['logo'] ); ?>" alt="<?php echo esc_attr( $b['name'] ); ?>" />
					<?php else : ?>
						<p class="hlx-inv__brand"><?php echo esc_html( $b['name'] ); ?></p>
					<?php endif; ?>
					<?php if ( $b['address'] ) : ?>
						<p class="hlx-inv__addr"><?php echo nl2br( esc_html( $b['address'] ) ); ?></p>
					<?php endif; ?>
					<?php if ( $b['email'] ) : ?>
						<p class="hlx-inv__muted"><?php echo esc_html( $b['email'] ); ?></p>
					<?php endif; ?>
					<?php if ( $b['tax_id'] ) : ?>
						<p class="hlx-inv__muted"><?php echo esc_html( sprintf( /* translators: %s: tax id */ __( 'Tax ID: %s', 'helix' ), $b['tax_id'] ) ); ?></p>
					<?php endif; ?>
				</div>
				<div class="hlx-inv__meta">
					<h1 id="hlx-inv-title" class="hlx-inv__title"><?php esc_html_e( 'Invoice', 'helix' ); ?></h1>
					<p class="hlx-inv__number"><?php echo esc_html( $inv['number'] ); ?></p>
					<p class="hlx-inv__status is-<?php echo esc_attr( $inv['status'] ); ?>"><?php echo esc_html( isset( $labels[ $inv['status'] ] ) ? $labels[ $inv['status'] ] : $inv['status'] ); ?></p>
					<dl class="hlx-inv__dates">
						<dt><?php esc_html_e( 'Issued', 'helix' ); ?></dt><dd><?php echo self::d( $inv['issue_date'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></dd>
						<dt><?php esc_html_e( 'Due', 'helix' ); ?></dt><dd><?php echo self::d( $inv['due_date'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></dd>
					</dl>
				</div>
			</header>
			<section class="hlx-inv__to" aria-label="<?php esc_attr_e( 'Billed to', 'helix' ); ?>">
				<p class="hlx-inv__label"><?php esc_html_e( 'Billed to', 'helix' ); ?></p>
				<?php if ( $client ) : ?>
					<p class="hlx-inv__strong"><?php echo esc_html( $client['company'] ? $client['company'] : $client['name'] ); ?></p>
					<?php if ( $client['company'] ) : ?>
						<p><?php echo esc_html( $client['name'] ); ?></p>
					<?php endif; ?>
					<?php if ( $client['address'] ) : ?>
						<p class="hlx-inv__addr"><?php echo nl2br( esc_html( $client['address'] ) ); ?></p>
					<?php endif; ?>
					<?php if ( $client['email'] ) : ?>
						<p class="hlx-inv__muted"><?php echo esc_html( $client['email'] ); ?></p>
					<?php endif; ?>
					<?php if ( $client['tax_id'] ) : ?>
						<p class="hlx-inv__muted"><?php echo esc_html( sprintf( /* translators: %s: tax id */ __( 'Tax ID: %s', 'helix' ), $client['tax_id'] ) ); ?></p>
					<?php endif; ?>
				<?php endif; ?>
			</section>
			<table class="hlx-inv__items">
				<caption class="hlx-inv__sr"><?php esc_html_e( 'Invoice line items', 'helix' ); ?></caption>
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Description', 'helix' ); ?></th>
						<th scope="col" class="is-num"><?php esc_html_e( 'Qty', 'helix' ); ?></th>
						<th scope="col" class="is-num"><?php esc_html_e( 'Unit price', 'helix' ); ?></th>
						<th scope="col" class="is-num"><?php esc_html_e( 'Amount', 'helix' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( (array) $inv['items'] as $item ) : ?>
					<tr>
						<td><?php echo esc_html( $item['description'] ); ?></td>
						<td class="is-num"><?php echo esc_html( rtrim( rtrim( number_format( (float) $item['quantity'], 2, '.', ',' ), '0' ), '.' ) ); ?></td>
						<td class="is-num"><?php echo self::m( $item['unit_amount'], $cur ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
						<td class="is-num"><?php echo self::m( $item['line_total'], $cur ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<dl class="hlx-inv__totals">
				<dt><?php esc_html_e( 'Subtotal', 'helix' ); ?></dt><dd><?php echo self::m( $inv['subtotal'], $cur ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></dd>
				<?php if ( $inv['discount_total'] > 0 ) : ?>
					<dt><?php echo 'percent' === $inv['discount_type'] ? esc_html( sprintf( /* translators: %s: percent */ __( 'Discount (%s%%)', 'helix' ), rtrim( rtrim( number_format( $inv['discount_value'] / 100, 2 ), '0' ), '.' ) ) ) : esc_html__( 'Discount', 'helix' ); ?></dt><dd>-<?php echo self::m( $inv['discount_total'], $cur ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></dd>
				<?php endif; ?>
				<?php if ( $inv['tax_rate'] > 0 ) : ?>
					<dt><?php echo esc_html( sprintf( /* translators: %s: tax rate */ __( 'Tax (%s%%)', 'helix' ), rtrim( rtrim( number_format( (float) $inv['tax_rate'], 3 ), '0' ), '.' ) ) ); ?></dt><dd><?php echo self::m( $inv['tax_total'], $cur ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></dd>
				<?php endif; ?>
				<dt class="is-total"><?php esc_html_e( 'Total', 'helix' ); ?></dt><dd class="is-total"><?php echo self::m( $inv['total'], $cur ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></dd>
				<?php if ( $inv['paid_total'] > 0 ) : ?>
					<dt><?php esc_html_e( 'Paid', 'helix' ); ?></dt><dd>-<?php echo self::m( $inv['paid_total'], $cur ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></dd>
					<dt class="is-total"><?php esc_html_e( 'Balance due', 'helix' ); ?></dt><dd class="is-total"><?php echo self::m( max( 0, $inv['balance'] ), $cur ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></dd>
				<?php endif; ?>
			</dl>
			<?php if ( $inv['pay_url'] && in_array( $inv['status'], array( 'sent', 'overdue' ), true ) && $inv['balance'] > 0 ) : ?>
				<p class="hlx-inv__pay"><a class="hlx-inv__pay-btn" href="<?php echo esc_url( $inv['pay_url'] ); ?>" rel="noopener noreferrer" target="_blank"><?php esc_html_e( 'Pay now', 'helix' ); ?></a>
				<span class="hlx-inv__muted"><?php esc_html_e( 'Opens the secure payment page of our payment provider.', 'helix' ); ?></span></p>
			<?php endif; ?>
			<?php if ( $inv['notes'] ) : ?>
				<section class="hlx-inv__notes"><p class="hlx-inv__label"><?php esc_html_e( 'Notes', 'helix' ); ?></p><p><?php echo nl2br( esc_html( $inv['notes'] ) ); ?></p></section>
			<?php endif; ?>
			<?php if ( $b['footer'] ) : ?>
				<footer class="hlx-inv__footer"><?php echo nl2br( esc_html( $b['footer'] ) ); ?></footer>
			<?php endif; ?>
		</article>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Shared stylesheet (screen + print, light + dark). Values mirror the Helix tokens.
	 *
	 * @param string $accent Accent colour (validated hex) or ''.
	 * @return string
	 */
	public static function css( $accent = '' ) {
		$accent = sanitize_hex_color( $accent );
		$accent = $accent ? $accent : '#2f5bea';
		return ':root{--bg:#f6f7f9;--surface:#fff;--border:#e3e5ea;--text:#16181d;--text2:#454a55;--muted:#6b7180;--accent:' . $accent . ';--ok:#127a3e;--okbg:#e7f6ec;--warn:#9a5b00;--warnbg:#fdf3e1;--bad:#b42318;--badbg:#fdecea;--info:#1f5fbf;--infobg:#e8f0fd;color-scheme:light dark}'
			. '@media (prefers-color-scheme:dark){:root{--bg:#111215;--surface:#1a1c20;--border:#2c2f36;--text:#eceef2;--text2:#c3c7d0;--muted:#9aa0ad;--okbg:#10301d;--ok:#6fd19a;--warnbg:#382a0f;--warn:#f0b65a;--badbg:#3a1714;--bad:#ff8a80;--infobg:#132a4d;--info:#8db8ff}}'
			. '*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--text);font:15px/1.55 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;font-variant-numeric:tabular-nums}'
			. 'a{color:var(--accent)}a:focus-visible,button:focus-visible{outline:2px solid var(--accent);outline-offset:2px}'
			. '.hlx-inv{background:var(--surface);border:1px solid var(--border);border-radius:12px;padding:40px;max-width:860px;margin:24px auto}'
			. '.hlx-inv p{margin:0 0 4px}.hlx-inv__head{display:flex;justify-content:space-between;gap:24px;flex-wrap:wrap;margin-bottom:32px}'
			. '.hlx-inv__logo{max-height:56px;max-width:220px;display:block;margin-bottom:12px}.hlx-inv__brand{font-weight:600;font-size:18px}'
			. '.hlx-inv__meta{text-align:right}.hlx-inv__title{margin:0;font-size:28px;font-weight:600;letter-spacing:-.01em}.hlx-inv__number{color:var(--text2);font-weight:500}'
			. '.hlx-inv__status{display:inline-block;margin:8px 0!important;padding:2px 10px;border-radius:999px;font-size:13px;font-weight:600;background:var(--infobg);color:var(--info)}'
			. '.hlx-inv__status.is-paid{background:var(--okbg);color:var(--ok)}.hlx-inv__status.is-overdue{background:var(--badbg);color:var(--bad)}.hlx-inv__status.is-void,.hlx-inv__status.is-draft{background:var(--bg);color:var(--muted)}'
			. '.hlx-inv__dates{display:grid;grid-template-columns:auto auto;gap:2px 12px;justify-content:end;margin:0}.hlx-inv__dates dt{color:var(--muted)}.hlx-inv__dates dd{margin:0}'
			. '.hlx-inv__label{text-transform:uppercase;letter-spacing:.06em;font-size:12px;color:var(--muted);font-weight:600;margin-bottom:6px!important}.hlx-inv__strong{font-weight:600}'
			. '.hlx-inv__muted{color:var(--muted)}.hlx-inv__addr{color:var(--text2)}.hlx-inv__to{margin-bottom:28px}'
			. '.hlx-inv__items{width:100%;border-collapse:collapse;margin-bottom:20px}.hlx-inv__items th{text-align:left;font-size:12px;text-transform:uppercase;letter-spacing:.06em;color:var(--muted);border-bottom:1px solid var(--border);padding:8px 8px 8px 0}'
			. '.hlx-inv__items td{padding:12px 8px 12px 0;border-bottom:1px solid var(--border);vertical-align:top}.hlx-inv__items .is-num{text-align:right;white-space:nowrap}'
			. '.hlx-inv__totals{display:grid;grid-template-columns:1fr auto;gap:6px 24px;margin:0 0 24px auto;max-width:360px}.hlx-inv__totals dt{color:var(--text2)}.hlx-inv__totals dd{margin:0;text-align:right}'
			. '.hlx-inv__totals .is-total{font-weight:600;color:var(--text);font-size:16px;border-top:1px solid var(--border);padding-top:6px}'
			. '.hlx-inv__pay{display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin:8px 0 24px!important}.hlx-inv__pay-btn{display:inline-block;background:var(--accent);color:#fff;text-decoration:none;font-weight:600;padding:10px 18px;border-radius:8px}'
			. '.hlx-inv__notes{border-top:1px solid var(--border);padding-top:16px;margin-top:16px;color:var(--text2)}.hlx-inv__footer{margin-top:32px;color:var(--muted);font-size:13px;text-align:center}'
			. '.hlx-inv__sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}'
			. '.hlx-toolbar{max-width:860px;margin:24px auto 0;display:flex;gap:8px;justify-content:flex-end;padding:0 4px}.hlx-toolbar button,.hlx-toolbar a{font:inherit;font-weight:500;border:1px solid var(--border);background:var(--surface);color:var(--text);padding:8px 14px;border-radius:8px;cursor:pointer;text-decoration:none}'
			. '.hlx-toolbar .is-primary{background:var(--accent);border-color:var(--accent);color:#fff}'
			. '@media (max-width:640px){.hlx-inv{padding:20px;margin:12px;border-radius:8px}.hlx-inv__meta{text-align:left}.hlx-inv__dates{justify-content:start}.hlx-inv__items th:nth-child(3),.hlx-inv__items td:nth-child(3){display:none}}'
			. '@media print{:root{--bg:#fff;--surface:#fff;--text:#000;--text2:#222;--muted:#555;--border:#ccc}body{background:#fff;font-size:12pt}.hlx-toolbar,.hlx-noprint{display:none!important}.hlx-inv{border:0;margin:0;padding:0;max-width:none}.hlx-inv__pay-btn{border:1px solid #000;color:#000;background:none}@page{margin:16mm}}'
			. '@media (prefers-reduced-motion:reduce){*{transition:none!important;animation:none!important}}';
	}

	/**
	 * Full standalone document.
	 *
	 * @param array $inv  Full invoice.
	 * @param array $opts { toolbar: bool, back: url }.
	 * @return string
	 */
	public static function document( array $inv, array $opts = array() ) {
		// Standalone HTML exception: this method renders a complete invoice
		// document that is served directly to the browser (client portal) or
		// passed to a PDF writer. There is no enclosing WordPress page in
		// either code path, so wp_enqueue_style() / wp_add_inline_style() have
		// nowhere to attach to. Inline <style> is required here for the same
		// reason a printable PDF ships with its own style block.
		$b = self::business();
		ob_start();
		?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1" />
<meta name="robots" content="noindex, nofollow" />
<meta name="referrer" content="no-referrer" />
<title><?php echo esc_html( sprintf( /* translators: 1: invoice number, 2: business */ __( 'Invoice %1$s – %2$s', 'helix' ), $inv['number'], $b['name'] ) ); ?></title>
<style><?php echo self::css( $b['accent'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static CSS, hex validated. ?></style>
</head>
<body>
		<?php if ( ! empty( $opts['toolbar'] ) || ! empty( $opts['back'] ) ) : ?>
<nav class="hlx-toolbar" aria-label="<?php esc_attr_e( 'Invoice actions', 'helix' ); ?>">
			<?php if ( ! empty( $opts['back'] ) ) : ?>
		<a href="<?php echo esc_url( $opts['back'] ); ?>"><?php esc_html_e( 'Back to portal', 'helix' ); ?></a>
	<?php endif; ?>
	<button type="button" class="is-primary" onclick="window.print()"><?php esc_html_e( 'Print or save as PDF', 'helix' ); ?></button>
</nav>
		<?php endif; ?>
<main><?php echo self::invoice_html( $inv ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside. ?></main>
</body>
</html>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Email body: short personal message + the invoice.
	 *
	 * @param array  $inv     Full invoice.
	 * @param string $message Message (plain text).
	 * @return string
	 */
	public static function email_html( array $inv, $message ) {
		// Standalone HTML exception: this HTML is the body of an email sent
		// to the client. Email clients do not honour external stylesheets and
		// cannot run wp_enqueue_style(); all presentational CSS must be
		// inlined in the document for the invoice to render correctly.
		$b    = self::business();
		$intro = '' !== trim( $message ) ? $message : sprintf(
			/* translators: 1: invoice number, 2: amount, 3: due date */
			__( "Hello,\n\nPlease find invoice %1\$s for %2\$s below. It is due on %3\$s.\n\nThank you!", 'helix' ),
			$inv['number'],
			Calc::format( max( 0, (int) $inv['balance'] ), $inv['currency'] ),
			$inv['due_date']
		);
		return '<!DOCTYPE html><html><head><meta charset="utf-8" /><style>' . self::css( $b['accent'] ) . '</style></head><body>'
			. '<div class="hlx-inv" style="margin-bottom:0"><p>' . nl2br( esc_html( $intro ) ) . '</p></div>'
			. self::invoice_html( $inv ) . '</body></html>';
	}
}
