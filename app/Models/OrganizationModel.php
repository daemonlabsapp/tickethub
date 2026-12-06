<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

/**
 * Organizations, written with validation: Admin → Organizations, the JSON API
 * and the CSV import (which creates the ones a file names).
 *
 * Callers normalise first (trimmed name, lower-cased domain without "@") and
 * check that the name is free, so each keeps its own wording for that; the
 * unique index on organizations.name is the backstop.
 */
class OrganizationModel extends Model
{
    /**
     * What a domain must look like: example.com, no "@", no path.
     */
    public const DOMAIN_PATTERN = '/^[a-z0-9.-]+\.[a-z]{2,}$/';

    protected $table            = 'organizations';
    protected $primaryKey       = 'id';
    protected $returnType       = 'array';
    protected $useAutoIncrement = true;
    protected $useTimestamps    = true;
    protected $dateFormat       = 'datetime';
    protected $createdField     = 'created_at';
    protected $updatedField     = 'updated_at';
    protected $allowedFields    = ['name', 'domain', 'notes', 'share_tickets'];
    protected $validationRules  = [
        'name'          => ['label' => 'Validation.field.name', 'rules' => 'required|max_length[120]'],
        'domain'        => ['label' => 'Validation.field.domain', 'rules' => 'permit_empty|max_length[190]|regex_match[' . self::DOMAIN_PATTERN . ']'],
        'share_tickets' => ['label' => 'Validation.field.share', 'rules' => 'permit_empty|in_list[0,1]'],
    ];
    protected $validationMessages = [
        'name'          => ['required' => 'Validation.model.required', 'max_length' => 'Validation.model.tooLong'],
        'domain'        => ['max_length' => 'Validation.model.tooLong', 'regex_match' => 'Admin.msg.orgs.badDomain'],
        'share_tickets' => ['in_list' => 'Validation.model.flag'],
    ];

    /**
     * The first validation error of the last insert/update, for a toast or an API answer.
     */
    public function firstError(): string
    {
        $errors = $this->errors();

        return $errors === [] ? '' : (string) reset($errors);
    }
}
