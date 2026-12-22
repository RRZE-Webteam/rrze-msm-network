<?php

namespace RRZE\MsmNetwork\Admin;

use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Inventory\InventoryFetcher;
use RRZE\MsmNetwork\Inventory\InventoryStore;
use RRZE\MsmNetwork\Network\ConnectionPolicy;
use RRZE\MsmNetwork\Network\Transport;
use RRZE\MsmNetwork\Pairing\ActionResult;
use RRZE\MsmNetwork\Pairing\FailedKnockStore;
use RRZE\MsmNetwork\Pairing\PartnerStore;
use RRZE\MsmNetwork\Pairing\Protocol;
use RRZE\MsmNetwork\Security\KeyStore;
use RRZE\MsmNetwork\Views\ViewsTakeover;
use RRZE\MultisiteManager\Extension\Views;

defined('ABSPATH') || exit;

/**
 * Section "Partners" of the tab "Network" (NetworkSettingsTab): own key and
 * address, form to request a partner, list of partners with their state in
 * both directions and the actions. The forms post to PartnerActionHandler;
 * the section has no MSM form.
 */
final class PartnersTab {
    private ?InventoryStore $inventory;
    private ConnectionPolicy $policy;
    private KeyStore $keys;
    private PartnerStore $store;
    private string $ownUrl;
    private string $ownName;
    private ?Views $views;
    private ?FailedKnockStore $failedKnocks;
    private Parties $parties;
    private ?NetworkViewLink $viewLink;

    /**
     * $inventory, $views, $failedKnocks: null shows no inventory state, view
     * restore or refused requests (tests). $transport: resolves the own host
     * name for the messages; null names this multisite by its URL only.
     * $viewLink: link to the dashboard view after an inventory retrieval.
     */
    public function __construct(ConnectionPolicy $policy, KeyStore $keys, PartnerStore $store, string $ownUrl, string $ownName, ?InventoryStore $inventory = null, ?Views $views = null, ?FailedKnockStore $failedKnocks = null, ?Transport $transport = null, ?NetworkViewLink $viewLink = null) {
        $this->viewLink = $viewLink;
        $this->failedKnocks = $failedKnocks;
        $this->parties = new Parties($ownUrl, $transport);
        $this->inventory = $inventory;
        $this->views = $views;
        $this->policy = $policy;
        $this->keys = $keys;
        $this->store = $store;
        $this->ownUrl = $ownUrl;
        $this->ownName = $ownName;
    }

    public function renderAdditional(): string {
        $result = PartnerActionHandler::takeResult();
        $html = '<div class="' . esc_attr(Config::WRAPPER_CLASS) . ' rrze-msm-network-settings rrze-msm-network-partners">';

        if ($result !== null) {
            $partner = $result->getPartnerUrl() !== '' ? $this->store->findByUrl($result->getPartnerUrl()) : null;
            $html .= $this->notice($result->isOk() ? 'success' : 'error', PartnerMessages::result($result->getCode(), $result->getDetail(), $this->partiesForUrl($result->getPartnerUrl())), AllowAddressAction::form($result->getDetail(), (string)($partner['id'] ?? ''), $result->getPartnerUrl()) . $this->viewLinkFor($result));
        }

        if (!$this->policy->canConnect()) {
            $html .= $this->notice('warning', __('The network function is switched off or no address range is allowed. Partners can be requested and answered only after this is set in the tab “Network”.', 'rrze-msm-network'));
        }

        $html .= $this->renderIdentity();
        $html .= $this->views !== null ? ViewsForms::restore($this->views) : '';
        $html .= $this->renderKnockForm();
        $html .= $this->renderPartners();
        $html .= $this->failedKnocks !== null ? FailedKnocksSection::render($this->failedKnocks->all(), $this->parties) : '';

        return $html . '</div>';
    }

    private function renderIdentity(): string {
        $status = $this->keys->getStatus();
        $html = '<h2>' . esc_html__('This multisite', 'rrze-msm-network') . '</h2>';

        $html .= '<table class="form-table" role="presentation"><tbody>';
        $html .= '<tr><th scope="row">' . esc_html__('Address', 'rrze-msm-network') . '</th><td>';
        $html .= $this->ownUrl !== ''
            ? '<code>' . esc_html($this->ownUrl) . '</code>'
            : esc_html__('The address of this network does not use HTTPS. Connections between multisites need HTTPS.', 'rrze-msm-network');
        $html .= '</td></tr>';
        $html .= '<tr><th scope="row">' . esc_html__('Name', 'rrze-msm-network') . '</th><td>' . esc_html($this->ownName) . '</td></tr>';
        $html .= '<tr><th scope="row">' . esc_html__('Key', 'rrze-msm-network') . '</th><td>';
        $html .= '<p>' . esc_html(PartnerMessages::keyStatus($status)) . '</p>';

        if ($status === KeyStore::STATUS_OK) {
            $html .= '<p>' . esc_html__('Fingerprint:', 'rrze-msm-network') . ' <code class="rrze-msm-network-fingerprint">' . esc_html($this->keys->getFingerprint()) . '</code></p>';
            $html .= '<p class="description">' . esc_html__('Partners see this fingerprint with your request. Compare it with them by phone or e-mail if you want to be sure. The secret part of the key is never shown.', 'rrze-msm-network') . '</p>';
            $html .= $this->renderKeyChange();
        } elseif ($status === KeyStore::STATUS_MISSING || $status === KeyStore::STATUS_UNREADABLE) {
            $html .= $this->actionForm(
                PartnerActionHandler::OP_GENERATE_KEY,
                '',
                $status === KeyStore::STATUS_MISSING ? __('Create key', 'rrze-msm-network') : __('Create new key', 'rrze-msm-network'),
                '',
                $status === KeyStore::STATUS_UNREADABLE ? __('Create a new key? All partners must then be paired again.', 'rrze-msm-network') : ''
            );
        }

        return $html . '</td></tr></tbody></table>';
    }

    /** Key change: start it, or its state and "send again" while it is open. */
    private function renderKeyChange(): string {
        $open = 0;
        $partner = [];

        if (!$this->keys->hasPrevious()) {
            return $this->actionForm(
                PartnerActionHandler::OP_ROTATE_KEY,
                '',
                __('Change key', 'rrze-msm-network'),
                '',
                $this->rotationQuestion()
            ) . '<p class="description">' . esc_html__('A key change does not help if the key was stolen: whoever has the old key can change it as well. Then block or remove the partners and pair again.', 'rrze-msm-network') . '</p>';
        }

        foreach ($this->store->all() as $partner) {
            $open += $partner['key_pending'] ? 1 : 0;
        }

        return '<p>' . esc_html(sprintf(
            /* translators: 1: number of partners, 2: date and time. */
            _n('Key change: %1$s partner has not confirmed the new key yet. The previous key is kept until %2$s; after that, it must pair again.', 'Key change: %1$s partners have not confirmed the new key yet. The previous key is kept until %2$s; after that, they must pair again.', $open, 'rrze-msm-network'),
            number_format_i18n($open),
            $this->formatTime($this->keys->getPreviousExpiry())
        )) . '</p>' . $this->actionForm(PartnerActionHandler::OP_SEND_KEY, '', __('Send new key to all of them', 'rrze-msm-network'), '');
    }

    private function renderKnockForm(): string {
        $id = 'msm-network-partners-url';
        $html = '<h2>' . esc_html__('Request a multisite', 'rrze-msm-network') . '</h2>';

        $html .= '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="rrze-msm-network-knock">';
        $html .= PartnerActionHandler::formFields(PartnerActionHandler::OP_KNOCK);
        $html .= '<p><label for="' . esc_attr($id) . '">' . esc_html__('Address of the partner network', 'rrze-msm-network') . '</label><br>';
        $html .= '<input type="url" class="regular-text code" id="' . esc_attr($id) . '" name="url" required pattern="https://.*" maxlength="' . esc_attr((string)Config::MAX_PARTNER_URL_LENGTH) . '" placeholder="https://www.example.org" aria-describedby="' . esc_attr($id . '-description') . '"></p>';
        $html .= '<p class="description" id="' . esc_attr($id . '-description') . '">' . esc_html__('The address of the main site of the other network. A super admin there must confirm the request; with that, a counter request for this multisite arrives here.', 'rrze-msm-network') . '</p>';
        $html .= ScopeFields::render(ScopeFields::FIELD_SCOPES, $id . '-scopes', __('Permissions to ask for', 'rrze-msm-network'), ScopeFields::all(), Config::DEFAULT_REQUESTED_SCOPES);
        $html .= '<p><button type="submit" class="button button-primary">' . esc_html__('Send request', 'rrze-msm-network') . '</button></p>';

        return $html . '</form>';
    }

    private function renderPartners(): string {
        $partners = $this->store->all();
        $partner = [];
        $html = '<h2>' . esc_html__('Partners', 'rrze-msm-network') . '</h2>';

        if ($partners === []) {
            return $html . '<p>' . esc_html__('No partners yet.', 'rrze-msm-network') . '</p>';
        }

        $html .= '<table class="widefat striped rrze-msm-network-partner-table">';
        $html .= '<caption class="screen-reader-text">' . esc_html__('Partners and the state of the pairing in both directions', 'rrze-msm-network') . '</caption>';
        $html .= '<thead><tr>';
        $html .= '<th scope="col">' . esc_html__('Multisite', 'rrze-msm-network') . '</th>';
        $html .= '<th scope="col">' . esc_html__('Requests of this multisite to the partner', 'rrze-msm-network') . '</th>';
        $html .= '<th scope="col">' . esc_html__('Requests of the partner to this multisite', 'rrze-msm-network') . '</th>';
        $html .= '<th scope="col">' . esc_html__('Actions', 'rrze-msm-network') . '</th>';
        $html .= '</tr></thead><tbody>';

        foreach ($partners as $partner) {
            $html .= $this->renderPartnerRow($partner);
        }

        return $html . '</tbody></table>';
    }

    /** Both sides for the messages about $partner. */
    private function partiesFor(array $partner): Parties {
        return $this->parties->withPartner((string)$partner['url'], (string)$partner['address']);
    }

    /** Both sides for the result of an action; the partner by its URL. */
    private function partiesForUrl(string $url): Parties {
        $partner = $url !== '' ? $this->store->findByUrl($url) : null;

        return $partner !== null ? $this->partiesFor($partner) : $this->parties->withPartner($url, '');
    }

    private function renderPartnerRow(array $partner): string {
        $label = $partner['name'] !== '' ? $partner['name'] : $partner['url'];
        $publicKey = Protocol::decodePublicKey($partner['public_key']);
        $error = [];
        $html = '<tr>';

        $html .= '<th scope="row"><strong>' . esc_html($label) . '</strong><br><code>' . esc_html($partner['url']) . '</code>';

        if ($publicKey !== '') {
            $html .= '<br><span class="description">' . esc_html__('Fingerprint:', 'rrze-msm-network') . '</span> <code class="rrze-msm-network-fingerprint">' . esc_html(KeyStore::fingerprint($publicKey)) . '</code>';
        }

        if ($partner['blocked']) {
            $html .= '<br><strong class="rrze-msm-network-blocked">' . esc_html(sprintf(
                /* translators: %s: date and time. */
                __('Blocked here since %s', 'rrze-msm-network'),
                $this->formatTime((int)$partner['blocked_at'])
            )) . '</strong>';
        }

        if ($partner['key_pending']) {
            $html .= '<br><span class="description">' . esc_html__('Has not confirmed the new key of this multisite yet.', 'rrze-msm-network') . '</span>';
        }

        $html .= '</th>';

        $html .= '<td>' . esc_html(PartnerMessages::outbound($partner['outbound']));
        $html .= $this->scopeLine($partner['outbound'] === PartnerStore::OUTBOUND_ACCEPTED ? __('Granted:', 'rrze-msm-network') : __('Asked for:', 'rrze-msm-network'), $partner['outbound'] === PartnerStore::OUTBOUND_ACCEPTED ? $partner['outbound_scopes'] : $partner['outbound_scopes_requested']);

        $html .= PartnerDates::outbound($partner);

        if ($partner['outbound'] === PartnerStore::OUTBOUND_FAILED && $partner['outbound_error'] !== '') {
            $error = explode(':', (string)$partner['outbound_error'], 2);
            $html .= '<br><span class="description">' . esc_html(PartnerMessages::result($error[0], $error[1] ?? '', $this->partiesFor($partner))) . '</span>';
            $html .= AllowAddressAction::form($error[1] ?? '', $partner['id'], $partner['url']);
        }

        $html .= $this->inventoryLine($partner);
        $html .= '</td>';

        $html .= '<td>' . esc_html(PartnerMessages::inbound($partner['inbound']));

        if ($partner['inbound'] !== PartnerStore::INBOUND_NONE) {
            $html .= $this->scopeLine(__('Asked for:', 'rrze-msm-network'), $partner['inbound_scopes_requested']);
        }

        if ($partner['inbound'] === PartnerStore::INBOUND_ACCEPTED) {
            $html .= $this->scopeLine(__('Granted:', 'rrze-msm-network'), $partner['inbound_scopes']);
        }

        $html .= PartnerDates::inbound($partner);

        $html .= '</td>';
        $html .= '<td class="rrze-msm-network-actions">' . $this->renderPartnerActions($partner, $label) . '</td>';

        return $html . '</tr>';
    }

    /** State of the inventory retrieval from this partner (outbound column). */
    private function inventoryLine(array $partner): string {
        $entry = $this->inventory !== null && InventoryFetcher::isEligible($partner) ? $this->inventory->get($partner['id']) : null;
        $error = [];
        $text = '';

        if ($entry === null) {
            return '';
        }

        $text = $entry['fetched_at'] > 0 ? sprintf(
            /* translators: %s: date and time. */
            __('Inventory retrieved on %s', 'rrze-msm-network'),
            $this->formatTime((int)$entry['fetched_at'])
        ) : __('Inventory not retrieved yet', 'rrze-msm-network');

        if ($entry['error'] !== '') {
            $error = explode(':', (string)$entry['error'], 2);
            $text .= '. ' . sprintf(
                /* translators: %s: reason. */
                __('Last attempt failed: %s', 'rrze-msm-network'),
                PartnerMessages::result($error[0], $error[1] ?? '', $this->partiesFor($partner))
            );
        }

        return '<br><span class="description">' . esc_html($text) . '</span>';
    }

    private function renderPartnerActions(array $partner, string $label): string {
        $html = '';

        // Blocked: only unblocking; everything else waits.
        if ($partner['blocked']) {
            return $this->actionForm(PartnerActionHandler::OP_UNBLOCK, $partner['id'], __('Unblock', 'rrze-msm-network'), $label, __('Unblock this partner? The previous state and permissions apply again, and the partner is informed.', 'rrze-msm-network'));
        }

        if ($partner['key_pending'] && $this->keys->hasPrevious()) {
            $html .= $this->actionForm(PartnerActionHandler::OP_SEND_KEY, $partner['id'], __('Send new key', 'rrze-msm-network'), $label, '', true);
        }

        if ($partner['inbound'] === PartnerStore::INBOUND_PENDING) {
            $html .= $this->renderConfirmForm($partner, $label);
            $html .= $this->actionForm(PartnerActionHandler::OP_REJECT, $partner['id'], __('Reject', 'rrze-msm-network'), $label, __('Reject the request of this multisite?', 'rrze-msm-network'));
        }

        if ($partner['inbound'] === PartnerStore::INBOUND_ACCEPTED) {
            $html .= $this->renderScopesForm($partner, $label);
        }

        if (!$partner['key_pending'] && in_array($partner['outbound'], [PartnerStore::OUTBOUND_NONE, PartnerStore::OUTBOUND_FAILED, PartnerStore::OUTBOUND_REJECTED, PartnerStore::OUTBOUND_REQUESTED], true)) {
            $html .= '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            $html .= PartnerActionHandler::formFields(PartnerActionHandler::OP_KNOCK);
            $html .= '<input type="hidden" name="url" value="' . esc_attr($partner['url']) . '">';
            $html .= '<button type="submit" class="button">' . esc_html__('Send request again', 'rrze-msm-network') . '<span class="screen-reader-text">: ' . esc_html($label) . '</span></button>';
            $html .= '</form>';
        }

        if (InventoryFetcher::isEligible($partner)) {
            $html .= $this->actionForm(PartnerActionHandler::OP_INVENTORY, $partner['id'], __('Retrieve inventory', 'rrze-msm-network'), $label);
        }

        $html .= ViewsTakeover::isEligible($partner) ? ViewsForms::takeOver($partner['id'], $label) : '';

        if ($partner['outbound'] !== PartnerStore::OUTBOUND_NONE) {
            $html .= $this->actionForm(PartnerActionHandler::OP_PING, $partner['id'], __('Check connection', 'rrze-msm-network'), $label);
        }

        $html .= $this->actionForm(PartnerActionHandler::OP_BLOCK, $partner['id'], __('Block', 'rrze-msm-network'), $label, __('Block this partner? All its requests are refused at once and this multisite sends it nothing until it is unblocked. The partner is informed.', 'rrze-msm-network'));

        return $html . $this->actionForm(PartnerActionHandler::OP_REMOVE, $partner['id'], __('Remove', 'rrze-msm-network'), $label, __('Remove this partner here? The partner is not informed; to work together again, both sides must pair again.', 'rrze-msm-network'));
    }

    /**
     * Confirmation: the permissions granted to the partner (only requested
     * ones, all ticked) and, unless this multisite is already allowed there,
     * the permissions asked for in the counter request.
     */
    private function renderConfirmForm(array $partner, string $label): string {
        $idBase = 'rrze-msm-network-confirm-' . $partner['id'];
        $html = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="rrze-msm-network-scope-form">';

        $html .= PartnerActionHandler::formFields(PartnerActionHandler::OP_CONFIRM, $partner['id']);
        $html .= ScopeFields::render(ScopeFields::FIELD_GRANT, $idBase . '-grant', __('Grant to the partner', 'rrze-msm-network'), $partner['inbound_scopes_requested'], $partner['inbound_scopes_requested']);

        if ($partner['outbound'] !== PartnerStore::OUTBOUND_ACCEPTED) {
            $html .= ScopeFields::render(ScopeFields::FIELD_REQUEST, $idBase . '-request', __('Ask the partner for', 'rrze-msm-network'), ScopeFields::all(), $partner['outbound_scopes_requested'] !== [] ? $partner['outbound_scopes_requested'] : Config::DEFAULT_REQUESTED_SCOPES);
        }

        $html .= '<button type="submit" class="button button-primary">' . esc_html__('Confirm', 'rrze-msm-network') . '<span class="screen-reader-text">: ' . esc_html($label) . '</span></button>';

        return $html . '</form>';
    }

    /** Changes the permissions of an allowed partner; it is informed. */
    private function renderScopesForm(array $partner, string $label): string {
        $html = '<details class="rrze-msm-network-scope-form"><summary>' . esc_html__('Change permissions', 'rrze-msm-network') . '<span class="screen-reader-text">: ' . esc_html($label) . '</span></summary>';

        $html .= '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        $html .= PartnerActionHandler::formFields(PartnerActionHandler::OP_SCOPES, $partner['id']);
        $html .= ScopeFields::render(ScopeFields::FIELD_SCOPES, 'rrze-msm-network-scopes-' . $partner['id'], __('Granted to the partner', 'rrze-msm-network'), ScopeFields::all(), $partner['inbound_scopes']);
        $html .= '<button type="submit" class="button">' . esc_html__('Save permissions', 'rrze-msm-network') . '</button>';

        return $html . '</form></details>';
    }

    private function scopeLine(string $prefix, array $scopes): string {
        return '<br><span class="description">' . esc_html($prefix . ' ' . PartnerMessages::scopeList($scopes)) . '</span>';
    }

    /**
     * Form with one button. $label names the partner for screen readers;
     * $confirm asks before sending (admin script, data-confirm).
     */
    private function actionForm(string $op, string $partnerId, string $text, string $label, string $confirm = '', bool $primary = false): string {
        $html = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';

        $html .= PartnerActionHandler::formFields($op, $partnerId);
        $html .= '<button type="submit" class="button' . ($primary ? ' button-primary' : '') . '"' . ($confirm !== '' ? ' data-confirm="' . esc_attr($confirm) . '"' : '') . '>' . esc_html($text);
        $html .= $label !== '' ? '<span class="screen-reader-text">: ' . esc_html($label) . '</span>' : '';

        return $html . '</button></form>';
    }

    /** Confirmation of a key change, with the grace period of Config. */
    private function rotationQuestion(): string {
        $days = Config::KEY_ROTATION_GRACE_DAYS;

        return sprintf(
            /* translators: %d: number of days the previous key is kept. */
            _n('Create a new key and send it to all partners? Partners that cannot be reached keep working with the previous key for %d day.', 'Create a new key and send it to all partners? Partners that cannot be reached keep working with the previous key for %d days.', $days, 'rrze-msm-network'),
            $days
        );
    }

    private function formatTime(int $timestamp): string {
        return PartnerDates::time($timestamp);
    }

    /** After an inventory retrieval: where the inventory is shown. */
    private function viewLinkFor(ActionResult $result): string {
        if ($this->viewLink === null || $result->getCode() !== ActionResult::INVENTORY_RECEIVED) {
            return '';
        }

        return '<p><a href="' . esc_url($this->viewLink->url()) . '">' . esc_html__('Show the inventory in the dashboard view “Network”', 'rrze-msm-network') . '</a></p>';
    }

    /** $form: escaped HTML after the message (AllowAddressAction::form()). */
    private function notice(string $type, string $message, string $form = ''): string {
        return '<div class="notice notice-' . esc_attr($type) . ' inline"><p>' . esc_html($message) . '</p>' . $form . '</div>';
    }
}
