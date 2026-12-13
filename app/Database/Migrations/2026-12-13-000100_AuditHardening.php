<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * From the December 2026 security audit:
 *  - audit_log records where an action came from (ip, user_agent), so a
 *    stolen session or token shows up in the trail;
 *  - api_tokens records the role its person had when it was made
 *    (issued_role). A token stops working once that role changes, so a
 *    demoted administrator's token does not keep administrator powers.
 *    Existing tokens take their person's role now.
 */
class AuditHardening extends Migration
{
    public function up()
    {
        if (! $this->db->fieldExists('ip', 'audit_log')) {
            $this->db->query('ALTER TABLE audit_log ADD COLUMN ip VARCHAR(45) NULL AFTER detail, ADD COLUMN user_agent VARCHAR(255) NULL AFTER ip');
        }
        if (! $this->db->fieldExists('issued_role', 'api_tokens')) {
            $this->db->query('ALTER TABLE api_tokens ADD COLUMN issued_role VARCHAR(20) NULL AFTER user_id');
            $this->db->query('UPDATE api_tokens t JOIN users u ON u.id = t.user_id SET t.issued_role = u.role');
        }
        $this->db->resetDataCache();
    }

    public function down()
    {
        if ($this->db->fieldExists('ip', 'audit_log')) {
            $this->db->query('ALTER TABLE audit_log DROP COLUMN ip, DROP COLUMN user_agent');
        }
        if ($this->db->fieldExists('issued_role', 'api_tokens')) {
            $this->db->query('ALTER TABLE api_tokens DROP COLUMN issued_role');
        }
    }
}
