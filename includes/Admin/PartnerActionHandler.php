<?php

namespace RRZE\MsmNetwork\Admin;

use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Inventory\InventoryFetcher;
use RRZE\MsmNetwork\Pairing\ActionResult;
use RRZE\MsmNetwork\Pairing\FailedKnockStore;
use RRZE\MsmNetwork\Pairing\PairingActions;
use RRZE\MsmNetwork\Pairing\PartnerControl;
use RRZE\MsmNetwork\Views\ViewsTakeover;

defined('ABSPATH') || exit;

/**
 * admin-post handler of the forms on the tab "Partners". Only super admins
 * with manage_network_options, with a nonce per action. The result is kept
 * for the current user and shown once after the redirect.
 */
final class PartnerActionHandler {
    public const ACTION = 'rrze_msm_network_partner';

    public const OP_GENERATE_KEY = 'generate_key';
    public const OP_KNOCK = 'knock';
    public const OP_CONFIRM = 'confirm';
    public const OP_REJECT = 'reject';
    public const OP_REMOVE = 'remove';
    public const OP_PING = 'ping';
    public const OP_SCOPES = 'scopes';
    public const OP_BLOCK = 'block';
    public const OP_UNBLOCK = 'unblock';
    public const OP_ROTATE_KEY = 'rotate_key';
    public const OP_SEND_KEY = 'send_key';
    public const OP_INVENTORY = 'inventory';
    public const OP_VIEWS = 'views';
    public const OP_RESTORE_VIEWS = 'restore_views';
    public const OP_DISMISS_KNOCK = 'dismiss_knock';
    public const OP_ALLOW_ADDRESSES = 'allow_addresses';

    private const NONCE_PREFIX = 'rrze_msm_network_partner_';
    private const RESULT_TRANSIENT = 'rrze_msm_network_partner_result_';

    private PairingActions $actions;
    private PartnerControl $control;
    private PartnersLink $link;
    private InventoryFetcher $fetcher;
    private ViewsTakeover $views;
    private FailedKnockStore $failedKnocks;
    private AllowAddressAction $allow;

    public function __construct(PairingActions $actions, PartnerControl $control, PartnersLink $link, InventoryFetcher $fetcher, ViewsTakeover $views, FailedKnockStore $failedKnocks, AllowAddressAction $allow) {
        $this->failedKnocks = $failedKnocks;
        $this->allow = $allow;
        $this->link = $link;
        $this->fetcher = $fetcher;
        $this->views = $views;
        $this->actions = $actions;
        $this->control = $control;
    }

    public function register(): void {
        add_action('admin_post_' . self::ACTION, [$this, 'handle']);
    }

    /** Hidden fields of an action form. */
    public static function formFields(string $op, string $partnerId = ''): string {
        return '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
            . '<input type="hidden" name="op" value="' . esc_attr($op) . '">'
            . ($partnerId !== '' ? '<input type="hidden" name="partner" value="' . esc_attr($partnerId) . '">' : '')
            . wp_nonce_field(self::NONCE_PREFIX . $op . $partnerId, '_wpnonce', true, false);
    }

    /** Result of the last action of the current user, once. */
    public static function takeResult(): ?ActionResult {
        $key = self::RESULT_TRANSIENT . get_current_user_id();
        $stored = get_site_transient($key);

        if (!is_array($stored) || !is_string($stored['code'] ?? null)) {
            return null;
        }

        delete_site_transient($key);

        return (new ActionResult($stored['code'], !empty($stored['ok']), (string)($stored['detail'] ?? '')))->withPartnerUrl((string)($stored['partner_url'] ?? ''));
    }

    public function handle(): void {
        // phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The nonce is checked below; its action contains op and partner. Scopes are sanitised and filtered against Config::SCOPES in ScopeFields::read().
        $op = isset($_POST['op']) ? sanitize_key((string)wp_unslash($_POST['op'])) : '';
        $partner = isset($_POST['partner']) ? sanitize_key((string)wp_unslash($_POST['partner'])) : '';
        $url = isset($_POST['url']) ? trim(sanitize_text_field((string)wp_unslash($_POST['url']))) : '';
        $post = wp_unslash($_POST);
        // phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $userId = get_current_user_id();
        $result = null;

        if (!is_super_admin() || !current_user_can('manage_network_options')) {
            wp_die(esc_html__('You are not allowed to manage partners.', 'rrze-msm-network'), '', ['response' => 403]);
        }

        check_admin_referer(self::NONCE_PREFIX . $op . $partner);

        switch ($op) {
            case self::OP_GENERATE_KEY:
                $result = $this->actions->generateKey($userId);
                break;
            case self::OP_KNOCK:
                $result = $this->actions->knock($url, $userId, ScopeFields::read($post, ScopeFields::FIELD_SCOPES));
                break;
            case self::OP_CONFIRM:
                $result = $this->actions->confirm($partner, $userId, ScopeFields::read($post, ScopeFields::FIELD_GRANT), ScopeFields::read($post, ScopeFields::FIELD_REQUEST));
                break;
            case self::OP_REJECT:
                $result = $this->actions->reject($partner, $userId);
                break;
            case self::OP_REMOVE:
                $result = $this->actions->remove($partner, $userId);
                break;
            case self::OP_PING:
                $result = $this->actions->ping($partner, $userId);
                break;
            case self::OP_SCOPES:
                $result = $this->actions->changeScopes($partner, $userId, ScopeFields::read($post, ScopeFields::FIELD_SCOPES) ?? []);
                break;
            case self::OP_BLOCK:
                $result = $this->control->block($partner, $userId);
                break;
            case self::OP_UNBLOCK:
                $result = $this->control->unblock($partner, $userId);
                break;
            case self::OP_ROTATE_KEY:
                $result = $this->control->rotateKey($userId);
                break;
            case self::OP_SEND_KEY:
                $result = $this->control->sendKey($partner, $userId);
                break;
            case self::OP_INVENTORY:
                $result = $this->fetcher->refreshOne($partner, $userId);
                break;
            case self::OP_VIEWS:
                $result = $this->views->takeOver($partner, $userId);
                break;
            case self::OP_RESTORE_VIEWS:
                $result = $this->views->restore($userId);
                break;
            case self::OP_DISMISS_KNOCK:
                $result = $this->failedKnocks->remove($partner) ? ActionResult::success(ActionResult::KNOCK_DISMISSED) : ActionResult::failure(ActionResult::NOT_FOUND);
                break;
            case self::OP_ALLOW_ADDRESSES:
                // Validated as IP addresses in allow(); the note is plain text.
                $result = $this->allow->allow(
                    is_string($post[AllowAddressAction::FIELD_ADDRESSES] ?? null) ? sanitize_text_field($post[AllowAddressAction::FIELD_ADDRESSES]) : '',
                    is_string($post[AllowAddressAction::FIELD_NOTE] ?? null) ? substr(sanitize_text_field($post[AllowAddressAction::FIELD_NOTE]), 0, Config::MAX_PARTNER_NAME_LENGTH) : '',
                    $userId
                );
                break;
            default:
                $result = ActionResult::failure(ActionResult::NOT_FOUND);
        }

        set_site_transient(self::RESULT_TRANSIENT . $userId, [
            'code' => $result->getCode(),
            'ok' => $result->isOk(),
            'detail' => $result->getDetail(),
            'partner_url' => $result->getPartnerUrl(),
        ], Config::SETTINGS_ERROR_TTL);

        wp_safe_redirect($this->link->url());
        exit;
    }
}
