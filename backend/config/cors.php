<?php

// Whoever loads a page from another origin may not read an answer of this server: the web application of the staff comes from
// the same origin, and the phones have none. Without this file the framework allows every origin.
return [
    'paths' => [],
    'allowed_origins' => [],
];
