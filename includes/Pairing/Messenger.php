<?php

namespace RRZE\MsmNetwork\Pairing;

use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Network\HttpClient;
use RRZE\MsmNetwork\Network\HttpResult;
use RRZE\MsmNetwork\Network\NetworkUrl;
use RRZE\MsmNetwork\Security\KeyStore;
use RRZE\MsmNetwork\Security\RequestSignature;

defined('ABSPATH') || exit;

// base64 encodes keys and signatures for JSON; nothing is obfuscated (the
// function is flagged because it can be misused so).
// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

/** Sends signed JSON requests to partners through the HttpClient. */
final class Messenger {
    public const ERROR_NO_KEY = 'no_key';

    private KeyStore $keys;
    private HttpClient $http;
    private string $ownUrl;

    public function __construct(KeyStore $keys, HttpClient $http, string $ownUrl) {
        $this->keys = $keys;
        $this->http = $http;
        $this->ownUrl = $ownUrl;
    }

    /**
     * @param array|null $payload     JSON body; null for GET.
     * @param bool       $previousKey Sign with the previous key: the partner
     *                                has not confirmed the new one yet
     *                                (PartnerStore "key_pending").
     */
    public function sendSigned(string $method, string $partnerUrl, string $route, ?array $payload, bool $previousKey = false): HttpResult {
        $body = $payload === null ? '' : (string)wp_json_encode($payload);
        $headers = RequestSignature::createHeaders($this->keys, $method, $route, $body, $this->ownUrl, $partnerUrl, time(), $previousKey);

        return $this->send($method, $partnerUrl, $route, $headers, $body, $payload !== null);
    }

    /**
     * Key change: request signed with the previous key, the body carries the
     * new key and a proof signed with it (Protocol::keyProof()).
     */
    public function sendKey(string $partnerUrl): HttpResult {
        $timestamp = (string)time();
        $headers = [];
        $body = '';
        $newKey = $this->keys->getPublicKey();
        $nonce = bin2hex(random_bytes(16));
        $proof = $this->keys->sign(Protocol::keyProof($this->ownUrl, $partnerUrl, $newKey, $timestamp, $nonce));

        if ($proof === '' || !$this->keys->hasPrevious()) {
            return HttpResult::failed(self::ERROR_NO_KEY);
        }

        $body = (string)wp_json_encode([
            'protocol' => Config::PROTOCOL_VERSION,
            'public_key' => base64_encode($newKey),
            'proof' => base64_encode($proof),
        ]);
        $headers = RequestSignature::createHeadersWith($this->keys, 'POST', Protocol::ROUTE_KEY, $body, $this->ownUrl, $partnerUrl, $timestamp, $nonce, true);

        return $this->send('POST', $partnerUrl, Protocol::ROUTE_KEY, $headers, $body, true);
    }

    private function send(string $method, string $partnerUrl, string $route, array $headers, string $body, bool $json): HttpResult {
        if ($headers === []) {
            return HttpResult::failed(self::ERROR_NO_KEY);
        }

        $headers['Accept'] = 'application/json';

        if ($json) {
            $headers['Content-Type'] = 'application/json';
        }

        return $this->http->request($method, NetworkUrl::endpoint($partnerUrl, $route), $headers, $body);
    }

    /** Unsigned GET, for the back-check (identity through TLS of the host). */
    public function fetch(string $partnerUrl, string $route): HttpResult {
        return $this->http->request('GET', NetworkUrl::endpoint($partnerUrl, $route), ['Accept' => 'application/json']);
    }
}
