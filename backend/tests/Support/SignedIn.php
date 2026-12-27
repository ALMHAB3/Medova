<?php

namespace Tests\Support;

/** Someone with a session that has passed two-factor, and the institution where they act now, if any. */
final readonly class SignedIn
{
    public function __construct(public string $id, public string $token, public ?string $organization = null) {}

    public function in(?string $organization): self
    {
        return new self($this->id, $this->token, $organization);
    }
}
