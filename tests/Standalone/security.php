<?php
/**
 * Regression for the building blocks of stage 1 (workbook 1.3):
 * - KeyStore: key pair only with a usable AUTH_KEY, secret key stored
 *   encrypted, unreadable after a change of AUTH_KEY, not replaced while
 *   readable;
 * - RequestSignature: a changed method, route, body, sender, receiver or
 *   key fails; old timestamps and replayed nonces are refused;
 * - ClientAddress: the forwarded header only from trusted proxies, read
 *   from the right; invalid hops fail closed;
 * - NetworkUrl: HTTPS only, normalised identity;
 * - HttpClient: every resolved address must be allowed, the connection is
 *   pinned to the checked address.
 * Run: php tests/Standalone/security.php
 */
declare(strict_types=1);

namespace {
    require dirname(__DIR__) . '/Support/bootstrap.php';
    require dirname(__DIR__) . '/Support/msm-doubles.php';

    use RRZE\MsmNetwork\Network\AddressRangeList;
    use RRZE\MsmNetwork\Network\ClientAddress;
    use RRZE\MsmNetwork\Network\ConnectionPolicy;
    use RRZE\MsmNetwork\Network\HttpClient;
    use RRZE\MsmNetwork\Network\HttpResult;
    use RRZE\MsmNetwork\Network\IncomingRequest;
    use RRZE\MsmNetwork\Network\NetworkUrl;
    use RRZE\MsmNetwork\Network\Transport;
    use RRZE\MsmNetwork\Security\KeyStore;
    use RRZE\MsmNetwork\Security\NonceStore;
    use RRZE\MsmNetwork\Security\RequestSignature;
    use RRZE\MsmNetwork\Settings;
    use RRZE\MsmNetwork\Support\NetworkLock;
    use RRZE\MultisiteManager\Extension\Api;

    final class RecordingTransport implements Transport {
        public array $dns = [];
        public string $pinned = '';
        public int $sent = 0;

        public function resolve(string $host): array {
            return $this->dns[$host] ?? [];
        }

        public function send(string $method, string $url, array $headers, string $body, string $pinnedAddress): HttpResult {
            $this->pinned = $pinnedAddress;
            $this->sent++;

            return HttpResult::response(200, '{"protocol":1}');
        }
    }

    function signedRequest(KeyStore $keys, string $method, string $route, string $body, string $sender, string $receiver, int $time): IncomingRequest {
        return new IncomingRequest($method, $route, RequestSignature::createHeaders($keys, $method, $route, $body, $sender, $receiver, $time), $body, '192.0.2.10');
    }

    function withHeader(IncomingRequest $request, string $name, string $value): IncomingRequest {
        $headers = [
            RequestSignature::HEADER_SENDER => $request->getHeader(RequestSignature::HEADER_SENDER),
            RequestSignature::HEADER_TIMESTAMP => $request->getHeader(RequestSignature::HEADER_TIMESTAMP),
            RequestSignature::HEADER_NONCE => $request->getHeader(RequestSignature::HEADER_NONCE),
            RequestSignature::HEADER_SIGNATURE => $request->getHeader(RequestSignature::HEADER_SIGNATURE),
        ];
        $headers[$name] = $value;

        return new IncomingRequest($request->getMethod(), $request->getRoute(), $headers, $request->getBody(), $request->getClientAddress());
    }

    $authKey = str_repeat('k', 64);

    // KeyStore.
    check((new KeyStore(''))->getStatus() === KeyStore::STATUS_NO_AUTH_KEY, 'empty AUTH_KEY: no key');
    check((new KeyStore('put your unique phrase here'))->getStatus() === KeyStore::STATUS_NO_AUTH_KEY, 'placeholder AUTH_KEY: no key');
    check((new KeyStore('short'))->generate() === false, 'short AUTH_KEY: no key generated');
    check(!isset($GLOBALS['site_options'][KeyStore::OPTION_NAME]), 'nothing stored without a usable AUTH_KEY');

    $keys = new KeyStore($authKey);
    check($keys->getStatus() === KeyStore::STATUS_MISSING && $keys->sign('x') === '', 'no key before generate');
    check($keys->generate() === true && $keys->isReady(), 'key generated');
    check(strlen($keys->getPublicKey()) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES, 'public key has 32 bytes');
    check(preg_match('/^([0-9a-f]{4} ){7}[0-9a-f]{4}$/', $keys->getFingerprint()) === 1, 'fingerprint: 8 groups of 4 hex digits');
    check(sodium_crypto_sign_verify_detached($keys->sign('message'), 'message', $keys->getPublicKey()), 'signature verifies with the public key');
    check($keys->generate() === false, 'readable key is not replaced');

    $stored = $GLOBALS['site_options'][KeyStore::OPTION_NAME];
    $publicKey = $keys->getPublicKey();
    check(is_array($stored) && count($stored) === 4 && !str_contains(serialize($stored), 'k' . 'kkkkkkk'), 'stored value: version, keys, time; no AUTH_KEY');
    check(base64_decode($stored['public_key']) === $publicKey && strlen(base64_decode($stored['secret_key'])) === SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SIGN_SECRETKEYBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES, 'secret key stored encrypted (nonce, ciphertext, MAC)');

    $other = new KeyStore(str_repeat('z', 64));
    check($other->getStatus() === KeyStore::STATUS_UNREADABLE && $other->sign('x') === '' && $other->getPublicKey() === '', 'changed AUTH_KEY: unreadable, cannot sign');
    $tampered = $stored;
    $tampered['public_key'] = base64_encode(random_bytes(32));
    $GLOBALS['site_options'][KeyStore::OPTION_NAME] = $tampered;
    check((new KeyStore($authKey))->getStatus() === KeyStore::STATUS_UNREADABLE, 'public key not matching the secret key: unreadable');
    check($other->generate() === true && $other->isReady() && $other->getPublicKey() !== $publicKey, 'unreadable key can be replaced by a new one');
    $GLOBALS['site_options'][KeyStore::OPTION_NAME] = $stored;

    // generate() under the network lock: a second request that saw "missing"
    // before the first one stored its key pair does not replace it.
    $saved = $GLOBALS['site_options'][KeyStore::OPTION_NAME];
    unset($GLOBALS['site_options'][KeyStore::OPTION_NAME]);
    $lockApi = new Api();
    $first = new KeyStore($authKey);
    $second = new KeyStore($authKey);
    $first->useLock(new NetworkLock($lockApi));
    $second->useLock(new NetworkLock($lockApi));
    check($first->getStatus() === KeyStore::STATUS_MISSING && $second->getStatus() === KeyStore::STATUS_MISSING, 'two requests see no key');
    check($second->generate() === true, 'second request creates the key pair');
    $created = $GLOBALS['site_options'][KeyStore::OPTION_NAME];
    check($first->generate() === false && $GLOBALS['site_options'][KeyStore::OPTION_NAME] === $created && $first->getPublicKey() === $second->getPublicKey(), 'first request reads again under the lock, keeps the key pair of the second');
    check($lockApi->locks === [], 'lock released after generate()');
    unset($GLOBALS['site_options'][KeyStore::OPTION_NAME]);
    $lockApi->locks['msm_network_keypair'] = 'held';
    check($first->generate() === false && !isset($GLOBALS['site_options'][KeyStore::OPTION_NAME]), 'lock held elsewhere: no key generated, nothing stored');
    $GLOBALS['site_options'][KeyStore::OPTION_NAME] = $saved;

    // RequestSignature.
    $nonces = new NonceStore(new NetworkLock(new Api()));
    $now = time();
    $body = '{"a":1}';
    $route = '/rrze-msm-network/v1/pair';
    $sender = 'https://a.example.org';
    $receiver = 'https://b.example.org';
    $request = signedRequest($keys, 'POST', $route, $body, $sender, $receiver, $now);

    check(RequestSignature::verify($request, $publicKey, $receiver, $now, $nonces) === RequestSignature::RESULT_OK, 'valid signed request accepted');
    check(RequestSignature::verify($request, $publicKey, $receiver, $now, $nonces) === RequestSignature::RESULT_REPLAYED, 'same request again: replay refused');

    $request = signedRequest($keys, 'POST', $route, $body, $sender, $receiver, $now);
    check(RequestSignature::verify(new IncomingRequest('POST', $route, [
        RequestSignature::HEADER_SENDER => $sender,
        RequestSignature::HEADER_TIMESTAMP => $request->getHeader(RequestSignature::HEADER_TIMESTAMP),
        RequestSignature::HEADER_NONCE => $request->getHeader(RequestSignature::HEADER_NONCE),
        RequestSignature::HEADER_SIGNATURE => $request->getHeader(RequestSignature::HEADER_SIGNATURE),
    ], '{"a":2}', ''), $publicKey, $receiver, $now, $nonces) === RequestSignature::RESULT_INVALID, 'changed body refused');
    check(RequestSignature::verify(new IncomingRequest('POST', '/rrze-msm-network/v1/pair/status', [
        RequestSignature::HEADER_SENDER => $sender,
        RequestSignature::HEADER_TIMESTAMP => $request->getHeader(RequestSignature::HEADER_TIMESTAMP),
        RequestSignature::HEADER_NONCE => $request->getHeader(RequestSignature::HEADER_NONCE),
        RequestSignature::HEADER_SIGNATURE => $request->getHeader(RequestSignature::HEADER_SIGNATURE),
    ], $body, ''), $publicKey, $receiver, $now, $nonces) === RequestSignature::RESULT_INVALID, 'changed route refused');
    check(RequestSignature::verify(new IncomingRequest('PUT', $route, [
        RequestSignature::HEADER_SENDER => $sender,
        RequestSignature::HEADER_TIMESTAMP => $request->getHeader(RequestSignature::HEADER_TIMESTAMP),
        RequestSignature::HEADER_NONCE => $request->getHeader(RequestSignature::HEADER_NONCE),
        RequestSignature::HEADER_SIGNATURE => $request->getHeader(RequestSignature::HEADER_SIGNATURE),
    ], $body, ''), $publicKey, $receiver, $now, $nonces) === RequestSignature::RESULT_INVALID, 'changed method refused');
    check(RequestSignature::verify(withHeader($request, RequestSignature::HEADER_SENDER, 'https://c.example.org'), $publicKey, $receiver, $now, $nonces) === RequestSignature::RESULT_INVALID, 'changed sender refused');
    check(RequestSignature::verify(withHeader($request, RequestSignature::HEADER_TIMESTAMP, (string)($now + 1)), $publicKey, $receiver, $now, $nonces) === RequestSignature::RESULT_INVALID, 'changed timestamp refused');
    check(RequestSignature::verify(withHeader($request, RequestSignature::HEADER_NONCE, str_repeat('0', 32)), $publicKey, $receiver, $now, $nonces) === RequestSignature::RESULT_INVALID, 'changed nonce refused');
    check(RequestSignature::verify($request, $publicKey, 'https://c.example.org', $now, $nonces) === RequestSignature::RESULT_INVALID, 'request for another receiver refused (no passing on)');
    check(RequestSignature::verify($request, $other->getPublicKey(), $receiver, $now, $nonces) === RequestSignature::RESULT_INVALID, 'other key refused');
    check(RequestSignature::verify($request, $publicKey, $receiver, $now + 301, $nonces) === RequestSignature::RESULT_EXPIRED, 'timestamp older than 5 minutes refused');
    check(RequestSignature::verify($request, $publicKey, $receiver, $now - 301, $nonces) === RequestSignature::RESULT_EXPIRED, 'timestamp more than 5 minutes ahead refused');
    check(RequestSignature::verify(withHeader($request, RequestSignature::HEADER_SIGNATURE, 'abc'), $publicKey, $receiver, $now, $nonces) === RequestSignature::RESULT_MALFORMED, 'malformed signature refused');
    check(RequestSignature::verify(withHeader($request, RequestSignature::HEADER_NONCE, ''), $publicKey, $receiver, $now, $nonces) === RequestSignature::RESULT_MALFORMED, 'missing nonce refused');
    check(RequestSignature::verify($request, $publicKey, $receiver, $now, $nonces) === RequestSignature::RESULT_OK, 'refused attempts did not use up the nonce');
    check(RequestSignature::createHeaders(new KeyStore(''), 'GET', $route, '', $sender, $receiver, $now) === [], 'no headers without a key');

    $locked = new Api();
    $locked->locks['msm_network_nonces'] = 'held';
    $request = signedRequest($keys, 'GET', $route, '', $sender, $receiver, $now);
    check(RequestSignature::verify($request, $publicKey, $receiver, $now, new NonceStore(new NetworkLock($locked))) === RequestSignature::RESULT_BUSY, 'nonce store busy: refused (fail closed)');

    // ClientAddress.
    $proxies = AddressRangeList::toRanges(AddressRangeList::parse("10.0.0.0/8\n2001:db8:ffff::/48")['entries']);
    check(ClientAddress::determine('192.0.2.10', '198.51.100.7', []) === '192.0.2.10', 'without trusted proxies the header is ignored');
    check(ClientAddress::determine('192.0.2.10', '198.51.100.7', $proxies) === '192.0.2.10', 'header from an untrusted address ignored');
    check(ClientAddress::determine('10.0.0.1', '198.51.100.7', $proxies) === '198.51.100.7', 'trusted proxy: sender from the header');
    check(ClientAddress::determine('10.0.0.1', '203.0.113.66, 198.51.100.7, 10.0.0.2', $proxies) === '198.51.100.7', 'read from the right: a forged first entry is ignored');
    check(ClientAddress::determine('10.0.0.1', '10.0.0.3, 10.0.0.2', $proxies) === '10.0.0.3', 'only proxies in the chain: leftmost');
    check(ClientAddress::determine('10.0.0.1', '', $proxies) === '10.0.0.1', 'trusted proxy without header: the proxy itself');
    check(ClientAddress::determine('10.0.0.1', 'unknown, 10.0.0.2', $proxies) === '', 'invalid hop: no address (fail closed)');
    check(ClientAddress::determine('10.0.0.1', '198.51.100.7:4711', $proxies) === '198.51.100.7', 'IPv4 with port');
    check(ClientAddress::determine('2001:db8:ffff::1', '[2001:db8::7]:443', $proxies) === '2001:db8::7', 'IPv6 in brackets with port');
    check(ClientAddress::determine('not an ip', '198.51.100.7', $proxies) === '', 'invalid REMOTE_ADDR: no address');
    check(ClientAddress::determine('10.0.0.1', implode(',', array_fill(0, 21, '10.0.0.2')), $proxies) === '', 'too many hops: no address');

    // NetworkUrl.
    check(NetworkUrl::normalize('https://WWW.Example.org/') === 'https://www.example.org', 'host lower case, no trailing slash');
    check(NetworkUrl::normalize('https://www.example.org:443/net/') === 'https://www.example.org/net', 'default port dropped, path kept');
    check(NetworkUrl::normalize('https://www.example.org:8443') === 'https://www.example.org:8443', 'other port kept');
    check(NetworkUrl::normalize('http://www.example.org') === '', 'HTTP refused');
    check(NetworkUrl::normalize('https://user:pw@www.example.org') === '', 'user in URL refused');
    check(NetworkUrl::normalize('https://www.example.org/?x=1') === '', 'query refused');
    check(NetworkUrl::normalize('https://www.example.org/a b') === '', 'space refused');
    check(NetworkUrl::normalize('https://localhost') === '', 'host without domain refused');
    check(NetworkUrl::normalize('javascript:alert(1)') === '', 'other scheme refused');
    check(NetworkUrl::endpoint('https://www.example.org/net', '/rrze-msm-network/v1/ping') === 'https://www.example.org/net/?rest_route=/rrze-msm-network/v1/ping', 'endpoint with rest_route');

    // HttpClient.
    $settings = new Settings();
    $policy = new ConnectionPolicy($settings);
    $transport = new RecordingTransport();
    $client = new HttpClient($policy, $transport);
    check($client->request('GET', 'https://b.example.org/?rest_route=/x')->getError() === HttpResult::ERROR_DISABLED, 'network function off: no request');

    $settings->update(true, AddressRangeList::parse('192.0.2.0/24')['entries'], []);
    $policy = new ConnectionPolicy(new Settings());
    $client = new HttpClient($policy, $transport);
    $transport->dns['b.example.org'] = ['192.0.2.20'];
    $transport->dns['mixed.example.org'] = ['192.0.2.30', '203.0.113.9'];
    $transport->dns['outside.example.org'] = ['203.0.113.9'];
    $transport->dns['dual.example.org'] = ['203.0.113.9', '192.0.2.31', '2001:db8:ffff::1'];
    check($client->request('GET', 'https://b.example.org/?rest_route=/x')->getStatus() === 200 && $transport->pinned === '192.0.2.20', 'allowed host: request pinned to the checked address');
    check($client->request('GET', 'https://mixed.example.org/?rest_route=/x')->getError() === HttpResult::ERROR_ADDRESS_NOT_ALLOWED, 'one resolved address outside the ranges: refused');
    check($client->request('GET', 'https://outside.example.org/?rest_route=/x')->getError() === HttpResult::ERROR_ADDRESS_NOT_ALLOWED, 'host outside the ranges refused');
    check($client->request('GET', 'https://mixed.example.org/?rest_route=/x')->getErrorDetail() === HttpResult::ERROR_ADDRESS_NOT_ALLOWED . '@203.0.113.9', 'refused address named in the error detail');
    check($client->request('GET', 'https://dual.example.org/?rest_route=/x')->getErrorDetail() === HttpResult::ERROR_ADDRESS_NOT_ALLOWED . '@203.0.113.9,2001:db8:ffff::1', 'all refused addresses (IPv4 and IPv6) named, allowed ones not');
    check($client->request('GET', 'https://unknown.example.org/?rest_route=/x')->getError() === HttpResult::ERROR_DNS, 'unresolvable host refused');
    check($client->request('GET', 'https://unknown.example.org/?rest_route=/x')->getErrorDetail() === HttpResult::ERROR_DNS, 'other errors: detail is the error code');
    check($client->request('GET', 'http://b.example.org/?rest_route=/x')->getError() === HttpResult::ERROR_INVALID_URL, 'HTTP URL refused');
    check($client->request('GET', 'https://203.0.113.9/?rest_route=/x')->getError() === HttpResult::ERROR_ADDRESS_NOT_ALLOWED, 'IP literal outside the ranges refused');
    check($transport->sent === 1, 'only the allowed request reached the transport');

    finish('security');
}
