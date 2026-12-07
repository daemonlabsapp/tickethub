<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Migrations\EncryptStoredSecrets;
use App\Libraries\Settings;
use Config\Database;
use Config\Services;
use Tests\Support\FeatureTestCase;

/**
 * Secrets that reach the settings table in plaintext (saved before
 * encryption.key existed, or the inbound webhook secret an early migration
 * inserted directly) are encrypted in place by the EncryptStoredSecrets
 * migration and by tickethub:setup, and keep working afterwards. Also: the
 * demo seeder links the incidents its conversations tie to a problem.
 *
 * Fixtures (TicketHubSeeder): Jordan Whitfield is a requester.
 *
 * @internal
 */
final class StoredSecretsTest extends FeatureTestCase
{
    private const SECRET = 'hook-secret-before-the-key';

    private string $originalKey = '';

    protected function setUp(): void
    {
        parent::setUp();
        // Each test decides whether a key exists, whatever a local .env says.
        $this->originalKey = (string) config('Encryption')->key;
        $this->useKey('');
    }

    protected function tearDown(): void
    {
        $this->useKey($this->originalKey);
        parent::tearDown();
    }

    private function useKey(string $key): void
    {
        config('Encryption')->key = $key;
        Services::resetSingle('encrypter');
        Settings::flush();
    }

    private function storePlaintext(string $key, string $value): void
    {
        $this->db->table('settings')->where('skey', $key)->delete();
        $this->db->table('settings')->insert(['skey' => $key, 'svalue' => $value]);
        Settings::flush();
    }

    private function stored(string $key): string
    {
        return (string) $this->db->table('settings')->select('svalue')->where('skey', $key)->get()->getRow('svalue');
    }

    public function testPlaintextSecretsAreEncryptedInPlaceAndReadBackUnchanged(): void
    {
        $this->storePlaintext('inbound_email_secret', self::SECRET);
        $this->storePlaintext('mail_password', 'smtp-pass');
        $this->storePlaintext('mail_host', 'smtp.example.com'); // not a secret
        $this->useKey(random_bytes(32));
        $this->assertContains('inbound_email_secret', Settings::plaintextSecrets());

        $done = Settings::encryptPlaintextSecrets();

        sort($done);
        $this->assertSame(['inbound_email_secret', 'mail_password'], $done);
        $this->assertStringStartsWith('enc:', $this->stored('inbound_email_secret'));
        $this->assertSame('smtp.example.com', $this->stored('mail_host'));
        $this->assertSame([], Settings::plaintextSecrets(), 'the Admin warning has nothing left to list');
        $this->assertSame(self::SECRET, Settings::get('inbound_email_secret'));
        $this->assertSame('smtp-pass', Settings::get('mail_password'));
        $this->assertSame([], Settings::encryptPlaintextSecrets(), 'a second run changes nothing');
    }

    public function testWithoutAKeyNothingChanges(): void
    {
        $this->storePlaintext('inbound_email_secret', self::SECRET);

        $this->assertSame([], Settings::encryptPlaintextSecrets());
        $this->assertSame(self::SECRET, $this->stored('inbound_email_secret'));
    }

    public function testTheMigrationEncryptsAndTheWebhookStillAcceptsTheSecret(): void
    {
        $this->storePlaintext('inbound_email_secret', self::SECRET);
        Settings::set('inbound_email_enabled', '1');
        $this->useKey(random_bytes(32));

        (new EncryptStoredSecrets(Database::forge($this->DBGroup)))->up();

        $this->assertStringStartsWith('enc:', $this->stored('inbound_email_secret'));
        Settings::flush();
        $result = $this->withHeaders(['X-Inbound-Secret' => self::SECRET, 'Content-Type' => 'application/json'])
            ->withBody((string) json_encode(['from' => 'jordan.whitfield@tickethub.co', 'subject' => 'After the key', 'text' => 'Hello.']))
            ->post('api/inbound-email');
        $result->assertStatus(200);
    }

    public function testTheDemoSeederLinksIncidentsToTheirProblems(): void
    {
        $linked = $this->db->table('tickets t')->select('t.code, p.code AS problem')
            ->join('problems p', 'p.id = t.problem_id')->orderBy('t.code')->get()->getResultArray();

        $this->assertSame([
            ['code' => 'INC-2090', 'problem' => 'PRB-0041'],
            ['code' => 'INC-2098', 'problem' => 'PRB-0044'],
        ], $linked);
    }
}
