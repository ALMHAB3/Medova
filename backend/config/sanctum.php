<?php

return [
    'routes' => false, // No CSRF cookie route.
    'stateful' => [],
    'guard' => [], // Never fall back to a session.
    'expiration' => null, // Each token carries its own expiry.
];
