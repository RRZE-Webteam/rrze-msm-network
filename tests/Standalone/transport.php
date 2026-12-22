<?php
/**
 * Regression for Network\WordPressTransport (plugin review 22.12.2026):
 * - User-Agent by the RRZE crawler rules;
 * - the address pin is set in http_api_curl; if it cannot be set, the
 *   handle gets an empty URL, so cURL fails before connecting;
 * - if the hook did not run, the answer is discarded (pin_failed).
 * Needs the PHP cURL extension (as the plugin does).
 * Run: php tests/Standalone/transport.php
 */
declare(strict_types=1);

namespace {
    require dirname(__DIR__) . '/Support/bootstrap.php';

    use RRZE\MsmNetwork\Config;
    use RRZE\MsmNetwork\Network\HttpResult;
    use RRZE\MsmNetwork\Network\WordPressTransport;

    // Minimal HTTP API: wp_remote_request() runs the registered
    // http_api_curl callback with a real cURL handle, unless the test
    // simulates another transport.
    $GLOBALS['test_curl_callback'] = null;
    $GLOBALS['test_fire_curl_hook'] = true;
    $GLOBALS['test_curl_url'] = null;
    $GLOBALS['test_hook_url'] = '';

    function add_action($hook, $callback, $priority = 10, $args = 1) {
        unset($priority, $args);

        if ($hook === 'http_api_curl') {
            $GLOBALS['test_curl_callback'] = $callback;
        }

        return true;
    }

    function remove_action($hook, $callback, $priority = 10) {
        unset($callback, $priority);

        if ($hook === 'http_api_curl') {
            $GLOBALS['test_curl_callback'] = null;
        }

        return true;
    }

    function wp_remote_request($url, $args = []) {
        $handle = null;
        $hookUrl = $GLOBALS['test_hook_url'] !== '' ? $GLOBALS['test_hook_url'] : $url;

        if ($GLOBALS['test_fire_curl_hook'] && is_callable($GLOBALS['test_curl_callback'])) {
            $handle = curl_init($url);
            call_user_func($GLOBALS['test_curl_callback'], $handle, $args, $hookUrl);
            $GLOBALS['test_curl_url'] = curl_getinfo($handle, CURLINFO_EFFECTIVE_URL);
        }

        return ['response' => ['code' => 200], 'body' => '{"ok":true}'];
    }

    function is_wp_error($value) {
        unset($value);

        return false;
    }

    function wp_remote_retrieve_response_code($response) {
        return $response['response']['code'];
    }

    function wp_remote_retrieve_body($response) {
        return $response['body'];
    }

    if (!function_exists('curl_init')) {
        echo "transport: skipped, PHP cURL extension missing.\n";
        exit(0);
    }

    $url = 'https://b.example.org/?rest_route=/rrze-msm-network/v1/ping';

    // User-Agent.
    check(WordPressTransport::userAgent('0.1.12', 'https://github.com/RRZE-Webteam/rrze-msm-network') === 'FAU-RRZE-MSM-Network/0.1.12 (+https://github.com/RRZE-Webteam/rrze-msm-network;mailto:webmaster@fau.de)', 'User-Agent follows FAU-<ORG>-<BOT>/<VERSION> (+<INFO-URL>;mailto:<CONTACT>)');
    check(str_starts_with(Config::USER_AGENT_NAME, 'FAU-RRZE-') && filter_var(Config::USER_AGENT_CONTACT, FILTER_VALIDATE_EMAIL) !== false, 'User-Agent name and contact in Config');
    check(WordPressTransport::usesCurl(), 'cURL usable in this test environment');

    $transport = new WordPressTransport('0.1.12', 'https://github.com/RRZE-Webteam/rrze-msm-network');

    // Hook runs for the same URL: pinned, URL kept, answer used.
    $result = $transport->send('GET', $url, [], '', '192.0.2.10');
    check($GLOBALS['test_curl_url'] === $url && $result->getError() === '' && $result->getStatus() === 200, 'pin set in http_api_curl, request made, answer used');
    check($GLOBALS['test_curl_callback'] === null, 'hook removed after the request');

    // Hook runs for another URL while our request is open: handle emptied.
    $GLOBALS['test_hook_url'] = 'https://other.example.org/';
    $result = $transport->send('GET', $url, [], '', '192.0.2.10');
    check($GLOBALS['test_curl_url'] === '', 'other URL in the hook: handle URL emptied, cURL fails before connecting');
    check($result->getError() === HttpResult::ERROR_PIN_FAILED, 'other URL in the hook: answer discarded (pin_failed)');
    $GLOBALS['test_hook_url'] = '';

    // Hook did not run (other transport): answer discarded.
    $GLOBALS['test_fire_curl_hook'] = false;
    $GLOBALS['test_curl_url'] = null;
    $result = $transport->send('GET', $url, [], '', '2001:db8::10');
    check($GLOBALS['test_curl_url'] === null && $result->getError() === HttpResult::ERROR_PIN_FAILED, 'hook not run: answer discarded (pin_failed)');
    $GLOBALS['test_fire_curl_hook'] = true;

    // IPv6 pin entry in brackets.
    $result = $transport->send('GET', $url, [], '', '2001:db8::10');
    check($result->getError() === '' && $GLOBALS['test_curl_url'] === $url, 'IPv6 address pinned');

    finish('transport');
}
