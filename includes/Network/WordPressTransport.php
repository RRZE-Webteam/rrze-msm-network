<?php

namespace RRZE\MsmNetwork\Network;

use RRZE\MsmNetwork\Config;

defined('ABSPATH') || exit;

/**
 * Transport over the WordPress HTTP API (cURL). The checked address is
 * pinned with CURLOPT_RESOLVE in http_api_curl, before cURL connects. A
 * request is only made if WordPress will use cURL; if the pin cannot be set
 * in the hook, the handle is made to fail before it sends anything; if the
 * hook did not run at all, the answer is discarded.
 */
final class WordPressTransport implements Transport {
    private string $userAgent;
    private string $pinUrl = '';
    private string $pinEntry = '';
    private bool $pinApplied = false;

    /**
     * @param string $infoUrl Information page of the plugin (Plugin URI).
     */
    public function __construct(string $pluginVersion, string $infoUrl) {
        $this->userAgent = self::userAgent($pluginVersion, $infoUrl);
    }

    /**
     * User-Agent of the RRZE crawler rules:
     * FAU-<ORG>-<BOT>/<VERSION> (+<INFO-URL>;mailto:<CONTACT>).
     */
    public static function userAgent(string $pluginVersion, string $infoUrl): string {
        return Config::USER_AGENT_NAME . '/' . $pluginVersion . ' (+' . $infoUrl . ';mailto:' . Config::USER_AGENT_CONTACT . ')';
    }

    /** True if the WordPress HTTP API sends HTTPS requests with cURL. */
    public static function usesCurl(): bool {
        if (!function_exists('curl_init') || !function_exists('curl_exec')) {
            return false;
        }

        // Same test as the Requests library when it picks its transport.
        return !class_exists(\WpOrg\Requests\Transport\Curl::class) || \WpOrg\Requests\Transport\Curl::test(['ssl' => true]);
    }

    public function resolve(string $host): array {
        $addresses = [];
        $records = [];
        $record = [];

        // phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged -- A failed lookup is an expected result (no record), not an error to report.
        $addresses = @gethostbynamel($host) ?: [];
        $records = @dns_get_record($host, DNS_AAAA) ?: [];
        // phpcs:enable WordPress.PHP.NoSilencedErrors.Discouraged

        foreach ($records as $record) {
            if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                $addresses[] = $record['ipv6'];
            }
        }

        return array_values(array_unique($addresses));
    }

    public function send(string $method, string $url, array $headers, string $body, string $pinnedAddress): HttpResult {
        $response = null;
        $pinned = false;

        // The pin needs cURL; without it the request is not made at all.
        if (!self::usesCurl()) {
            return HttpResult::failed(HttpResult::ERROR_NO_CURL);
        }

        $this->pinUrl = $url;
        $this->pinEntry = NetworkUrl::getHost($url) . ':' . NetworkUrl::getPort($url) . ':' . (str_contains($pinnedAddress, ':') ? '[' . $pinnedAddress . ']' : $pinnedAddress);
        $this->pinApplied = false;
        add_action('http_api_curl', [$this, 'pinAddress'], 10, 3);

        $response = wp_remote_request($url, [
            'method' => $method,
            'headers' => $headers,
            'body' => $method === 'GET' ? null : $body,
            'timeout' => Config::HTTP_TIMEOUT,
            'redirection' => 0,
            'sslverify' => true,
            'limit_response_size' => Config::MAX_RESPONSE_BYTES,
            'user-agent' => $this->userAgent,
        ]);

        remove_action('http_api_curl', [$this, 'pinAddress'], 10);
        $pinned = $this->pinApplied;
        $this->pinUrl = '';
        $this->pinEntry = '';

        if (!$pinned) {
            return HttpResult::failed(HttpResult::ERROR_PIN_FAILED);
        }

        if (is_wp_error($response)) {
            return HttpResult::failed(HttpResult::ERROR_CONNECTION);
        }

        return HttpResult::response((int)wp_remote_retrieve_response_code($response), (string)wp_remote_retrieve_body($response));
    }

    /**
     * Action http_api_curl: connect to the checked address only.
     *
     * @param \CurlHandle $handle
     */
    public function pinAddress($handle, $args, $url): void {
        unset($args);

        if ($this->pinEntry === '') {
            return;
        }

        // phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_setopt -- No WordPress API for CURLOPT_RESOLVE; the handle comes from the WordPress HTTP API.
        $this->pinApplied = $url === $this->pinUrl && curl_setopt($handle, CURLOPT_RESOLVE, [$this->pinEntry]);

        // Not pinned (other URL while our request is open, or the option was
        // refused): an empty URL makes cURL fail before it connects, so the
        // signed request never leaves unpinned.
        if (!$this->pinApplied) {
            curl_setopt($handle, CURLOPT_URL, '');
        }
        // phpcs:enable WordPress.WP.AlternativeFunctions.curl_curl_setopt
    }
}
