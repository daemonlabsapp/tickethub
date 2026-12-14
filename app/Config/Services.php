<?php

namespace Config;

use App\Libraries\GraphMail;
use App\Libraries\GraphToken;
use App\Libraries\Http\PinnedCurlRequest;
use App\Libraries\ImapMail;
use App\Libraries\LockedThrottler;
use App\Libraries\Mailer;
use CodeIgniter\Config\BaseService;
use CodeIgniter\HTTP\CURLRequest;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\URI;

/**
 * Services Configuration file.
 *
 * Services are simply other classes/libraries that the system uses
 * to do its job. This is used by CodeIgniter to allow the core of the
 * framework to be swapped out easily without affecting the usage within
 * the rest of your application.
 *
 * TicketHub's mail libraries are registered here so code can reach them as
 * service('mailer'), service('graphToken'), service('graphMail') and
 * service('imapMail'), and a test can swap one with Services::injectMock().
 * Their methods are static (called through the instance, e.g.
 * service('mailer')->send(...)), and their static test seams —
 * Mailer::$graphSender, GraphToken::$fetcher, ImapMail::$connector — work
 * whichever way the library is reached.
 */
class Services extends BaseService
{
    /** Outgoing notification email (SMTP or Microsoft Graph). */
    /**
     * The throttler with atomic checks (App\Libraries\LockedThrottler).
     */
    public static function throttler(bool $getShared = true): LockedThrottler
    {
        if ($getShared) {
            return static::getSharedInstance('throttler');
        }

        return new LockedThrottler(service('cache'));
    }

    public static function mailer(bool $getShared = true): Mailer
    {
        if ($getShared) {
            return static::getSharedInstance('mailer');
        }

        return new Mailer();
    }

    /**
     * App-only Microsoft Graph access token (Entra client credentials).
     */
    public static function graphToken(bool $getShared = true): GraphToken
    {
        if ($getShared) {
            return static::getSharedInstance('graphToken');
        }

        return new GraphToken();
    }

    /**
     * Microsoft 365 mailbox poller (Graph).
     */
    public static function graphMail(bool $getShared = true): GraphMail
    {
        if ($getShared) {
            return static::getSharedInstance('graphMail');
        }

        return new GraphMail();
    }

    /**
     * IMAP mailbox poller.
     */
    public static function imapMail(bool $getShared = true): ImapMail
    {
        if ($getShared) {
            return static::getSharedInstance('imapMail');
        }

        return new ImapMail();
    }

    /**
     * HTTP client for administrator-configured addresses (OIDC, PDQ
     * Connect): each request is checked and pinned to the approved address,
     * and redirects are not followed. See PinnedCurlRequest.
     *
     * @param array<string, mixed> $options
     */
    public static function outboundcurl(array $options = [], bool $getShared = true): CURLRequest
    {
        if ($getShared) {
            return static::getSharedInstance('outboundcurl', $options);
        }
        $config = config(App::class);

        return new PinnedCurlRequest($config, new URI($options['baseURI'] ?? null), new Response($config), $options);
    }
}
