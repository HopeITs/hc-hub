<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Policies;

use RuntimeException;

/** A policy file this server has no way to read (a PDF). */
final class PolicyFileUnavailable extends RuntimeException {}
