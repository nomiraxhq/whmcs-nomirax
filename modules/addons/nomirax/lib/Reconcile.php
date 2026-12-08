<?php

namespace NomiraX\Whmcs;

use WHMCS\Database\Capsule;

/**
 * Catches up on customer messages a hook did not send (the module was not configured yet, the
 * hook failed before it could queue). Looks at tickets with activity in the last day and queues
 * every customer message NomiraX has not acknowledged. NomiraX ignores duplicates, so this is safe.
 */
final class Reconcile
{
    private const WINDOW_HOURS = 24;
    private const MAX_TICKETS = 200;

    public static function run(Settings $settings): int
    {
        // WHMCS stores ticket dates in the server's own time zone, not UTC.
        $since = date('Y-m-d H:i:s', time() - self::WINDOW_HOURS * 3600);
        $query = Capsule::table('tbltickets')
            ->where('lastreply', '>=', $since)
            ->orderBy('lastreply', 'desc')
            ->limit(self::MAX_TICKETS);
        $only = $settings->departments();
        if (count($only) > 0) {
            $query->whereIn('did', $only);
        }
        $queued = 0;
        foreach ($query->get(['id']) as $t) {
            $id = (int) $t->id;
            if (!self::known(Events::openingKey($id)) && ($e = Events::opened($id))) {
                $queued += Outbox::enqueue($e, Events::openingKey($id)) !== null ? 1 : 0;
            }
            $replies = Capsule::table('tblticketreplies')->where('tid', $id)->where('admin', '')->orderBy('id')->pluck('id');
            foreach ($replies as $replyId) {
                $key = Events::replyKey((int) $replyId);
                if (!self::known($key) && ($e = Events::customerReplied((int) $replyId))) {
                    $queued += Outbox::enqueue($e, $key) !== null ? 1 : 0;
                }
            }
        }
        Schema::set('last_reconcile', gmdate('Y-m-d\TH:i:s\Z'));
        return $queued;
    }

    private static function known(string $key): bool
    {
        return Capsule::table('mod_nomirax_sent')->where('message_key', $key)->exists()
            || Capsule::table('mod_nomirax_outbox')->where('message_key', $key)->exists();
    }
}
