<?php
/**
 * XPayr webhook callback for Zen Cart.
 *
 * @license GPL-2.0-or-later https://www.gnu.org/licenses/gpl-2.0.html
 * @copyright Copyright (c) 2024 XPayr - https://xpayr.com
 */

require('includes/application_top.php');

header('Content-Type: application/json; charset=utf-8');

function xpayr_cfg($key, $default = '')
{
    global $db;

    if (defined($key)) {
        return constant($key);
    }

    $query = $db->Execute(
        "SELECT configuration_value FROM " . TABLE_CONFIGURATION . " WHERE configuration_key = '" . zen_db_input($key) . "' LIMIT 1"
    );

    if ($query->EOF) {
        return $default;
    }

    return (string) $query->fields['configuration_value'];
}

function xpayr_transaction_table()
{
    return DB_PREFIX . 'xpayr_transactions';
}

function xpayr_log($message, $force = false)
{
    $debug = xpayr_cfg('MODULE_PAYMENT_XPAYR_DEBUG', 'False') === 'True';
    if (!$force && !$debug) {
        return;
    }

    $line = '[' . date('c') . '] ' . (string) $message . "\n";
    $logPath = DIR_FS_LOGS . '/xpayr-zencart.log';
    @file_put_contents($logPath, $line, FILE_APPEND);
}

function xpayr_json_response($code, array $payload)
{
    http_response_code($code);
    echo json_encode($payload);
    exit;
}

$raw = file_get_contents('php://input');
if (!is_string($raw) || trim($raw) === '') {
    xpayr_json_response(400, ['ok' => false, 'error' => 'empty payload']);
}

$secret = trim((string) xpayr_cfg('MODULE_PAYMENT_XPAYR_WEBHOOK_SECRET', ''));
if ($secret === '') {
    // Fail closed: never accept an unsigned webhook.
    xpayr_log('Webhook rejected: no webhook secret configured', true);
    xpayr_json_response(503, ['ok' => false, 'error' => 'webhook_secret_not_configured']);
}
{
    $headerSig = isset($_SERVER['HTTP_X_XPAYR_SIGNATURE']) ? trim((string) $_SERVER['HTTP_X_XPAYR_SIGNATURE']) : '';
    if (strpos($headerSig, 'sha256=') === 0) {
        $headerSig = substr($headerSig, 7);
    }

    $expected = hash_hmac('sha256', $raw, $secret);
    if ($headerSig === '' || !hash_equals($expected, $headerSig)) {
        xpayr_log('Webhook signature mismatch', true);
        xpayr_json_response(401, ['ok' => false, 'error' => 'invalid signature']);
    }
}

require_once DIR_FS_CATALOG . 'includes/classes/XpayrWebhookGuard.php';

$event = XpayrWebhookGuard::parseEvent($raw);
if ($event === null) {
    xpayr_json_response(400, ['ok' => false, 'error' => 'invalid json']);
}

$eventType = $event['type'] === 'payment.confirmed' ? 'payment.completed' : $event['type'];
$sessionId = $event['session_id'];
$invoiceId = '';
$meta = $event['metadata'];
$orderReference = trim((string) ($meta['order_id'] ?? ''));
$orderId = isset($meta['zencart_order_id']) ? (int) $meta['zencart_order_id'] : 0;

if ($sessionId === '' || $orderId <= 0) {
    xpayr_json_response(400, ['ok' => false, 'error' => 'order reference missing']);
}
if (!in_array($eventType, ['payment.completed', 'payment.failed', 'payment.expired'], true)) {
    xpayr_json_response(200, ['ok' => true, 'ignored' => true]);
}

$table = xpayr_transaction_table();
$storedSession = '';
$q = $db->Execute("SELECT session_id FROM " . $table . " WHERE order_id = '" . (int) $orderId . "' LIMIT 1");
if (!$q->EOF) {
    $storedSession = trim((string) $q->fields['session_id']);
}

$orderRow = $db->Execute("SELECT orders_status, order_total FROM " . TABLE_ORDERS . " WHERE orders_id = '" . (int) $orderId . "' LIMIT 1");
if ($orderRow->EOF) {
    xpayr_log('Order not found for webhook, order ' . (int) $orderId, true);
    xpayr_json_response(404, ['ok' => false, 'error' => 'order not found']);
}

// A valid signature is not enough: ask the XPayr API about this session and make sure
// it belongs to this order, is live, and covers the order total.
$apiSecret = trim((string) xpayr_cfg('MODULE_PAYMENT_XPAYR_SECRET_KEY', ''));
$api = XpayrWebhookGuard::fetchSession((string) xpayr_cfg('MODULE_PAYMENT_XPAYR_API_BASE_URL', 'https://xpayr.com/api/v1'), $apiSecret, $sessionId);
if (empty($api['ok'])) {
    xpayr_log('Webhook not applied: XPayr API could not confirm session ' . $sessionId, true);
    xpayr_json_response(503, ['ok' => false, 'error' => 'api unavailable']);
}

$verdict = XpayrWebhookGuard::evaluate($event, $api, [
    'order_ref' => (string) $orderId,
    'ref_keys' => ['zencart_order_id'],
    'order_total' => (float) $orderRow->fields['order_total'],
    'currency' => (string) xpayr_cfg('MODULE_PAYMENT_XPAYR_CURRENCY', 'USDC'),
    'secret_key' => $apiSecret,
    'stored_session' => $storedSession,
    'require_paid' => $eventType === 'payment.completed',
]);
if (empty($verdict['ok'])) {
    xpayr_log('Webhook rejected for order ' . (int) $orderId . ': ' . $verdict['reason'], true);
    xpayr_json_response(409, ['ok' => false, 'error' => 'rejected', 'reason' => $verdict['reason']]);
}

$paidStatus = (int) xpayr_cfg('MODULE_PAYMENT_XPAYR_ORDER_STATUS_ID_PAID', '2');
$failedStatus = (int) xpayr_cfg('MODULE_PAYMENT_XPAYR_ORDER_STATUS_ID_FAILED', '1');
$defaultStatus = (int) xpayr_cfg('MODULE_PAYMENT_XPAYR_ORDER_STATUS_ID', '1');
$currentStatus = (int) $orderRow->fields['orders_status'];

if ($eventType === 'payment.completed') {
    $newStatus = $paidStatus;
    $historyComment = 'XPayr payment completed (confirmed by XPayr API)';
    $txStatus = 'completed';
} elseif ($eventType === 'payment.failed') {
    $newStatus = $failedStatus;
    $historyComment = 'XPayr payment failed';
    $txStatus = 'failed';
} else {
    $newStatus = $failedStatus;
    $historyComment = 'XPayr payment expired';
    $txStatus = 'expired';
}

if ($currentStatus === $paidStatus && $eventType === 'payment.completed') {
    xpayr_json_response(200, ['ok' => true, 'already' => true]);
}
if ($currentStatus !== $defaultStatus) {
    // Paid, cancelled, shipped or refunded orders are never changed by a webhook.
    xpayr_json_response(200, ['ok' => true, 'ignored' => 'order not awaiting payment']);
}

$db->Execute(
    "UPDATE " . TABLE_ORDERS . "
     SET orders_status = '" . (int) $newStatus . "', last_modified = now()
     WHERE orders_id = '" . (int) $orderId . "'"
);

$comment = $historyComment;
if ($sessionId !== '') {
    $comment .= ' | session: ' . $sessionId;
}
if ($invoiceId !== '') {
    $comment .= ' | invoice: ' . $invoiceId;
}

$db->Execute(
    "INSERT INTO " . TABLE_ORDERS_STATUS_HISTORY . "
    (orders_id, orders_status_id, date_added, customer_notified, comments)
    VALUES
    ('" . (int) $orderId . "', '" . (int) $newStatus . "', now(), 0, '" . zen_db_input($comment) . "')"
);

$safeSession = zen_db_input(substr((string) $sessionId, 0, 80));
$safeInvoice = zen_db_input(substr((string) $invoiceId, 0, 32));
$safeReference = zen_db_input(substr((string) $orderReference, 0, 64));
$safeStatus = zen_db_input(substr((string) $txStatus, 0, 32));
$safePayload = zen_db_input(substr($raw, 0, 60000));

$exists = $db->Execute("SELECT id FROM " . $table . " WHERE order_id = '" . (int) $orderId . "' LIMIT 1");
if ($exists->EOF) {
    $db->Execute(
        "INSERT INTO " . $table . "
        (order_id, order_reference, session_id, invoice_id, payment_url, status, payload_json, created_at, updated_at)
        VALUES
        ('" . (int) $orderId . "', '" . $safeReference . "', '" . $safeSession . "', '" . $safeInvoice . "', '', '" . $safeStatus . "', '" . $safePayload . "', now(), now())"
    );
} else {
    $db->Execute(
        "UPDATE " . $table . "
         SET session_id = IF('" . $safeSession . "'='', session_id, '" . $safeSession . "'),
             invoice_id = IF('" . $safeInvoice . "'='', invoice_id, '" . $safeInvoice . "'),
             order_reference = IF('" . $safeReference . "'='', order_reference, '" . $safeReference . "'),
             status = '" . $safeStatus . "',
             payload_json = '" . $safePayload . "',
             updated_at = now()
         WHERE order_id = '" . (int) $orderId . "'"
    );
}

xpayr_json_response(200, ['ok' => true]);
