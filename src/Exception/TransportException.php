<?php

declare(strict_types=1);

namespace Pam\Telegram\Exception;

/** The Bot API could not be reached or answered with something that is not a Bot API response. */
final class TransportException extends \RuntimeException
{
}
