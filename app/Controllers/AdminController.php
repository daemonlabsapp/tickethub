<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Enums\Role;
use App\Libraries\AdminTabs;
use App\Libraries\Mailer;
use App\Libraries\Settings;
use CodeIgniter\HTTP\RedirectResponse;

/**
 * The Admin page: one layout with a side nav and the current tab's body.
 * Which tabs exist, and which class loads each tab's data, is
 * App\Libraries\AdminTabs; every tab's actions live in a controller under
 * App\Controllers\Admin.
 */
class AdminController extends BaseController
{
    public function index(string $tab = AdminTabs::DEFAULT): RedirectResponse|string
    {
        // The small-screen "Section" picker is a plain GET form (?tab=…); send it to the tab's own URL.
        $picked = (string) $this->request->getGet('tab');
        if ($picked !== '' && preg_match('/^[a-z][a-z0-9_-]*$/', $picked)) {
            return redirect()->to(site_url('app/admin/' . $picked));
        }

        $tab = AdminTabs::resolve($tab);
        $def = AdminTabs::find($tab);

        $encAvailable = Settings::encryptionAvailable();

        // The tab's own data first: on a name clash it wins over the shared data.
        return view('agent/admin', AdminTabs::data($tab, $this->request, $this->me) + $this->agentShared() + [
            'title'   => lang('Admin.page.title'), 'nav' => 'admin', 'tab' => $tab,
            'tabView' => $def['view'], 'adminNav' => AdminTabs::nav(), 'fullEncAlert' => ! empty($def['fullEncAlert']),
            // The edit dialogs of every built-in tab are on every admin page, so their rows load each time.
            'users'            => $this->users(),
            'orgs'             => $this->db->table('organizations')->orderBy('name')->get()->getResultArray(),
            'hours'            => $this->db->table('business_hours')->get()->getResultArray(),
            'slas'             => $this->db->table('slas')->get()->getResultArray(),
            'rules'            => $this->db->table('automations')->orderBy('id')->get()->getResultArray(),
            'fields'           => $this->db->table('ticket_fields')->get()->getResultArray(),
            'routes'           => $this->db->table('routing_rules')->orderBy('position')->orderBy('id')->get()->getResultArray(),
            'templates'        => $this->db->table('email_templates')->get()->getResultArray(),
            'groupMembers'     => $this->groupMembers(),
            'settings'         => Settings::all(),
            'mailConfigured'   => Mailer::configured(),
            'encAvailable'     => $encAvailable,
            'plaintextSecrets' => $encAvailable ? Settings::plaintextSecrets() : [],
        ]);
    }

    /**
     * Who can actually take work in each group. Deactivated agents are excluded
     * on purpose: they cannot be assigned, so counting them makes an unstaffed
     * queue look covered while its tickets and SLA warnings go nowhere.
     */
    private function groupMembers(): array
    {
        $members = [];

        foreach ($this->users() as $u) {
            if ($u['group_id'] && (int) $u['active'] === 1 && Role::isStaff($u['role'])) {
                $members[(int) $u['group_id']][] = $u;
            }
        }

        return $members;
    }
}
