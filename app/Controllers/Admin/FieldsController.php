<?php

namespace App\Controllers\Admin;

use App\Libraries\Audit;

/**
 * Admin → Ticket fields: custom fields shown to agents and/or on the portal.
 */
class FieldsController extends AdminBaseController
{
    private function options(): string
    {
        $raw  = (string) $this->request->getPost('options');
        $opts = array_values(array_filter(array_map('trim', explode(',', $raw)), static fn ($o) => $o !== ''));

        return json_encode($opts);
    }

    public function create()
    {
        $p = $this->request->getPost();
        if (empty($p['label'])) {
            $this->toast(lang('Admin.msg.fields.labelRequired'), 'warn');

            return redirect()->back();
        }
        $this->db->table('ticket_fields')->insert([
            'label'    => $p['label'], 'type' => $p['type'] ?? 'Text',
            'required' => ($p['required'] ?? '') === 'yes' ? 1 : 0,
            'agents'   => isset($p['agents']) ? 1 : 0, 'portal' => isset($p['portal']) ? 1 : 0,
            'options'  => $this->options(),
        ]);
        Audit::log('admin.field_added', $p['label']);
        $this->toast(lang('Admin.msg.fields.added'));

        return redirect()->to('/app/admin/fields');
    }

    public function update(int $id)
    {
        $p = $this->request->getPost();
        if (empty($p['label'])) {
            $this->toast(lang('Admin.msg.fields.labelRequired'), 'warn');
        } else {
            $this->db->table('ticket_fields')->where('id', $id)->update([
                'label'    => $p['label'], 'type' => $p['type'] ?? 'Text',
                'required' => ($p['required'] ?? '') === 'yes' ? 1 : 0,
                'agents'   => isset($p['agents']) ? 1 : 0, 'portal' => isset($p['portal']) ? 1 : 0,
                'options'  => $this->options(),
            ]);
            Audit::log('admin.field_updated', $p['label']);
            $this->toast(lang('Admin.msg.fields.updated'));
        }

        return redirect()->to('/app/admin/fields');
    }

    public function delete(int $id)
    {
        $field = $this->db->table('ticket_fields')->where('id', $id)->get()->getRowArray();
        if (! $field) {
            return redirect()->to('/app/admin/fields');
        }
        // Remove stored answers too, rather than leaving them orphaned.
        $this->db->transStart();
        $this->db->table('ticket_field_values')->where('field_id', $id)->delete();
        $this->db->table('ticket_fields')->where('id', $id)->delete();
        $this->db->transComplete();
        Audit::log('admin.field_deleted', $field['label']);
        $this->toast(lang('Admin.msg.fields.deleted'), 'bad');

        return redirect()->to('/app/admin/fields');
    }
}
