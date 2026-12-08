<?php

namespace NomiraX\Whmcs;

use WHMCS\Database\Capsule;

/**
 * The module's own tables. Created on activation and on upgrade; never dropped by the module.
 *
 * - mod_nomirax_outbox: events waiting to reach NomiraX (retried by the cron).
 * - mod_nomirax_sent: WHMCS messages NomiraX has acknowledged (reconciliation skips them).
 * - mod_nomirax_deliveries: replies NomiraX sent, by delivery id, so a retried delivery is not
 *   written twice and gets the same WHMCS reply id back.
 * - mod_nomirax_state: small key/value state (last reconciliation, last error).
 */
final class Schema
{
    public static function create(): void
    {
        $schema = Capsule::schema();

        if (!$schema->hasTable('mod_nomirax_outbox')) {
            $schema->create('mod_nomirax_outbox', function ($t) {
                $t->increments('id');
                $t->string('event_type', 40);
                $t->string('message_key', 80)->nullable();
                $t->longText('payload');
                $t->unsignedInteger('attempts')->default(0);
                $t->dateTime('next_attempt_at')->nullable();
                $t->string('status', 16)->default('pending'); // pending | failed
                $t->text('last_error')->nullable();
                $t->dateTime('created_at');
                $t->index(['status', 'next_attempt_at']);
            });
        }

        if (!$schema->hasTable('mod_nomirax_sent')) {
            $schema->create('mod_nomirax_sent', function ($t) {
                $t->string('message_key', 80)->primary();
                $t->dateTime('sent_at');
            });
        }

        if (!$schema->hasTable('mod_nomirax_deliveries')) {
            $schema->create('mod_nomirax_deliveries', function ($t) {
                $t->string('delivery_id', 64)->primary();
                $t->string('event_type', 40);
                $t->unsignedInteger('ticket_id')->nullable();
                $t->unsignedInteger('reply_id')->nullable();
                $t->dateTime('received_at');
            });
        }

        if (!$schema->hasTable('mod_nomirax_state')) {
            $schema->create('mod_nomirax_state', function ($t) {
                $t->string('name', 64)->primary();
                $t->text('value')->nullable();
            });
        }
    }

    public static function get(string $name, $default = null)
    {
        $row = Capsule::table('mod_nomirax_state')->where('name', $name)->first();
        return $row ? $row->value : $default;
    }

    public static function set(string $name, $value): void
    {
        Capsule::table('mod_nomirax_state')->updateOrInsert(['name' => $name], ['value' => $value]);
    }
}
