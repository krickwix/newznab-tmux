<?php

declare(strict_types=1);

/*
 * Single sign-on from media-portal (portal.krickwix.fr).
 *
 * The portal fronts NNTmux with Traefik forwardAuth and, after a passkey
 * login, adds an HMAC-signed X-Portal-Assertion header for app "nntmux".
 * When the signature, app id and expiry check out and the portal user is
 * mapped below, the request is logged in as that NNTmux user.
 *
 * Disabled unless both the key and at least one user mapping are set.
 */
return [
    // base64url (no padding) key, at least 32 bytes; the same value as the
    // portal's /assertion-keys/nntmux file.
    'key' => env('PORTAL_ASSERTION_KEY', ''),

    // The app id the assertion must name.
    'app' => env('PORTAL_ASSERTION_APP', 'nntmux'),

    // Comma-separated "<portal user id>:<nntmux username>" pairs.
    'users' => env('PORTAL_SSO_USERS', ''),

    // Clock skew tolerated on iat/exp, in seconds.
    'leeway' => (int) env('PORTAL_ASSERTION_LEEWAY', 30),
];
