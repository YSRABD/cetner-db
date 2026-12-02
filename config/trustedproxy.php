<?php

/*
 * The reverse proxies whose X-Forwarded-* headers are believed (D-054). Laravel's TrustProxies middleware, already in
 * the global stack, reads this when nothing else is set.
 *
 * Behind a proxy every request comes from the proxy's address: without this, the login throttles (per address) are
 * shared by everybody and the audit log and the failed-login lines record the proxy instead of the user.
 *
 * TRUSTED_PROXIES: the proxy's addresses or ranges, comma separated (e.g. "172.16.0.0/12"). Unset: no proxy is
 * trusted, and the headers are ignored. "*" (whatever address is calling) is never accepted (D-057, the security
 * guide): one container or service misplaced in front of the port would let any caller choose its address.
 */
return [
    'proxies' => (static function (): ?string {
        $proxies = array_filter(array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', ''))),
            fn (string $proxy) => $proxy !== '' && ! str_contains($proxy, '*'));

        return $proxies === [] ? null : implode(',', $proxies);
    })(),
];
