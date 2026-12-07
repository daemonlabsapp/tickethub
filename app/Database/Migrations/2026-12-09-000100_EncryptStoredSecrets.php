<?php

namespace App\Database\Migrations;

use App\Libraries\Settings;
use CodeIgniter\Database\Migration;

/**
 * Encrypts the sensitive settings still stored in plaintext, keeping their
 * values, when encryption.key is set.
 *
 * ProductHardening (2026-07-24) inserted the inbound webhook secret straight
 * into the settings table, past Settings::set(), so every install since then
 * has had it in plaintext even with a key, and the Admin area warned about it
 * from the first sign-in. Both install paths create the key before migrating
 * (the Docker entrypoint, and `key:generate` before `migrate` in a manual
 * install), so on a new install this runs with the key and the warning never
 * appears. On an upgrade it also encrypts any other secret saved before the
 * key existed. Without a key it does nothing; `tickethub:setup` runs the same
 * step once a key has been added.
 */
class EncryptStoredSecrets extends Migration
{
    public function up()
    {
        Settings::encryptPlaintextSecrets($this->db);
    }

    public function down()
    {
        // Nothing to undo: an encrypted setting reads back exactly as before.
    }
}
