<?php

namespace Tests\Support;

use App\Libraries\Mail\ImapTransport;
use LogicException;

/**
 * A pretend IMAP server for tests. The script is a list of
 * [regex the client's next command line must match, what the server answers].
 * Everything the client sends is kept in $sent for assertions.
 */
final class ScriptedImapTransport implements ImapTransport
{
    /**
     * @var list<string> each complete line (or literal-plus-line) the client wrote
     */
    public array $sent = [];

    public bool $tls    = false;
    public bool $closed = false;
    private string $out;
    private string $pending = '';

    /**
     * @param list<array{0: string, 1: string}> $script
     */
    public function __construct(private array $script, string $greeting = "* OK IMAP4rev1 ready\r\n")
    {
        $this->out = $greeting;
    }

    public function readLine(): ?string
    {
        if ($this->out === '') {
            return null;
        }
        $nl        = strpos($this->out, "\n");
        $len       = $nl === false ? strlen($this->out) : $nl + 1;
        $line      = substr($this->out, 0, $len);
        $this->out = (string) substr($this->out, $len);

        return $line;
    }

    public function read(int $length): ?string
    {
        if (strlen($this->out) < $length) {
            return null;
        }
        $bytes     = substr($this->out, 0, $length);
        $this->out = (string) substr($this->out, $length);

        return $bytes;
    }

    public function write(string $data): void
    {
        $this->pending .= $data;
        if (! str_ends_with($this->pending, "\r\n")) {
            return;
        }
        $line          = $this->pending;
        $this->pending = '';
        $this->sent[]  = $line;
        $next          = array_shift($this->script);
        if ($next === null) {
            throw new LogicException('Unscripted command: ' . $line);
        }
        if (! preg_match($next[0], $line)) {
            throw new LogicException('Expected ' . $next[0] . ', got: ' . $line);
        }
        $this->out .= $next[1];
    }

    public function startTls(): bool
    {
        return $this->tls = true;
    }

    public function close(): void
    {
        $this->closed = true;
    }

    public function finished(): bool
    {
        return $this->script === [];
    }
}
