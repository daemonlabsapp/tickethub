<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Enums\Role;
use App\Libraries\Audit;
use CodeIgniter\HTTP\RedirectResponse;

class ChangesController extends BaseController
{
    /**
     * State transitions an operator may drive by hand.
     */
    private const TRANSITIONS = [
        'Awaiting approval' => ['Cancelled'],
        'Scheduled'         => ['In progress', 'Cancelled'],
        'In progress'       => ['Completed', 'Cancelled'],
        'Rejected'          => ['Awaiting approval', 'Cancelled'],
        'Completed'         => [],
        'Cancelled'         => [],
    ];

    /**
     * Approving, advancing, editing and deleting changes is a supervisory action.
     */
    private function canManage(): bool
    {
        return Role::isManager($this->me['role'] ?? '');
    }

    private function denyManage(): RedirectResponse
    {
        $this->toast(lang('Changes.toast.manageForbidden'), 'warn');

        return redirect()->to('/app/changes');
    }

    public function index(): string
    {
        return view('agent/changes', $this->agentShared() + [
            'title'     => lang('Changes.list.title'), 'nav' => 'changes',
            'changes'   => $this->db->table('changes')->orderBy('window_at', 'DESC')->get()->getResultArray(),
            'users'     => $this->users(),
            'canManage' => $this->canManage(),
        ]);
    }

    /**
     * The canonical change record — plan, backout and approvals in full.
     */
    public function show(int $id): RedirectResponse|string
    {
        $c = $this->db->table('changes')->where('id', $id)->get()->getRowArray();
        if (! $c) {
            $this->toast(lang('Changes.toast.notFound'), 'warn');

            return redirect()->to('/app/changes');
        }
        // Ticket subjects are group-scoped everywhere else, so they are here too.
        $linked = $this->scopeTickets(
            $this->db->table('tickets')->where('change_id', $id)->orderBy('created_at', 'DESC')->get()->getResultArray(),
        );

        return view('agent/change', $this->agentShared() + [
            'title'       => $c['code'], 'nav' => 'changes',
            'c'           => $c, 'users' => $this->users(), 'linked' => $linked,
            'canManage'   => $this->canManage(),
            'transitions' => self::TRANSITIONS[$c['state']] ?? [],
        ]);
    }

    public function create(): RedirectResponse
    {
        $p = $this->request->getPost();
        if (empty($p['title'])) {
            $this->toast(lang('Changes.toast.giveTitle'), 'warn');

            return redirect()->back();
        }
        $row = $this->db->query("SELECT MAX(CAST(SUBSTRING_INDEX(code,'-',-1) AS UNSIGNED)) AS n FROM changes")->getRowArray();
        $n   = max(311, (int) ($row['n'] ?? 0)) + 1;
        $this->db->table('changes')->insert([
            'code'      => 'CHG-' . str_pad((string) $n, 4, '0', STR_PAD_LEFT),
            'title'     => $p['title'],
            'risk'      => in_array($p['risk'] ?? '', ['Low', 'Medium', 'High'], true) ? $p['risk'] : 'Low',
            'state'     => 'Awaiting approval',
            'type'      => in_array($p['type'] ?? '', ['Standard', 'Normal', 'Emergency'], true) ? $p['type'] : 'Normal',
            'owner_id'  => $this->me['id'],
            'window_at' => date('Y-m-d H:i:s', time() + 72 * 3600), 'duration' => ($p['duration'] ?? '') ?: '2h',
            'impact'    => ($p['impact'] ?? '') ?: 'To be assessed',
            'plan'      => $p['plan'] ?? '', 'backout' => $p['backout'] ?? '',
            // The creator is recorded as the person awaiting sign-off, so the
            // approvals card is never empty; a supervisor's decision replaces it.
            'approvals' => json_encode([['by' => (int) $this->me['id'], 'status' => 'Pending', 'requested_at' => date('Y-m-d H:i:s')]]),
        ]);
        $this->toast(lang('Changes.toast.submitted'));

        return redirect()->to('/app/changes');
    }

    public function approve(int $id): RedirectResponse
    {
        return $this->decide($id, 'Approved', 'Scheduled');
    }

    public function reject(int $id): RedirectResponse
    {
        return $this->decide($id, 'Rejected', 'Rejected');
    }

    /**
     * Scheduled → In progress → Completed, plus resubmit and cancel.
     */
    public function state(int $id): RedirectResponse
    {
        if (! $this->canManage()) {
            return $this->denyManage();
        }
        $c  = $this->db->table('changes')->where('id', $id)->get()->getRowArray();
        $to = (string) $this->request->getPost('to');
        if ($c && in_array($to, self::TRANSITIONS[$c['state']] ?? [], true)) {
            $upd = ['state' => $to];
            if ($to === 'Awaiting approval') {
                // Resubmitting starts a fresh approval round; the old decision is history.
                $upd['approvals'] = json_encode([['by' => (int) $this->me['id'], 'status' => 'Pending', 'requested_at' => date('Y-m-d H:i:s')]]);
            }
            $this->db->table('changes')->where('id', $id)->update($upd);
            helper('i18n');
            $this->toast(lang('Changes.toast.moved', ['code' => $c['code'], 'state' => th_ui('Common.changeState.' . $to, $to)]), $to === 'Cancelled' ? 'warn' : 'ok');
        } else {
            $this->toast(lang('Changes.toast.notAllowed'), 'warn');
        }

        // Reachable from the list and from the record page — go back to whichever.
        return redirect()->back();
    }

    public function update(int $id): RedirectResponse
    {
        if (! $this->canManage()) {
            return $this->denyManage();
        }
        $c = $this->db->table('changes')->where('id', $id)->get()->getRowArray();
        $p = $this->request->getPost();
        if (! $c || empty($p['title'])) {
            $this->toast(lang('Changes.toast.needTitle'), 'warn');

            // Reachable from the list and from the record page — go back to whichever.
            return redirect()->back();
        }
        // Work under way or finished is history: it is not rewritten.
        if (! in_array($c['state'], ['Awaiting approval', 'Rejected', 'Scheduled'], true)) {
            $this->toast(lang('Changes.toast.locked', [$c['code']]), 'warn');

            return redirect()->back();
        }
        $window = $c['window_at'];
        if (! empty($p['window_at'])) {
            $ts = strtotime($p['window_at']);
            if ($ts) {
                $window = date('Y-m-d H:i:s', $ts);
            }
        }
        // Every field falls back to the stored row: the two edit forms (list and
        // record page) do not have to carry identical inputs to be safe.
        $set = [
            'title'     => (string) $p['title'],
            'risk'      => in_array($p['risk'] ?? '', ['Low', 'Medium', 'High'], true) ? $p['risk'] : $c['risk'],
            'type'      => in_array($p['type'] ?? '', ['Standard', 'Normal', 'Emergency'], true) ? $p['type'] : $c['type'],
            'window_at' => $window, 'duration' => ($p['duration'] ?? '') ?: $c['duration'],
            'impact'    => ($p['impact'] ?? '') ?: $c['impact'],
            'plan'      => (string) ($p['plan'] ?? $c['plan']), 'backout' => (string) ($p['backout'] ?? $c['backout']),
        ];
        $changed = array_keys(array_filter($set, static fn ($v, $k) => (string) $v !== (string) ($c[$k] ?? ''), ARRAY_FILTER_USE_BOTH));
        if ($changed === []) {
            return redirect()->back();
        }
        // An approval covers the change as it was approved. Edited after
        // approval, it goes back for approval: every approver signs again.
        $reapprove = $c['state'] === 'Scheduled';
        if ($reapprove) {
            $approvals = json_decode($c['approvals'] ?? '[]', true) ?: [];

            foreach ($approvals as &$a) {
                if (($a['status'] ?? '') === 'Approved') {
                    $a['status'] = 'Pending';
                    unset($a['decided_at']);
                }
            }
            unset($a);
            $set['approvals'] = json_encode($approvals);
            $set['state']     = 'Awaiting approval';
        }
        $this->db->table('changes')->where('id', $id)->update($set);
        Audit::log('change.updated', $c['code'] . ' — ' . implode(', ', $changed) . ($reapprove ? ' (approval reset)' : ''));
        $this->toast(lang($reapprove ? 'Changes.toast.updatedReapprove' : 'Changes.toast.updated', [$c['code']]), $reapprove ? 'warn' : 'ok');

        // Reachable from the list and from the record page — go back to whichever.
        return redirect()->back();
    }

    public function delete(int $id): RedirectResponse
    {
        if (! $this->canManage()) {
            return $this->denyManage();
        }
        $c = $this->db->table('changes')->where('id', $id)->get()->getRowArray();
        if ($c) {
            $this->db->table('tickets')->where('change_id', $id)->update(['change_id' => null]);
            $this->db->table('changes')->where('id', $id)->delete();
            Audit::log('change.deleted', $c['code'] . ' — ' . $c['title']);
            $this->toast(lang('Changes.toast.deleted', [$c['code']]), 'bad');
        }

        return redirect()->to('/app/changes');
    }

    /**
     * Tie a ticket to this change by code.
     */
    public function link(int $id): RedirectResponse
    {
        $c = $this->db->table('changes')->where('id', $id)->get()->getRowArray();
        if (! $c) {
            return redirect()->to('/app/changes');
        }
        $code = strtoupper(trim((string) $this->request->getPost('code')));
        $t    = $code !== '' ? $this->ticketByCode($code) : null;
        if (! $t || ! $this->canSeeTicket($t)) {
            // One answer for missing and out of scope (see ticketScoped()).
            $this->toast(lang('Changes.toast.noTicket', [$code ?: '—']), 'warn');
        } elseif ((int) $t['change_id'] === $id) {
            $this->toast(lang('Changes.toast.alreadyLinked', [$t['code']]), 'warn');
        } else {
            $this->db->table('tickets')->where('id', $t['id'])->update(['change_id' => $id, 'updated_at' => date('Y-m-d H:i:s')]);
            $this->addSystemNote((int) $t['id'], 'Linked to change ' . $c['code']);
            $this->toast(lang('Changes.toast.linked', ['ticket' => $t['code'], 'change' => $c['code']]));
        }

        return redirect()->to('/app/changes/' . $id);
    }

    public function unlink(int $id, int $ticketId): RedirectResponse
    {
        $t = $this->db->table('tickets')->where('id', $ticketId)->where('change_id', $id)->get()->getRowArray();
        if ($t && ! $this->canSeeTicket($t)) {
            $this->toast(lang('Changes.toast.otherTeam'), 'warn');
        } elseif ($t) {
            $this->db->table('tickets')->where('id', $ticketId)->update(['change_id' => null, 'updated_at' => date('Y-m-d H:i:s')]);
            $this->addSystemNote($ticketId, 'Unlinked from change');
            $this->toast(lang('Changes.toast.unlinked', [$t['code']]));
        }

        return redirect()->to('/app/changes/' . $id);
    }

    private function decide(int $id, string $approvalStatus, string $state): RedirectResponse
    {
        if (! $this->canManage()) {
            return $this->denyManage();
        }
        $c = $this->db->table('changes')->where('id', $id)->get()->getRowArray();
        if (! $c) {
            return redirect()->back();
        }
        if ($c['state'] !== 'Awaiting approval') {
            $this->toast(lang('Changes.toast.notAwaiting', [$c['code']]), 'warn');

            return redirect()->back();
        }
        $me = (int) $this->me['id'];
        if ((int) $c['owner_id'] === $me) {
            $this->toast(lang('Changes.toast.ownChange'), 'bad');

            return redirect()->back();
        }

        $approvals = json_decode($c['approvals'] ?? '[]', true) ?: [];
        $now       = date('Y-m-d H:i:s');
        $decided   = false;

        foreach ($approvals as &$a) {
            // Only the acting user's own pending entry flips; nobody signs for anyone else.
            if ((int) ($a['by'] ?? 0) === $me && ($a['status'] ?? '') === 'Pending') {
                $a['status']     = $approvalStatus;
                $a['decided_at'] = $now;
                $decided         = true;
            }
        }
        unset($a);
        if (! $decided) {
            // Drop only the submitter's own placeholder; anyone else still listed
            // as Pending was asked and stays on the record. The decision maker is
            // appended as an ad-hoc approver so the card shows who actually signed.
            $owner     = (int) $c['owner_id'];
            $approvals = array_values(array_filter(
                $approvals,
                static fn ($a) => ! (($a['status'] ?? '') === 'Pending' && (int) ($a['by'] ?? 0) === $owner),
            ));
            $approvals[] = ['by' => $me, 'status' => $approvalStatus, 'decided_at' => $now];
        }
        $this->db->table('changes')->where('id', $id)->update(['approvals' => json_encode($approvals), 'state' => $state]);
        Audit::log('change.' . strtolower($approvalStatus), $c['code'] . ' — ' . $c['title']);
        $this->toast(lang($state === 'Scheduled' ? 'Changes.toast.approved' : 'Changes.toast.rejected', [$c['code']]), $state === 'Rejected' ? 'bad' : 'ok');

        // Reachable from the list and from the record page — go back to whichever.
        return redirect()->back();
    }
}
