<?php

declare(strict_types=1);

namespace App\Libraries\Mail;

use Throwable;

/**
 * The few IMAP4rev1 (RFC 3501) commands mailbox intake needs: log in, open a
 * folder, list unseen messages, fetch one whole, mark it seen.
 *
 * Everything that comes back from the server is size-capped, and every
 * failure is an ImapException whose message never contains the password.
 */
final class ImapClient
{
    /**
     * The largest message fetched; anything bigger is reported, not downloaded.
     */
    public const MAX_MESSAGE_BYTES = 25 * 1024 * 1024;

    private const MAX_LINE_BYTES = 1024 * 1024;

    private int $tag = 0;

    /**
     * @var list<string> upper-case capabilities from the last CAPABILITY
     */
    private array $capabilities = [];

    public function __construct(private ImapTransport $transport)
    {
    }

    /**
     * Connect and read the greeting (and upgrade with STARTTLS when asked).
     * Plain, unencrypted connections are refused unless the server is on this
     * machine: the password would otherwise cross the network in clear text.
     */
    public static function connect(string $host, int $port, string $encryption, int $timeout = 20): self
    {
        if (! in_array($encryption, ['ssl', 'starttls', 'none'], true)) {
            throw new ImapException('Unknown encryption "' . $encryption . '".');
        }
        if ($encryption === 'none' && ! self::isLoopback($host)) {
            throw new ImapException('An unencrypted connection is only allowed to a server on this machine (localhost). Use SSL/TLS or STARTTLS.');
        }
        $client = new self(SocketTransport::open($host, $port, $encryption, $timeout));
        $client->greeting();
        if ($encryption === 'starttls') {
            $client->startTls();
        }

        return $client;
    }

    public static function isLoopback(string $host): bool
    {
        $host = strtolower(trim($host, '[]'));

        // An address, not a name that merely starts like one (127.0.0.1.example.com).
        return $host === 'localhost' || $host === '::1'
                                     || (preg_match('/^127\.\d{1,3}\.\d{1,3}\.\d{1,3}$/', $host) === 1 && filter_var($host, FILTER_VALIDATE_IP) !== false);
    }

    public function greeting(): void
    {
        $line = $this->readResponseLine();
        if (! preg_match('/^\* (OK|PREAUTH)\b/i', $line['text'])) {
            throw new ImapException('Unexpected greeting from the mail server: ' . self::clip($line['text']));
        }
    }

    public function startTls(): void
    {
        $this->command('STARTTLS');
        if (! $this->transport->startTls()) {
            throw new ImapException('The STARTTLS handshake failed — check the server\'s TLS certificate.');
        }
        $this->capabilities = []; // must be asked again after the upgrade
    }

    /**
     * @return list<string>
     */
    public function capabilities(): array
    {
        if (! $this->capabilities) {
            foreach ($this->command('CAPABILITY') as $r) {
                if (preg_match('/^\* CAPABILITY (.*)$/i', $r['text'], $m)) {
                    $this->capabilities = array_values(array_filter(explode(' ', strtoupper(trim($m[1])))));
                }
            }
        }

        return $this->capabilities;
    }

    public function login(string $username, string $password): void
    {
        if (in_array('LOGINDISABLED', $this->capabilities(), true)) {
            throw new ImapException('The server refuses to log in over this connection. Use SSL/TLS or STARTTLS.');
        }

        try {
            $this->command('LOGIN', $username, $password);
        } catch (ImapException $e) {
            // The server's own text, never the command: that holds the password.
            throw new ImapException('Sign-in to the mailbox was refused: ' . $e->getMessage());
        }
        $this->capabilities = [];
    }

    /**
     * Open a folder for reading and writing; returns its message count.
     */
    public function select(string $folder): int
    {
        $exists = 0;

        foreach ($this->command('SELECT', self::folderName($folder)) as $r) {
            if (preg_match('/^\* (\d+) EXISTS/i', $r['text'], $m)) {
                $exists = (int) $m[1];
            }
        }

        return $exists;
    }

    /**
     * @return list<int> the UIDs of unseen messages, oldest first
     */
    public function searchUnseen(): array
    {
        $uids = [];

        foreach ($this->command('UID SEARCH UNSEEN') as $r) {
            if (preg_match('/^\* SEARCH((?: \d+)*)\s*$/i', $r['text'], $m)) {
                foreach (preg_split('/\s+/', trim($m[1])) ?: [] as $n) {
                    if ($n !== '') {
                        $uids[] = (int) $n;
                    }
                }
            }
        }
        sort($uids);

        return array_values(array_unique($uids));
    }

    /**
     * @param list<int> $uids
     *
     * @return array<int, int> uid => size in bytes
     */
    public function sizes(array $uids): array
    {
        if (! $uids) {
            return [];
        }
        $out = [];

        foreach ($this->command('UID FETCH ' . implode(',', array_map('intval', $uids)) . ' (RFC822.SIZE)') as $r) {
            if (preg_match('/^\* \d+ FETCH \((.*)\)\s*$/i', $r['text'], $m)
                && preg_match('/\bUID (\d+)/i', $m[1], $u) && preg_match('/\bRFC822\.SIZE (\d+)/i', $m[1], $s)) {
                $out[(int) $u[1]] = (int) $s[1];
            }
        }

        return $out;
    }

    /**
     * The whole raw message, without setting \Seen (BODY.PEEK).
     */
    public function fetch(int $uid): string
    {
        foreach ($this->command('UID FETCH ' . $uid . ' (BODY.PEEK[])') as $r) {
            if (! preg_match('/^\* \d+ FETCH \(/i', $r['text'])) {
                continue;
            }
            if (preg_match('/\bUID (\d+)/i', $r['text'], $u) && (int) $u[1] !== $uid) {
                continue;
            }
            if ($r['literals']) {
                return $r['literals'][0];
            }
            if (preg_match('/BODY\[\] "((?:[^"\\\\]|\\\\.)*)"/i', $r['text'], $q)) {
                return stripcslashes($q[1]);
            }
        }

        throw new ImapException('The server returned no content for message ' . $uid . '.');
    }

    public function markSeen(int $uid): void
    {
        $this->command('UID STORE ' . $uid . ' +FLAGS.SILENT (\\Seen)');
    }

    public function logout(): void
    {
        try {
            $this->command('LOGOUT');
        } catch (Throwable) {
            // Deliberately broad: closing anyway, and a failed goodbye must not mask the poll's result.
        } finally {
            $this->transport->close();
        }
    }

    // ------------------------------------------------------------ protocol

    /**
     * Send a command and collect its untagged responses. The first argument
     * is sent verbatim (command and atoms); the rest are strings, sent quoted
     * or, when they cannot be quoted, as literals.
     *
     * @return list<array{text: string, literals: list<string>}>
     */
    private function command(string $verb, string ...$args): array
    {
        $tag  = 'A' . str_pad((string) ++$this->tag, 4, '0', STR_PAD_LEFT);
        $line = $tag . ' ' . $verb;

        foreach ($args as $arg) {
            if (self::quotable($arg)) {
                $line .= ' "' . addcslashes($arg, '"\\') . '"';

                continue;
            }
            // A literal: announce its length, wait for the go-ahead, then send it.
            $this->transport->write($line . ' {' . strlen($arg) . "}\r\n");
            $this->awaitContinuation($tag);
            $this->transport->write($arg);
            $line = '';
        }
        $this->transport->write($line . "\r\n");

        $untagged = [];

        while (true) {
            $r = $this->readResponseLine();
            if (str_starts_with($r['text'], $tag . ' ')) {
                if (! preg_match('/^' . $tag . ' OK\b/i', $r['text'])) {
                    throw new ImapException(self::clip(trim(substr($r['text'], strlen($tag) + 1))));
                }

                return $untagged;
            }
            if (str_starts_with($r['text'], '* BYE')) {
                throw new ImapException('The mail server closed the connection: ' . self::clip(substr($r['text'], 5)));
            }
            $untagged[] = $r;
        }
    }

    private function awaitContinuation(string $tag): void
    {
        $r = $this->readResponseLine();
        if (str_starts_with($r['text'], '+')) {
            return;
        }

        throw new ImapException(str_starts_with($r['text'], $tag . ' ') ? self::clip(trim(substr($r['text'], strlen($tag) + 1))) : 'The server did not accept the command.');
    }

    /**
     * One logical response: a line, plus the literal blocks ({n}) it carries.
     * In "text" each literal is replaced by {n} so the line stays parseable.
     *
     * @return array{text: string, literals: list<string>}
     */
    private function readResponseLine(): array
    {
        $text     = '';
        $literals = [];

        while (true) {
            $line = $this->transport->readLine();
            if ($line === null) {
                throw new ImapException('The mail server stopped responding.');
            }
            if (strlen($text) + strlen($line) > self::MAX_LINE_BYTES) {
                throw new ImapException('The mail server sent an over-long response.');
            }
            $line = rtrim($line, "\r\n");
            if (preg_match('/\{(\d+)\}$/', $line, $m)) {
                $size = (int) $m[1];
                if ($size > self::MAX_MESSAGE_BYTES + 65536) {
                    throw new ImapException('The mail server sent a response larger than the ' . (self::MAX_MESSAGE_BYTES >> 20) . ' MB limit.');
                }
                $bytes = $size === 0 ? '' : $this->transport->read($size);
                if ($bytes === null) {
                    throw new ImapException('The mail server stopped responding mid-message.');
                }
                $literals[] = $bytes;
                $text .= $line;

                continue; // the response continues on the next line
            }

            return ['text' => $text . $line, 'literals' => $literals];
        }
    }

    private static function quotable(string $s): bool
    {
        return strlen($s) <= 1024 && ! preg_match('/[\x00\r\n\x80-\xFF]/', $s);
    }

    /**
     * IMAP folder names are modified UTF-7 (RFC 3501 §5.1.3).
     */
    private static function folderName(string $folder): string
    {
        $folder = trim($folder) === '' ? 'INBOX' : trim($folder);
        if (strcasecmp($folder, 'INBOX') === 0) {
            return 'INBOX';
        }

        return preg_match('/[^\x20-\x7E]/', $folder) ? (string) mb_convert_encoding($folder, 'UTF7-IMAP', 'UTF-8') : $folder;
    }

    private static function clip(string $s): string
    {
        $s = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $s));

        return mb_strlen($s) > 200 ? mb_substr($s, 0, 200) . '…' : $s;
    }
}
