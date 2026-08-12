<?php
/**
 * Plugin Name: QHTA Regenerate Invoice
 * Description: Adds a "Regenerate Invoice" action to PMPro Orders list, deleting the existing PDF and regenerating a fresh one.
 * Version: 1.1.0
 * Author: QHTA
 */

if ( ! defined( 'ABSPATH' ) ) exit;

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

    // Delete existing PDF if it exists
    qhta_delete_invoice_pdf( $order );

    // Trigger regeneration using the PDF Invoices plugin function
    if ( function_exists( 'pmpropdf_generate_pdf' ) ) {
        pmpropdf_generate_pdf( $order );
        $message = 'regenerated';
    } elseif ( function_exists( 'pmpropdf_attach_pdf_email' ) ) {
        // Fallback: some versions use a different entry point
        do_action( 'pmpro_added_order', $order );
        $message = 'regenerated';
    } else {
        $message = 'no_function';
    }

    // Redirect back to orders list with status message
    wp_redirect( admin_url( 'admin.php?page=pmpro-orders&regenerate=' . $message . '&order_code=' . urlencode( $order->code ) ) );
    exit;
} );

/**
 * Delete the existing PDF file for an order.
 */
function qhta_delete_invoice_pdf( $order ) {

    // Try the standard Yoohoo PDF Invoices path helpers first
    if ( function_exists( 'pmpropdf_get_invoice_directory_or_url' ) && function_exists( 'pmpropdf_generate_invoice_name' ) ) {
        $dir      = pmpropdf_get_invoice_directory_or_url( 'path' );
        $filename = pmpropdf_generate_invoice_name( $order->code );
        $filepath = trailingslashit( $dir ) . $filename;
    } else {
        // Fallback: construct path manually
        $upload_dir = wp_upload_dir();
        $filepath   = trailingslashit( $upload_dir['basedir'] ) . 'pmpro-invoices/' . $order->code . '.pdf';
    }

    if ( file_exists( $filepath ) ) {
        wp_delete_file( $filepath );
    }
}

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
				'why'      => __( 'Template edits live at uploads/pmpro-pdf-invoices/invoice.html so they survive plugin updates. If the override goes missing, regenerated invoices silently revert to the stock template with the billing tags that were wrong in the first place.', 'qhta-pmpro-invoice-extensions' ),
				'severity' => 'warning',
				'test'     => function () {
					$uploads = wp_upload_dir();

					return qhta_healthcheck_assert_file(
						trailingslashit( $uploads['basedir'] ) . 'pmpro-pdf-invoices/invoice.html',
						__( 'PMPro invoice template override', 'qhta-pmpro-invoice-extensions' )
					);
				},
			),
			array(
				'id'       => 'pmpro-invoice-dir',
				'label'    => __( 'PMPro invoice output directory', 'qhta-pmpro-invoice-extensions' ),
				'why'      => __( 'Where the PDF plugin writes. The fallback delete path in this plugin guesses uploads/pmpro-invoices/ — if the real directory is elsewhere and the helper functions are missing, the old file survives and "regenerate" quietly does nothing.', 'qhta-pmpro-invoice-extensions' ),
				'severity' => 'warning',
				'test'     => function () {
					if ( function_exists( 'pmpropdf_get_invoice_directory_or_url' ) ) {
						$dir = (string) pmpropdf_get_invoice_directory_or_url( 'path' );

						if ( $dir && is_dir( $dir ) ) {
							return qhta_healthcheck_pass( qhta_healthcheck_relative_path( $dir ) );
						}

						return qhta_healthcheck_fail(
							sprintf(
								/* translators: %s: path. */
								__( 'PDF Invoices reports its directory as %s, which does not exist.', 'qhta-pmpro-invoice-extensions' ),
								$dir ? qhta_healthcheck_relative_path( $dir ) : __( '(empty)', 'qhta-pmpro-invoice-extensions' )
							)
						);
					}

					$uploads  = wp_upload_dir();
					$fallback = trailingslashit( $uploads['basedir'] ) . 'pmpro-invoices/';

					if ( is_dir( $fallback ) ) {
						return qhta_healthcheck_pass(
							sprintf(
								/* translators: %s: path. */
								__( 'Helper missing; the guessed fallback %s does exist.', 'qhta-pmpro-invoice-extensions' ),
								qhta_healthcheck_relative_path( $fallback )
							)
						);
					}

					return qhta_healthcheck_fail( __( 'Neither the PDF Invoices helper nor the guessed fallback directory is available — regeneration cannot delete the old file.', 'qhta-pmpro-invoice-extensions' ) );
				},
			),
		)
	);

	return $checks;
}
add_filter( 'qhta_healthcheck_checks', 'qhta_regenerate_invoice_healthcheck_checks' );
