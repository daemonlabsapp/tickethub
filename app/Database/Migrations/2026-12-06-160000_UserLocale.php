<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Per-user language preference ("en", "fr", …). NULL means Automatic: follow
 * the browser's Accept-Language, then the site default (see App\Filters\Locale).
 */
class UserLocale extends Migration
{
    public function up()
    {
        if (! $this->db->fieldExists('locale', 'users')) {
            $this->db->query('ALTER TABLE users ADD COLUMN locale VARCHAR(8) NULL DEFAULT NULL');
        }
    }

    public function down()
    {
        if ($this->db->fieldExists('locale', 'users')) {
            $this->db->query('ALTER TABLE users DROP COLUMN locale');
        }
    }
}
