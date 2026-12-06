<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Libraries\Audit;
use CodeIgniter\HTTP\RedirectResponse;

/**
 * Admin → Email templates (the `email` tab): the notification emails'
 * subject and body. Switching one on or off is ToggleController.
 */
class EmailTemplatesController extends AdminBaseController
{
    public function update(int $id): RedirectResponse
    {
        $tpl = $this->db->table('email_templates')->where('id', $id)->get()->getRowArray();
        $p   = $this->request->getPost();
        if (! $tpl) {
            return redirect()->to('/app/admin/email');
        }
        if (empty($p['subject'])) {
            $this->toast(lang('Admin.msg.email.subjectRequired'), 'warn');

            return redirect()->to('/app/admin/email');
        }
        $this->db->table('email_templates')->where('id', $id)->update([
            'subject' => $p['subject'],
            'body'    => $p['body'] ?? '',
        ]);
        Audit::log('admin.template_updated', $tpl['name']);
        $this->toast(lang('Admin.msg.email.saved', [$tpl['name']]));

        return redirect()->to('/app/admin/email');
    }
}
