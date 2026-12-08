<?php
if (!defined('WHMCS')) { die('This file cannot be accessed directly'); }
require_once __DIR__ . '/Support.php';
require_once __DIR__ . '/Tosla.php';

function sevenbytetosla_invoice($invoiceId)
{
    $result = localAPI('GetInvoice', array('invoiceid' => (int) $invoiceId));
    if (!is_array($result) || $result['result'] !== 'success') { throw new RuntimeException('Invoice could not be loaded'); }
    $data = isset($result['invoice']) && is_array($result['invoice']) ? $result['invoice'] : $result;
    if (empty($data['userid']) || empty($data['balance']) || sevenbytetosla_cents($data['balance']) <= 0) { throw new RuntimeException('Invoice has no outstanding balance'); }
    $currency = isset($data['currencycode']) ? strtoupper($data['currencycode']) : '';
    if (!array_key_exists($currency, sevenbytetosla_currency_map())) { throw new RuntimeException('This invoice currency is not supported by this module'); }
    return array('id' => (int) $invoiceId, 'client_id' => (int) $data['userid'], 'amount' => sevenbytetosla_money($data['balance']), 'currency' => $currency, 'data' => $data);
}

function sevenbytetosla_money($value)
{
    $string = trim((string) $value);
    if (!preg_match('/^\d+(?:\.\d{1,2})?$/', $string)) { throw new RuntimeException('Invalid monetary amount'); }
    $parts = explode('.', $string, 2); $fraction = isset($parts[1]) ? str_pad($parts[1], 2, '0') : '00';
    $whole = ltrim($parts[0], '0');
    return ($whole === '' ? '0' : $whole) . '.' . $fraction;
}

function sevenbytetosla_cents($value)
{
    $parts = explode('.', sevenbytetosla_money($value));
    return ((int) $parts[0] * 100) + (int) $parts[1];
}

function sevenbytetosla_public_origin()
{
    $capsule = 'WHMCS\\Database\\Capsule';
    $url = (string) $capsule::table('tblconfiguration')->where('setting', 'SystemURL')->value('value');
    if (!preg_match('~^https://[^/]+(?:/[^?#]*)?$~i', $url)) { throw new RuntimeException('WHMCS System URL must be configured with HTTPS'); }
    return rtrim($url, '/');
}

function sevenbytetosla_origin_path()
{
    $script = isset($_SERVER['SCRIPT_NAME']) ? str_replace('\\', '/', $_SERVER['SCRIPT_NAME']) : '';
    $needle = '/modules/gateways/sevenbytetosla/'; $pos = strpos($script, $needle);
    if ($pos === false) { throw new RuntimeException('Unable to determine WHMCS installation path'); }
    return substr($script, 0, $pos);
}

function sevenbytetosla_environment()
{
    $test = sevenbytetosla_setting('test_mode', '1') === '1';
    $liveEnabled = sevenbytetosla_setting('live_enabled', '0') === '1';
    if ($test) { return 'test'; }
    if ($liveEnabled) { return 'live'; }
    throw new RuntimeException('Live payments are disabled. An administrator must explicitly enable the live environment.');
}

/** WHMCS currency code -> TOSLA numeric ISO 4217 code. */
function sevenbytetosla_currency_map() { return array('TRY' => 949, 'USD' => 840, 'EUR' => 978, 'GBP' => 826); }
function sevenbytetosla_currency($whmcs) { $m = sevenbytetosla_currency_map(); $whmcs = strtoupper((string) $whmcs); return isset($m[$whmcs]) ? $m[$whmcs] : 949; }

/** Selected installment count (1 = single payment). Only applied for TRY. */
function sevenbytetosla_installment_count($currency = 'TRY')
{
    if (strtoupper((string) $currency) !== 'TRY') { return 1; }
    $n = (int) sevenbytetosla_setting('installment_count', '1');
    return in_array($n, array(1, 2, 3, 6, 9, 12), true) ? $n : 1;
}

function sevenbytetosla_initialize_attempt(array $invoice)
{
    $env = sevenbytetosla_environment();
    $capsule = 'WHMCS\\Database\\Capsule'; $table = sevenbytetosla_table('attempts');
    $orderId = 'W' . $invoice['id'] . strtoupper(bin2hex(random_bytes(6))); // <= 20 chars, alphanumeric
    $capsule::connection()->transaction(function () use ($capsule, $invoice, $table, $orderId, $env) {
        $invoiceRow = $capsule::table('tblinvoices')->where('id', $invoice['id'])->lockForUpdate()->first();
        if (!$invoiceRow) { throw new RuntimeException('Invoice no longer exists'); }
        $open = $capsule::table($table)->where('invoice_id', $invoice['id'])->whereIn('status', array('initializing', 'pending_payment', 'reconciliation_required'))->lockForUpdate()->first();
        if ($open) { throw new RuntimeException('An earlier payment attempt is still open or requires reconciliation. Do not start another charge until its result is resolved.'); }
        $capsule::table($table)->insert(array('invoice_id' => $invoice['id'], 'client_id' => $invoice['client_id'], 'order_id' => $orderId, 'environment' => $env, 'currency' => $invoice['currency'], 'expected_amount' => $invoice['amount'], 'status' => 'initializing', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')));
    });

    $origin = sevenbytetosla_public_origin() . sevenbytetosla_origin_path();
    $callbackUrl = $origin . '/modules/gateways/sevenbytetosla/callback.php';
    $payload = array(
        'orderId' => $orderId,
        'amount' => sevenbytetosla_cents($invoice['amount']),
        'currency' => sevenbytetosla_currency($invoice['currency']),
        'installmentCount' => sevenbytetosla_installment_count($invoice['currency']),
        'callbackUrl' => $callbackUrl,
        'description' => 'WHMCS Invoice ' . $invoice['id'],
    );
    $api = sevenbytetosla_api($env);
    try {
        $res = $api->threeDPayment($payload);
    } catch (Throwable $e) {
        $capsule::table($table)->where('order_id', $orderId)->update(array('status' => 'failed', 'updated_at' => date('Y-m-d H:i:s')));
        throw $e;
    }
    $sessionId = isset($res['ThreeDSessionId']) ? $res['ThreeDSessionId'] : (isset($res['threeDSessionId']) ? $res['threeDSessionId'] : '');
    $code = isset($res['Code']) ? (int) $res['Code'] : (isset($res['code']) ? (int) $res['code'] : -1);
    if ($code !== 0 || !$sessionId) {
        $capsule::table($table)->where('order_id', $orderId)->update(array('status' => 'failed', 'updated_at' => date('Y-m-d H:i:s')));
        throw new RuntimeException('TOSLA could not start the payment: ' . (isset($res['Message']) ? strip_tags((string) $res['Message']) : 'provider rejected the request'));
    }
    $capsule::table($table)->where('order_id', $orderId)->update(array('status' => 'pending_payment', 'three_d_session_id' => $sessionId, 'updated_at' => date('Y-m-d H:i:s')));
    return array('sessionId' => $sessionId, 'hosted' => $api->hostedUrl($sessionId));
}

/**
 * Handle the 3D callback POST. Returns a status string for every handled callback
 * (caller then redirects the customer); throws only when the callback must not be
 * trusted (bad hash / unknown order). Approval = MdStatus == "1" AND BankResponseCode == "00".
 * The invoice is credited with the module's own stored expected_amount.
 */
function sevenbytetosla_handle_callback(array $post)
{
    $capsule = 'WHMCS\\Database\\Capsule'; $table = sevenbytetosla_table('attempts');
    $orderId = isset($post['OrderId']) ? (string) $post['OrderId'] : (isset($post['orderId']) ? (string) $post['orderId'] : '');
    if ($orderId === '') { throw new RuntimeException('Callback is missing the order reference'); }
    $attempt = $capsule::table($table)->where('order_id', $orderId)->first();
    if (!$attempt) { throw new RuntimeException('Unknown TOSLA order reference'); }
    $api = sevenbytetosla_api($attempt->environment);
    if (!$api->verifyCallback($post)) { throw new RuntimeException('TOSLA callback hash validation failed'); }
    if ($attempt->status === 'paid') { return 'paid'; }
    $md = isset($post['MdStatus']) ? (string) $post['MdStatus'] : (isset($post['mdStatus']) ? (string) $post['mdStatus'] : '');
    $brc = isset($post['BankResponseCode']) ? (string) $post['BankResponseCode'] : (isset($post['bankResponseCode']) ? (string) $post['bankResponseCode'] : '');
    $txnId = isset($post['TransactionId']) ? substr((string) $post['TransactionId'], 0, 32) : null;
    if ($md !== '1' || $brc !== '00') {
        $capsule::table($table)->where('id', $attempt->id)->update(array('status' => 'failed', 'bank_response_code' => $brc !== '' ? substr($brc, 0, 8) : null, 'md_status' => $md !== '' ? substr($md, 0, 4) : null, 'safe_result' => sevenbytetosla_safe_json($post), 'updated_at' => date('Y-m-d H:i:s')));
        return 'failed';
    }
    $invoice = sevenbytetosla_invoice($attempt->invoice_id);
    $transactionTable = sevenbytetosla_table('transactions');
    if ($invoice['client_id'] !== (int) $attempt->client_id || $invoice['currency'] !== (string) $attempt->currency || sevenbytetosla_cents($invoice['amount']) !== sevenbytetosla_cents($attempt->expected_amount)) {
        $capsule::table($transactionTable)->insertOrIgnore(array('attempt_id' => $attempt->id, 'invoice_id' => $attempt->invoice_id, 'client_id' => $attempt->client_id, 'order_id' => $orderId, 'environment' => $attempt->environment, 'currency' => $attempt->currency, 'invoice_amount' => $attempt->expected_amount, 'total_amount' => $attempt->expected_amount, 'bank_response_code' => substr($brc, 0, 8), 'transaction_id' => $txnId, 'installment' => sevenbytetosla_installment_count($attempt->currency), 'status' => 'reconciliation_required', 'safe_result' => sevenbytetosla_safe_json($post), 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')));
        $capsule::table($table)->where('id', $attempt->id)->update(array('status' => 'reconciliation_required', 'bank_response_code' => substr($brc, 0, 8), 'md_status' => substr($md, 0, 4), 'safe_result' => sevenbytetosla_safe_json($post), 'updated_at' => date('Y-m-d H:i:s')));
        return 'reconciliation_required';
    }
    $capsule::connection()->transaction(function () use ($capsule, $table, $transactionTable, $attempt, $post, $orderId, $brc, $md, $txnId) {
        $locked = $capsule::table($table)->where('id', $attempt->id)->lockForUpdate()->first();
        if ($locked->status === 'paid') { return; }
        if ($capsule::table($transactionTable)->where('order_id', $orderId)->exists()) { return; }
        $installment = sevenbytetosla_installment_count($attempt->currency);
        $rates = json_decode(sevenbytetosla_setting('commission_rates', '{}'), true);
        $rate = is_array($rates) && isset($rates[$installment]) ? (float) $rates[$installment] : 0;
        $estimatedCommission = number_format(round(((float) $attempt->expected_amount * $rate) / 100, 2), 2, '.', '');
        $capsule::table($transactionTable)->insert(array('attempt_id' => $attempt->id, 'invoice_id' => $attempt->invoice_id, 'client_id' => $attempt->client_id, 'order_id' => $orderId, 'environment' => $attempt->environment, 'currency' => $attempt->currency, 'invoice_amount' => $attempt->expected_amount, 'total_amount' => $attempt->expected_amount, 'merchant_commission' => $estimatedCommission, 'bank_response_code' => substr($brc, 0, 8), 'transaction_id' => $txnId, 'installment' => $installment, 'status' => 'processing', 'safe_result' => sevenbytetosla_safe_json($post), 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')));
        checkCbInvoiceID((int) $attempt->invoice_id, 'sevenbytetosla');
        checkCbTransID($orderId);
        addInvoicePayment((int) $attempt->invoice_id, $orderId, (string) $attempt->expected_amount, 0, 'sevenbytetosla');
        $capsule::table($transactionTable)->where('order_id', $orderId)->update(array('status' => 'paid', 'updated_at' => date('Y-m-d H:i:s')));
        $capsule::table($table)->where('id', $attempt->id)->update(array('status' => 'paid', 'bank_response_code' => substr($brc, 0, 8), 'md_status' => substr($md, 0, 4), 'installment' => $installment, 'safe_result' => sevenbytetosla_safe_json($post), 'updated_at' => date('Y-m-d H:i:s')));
    });
    return 'paid';
}

function sevenbytetosla_safe_json(array $data)
{
    unset($data['Hash'], $data['hash'], $data['HashParameters'], $data['hashParameters']);
    return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
