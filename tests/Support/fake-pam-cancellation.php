<?php

declare(strict_types=1);

// The PAM runtime's request cancellation (PAM 2.2.30 and later), for tests run on plain PHP.

namespace Pam\Http;

if (!class_exists(RequestCancelled::class, false)) {
    class RequestCancelled extends \RuntimeException
    {
    }
}
