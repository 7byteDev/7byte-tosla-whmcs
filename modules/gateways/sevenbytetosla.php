<?php
/**
 * TOSLA Payment Module v1.0
 * Copyright (c) 7byte.dev
 */
if (!defined('WHMCS')) { die('This file cannot be accessed directly'); }

function sevenbytetosla_MetaData()
{
    return array('DisplayName' => 'TOSLA Payment Module v1.0', 'APIVersion' => '1.1');
}

function sevenbytetosla_config()
{
    return array(
        'FriendlyName' => array('Type' => 'System', 'Value' => 'Pay with TOSLA'),
        'instructions' => array('Type' => 'textarea', 'FriendlyName' => 'Customer instructions', 'Description' => 'Optional localized instructions shown on the invoice.'),
    );
}

function sevenbytetosla_link($params)
{
    $root = dirname(__FILE__) . '/sevenbytetosla/';
    require_once $root . 'lib/Support.php';
    $url = sevenbytetosla_module_url($params, 'checkout.php');
    $label = htmlspecialchars(sevenbytetosla_text('pay', $params), ENT_QUOTES, 'UTF-8');
    $invoice = (int) $params['invoiceid'];
    $token = hash_hmac('sha256', $invoice . '|' . (int) $params['clientdetails']['userid'], sevenbytetosla_local_key());
    return '<form method="post" action="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '"><input type="hidden" name="invoiceid" value="' . $invoice . '"><input type="hidden" name="guard" value="' . $token . '"><button class="btn btn-primary" type="submit">' . $label . '</button></form>';
}

/** Native WHMCS refund -> TOSLA refund API (partial supported). */
function sevenbytetosla_refund($params)
{
    require_once dirname(__FILE__) . '/sevenbytetosla/lib/Payments.php';
    try {
        $capsule = 'WHMCS\\Database\\Capsule';
        $row = $capsule::table(sevenbytetosla_table('transactions'))->where('order_id', (string) $params['transid'])->first();
        if (!$row || !in_array($row->status, array('paid', 'partially_refunded'), true)) { throw new RuntimeException('Original payment was not found or is not refundable'); }
        if ((string) $row->currency !== strtoupper((string) $params['currency'])) { throw new RuntimeException('Refund currency does not match the original payment'); }
        $ledgerAmount = sevenbytetosla_money($params['amount']);
        $ledgerCents = sevenbytetosla_cents($ledgerAmount);
        if ($ledgerCents <= 0 || $ledgerCents > sevenbytetosla_cents($row->invoice_amount)) { throw new RuntimeException('Refund amount must be positive and within the original invoice payment'); }
        $ref = bin2hex(random_bytes(20));
        $capsule::connection()->transaction(function () use ($capsule, $row, $ref, $ledgerAmount, $ledgerCents) {
            $locked = $capsule::table(sevenbytetosla_table('transactions'))->where('id', $row->id)->lockForUpdate()->first();
            if (!$locked || !in_array($locked->status, array('paid', 'partially_refunded'), true)) { throw new RuntimeException('Payment is no longer refundable'); }
            $reserved = sevenbytetosla_cents($capsule::table(sevenbytetosla_table('reversals'))->where('transaction_row_id', $row->id)->whereNotIn('status', array('failed'))->sum('ledger_amount'));
            if ($ledgerCents > sevenbytetosla_cents($locked->invoice_amount) - $reserved) { throw new RuntimeException('Refund exceeds the remaining WHMCS refundable balance'); }
            $capsule::table(sevenbytetosla_table('reversals'))->insert(array('request_ref' => $ref, 'transaction_row_id' => $row->id, 'order_id' => $row->order_id, 'operation' => 'refund', 'amount' => $ledgerAmount, 'ledger_amount' => $ledgerAmount, 'currency' => $row->currency, 'status' => 'processing', 'admin_id' => isset($_SESSION['adminid']) ? (int) $_SESSION['adminid'] : null, 'reason' => 'Native WHMCS refund action', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')));
        });
        $result = sevenbytetosla_api($row->environment)->refund($row->order_id, $ledgerCents);
        $code = isset($result['Code']) ? (int) $result['Code'] : (isset($result['code']) ? (int) $result['code'] : -1);
        if ($code !== 0) { throw new RuntimeException('TOSLA refund failed: ' . (isset($result['Message']) ? strip_tags((string) $result['Message']) : 'provider rejected the refund')); }
        $capsule::table(sevenbytetosla_table('reversals'))->where('request_ref', $ref)->update(array('status' => 'complete', 'provider_reference' => isset($result['TransactionId']) ? $result['TransactionId'] : null, 'safe_result' => json_encode($result), 'updated_at' => date('Y-m-d H:i:s')));
        $refunded = sevenbytetosla_cents($capsule::table(sevenbytetosla_table('reversals'))->where('transaction_row_id', $row->id)->where('status', 'complete')->sum('ledger_amount'));
        $status = $refunded >= sevenbytetosla_cents($row->invoice_amount) ? 'refunded' : 'partially_refunded';
        $capsule::table(sevenbytetosla_table('transactions'))->where('id', $row->id)->update(array('status' => $status, 'updated_at' => date('Y-m-d H:i:s')));
        return array('status' => 'success', 'transid' => isset($result['TransactionId']) ? $result['TransactionId'] : $ref, 'fees' => '0.00', 'rawdata' => array('orderId' => $row->order_id, 'refund' => $ledgerAmount, 'currency' => $row->currency, 'reference' => $ref));
    } catch (Throwable $e) {
        if (isset($ref)) { $capsule::table(sevenbytetosla_table('reversals'))->where('request_ref', $ref)->where('status', 'processing')->update(array('status' => 'reconciliation_required', 'updated_at' => date('Y-m-d H:i:s'))); }
        return array('status' => 'error', 'rawdata' => array('message' => $e->getMessage()));
    }
}
