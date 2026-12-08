<?php

namespace NomiraX\Whmcs;

use WHMCS\Database\Capsule;

/**
 * Addons > NomiraX: is the connection working, what is waiting, and the buttons to test the
 * connection, send now and retry what NomiraX refused.
 */
final class Admin
{
    /** @var array */
    private $vars;

    public function __construct(array $vars)
    {
        $this->vars = $vars;
    }

    public function render(): string
    {
        $link = (string) ($this->vars['modulelink'] ?? 'addonmodules.php?module=nomirax');
        $settings = Settings::load();
        $notice = '';

        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['nomirax_action'])) {
            check_token('WHMCS.admin.default');
            $notice = $this->act((string) $_POST['nomirax_action'], $settings);
        }

        $h = function ($v) {
            return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        };
        $token = generate_token('plain');
        $button = function (string $action, string $label, string $class = 'btn-default') use ($link, $token, $h) {
            return '<form method="post" action="' . $h($link) . '" style="display:inline-block;margin-right:6px">'
                . '<input type="hidden" name="token" value="' . $h($token) . '">'
                . '<input type="hidden" name="nomirax_action" value="' . $h($action) . '">'
                . '<button type="submit" class="btn ' . $class . '">' . $h($label) . '</button></form>';
        };

        $out = '<div class="nomirax-admin">';
        if ($notice !== '') {
            $out .= $notice;
        }
        if (!$settings->isConfigured()) {
            $out .= '<div class="alert alert-warning"><strong>Not connected yet.</strong> In NomiraX open Integrations &gt; WHMCS, connect this panel and copy the NomiraX address and the API key (it starts with nxp_) into Setup &gt; Addon Modules &gt; NomiraX &gt; Configure. The module works only with that key.</div>';
        }

        $backlog = Outbox::backlog();
        $failed = Capsule::table('mod_nomirax_outbox')->where('status', 'failed')->orderBy('id', 'desc')->limit(20)->get();
        $rows = [
            'NomiraX address' => $settings->nomiraxUrl() ?: '-',
            'API key' => $settings->isConfigured() ? substr($settings->apiKey(), 0, 12) . '…' : 'not set',
            'Module version' => Version::MODULE,
            'Last event delivered' => Schema::get('last_success', '-'),
            'Last heartbeat' => Schema::get('last_heartbeat', '-'),
            'Last catch-up' => Schema::get('last_reconcile', '-'),
            'Waiting to be sent' => (string) $backlog,
            'Last error' => Schema::get('last_error', '-'),
        ];
        $out .= '<table class="table table-condensed" style="max-width:760px"><tbody>';
        foreach ($rows as $k => $v) {
            $out .= '<tr><th style="width:220px">' . $h($k) . '</th><td>' . $h($v) . '</td></tr>';
        }
        $out .= '</tbody></table>';

        if ($settings->isConfigured()) {
            $out .= '<p>' . $button('test', 'Test connection', 'btn-primary') . $button('send', 'Send waiting events now') . '</p>';
        }

        if (count($failed) > 0) {
            $out .= '<h3>Refused by NomiraX</h3><p>NomiraX could not accept these events (for example a ticket without a customer e-mail). Fix the cause, then retry.</p>';
            $out .= '<table class="table table-condensed"><thead><tr><th>#</th><th>Event</th><th>Queued</th><th>Reason</th></tr></thead><tbody>';
            foreach ($failed as $f) {
                $out .= '<tr><td>' . (int) $f->id . '</td><td>' . $h($f->event_type) . '</td><td>' . $h($f->created_at) . ' UTC</td><td>' . $h($f->last_error) . '</td></tr>';
            }
            $out .= '</tbody></table>' . $button('retry_failed', 'Retry refused events');
        }

        $out .= '<p class="text-muted" style="margin-top:18px">Replies written in NomiraX appear here as staff replies under the agent\'s own WHMCS admin account. '
            . 'Map each admin to their NomiraX agent on the Staff tab of the WHMCS integration in NomiraX. The WHMCS cron must run (it retries and reports health).</p>';
        return $out . '</div>';
    }

    private function act(string $action, Settings $settings): string
    {
        try {
            $client = new Client($settings);
            switch ($action) {
                case 'test':
                    $results = $client->sendEvents([
                        array_merge(Events::staff(), ['id' => 'sync-staff']),
                        array_merge(Events::departments(), ['id' => 'sync-departments']),
                        array_merge(Events::heartbeat(Outbox::backlog(), Schema::get('last_reconcile')), ['id' => 'heartbeat']),
                    ], 15);
                    Schema::set('last_heartbeat', gmdate('Y-m-d H:i:s'));
                    $bad = array_filter($results, function ($r) {
                        return empty($r['ok']);
                    });
                    if (count($bad) > 0) {
                        $first = reset($bad);
                        return $this->alert('warning', 'NomiraX answered, but refused part of the test: ' . ($first['error'] ?? 'unknown'));
                    }
                    return $this->alert('success', 'Connected. NomiraX received the staff list, the departments and the module\'s address.');
                case 'send':
                    $n = Outbox::drain($client);
                    return $this->alert('success', $n . ' waiting event(s) sent.');
                case 'retry_failed':
                    $n = Capsule::table('mod_nomirax_outbox')->where('status', 'failed')
                        ->update(['status' => 'pending', 'next_attempt_at' => gmdate('Y-m-d H:i:s')]);
                    Outbox::drain($client);
                    return $this->alert('info', $n . ' refused event(s) queued again.');
            }
        } catch (\Throwable $e) {
            Schema::set('last_error', gmdate('Y-m-d H:i:s') . ' ' . $e->getMessage());
            return $this->alert('danger', $e->getMessage());
        }
        return '';
    }

    private function alert(string $type, string $text): string
    {
        return '<div class="alert alert-' . $type . '">' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</div>';
    }
}
