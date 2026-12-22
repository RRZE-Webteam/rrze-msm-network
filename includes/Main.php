<?php

namespace RRZE\MsmNetwork;

use RRZE\MultisiteManager\Extension\Api;
use RRZE\MultisiteManager\Extension\Logger;

defined('ABSPATH') || exit;

/**
 * Wires the parts of the plugin together. Started by rrze_msm_loaded, so the
 * Multisite Manager and its extension interface are available.
 */
class Main {
    protected Plugin $plugin;
    protected Config $config;
    protected Api $api;
    protected Logger $logger;
    protected Settings $settings;
    protected Network\ConnectionPolicy $policy;
    protected Security\KeyStore $keys;
    protected Pairing\PartnerStore $partners;
    protected Inventory\InventoryStore $inventory;
    protected Pairing\FailedKnockStore $failedKnocks;
    protected Network\Transport $transport;
    protected string $ownUrl = '';
    protected string $ownName = '';

    public function __construct(Plugin $plugin, Config $config, Api $api) {
        $this->plugin = $plugin;
        $this->config = $config;
        $this->api = $api;
    }

    public function onLoaded(): void {
        $lock = new Support\NetworkLock($this->api);
        $nonces = new Security\NonceStore($lock);
        $messenger = null;

        $this->logger = $this->api->getLogger(Config::PLUGIN_SLUG);
        $this->settings = new Settings();
        $this->policy = new Network\ConnectionPolicy($this->settings);
        $this->keys = Security\KeyStore::fromWordPress();
        $this->keys->useLock($lock);
        $this->partners = new Pairing\PartnerStore($lock);
        $this->inventory = new Inventory\InventoryStore();
        $this->failedKnocks = new Pairing\FailedKnockStore();
        $this->ownUrl = Network\NetworkUrl::own();
        $this->ownName = $this->getOwnName();
        $this->transport = new Network\WordPressTransport($this->plugin->getVersion(), $this->plugin->getPluginUri());
        $messenger = new Pairing\Messenger(
            $this->keys,
            new Network\HttpClient($this->policy, $this->transport),
            $this->ownUrl
        );
        $fetcher = new Inventory\InventoryFetcher($this->policy, $this->partners, $this->inventory, $messenger, $lock, $this->logger, $this->ownUrl);
        (new Inventory\InventorySchedule($this->policy, $this->settings, $fetcher))->register();

        add_filter('rrze_msm_extension_settings_tabs', [$this, 'addSettingsTabs']);
        add_filter('rrze_msm_extension_widgets', [$this, 'addWidgets']);
        add_filter('rrze_msm_extension_views', [$this, 'addViews']);

        // Registers the endpoints only if connections are possible at all
        // (RestRoutes::register()).
        $authenticator = new Pairing\PartnerAuthenticator($this->policy, $this->partners, $nonces, $this->logger, $this->ownUrl);
        $routes = new Rest\RestRoutes(
            new Pairing\PairingEndpoints(
                $authenticator,
                $this->keys,
                $this->partners,
                $nonces,
                new Pairing\BackCheck($messenger, $this->ownUrl),
                $this->failedKnocks,
                $this->logger,
                $this->ownUrl,
                $this->ownName
            ),
            new Pairing\KeyEndpoint($authenticator, $this->partners, $this->logger, $this->ownUrl),
            new Inventory\InventoryEndpoint(
                $authenticator,
                new Inventory\InventorySource(
                    $this->api->getInventory(),
                    new Inventory\SoftwareSource($this->api->getInventory(), new Inventory\WordPressSoftwareReader()),
                    $this->ownUrl,
                    $this->ownName
                ),
                $this->logger
            ),
            new PartnerList\PartnerListEndpoint($authenticator, new PartnerList\PartnerListSource($this->partners), $this->logger, $this->ownUrl),
            new Views\ViewsEndpoint($authenticator, $this->api->getViews(), $this->logger, $this->ownUrl),
            $this->settings,
            $this->policy
        );
        $routes->register();

        if (is_admin()) {
            $handler = new Admin\PartnerActionHandler(
                new Pairing\PairingActions($this->policy, $this->keys, $this->partners, $messenger, $this->logger, $this->ownUrl, $this->ownName),
                new Pairing\PartnerControl($this->policy, $this->keys, $this->partners, $messenger, $this->logger, $this->ownUrl, $this->ownName),
                new Admin\PartnersLink($this->api),
                $fetcher,
                new Views\ViewsTakeover($this->policy, $this->partners, $messenger, $this->api->getViews(), $this->logger),
                $this->failedKnocks,
                new Admin\AllowAddressAction($this->settings, $this->logger)
            );
            $handler->register();

            $assets = new Admin\Assets($this->plugin);
            $assets->register();
        }
    }

    /** Filter rrze_msm_extension_settings_tabs of the MSM. */
    public function addSettingsTabs(array $tabs): array {
        $tabs[] = new Admin\NetworkSettingsTab(
            $this->settings,
            $this->policy,
            $this->logger,
            new Admin\PartnersTab($this->policy, $this->keys, $this->partners, $this->ownUrl, $this->ownName, $this->inventory, $this->api->getViews(), $this->failedKnocks, $this->transport, new Admin\NetworkViewLink($this->api))
        );

        return $tabs;
    }

    public function addWidgets(array $widgets): array {
        $link = new Admin\PartnersLink($this->api);
        $partner = [];
        $entry = [];
        $own = [];

        $own[] = new Dashboard\StatusWidget($this->policy, $this->partners, $link);
        $own[] = new Dashboard\RequestsWidget($this->partners, $this->keys, $link);
        // One instance each for all widgets: the own figures and inventory
        // are read once per instance.
        $partners = $this->inventoryWidgetData();
        $software = new Inventory\SoftwareSource($this->api->getInventory(), new Inventory\WordPressSoftwareReader());
        $totals = new Dashboard\NetworkTotals($this->api->getInventory(), $partners, $software);
        $network = new Dashboard\NetworkInventory(
            new Inventory\InventorySource($this->api->getInventory(), $software, $this->ownUrl, $this->ownName),
            $partners,
            $this->ownUrl
        );
        $own[] = new Dashboard\NetworkStatisticsWidget($totals);
        $own[] = new Dashboard\NetworkSiteStatusWidget($totals, $this->api->getStatusKeyClasses());
        $own[] = new Dashboard\NetworkWebsitesWidget($totals, $this->api, $this->ownName, $this->ownUrl);
        $own[] = new Dashboard\NetworkStorageWidget($this->api->getInventory(), $partners, $this->api, $this->ownName, $this->ownUrl);
        $own[] = new Dashboard\NetworkOverviewWidget($network);
        $own[] = new Dashboard\SoftwareOverviewWidget($network, $this->api, Dashboard\SoftwareOverviewWidget::PLUGINS);
        $own[] = new Dashboard\SoftwareOverviewWidget($network, $this->api, Dashboard\SoftwareOverviewWidget::THEMES);
        $own[] = new Dashboard\NetworkThemeUsageWidget($network, $this->api);
        $own[] = new Dashboard\NetworkStatusDistributionWidget($totals, $this->api);

        foreach ($partners as [$partner, $entry]) {
            $own[] = new Dashboard\InventoryWidget($partner, $entry, $link);
        }

        // Only the own widgets get the wrapper of the plugin.
        return array_merge($widgets, Dashboard\WidgetFrame::wrapAll($own));
    }

    /**
     * Partners with a stored inventory, sorted by name: one widget each
     * (decision of the user, 18.12.2026).
     *
     * @return array<int, array{0: array, 1: array}>
     */
    private function inventoryWidgetData(): array {
        $records = $this->partners->all();
        $result = [];
        $record = [];
        $entry = null;

        foreach (Dashboard\PartnerList::sorted($records) as $record) {
            $entry = $this->inventory->get($record['id']);

            if ($entry !== null && is_array($entry['data'])) {
                $result[] = [$record, $entry];
            }
        }

        return $result;
    }

    /** Dashboard view "Network" with the widgets of this plugin. */
    public function addViews(array $views): array {
        $views[] = [
            'slug' => Config::VIEW_SLUG,
            'label' => __('Network', 'rrze-msm-network'),
            'widgets' => array_merge([Config::WIDGET_STATUS, Config::WIDGET_REQUESTS, Config::WIDGET_NETWORK_STATISTICS, Config::WIDGET_NETWORK_SITE_STATUS, Config::WIDGET_NETWORK_WEBSITES, Config::WIDGET_NETWORK_STORAGE, Config::WIDGET_NETWORK_OVERVIEW, Config::WIDGET_PLUGIN_OVERVIEW, Config::WIDGET_THEME_OVERVIEW, Config::WIDGET_NETWORK_THEME_USAGE, Config::WIDGET_NETWORK_STATUS_DISTRIBUTION], $this->inventoryWidgetIds()),
        ];

        return $views;
    }

    /** IDs of the inventory widgets, in the order of addWidgets(). */
    private function inventoryWidgetIds(): array {
        $ids = [];
        $pair = [];

        foreach ($this->inventoryWidgetData() as $pair) {
            $ids[] = Dashboard\InventoryWidget::idFor((string)$pair[0]['id']);
        }

        return $ids;
    }

    /** Title of the network, shown to partners; the host if there is none. */
    private function getOwnName(): string {
        $name = Pairing\Protocol::cleanName(get_site_option('site_name', ''));

        return $name !== '' ? $name : (string)wp_parse_url($this->ownUrl, PHP_URL_HOST);
    }
}
