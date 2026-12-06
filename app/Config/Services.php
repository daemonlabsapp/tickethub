<?php

namespace Config;

use App\Libraries\GraphMail;
use App\Libraries\GraphToken;
use App\Libraries\ImapMail;
use App\Libraries\Mailer;
use CodeIgniter\Config\BaseService;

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
    /**
     * Outgoing notification email (SMTP or Microsoft Graph).
     */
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
}
