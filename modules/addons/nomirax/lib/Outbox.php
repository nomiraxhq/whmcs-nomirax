<?php

namespace NomiraX\Whmcs;

use WHMCS\Database\Capsule;

/**
 * Events waiting to reach NomiraX. A hook writes the event here and tries to send it at once with a
 * short timeout (the customer's page must never wait long); whatever is not through is retried by the
 * WHMCS cron. NomiraX answers every event idempotently, so a retry is always safe.
 */
final class Outbox
{
    private const BATCH = 20;
    /** Above this the batch is sent one event at a time (attachments are inline, base64). */
    private const MAX_BATCH_BYTES = 20 * 1024 * 1024;

    /** Queues an event; returns its row id, or null when it is already queued or acknowledged. */
    public static function enqueue(array $event, ?string $messageKey = null): ?int
    {
        if ($messageKey !== null) {
            if (Capsule::table('mod_nomirax_sent')->where('message_key', $messageKey)->exists()) {
                return null;
            }
            if (Capsule::table('mod_nomirax_outbox')->where('message_key', $messageKey)->where('status', 'pending')->exists()) {
                return null;
            }
        }
        return (int) Capsule::table('mod_nomirax_outbox')->insertGetId([
            'event_type' => $event['type'],
            'message_key' => $messageKey,
            'payload' => json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'attempts' => 0,
            'next_attempt_at' => gmdate('Y-m-d H:i:s'),
            'status' => 'pending',
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    /** Queues and tries to send at once (hooks). Never throws: the cron retries. */
    public static function push(array $event, ?string $messageKey = null): void
    {
        try {
            $settings = Settings::load();
            if (!$settings->isConfigured()) {
                return;
            }
            $id = self::enqueue($event, $messageKey);
            if ($id !== null) {
                self::send(new Client($settings), Capsule::table('mod_nomirax_outbox')->where('id', $id)->get()->all(), 3);
            }
        } catch (\Throwable $e) {
            logActivity('NomiraX: an event could not be queued or sent yet: ' . $e->getMessage());
        }
    }

    /** Sends what is due (cron). Returns how many events went through. */
    public static function drain(Client $client, int $limit = 200): int
    {
        $sent = 0;
        while ($limit > 0) {
            $rows = Capsule::table('mod_nomirax_outbox')
                ->where('status', 'pending')
                ->where('next_attempt_at', '<=', gmdate('Y-m-d H:i:s'))
                ->orderBy('id')->limit(min(self::BATCH, $limit))->get()->all();
            if (count($rows) === 0) {
                break;
            }
            $limit -= count($rows);
            $ok = self::send($client, $rows, 20);
            $sent += $ok;
            if ($ok === 0) {
                break; // NomiraX is not taking events right now: try again on the next cron.
            }
        }
        return $sent;
    }

    public static function backlog(): int
    {
        return (int) Capsule::table('mod_nomirax_outbox')->where('status', 'pending')->count();
    }

    /** Sends rows (as one batch when small enough); applies each result. Returns how many went through. */
    private static function send(Client $client, array $rows, int $timeout): int
    {
        $size = 0;
        foreach ($rows as $r) {
            $size += strlen($r->payload);
        }
        if (count($rows) > 1 && $size > self::MAX_BATCH_BYTES) {
            $ok = 0;
            foreach ($rows as $r) {
                $ok += self::send($client, [$r], $timeout);
            }
            return $ok;
        }

        $events = [];
        foreach ($rows as $r) {
            $e = json_decode($r->payload, true);
            $e['id'] = 'ob-' . $r->id;
            $events[] = $e;
        }
        try {
            $results = $client->sendEvents($events, $timeout);
        } catch (\Throwable $e) {
            foreach ($rows as $r) {
                self::retry($r, $e->getMessage());
            }
            Schema::set('last_error', gmdate('Y-m-d H:i:s') . ' ' . $e->getMessage());
            return 0;
        }

        $ok = 0;
        foreach ($rows as $r) {
            $res = $results['ob-' . $r->id] ?? null;
            if ($res !== null && !empty($res['ok'])) {
                if ($r->message_key !== null) {
                    Capsule::table('mod_nomirax_sent')->updateOrInsert(['message_key' => $r->message_key], ['sent_at' => gmdate('Y-m-d H:i:s')]);
                }
                Capsule::table('mod_nomirax_outbox')->where('id', $r->id)->delete();
                $ok++;
            } elseif ($res !== null && empty($res['retry'])) {
                // NomiraX refused this event for good (e.g. no client e-mail): keep it for the admin page.
                Capsule::table('mod_nomirax_outbox')->where('id', $r->id)->update([
                    'status' => 'failed',
                    'attempts' => $r->attempts + 1,
                    'last_error' => substr((string) ($res['error'] ?? 'refused'), 0, 1000),
                ]);
            } else {
                self::retry($r, (string) ($res['error'] ?? 'No result for this event.'));
            }
        }
        if ($ok > 0) {
            Schema::set('last_success', gmdate('Y-m-d H:i:s'));
        }
        return $ok;
    }

    private static function retry($row, string $error): void
    {
        $attempts = (int) $row->attempts + 1;
        // 1, 2, 4 … 60 minutes; the cron picks it up when due.
        $minutes = min(60, (int) pow(2, max(0, $attempts - 1)));
        Capsule::table('mod_nomirax_outbox')->where('id', $row->id)->update([
            'attempts' => $attempts,
            'next_attempt_at' => gmdate('Y-m-d H:i:s', time() + $minutes * 60),
            'last_error' => substr($error, 0, 1000),
        ]);
    }
}
