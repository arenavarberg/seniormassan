<?php
/**
 * Veckovis monterrapport via mejl (HTML) + admin-sida med hallkarta.
 *
 * Skickar varje måndag ett snyggt HTML-mejl med:
 *   - antal kvar att sälja (först) och antal sålda,
 *   - hur många som är kvar per typ (2×2, 2×3, 3×3, förening),
 *   - lista över lediga montrar (först) och sålda (sektionsvis),
 *   - de tre största bokningarna,
 *   - länk till hallkartan (admin) där lediga/sålda visas visuellt.
 *
 * Mottagare + förhandsgranskning + testutskick: Anmälningar → Veckorapport.
 * Schemat använder WP-Cron (körs vid trafik). För garanterad tid kan ett
 * riktigt server-cron peka på wp-cron.php.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const SM_REPORT_HOOK               = 'sm_weekly_booth_report';
const SM_REPORT_DEFAULT_RECIPIENTS = "camilla.bourdette@arenavarberg.se\ninfo@arenavarberg.se\ndaniel.andreasson@arenavarberg.se";

/* =====================================================================
 * Schemaläggning (WP-Cron)
 * ===================================================================== */

add_filter( 'cron_schedules', function ( $schedules ) {
	if ( ! isset( $schedules['weekly'] ) ) {
		$schedules['weekly'] = array( 'interval' => WEEK_IN_SECONDS, 'display' => 'En gång i veckan' );
	}
	return $schedules;
} );

add_action( 'after_setup_theme', 'sm_schedule_weekly_report' );
function sm_schedule_weekly_report() {
	if ( wp_next_scheduled( SM_REPORT_HOOK ) ) {
		return;
	}
	try {
		$dt = new DateTime( 'now', wp_timezone() );
		$dt->modify( 'next monday' );
		$dt->setTime( 8, 0, 0 );
		$first = $dt->getTimestamp();
	} catch ( Exception $e ) {
		$first = time() + DAY_IN_SECONDS;
	}
	wp_schedule_event( $first, 'weekly', SM_REPORT_HOOK );
}

add_action( SM_REPORT_HOOK, 'sm_send_weekly_booth_report' );

add_action( 'switch_theme', function () {
	wp_clear_scheduled_hook( SM_REPORT_HOOK );
} );

/* =====================================================================
 * Data
 * ===================================================================== */

function sm_booth_size_label( $size ) {
	$map = array( '2x2' => '2 × 2 m', '2x3' => '2 × 3 m', '3x3' => '3 × 3 m' );
	return $map[ $size ] ?? $size;
}

/**
 * Sammanställ monterstatus.
 *
 * @return array
 */
function sm_booth_report_data() {
	$all = array();
	foreach ( sm_booths() as $b ) {
		$all[] = $b['id'];
	}

	$sold      = array();
	$revenue   = 0;
	$reg_count = 0;
	$bookings  = array();

	$query = new WP_Query( array(
		'post_type'      => 'sm_registration',
		'post_status'    => array( 'publish', 'draft', 'pending' ),
		'posts_per_page' => -1,
		'fields'         => 'ids',
		'meta_query'     => array(
			array( 'key' => '_sm_status', 'value' => 'cancelled', 'compare' => '!=' ),
		),
	) );
	foreach ( $query->posts as $pid ) {
		$ids   = get_post_meta( $pid, '_sm_booths', true );
		$ids   = is_array( $ids ) ? $ids : array();
		$total = (int) get_post_meta( $pid, '_sm_total', true );
		if ( $ids ) {
			$sold = array_merge( $sold, $ids );
		}
		$revenue += $total;
		$reg_count++;
		$bookings[] = array(
			'company' => (string) get_post_meta( $pid, '_sm_company', true ),
			'total'   => $total,
			'booths'  => count( $ids ),
		);
	}

	$blocked = get_option( 'sm_blocked_booths', array() );
	$blocked = is_array( $blocked ) ? $blocked : array();

	$sold    = array_values( array_intersect( $all, array_unique( $sold ) ) );
	$blocked = array_values( array_intersect( $all, array_unique( $blocked ) ) );
	$taken   = array_unique( array_merge( $sold, $blocked ) );
	$free    = array_values( array_diff( $all, $taken ) );

	// Per typ (storlek + förening)
	$sold_set    = array_flip( $sold );
	$blocked_set = array_flip( $blocked );
	$by_type     = array();
	foreach ( sm_booths() as $b ) {
		$is_for = function_exists( 'sm_is_forening_booth' ) && sm_is_forening_booth( $b['id'] );
		$key    = $is_for ? 'forening' : $b['size'];
		$label  = $is_for ? 'Förening (N)' : sm_booth_size_label( $b['size'] );
		if ( ! isset( $by_type[ $key ] ) ) {
			$by_type[ $key ] = array( 'label' => $label, 'total' => 0, 'sold' => 0, 'free' => 0 );
		}
		$by_type[ $key ]['total']++;
		if ( isset( $sold_set[ $b['id'] ] ) ) {
			$by_type[ $key ]['sold']++;
		} elseif ( ! isset( $blocked_set[ $b['id'] ] ) ) {
			$by_type[ $key ]['free']++;
		}
	}

	// Tre största bokningarna (efter belopp)
	usort( $bookings, function ( $a, $b ) {
		return $b['total'] <=> $a['total'];
	} );
	$top = array_slice( $bookings, 0, 3 );

	return array(
		'all'       => $all,
		'sold'      => $sold,
		'blocked'   => $blocked,
		'free'      => $free,
		'revenue'   => $revenue,
		'reg_count' => $reg_count,
		'by_type'   => $by_type,
		'top'       => $top,
	);
}

/* =====================================================================
 * HTML-rapport
 * ===================================================================== */

/** Gruppera monter-ID per sektion som HTML-rader. */
function sm_booth_report_group_html( $ids ) {
	if ( empty( $ids ) ) {
		return '<div style="color:#8a8a8a;">(inga)</div>';
	}
	$by = array();
	foreach ( $ids as $id ) {
		$by[ substr( $id, 0, 1 ) ][] = $id;
	}
	ksort( $by );
	$out = '';
	foreach ( $by as $sec => $list ) {
		natsort( $list );
		$out .= '<div style="padding:3px 0; border-bottom:1px solid #f0ece3;">'
			. '<strong style="display:inline-block; min-width:26px; color:#094249;">' . esc_html( $sec ) . '</strong> '
			. '<span>' . esc_html( implode( ', ', $list ) ) . '</span></div>';
	}
	return $out;
}

/**
 * Hela rapportens HTML-kropp (självbärande div med inline-stilar, mejlsäker).
 */
function sm_booth_report_html() {
	$d     = sm_booth_report_data();
	$total = count( $d['all'] );
	$sold  = count( $d['sold'] );
	$free  = count( $d['free'] );
	$blk   = count( $d['blocked'] );
	$pct   = $total ? round( $sold / $total * 100 ) : 0;
	$nbsp  = "\u{00A0}";
	$map_url = admin_url( 'edit.php?post_type=sm_registration&page=sm-report' );

	ob_start();
	?>
	<div style="font-family: Arial, Helvetica, sans-serif; max-width:640px; margin:0 auto; color:#2a2a2a;">
		<div style="background:#094249; color:#ffffff; padding:22px 26px; border-radius:10px 10px 0 0;">
			<div style="font-size:12px; letter-spacing:0.15em; text-transform:uppercase; opacity:0.85;">Seniormässan · Arena Varberg</div>
			<div style="font-size:22px; font-weight:bold; margin-top:4px;">Monterstatus <?php echo esc_html( date_i18n( 'j F Y' ) ); ?></div>
		</div>

		<div style="border:1px solid #e6e2db; border-top:none; border-radius:0 0 10px 10px; padding:24px;">

			<!-- KPI: kvar först -->
			<table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse; margin-bottom:14px;">
				<tr>
					<td width="50%" valign="top" style="padding:14px; background:#eef4f3; border-radius:8px;">
						<div style="font-size:12px; text-transform:uppercase; letter-spacing:0.08em; color:#55706e;">Kvar att sälja</div>
						<div style="font-size:34px; font-weight:bold; color:#094249; line-height:1.1;"><?php echo (int) $free; ?></div>
						<div style="font-size:13px; color:#55706e;">av <?php echo (int) $total; ?> montrar</div>
					</td>
					<td width="12">&nbsp;</td>
					<td width="50%" valign="top" style="padding:14px; background:#f7efec; border-radius:8px;">
						<div style="font-size:12px; text-transform:uppercase; letter-spacing:0.08em; color:#9a5b4c;">Sålda</div>
						<div style="font-size:34px; font-weight:bold; color:#C6371D; line-height:1.1;"><?php echo (int) $sold; ?></div>
						<div style="font-size:13px; color:#9a5b4c;"><?php echo (int) $pct; ?>% av totalen</div>
					</td>
				</tr>
			</table>

			<!-- Progressbar -->
			<table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse; margin-bottom:16px;">
				<tr>
					<?php if ( $pct > 0 ) : ?><td bgcolor="#C6371D" style="height:14px; width:<?php echo (int) $pct; ?>%; font-size:0; line-height:0; border-radius:7px 0 0 7px;">&nbsp;</td><?php endif; ?>
					<?php if ( $pct < 100 ) : ?><td bgcolor="#e6e2db" style="height:14px; font-size:0; line-height:0; border-radius:<?php echo $pct > 0 ? '0 7px 7px 0' : '7px'; ?>;">&nbsp;</td><?php endif; ?>
				</tr>
			</table>

			<p style="font-size:14px; color:#555; margin:0 0 20px;">
				Antal anmälningar: <strong><?php echo (int) $d['reg_count']; ?></strong>
				&nbsp;·&nbsp; Bokat värde: <strong><?php echo esc_html( number_format( $d['revenue'], 0, ',', $nbsp ) ); ?> kr</strong>
				<?php if ( $blk ) : ?>&nbsp;·&nbsp; Blockerade: <strong><?php echo (int) $blk; ?></strong><?php endif; ?>
			</p>

			<!-- Kvar per typ -->
			<h3 style="font-size:16px; color:#094249; margin:0 0 8px;">Kvar per typ</h3>
			<table width="100%" cellpadding="8" cellspacing="0" style="border-collapse:collapse; margin-bottom:22px; font-size:14px;">
				<tr style="background:#f5f2ec;">
					<th align="left" style="padding:8px;">Typ</th>
					<th align="right" style="padding:8px;">Totalt</th>
					<th align="right" style="padding:8px;">Sålda</th>
					<th align="right" style="padding:8px; color:#094249;">Kvar</th>
				</tr>
				<?php foreach ( $d['by_type'] as $t ) : ?>
					<tr style="border-bottom:1px solid #eee;">
						<td style="padding:8px;"><?php echo esc_html( $t['label'] ); ?></td>
						<td align="right" style="padding:8px;"><?php echo (int) $t['total']; ?></td>
						<td align="right" style="padding:8px; color:#C6371D;"><?php echo (int) $t['sold']; ?></td>
						<td align="right" style="padding:8px; font-weight:bold; color:#094249;"><?php echo (int) $t['free']; ?></td>
					</tr>
				<?php endforeach; ?>
			</table>

			<!-- Länk till karta -->
			<p style="margin:0 0 22px;">
				<a href="<?php echo esc_url( $map_url ); ?>" style="display:inline-block; background:#094249; color:#fff; text-decoration:none; padding:11px 20px; border-radius:999px; font-weight:bold; font-size:14px;">Se hallkartan med lediga montrar →</a>
			</p>

			<!-- Kvar att sälja (först) -->
			<h3 style="font-size:16px; color:#094249; margin:0 0 8px;">Kvar att sälja (<?php echo (int) $free; ?>)</h3>
			<div style="font-size:14px; margin-bottom:22px;"><?php echo sm_booth_report_group_html( $d['free'] ); // phpcs:ignore ?></div>

			<!-- Sålda -->
			<h3 style="font-size:16px; color:#9a5b4c; margin:0 0 8px;">Sålda (<?php echo (int) $sold; ?>)</h3>
			<div style="font-size:14px; margin-bottom:22px;"><?php echo sm_booth_report_group_html( $d['sold'] ); // phpcs:ignore ?></div>

			<?php if ( $blk ) : ?>
				<h3 style="font-size:16px; color:#8a8a8a; margin:0 0 8px;">Blockerade (<?php echo (int) $blk; ?>)</h3>
				<div style="font-size:14px; margin-bottom:22px;"><?php echo sm_booth_report_group_html( $d['blocked'] ); // phpcs:ignore ?></div>
			<?php endif; ?>

			<!-- Tre största bokningarna -->
			<h3 style="font-size:16px; color:#094249; margin:0 0 8px;">Tre största bokningarna</h3>
			<?php if ( ! empty( $d['top'] ) ) : ?>
				<table width="100%" cellpadding="8" cellspacing="0" style="border-collapse:collapse; font-size:14px;">
					<tr style="background:#f5f2ec;">
						<th align="left" style="padding:8px;">Företag</th>
						<th align="right" style="padding:8px;">Montrar</th>
						<th align="right" style="padding:8px;">Belopp</th>
					</tr>
					<?php foreach ( $d['top'] as $t ) : ?>
						<tr style="border-bottom:1px solid #eee;">
							<td style="padding:8px;"><?php echo esc_html( $t['company'] !== '' ? $t['company'] : '—' ); ?></td>
							<td align="right" style="padding:8px;"><?php echo (int) $t['booths']; ?></td>
							<td align="right" style="padding:8px; font-weight:bold;"><?php echo esc_html( number_format( $t['total'], 0, ',', $nbsp ) ); ?> kr</td>
						</tr>
					<?php endforeach; ?>
				</table>
			<?php else : ?>
				<p style="color:#8a8a8a;">Inga bokningar ännu.</p>
			<?php endif; ?>

			<p style="font-size:12px; color:#8a8a8a; margin:24px 0 0; border-top:1px solid #eee; padding-top:14px;">
				Automatisk veckorapport från seniormassanvarberg.se. Hantera anmälningar i
				<a href="<?php echo esc_url( admin_url( 'edit.php?post_type=sm_registration' ) ); ?>" style="color:#094249;">WP-admin</a>.
			</p>
		</div>
	</div>
	<?php
	return ob_get_clean();
}

/* =====================================================================
 * Mottagare + utskick
 * ===================================================================== */

function sm_report_recipients() {
	$raw  = get_option( 'sm_report_recipients', SM_REPORT_DEFAULT_RECIPIENTS );
	$list = preg_split( '/[\s,]+/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY );
	return array_values( array_filter( $list, 'is_email' ) );
}

function sm_send_weekly_booth_report() {
	$to = sm_report_recipients();
	if ( empty( $to ) ) {
		return false;
	}
	$subject = 'Seniormässan – veckorapport montrar (' . date_i18n( 'Y-m-d' ) . ')';
	$body    = sm_booth_report_html();
	$headers = array(
		'Content-Type: text/html; charset=UTF-8',
		'From: Seniormässan – Arena Varberg <' . sm_mail_from_email() . '>',
		'Reply-To: ' . sm_booking_email(),
	);
	return wp_mail( $to, $subject, $body, $headers );
}

/* =====================================================================
 * Admin-sida: Anmälningar → Veckorapport
 * ===================================================================== */

add_action( 'admin_menu', function () {
	add_submenu_page(
		'edit.php?post_type=sm_registration',
		'Veckorapport',
		'Veckorapport',
		'manage_options',
		'sm-report',
		'sm_report_admin_page'
	);
} );

function sm_report_admin_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$notice = '';
	if ( isset( $_POST['sm_report_save'] ) && check_admin_referer( 'sm_report' ) ) {
		update_option( 'sm_report_recipients', sanitize_textarea_field( wp_unslash( $_POST['sm_report_recipients'] ?? '' ) ) );
		$notice = 'Mottagare sparade.';
	}
	if ( isset( $_POST['sm_report_send'] ) && check_admin_referer( 'sm_report' ) ) {
		$ok     = sm_send_weekly_booth_report();
		$notice = $ok
			? 'Testrapport skickad till: ' . implode( ', ', sm_report_recipients() )
			: 'Kunde inte skicka — kontrollera mottagarlistan och mejluppsättningen (SMTP).';
	}

	$recipients = get_option( 'sm_report_recipients', SM_REPORT_DEFAULT_RECIPIENTS );
	$next       = wp_next_scheduled( SM_REPORT_HOOK );
	$d          = sm_booth_report_data();
	$taken      = array_merge( $d['sold'], $d['blocked'] );
	?>
	<div class="wrap">
		<h1>Veckorapport</h1>

		<?php if ( $notice ) : ?>
			<div class="notice notice-success is-dismissible"><p><?php echo esc_html( $notice ); ?></p></div>
		<?php endif; ?>

		<p style="max-width:760px;">
			Ett HTML-mejl med monterstatus skickas automatiskt <strong>en gång i veckan</strong> till mottagarna nedan.
			<?php if ( $next ) : ?>Nästa utskick: <strong><?php echo esc_html( date_i18n( 'l j F H:i', $next ) ); ?></strong>.<?php endif; ?>
		</p>

		<form method="post">
			<?php wp_nonce_field( 'sm_report' ); ?>
			<h2 class="title">Mottagare</h2>
			<p class="description">En mejladress per rad (eller kommaseparerat).</p>
			<p><textarea name="sm_report_recipients" rows="4" style="width:100%; max-width:520px; font-family:monospace;"><?php echo esc_textarea( $recipients ); ?></textarea></p>
			<p>
				<button type="submit" name="sm_report_save" value="1" class="button button-primary">Spara mottagare</button>
				<button type="submit" name="sm_report_send" value="1" class="button" style="margin-left:8px;">Skicka testrapport nu</button>
			</p>
		</form>

		<h2 class="title" style="margin-top:28px;">Hallkarta — lediga (färgade) &amp; sålda (grå)</h2>
		<div style="max-width:960px; background:#fff; border:1px solid #c3c4c7; border-radius:6px; padding:12px;">
			<?php get_template_part( 'template-parts/booth-map', null, array( 'booked_ids' => $taken ) ); ?>
		</div>

		<h2 class="title" style="margin-top:28px;">Förhandsgranskning av mejlet</h2>
		<div style="max-width:700px; background:#faf7f2; border:1px solid #c3c4c7; border-radius:6px; padding:16px;">
			<?php echo sm_booth_report_html(); // phpcs:ignore ?>
		</div>
	</div>
	<?php
}
