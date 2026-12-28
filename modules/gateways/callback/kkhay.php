<?php
/**
 * K Khay Webhook & IPN Callback Handler for WHMCS
 *
 * Receives cryptographic webhook notifications from K Khay,
 * validates HMAC-SHA256 signatures (fail-closed), cross-verifies invoice
 * settlement against the K Khay API, prevents duplicate payments,
 * and marks WHMCS invoices as paid automatically.
 *
 * @package    Kkhay_WHMCS
 * @author     K Khay <support@kkhay.com>
 * @license    MIT
 * @link       https://kkhay.com
 */

// Initialize WHMCS framework
require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';
require_once __DIR__ . '/../../../includes/invoicefunctions.php';
require_once __DIR__ . '/../kkhay/lib/Client.php';

// Gateway module name
$gatewayModuleName = 'kkhay';
$gatewayParams = getGatewayVariables($gatewayModuleName);

// Die if gateway is not active
if (!$gatewayParams['type']) {
    http_response_code(400);
    die('Module Not Activated');
}

// Retrieve raw payload
$rawPayload = file_get_contents('php://input');
$signatureHeader = $_SERVER['HTTP_X_KKHAY_SIGNATURE'] ?? $_SERVER['HTTP_X_SIGNATURE'] ?? '';

if (empty($rawPayload)) {
    http_response_code(400);
    die('Empty payload');
}

// Fail closed: always require a configured webhook secret and valid HMAC-SHA256 signature.
$webhookSecret = trim((string) ($gatewayParams['webhookSecret'] ?? ''));
if ($webhookSecret === '') {
    logTransaction($gatewayParams['name'], [], 'Webhook rejected: Webhook / IPN Secret is not configured');
    http_response_code(503);
    die('Webhook secret is not configured');
}

$providedSignature = trim((string) $signatureHeader);
if ($providedSignature === '') {
    logTransaction($gatewayParams['name'], [], 'Webhook rejected: Missing signature header');
    http_response_code(401);
    die('Missing signature header');
}

$computedSignature = strtolower(hash_hmac('sha256', $rawPayload, $webhookSecret));
if (!hash_equals($computedSignature, strtolower($providedSignature))) {
    logTransaction($gatewayParams['name'], [
        'header' => $providedSignature,
    ], 'Webhook rejected: Invalid signature');
    http_response_code(403);
    die('Invalid signature');
}

// Parse JSON
$event = json_decode($rawPayload, true);
if (!is_array($event)) {
    http_response_code(400);
    die('Invalid JSON payload');
}

$eventType = (string) ($event['event'] ?? '');
$data = isset($event['data']) && is_array($event['data']) ? $event['data'] : $event;

// Extract invoice and transaction parameters (supports snake_case and camelCase)
$kkhayInvoiceId = trim((string) ($data['invoice_id'] ?? $data['invoiceId'] ?? $data['id'] ?? ''));
$whmcsInvoiceId = $data['order_id'] ?? $data['orderId'] ?? $data['externalId'] ?? ($data['metadata']['whmcsInvoiceId'] ?? null);
$priceAmount = $data['price_amount'] ?? $data['priceAmount'] ?? $data['amount'] ?? $data['amountPaid'] ?? null;
$txHash = trim((string) ($data['tx_hash'] ?? $data['txHash'] ?? $data['transactionHash'] ?? $kkhayInvoiceId));
$fee = (float) ($data['fee_amount'] ?? $data['feeAmount'] ?? $data['fee'] ?? 0);

if (empty($whmcsInvoiceId) || $kkhayInvoiceId === '') {
    logTransaction($gatewayParams['name'], $event, 'Webhook rejected: Missing WHMCS invoice ID or K Khay invoice ID');
    http_response_code(400);
    echo json_encode(['status' => 'error', 'reason' => 'Missing order_id or invoice_id']);
    exit;
}

// Validate WHMCS invoice ID exists and is assigned to this gateway
$invoiceId = checkCbInvoiceID($whmcsInvoiceId, $gatewayParams['name']);

switch ($eventType) {
    case 'payment.paid':
    case 'payment.finished':
    case 'invoice.paid':
    case 'invoice.completed':
        $apiKey = trim((string) ($gatewayParams['apiKey'] ?? ''));
        $apiBaseUrl = trim((string) ($gatewayParams['apiBaseUrl'] ?? 'https://api.kkhay.com'));
        if ($apiBaseUrl === '') {
            $apiBaseUrl = 'https://api.kkhay.com';
        }

        if ($apiKey === '') {
            logTransaction($gatewayParams['name'], $event, 'Webhook rejected: Gateway API Key is not configured for verification');
            http_response_code(503);
            die('Gateway API key is not configured');
        }

        try {
            $client = new \Kkhay\Whmcs\Client($apiKey, $apiBaseUrl);
            $verifiedRes = $client->getInvoice($kkhayInvoiceId);
            $verifiedInvoice = $verifiedRes['invoice'] ?? $verifiedRes['data'] ?? $verifiedRes;
        } catch (\Throwable $e) {
            logTransaction($gatewayParams['name'], [
                'invoiceId' => $kkhayInvoiceId,
                'error' => $e->getMessage(),
            ], 'Webhook rejected: Failed to verify invoice with K Khay API');
            http_response_code(502);
            echo json_encode(['status' => 'error', 'reason' => 'Invoice verification failed']);
            exit;
        }

        $verifiedStatus = strtoupper(trim((string) ($verifiedInvoice['status'] ?? '')));
        if ($verifiedStatus !== 'PAID') {
            logTransaction($gatewayParams['name'], [
                'invoiceId' => $kkhayInvoiceId,
                'status' => $verifiedStatus,
            ], 'Webhook rejected: Invoice is not PAID on K Khay API');
            http_response_code(400);
            echo json_encode(['status' => 'error', 'reason' => 'Invoice is not marked PAID']);
            exit;
        }

        if (isset($verifiedInvoice['orderId']) && $verifiedInvoice['orderId'] !== null && (string) $verifiedInvoice['orderId'] !== '') {
            if ((string) $verifiedInvoice['orderId'] !== (string) $invoiceId) {
                logTransaction($gatewayParams['name'], [
                    'expectedOrderId' => (string) $invoiceId,
                    'verifiedOrderId' => (string) $verifiedInvoice['orderId'],
                ], 'Webhook rejected: Invoice orderId mismatch');
                http_response_code(400);
                echo json_encode(['status' => 'error', 'reason' => 'Order ID mismatch']);
                exit;
            }
        }

        $verifiedAmount = (float) ($verifiedInvoice['priceAmount'] ?? $verifiedInvoice['amount'] ?? $priceAmount ?? 0);
        if ($verifiedAmount <= 0) {
            logTransaction($gatewayParams['name'], $verifiedInvoice, 'Webhook rejected: Invalid verified payment amount');
            http_response_code(400);
            echo json_encode(['status' => 'error', 'reason' => 'Invalid payment amount']);
            exit;
        }

        if ($txHash === '') {
            $txHash = $kkhayInvoiceId;
        }

        // Check for replay attacks or duplicate transaction processing
        checkCbTransID($txHash);

        // Apply payment to WHMCS invoice
        addInvoicePayment(
            $invoiceId,
            $txHash,
            $verifiedAmount,
            $fee,
            $gatewayModuleName
        );

        logTransaction($gatewayParams['name'], $event, 'Successful Payment Applied (verified via K Khay API)');
        http_response_code(200);
        echo json_encode(['status' => 'success', 'message' => 'Payment applied to Invoice #' . $invoiceId]);
        break;

    case 'payment.confirming':
        logTransaction($gatewayParams['name'], $event, 'Payment Confirming On-Chain');
        http_response_code(200);
        echo json_encode(['status' => 'confirming_logged']);
        break;

    case 'invoice.partial':
        logTransaction($gatewayParams['name'], $event, 'Partial Payment Received (' . (string) $priceAmount . ')');
        http_response_code(200);
        echo json_encode(['status' => 'partial_logged']);
        break;

    case 'payment.failed':
    case 'invoice.expired':
    case 'invoice.canceled':
    case 'invoice.cancelled':
        logTransaction($gatewayParams['name'], $event, 'Invoice ' . $eventType);
        http_response_code(200);
        echo json_encode(['status' => 'acknowledged']);
        break;

    default:
        logTransaction($gatewayParams['name'], $event, 'Webhook Event Ignored: ' . $eventType);
        http_response_code(200);
        echo json_encode(['status' => 'ignored']);
        break;
}
