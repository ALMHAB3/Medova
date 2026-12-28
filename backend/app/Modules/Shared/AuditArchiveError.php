<?php

namespace App\Modules\Shared;

use RuntimeException;

/** Why a copy of the audit cannot be made or trusted. The message names files and numbers only, so it may be logged. */
final class AuditArchiveError extends RuntimeException {}
