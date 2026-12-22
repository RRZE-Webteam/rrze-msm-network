<?php

namespace RRZE\MsmNetwork\Network;

defined('ABSPATH') || exit;

/**
 * Every outgoing request to another multisite goes through here. The host
 * is resolved before each request; every address it resolves to must be in
 * the allowed ranges (ConnectionPolicy), and the connection is pinned to the
 * checked address, so a changed DNS answer cannot redirect it (workbook 1.3).
 */
final class HttpClient {
    private ConnectionPolicy $policy;
    private Transport $transport;

    public function __construct(ConnectionPolicy $policy, Transport $transport) {
        $this->policy = $policy;
        $this->transport = $transport;
    }

    /** @param array<string, string> $headers */
    public function request(string $method, string $url, array $headers = [], string $body = ''): HttpResult {
        $host = NetworkUrl::getHost($url);
        $addresses = [];
        $refused = [];
        $address = '';

        if (!$this->policy->canConnect()) {
            return HttpResult::failed(HttpResult::ERROR_DISABLED);
        }

        if ($host === '' || !str_starts_with(strtolower($url), 'https://')) {
            return HttpResult::failed(HttpResult::ERROR_INVALID_URL);
        }

        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : $this->transport->resolve($host);

        if ($addresses === []) {
            return HttpResult::failed(HttpResult::ERROR_DNS);
        }

        // All addresses, not just the first: a host with one address inside
        // and one outside the ranges is not a host of the network. All
        // refused ones are named, so they can be allowed in one go.
        foreach ($addresses as $address) {
            if (!$this->policy->isAddressAllowed($address)) {
                $refused[] = $address;
            }
        }

        if ($refused !== []) {
            return HttpResult::addressNotAllowed($refused);
        }

        return $this->transport->send($method, $url, $headers, $body, $addresses[0])->withAddress($addresses[0]);
    }
}
