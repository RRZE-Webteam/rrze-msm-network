<?php

/**
 * Removes the data of the plugin when it is deleted (not on deactivation),
 * on every network of the installation: settings, own key pair, partners,
 * used nonces, retrieved inventories and failed incoming requests, and the cron event of the
 * inventory retrieval. Deleting the key ends all pairings; the partners are not
 * informed. Rejected inputs, action results and knock counters are kept in
 * site transients that expire by themselves.
 */

defined('WP_UNINSTALL_PLUGIN') || exit;

// Same names as the OPTION_NAME constants of Settings, Security\KeyStore,
// Pairing\PartnerStore, Security\NonceStore, Inventory\InventoryStore and
// Pairing\FailedKnockStore;
// uninstall.php runs without
// the plugin's autoloader.
$rrze_msm_network_options = [
    'rrze_msm_network_settings',
    'rrze_msm_network_keypair',
    'rrze_msm_network_partners',
    'rrze_msm_network_nonces',
    'rrze_msm_network_inventory',
    'rrze_msm_network_failed_knocks',
];

// Same name as Config::INVENTORY_CRON_HOOK (normally removed on deactivation).
wp_clear_scheduled_hook('rrze_msm_network_inventory_refresh');

foreach ($rrze_msm_network_options as $rrze_msm_network_option) {
    if (is_multisite() && function_exists('get_networks')) {
        foreach (get_networks(['fields' => 'ids', 'number' => 0]) as $rrze_msm_network_id) {
            delete_network_option((int)$rrze_msm_network_id, $rrze_msm_network_option);
        }
    } else {
        delete_site_option($rrze_msm_network_option);
    }
}
