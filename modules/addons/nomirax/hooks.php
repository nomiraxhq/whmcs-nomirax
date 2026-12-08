<?php
/**
 * NomiraX for WHMCS: ticket events to NomiraX.
 *
 * Only what the customer does is sent (opening, replying, closing, reopening). Staff replies that
 * NomiraX writes come back through endpoint.php and are never sent back. Every hook only queues
 * and makes one quick attempt; the WHMCS cron retries the rest, so a slow NomiraX never slows the
 * customer's page.
 */

use NomiraX\Whmcs\Client;
use NomiraX\Whmcs\Events;
use NomiraX\Whmcs\Outbox;
use NomiraX\Whmcs\Reconcile;
use NomiraX\Whmcs\Schema;
use NomiraX\Whmcs\Settings;
use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/lib/autoload.php';

/** Whether the module is active and the ticket's department is one it sends. */
function nomirax_sends_ticket(int $ticketId): bool
{
    try {
        if (!Capsule::schema()->hasTable('mod_nomirax_outbox')) {
            return false;
        }
        $settings = Settings::load();
        if (!$settings->isConfigured()) {
            return false;
        }
        $dept = (int) Capsule::table('tbltickets')->where('id', $ticketId)->value('did');
        return $settings->sendsDepartment($dept);
    } catch (\Throwable $e) {
        return false;
    }
}

// A customer opened a ticket (client area, or e-mail piping).
add_hook('TicketOpen', 1, function ($vars) {
    $id = (int) ($vars['ticketid'] ?? 0);
    if ($id > 0 && nomirax_sends_ticket($id) && ($event = Events::opened($id))) {
        Outbox::push($event, Events::openingKey($id));
    }
});

// An admin opened a ticket for a customer in WHMCS: NomiraX gets it too, so the conversation is in one place.
add_hook('TicketOpenAdmin', 1, function ($vars) {
    $id = (int) ($vars['ticketid'] ?? 0);
    if ($id > 0 && nomirax_sends_ticket($id) && ($event = Events::opened($id))) {
        Outbox::push($event, Events::openingKey($id));
    }
});

// The customer replied (client area, or by e-mail into the ticket).
add_hook('TicketUserReply', 1, function ($vars) {
    $ticketId = (int) ($vars['ticketid'] ?? 0);
    $replyId = (int) ($vars['replyid'] ?? 0);
    if ($replyId > 0 && nomirax_sends_ticket($ticketId) && ($event = Events::customerReplied($replyId))) {
        Outbox::push($event, Events::replyKey($replyId));
    }
});

add_hook('TicketClose', 1, function ($vars) {
    $id = (int) ($vars['ticketid'] ?? 0);
    if ($id > 0 && nomirax_sends_ticket($id)) {
        Outbox::push(Events::status(Events::CLOSED, $id));
    }
});

// A status set in WHMCS: Closed closes; Open or Customer-Reply reopens. Other statuses (Answered,
// In Progress, On Hold) are WHMCS's own bookkeeping, e.g. after a reply NomiraX wrote: sending them
// as "reopened" could reopen a ticket NomiraX has just resolved.
add_hook('TicketStatusChange', 1, function ($vars) {
    $id = (int) ($vars['ticketid'] ?? 0);
    $status = (string) ($vars['status'] ?? '');
    if ($id <= 0 || !nomirax_sends_ticket($id)) {
        return;
    }
    if (strcasecmp($status, 'Closed') === 0) {
        Outbox::push(Events::status(Events::CLOSED, $id));
    } elseif (strcasecmp($status, 'Open') === 0 || strcasecmp($status, 'Customer-Reply') === 0) {
        Outbox::push(Events::status(Events::REOPENED, $id));
    }
});

add_hook('TicketDepartmentChange', 1, function ($vars) {
    $id = (int) ($vars['ticketid'] ?? 0);
    $dept = (int) ($vars['deptid'] ?? 0);
    if ($id > 0 && nomirax_sends_ticket($id)) {
        Outbox::push(Events::status(Events::DEPARTMENT_CHANGED, $id, $dept));
    }
});

// Deleted in WHMCS: NomiraX closes its ticket with a note and deletes nothing.
add_hook('TicketDelete', 1, function ($vars) {
    $id = (int) ($vars['ticketId'] ?? $vars['ticketid'] ?? 0);
    try {
        if ($id > 0 && Settings::load()->isConfigured()) {
            Outbox::push(['type' => Events::DELETED, 'ticket' => ['id' => (string) $id]]);
        }
    } catch (\Throwable $e) {
        logActivity('NomiraX: ticket deletion could not be sent: ' . $e->getMessage());
    }
});

// The WHMCS cron: retry the outbox, report health and the staff/department lists, catch up on
// anything a hook missed (e.g. while the module was not configured yet).
add_hook('AfterCronJob', 1, function ($vars) {
    try {
        if (!Capsule::schema()->hasTable('mod_nomirax_outbox')) {
            return;
        }
        $settings = Settings::load();
        if (!$settings->isConfigured()) {
            return;
        }
        $client = new Client($settings);
        Reconcile::run($settings);
        Outbox::drain($client);
        $client->sendEvents([
            array_merge(Events::staff(), ['id' => 'sync-staff']),
            array_merge(Events::departments(), ['id' => 'sync-departments']),
            array_merge(Events::heartbeat(Outbox::backlog(), Schema::get('last_reconcile')), ['id' => 'heartbeat']),
        ], 20);
        Schema::set('last_heartbeat', gmdate('Y-m-d H:i:s'));
    } catch (\Throwable $e) {
        Schema::set('last_error', gmdate('Y-m-d H:i:s') . ' ' . $e->getMessage());
        logActivity('NomiraX: cron sync failed: ' . $e->getMessage());
    }
});
