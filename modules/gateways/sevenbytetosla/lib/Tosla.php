<?php
if (!defined('WHMCS')) { die('This file cannot be accessed directly'); }

/**
 * TOSLA (Aktif Bank) Payment API client. Every request carries an HMAC-free
 * SHA-512 hash: Base64(SHA512(apiPass + clientId + apiUser + rnd + timeSpan)).
 * Amounts are integer minor units (kurus). Currency is numeric ISO 4217.
 */
class SevenbyteToslaApi
{
    private $baseUrl; private $clientId; private $apiUser; private $apiPass;
    public function __construct($environment, $clientId, $apiUser, $apiPass)
    {
        $this->baseUrl = $environment === 'live' ? 'https://entegrasyon.tosla.com' : 'https://prepentegrasyon.tosla.com';
        $this->clientId = $clientId; $this->apiUser = $apiUser; $this->apiPass = $apiPass;
    }

    public function baseUrl() { return $this->baseUrl; }
    public function clientId() { return $this->clientId; }
    public function apiUser() { return $this->apiUser; }

    private static function timeSpan() { return gmdate('YmdHis', time() + 3 * 3600); } // GMT+3
    private static function rnd() { return bin2hex(random_bytes(8)); }

    /** Request auth hash: Base64(SHA512(apiPass + clientId + apiUser + rnd + timeSpan)). */
    private function requestHash($rnd, $timeSpan)
    {
        return base64_encode(hash('sha512', $this->apiPass . $this->clientId . $this->apiUser . $rnd . $timeSpan, true));
    }

    /** Merge the common auth block (clientId/apiUser/rnd/timeSpan/hash) into a payload. */
    private function withAuth(array $payload)
    {
        $rnd = self::rnd(); $ts = self::timeSpan();
        return array_merge(array(
            'clientId' => $this->clientId, 'apiUser' => $this->apiUser,
            'rnd' => $rnd, 'timeSpan' => $ts, 'hash' => $this->requestHash($rnd, $ts),
        ), $payload);
    }

    /** Opens a 3D session; returns the full decoded response (expects Code==0, ThreeDSessionId). */
    public function threeDPayment(array $payment) { return $this->post('/api/Payment/ThreeDPayment', $this->withAuth($payment)); }
    public function inquiry($orderId) { return $this->post('/api/Payment/inquiry', $this->withAuth(array('OrderId' => $orderId))); }
    public function refund($orderId, $amountMinor) { return $this->post('/api/Payment/refund', $this->withAuth(array('OrderId' => $orderId, 'Amount' => (string) $amountMinor))); }
    public function voidPayment($orderId) { return $this->post('/api/Payment/void', $this->withAuth(array('OrderId' => $orderId))); }

    /** URL the customer is sent to (hosted 3DS / common payment page). */
    public function hostedUrl($threeDSessionId) { return $this->baseUrl . '/api/Payment/ThreeDSecure/' . rawurlencode($threeDSessionId); }

    /**
     * Verify a callback: Base64(SHA512(apiPass + <fields in documented order>)) must equal the posted Hash.
     * Documented order: ClientId + ApiUser + OrderId + MdStatus + BankResponseCode + BankResponseMessage + RequestStatus.
     * TOSLA also sends HashParameters (that exact concatenation); if present we hash apiPass + HashParameters.
     */
    public function verifyCallback(array $post)
    {
        $posted = isset($post['Hash']) ? (string) $post['Hash'] : (isset($post['hash']) ? (string) $post['hash'] : '');
        if ($posted === '') { return false; }
        $g = function ($k) use ($post) { foreach (array($k, lcfirst($k)) as $kk) { if (isset($post[$kk])) { return (string) $post[$kk]; } } return ''; };
        $hp = $g('HashParameters');
        if ($hp !== '') { $base = $this->apiPass . $hp; }
        else { $base = $this->apiPass . $g('ClientId') . $g('ApiUser') . $g('OrderId') . $g('MdStatus') . $g('BankResponseCode') . $g('BankResponseMessage') . $g('RequestStatus'); }
        $calc = base64_encode(hash('sha512', $base, true));
        return hash_equals($calc, $posted);
    }

    private function post($path, array $fields)
    {
        if (!function_exists('curl_init')) { throw new RuntimeException('PHP cURL extension is required'); }
        $body = json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $ch = curl_init($this->baseUrl . $path);
        curl_setopt_array($ch, array(
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => array('Content-Type: application/json', 'Accept: application/json'),
        ));
        $response = curl_exec($ch); $error = curl_error($ch); $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        if ($response === false) { throw new RuntimeException('TOSLA request outcome is uncertain: ' . $error); }
        $decoded = json_decode($response, true);
        if (!is_array($decoded)) { throw new RuntimeException('TOSLA returned an invalid response (HTTP ' . $status . ')'); }
        $decoded['_httpStatus'] = $status;
        return $decoded;
    }
}

function sevenbytetosla_api($environment = null)
{
    if ($environment === null) { $environment = sevenbytetosla_setting('test_mode', '1') === '1' ? 'test' : 'live'; }
    $clientId = sevenbytetosla_setting('client_id', '');
    $apiUser = sevenbytetosla_setting('api_user', '');
    $apiPass = sevenbytetosla_setting('api_pass', '');
    if (!$clientId || !$apiUser || !$apiPass) { throw new RuntimeException('TOSLA credentials are not configured'); }
    return new SevenbyteToslaApi($environment, $clientId, $apiUser, sevenbytetosla_decrypt($apiPass));
}
