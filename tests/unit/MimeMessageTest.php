<?php

use App\Libraries\Mail\MimeMessage;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * The raw-message reader behind IMAP intake.
 *
 * @internal
 */
final class MimeMessageTest extends CIUnitTestCase
{
    private static function crlf(string $s): string
    {
        return str_replace("\n", "\r\n", $s);
    }

    public function testAPlainMessageWithEncodedHeaders(): void
    {
        $m = MimeMessage::parse(self::crlf(<<<'EML'
            Received: from mx.example.net
            From: =?UTF-8?Q?Ren=C3=A9e_Fournier?= <Renee.Fournier@Example.com>
            Subject: =?UTF-8?B?SW1wcmltYW50ZQ==?= =?UTF-8?Q?_en_panne_=E2=80=93_2e_?=
             =?ISO-8859-1?Q?=E9tage?=
            Message-ID: <abc@example.com>
            In-Reply-To: <INC-1234.1@tickethub>
            Content-Type: text/plain; charset=utf-8

            Bonjour,
            l'imprimante ne marche plus.
            EML));

        $this->assertSame(['email' => 'renee.fournier@example.com', 'name' => 'Renée Fournier'], $m->from());
        $this->assertSame('Imprimante en panne – 2e étage', $m->subject(), 'adjacent encoded words join; Latin-1 converts');
        $this->assertSame('<abc@example.com>', $m->rawHeader('message-id'));
        $this->assertSame('<INC-1234.1@tickethub>', $m->rawHeader('in-reply-to'));
        $this->assertSame("Bonjour,\nl'imprimante ne marche plus.", $m->text);
        $this->assertSame([], $m->attachments);
    }

    public function testAlternativePrefersPlainTextAndFallsBackToHtml(): void
    {
        $alt = self::crlf(<<<'EML'
            From: a@example.com
            Subject: Hi
            MIME-Version: 1.0
            Content-Type: multipart/alternative; boundary="b1"

            --b1
            Content-Type: text/plain; charset="us-ascii"

            Plain version
            --b1
            Content-Type: text/html; charset="us-ascii"

            <p>HTML <b>version</b></p>
            --b1--
            EML);
        $this->assertSame('Plain version', MimeMessage::parse($alt)->text);

        $htmlOnly = self::crlf(<<<'EML'
            From: a@example.com
            Content-Type: text/html; charset=windows-1252
            Content-Transfer-Encoding: quoted-printable

            <html><head><style>p{color:red}</style></head><body><p>Caf=E9 &amp; tea</p><p>Second=
             line</p><script>alert(1)</script></body></html>
            EML);
        $this->assertSame("Café & tea\nSecond line", MimeMessage::parse($htmlOnly)->text);
    }

    public function testMixedWithAttachmentsInEveryCommonShape(): void
    {
        $pdf = "%PDF-1.4\n\x00\xFF binary";
        $m   = MimeMessage::parse(self::crlf(<<<EML
            From: "Doe, Jane" <jane@example.com>
            Subject: Report
            Content-Type: multipart/mixed; boundary="outer"

            preamble is ignored
            --outer
            Content-Type: multipart/alternative; boundary="inner"

            --inner
            Content-Type: text/plain; charset=iso-8859-1
            Content-Transfer-Encoding: quoted-printable

            Voil=E0 le rapport.
            --inner
            Content-Type: text/html

            <p>ignored</p>
            --inner--
            --outer
            Content-Type: application/pdf
            Content-Disposition: attachment; filename*=UTF-8''r%C3%A9sum%C3%A9%20final.pdf
            Content-Transfer-Encoding: base64

            {$this->wrap(base64_encode($pdf))}
            --outer
            Content-Type: image/png; name="photo.png"
            Content-Disposition: inline; filename="photo.png"
            Content-Transfer-Encoding: base64

            iVBORw0KGgo=
            --outer
            Content-Type: text/plain; name="notes.txt"
            Content-Disposition: attachment;
             filename*0="very-long-";
             filename*1="notes.txt"

            line one
            --outer--
            epilogue is ignored
            EML));

        $this->assertSame(['email' => 'jane@example.com', 'name' => 'Doe, Jane'], $m->from());
        $this->assertSame('Voilà le rapport.', $m->text);
        $this->assertSame(
            ['résumé final.pdf', 'photo.png', 'very-long-notes.txt'],
            array_column($m->attachments, 'name'),
            'Apple Mail sends attached images as inline-with-a-filename: still files',
        );
        $this->assertSame($pdf, $m->attachments[0]['bytes']);
        $this->assertSame('application/pdf', $m->attachments[0]['type']);
        $this->assertSame("\x89PNG\r\n\x1A\n", $m->attachments[1]['bytes']);
        $this->assertSame('line one', rtrim($m->attachments[2]['bytes']));
    }

    public function testImagesEmbeddedInHtmlAreNotAttachments(): void
    {
        $m = MimeMessage::parse(self::crlf(<<<'EML'
            From: a@example.com
            Content-Type: multipart/related; boundary="r"

            --r
            Content-Type: text/html

            <p>See logo <img src="cid:logo"></p>
            --r
            Content-Type: image/png
            Content-ID: <logo>
            Content-Transfer-Encoding: base64

            iVBORw0KGgo=
            --r--
            EML));
        $this->assertSame('See logo', $m->text);
        $this->assertSame([], $m->attachments);
    }

    public function testAnAttachedEmailBecomesAnEmlFile(): void
    {
        $m = MimeMessage::parse(self::crlf(<<<'EML'
            From: a@example.com
            Content-Type: multipart/mixed; boundary="m"

            --m
            Content-Type: text/plain

            Forwarding this.
            --m
            Content-Type: message/rfc822

            From: b@example.com
            Subject: =?UTF-8?Q?Original/question?=

            Inner body
            --m--
            EML));
        $this->assertSame('Forwarding this.', $m->text, 'the inner message is not merged into the body');
        $this->assertCount(1, $m->attachments);
        $this->assertSame('Original/question.eml', $m->attachments[0]['name'], 'UploadName strips the slash when it is stored');
        $this->assertStringContainsString('Inner body', $m->attachments[0]['bytes']);
    }

    public function testUndeclaredEightBitTextAndBrokenUtf8BecomeValidUtf8(): void
    {
        $m = MimeMessage::parse("From: a@example.com\nSubject: Caf\xE9\n\nNa\xEFve body\n");
        $this->assertSame('Café', $m->subject());
        $this->assertSame('Naïve body', $m->text);

        $m = MimeMessage::parse("From: a@example.com\nContent-Type: text/plain; charset=utf-8\n\nok \xC3 broken\n");
        $this->assertTrue(mb_check_encoding($m->text, 'UTF-8'));
        $this->assertStringStartsWith('ok ', $m->text);

        $m = MimeMessage::parse("From: a@example.com\nContent-Type: text/plain; charset=x-unknown-charset\n\nplain ascii\n");
        $this->assertSame('plain ascii', $m->text);
    }

    public function testHostileStructureIsCappedNotFatal(): void
    {
        // Deep nesting.
        $raw   = "From: a@example.com\nContent-Type: multipart/mixed; boundary=\"b0\"\n\n";
        $close = '';

        for ($i = 0; $i < 50; $i++) {
            $raw .= "--b{$i}\nContent-Type: multipart/mixed; boundary=\"b" . ($i + 1) . "\"\n\n";
            $close = "--b{$i}--\n" . $close;
        }
        $raw .= "--b50\nContent-Type: text/plain\n\ndeep\n--b50--\n" . $close;
        $m = MimeMessage::parse($raw);
        $this->assertSame('', $m->text, 'text beyond the depth limit is not read');
        $this->assertSame([], $m->attachments, 'nor turned into a file');

        // Thousands of parts.
        $raw = "From: a@example.com\nContent-Type: multipart/mixed; boundary=\"x\"\n\n";

        for ($i = 0; $i < 5000; $i++) {
            $raw .= "--x\nContent-Type: application/octet-stream\nContent-Disposition: attachment; filename=\"f{$i}.bin\"\n\nz\n";
        }
        $raw .= "--x--\n";
        $this->assertLessThanOrEqual(MimeMessage::MAX_PARTS, count(MimeMessage::parse($raw)->attachments));

        // A chain of attached messages is not followed.
        $inner = "From: c@example.com\nSubject: in\n\nx\n";

        for ($i = 0; $i < 200; $i++) {
            $inner = "From: c@example.com\nSubject: level{$i}\nContent-Type: message/rfc822\n\n" . $inner;
        }
        $m = MimeMessage::parse($inner);
        $this->assertCount(1, $m->attachments);

        // Garbage.
        foreach (['', "\n\n", 'no headers at all', "Content-Type: multipart/mixed\n\nno boundary", "Content-Type: ;;;=\"\n\nx"] as $junk) {
            $m = MimeMessage::parse($junk);
            $this->assertTrue(mb_check_encoding($m->text, 'UTF-8'));
        }
    }

    public function testAddressForms(): void
    {
        $this->assertSame(['email' => 'pat@example.com', 'name' => ''], MimeMessage::parseAddress('pat@example.com'));
        $this->assertSame(['email' => 'pat@example.com', 'name' => 'Pat Lee'], MimeMessage::parseAddress('pat@example.com (Pat Lee)'));
        $this->assertSame(['email' => 'pat@example.com', 'name' => 'Pat "PJ" Lee'], MimeMessage::parseAddress('"Pat \"PJ\" Lee" <pat@example.com>'));
        $this->assertSame(['email' => 'pat@example.com', 'name' => 'Pat'], MimeMessage::parseAddress("Pat\n <PAT@Example.com>"));
        // More than one mailbox in From: no single sender to file the mail as.
        $this->assertSame(['email' => '', 'name' => ''], MimeMessage::parseAddress('Pat <pat@example.com>, other@example.com'));
        $this->assertSame(['email' => '', 'name' => ''], MimeMessage::parseAddress('undisclosed-recipients:;'));
    }

    public function testHeadersKeepOrderSoTheTopmostCanBeChosen(): void
    {
        $m = MimeMessage::parse("Authentication-Results: mx.google.com; dmarc=pass\nAuthentication-Results: forged; dmarc=pass\nFrom: a@example.com\n\nx");
        $this->assertSame(['mx.google.com; dmarc=pass', 'forged; dmarc=pass'], $m->rawHeaders('authentication-results'));
    }

    private function wrap(string $b64): string
    {
        return implode("\n", str_split($b64, 76));
    }
}
