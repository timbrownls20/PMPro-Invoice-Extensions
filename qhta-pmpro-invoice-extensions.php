<?php
/**
 * Plugin Name: QHTA PMPro Invoice Extensions
 * Description: Fills gaps in Paid Memberships Pro invoicing for qhta.com.au. Currently one job: a "Regenerate Invoice" action on the PMPro Orders screen, for when an order's PDF is missing, stale, or was generated before the invoice template was fixed.
 * Version:     1.2.2
 * Author:      QHTA
 * License:     GPL-2.0-or-later
 *
 * Named plural on purpose: it collects PMPro *invoice* fixes, and Regenerate
 * Invoice is simply the first. WooCommerce invoices live in qhta-woo-invoice —
 * different order object, different subsystem, deliberately not merged.
 *
 * Packaging note. Until 1.2.0 this shipped as a bare regenerate_invoice.php
 * dropped straight into wp-content/plugins/. That works, but it is the only QHTA
 * plugin that could not be updated by uploading a zip: WordPress identifies a
 * plugin by its path, so a foldered archive installs as a SECOND plugin instead
 * of updating the first. 1.2.0 moves to the same folder/file shape as the other
 * seven so it updates the same way.
 *
 * Migrating is a one-time move — deactivate the bare copy, install this, delete
 * the old file. The guards below mean getting that order wrong is untidy rather
 * than fatal.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/*
 * Survive being installed twice.
 *
 * Where this plugin lives has varied — a loose regenerate_invoice.php in
 * wp-content/plugins/ before 1.2.0, a proper folder from 1.2.0 on. WordPress
 * identifies a plugin by its path, so those are two different plugins as far as
 * it is concerned: installing the new one does not replace the old one, and
 * during the migration both files exist. Activate the new copy before deleting
 * the old and both load at once.
 *
 * Without the guards below that is a hard fatal — "Cannot redeclare
 * qhta_delete_invoice_pdf()" — and a white screen, because PHP binds
 * unconditional top-level function declarations at COMPILE time, before any
 * line of this file runs. A plain early return cannot prevent it; the
 * declarations themselves have to be conditional, which is why the two
 * functions below are wrapped in function_exists() rather than guarded once up
 * here.
 *
 * With both guards a duplicate copy is inert: it declares nothing, hooks
 * nothing, and does nothing. The Plugins screen still shows two entries, which
 * is the honest signal that one of them wants deleting — but nothing breaks in
 * the meantime, and the admin-post handler and Orders row action are registered
 * exactly once.
 */
if ( defined( 'QHTA_PMPRO_INVOICE_EXT_VERSION' ) ) {
	return;
}

define( 'QHTA_PMPRO_INVOICE_EXT_VERSION', '1.2.2' );

/**
 * Add "Regenerate Invoice" row action to the PMPro Orders list table.
 */
add_filter( 'pmpro_orders_user_row_actions', function( $actions, $user, $order ) {
    if ( ! current_user_can( 'manage_options' ) ) {
        return $actions;
    }

    $url = wp_nonce_url(
        admin_url( 'admin-post.php?action=qhta_regenerate_invoice&order_id=' . $order->id ),
        'qhta_regenerate_invoice_' . $order->id
    );

    $actions['regenerate_invoice'] = '<a href="' . esc_url( $url ) . '">Regenerate Invoice</a>';

    return $actions;
}, 10, 3 );

/**
 * Handle the regenerate action.
 */
add_action( 'admin_post_qhta_regenerate_invoice', function() {

    $order_id = isset( $_GET['order_id'] ) ? intval( $_GET['order_id'] ) : 0;

    if ( ! $order_id ) {
        wp_die( 'Invalid order ID.' );
    }

    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( 'Insufficient permissions.' );
    }

    check_admin_referer( 'qhta_regenerate_invoice_' . $order_id );

    // Load the order
    $order = new MemberOrder( $order_id );
    if ( empty( $order->id ) ) {
        wp_die( 'Order not found.' );
    }

    // Delete existing PDF if it exists. Whether one was found matters: PDF
    // Invoices skips an invoice that is already on disk, so a failed delete
    // means the "regenerate" below is a no-op.
    $deleted = qhta_delete_invoice_pdf( $order );

    // Trigger regeneration using the PDF Invoices plugin function
    if ( function_exists( 'pmpropdf_generate_pdf' ) ) {
        pmpropdf_generate_pdf( $order );
        $message = $deleted ? 'regenerated' : 'regenerated_nodelete';
    } elseif ( function_exists( 'pmpropdf_attach_pdf_email' ) ) {
        // Fallback: some versions use a different entry point
        do_action( 'pmpro_added_order', $order );
        $message = $deleted ? 'regenerated' : 'regenerated_nodelete';
    } else {
        $message = 'no_function';
    }

    // Redirect back to orders list with status message
    wp_redirect( admin_url( 'admin.php?page=pmpro-orders&regenerate=' . $message . '&order_code=' . urlencode( $order->code ) ) );
    exit;
} );

/**
 * Absolute path to the directory PMPro PDF Invoices actually writes into.
 *
 * There is a trap here, and it was live on qhta.com.au until the healthcheck
 * canary found it: `pmpropdf_get_invoice_directory_or_url( 'path' )` does not
 * reliably return a path. On this site it returns a **URL** —
 * `https://qhta.com.au/?pmpro_restricted_file_dir=pmpro-invoices&pmpro_restricted_file`
 * — because PMPro serves these files through its restricted-file handler rather
 * than exposing the directory.
 *
 * The old code pasted that straight into a filepath, so `file_exists()` was
 * always false, the previous PDF was never deleted, and — because PDF Invoices
 * skips an invoice that is already on disk — "Regenerate Invoice" reported
 * success while doing nothing at all. Exactly the silent failure this plugin's
 * own README warned was possible.
 *
 * So the helper's answer is now *validated* rather than trusted, and the same
 * resolver is used by both the delete path and the healthcheck canary — they
 * cannot disagree about where invoices live.
 *
 * Note the directory name is still readable from that URL: the
 * `pmpro_restricted_file_dir=pmpro-invoices` parameter names it, and it matches
 * the fallback this plugin has always guessed. The guess was right; the helper
 * was the problem.
 *
 * @return string Directory with a trailing slash, or '' when none is found.
 */
if ( ! function_exists( 'qhta_pmpro_invoice_dir' ) ) :
function qhta_pmpro_invoice_dir() {
    $candidates = array();

    if ( function_exists( 'pmpropdf_get_invoice_directory_or_url' ) ) {
        $reported = (string) pmpropdf_get_invoice_directory_or_url( 'path' );

        // Only usable if it is a filesystem path. A URL is not one, and neither
        // is an empty string.
        if ( '' !== $reported && false === strpos( $reported, '://' ) ) {
            $candidates[] = $reported;
        }
    }

    $uploads = wp_upload_dir();

    if ( ! empty( $uploads['basedir'] ) ) {
        $candidates[] = trailingslashit( $uploads['basedir'] ) . 'pmpro-invoices';
    }

    /**
     * Filters where PMPro invoice PDFs are looked for.
     *
     * @param string[] $candidates Absolute directory paths, most trusted first.
     */
    $candidates = (array) apply_filters( 'qhta_pmpro_invoice_dir_candidates', $candidates );

    foreach ( $candidates as $dir ) {
        if ( $dir && is_dir( $dir ) ) {
            return trailingslashit( $dir );
        }
    }

    return '';
}
endif;

/**
 * Delete the existing PDF file for an order.
 *
 * Returns whether a file was actually removed, so the notice can say what
 * happened instead of asserting success. "Regenerated" when nothing was deleted
 * and nothing was rebuilt is the failure mode that hid the bug above for months.
 *
 * Conditionally declared — see the duplicate-install note at the top of this
 * file. Unconditional top-level functions bind at compile time, so this wrapper
 * is what turns a second copy from a fatal into a no-op.
 *
 * @param object $order MemberOrder.
 * @return bool True when a previous PDF was found and deleted.
 */
if ( ! function_exists( 'qhta_delete_invoice_pdf' ) ) :
function qhta_delete_invoice_pdf( $order ) {

    $dir = qhta_pmpro_invoice_dir();

    if ( '' === $dir ) {
        return false;
    }

    $filename = function_exists( 'pmpropdf_generate_invoice_name' )
        ? (string) pmpropdf_generate_invoice_name( $order->code )
        : $order->code . '.pdf';

    // basename() because the filename comes from another plugin and is not
    // trusted to stay inside the invoice directory.
    $filepath = $dir . basename( $filename );

    if ( file_exists( $filepath ) ) {
        wp_delete_file( $filepath );

        return true;
    }

    return false;
}
endif;

/**
 * Show admin notice after regeneration.
 */
add_action( 'admin_notices', function() {

    if ( ! isset( $_GET['regenerate'] ) ) return;

    $status     = sanitize_text_field( $_GET['regenerate'] );
    $order_code = isset( $_GET['order_code'] ) ? sanitize_text_field( $_GET['order_code'] ) : '';

    if ( $status === 'regenerated' ) {
        echo '<div class="notice notice-success is-dismissible"><p>';
        echo 'Invoice for order <strong>' . esc_html( $order_code ) . '</strong> has been regenerated successfully.';
        echo '</p></div>';
    } elseif ( $status === 'regenerated_nodelete' ) {
        echo '<div class="notice notice-warning is-dismissible"><p>';
        echo 'Regeneration was triggered for order <strong>' . esc_html( $order_code ) . '</strong>, but no previous PDF was found to delete. ';
        echo 'PMPro PDF Invoices skips an invoice that is already on disk, so if the old file exists somewhere this plugin cannot see, nothing has changed. ';
        echo 'Check the "PMPro invoice output directory" canary on Tools &rarr; QHTA Health.';
        echo '</p></div>';
    } elseif ( $status === 'no_function' ) {
        echo '<div class="notice notice-error is-dismissible"><p>';
        echo 'Could not regenerate invoice — PMPro PDF Invoices plugin function not found. Please ensure the plugin is active.';
        echo '</p></div>';
    }
} );
/* -------------------------------------------------------------------------
 * Healthcheck canaries.
 *
 * Registered on qhta-healthcheck's `qhta_healthcheck_checks` filter, under the
 * canonical slug rather than an installed one — this is a single-file plugin
 * whose folder has varied, so the canonical name is the only reliable key.
 *
 * This plugin is the most exposed of the eight, and its own README says so: it
 * calls undocumented pmpropdf_* functions belonging to a third-party plugin, and
 * its function_exists() guards turn an upstream rename into an admin notice
 * nobody sees until they actually try to reissue an invoice. These canaries move
 * that discovery forward.
 * ---------------------------------------------------------------------- */

/**
 * Register this plugin's canaries.
 *
 * @param array $checks Slug => list of check specs.
 * @return array
 */
if ( ! function_exists( 'qhta_regenerate_invoice_healthcheck_checks' ) ) :
function qhta_regenerate_invoice_healthcheck_checks( $checks ) {
	$slug = 'qhta-pmpro-invoice-extensions';

	$checks[ $slug ] = array_merge(
		isset( $checks[ $slug ] ) ? (array) $checks[ $slug ] : array(),
		array(
			array(
				'id'       => 'memberorder-class',
				'label'    => __( 'PMPro MemberOrder', 'qhta-pmpro-invoice-extensions' ),
				'why'      => __( 'The order object every regeneration loads. Without PMPro the row action has nothing to act on.', 'qhta-pmpro-invoice-extensions' ),
				'severity' => 'critical',
				'test'     => function () {
					return qhta_healthcheck_assert_classes( 'MemberOrder' );
				},
			),
			array(
				'id'       => 'orders-row-action',
				'label'    => __( 'pmpro_orders_user_row_actions', 'qhta-pmpro-invoice-extensions' ),
				'why'      => __( 'The hook the Regenerate Invoice link hangs from. PMPro renaming it removes the link from the Orders screen with no error — the feature simply is not there any more.', 'qhta-pmpro-invoice-extensions' ),
				'severity' => 'critical',
				'test'     => function () {
					return qhta_healthcheck_assert_hooked( 'pmpro_orders_user_row_actions' );
				},
			),
			array(
				'id'       => 'pmpropdf-functions',
				'label'    => __( 'PMPro PDF Invoices internals', 'qhta-pmpro-invoice-extensions' ),
				'why'      => __( 'pmpropdf_generate_pdf(), pmpropdf_get_invoice_directory_or_url() and pmpropdf_generate_invoice_name() are another plugin\'s internals, not an API. A rename upstream breaks regeneration; the function_exists() guards downgrade that to a notice nobody sees until they try to reissue an invoice. This is the canary that finds it first.', 'qhta-pmpro-invoice-extensions' ),
				'severity' => 'critical',
				'test'     => function () {
					return qhta_healthcheck_assert_functions(
						array( 'pmpropdf_generate_pdf', 'pmpropdf_get_invoice_directory_or_url', 'pmpropdf_generate_invoice_name' )
					);
				},
			),
			array(
				'id'       => 'regenerate-handler',
				'label'    => __( 'Regenerate handler registered', 'qhta-pmpro-invoice-extensions' ),
				'why'      => __( 'admin_post_qhta_regenerate_invoice is where the link lands. Missing, the link 400s.', 'qhta-pmpro-invoice-extensions' ),
				'severity' => 'critical',
				'test'     => function () {
					return qhta_healthcheck_assert_hooked( 'admin_post_qhta_regenerate_invoice' );
				},
			),
			array(
				'id'       => 'pmpro-invoice-template',
				'label'    => __( 'PMPro invoice template override', 'qhta-pmpro-invoice-extensions' ),
				'why'      => __( 'Template edits live in uploads/ so they survive plugin updates. With no override, regenerated invoices silently revert to the stock template — including the billing tags that were wrong in the first place.', 'qhta-pmpro-invoice-extensions' ),
				'severity' => 'warning',
				'test'     => function () {
					$uploads = wp_upload_dir();
					$base    = trailingslashit( $uploads['basedir'] );

					// Search, do not assume. This canary has now been wrong twice
					// about where the template lives — first on the filename
					// (invoice.html, when the deployed override is order.html),
					// then on the directory (pmpro-pdf-invoices, when it is
					// actually pmpro-invoice-templates). Both times it reported a
					// missing template that was sitting right there, which sends
					// somebody hunting for a problem they do not have.
					//
					// The honest thing for a canary that cannot know the layout
					// is to look in the plausible places and report what it
					// found, naming the directory so the answer is checkable.
					$dirs = array(
						'pmpro-invoice-templates',
						'pmpro-pdf-invoices',
						'pmpro-invoices',
					);

					/**
					 * Filters the directories searched for a PMPro invoice template override.
					 *
					 * @param string[] $dirs Directory names, relative to uploads/.
					 */
					$dirs = (array) apply_filters( 'qhta_pmpro_invoice_template_dirs', $dirs );

					foreach ( $dirs as $dir ) {
						$path  = $base . trim( $dir, '/' ) . '/';
						$found = is_dir( $path ) ? glob( $path . '*.html' ) : array();

						if ( $found ) {
							return qhta_healthcheck_pass(
								sprintf(
									/* translators: 1: comma-separated file names, 2: directory. */
									__( '%1$s in %2$s', 'qhta-pmpro-invoice-extensions' ),
									implode( ', ', array_map( 'basename', $found ) ),
									qhta_healthcheck_relative_path( $path )
								)
							);
						}
					}

					return qhta_healthcheck_fail(
						sprintf(
							/* translators: %s: comma-separated directory names. */
							__( 'No .html template found under uploads/ in any of: %s — the stock template is in use.', 'qhta-pmpro-invoice-extensions' ),
							implode( ', ', $dirs )
						)
					);
				},
			),
			array(
				'id'       => 'pmpro-invoice-dir',
				'label'    => __( 'PMPro invoice output directory', 'qhta-pmpro-invoice-extensions' ),
				'why'      => __( 'Where the PDF plugin writes, and where this plugin must delete from before regenerating. If it cannot be resolved, the old file survives — and because PDF Invoices skips an invoice already on disk, "Regenerate Invoice" reports success while doing nothing.', 'qhta-pmpro-invoice-extensions' ),
				'severity' => 'warning',
				'test'     => function () {
					$dir = qhta_pmpro_invoice_dir();

					if ( '' === $dir ) {
						return qhta_healthcheck_fail( __( 'No invoice directory could be resolved — neither from PDF Invoices nor at uploads/pmpro-invoices/. Regeneration cannot delete the old file, so it will silently do nothing.', 'qhta-pmpro-invoice-extensions' ) );
					}

					// Report the URL trap even when the fallback saved us. It is
					// the reason this canary exists, and somebody reading a green
					// line should still know the upstream helper is unusable
					// here — otherwise the next person to write code against it
					// walks into the same hole.
					$note = '';

					if ( function_exists( 'pmpropdf_get_invoice_directory_or_url' ) ) {
						$reported = (string) pmpropdf_get_invoice_directory_or_url( 'path' );

						if ( '' !== $reported && false !== strpos( $reported, '://' ) ) {
							$note = ' ' . __( '(PDF Invoices returns a URL rather than a path, so the uploads fallback is being used — do not build file paths from that helper.)', 'qhta-pmpro-invoice-extensions' );
						}
					}

					$count = count( (array) glob( $dir . '*.pdf' ) );

					return qhta_healthcheck_pass(
						sprintf(
							/* translators: 1: path, 2: number of PDFs, 3: optional note. */
							__( '%1$s — %2$d invoice PDFs%3$s', 'qhta-pmpro-invoice-extensions' ),
							qhta_healthcheck_relative_path( $dir ),
							$count,
							$note
						)
					);
				},
			),
		)
	);

	return $checks;
}
endif;
add_filter( 'qhta_healthcheck_checks', 'qhta_regenerate_invoice_healthcheck_checks' );
