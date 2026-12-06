<?php

declare(strict_types=1);

namespace App\Libraries\Mail;

/**
 * A TCP connection for ImapClient. Certificates are always verified.
 */
final class SocketTransport implements ImapTransport
{
    /**
     * @var resource
     */
    private $stream;

    /**
     * @param resource $stream
     */
    private function __construct($stream)
    {
        $this->stream = $stream;
    }

    /**
     * @param string $encryption ssl (implicit TLS, usually port 993), starttls or none
     */
    public static function open(string $host, int $port, string $encryption, int $timeout = 20): self
    {
        $context = stream_context_create(['ssl' => [
            'verify_peer'       => true,
            'verify_peer_name'  => true,
            'peer_name'         => $host,
            'SNI_enabled'       => true,
            'allow_self_signed' => false,
            'crypto_method'     => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ]]);
        $scheme = $encryption === 'ssl' ? 'tls' : 'tcp';
        $target = $scheme . '://' . (str_contains($host, ':') ? '[' . $host . ']' : $host) . ':' . $port;
        $errno  = 0;
        $errstr = '';
        $stream = @stream_socket_client($target, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $context);
        if (! is_resource($stream)) {
            $why = $errstr !== '' ? $errstr : 'connection failed';
            if ($encryption === 'ssl') {
                $why .= ' (if the server is reachable, check its TLS certificate is valid for ' . $host . ')';
            }

            throw new ImapException('Could not connect to ' . $host . ':' . $port . ' — ' . $why . '.');
        }
        stream_set_timeout($stream, $timeout);

        return new self($stream);
    }

    public function readLine(): ?string
    {
        $line = fgets($this->stream, 65536);

        return $line === false ? null : $line;
    }

    public function read(int $length): ?string
    {
        $out = '';

        while (strlen($out) < $length) {
            $chunk = fread($this->stream, min(65536, $length - strlen($out)));
            if ($chunk === false || $chunk === '') {
                if (feof($this->stream) || stream_get_meta_data($this->stream)['timed_out']) {
                    return null;
                }

                continue;
            }
            $out .= $chunk;
        }

        return $out;
    }

    public function write(string $data): void
    {
        $len = strlen($data);

        for ($written = 0; $written < $len; $written += $n) {
            $n = fwrite($this->stream, substr($data, $written));
            if ($n === false || $n === 0) {
                throw new ImapException('The mail server closed the connection.');
            }
        }
    }

    public function startTls(): bool
    {
        return (bool) @stream_socket_enable_crypto($this->stream, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);
    }

    public function close(): void
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
    }
}
