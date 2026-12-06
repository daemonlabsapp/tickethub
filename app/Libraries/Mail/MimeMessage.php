<?php

declare(strict_types=1);

namespace App\Libraries\Mail;

use Throwable;

/**
 * A small, dependency-free MIME (RFC 2045–2047, 2231) reader for the email
 * intake paths that receive raw messages (IMAP). It extracts what a ticket
 * needs and nothing more: headers, a plain-text body and file attachments.
 *
 * Every limit is deliberate: the message comes from anyone on the internet.
 * Nesting depth and the number of parts are capped, unknown charsets fall back
 * to a lossy-but-valid conversion, and nothing here throws on malformed input.
 */
final class MimeMessage
{
    public const MAX_DEPTH = 8;
    public const MAX_PARTS = 100;

    /**
     * @var list<array{0: string, 1: string}> [lower-case name, unfolded raw value], in message order
     */
    public array $headers = [];

    /**
     * Plain-text body: text/plain preferred, else text/html converted.
     */
    public string $text = '';

    /**
     * @var list<array{name: string, bytes: string, type: string}> file attachments, in message order
     */
    public array $attachments = [];

    private int $parts = 0;

    public static function parse(string $raw): self
    {
        $m = new self();
        // One line-ending convention for everything below. Mail bodies over
        // IMAP are 7bit/8bit/base64/quoted-printable text; none of them depend
        // on CRLF versus LF.
        $raw              = str_replace("\r\n", "\n", $raw);
        [$headers, $body] = self::splitEntity($raw);
        $m->headers       = $headers;
        $texts            = [];
        $m->walk($headers, $body, 0, false, $texts);
        $m->text = trim(implode("\n\n", array_filter($texts, static fn ($t) => trim($t) !== '')));

        return $m;
    }

    /**
     * The first value of a header, decoded to UTF-8 text, or ''.
     */
    public function header(string $name): string
    {
        $raw = $this->rawHeader($name);

        return $raw === null ? '' : self::decodeWords($raw);
    }

    /**
     * The first raw (undecoded) value of a header, or null.
     */
    public function rawHeader(string $name): ?string
    {
        $name = strtolower($name);

        foreach ($this->headers as [$n, $v]) {
            if ($n === $name) {
                return $v;
            }
        }

        return null;
    }

    /**
     * @return list<string> every raw value of a header, top of the message first
     */
    public function rawHeaders(string $name): array
    {
        $name = strtolower($name);

        return array_values(array_map(static fn ($h) => $h[1], array_filter($this->headers, static fn ($h) => $h[0] === $name)));
    }

    public function subject(): string
    {
        return self::oneLine($this->header('subject'));
    }

    /**
     * @return array{email: string, name: string} the first address in From
     */
    public function from(): array
    {
        return self::parseAddress($this->rawHeader('from') ?? '');
    }

    // ------------------------------------------------------------ addresses

    /**
     * @return array{email: string, name: string}
     */
    public static function parseAddress(string $raw): array
    {
        $raw = self::oneLine($raw);
        if (preg_match('/^(.*?)<\s*([^<>\s]+@[^<>\s]+?)\s*>/', $raw, $m)) {
            $name = trim(self::decodeWords(trim($m[1])));
            if (strlen($name) >= 2 && $name[0] === '"' && str_ends_with($name, '"')) {
                $name = stripcslashes(substr($name, 1, -1));
            }

            return ['email' => strtolower($m[2]), 'name' => self::oneLine($name)];
        }
        if (preg_match('/([^\s<>",;:()]+@[^\s<>",;:()]+)/', $raw, $m)) {
            $name = '';
            if (preg_match('/\(([^()]*)\)/', $raw, $c)) {
                $name = self::oneLine(self::decodeWords($c[1]));
            }

            return ['email' => strtolower(rtrim($m[1], '.')), 'name' => $name];
        }

        return ['email' => '', 'name' => ''];
    }

    // ------------------------------------------------------------ structure

    /**
     * @param list<array{0: string, 1: string}> $headers
     * @param list<string>                      $texts   collected body text, in order
     */
    private function walk(array $headers, string $body, int $depth, bool $inRelated, array &$texts): void
    {
        if (++$this->parts > self::MAX_PARTS) {
            return;
        }
        [$type, $params]         = self::contentType(self::first($headers, 'content-type'));
        [$disposition, $dparams] = self::disposition(self::first($headers, 'content-disposition'));
        $filename                = self::paramValue($dparams, 'filename') ?? self::paramValue($params, 'name') ?? '';
        $filename                = self::oneLine(self::decodeWords($filename));

        if (str_starts_with($type, 'multipart/')) {
            if ($depth >= self::MAX_DEPTH) {
                return; // nested deeper than any real mail client writes
            }
            $boundary = self::paramValue($params, 'boundary') ?? '';
            $children = $boundary === '' ? [] : self::splitMultipart($body, $boundary);
            if ($type === 'multipart/alternative') {
                $this->walkAlternative($children, $depth, $inRelated, $texts);

                return;
            }
            $related = $type === 'multipart/related';

            foreach ($children as $i => [$h, $b]) {
                // In multipart/related only the first part is the document;
                // the rest are its embedded images (logos, signatures).
                $this->walk($h, $b, $depth + 1, $related && $i > 0, $texts);
            }

            return;
        }

        $content = self::decodeBody($body, strtolower(trim(self::first($headers, 'content-transfer-encoding'))));

        if ($type === 'message/rfc822' || $type === 'message/global') {
            // Only the attached message's subject is read, for its file name:
            // parsing it whole would let nested messages recurse without limit.
            [$innerHeaders] = self::splitEntity($content);
            $subject        = self::oneLine(self::decodeWords(self::first($innerHeaders, 'subject')));
            $name           = $filename !== '' ? $filename : (($subject !== '' ? mb_substr($subject, 0, 100) : 'message') . '.eml');
            $this->attach($name, $content, $type);

            return;
        }

        $isText = $type === 'text/plain' || $type === 'text/html';
        // Body text has no file name. A named text part is a file the sender
        // attached (Apple Mail marks those "inline"), unless it is the whole message.
        if ($isText && $disposition !== 'attachment' && ($filename === '' || $depth === 0)) {
            $charset = self::paramValue($params, 'charset') ?? 'us-ascii';
            $text    = self::toUtf8($content, $charset);
            $texts[] = $type === 'text/html' ? self::htmlToText($text) : $text;

            return;
        }

        if ($inRelated && $disposition !== 'attachment') {
            return; // an image the HTML body embeds by cid: not a file the sender attached
        }
        if ($content === '') {
            return;
        }
        $this->attach($filename !== '' ? $filename : self::fallbackName($type), $content, $type);
    }

    /**
     * @param list<array{0: list<array{0: string, 1: string}>, 1: string}> $children
     * @param list<string>                                                 $texts
     */
    private function walkAlternative(array $children, int $depth, bool $inRelated, array &$texts): void
    {
        // Prefer the plain-text rendering; fall back to the richest other one.
        $pick = null;

        foreach ($children as $i => [$h]) {
            [$t] = self::contentType(self::first($h, 'content-type'));
            if ($t === 'text/plain') {
                $pick = $i;

                break;
            }
        }
        if ($pick === null && $children) {
            $pick = array_key_last($children);
        }
        if ($pick !== null) {
            $this->walk($children[$pick][0], $children[$pick][1], $depth + 1, $inRelated, $texts);
        }
    }

    private function attach(string $name, string $bytes, string $type): void
    {
        $this->attachments[] = ['name' => $name, 'bytes' => $bytes, 'type' => $type];
    }

    private static function fallbackName(string $type): string
    {
        $ext = [
            'image/png'        => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp',
            'application/pdf'  => 'pdf', 'text/csv' => 'csv', 'text/calendar' => 'ics',
            'application/json' => 'json', 'application/zip' => 'zip',
        ][$type] ?? 'bin';

        return 'attachment.' . $ext;
    }

    // ------------------------------------------------------------ entities

    /**
     * @return array{0: list<array{0: string, 1: string}>, 1: string}
     */
    private static function splitEntity(string $raw): array
    {
        $pos = strpos($raw, "\n\n");
        if (str_starts_with($raw, "\n")) {
            $head = '';
            $body = (string) substr($raw, 1);
        } elseif ($pos === false) {
            $head = $raw;
            $body = '';
        } else {
            $head = substr($raw, 0, $pos);
            $body = (string) substr($raw, $pos + 2);
        }
        $headers = [];

        foreach (explode("\n", $head) as $line) {
            if ($line === '') {
                continue;
            }
            if (($line[0] === ' ' || $line[0] === "\t") && $headers) {
                $headers[count($headers) - 1][1] .= ' ' . ltrim($line); // unfold

                continue;
            }
            $colon = strpos($line, ':');
            if ($colon === false || $colon === 0) {
                continue; // not a header line (mbox "From " lines and junk)
            }
            $headers[] = [strtolower(trim(substr($line, 0, $colon))), trim(substr($line, $colon + 1))];
        }

        return [$headers, $body];
    }

    /**
     * @return list<array{0: list<array{0: string, 1: string}>, 1: string}>
     */
    private static function splitMultipart(string $body, string $boundary): array
    {
        $delim   = '--' . $boundary;
        $parts   = [];
        $current = null;

        foreach (explode("\n", $body) as $line) {
            $trimmed = rtrim($line, " \t");
            if ($trimmed === $delim . '--') {
                break;
            }
            if ($trimmed === $delim) {
                if ($current !== null) {
                    $parts[] = $current;
                }
                $current = [];
                if (count($parts) >= self::MAX_PARTS) {
                    break;
                }

                continue;
            }
            if ($current !== null) {
                $current[] = $line;
            }
        }
        if ($current !== null) {
            $parts[] = $current; // tolerate a missing closing delimiter
        }

        return array_map(static fn ($lines) => self::splitEntity(implode("\n", $lines)), $parts);
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    private static function first(array $headers, string $name): string
    {
        foreach ($headers as [$n, $v]) {
            if ($n === $name) {
                return $v;
            }
        }

        return '';
    }

    private static function decodeBody(string $body, string $encoding): string
    {
        return match ($encoding) {
            'base64'           => (string) base64_decode(preg_replace('/[^A-Za-z0-9+\/=]/', '', $body) ?? '', false),
            'quoted-printable' => quoted_printable_decode($body),
            default            => $body,
        };
    }

    // ------------------------------------------------------------ parameters

    /**
     * @return array{0: string, 1: array<string, string>} lower-case type and raw parameters
     */
    private static function contentType(string $value): array
    {
        [$main, $params] = self::splitParams($value);
        $type            = strtolower($main);
        if (! preg_match('#^[a-z0-9!\#$&^_.+-]+/[a-z0-9!\#$&^_.+-]+$#', $type)) {
            $type = 'text/plain'; // RFC 2045: missing or unusable means text/plain
        }

        return [$type, $params];
    }

    /**
     * @return array{0: string, 1: array<string, string>}
     */
    private static function disposition(string $value): array
    {
        [$main, $params] = self::splitParams($value);

        return [strtolower($main), $params];
    }

    /**
     * @return array{0: string, 1: array<string, string>}
     */
    private static function splitParams(string $value): array
    {
        $tokens = [];
        $buf    = '';
        $quoted = false;
        $len    = strlen($value);

        for ($i = 0; $i < $len; $i++) {
            $c = $value[$i];
            if ($c === '\\' && $quoted && $i + 1 < $len) {
                $buf .= $value[++$i];

                continue;
            }
            if ($c === '"') {
                $quoted = ! $quoted;

                continue;
            }
            if ($c === ';' && ! $quoted) {
                $tokens[] = $buf;
                $buf      = '';

                continue;
            }
            $buf .= $c;
        }
        $tokens[] = $buf;
        $main     = trim((string) array_shift($tokens));
        $params   = [];

        foreach ($tokens as $t) {
            $eq = strpos($t, '=');
            if ($eq === false) {
                continue;
            }
            $k = strtolower(trim(substr($t, 0, $eq)));
            if ($k !== '' && ! isset($params[$k])) {
                $params[$k] = trim(substr($t, $eq + 1));
            }
        }

        return [$main, $params];
    }

    /**
     * A parameter's value, honouring RFC 2231 (name*=utf-8''..., and the
     * name*0*= / name*1= continuations) before the plain form.
     *
     * @param array<string, string> $params
     */
    private static function paramValue(array $params, string $name): ?string
    {
        if (isset($params[$name . '*'])) {
            return self::rfc2231($params[$name . '*'], true);
        }
        if (isset($params[$name . '*0']) || isset($params[$name . '*0*'])) {
            $out     = '';
            $charset = null;

            for ($i = 0; $i < 50; $i++) {
                if (isset($params[$name . '*' . $i . '*'])) {
                    $piece = $params[$name . '*' . $i . '*'];
                    if ($i === 0 && preg_match("/^([^']*)'[^']*'(.*)$/s", $piece, $m)) {
                        $charset = $m[1] ?: null;
                        $piece   = $m[2];
                    }
                    $out .= rawurldecode($piece);
                } elseif (isset($params[$name . '*' . $i])) {
                    $out .= $params[$name . '*' . $i];
                } else {
                    break;
                }
            }

            return $charset !== null ? self::toUtf8($out, $charset) : $out;
        }

        return $params[$name] ?? null;
    }

    private static function rfc2231(string $value, bool $extended): string
    {
        if ($extended && preg_match("/^([^']*)'[^']*'(.*)$/s", $value, $m)) {
            return self::toUtf8(rawurldecode($m[2]), $m[1] ?: 'utf-8');
        }

        return rawurldecode($value);
    }

    // ------------------------------------------------------------ text

    /**
     * RFC 2047 encoded words (=?charset?B|Q?...?=) to UTF-8; anything else is made valid UTF-8.
     */
    public static function decodeWords(string $value): string
    {
        // Whitespace between two adjacent encoded words is not part of the text.
        $value = (string) preg_replace('/(=\?[^?\s]+\?[BbQq]\?[^?\s]*\?=)\s+(?==\?[^?\s]+\?[BbQq]\?)/', '$1', $value);

        $out = preg_replace_callback('/=\?([^?\s]+)\?([BbQq])\?([^?\s]*)\?=/', static function ($m) {
            $charset = preg_replace('/\*.*$/', '', $m[1]); // drop an RFC 2231 language tag
            $bytes   = strtoupper($m[2]) === 'B'
                ? (string) base64_decode($m[3], false)
                : quoted_printable_decode(str_replace('_', ' ', $m[3]));

            return self::toUtf8($bytes, (string) $charset);
        }, $value);

        return self::toUtf8((string) $out, '');
    }

    /**
     * Convert $bytes from $charset to valid UTF-8 without ever failing.
     */
    public static function toUtf8(string $bytes, string $charset): string
    {
        $cs = strtolower(trim($charset, " \t\"'"));
        if ($cs === 'utf-8' || $cs === 'utf8') {
            return mb_scrub($bytes, 'UTF-8');
        }
        if ($cs === '' || $cs === 'us-ascii' || $cs === 'ascii') {
            // Undeclared 8-bit text: keep it if it is UTF-8, else read it as Windows-1252.
            return mb_check_encoding($bytes, 'UTF-8') ? $bytes : self::toUtf8($bytes, 'windows-1252');
        }
        // Mail clients that say Latin-1 nearly always mean Windows-1252.
        if (in_array($cs, ['iso-8859-1', 'latin1', 'latin-1'], true)) {
            $cs = 'windows-1252';
        }
        static $known = null;
        $known ??= array_flip(array_map('strtolower', array_merge(mb_list_encodings(), ...array_map('mb_encoding_aliases', mb_list_encodings()))));
        if (isset($known[$cs])) {
            try {
                $out = mb_convert_encoding($bytes, 'UTF-8', $cs);
                if (is_string($out)) {
                    return mb_scrub($out, 'UTF-8');
                }
            } catch (Throwable) {
                // Deliberately broad: parsing never throws on hostile input; fall through to iconv.
            }
        }
        if (function_exists('iconv')) {
            $out = @iconv($cs, 'UTF-8//IGNORE', $bytes);
            if (is_string($out) && $out !== '') {
                return mb_scrub($out, 'UTF-8');
            }
        }

        return mb_check_encoding($bytes, 'UTF-8') ? $bytes : (string) mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
    }

    /**
     * A rough but safe HTML-to-text conversion for mail bodies.
     */
    public static function htmlToText(string $html): string
    {
        $html = (string) preg_replace('/<(style|script|head)\b[^>]*>.*?<\/\1>/is', '', $html);
        $html = (string) preg_replace('/<br\s*\/?>|<\/p>|<\/div>|<\/li>|<\/tr>|<\/h[1-6]>/i', "\n", $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace("/[ \t\\x{00A0}]+/u", ' ', $text);
        $text = (string) preg_replace("/ *\n */", "\n", $text);
        $text = (string) preg_replace("/\n{3,}/", "\n\n", $text);

        return trim($text);
    }

    private static function oneLine(string $s): string
    {
        return trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $s));
    }
}
