<?php
/**
 * NomiraX for WHMCS: what NomiraX sends to WHMCS.
 *
 * NomiraX posts here (the address the module reports in its heartbeat) an agent's reply, a close
 * or a reopen, signed with the module's API key: X-NomiraX-Timestamp and
 * X-NomiraX-Signature = sha256=hex(HMAC-SHA256(key, "{timestamp}.{body}")). A reply is written as a
 * staff reply under the agent's own WHMCS admin username; WHMCS sends the customer its usual e-mail.
 * Every delivery is answered idempotently by its X-NomiraX-Delivery id.
 */

use NomiraX\Whmcs\Inbound;

define('NOMIRAX_ENDPOINT', true);

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/lib/autoload.php';

header('Content-Type: application/json');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'POST only']);
    exit;
}

$body = (string) file_get_contents('php://input');
$headers = function_exists('getallheaders') ? array_change_key_case(getallheaders(), CASE_LOWER) : [];
$header = function (string $name) use ($headers) {
    $key = strtolower($name);
    if (isset($headers[$key])) {
        return (string) $headers[$key];
    }
    $server = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    return (string) ($_SERVER[$server] ?? '');
};

[$status, $answer] = (new Inbound())->handle(
    $body,
    $header('X-NomiraX-Timestamp'),
    $header('X-NomiraX-Signature'),
    $header('X-NomiraX-Delivery'),
    $header('X-NomiraX-Event')
);
http_response_code($status);
echo json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
