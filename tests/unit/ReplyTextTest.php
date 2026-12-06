<?php

use App\Libraries\TicketIntake;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * What of an emailed reply lands on the ticket: the new part, without the
 * conversation the mail client quoted below it.
 *
 * @internal
 */
final class ReplyTextTest extends CIUnitTestCase
{
    public function testTheQuotedHistoryIsCutInEveryCommonStyle(): void
    {
        $cases = [
            'Gmail'           => "Still broken after the restart.\n\nOn Mon, 7 Dec 2026 at 09:14, TicketHub <desk@example.com> wrote:\n> Please restart the printer.\n> Thanks",
            'Gmail, wrapped'  => "Still broken after the restart.\n\nOn Mon, 7 Dec 2026 at 09:14, TicketHub Service Desk\n<desk@example.com> wrote:\n> Please restart",
            'Outlook'         => "Still broken after the restart.\n\n________________________________\nFrom: TicketHub <desk@example.com>\nSent: Monday, December 7, 2026 9:14 AM\nSubject: Update on INC-2107",
            'Outlook classic' => "Still broken after the restart.\n\n-----Original Message-----\nFrom: TicketHub\nSent: Monday",
            'French'          => "Still broken after the restart.\n\nLe lun. 7 déc. 2026 à 09:14, TicketHub <desk@example.com> a écrit :\n> Merci",
            'Apple Mail'      => "Still broken after the restart.\n\n> On 7 Dec 2026, at 09:14, TicketHub <desk@example.com> wrote:\n>\n> Please restart",
        ];

        foreach ($cases as $client => $mail) {
            $this->assertSame('Still broken after the restart.', TicketIntake::replyText($mail, 'Re: Update on INC-2107'), $client);
        }
    }

    public function testAnInlineAnswerKeepsWhatWasWrittenBetweenTheQuotes(): void
    {
        $mail = "> Which floor is the printer on?\n\nThe second floor.\n\n> Model?\n\nHP 4250";
        $this->assertSame("The second floor.\n\nHP 4250", TicketIntake::replyText($mail, 'Re: INC-2107'));
    }

    public function testAForwardIsKeptWhole(): void
    {
        $gmail = "Here is the error I got.\n\n---------- Forwarded message ---------\nFrom: Backup Robot <robot@example.com>\nDate: Mon, 7 Dec 2026\nSubject: Job failed\n\nJob 42 failed: disk full";
        $this->assertSame($gmail, TicketIntake::replyText($gmail, 'INC-2107 more info'));

        $outlook = "See below.\n\nFrom: Backup Robot\nSent: Monday\nSubject: Job failed\n\nJob 42 failed";
        $this->assertSame($outlook, TicketIntake::replyText($outlook, 'FW: Job failed [INC-2107]'));
        $this->assertSame($outlook, TicketIntake::replyText($outlook, 'TR: Job failed [INC-2107]'), 'French Outlook');

        $apple = "FYI\n\nBegin forwarded message:\n\nFrom: Backup Robot <robot@example.com>\nSubject: Job failed";
        $this->assertSame($apple, TicketIntake::replyText($apple, 'INC-2107'));

        $this->assertFalse(TicketIntake::isForward("Thanks.\n\nOn Monday Desk wrote:\n> hi", 'Re: Fwd: Job failed'), 'a reply in a thread that began as a forward');
    }

    public function testNothingIsLostWhenOnlyQuotesRemain(): void
    {
        $mail = "On Mon, 7 Dec 2026, TicketHub wrote:\n> Is it fixed?";
        $this->assertSame($mail, TicketIntake::replyText($mail, 'Re: INC-2107'));
        $this->assertSame('Thanks!', TicketIntake::replyText("  Thanks!  \n", 'Re: INC-2107'));
    }
}
