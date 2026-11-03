<?php
/**
 * Admin-sida: Lager (varulager) per tillbehör.
 *
 * Under Anmälningar → Lager. Visar lager, hur mycket som redan är bokat,
 * och hur mycket som är kvar — per tillbehör. Lagret sparas i option
 * 'sm_addon_stock' (id => heltal, eller '' för obegränsat).
 *
 * Montermattan (skalar per m²) har inget styckantal och listas inte här.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function sm_stock_menu() {
	add_submenu_page(
		'edit.php?post_type=sm_registration',
		'Lager',
		'Lager',
		'manage_options',
		'sm-stock',
		'sm_stock_page'
	);
}
add_action( 'admin_menu', 'sm_stock_menu' );

function sm_stock_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	// Bara räknebara tillbehör (ej montermatta som skalar per m²).
	$countable = array_filter( sm_addons(), function ( $a ) {
		return empty( $a['scales_with_booths'] );
	} );

	$saved_notice = false;
	if ( isset( $_POST['sm_stock_save'] ) && check_admin_referer( 'sm_stock' ) ) {
		$incoming = wp_unslash( $_POST['sm_stock'] ?? array() );
		$stock    = array();
		foreach ( $countable as $a ) {
			$raw = isset( $incoming[ $a['id'] ] ) ? trim( (string) $incoming[ $a['id'] ] ) : '';
			// Tom = obegränsat; annars heltal ≥ 0.
			$stock[ $a['id'] ] = ( $raw === '' ) ? '' : max( 0, (int) $raw );
		}
		update_option( 'sm_addon_stock', $stock );
		$saved_notice = true;
	}

	$booked = sm_addon_booked_counts();
	?>
	<div class="wrap">
		<h1>Lager</h1>

		<?php if ( $saved_notice ) : ?>
			<div class="notice notice-success is-dismissible"><p>Lagret sparat.</p></div>
		<?php endif; ?>

		<p style="max-width:760px;">
			Ange hur många ni har av varje tillbehör. <strong>Kvar</strong> räknas automatiskt som
			lager minus det som redan är bokat (ej avbokade anmälningar). Lämna fältet <strong>tomt</strong>
			för obegränsat (ingen gräns). I anmälningsformuläret visas "X kvar" och antalet går inte att
			boka högre än kvar-saldot.
		</p>

		<form method="post">
			<?php wp_nonce_field( 'sm_stock' ); ?>
			<table class="widefat striped" style="max-width:720px; margin-top:12px;">
				<thead>
					<tr>
						<th>Produkt</th>
						<th style="width:140px;">Lager (antal)</th>
						<th style="width:90px; text-align:right;">Bokat</th>
						<th style="width:90px; text-align:right;">Kvar</th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $countable as $a ) :
						$stock = sm_get_addon_stock( $a['id'] ); // int|null
						$bk    = (int) ( $booked[ $a['id'] ] ?? 0 );
						$left  = ( $stock === null ) ? null : max( 0, $stock - $bk );
						?>
						<tr>
							<td><strong><?php echo esc_html( $a['name'] ); ?></strong>
								<span style="color:#646970;">(<?php echo esc_html( $a['price'] ); ?> kr/st)</span>
							</td>
							<td>
								<input type="number" min="0" step="1"
									name="sm_stock[<?php echo esc_attr( $a['id'] ); ?>]"
									value="<?php echo $stock === null ? '' : (int) $stock; ?>"
									placeholder="obegränsat"
									style="width:110px;">
							</td>
							<td style="text-align:right;"><?php echo (int) $bk; ?></td>
							<td style="text-align:right; font-weight:700; color:<?php echo ( $left !== null && $left <= 0 ) ? '#c0392b' : 'inherit'; ?>;">
								<?php echo $left === null ? '∞' : (int) $left; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<p>
				<button type="submit" name="sm_stock_save" value="1" class="button button-primary">Spara lager</button>
			</p>
		</form>
	</div>
	<?php
}
