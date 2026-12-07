<?php

declare(strict_types=1);

namespace App\Libraries\Http;

use CodeIgniter\HTTP\Exceptions\HTTPException;

/**
 * A request PinnedCurlRequest would not send: the address failed the
 * outbound check. An HTTPException, so callers that already handle a failed
 * request (an unreachable host, say) handle this one too.
 */
final class OutboundRefused extends HTTPException
{
    public static function because(string $reason): self
    {
        return new self('Outbound request refused: ' . $reason);
    }
}
