<?php

namespace RRZE\MsmNetwork\Dashboard;

use RRZE\MsmNetwork\Admin\PartnerMessages;
use RRZE\MsmNetwork\Admin\PartnersLink;
use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Pairing\PartnerStore;
use RRZE\MsmNetwork\Security\KeyStore;
use RRZE\MultisiteManager\Extension\WidgetInterface;

defined('ABSPATH') || exit;

/**
 * Dashboard widget "Partner requests and notices": open requests in both
 * directions and states of partners that need attention (rejected, failed,
 * blocked, key change not confirmed). First what needs a decision here,
 * then notices. Reads stored state only.
 */
final class RequestsWidget implements WidgetInterface {
    private const ACTION = 'action';
    private const NOTICE = 'notice';

    private PartnerStore $partners;
    private KeyStore $keys;
    // End of the previous key, read once per display (decrypts the key).
    private ?int $keyExpiry = null;

    private PartnersLink $link;

    public function __construct(PartnerStore $partners, KeyStore $keys, PartnersLink $link) {
        $this->link = $link;
        $this->partners = $partners;
        $this->keys = $keys;
    }

    public function getId(): string {
        return Config::WIDGET_REQUESTS;
    }

    public function getTitle(): string {
        return __('Partner requests and notices', 'rrze-msm-network');
    }

    public function getDescription(): string {
        return __('Requests of other multisites waiting for a decision here, own requests without an answer and notices about partners, such as a block or an incomplete key change.', 'rrze-msm-network');
    }

    public function getAvailableWidths(): array {
        return ['full', 'half', 'third'];
    }

    public function getDefaultWidth(): string {
        return 'half';
    }

    public function render(): string {
        $items = [];
        $record = [];
        $item = [];
        $html = '';

        if (!PartnerList::canSeeDetails()) {
            return '<p>' . esc_html__('Only super admins can see the partners of this multisite.', 'rrze-msm-network') . '</p>';
        }

        foreach (PartnerList::sorted($this->partners->all()) as $record) {
            $items = array_merge($items, $this->itemsOf($record));
        }

        if ($items === []) {
            return '<p>' . esc_html__('There are no open requests or notices.', 'rrze-msm-network') . '</p>';
        }

        usort($items, [self::class, 'compareItems']);
        $html .= '<ul class="rrze-msm-network-requests">';

        foreach ($items as $item) {
            $html .= '<li class="rrze-msm-network-request is-' . esc_attr($item['kind']) . '">'
                . ($item['kind'] === self::ACTION ? '<strong>' . esc_html__('Decision needed:', 'rrze-msm-network') . '</strong> ' : '')
                . esc_html($item['text'])
                . ($item['time'] > 0 ? ' <span class="rrze-msm-network-request-time">(' . esc_html($this->date($item['time'])) . ')</span>' : '')
                . '</li>';
        }

        return $html . '</ul>' . PartnerList::partnersLink($this->link);
    }

    /** Actions first, then the newest. */
    public static function compareItems(array $first, array $second): int {
        if ($first['kind'] !== $second['kind']) {
            return $first['kind'] === self::ACTION ? -1 : 1;
        }

        return $second['time'] <=> $first['time'];
    }

    /** @return array<int, array{kind: string, text: string, time: int}> */
    private function itemsOf(array $record): array {
        $name = PartnerList::name($record);
        $items = [];

        if ($record['blocked']) {
            /* translators: %s: name of the partner multisite. */
            $items[] = $this->item(self::NOTICE, sprintf(__('%s is blocked here.', 'rrze-msm-network'), $name), (int)$record['blocked_at']);
        }

        if ($record['inbound'] === PartnerStore::INBOUND_PENDING && !$record['blocked']) {
            $items[] = $this->item(self::ACTION, sprintf(
                /* translators: 1: name of the partner multisite, 2: list of permissions. */
                __('%1$s asks for access to this multisite (%2$s).', 'rrze-msm-network'),
                $name,
                PartnerMessages::scopeList($record['inbound_scopes_requested'])
            ), (int)$record['inbound_requested_at']);
        }

        return array_merge($items, $this->outboundItems($record, $name));
    }

    private function outboundItems(array $record, string $name): array {
        $items = [];
        $time = (int)$record['outbound_requested_at'];

        switch ($record['outbound']) {
            case PartnerStore::OUTBOUND_REQUESTED:
                /* translators: %s: name of the partner multisite. */
                $items[] = $this->item(self::NOTICE, sprintf(__('The request to %s has not been answered yet.', 'rrze-msm-network'), $name), $time);
                break;
            case PartnerStore::OUTBOUND_FAILED:
                /* translators: %s: name of the partner multisite. */
                $items[] = $this->item(self::NOTICE, sprintf(__('The request to %s could not be delivered.', 'rrze-msm-network'), $name), $time);
                break;
            case PartnerStore::OUTBOUND_REJECTED:
                /* translators: %s: name of the partner multisite. */
                $items[] = $this->item(self::NOTICE, sprintf(__('%s rejected the request of this multisite.', 'rrze-msm-network'), $name), $time);
                break;
            case PartnerStore::OUTBOUND_BLOCKED:
                /* translators: %s: name of the partner multisite. */
                $items[] = $this->item(self::NOTICE, sprintf(__('%s has blocked this multisite.', 'rrze-msm-network'), $name), 0);
                break;
        }

        if ($record['key_pending']) {
            $this->keyExpiry ??= $this->keys->getPreviousExpiry();
            $items[] = $this->item(self::ACTION, $this->keyExpiry > 0 ? sprintf(
                /* translators: 1: name of the partner multisite, 2: date. */
                __('%1$s has not confirmed the new key of this multisite yet. The previous key is kept until %2$s.', 'rrze-msm-network'),
                $name,
                $this->date($this->keyExpiry)
            ) : sprintf(
                /* translators: %s: name of the partner multisite. */
                __('%s has not confirmed the new key of this multisite, and the previous key has expired. Pair again.', 'rrze-msm-network'),
                $name
            ), 0);
        }

        return $items;
    }

    private function item(string $kind, string $text, int $time): array {
        return ['kind' => $kind, 'text' => $text, 'time' => $time];
    }

    private function date(int $time): string {
        return wp_date(get_option('date_format') . ' ' . get_option('time_format'), $time);
    }
}
