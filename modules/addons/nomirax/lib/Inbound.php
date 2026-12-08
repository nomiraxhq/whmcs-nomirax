<?php

namespace NomiraX\Whmcs;

use WHMCS\Database\Capsule;

/**
 * Handles what NomiraX sends (endpoint.php): ticket.reply, ticket.close, ticket.reopen.
 * Answers [httpStatus, body]. A 4xx tells NomiraX the request itself cannot succeed (it stops
 * retrying and shows the reason on the integration screen); a 5xx makes it retry.
 */
final class Inbound
{
    public const MAX_SKEW_SECONDS = 300;

    /** @return array{0:int,1:array} */
    public function handle(string $body, string $timestamp, string $signature, string $deliveryId, string $event): array
    {
        $settings = Settings::load();
        if (!$settings->isConfigured()) {
            return [503, ['ok' => false, 'error' => 'The NomiraX module is not configured (address and API key).']];
        }
        if (!ctype_digit($timestamp) || abs(time() - (int) $timestamp) > self::MAX_SKEW_SECONDS) {
            return [401, ['ok' => false, 'error' => 'Missing or stale timestamp; check the server clock.']];
        }
        $expected = Client::sign($settings->apiKey(), (int) $timestamp, $body);
        if ($signature === '' || !hash_equals($expected, trim($signature))) {
            return [401, ['ok' => false, 'error' => 'Invalid signature: the API key in the module does not match NomiraX.']];
        }

        $payload = json_decode($body, true);
        if (!is_array($payload)) {
            return [400, ['ok' => false, 'error' => 'The body is not JSON.']];
        }
        $type = (string) ($payload['event'] ?? $event);
        $deliveryId = $deliveryId !== '' ? $deliveryId : (string) ($payload['deliveryId'] ?? '');
        if ($deliveryId === '' || strlen($deliveryId) > 64) {
            return [400, ['ok' => false, 'error' => 'Missing delivery id.']];
        }

        // Retried delivery: answer as the first time, do not write the reply again.
        $seen = Capsule::table('mod_nomirax_deliveries')->where('delivery_id', $deliveryId)->first();
        if ($seen) {
            return [200, ['ok' => true, 'duplicate' => true, 'panelMessageId' => $seen->reply_id ? Events::replyKey((int) $seen->reply_id) : null]];
        }

        $ticketId = (int) ($payload['ticket']['panelTicketId'] ?? 0);
        $ticket = $ticketId > 0 ? Capsule::table('tbltickets')->where('id', $ticketId)->first() : null;
        if (!$ticket) {
            return [404, ['ok' => false, 'error' => 'No WHMCS ticket ' . $ticketId . '.']];
        }

        try {
            switch ($type) {
                case 'ticket.reply':
                    return $this->reply($settings, $deliveryId, $ticketId, $payload['message'] ?? []);
                case 'ticket.close':
                    return $this->status($deliveryId, $type, $ticketId, 'Closed');
                case 'ticket.reopen':
                    return $this->status($deliveryId, $type, $ticketId, 'Open');
                default:
                    return [400, ['ok' => false, 'error' => 'Unknown event ' . $type . '.']];
            }
        } catch (\Throwable $e) {
            logActivity('NomiraX: a delivery from NomiraX failed: ' . $e->getMessage());
            return [500, ['ok' => false, 'error' => $e->getMessage()]];
        }
    }

    /** @return array{0:int,1:array} */
    private function reply(Settings $settings, string $deliveryId, int $ticketId, array $message): array
    {
        $username = (string) ($message['staffId'] ?? '');
        $admin = $username !== '' ? Capsule::table('tbladmins')->where('username', $username)->first() : null;
        if (!$admin || (int) $admin->disabled !== 0) {
            return [422, ['ok' => false, 'error' => 'WHMCS has no active admin "' . $username . '" to write the reply as. Check the staff mapping in NomiraX.']];
        }
        $text = trim((string) ($message['body'] ?? ''));
        $files = [];
        $client = new Client($settings);
        foreach (($message['attachments'] ?? []) as $a) {
            $path = (string) ($a['path'] ?? '');
            if ($path === '') {
                continue;
            }
            $files[] = ['name' => (string) ($a['name'] ?? 'file'), 'data' => base64_encode($client->download($path))];
        }
        if ($text === '' && count($files) === 0) {
            return [400, ['ok' => false, 'error' => 'The reply is empty.']];
        }

        $before = (int) Capsule::table('tblticketreplies')->where('tid', $ticketId)->max('id');
        $params = [
            'ticketid' => $ticketId,
            'message' => $text !== '' ? $text : '-',
            'adminusername' => $username,
            'markdown' => true,
        ];
        if (count($files) > 0) {
            $params['attachments'] = base64_encode(json_encode($files));
        }
        $result = localAPI('AddTicketReply', $params);
        if (($result['result'] ?? '') !== 'success') {
            return [422, ['ok' => false, 'error' => 'WHMCS refused the reply: ' . ($result['message'] ?? 'unknown error')]];
        }
        // AddTicketReply does not return the reply's id: it is the newest reply of the ticket.
        $replyId = (int) Capsule::table('tblticketreplies')->where('tid', $ticketId)->where('id', '>', $before)->max('id');

        Capsule::table('mod_nomirax_deliveries')->insert([
            'delivery_id' => $deliveryId,
            'event_type' => 'ticket.reply',
            'ticket_id' => $ticketId,
            'reply_id' => $replyId ?: null,
            'received_at' => gmdate('Y-m-d H:i:s'),
        ]);
        return [200, ['ok' => true, 'panelMessageId' => $replyId ? Events::replyKey($replyId) : null]];
    }

    /** @return array{0:int,1:array} */
    private function status(string $deliveryId, string $type, int $ticketId, string $status): array
    {
        $current = (string) Capsule::table('tbltickets')->where('id', $ticketId)->value('status');
        $alreadyThere = strcasecmp($current, $status) === 0 || ($status === 'Open' && strcasecmp($current, 'Closed') !== 0);
        if (!$alreadyThere) {
            $result = localAPI('UpdateTicket', ['ticketid' => $ticketId, 'status' => $status]);
            if (($result['result'] ?? '') !== 'success') {
                return [422, ['ok' => false, 'error' => 'WHMCS refused the status change: ' . ($result['message'] ?? 'unknown error')]];
            }
        }
        Capsule::table('mod_nomirax_deliveries')->insert([
            'delivery_id' => $deliveryId,
            'event_type' => $type,
            'ticket_id' => $ticketId,
            'reply_id' => null,
            'received_at' => gmdate('Y-m-d H:i:s'),
        ]);
        return [200, ['ok' => true]];
    }
}
