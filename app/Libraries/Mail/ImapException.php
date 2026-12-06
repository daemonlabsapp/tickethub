<?php

declare(strict_types=1);

namespace App\Libraries\Mail;

use RuntimeException;

/**
 * A connection or protocol failure. Messages are safe to show an administrator: they never contain the password.
 */
final class ImapException extends RuntimeException
{
}
