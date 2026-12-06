<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class VotesAndTemplateActions extends Migration
{
    /**
     * The rule's hard-coded body as AutomationEngineV2 wrote it (frozen copy).
     */
    private const OLD_WARNING_BODY = "Heads up — {{ticket.id}} \"{{ticket.subject}}\" has used 80% of its resolution SLA.\n\nDue: {{ticket.due}}\n{{ticket.agent_url}}";

    public function up()
    {
        // One vote per person per article (changeable, not stackable).
        $this->db->query("CREATE TABLE article_votes (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            article_id INT UNSIGNED NOT NULL,
            user_id INT UNSIGNED NOT NULL,
            vote ENUM('up','down') NOT NULL,
            created_at DATETIME NOT NULL,
            UNIQUE KEY uq_article_user (article_id, user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // The SLA-warning rule now sends the editable email template instead of
        // a body hardcoded in the rule, so Admin → Email templates governs it.
        $tpl = $this->db->table('email_templates')->where('trigger_event', '80% of SLA')->get()->getRowArray();
        if ($tpl) {
            $rule = $this->db->table('automations')->where('name', 'Warn assignee at 80% of resolution SLA')->get()->getRowArray();
            if ($rule) {
                $this->db->table('automations')->where('id', $rule['id'])->update([
                    'actions' => json_encode([['type' => 'email_template', 'value' => (string) $tpl['id']]]),
                ]);
            }
        }
    }

    public function down()
    {
        // Point the SLA-warning rule back at the body it carried before up(),
        // but only if it still sends exactly the template up() linked: an
        // admin's later edit to the rule is left alone.
        $tpl = $this->db->table('email_templates')->where('trigger_event', '80% of SLA')->get()->getRowArray();
        if ($tpl) {
            $linked = json_encode([['type' => 'email_template', 'value' => (string) $tpl['id']]]);
            $this->db->table('automations')
                ->where('name', 'Warn assignee at 80% of resolution SLA')
                ->where('actions', $linked)
                ->update(['actions' => json_encode([['type' => 'email_agent', 'value' => self::OLD_WARNING_BODY]])]);
        }

        // Vote rows go with the table; the up/down totals on articles stay.
        $this->db->query('DROP TABLE IF EXISTS article_votes');
    }
}
