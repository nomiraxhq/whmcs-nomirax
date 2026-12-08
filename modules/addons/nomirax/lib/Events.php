<?php

namespace NomiraX\Whmcs;

use WHMCS\Database\Capsule;

/**
 * Builds the NomiraX events (ADR-023 protocol) from the WHMCS database. NomiraX holds no
 * WHMCS-specific logic: everything is normalised here.
 */
final class Events
{
    public const OPENED = 'ticket.opened';
    public const CUSTOMER_REPLIED = 'ticket.customer_replied';
    public const CLOSED = 'ticket.closed';
    public const REOPENED = 'ticket.reopened';
    public const DEPARTMENT_CHANGED = 'ticket.department_changed';
    public const DELETED = 'ticket.deleted';
    public const STAFF_SYNCED = 'staff.synced';
    public const DEPARTMENTS_SYNCED = 'departments.synced';
    public const HEARTBEAT = 'heartbeat';

    /** A ticket's opening message (it lives on the ticket row, not in the replies). */
    public static function openingKey(int $ticketId): string
    {
        return 't' . $ticketId;
    }

    public static function replyKey(int $replyId): string
    {
        return 'r' . $replyId;
    }

    /** @return array|null the ticket.opened event, or null when the ticket is gone */
    public static function opened(int $ticketId): ?array
    {
        $t = Capsule::table('tbltickets')->where('id', $ticketId)->first();
        if (!$t) {
            return null;
        }
        return [
            'type' => self::OPENED,
            'ticket' => self::ticket($t),
            'client' => self::client($t),
            'message' => [
                'id' => self::openingKey($ticketId),
                'body' => (string) $t->message,
                'format' => self::format($t->editor ?? null),
                'createdAt' => self::utc($t->date ?? null),
                'attachments' => self::attachments('ticket', $ticketId, (string) ($t->attachment ?? '')),
            ],
        ];
    }

    /** @return array|null the ticket.customer_replied event, or null when it is gone or a staff reply */
    public static function customerReplied(int $replyId): ?array
    {
        $r = Capsule::table('tblticketreplies')->where('id', $replyId)->first();
        if (!$r || trim((string) ($r->admin ?? '')) !== '') {
            return null;
        }
        $t = Capsule::table('tbltickets')->where('id', $r->tid)->first();
        if (!$t) {
            return null;
        }
        return [
            'type' => self::CUSTOMER_REPLIED,
            'ticket' => self::ticket($t),
            'client' => self::client($t),
            'message' => [
                'id' => self::replyKey($replyId),
                'body' => (string) $r->message,
                'format' => self::format($r->editor ?? null),
                'createdAt' => self::utc($r->date ?? null),
                'attachments' => self::attachments('reply', $replyId, (string) ($r->attachment ?? '')),
            ],
        ];
    }

    /** ticket.closed / ticket.reopened / ticket.department_changed / ticket.deleted */
    public static function status(string $type, int $ticketId, ?int $deptId = null): array
    {
        $ticket = ['id' => (string) $ticketId];
        $t = Capsule::table('tbltickets')->where('id', $ticketId)->first();
        if ($t) {
            $ticket = self::ticket($t);
        }
        if ($deptId !== null) {
            $ticket['departmentId'] = (string) $deptId;
        }
        return ['type' => $type, 'ticket' => $ticket];
    }

    public static function staff(): array
    {
        $rows = Capsule::table('tbladmins')->select('id', 'username', 'firstname', 'lastname', 'email', 'disabled')->get();
        $staff = [];
        foreach ($rows as $a) {
            $staff[] = [
                // AddTicketReply writes a staff reply by admin username, so the username is the id.
                'id' => (string) $a->username,
                'name' => trim($a->firstname . ' ' . $a->lastname) ?: (string) $a->username,
                'email' => (string) $a->email,
                'active' => (int) $a->disabled === 0,
            ];
        }
        return ['type' => self::STAFF_SYNCED, 'staff' => $staff];
    }

    public static function departments(): array
    {
        $rows = Capsule::table('tblticketdepartments')->select('id', 'name')->orderBy('order')->get();
        $list = [];
        foreach ($rows as $d) {
            $list[] = ['id' => (string) $d->id, 'name' => (string) $d->name];
        }
        return ['type' => self::DEPARTMENTS_SYNCED, 'departments' => $list];
    }

    public static function heartbeat(int $backlog, ?string $lastReconcileAt): array
    {
        $systemUrl = rtrim((string) Capsule::table('tblconfiguration')->where('setting', 'SystemURL')->value('value'), '/');
        $version = (string) Capsule::table('tblconfiguration')->where('setting', 'Version')->value('value');
        return [
            'type' => self::HEARTBEAT,
            'heartbeat' => [
                'connectorVersion' => Version::MODULE,
                'platformVersion' => $version !== '' ? substr($version, 0, 32) : null,
                'outboxBacklog' => $backlog,
                'lastReconcileAt' => $lastReconcileAt,
                // NomiraX posts replies here; it accepts https only.
                'connectorUrl' => $systemUrl !== '' ? $systemUrl . '/modules/addons/nomirax/endpoint.php' : null,
            ],
        ];
    }

    // ───────────────────────── helpers ─────────────────────────

    private static function ticket($t): array
    {
        $ticket = [
            'id' => (string) $t->id,
            'number' => (string) $t->tid,
            'subject' => (string) $t->title,
            'priority' => strtolower((string) $t->urgency),
            'departmentId' => (string) $t->did,
        ];
        $service = self::service((string) ($t->service ?? ''));
        if ($service !== null) {
            $ticket['service'] = $service;
        }
        return $ticket;
    }

    /**
     * The service or domain the customer picked for the ticket: WHMCS stores "S{id}" (a product /
     * service, tblhosting) or "D{id}" (a domain, tbldomains) in tbltickets.service.
     */
    private static function service(string $ref): ?array
    {
        if (!preg_match('/^([SD])(\d+)$/', trim($ref), $m)) {
            return null;
        }
        $id = (int) $m[2];
        try {
            if ($m[1] === 'S') {
                $h = Capsule::table('tblhosting')
                    ->leftJoin('tblproducts', 'tblproducts.id', '=', 'tblhosting.packageid')
                    ->where('tblhosting.id', $id)
                    ->first(['tblhosting.domain', 'tblhosting.domainstatus', 'tblproducts.name']);
                if (!$h) {
                    return null;
                }
                $name = trim(implode(' · ', array_filter([(string) $h->name, (string) $h->domain])));
                return ['type' => 'service', 'id' => (string) $id, 'name' => $name !== '' ? $name : 'Service #' . $id, 'status' => (string) $h->domainstatus];
            }
            $d = Capsule::table('tbldomains')->where('id', $id)->first(['domain', 'status']);
            if (!$d) {
                return null;
            }
            return ['type' => 'domain', 'id' => (string) $id, 'name' => (string) $d->domain, 'status' => (string) $d->status];
        } catch (\Throwable $e) {
            return null; // never block a ticket event on the service lookup
        }
    }

    private static function client($t): array
    {
        $userId = (int) ($t->userid ?? 0);
        if ($userId > 0) {
            $c = Capsule::table('tblclients')->where('id', $userId)->select('email', 'firstname', 'lastname', 'companyname')->first();
            if ($c) {
                return [
                    'id' => (string) $userId,
                    'email' => (string) $c->email,
                    'name' => trim($c->firstname . ' ' . $c->lastname) ?: (string) $c->companyname,
                ];
            }
        }
        // A guest ticket (e-mail piping from an unknown address): the ticket row carries the sender.
        return ['id' => null, 'email' => (string) ($t->email ?? ''), 'name' => (string) ($t->name ?? '')];
    }

    private static function format($editor): string
    {
        return $editor === 'markdown' ? 'markdown' : 'text';
    }

    private static function utc($date): ?string
    {
        if (!$date) {
            return null;
        }
        $ts = strtotime((string) $date);
        return $ts ? gmdate('Y-m-d\TH:i:s\Z', $ts) : null;
    }

    /**
     * The files of a ticket or reply, base64, through WHMCS's own API (it knows where the
     * attachments directory or storage is). Files that cannot be read are skipped, not fatal.
     */
    private static function attachments(string $type, int $relatedId, string $list): array
    {
        $names = array_values(array_filter(explode('|', $list)));
        $files = [];
        foreach ($names as $index => $stored) {
            if ($index >= 10) {
                break;
            }
            $r = localAPI('GetTicketAttachment', ['relatedid' => $relatedId, 'type' => $type, 'index' => $index]);
            if (($r['result'] ?? '') !== 'success' || empty($r['data'])) {
                continue;
            }
            $files[] = [
                'name' => (string) ($r['filename'] ?? preg_replace('/^\d+_/', '', $stored)),
                'contentType' => null,
                'contentBase64' => (string) $r['data'],
            ];
        }
        return $files;
    }
}
