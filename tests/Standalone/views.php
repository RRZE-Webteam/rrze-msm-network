<?php
/**
 * Regression for the takeover of dashboard views (GET /views, scope
 * views:read) between simulated multisites (tests/Support/test-network.php,
 * Views double of the MSM):
 * - B answers A with its saved views only with the scope;
 * - A takes them over per button, the MSM keeps the previous views, A can
 *   restore them once;
 * - without the scope, blocked, unreachable, invalid answer or a failed
 *   save: nothing changes, the failure is logged as warning;
 * - success and restore are logged as audit entries;
 * - the forms: button with confirmation, restore only with a backup.
 * Run: php tests/Standalone/views.php
 */
declare(strict_types=1);

namespace {
    require dirname(__DIR__) . '/Support/test-network.php';

    $GLOBALS['options'] = ['date_format' => 'd.m.Y', 'time_format' => 'H:i'];

    function admin_url($path = '') {
        return 'https://example.org/wp-admin/' . $path;
    }

    function wp_nonce_field($action, $name = '_wpnonce', $referer = true, $display = true) {
        return '<input type="hidden" name="' . $name . '" value="nonce-' . $action . '">';
    }

    if (!function_exists('esc_html')) {
        function esc_html($text) {
            return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8');
        }

        function esc_attr($text) {
            return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8');
        }

        function esc_url($url) {
            return htmlspecialchars((string)$url, ENT_QUOTES, 'UTF-8');
        }
    }

    if (!function_exists('__')) {
        function __($text, $domain = 'default') {
            return $text;
        }
    }

    if (!function_exists('esc_html__')) {
        function esc_html__($text, $domain = 'default') {
            return esc_html($text);
        }
    }

    function get_option($name, $default = false) {
        return $GLOBALS['options'][$name] ?? $default;
    }

    function wp_date($format, $timestamp = null) {
        return date($format, (int)$timestamp);
    }

    use RRZE\MsmNetwork\Admin\PartnerActionHandler;
    use RRZE\MsmNetwork\Admin\ViewsForms;
    use RRZE\MsmNetwork\Config;
    use RRZE\MsmNetwork\Network\IncomingRequest;
    use RRZE\MsmNetwork\Pairing\ActionResult;
    use RRZE\MsmNetwork\Pairing\Protocol;
    use RRZE\MsmNetwork\Security\RequestSignature;
    use RRZE\MsmNetwork\Views\ViewsAnswer;
    use RRZE\MsmNetwork\Views\ViewsTakeover;

    /** Signed GET of $sender to $route of $receiver. */
    function signedGet(TestNetwork $sender, TestNetwork $receiver, string $route): array {
        $previous = TestNetwork::enter($sender);
        $headers = RequestSignature::createHeaders($sender->keys, 'GET', $route, '', $sender->url, $receiver->url, time());

        TestNetwork::leave($previous);

        return $receiver->receive(new IncomingRequest('GET', $route, $headers, '', $sender->address));
    }

    $ranges = '192.0.2.0/24';
    $a = new TestNetwork('a.example.org', '192.0.2.10', $ranges);
    $b = new TestNetwork('b.example.org', '192.0.2.20', $ranges);
    pairNetworks($a, $b);
    // Pairing preselects all scopes; B restricts A to the inventory.
    $b->actWith('changeScopes', [$b->partner($a)['id'], 1, [Config::INVENTORY_SCOPE]]);
    $own = ['default' => ['label' => 'Default', 'system' => true, 'extension' => false, 'widgets' => ['summary'], 'widths' => []]];
    $theirs = [
        'default' => ['label' => 'Default', 'system' => true, 'extension' => false, 'widgets' => ['status', 'summary'], 'widths' => ['status' => 'full']],
        'team' => ['label' => 'Team', 'system' => false, 'extension' => false, 'widgets' => ['plugin_usage'], 'widths' => []],
    ];
    $a->views->saved = $own;
    $b->views->saved = $theirs;
    $bId = $a->partner($b)['id'];

    // Without the scope.
    check(!ViewsTakeover::isEligible($a->partner($b)), 'A may not take over the views of B (not granted)');
    check($a->views($bId)->getCode() === ActionResult::NO_VIEWS_ACCESS && $a->views->saved === $own, 'A: button refused without the scope, nothing changed');
    $answer = signedGet($a, $b, Protocol::ROUTE_VIEWS);
    check($answer['status'] === 403 && ($answer['body']['error'] ?? '') === 'missing_scope' && !isset($answer['body']['views']), 'B: route refuses A without views:read, no data');

    // B grants A views:read.
    $b->actWith('changeScopes', [$b->partner($a)['id'], 1, [Config::INVENTORY_SCOPE, Config::VIEWS_SCOPE]]);
    check(ViewsTakeover::isEligible($a->partner($b)), 'A: learnt that B allows views:read');
    $answer = signedGet($a, $b, Protocol::ROUTE_VIEWS);
    check($answer['status'] === 200 && $answer['body']['url'] === 'https://b.example.org' && (array)$answer['body']['views'] === $theirs, 'B: route answers with its saved views');
    check(in_array('views', array_column(array_column($b->logger->entries, 2), 'endpoint'), true), 'B: request logged as audit with endpoint views');

    $result = $a->views($bId);
    check($result->getCode() === ActionResult::VIEWS_TAKEN_OVER && $a->views->saved === $theirs, 'A: views of B taken over');
    check($a->views->backup === $own && $a->views->getBackupTime() > 0, 'A: previous views kept by the MSM');
    check($a->logger->count('RRZE-MSM-Network: Dashboard views taken over', 'audit') === 1 && end($a->logger->entries)[2]['count'] === 2 && end($a->logger->entries)[2]['partner'] === 'https://b.example.org', 'A: takeover logged as audit with partner and number of views');

    // Restore.
    check($a->views()->getCode() === ActionResult::VIEWS_RESTORED && $a->views->saved === $own && $a->views->getBackupTime() === 0, 'A: previous views restored');
    check($a->logger->count('RRZE-MSM-Network: Dashboard views restored', 'audit') === 1, 'A: restore logged as audit');
    check($a->views()->getCode() === ActionResult::NO_VIEWS_BACKUP && $a->logger->count('RRZE-MSM-Network: Partner action failed', 'warning') >= 1, 'A: restore without backup refused and logged');

    // Failures: nothing changes.
    $a->views->failReplace = true;
    check($a->views($bId)->getCode() === ActionResult::VIEWS_NOT_SAVED && $a->views->saved === $own, 'A: save failed, nothing changed');
    $a->views->failReplace = false;
    $address = $b->address;
    $b->address = '198.51.100.20';
    check($a->views($bId)->getCode() === ActionResult::UNREACHABLE && $a->views->saved === $own, 'A: B unreachable, nothing changed');
    $b->address = $address;
    $endpoint = (new ReflectionProperty($b->routes, 'viewsEndpoint'))->getValue($b->routes);
    $ownUrl = new ReflectionProperty($endpoint, 'ownUrl');
    $ownUrl->setValue($endpoint, 'https://x.example.org');
    check($a->views($bId)->getCode() === ActionResult::INVALID_ANSWER && $a->views->saved === $own, 'A: answer with the address of another network refused');
    $ownUrl->setValue($endpoint, $b->url);
    check($a->control('block', [$bId, 1])->isOk() && $a->views($bId)->getCode() === ActionResult::NO_VIEWS_ACCESS, 'A: blocked B: no takeover');
    $a->control('unblock', [$bId, 1]);

    // Answer checks.
    $valid = ['protocol' => Config::PROTOCOL_VERSION, 'url' => 'https://b.example.org', 'views' => $theirs];
    check(ViewsAnswer::parse($valid, 'https://b.example.org') === $theirs, 'answer: valid');
    check(ViewsAnswer::parse(array_merge($valid, ['views' => []]), 'https://b.example.org') === [], 'answer: no saved views is valid (defaults)');
    check(ViewsAnswer::parse(array_merge($valid, ['protocol' => 99]), 'https://b.example.org') === null && ViewsAnswer::parse(array_merge($valid, ['views' => 'all']), 'https://b.example.org') === null, 'answer: other protocol or missing views refused');
    check(ViewsAnswer::parse(array_merge($valid, ['views' => ['ok' => [], 3 => ['label' => 'numeric'], 'bad' => 'x']]), 'https://b.example.org') === ['ok' => []], 'answer: entries without slug or array dropped');
    $many = [];

    for ($i = 0; $i < Config::MAX_VIEWS + 5; $i++) {
        $many['v' . $i] = [];
    }

    check(count(ViewsAnswer::parse(array_merge($valid, ['views' => $many]), 'https://b.example.org')) === Config::MAX_VIEWS, 'answer: at most MAX_VIEWS views');

    // Forms.
    $html = ViewsForms::takeOver($bId, 'B <i>Net</i>');
    check(str_contains($html, 'name="op" value="' . PartnerActionHandler::OP_VIEWS . '"') && str_contains($html, 'name="partner" value="' . $bId . '"') && str_contains($html, 'data-confirm="Replace all dashboard views') && str_contains($html, 'nonce-rrze_msm_network_partner_views' . $bId), 'form: takeover button with partner, nonce and confirmation');
    check(str_contains($html, 'B &lt;i&gt;Net&lt;/i&gt;') && !str_contains($html, '<i>'), 'form: partner name escaped');
    check(ViewsForms::restore($a->views) === '', 'form: no restore without backup');
    $a->views($bId);
    $html = ViewsForms::restore($a->views);
    check(str_contains($html, 'name="op" value="' . PartnerActionHandler::OP_RESTORE_VIEWS . '"') && str_contains($html, 'data-confirm=') && str_contains($html, date('d.m.Y', $a->views->getBackupTime())), 'form: restore with date of the takeover and confirmation');

    finish('views');
}
