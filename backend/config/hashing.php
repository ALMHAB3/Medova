<?php

// Argon2id with no fallback: PHP without it fails here, instead of using bcrypt, which ignores what follows byte 72.
return ['driver' => 'argon2id'];
