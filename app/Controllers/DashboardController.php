<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Enums\Role;
use App\Libraries\TicketStats;
use DateTime;

class DashboardController extends BaseController
{
    public function index(): string
    {
        $tz = th_tz();

        // Expired notices drop off on their own; no expiry means "until removed".
        $announcements = $this->db->table('announcements')
            ->groupStart()->where('expires_at', null)->orWhere('expires_at >', date('Y-m-d H:i:s'))->groupEnd()
            ->orderBy('created_at', 'DESC')->get()->getResultArray();

        // The figures (counted in SQL over the tickets this person may see);
        // workload is per active agent this user may assign to.
        return view('agent/dashboard', $this->agentShared() + (new TicketStats($this->me))->dashboard($this->assignableAgents(), $tz) + [
            'title'         => 'Dashboard', 'nav' => 'dashboard',
            'users'         => $this->users(),
            'localHour'     => (int) (new DateTime('now', $tz))->format('G'),
            'canPost'       => Role::isManager($this->me['role'] ?? ''),
            'announcements' => $announcements,
        ]);
    }
}
