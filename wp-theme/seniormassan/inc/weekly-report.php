<?php
/**
 * Veckovis monterrapport via mejl.
 *
 * Skickar varje måndag ett mejl med antal sålda montrar, hur många som är
 * kvar, och vilka montrar som är sålda/lediga (grupperat per sektion).
 * Mottagare redigeras under Anmälningar → Veckorapport. Där finns även en
 * förhandsgranskning och en knapp för att skicka ett test direkt.
 *
 * Schemat använder WP-Cron (körs när sajten får trafik). För garanterad
 * leverans kan ett riktigt server-cron peka på wp-cron.php.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const SM_REPORT_HOOK                = 'sm_weekly_booth_report';
const SM_REPORT_DEFAULT_RECIPIENTS  = "camilla.bourdette@arenavarberg.se\ninfo@arenavarberg.se\ndaniel.andreasson@arenavarberg.se";

/* =====================================================================
 * Schemaläggning (WP-Cron)
 * ===================================================================== */

// Säkerställ att "weekly" finns som intervall (finns i WP 5.4+, men var säker).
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
	// Första körning: nästa måndag 08:00 lokal tid.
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

// Städa bort schemat om temat byts.
add_action( 'switch_theme', function () {
	wp_clear_scheduled_hook( SM_REPORT_HOOK );
} );

/* =====================================================================
 * Data + rapporttext
 * ===================================================================== */

/**
 * Sammanställ monterstatus.
 *
 * @return array{all:string[],sold:string[],blocked:string[],free:string[],revenue:int,reg_count:int}
 */
function sm_booth_report_data() {
	$all = array();
	foreach ( sm_booths() as $b ) {
		$all[] = $b['id'];
	}

	$sold      = array();
	$revenue   = 0;
	$reg_count = 0;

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
		$ids = get_post_meta( $pid, '_sm_booths', true );
		if ( is_array( $ids ) && $ids ) {
			$sold = array_merge( $sold, $ids );
		}
		$revenue += (int) get_post_meta( $pid, '_sm_total', true );
		$reg_count++;
	}

	$blocked = get_option( 'sm_blocked_booths', array() );
	$blocked = is_array( $blocked ) ? $blocked : array();

	// Begränsa till montrar som faktiskt finns, och ta bort dubbletter.
	$sold    = array_values( array_intersect( $all, array_unique( $sold ) ) );
	$blocked = array_values( array_intersect( $all, array_unique( $blocked ) ) );
	$taken   = array_unique( array_merge( $sold, $blocked ) );
	$free    = array_values( array_diff( $all, $taken ) );

	return array(
		'all'       => $all,
		'sold'      => $sold,
		'blocked'   => $blocked,
		'free'      => $free,
		'revenue'   => $revenue,
		'reg_count' => $reg_count,
	);
}

/**
 * Gruppera monter-ID per sektion (A, B, …) för läsbar lista.
 */
function sm_booth_report_group( $ids ) {
	if ( empty( $ids ) ) {
		return '  (inga)';
	}
	$by = array();
	foreach ( $ids as $id ) {
		$by[ substr( $id, 0, 1 ) ][] = $id;
	}
	ksort( $by );
	$out = array();
	foreach ( $by as $sec => $list ) {
		natsort( $list );
		$out[] = '  ' . $sec . ': ' . implode( ', ', $list );
	}
	return implode( "\n", $out );
}

/**
 * Bygg själva rapporttexten (ren text).
 */
function sm_booth_report_text() {
	$d     = sm_booth_report_data();
	$total = count( $d['all'] );
	$sold  = count( $d['sold'] );
	$free  = count( $d['free'] );
	$blk   = count( $d['blocked'] );
	$pct   = $total ? round( $sold / $total * 100 ) : 0;
	$nbsp  = "\u{00A0}";

	$l   = array();
	$l[] = 'SENIORMÄSSAN – MONTERSTATUS ' . date_i18n( 'Y-m-d' );
	$l[] = str_repeat( '=', 44 );
	$l[] = '';
	$l[] = "Sålda montrar:    $sold av $total  ($pct%)";
	$l[] = "Kvar att sälja:   $free";
	if ( $blk ) {
		$l[] = "Blockerade:       $blk  (ej till salu)";
	}
	$l[] = "Antal anmälningar: {$d['reg_count']}";
	$l[] = 'Bokat värde:      ' . number_format( $d['revenue'], 0, ',', $nbsp ) . ' kr';
	$l[] = '';
	$l[] = '— SÅLDA MONTRAR —';
	$l[] = sm_booth_report_group( $d['sold'] );
	$l[] = '';
	$l[] = '— KVAR ATT SÄLJA —';
	$l[] = sm_booth_report_group( $d['free'] );
	if ( $blk ) {
		$l[] = '';
		$l[] = '— BLOCKERADE —';
		$l[] = sm_booth_report_group( $d['blocked'] );
	}
	$l[] = '';
	$l[] = 'Hantera anmälningar: ' . admin_url( 'edit.php?post_type=sm_registration' );
	$l[] = '';
	$l[] = 'Detta är en automatisk veckorapport från seniormassanvarberg.se.';

	return implode( "\n", $l );
}

/* =====================================================================
 * Mottagare + utskick
 * ===================================================================== */

/**
 * @return string[]  Validerade mottagaradresser.
 */
function sm_report_recipients() {
	$raw  = get_option( 'sm_report_recipients', SM_REPORT_DEFAULT_RECIPIENTS );
	$list = preg_split( '/[\s,]+/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY );
	return array_values( array_filter( $list, 'is_email' ) );
}

/**
 * Skicka veckorapporten. Returnerar true om wp_mail accepterade utskicket.
 */
function sm_send_weekly_booth_report() {
	$to = sm_report_recipients();
	if ( empty( $to ) ) {
		return false;
	}
	$subject = 'Seniormässan – veckorapport montrar (' . date_i18n( 'Y-m-d' ) . ')';
	$body    = sm_booth_report_text();
	$headers = array(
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
	?>
	<div class="wrap">
		<h1>Veckorapport</h1>

		<?php if ( $notice ) : ?>
			<div class="notice notice-success is-dismissible"><p><?php echo esc_html( $notice ); ?></p></div>
		<?php endif; ?>

		<p style="max-width:760px;">
			Ett mejl med monterstatus (antal sålda, kvar att sälja, och vilka montrar som är sålda/lediga)
			skickas automatiskt <strong>en gång i veckan</strong> till mottagarna nedan.
			<?php if ( $next ) : ?>
				Nästa utskick: <strong><?php echo esc_html( date_i18n( 'l j F H:i', $next ) ); ?></strong>.
			<?php endif; ?>
		</p>

		<form method="post">
			<?php wp_nonce_field( 'sm_report' ); ?>
			<h2 class="title">Mottagare</h2>
			<p class="description">En mejladress per rad (eller kommaseparerat).</p>
			<p>
				<textarea name="sm_report_recipients" rows="4" style="width:100%; max-width:520px; font-family:monospace;"><?php echo esc_textarea( $recipients ); ?></textarea>
			</p>
			<p>
				<button type="submit" name="sm_report_save" value="1" class="button button-primary">Spara mottagare</button>
				<button type="submit" name="sm_report_send" value="1" class="button" style="margin-left:8px;">Skicka testrapport nu</button>
			</p>
		</form>

		<h2 class="title" style="margin-top:28px;">Förhandsgranskning</h2>
		<p class="description">Så här ser rapporten ut just nu:</p>
		<pre style="background:#fff; border:1px solid #c3c4c7; border-radius:6px; padding:16px; max-width:720px; white-space:pre-wrap; font-size:13px; line-height:1.5;"><?php echo esc_html( sm_booth_report_text() ); ?></pre>
	</div>
	<?php
}
