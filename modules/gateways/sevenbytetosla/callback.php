<?php
require_once __DIR__ . '/lib/Support.php';
function sevenbytetosla_callback_main()
{
    sevenbytetosla_bootstrap(); require_once __DIR__ . '/lib/Payments.php'; sevenbytetosla_install_schema();
    $post = !empty($_POST) ? $_POST : $_GET; // TOSLA posts the 3D result to the callback URL
    try {
        $status = sevenbytetosla_handle_callback($post);
        $capsule = 'WHMCS\\Database\\Capsule';
        $orderId = isset($post['OrderId']) ? (string) $post['OrderId'] : (isset($post['orderId']) ? (string) $post['orderId'] : '');
        $attempt = $capsule::table(sevenbytetosla_table('attempts'))->where('order_id', $orderId)->first();
        if (function_exists('logTransaction')) { logTransaction('sevenbytetosla', array('order_id' => $orderId, 'result' => $status), $status); }
        $target = sevenbytetosla_public_origin() . sevenbytetosla_origin_path() . '/viewinvoice.php?id=' . ($attempt ? (int) $attempt->invoice_id : 0);
        header('Cache-Control: no-store, private');
        header('Location: ' . $target, true, 303);
        exit;
    } catch (Throwable $e) {
        http_response_code(400);
        if (function_exists('logActivity')) { logActivity('TOSLA callback not processed: ' . $e->getMessage()); }
        echo 'Payment status is being verified. Please refresh the invoice shortly.';
    }
}
sevenbytetosla_callback_main();
