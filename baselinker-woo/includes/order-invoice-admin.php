<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Order edit screen ID for legacy posts or HPOS.
 *
 * @return string
 */
function baselinker_order_invoice_admin_screen()
{
    if (
        class_exists('\Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController')
        && function_exists('wc_get_container')
        && function_exists('wc_get_page_screen_id')
    ) {
        $controller = wc_get_container()->get(
            \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class
        );

        if ($controller && $controller->custom_orders_table_usage_is_enabled()) {
            return wc_get_page_screen_id('shop-order');
        }
    }

    return 'shop_order';
}

/**
 * @param WP_Post|WC_Order $post_or_order Metabox context object.
 * @return void
 */
function baselinker_render_order_invoice_metabox($post_or_order)
{
    $order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order($post_or_order->ID);

    if (!$order) {
        return;
    }

    wp_nonce_field('baselinker_save_invoice_metabox', 'baselinker_invoice_nonce');

    $pdf_path = baselinker_order_invoice_path($order);

    if ($pdf_path !== false) {
        $download_url = wp_nonce_url(
            admin_url('admin-post.php?action=baselinker_download_order_invoice&order_id=' . $order->get_id()),
            'baselinker_download_invoice_' . $order->get_id()
        );

        echo '<p><strong>' . esc_html__('Current file:', 'baselinker-woo') . '</strong> '
            . esc_html(basename($pdf_path)) . '</p>';
        echo '<p><a href="' . esc_url($download_url) . '" class="button button-secondary" target="_blank">'
            . esc_html__('Download Invoice PDF', 'baselinker-woo') . '</a></p>';
        echo '<p><label><input type="checkbox" name="baselinker_delete_invoice" value="1"> '
            . esc_html__('Remove current PDF', 'baselinker-woo') . '</label></p>';
        echo '<hr>';
    } else {
        echo '<p><em>' . esc_html__('No invoice attached yet.', 'baselinker-woo') . '</em></p>';
    }

    echo '<p><label for="baselinker_admin_invoice_upload"><strong>'
        . esc_html__('Upload / Replace PDF:', 'baselinker-woo') . '</strong></label><br>';
    echo '<input type="file" id="baselinker_admin_invoice_upload" name="baselinker_admin_invoice_upload" '
        . 'accept="application/pdf" style="width:100%; margin-top:4px;"></p>';
}

/**
 * Output multipart form attribute on order edit screens.
 *
 * @return void
 */
function baselinker_order_invoice_edit_form_enctype()
{
    echo ' enctype="multipart/form-data"';
}

/**
 * Serve stored invoice PDF to authorized shop managers.
 *
 * @return void
 */
function baselinker_download_order_invoice()
{
    $order_id = isset($_GET['order_id']) ? (int)$_GET['order_id'] : 0;

    if (
        !current_user_can('edit_shop_orders')
        || !wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'] ?? '')), 'baselinker_download_invoice_' . $order_id)
    ) {
        wp_die(esc_html__('Unauthorized request.', 'baselinker-woo'), '', ['response' => 403]);
    }

    $order = wc_get_order($order_id);
    $pdf_path = $order ? baselinker_order_invoice_path($order) : false;

    if ($pdf_path === false) {
        wp_die(esc_html__('Invoice file not found.', 'baselinker-woo'), '', ['response' => 404]);
    }

    $file_size = filesize($pdf_path);

    if ($file_size === false) {
        wp_die(esc_html__('Invoice file not found.', 'baselinker-woo'), '', ['response' => 404]);
    }

    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="invoice-' . $order_id . '.pdf"');
    header('Content-Length: ' . (string)$file_size);
    readfile($pdf_path);
    exit;
}

/**
 * Attach order invoice to selected WooCommerce customer emails.
 *
 * @param array    $attachments Attachment paths.
 * @param string   $email_id  Email identifier.
 * @param WC_Order $order     Order instance.
 * @return array
 */
function baselinker_order_invoice_email_attachments($attachments, $email_id, $order)
{
    $target_emails = ['customer_completed_order', 'customer_invoice'];

    if (!in_array($email_id, $target_emails, true) || !is_a($order, 'WC_Order')) {
        return $attachments;
    }

    $pdf_path = baselinker_order_invoice_path($order);

    if ($pdf_path !== false) {
        $attachments[] = $pdf_path;
    }

    return $attachments;
}

/**
 * Save, replace, or remove invoice PDF from the order edit screen.
 *
 * @param int $order_id Order ID.
 * @return void
 */
function baselinker_save_order_invoice_metabox($order_id)
{
    if (
        !isset($_POST['baselinker_invoice_nonce'])
        || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['baselinker_invoice_nonce'])), 'baselinker_save_invoice_metabox')
    ) {
        return;
    }

    if (!current_user_can('edit_shop_orders')) {
        return;
    }

    $order = wc_get_order($order_id);

    if (!$order) {
        return;
    }

    if (!empty($_POST['baselinker_delete_invoice']) && $order->get_meta(BASELINKER_ORDER_INVOICE_META_KEY)) {
        $existing_path = baselinker_order_invoice_path($order);

        if ($existing_path !== false) {
            @unlink($existing_path);
        }

        $order->delete_meta_data(BASELINKER_ORDER_INVOICE_META_KEY);
        $order->add_order_note(__('Invoice PDF removed by admin.', 'baselinker-woo'));
        $order->save();
        $existing_path = '';
    }

    if (
        empty($_FILES['baselinker_admin_invoice_upload']['tmp_name'])
        || !isset($_FILES['baselinker_admin_invoice_upload']['error'])
        || (int)$_FILES['baselinker_admin_invoice_upload']['error'] !== UPLOAD_ERR_OK
    ) {
        return;
    }

    $file = $_FILES['baselinker_admin_invoice_upload'];
    $filename_hint = isset($file['name']) ? (string)$file['name'] : 'invoice.pdf';

    $valid = baselinker_validate_invoice_pdf_file($file['tmp_name'], $filename_hint);

    if (is_wp_error($valid)) {
        return;
    }

    $stored = baselinker_store_invoice_pdf_for_order($order, $file['tmp_name'], true);

    if (is_wp_error($stored)) {
        return;
    }

    $order->add_order_note(__('Invoice PDF uploaded manually by admin.', 'baselinker-woo'));
    $order->save();
}

add_action('add_meta_boxes', function () {
    add_meta_box(
        'baselinker_order_invoice_pdf',
        __('Order Invoice PDF', 'baselinker-woo'),
        'baselinker_render_order_invoice_metabox',
        baselinker_order_invoice_admin_screen(),
        'side',
        'default'
    );
});

add_action('post_edit_form_tag', 'baselinker_order_invoice_edit_form_enctype');
add_action('woocommerce_order_edit_form_tag', 'baselinker_order_invoice_edit_form_enctype');
add_action('woocommerce_process_shop_order_meta', 'baselinker_save_order_invoice_metabox');
add_action('admin_post_baselinker_download_order_invoice', 'baselinker_download_order_invoice');
add_filter('woocommerce_email_attachments', 'baselinker_order_invoice_email_attachments', 10, 3);
