<?php

use App\Libraries\Mail\ImapClient;
use App\Libraries\Mail\ImapException;
use CodeIgniter\Test\CIUnitTestCase;
use Tests\Support\ScriptedImapTransport;

/**
 * The IMAP client against a scripted server conversation.
 *
 * @internal
 */
final class ImapClientTest extends CIUnitTestCase
{
    public function testAFullPollConversation(): void
    {
        $message = "From: Jordan <jordan@example.com>\r\nSubject: Printer\r\n\r\nIt jams.\r\n";
        $t       = new ScriptedImapTransport([
            ['/^A0001 CAPABILITY\r\n$/', "* CAPABILITY IMAP4rev1 AUTH=PLAIN\r\nA0001 OK done\r\n"],
            ['/^A0002 LOGIN "desk@example.com" "s3cret"\r\n$/', "A0002 OK logged in\r\n"],
            ['/^A0003 SELECT "INBOX"\r\n$/', "* 3 EXISTS\r\n* OK [UIDVALIDITY 7] ok\r\nA0003 OK [READ-WRITE] done\r\n"],
            ['/^A0004 UID SEARCH UNSEEN\r\n$/', "* SEARCH 42 17\r\nA0004 OK done\r\n"],
            ['/^A0005 UID FETCH 17,42 \(RFC822\.SIZE\)\r\n$/', "* 1 FETCH (UID 17 RFC822.SIZE 120)\r\n* 2 FETCH (RFC822.SIZE 99999999 UID 42)\r\nA0005 OK done\r\n"],
            ['/^A0006 UID FETCH 17 \(BODY\.PEEK\[\]\)\r\n$/', '* 1 FETCH (UID 17 FLAGS () BODY[] {' . strlen($message) . "}\r\n" . $message . ")\r\nA0006 OK done\r\n"],
            ['/^A0007 UID STORE 17 \+FLAGS\.SILENT \(\\\\Seen\)\r\n$/', "A0007 OK stored\r\n"],
            ['/^A0008 LOGOUT\r\n$/', "* BYE bye\r\nA0008 OK done\r\n"],
        ]);
        $c = new ImapClient($t);
        $c->greeting();
        $c->login('desk@example.com', 's3cret');
        $this->assertSame(3, $c->select('INBOX'));
        $this->assertSame([17, 42], $c->searchUnseen(), 'sorted, oldest first');
        $this->assertSame([17 => 120, 42 => 99999999], $c->sizes([17, 42]));
        $this->assertSame($message, $c->fetch(17));
        $c->markSeen(17);
        $c->logout();
        $this->assertTrue($t->finished());
        $this->assertTrue($t->closed);
    }

    public function testAnEmptySearch(): void
    {
        $t = new ScriptedImapTransport([['/UID SEARCH UNSEEN/', "* SEARCH\r\nA0001 OK done\r\n"]]);
        $c = new ImapClient($t);
        $c->greeting();
        $this->assertSame([], $c->searchUnseen());
    }

    public function testPasswordsWithQuotesAreEscapedAndNonAsciiOnesSentAsLiterals(): void
    {
        $t = new ScriptedImapTransport([
            ['/CAPABILITY/', "* CAPABILITY IMAP4rev1\r\nA0001 OK\r\n"],
            ['/^A0002 LOGIN "u" "a\\\\"b\\\\\\\\c"\r\n$/', "A0002 OK\r\n"],
        ]);
        $c = new ImapClient($t);
        $c->greeting();
        $c->login('u', 'a"b\\c');
        $this->assertTrue($t->finished());

        $t = new ScriptedImapTransport([
            ['/CAPABILITY/', "* CAPABILITY IMAP4rev1\r\nA0001 OK\r\n"],
            ['/^A0002 LOGIN "u" \{6\}\r\n$/', "+ go ahead\r\n"],
            ['/^pässw\r\n$/', "A0002 OK\r\n"],
        ]);
        $c = new ImapClient($t);
        $c->greeting();
        $c->login('u', 'pässw');
        $this->assertTrue($t->finished());
    }

    public function testARefusedLoginNeverEchoesThePassword(): void
    {
        $t = new ScriptedImapTransport([
            ['/CAPABILITY/', "* CAPABILITY IMAP4rev1\r\nA0001 OK\r\n"],
            ['/LOGIN/', "A0002 NO [AUTHENTICATIONFAILED] Invalid credentials\r\n"],
        ]);
        $c = new ImapClient($t);
        $c->greeting();

        try {
            $c->login('u', 'hunter2');
            $this->fail('expected an exception');
        } catch (ImapException $e) {
            $this->assertStringContainsString('Invalid credentials', $e->getMessage());
            $this->assertStringNotContainsString('hunter2', $e->getMessage());
        }
    }

    public function testLoginDisabledIsRefusedBeforeSendingThePassword(): void
    {
        $t = new ScriptedImapTransport([['/CAPABILITY/', "* CAPABILITY IMAP4rev1 LOGINDISABLED STARTTLS\r\nA0001 OK\r\n"]]);
        $c = new ImapClient($t);
        $c->greeting();
        $this->expectException(ImapException::class);

        try {
            $c->login('u', 'hunter2');
        } finally {
            $this->assertCount(1, $t->sent);
        }
    }

    public function testStartTlsAsksForCapabilitiesAgain(): void
    {
        $t = new ScriptedImapTransport([
            ['/^A0001 STARTTLS\r\n$/', "A0001 OK begin TLS\r\n"],
            ['/^A0002 CAPABILITY\r\n$/', "* CAPABILITY IMAP4rev1\r\nA0002 OK\r\n"],
            ['/^A0003 LOGIN/', "A0003 OK\r\n"],
        ]);
        $c = new ImapClient($t);
        $c->greeting();
        $c->startTls();
        $this->assertTrue($t->tls);
        $c->login('u', 'p');
        $this->assertTrue($t->finished());
    }

    public function testAFailedSelectAndAnUnexpectedByeAreErrors(): void
    {
        $c = new ImapClient(new ScriptedImapTransport([['/SELECT/', "A0001 NO Mailbox doesn't exist: Tickets\r\n"]]));
        $c->greeting();

        try {
            $c->select('Tickets');
            $this->fail('expected an exception');
        } catch (ImapException $e) {
            $this->assertStringContainsString("doesn't exist", $e->getMessage());
        }

        $c = new ImapClient(new ScriptedImapTransport([['/SEARCH/', "* BYE shutting down\r\n"]]));
        $c->greeting();
        $this->expectException(ImapException::class);
        $c->searchUnseen();
    }

    public function testAServerThatGoesQuietIsAnErrorNotAHang(): void
    {
        $c = new ImapClient(new ScriptedImapTransport([['/SEARCH/', "* SEARCH 1\r\n"]]));
        $c->greeting();
        $this->expectExceptionMessage('stopped responding');
        $c->searchUnseen();
    }

    public function testAnOversizedLiteralIsRefusedWithoutReadingIt(): void
    {
        $c = new ImapClient(new ScriptedImapTransport([['/FETCH/', '* 1 FETCH (UID 5 BODY[] {' . (ImapClient::MAX_MESSAGE_BYTES * 2) . "}\r\n"]]));
        $c->greeting();
        $this->expectExceptionMessage('larger than');
        $c->fetch(5);
    }

    public function testABadGreetingIsRefused(): void
    {
        $c = new ImapClient(new ScriptedImapTransport([], "HTTP/1.1 400 Bad Request\r\n"));
        $this->expectException(ImapException::class);
        $c->greeting();
    }

    public function testNonAsciiFolderNamesUseModifiedUtf7(): void
    {
        $t = new ScriptedImapTransport([['/^A0001 SELECT "Entr&AOk-es"\r\n$/', "* 0 EXISTS\r\nA0001 OK\r\n"]]);
        $c = new ImapClient($t);
        $c->greeting();
        $this->assertSame(0, $c->select('Entrées'));
    }

    public function testUnencryptedConnectionsOnlyToThisMachine(): void
    {
        $this->assertTrue(ImapClient::isLoopback('localhost'));
        $this->assertTrue(ImapClient::isLoopback('127.0.0.1'));
        $this->assertTrue(ImapClient::isLoopback('[::1]'));
        $this->assertFalse(ImapClient::isLoopback('imap.example.com'));
        $this->assertFalse(ImapClient::isLoopback('127.0.0.1.example.com'), 'a name, not an address');
        $this->assertFalse(ImapClient::isLoopback('127.0.0.999'));

        $this->expectExceptionMessage('only allowed to a server on this machine');
        ImapClient::connect('imap.example.com', 143, 'none');
    }
}
