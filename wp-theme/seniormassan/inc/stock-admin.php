<?php
/**
 * Admin-sida: Lager (varulager) per tillbehör.
 *
 * Under Anmälningar → Lager. Visar lager, hur mycket som redan är bokat,
 * och hur mycket som är kvar — per produkt (och per färg för tillbehör som
 * har lager per variant, t.ex. bordsstrumpa). Lagret sparas i option
 * 'sm_addon_stock' (nyckel => heltal, eller '' för obegränsat).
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

/**
 * Lagerrader att visa/spara: en per produkt, eller en per variant.
 *
 * @return array<int,array{key:string,label:string,price:int}>
 */
function sm_stock_rows() {
	$rows = array();
	foreach ( sm_addons() as $a ) {
		if ( ! empty( $a['scales_with_booths'] ) ) {
			continue; // montermatta (per m²) – inget styckantal
		}
		if ( sm_addon_is_per_variant( $a['id'] ) && ! empty( $a['variants'] ) ) {
			foreach ( $a['variants'] as $v ) {
				$rows[] = array(
					'key'   => sm_addon_stock_key( $a['id'], $v ),
					'label' => $a['name'] . ' (' . $v . ')',
					'price' => (int) $a['price'],
				);
			}
		} else {
			$rows[] = array(
				'key'   => $a['id'],
				'label' => $a['name'],
				'price' => (int) $a['price'],
			);
		}
	}
	return $rows;
}

function sm_stock_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$rows = sm_stock_rows();

	$saved_notice = false;
	if ( isset( $_POST['sm_stock_save'] ) && check_admin_referer( 'sm_stock' ) ) {
		$incoming = wp_unslash( $_POST['sm_stock'] ?? array() );
		$stock    = array();
		foreach ( $rows as $r ) {
			$raw = isset( $incoming[ $r['key'] ] ) ? trim( (string) $incoming[ $r['key'] ] ) : '';
			$stock[ $r['key'] ] = ( $raw === '' ) ? '' : max( 0, (int) $raw );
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
			för obegränsat. I anmälningsformuläret syns ingen siffra — men antalet går inte att boka
			högre än kvar-saldot, och "Fåtal kvar" visas när det är under 5 kvar.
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
					<?php foreach ( $rows as $r ) :
						$stock = sm_get_addon_stock_by_key( $r['key'] ); // int|null
						$bk    = (int) ( $booked[ $r['key'] ] ?? 0 );
						$left  = ( $stock === null ) ? null : max( 0, $stock - $bk );
						?>
						<tr>
							<td><strong><?php echo esc_html( $r['label'] ); ?></strong>
								<span style="color:#646970;">(<?php echo (int) $r['price']; ?> kr/st)</span>
							</td>
							<td>
								<input type="number" min="0" step="1"
									name="sm_stock[<?php echo esc_attr( $r['key'] ); ?>]"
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
