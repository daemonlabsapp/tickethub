<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Libraries\Settings;
use CodeIgniter\Test\TestResponse;
use Tests\Support\FeatureTestCase;

/**
 * Issue #34, and the regressions that keep it closed:
 *  - the inbound email webhook believes only an Authentication-Results
 *    header stamped by the "Trusted mail server" named in Admin, so a
 *    sender can't vouch for themselves by writing one into their mail;
 *  - a person who must enrol in two-factor authentication can't download
 *    attachments until they have.
 * (Pinning OIDC and PDQ requests is covered by PinnedCurlRequestTest.)
 *
 * Fixtures (TicketHubSeeder): Maya Ortiz is an Administrator, Devin Park an
 * Agent, Jordan Whitfield a requester.
 *
 * @internal
 */
final class SecurityHardening34Test extends FeatureTestCase
{
    private const SECRET = 'hook-secret-34';
    private const STAFF  = 'maya.ortiz@tickethub.co';
    private const PASS   = 'mx.example.net; dkim=pass header.d=tickethub.co; dmarc=pass header.from=tickethub.co';

    protected function setUp(): void
    {
        parent::setUp();
        Settings::saveMany(['inbound_email_enabled' => '1', 'inbound_email_secret' => self::SECRET]);
        Settings::flush();
    }

    /**
     * @param list<string>|string|null $authResults
     */
    private function mailFromStaff(string $subject, array|string|null $authResults): TestResponse
    {
        $payload = ['from' => self::STAFF, 'subject' => $subject, 'text' => 'Please action.', 'message_id' => '<' . md5($subject) . '@example.com>'];
        if ($authResults !== null) {
            $payload['headers'] = ['Authentication-Results' => $authResults];
        }

        return $this->withHeaders(['X-Inbound-Secret' => self::SECRET, 'Content-Type' => 'application/json'])
            ->withBody((string) json_encode($payload))
            ->post('api/inbound-email');
    }

    private function filed(string $subject): bool
    {
        return $this->db->table('tickets')->where('subject', $subject)->countAllResults() === 1;
    }

    private function trust(string $server): void
    {
        Settings::set('inbound_trusted_authserv', $server);
        Settings::flush();
    }

    public function testWithoutATrustedServerStaffMailIsNotFiled(): void
    {
        $this->mailFromStaff('No trusted server', self::PASS)->assertStatus(422);

        $this->assertFalse($this->filed('No trusted server'), 'a pass from an unnamed server proves nothing');
    }

    public function testASenderCannotVouchForThemselves(): void
    {
        $this->trust('mx.example.net');

        // Their own server name, or the trusted one written further down
        // than the receiving server's own verdict: neither counts.
        $this->mailFromStaff('Forged elsewhere', 'attacker.example; dmarc=pass header.from=tickethub.co')->assertStatus(422);
        $this->mailFromStaff('Forged below', [
            'mx.example.net; dmarc=fail header.from=tickethub.co',
            self::PASS,
        ])->assertStatus(422);

        $this->assertFalse($this->filed('Forged elsewhere'));
        $this->assertFalse($this->filed('Forged below'), 'the topmost header from the trusted server decides');
    }

    public function testTheTrustedServersPassFilesTheMail(): void
    {
        $this->trust('MX.example.net');

        $result = $this->mailFromStaff('Laptop for the new starter', ['attacker.example; dmarc=fail', self::PASS]);

        $result->assertStatus(200);
        $this->assertTrue($this->filed('Laptop for the new starter'));
        $ticket = $this->db->table('tickets')->where('subject', 'Laptop for the new starter')->get()->getRowArray();
        $this->assertSame((int) $this->userByEmail(self::STAFF)['id'], (int) $ticket['requester_id'], 'filed as the staff member');
    }

    public function testRequesterMailDoesNotNeedTheCheck(): void
    {
        $result = $this->withHeaders(['X-Inbound-Secret' => self::SECRET, 'Content-Type' => 'application/json'])
            ->withBody((string) json_encode(['from' => 'jordan.whitfield@tickethub.co', 'subject' => 'Printer jammed', 'text' => 'Again.']))
            ->post('api/inbound-email');

        $result->assertStatus(200);
        $this->assertTrue($this->filed('Printer jammed'));
    }

    public function testAdminSavesOnlyAHostName(): void
    {
        $admin = $this->sessionFor((int) $this->userByEmail(self::STAFF)['id']);

        $this->postForm('app/admin/inbound', ['inbound_email_enabled' => '1', 'inbound_trusted_authserv' => 'mx.example.net; dmarc=pass'], $admin)->assertRedirect();
        Settings::flush();
        $this->assertSame('', Settings::get('inbound_trusted_authserv'), 'not a host name: nothing saved');

        $this->postForm('app/admin/inbound', ['inbound_email_enabled' => '1', 'inbound_trusted_authserv' => ' MX.Example.net '], $admin)->assertRedirect();
        Settings::flush();
        $this->assertSame('mx.example.net', Settings::get('inbound_trusted_authserv'));
    }

    public function testRequiredTwoFactorCoversAttachments(): void
    {
        $agent = $this->sessionFor((int) $this->userByEmail('devin.park@tickethub.co')['id']);
        $file  = 'files/' . str_repeat('a', 32) . '.txt';

        // No policy: the request reaches the file server (no such file).
        $this->withSession($agent)->get($file)->assertStatus(404);

        Settings::set('mfa_required_roles', 'agents');
        Settings::flush();
        $result = $this->withSession($agent)->get($file);
        $result->assertRedirectTo(site_url('account/security'));
    }
}
