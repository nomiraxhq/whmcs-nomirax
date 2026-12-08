<?php
/**
 * NomiraX for WHMCS
 *
 * Your customers keep opening and answering support tickets in the WHMCS client area; your
 * agents answer them from NomiraX. Replies written in NomiraX are added to the WHMCS ticket as
 * staff replies under the agent's own WHMCS admin account, and WHMCS sends its usual e-mail.
 *
 * The module works only with an API key issued on the WHMCS integration's screen in NomiraX
 * (Integrations > WHMCS). Every call in both directions is signed with that key
 * (HMAC-SHA256 over "{timestamp}.{body}").
 *
 * @license MIT
 */

use NomiraX\Whmcs\Admin;
use NomiraX\Whmcs\Schema;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/lib/autoload.php';

function nomirax_config()
{
    return [
        'name' => 'NomiraX',
        'description' => 'Answer WHMCS support tickets from NomiraX. Customers keep using the WHMCS client area; '
            . 'agents reply from NomiraX under their own WHMCS admin account.',
        'author' => 'NomiraX',
        'language' => 'english',
        'version' => \NomiraX\Whmcs\Version::MODULE,
        'fields' => [
            'nomirax_url' => [
                'FriendlyName' => 'NomiraX address',
                'Type' => 'text',
                'Size' => '60',
                'Default' => '',
                'Description' => 'Shown on the WHMCS integration screen in NomiraX, e.g. https://yourcompany.nomirax.com',
            ],
            'api_key' => [
                'FriendlyName' => 'NomiraX API key',
                'Type' => 'password',
                'Size' => '70',
                'Default' => '',
                'Description' => 'The key that starts with nxp_, from Integrations > WHMCS in NomiraX. The module works only with this key.',
            ],
            'departments' => [
                'FriendlyName' => 'Departments',
                'Type' => 'text',
                'Size' => '40',
                'Default' => '',
                'Description' => 'Optional: comma-separated department IDs to send to NomiraX. Empty = all departments.',
            ],
        ],
    ];
}

function nomirax_activate()
{
    try {
        Schema::create();
        return ['status' => 'success', 'description' => 'NomiraX is installed. Enter the NomiraX address and API key under Configure, then open Addons > NomiraX and press Test connection.'];
    } catch (\Throwable $e) {
        return ['status' => 'error', 'description' => 'NomiraX could not create its tables: ' . $e->getMessage()];
    }
}

function nomirax_deactivate()
{
    // The outbox and the delivery log are kept on purpose: deactivating to change a setting must
    // not lose events that are still waiting to reach NomiraX. Delete the mod_nomirax_* tables by
    // hand to remove the module completely.
    return ['status' => 'success', 'description' => 'NomiraX is deactivated. Its tables (mod_nomirax_*) are kept.'];
}

function nomirax_upgrade($vars)
{
    Schema::create();
}

function nomirax_output($vars)
{
    echo (new Admin($vars))->render();
}
