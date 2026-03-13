<?php
/**
 * Plugin Name: QHTA Regenerate Invoice
 * Description: Adds a "Regenerate Invoice" action to PMPro Orders list, deleting the existing PDF and regenerating a fresh one.
 * Version: 1.0.0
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