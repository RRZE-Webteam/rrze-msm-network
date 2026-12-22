<?php

namespace RRZE\MsmNetwork;

defined('ABSPATH') || exit;

/**
 * Fixed values and limits of the plugin (workbook rule 8). Internal
 * identifiers such as option, hook and transient names stay in the class that
 * owns them.
 */
class Config {
    // Slug of the plugin; also the origin marker of log entries
    // (Api::getLogger()) and the text domain.
    public const PLUGIN_SLUG = 'rrze-msm-network';

    // Version of the MSM extension interface this plugin is written for
    // (doc/extension-api.md of the MSM). Compatible: same major version and
    // at least this version.
    public const REQUIRED_EXTENSION_API_VERSION = '1.12.0';

    // Slug of the settings tab on the MSM settings page. Must match the
    // pattern of the MSM (Config::EXTENSION_ID_PATTERN) and carries the
    // plugin prefix; it is also the name of the form field array.
    public const SETTINGS_TAB_SLUG = 'msm-network';

    // Wrapper class (plugin slug) around every output of the plugin: the
    // settings tabs and each dashboard widget (Dashboard\WidgetFrame). The
    // admin CSS is scoped below it (SPEC, plugin review 22.12.2026).
    public const WRAPPER_CLASS = 'rrze-msm-network';

    // Allowed address ranges for connections between multisites.
    // - MAX_ALLOWED_RANGES: entries in the list; more are rejected, so the
    //   check on every partner request stays cheap and the list readable.
    // - MAX_RANGE_ENTRY_LENGTH: characters of one entry before the comment;
    //   the longest valid entry is an IPv6 range "a - b" (about 80 characters).
    // - MAX_RANGE_INPUT_LENGTH: characters of the whole input field.
    // - MAX_RANGE_NOTE_LENGTH: characters of the note after "#" that is kept
    //   with an entry (e.g. the name of the data centre).
    public const MAX_ALLOWED_RANGES = 100;
    public const MAX_RANGE_ENTRY_LENGTH = 100;
    public const MAX_RANGE_INPUT_LENGTH = 20000;
    public const MAX_RANGE_NOTE_LENGTH = 200;

    // Bundled catalog used for every locale of a language without a catalog
    // of its own (Languages::findMofile()). Shipped: de_DE (du) and
    // de_DE_formal (Sie, since 0.1.0-3); de_AT, de_CH etc. get de_DE instead
    // of English, as WordPress itself does not fall back. Key: language code
    // before "_".
    public const FALLBACK_LOCALES = [
        'de' => 'de_DE',
    ];

    // Seconds a rejected settings input and its errors are kept for the
    // next display of the tab (after the redirect of the MSM).
    public const SETTINGS_ERROR_TTL = 300;

    // Format version of the stored network settings; raise it when the
    // structure changes (workbook rule 10). 2: trusted proxies (0.1.0-4).
    // 3: interval of the inventory retrieval (0.1.1-2); older: default.
    public const SETTINGS_FORMAT_VERSION = 3;

    // Sections (sub tabs) of the tab "Network"; the own key and the partners
    // (stage 1, workbook 1.3) are the section "partners" (decision of the
    // user, 18.12.2026). The MSM draws them (SettingsTabSectionsInterface,
    // extension interface 1.1.0).
    public const SECTION_SETTINGS = 'settings';
    public const SECTION_PARTNERS = 'partners';
    public const SECTIONS = [self::SECTION_SETTINGS, self::SECTION_PARTNERS];

    // Dashboard view "Network" and its widgets (decision of the user,
    // 18.12.2026); IDs match the MSM ID pattern and carry the plugin prefix.
    public const VIEW_SLUG = 'msm-network';
    public const WIDGET_STATUS = 'msm_network_status';
    public const WIDGET_REQUESTS = 'msm_network_requests';
    // Sums over this multisite and its partners (wish of the user, 22.12.2026).
    public const WIDGET_NETWORK_STATISTICS = 'msm_network_statistics';
    public const WIDGET_NETWORK_SITE_STATUS = 'msm_network_site_status';
    public const WIDGET_NETWORK_WEBSITES = 'msm_network_websites';
    public const WIDGET_NETWORK_STORAGE = 'msm_network_storage';
    // Overviews and charts over this multisite and its partners (wish of the
    // user, 22.12.2026).
    public const WIDGET_NETWORK_OVERVIEW = 'msm_network_overview';
    public const WIDGET_PLUGIN_OVERVIEW = 'msm_network_plugin_overview';
    public const WIDGET_THEME_OVERVIEW = 'msm_network_theme_overview';
    public const WIDGET_NETWORK_THEME_USAGE = 'msm_network_theme_usage';
    public const WIDGET_NETWORK_STATUS_DISTRIBUTION = 'msm_network_status_distribution';

    // MSM dashboard of a partner network: page slug and its address relative
    // to the main site URL of that network, link of the network names in the
    // widgets "Network websites" and "Network storage" (wish of the user,
    // 22.12.2026). The own MSM is asked through the interface; for another
    // network only this fixed slug of the MSM is known.
    public const MSM_DASHBOARD_PAGE = 'rrze-multisite-manager-dashboard';
    public const PARTNER_DASHBOARD_PATH = 'wp-admin/admin.php?page=' . self::MSM_DASHBOARD_PAGE;
    // Inventory widget per partner: prefix + partner ID (16 hex digits,
    // PartnerStore::idForUrl()), created for every partner whose inventory
    // is stored (decision of the user, 18.12.2026).
    public const WIDGET_INVENTORY_PREFIX = 'msm_network_inventory_';

    // Inventory exchange (stage 2, workbook 1.4): scope, WP-Cron hook and
    // interval of the background retrieval from all partners, lock of a run
    // (Api::acquireLock(), so two runs never fetch at the same time).
    public const INVENTORY_SCOPE = 'inventory:read';
    // Other partner multisites (GET /partners), retrieved with the inventory.
    public const PARTNERS_SCOPE = 'partners:read';
    // Most entries taken from the partner list of one partner.
    public const MAX_PARTNER_LIST = 500;
    // Dashboard views of a partner (GET /views), taken over per button.
    public const VIEWS_SCOPE = 'views:read';
    // Most views taken from one answer (the MSM limits them again).
    public const MAX_VIEWS = 50;
    // Most refused addresses of a partner host named in an error message
    // (all resolved addresses must be in the allowed ranges).
    public const MAX_REFUSED_ADDRESSES = 10;
    // Most characters of the address list in the reason of a failed
    // back-check that a partner sends with its refusal.
    public const MAX_BACK_CHECK_DETAIL = 500;
    public const INVENTORY_CRON_HOOK = 'rrze_msm_network_inventory_refresh';
    // Intervals to choose in the settings (decision of the user, 18.12.2026):
    // setting value => WP-Cron schedule. Only schedules of WordPress itself
    // (weekly since 5.4), no own schedule (decision of the user, 18.12.2026).
    // Default: daily.
    public const INVENTORY_INTERVALS = [
        'twice_daily' => 'twicedaily',
        'daily' => 'daily',
        'weekly' => 'weekly',
    ];
    public const INVENTORY_INTERVAL_DEFAULT = 'daily';
    public const INVENTORY_LOCK = 'msm_network_inventory';

    // Header with the client chain set by the trusted proxies (decision of
    // the user, 18.12.2026: the multisites are behind reverse proxies). Read
    // only if REMOTE_ADDR is a trusted proxy.
    public const FORWARDED_FOR_HEADER = 'X-Forwarded-For';

    // REST namespace of the endpoints between multisites and version of the
    // signed protocol; partners may run different plugin versions (workbook
    // rule 10), a partner with another protocol version is rejected.
    public const REST_NAMESPACE = 'rrze-msm-network/v1';
    public const PROTOCOL_VERSION = 1;

    // RRZE Settings (optional, network plugin): its "General Restriction"
    // refuses REST requests without login with HTTP 403 unless the route is
    // listed under "Allowed Namespaces and Routes". It offers no API to add
    // such an entry; the settings tab only reads its network option and shows
    // a notice (decision of 22.12.2026). Names as used by RRZE Settings 2.7.
    public const RRZE_SETTINGS_REST_CLASS = 'RRZE\\Settings\\RestAPI\\API';
    public const RRZE_SETTINGS_OPTION = 'rrze_settings';
    public const RRZE_SETTINGS_REST_PAGE = 'rrze-settings-rest-api';
    public const RRZE_SETTINGS_REST_ANCHOR = 'rrze-settings-rest-api-exceptions';

    // Own signing key (Ed25519, encrypted with a key derived from AUTH_KEY;
    // decision of 17.12.2026). KEY_DERIVATION_CONTEXT is the fixed purpose of
    // the derived key; changing it makes the stored key unreadable.
    // MIN_AUTH_KEY_LENGTH: shorter AUTH_KEY values are not accepted (the
    // generated salts have 64 characters). WP_CONFIG_SAMPLE_KEY: placeholder
    // of wp-config-sample.php, never a valid key.
    public const KEY_DERIVATION_CONTEXT = 'rrze-msm-network signing key v1';
    public const MIN_AUTH_KEY_LENGTH = 32;
    public const WP_CONFIG_SAMPLE_KEY = 'put your unique phrase here';

    // Signed requests:
    // - SIGNATURE_MAX_SKEW: seconds a timestamp may differ from the own clock.
    // - NONCE_TTL: seconds a used nonce is remembered; longer than twice the
    //   skew, so a request cannot be replayed while its timestamp is valid.
    // - MAX_STORED_NONCES: upper bound of remembered nonces; when full, new
    //   requests are rejected until old nonces expire (fail closed).
    public const SIGNATURE_MAX_SKEW = 300;
    public const NONCE_TTL = 900;
    public const MAX_STORED_NONCES = 5000;

    // Key change without a new pairing (workbook 1.3): seconds the previous
    // key is kept after a change, so partners that have not received the new
    // key yet are still served (signed with the previous key). After that,
    // such partners must pair again.
    // KEY_ROTATION_GRACE_DAYS is also shown in the confirmation of a key
    // change.
    public const KEY_ROTATION_GRACE_DAYS = 30;
    public const KEY_ROTATION_GRACE = self::KEY_ROTATION_GRACE_DAYS * 86400;

    // Hops in X-Forwarded-For (Network\ClientAddress): more are not
    // plausible between two servers; the header is then refused.
    public const MAX_FORWARDED_HOPS = 20;

    // Pairing (knocking, workbook 1.3):
    // - PAIRING_REQUEST_TTL: seconds an unanswered incoming request is kept.
    // - MAX_PENDING_INCOMING: unanswered incoming requests at the same time.
    // - MAX_PARTNERS: partner entries in total (all states).
    // - MAX_KNOCKS_PER_ADDRESS per KNOCK_RATE_WINDOW seconds: knocks from one
    //   address, also rejected ones.
    public const PAIRING_REQUEST_TTL = 86400;
    public const MAX_PENDING_INCOMING = 20;
    public const MAX_PARTNERS = 50;
    public const MAX_KNOCKS_PER_ADDRESS = 10;
    public const KNOCK_RATE_WINDOW = 3600;

    // Failed incoming requests (Pairing\FailedKnockStore), shown in the
    // section "Partners" with the reason (wish of the user, 21.12.2026):
    // at most MAX_FAILED_KNOCKS, each kept FAILED_KNOCK_TTL seconds.
    public const MAX_FAILED_KNOCKS = 20;
    public const FAILED_KNOCK_TTL = 604800;

    // Permissions a partner can be granted, per direction (doc/pairing.md).
    // Only scopes known here are requested, granted or stored; unknown ones
    // of a newer partner are dropped, also from stored pairings. A scope is
    // listed only once its endpoint exists (plugin review 22.12.2026):
    // site:export comes with the export endpoints of the clone (workbook
    // 1.1.4); site:import is not needed (pull, decision 22.12.2026).
    // - inventory:read: read the inventory (stage 2).
    // - partners:read: read the list of the other partner multisites (wish
    //   of the user, 21.12.2026).
    // - views:read: read the dashboard views of the Multisite Manager, so
    //   the partner can take them over (wish of the user, 21.12.2026).
    // DEFAULT_REQUESTED_SCOPES: preselected when requesting a partner; all
    // scopes (wish of the user, 21.12.2026). The receiver still decides
    // what to grant.
    public const SCOPES = ['inventory:read', 'partners:read', 'views:read'];
    public const DEFAULT_REQUESTED_SCOPES = self::SCOPES;

    // Limits of the messages between multisites: bytes of a request body and
    // of a response, characters of a partner name and URL. Responses up to
    // 256 KB since the inventory carries the installed software (0.1.7-1;
    // before 64 KB): about 150 bytes per plugin or theme.
    // MAX_SOFTWARE_ENTRIES: entries per list of the software of a partner
    // (plugins, themes, must-use plugins) that are stored; more are dropped.
    public const MAX_REQUEST_BODY_BYTES = 16384;
    public const MAX_RESPONSE_BYTES = 262144;
    public const MAX_SOFTWARE_ENTRIES = 1000;
    public const MAX_PARTNER_NAME_LENGTH = 200;
    public const MAX_PARTNER_URL_LENGTH = 255;

    // Seconds an outgoing request to a partner may take (connect and answer).
    // A knock waits for the back-check of the partner, so it needs a second
    // PHP worker on the own server within this time.
    public const HTTP_TIMEOUT = 15;

    // User-Agent of outgoing partner requests, by the RRZE crawler rules
    // (SPEC RRZE-Crawler-Rules.md 1.0): FAU-<ORG>-<BOT>/<VERSION>
    // (+<INFO-URL>;mailto:<CONTACT>). Version and information page (Plugin
    // URI) come from the plugin header; the contact is the author address of
    // package.json (plugin review 22.12.2026). Only self-disclosure, never
    // used for authorization.
    public const USER_AGENT_NAME = 'FAU-RRZE-MSM-Network';
    public const USER_AGENT_CONTACT = 'webmaster@fau.de';

    // Network-wide lock (MSM Api::acquireLock(), not waiting): attempts and
    // pause in milliseconds before a change of the partners or nonces is
    // given up.
    public const LOCK_ATTEMPTS = 20;
    public const LOCK_RETRY_DELAY_MS = 50;

    // Minimum versions; synchronised from package.json ("compatibility") by
    // scripts/build-version.js. Do not edit by hand.
    private const REQUIREMENTS = [
        'wp_version' => '7.2',
        'php_version' => '8.3',
    ];

    public function getRequiredWpVersion(): string {
        return self::REQUIREMENTS['wp_version'];
    }

    public function getRequiredPhpVersion(): string {
        return self::REQUIREMENTS['php_version'];
    }
}
