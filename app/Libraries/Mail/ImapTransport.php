<?php

declare(strict_types=1);

namespace App\Libraries\Mail;

/**
 * The byte stream an ImapClient talks over: a socket in production, a script in tests.
 */
interface ImapTransport
{
    /**
     * One line including its line ending, or null at end of stream / timeout.
     */
    public function readLine(): ?string;

    /**
     * Exactly $length bytes, or null if the stream ends first.
     */
    public function read(int $length): ?string;

    public function write(string $data): void;

    /**
     * Switch the open connection to TLS (STARTTLS); false if the handshake failed.
     */
    public function startTls(): bool;

    public function close(): void;
}
