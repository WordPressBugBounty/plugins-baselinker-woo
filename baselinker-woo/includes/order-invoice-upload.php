<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Order meta key storing the invoice PDF filename (HPOS-compatible).
 *
 * Only the bare filename is stored; the path is always rebuilt from the invoice
 * directory via baselinker_order_invoice_path(). Older records may hold an absolute
 * path, which is reduced to its basename and validated the same way. Never use the
 * raw meta value as a filesystem path: it can be set externally (e.g. WC REST API).
 */
const BASELINKER_ORDER_INVOICE_META_KEY = '_baselinker_invoice_pdf_path';

/** Upload subdirectory under wp-content/uploads (not web-served on Apache/LiteSpeed). */
const BASELINKER_ORDER_INVOICE_UPLOAD_SUBDIR = 'private-invoices';

/** Maximum invoice PDF size when delivered via upload or URL (bytes). */
const BASELINKER_ORDER_INVOICE_MAX_BYTES = 15728640; // 15 MiB

add_action('rest_api_init', function () {
    register_rest_route('wc-bl/v2', '/order_invoice/(?P<order_id>\d+)/', [
        'methods' => 'POST',
        'callback' => 'baselinker_upload_order_invoice',
        'permission_callback' => 'baselinker_authenticate',
        'args' => [
            'order_id' => [
                'required' => true,
                'type' => 'integer',
                'validate_callback' => function ($value) {
                    return (int)$value > 0;
                },
            ],
            'invoice_url' => [
                'required' => false,
                'type' => 'string',
                'sanitize_callback' => 'esc_url_raw',
            ],
        ],
    ]);
});

/**
 * Ensure the protected invoice directory exists under uploads.
 *
 * @return string|false Absolute directory path, or false if uploads are unavailable.
 */
function baselinker_order_invoice_directory()
{
    $invoice_dir = baselinker_order_invoice_base_dir();

    if ($invoice_dir === false) {
        return false;
    }

    if (!file_exists($invoice_dir)) {
        wp_mkdir_p($invoice_dir);

        if (!file_exists($invoice_dir)) {
            return false;
        }

        file_put_contents($invoice_dir . '/.htaccess', "Deny from all\n");
        file_put_contents($invoice_dir . '/index.php', "<?php // Silence is golden");
    }

    return $invoice_dir;
}

/**
 * Invoice directory path, without creating it.
 *
 * @return string|false
 */
function baselinker_order_invoice_base_dir()
{
    $upload_dir = wp_upload_dir(null, false);

    if (!empty($upload_dir['error'])) {
        return false;
    }

    return trailingslashit($upload_dir['basedir']) . BASELINKER_ORDER_INVOICE_UPLOAD_SUBDIR;
}

/**
 * Resolve the stored invoice of an order to a safe absolute path.
 *
 * The meta value is untrusted: only its basename is used, it must match the name
 * format generated for this very order, and the resolved real path must lie
 * inside the invoice directory.
 *
 * @param WC_Order $order Order instance.
 * @return string|false Absolute path to an existing invoice file, or false.
 */
function baselinker_order_invoice_path($order)
{
    $stored = $order->get_meta(BASELINKER_ORDER_INVOICE_META_KEY);

    if (!$stored || !is_string($stored)) {
        return false;
    }

    $filename = basename($stored);
    $pattern = '/^invoice-' . (int)$order->get_id() . '-[A-Za-z0-9]{12}\.pdf$/D';

    if (!preg_match($pattern, $filename)) {
        return false;
    }

    $base_dir = baselinker_order_invoice_base_dir();
    $real_dir = $base_dir !== false ? realpath($base_dir) : false;

    if ($real_dir === false) {
        return false;
    }

    $real_path = realpath($real_dir . DIRECTORY_SEPARATOR . $filename);

    if (
        $real_path === false
        || strpos($real_path, $real_dir . DIRECTORY_SEPARATOR) !== 0
        || !is_file($real_path)
    ) {
        return false;
    }

    return $real_path;
}

/**
 * Verify that a path points to a PDF within size limits.
 *
 * @param string $path Absolute path to a file on disk.
 * @param string $filename_hint Original filename used for extension checks.
 * @return true|WP_Error
 */
function baselinker_validate_invoice_pdf_file($path, $filename_hint = 'invoice.pdf')
{
    if (!is_readable($path)) {
        return new WP_Error('invalid_file', 'Invoice file is not readable.', ['status' => 400]);
    }

    $size = filesize($path);

    if ($size === false || $size < 1) {
        return new WP_Error('invalid_file', 'Invoice file is empty.', ['status' => 400]);
    }

    if ($size > BASELINKER_ORDER_INVOICE_MAX_BYTES) {
        return new WP_Error(
            'file_too_large',
            'Invoice PDF exceeds the maximum allowed size.',
            ['status' => 413]
        );
    }

    $header = file_get_contents($path, false, null, 0, 5);

    if ($header === false || strpos($header, '%PDF') !== 0) {
        return new WP_Error('invalid_type', 'Only PDF files are allowed.', ['status' => 415]);
    }

    $filetype = wp_check_filetype_and_ext($path, $filename_hint);

    if (!empty($filetype['type']) && $filetype['type'] !== 'application/pdf') {
        return new WP_Error('invalid_type', 'Only PDF files are allowed.', ['status' => 415]);
    }

    return true;
}

/**
 * Download a PDF from an HTTP(S) URL into a temporary file.
 *
 * @param string $url Remote PDF URL.
 * @return string|WP_Error Absolute path to a temp file, or error.
 */
function baselinker_fetch_invoice_pdf_from_url($url)
{
    $url = esc_url_raw(trim((string)$url));

    if ($url === '' || !wp_http_validate_url($url)) {
        return new WP_Error('invalid_url', 'Parameter "invoice_url" must be a valid HTTP or HTTPS URL.', ['status' => 400]);
    }

    $scheme = wp_parse_url($url, PHP_URL_SCHEME);

    if (!in_array(strtolower((string)$scheme), ['http', 'https'], true)) {
        return new WP_Error('invalid_url', 'Only HTTP and HTTPS URLs are allowed.', ['status' => 400]);
    }

    $response = wp_safe_remote_get($url, [
        'timeout' => 30,
        'redirection' => 3,
        'reject_unsafe_urls' => true,
        // limit_response_size silently truncates instead of failing, so allow one extra
        // byte: a body longer than MAX means the remote file was too large.
        'limit_response_size' => BASELINKER_ORDER_INVOICE_MAX_BYTES + 1,
    ]);

    if (is_wp_error($response)) {
        return new WP_Error(
            'download_failed',
            'Could not download invoice PDF from the given URL.',
            ['status' => 502]
        );
    }

    $status = (int)wp_remote_retrieve_response_code($response);

    if ($status < 200 || $status >= 300) {
        return new WP_Error(
            'download_failed',
            'Remote server did not return a successful response for the invoice URL.',
            ['status' => 502]
        );
    }

    $body = wp_remote_retrieve_body($response);

    if ($body === '') {
        return new WP_Error('invalid_file', 'Downloaded invoice file is empty.', ['status' => 400]);
    }

    if (strlen($body) > BASELINKER_ORDER_INVOICE_MAX_BYTES) {
        return new WP_Error(
            'file_too_large',
            'Downloaded invoice PDF exceeds the maximum allowed size.',
            ['status' => 413]
        );
    }

    $temp_path = wp_tempnam('baselinker-invoice');

    if ($temp_path === false) {
        return new WP_Error('upload_failed', 'Could not create a temporary file for the invoice.', ['status' => 500]);
    }

    if (file_put_contents($temp_path, $body) === false) {
        @unlink($temp_path);

        return new WP_Error('upload_failed', 'Failed to store downloaded invoice PDF.', ['status' => 500]);
    }

    $path_hint = wp_parse_url($url, PHP_URL_PATH);
    $filename_hint = $path_hint ? basename($path_hint) : 'invoice.pdf';

    if (!is_string($filename_hint) || $filename_hint === '' || $filename_hint === '/' || $filename_hint === '.') {
        $filename_hint = 'invoice.pdf';
    }

    $valid = baselinker_validate_invoice_pdf_file($temp_path, $filename_hint);

    if (is_wp_error($valid)) {
        @unlink($temp_path);

        return $valid;
    }

    return $temp_path;
}

/**
 * Move a validated PDF into private storage and attach it to the order.
 *
 * @param WC_Order $order Target order.
 * @param string $source_path Readable local path (upload tmp or download tmp).
 * @param bool $is_uploaded_file When true, uses move_uploaded_file().
 * @return array{filename: string, destination: string}|WP_Error
 */
function baselinker_store_invoice_pdf_for_order($order, $source_path, $is_uploaded_file = false)
{
    $order_id = $order->get_id();
    $invoice_dir = baselinker_order_invoice_directory();

    if ($invoice_dir === false) {
        return new WP_Error('upload_dir', 'Could not create invoice upload directory.', ['status' => 500]);
    }

    $filename = sprintf('invoice-%d-%s.pdf', $order_id, wp_generate_password(12, false));
    $destination = trailingslashit($invoice_dir) . $filename;

    if ($is_uploaded_file) {
        $moved = is_uploaded_file($source_path) && move_uploaded_file($source_path, $destination);
    } elseif (@rename($source_path, $destination)) {
        $moved = true;
    } else {
        $moved = copy($source_path, $destination);
        @unlink($source_path);
    }

    if (!$moved) {
        if (!$is_uploaded_file && file_exists($source_path)) {
            @unlink($source_path);
        }

        return new WP_Error('upload_failed', 'Failed to store PDF file.', ['status' => 500]);
    }

    $previous_path = baselinker_order_invoice_path($order);

    if ($previous_path !== false && $previous_path !== realpath($destination)) {
        @unlink($previous_path);
    }

    $order->update_meta_data(BASELINKER_ORDER_INVOICE_META_KEY, $filename);
    $order->save();

    return [
        'filename' => $filename,
        'destination' => $destination,
    ];
}

/**
 * POST /wc-bl/v2/order_invoice/{order_id}/
 *
 * Deliver the PDF either as multipart field "invoice" or request parameter "invoice_url"
 * (JSON body or form field); exactly one method is required per request.
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function baselinker_upload_order_invoice(WP_REST_Request $request)
{
    if (!function_exists('wc_get_order')) {
        return new WP_Error('woocommerce_missing', 'WooCommerce is not available.', ['status' => 500]);
    }

    $order_id = (int)$request['order_id'];
    $order = wc_get_order($order_id);

    if (!$order) {
        return new WP_Error('invalid_order', 'Order not found.', ['status' => 404]);
    }

    $files = $request->get_file_params();
    $has_file = false;
    $file = null;

    if (!empty($files['invoice']) && is_array($files['invoice'])) {
        $has_file = isset($files['invoice']['error']) && (int)$files['invoice']['error'] === UPLOAD_ERR_OK;
        $file = $files['invoice'];
    }

    $invoice_url = trim((string)$request->get_param('invoice_url'));
    $has_url = $invoice_url !== '';

    if ($has_file && $has_url) {
        return new WP_Error(
            'ambiguous_input',
            'Provide either multipart field "invoice" or parameter "invoice_url", not both.',
            ['status' => 400]
        );
    }

    if (!$has_file && !$has_url) {
        return new WP_Error(
            'missing_input',
            'Provide multipart field "invoice" or parameter "invoice_url".',
            ['status' => 400]
        );
    }

    if ($has_file) {
        $filename_hint = isset($file['name']) ? (string)$file['name'] : 'invoice.pdf';
        $valid = baselinker_validate_invoice_pdf_file($file['tmp_name'], $filename_hint);

        if (is_wp_error($valid)) {
            return $valid;
        }

        $stored = baselinker_store_invoice_pdf_for_order($order, $file['tmp_name'], true);

        if (is_wp_error($stored)) {
            return $stored;
        }

        $source = 'upload';
    } else {
        $temp_path = baselinker_fetch_invoice_pdf_from_url($invoice_url);

        if (is_wp_error($temp_path)) {
            return $temp_path;
        }

        $stored = baselinker_store_invoice_pdf_for_order($order, $temp_path, false);

        if (is_wp_error($stored)) {
            return $stored;
        }

        $source = 'url';
    }

    $order->add_order_note(
        $source === 'url'
            ? __('Invoice PDF fetched from URL via BaseLinker REST API.', 'baselinker-woo')
            : __('Invoice PDF uploaded via BaseLinker REST API.', 'baselinker-woo')
    );
    $order->save();

    $response = [
        'success' => true,
        'order_id' => $order_id,
        'filename' => $stored['filename'],
        'source' => $source,
    ];

    if ($source === 'url') {
        $response['invoice_url'] = esc_url_raw($invoice_url);
    }

    return rest_ensure_response($response);
}
