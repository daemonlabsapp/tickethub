<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Libraries\Audit;
use Tests\Support\FeatureTestCase;

/**
 * App\Libraries\Audit: who did what, bounded to the column sizes, and never
 * able to break the action it records.
 *
 * @internal
 */
final class AuditTest extends FeatureTestCase
{
    private function lastRow(): array
    {
        $row = $this->db->table('audit_log')->orderBy('id', 'DESC')->get(1)->getRowArray();
        $this->assertNotNull($row);

        return $row;
    }

    public function testAnExplicitUserIsRecorded(): void
    {
        Audit::log('test.explicit', 'some detail', 3);

        $row = $this->lastRow();
        $this->assertSame('test.explicit', $row['action']);
        $this->assertSame('some detail', $row['detail']);
        $this->assertSame(3, (int) $row['user_id']);
        $this->assertEqualsWithDelta(time(), strtotime($row['created_at']), 5);
    }

    public function testTheSignedInUserIsUsedWhenNoneIsGiven(): void
    {
        session()->set('user_id', 7);
        Audit::log('test.session');
        $this->assertSame(7, (int) $this->lastRow()['user_id']);

        session()->remove('user_id');
        Audit::log('test.anonymous');
        $this->assertNull($this->lastRow()['user_id'], 'no session, no user: recorded as the system');
    }

    public function testLongValuesAreCutToTheColumnsWithoutBreakingCharacters(): void
    {
        Audit::log(str_repeat('a', 100), str_repeat('é', 300), 1);

        $row = $this->lastRow();
        $this->assertSame(80, mb_strlen($row['action']));
        $this->assertSame(255, mb_strlen($row['detail']));
        $this->assertSame(str_repeat('é', 255), $row['detail'], 'cut by character, not by byte');
    }

    public function testAFailingWriteNeverReachesTheCaller(): void
    {
        // A read lock makes the insert fail without touching the schema.
        $this->db->query('LOCK TABLES audit_log READ');

        try {
            Audit::log('test.refused', 'the action itself must still succeed', 1);
            $error = $this->db->error()['message'];
        } finally {
            $this->db->query('UNLOCK TABLES');
        }

        $this->assertStringContainsString('audit_log', $error);
        $this->assertLogged('error', 'Audit log failed: ' . $error);
        $this->dontSeeInDatabase('audit_log', ['action' => 'test.refused']);
    }

    public function testSigningInIsAudited(): void
    {
        $this->postForm('login', ['email' => 'maya.ortiz@tickethub.co', 'password' => 'password'])->assertRedirectTo('/app/dashboard');

        $this->seeInDatabase('audit_log', ['action' => 'login.success', 'user_id' => 1, 'detail' => 'maya.ortiz@tickethub.co via local']);
    }
}
