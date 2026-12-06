<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

/**
 * The `assets` table (the hardware and licence register; no timestamps).
 *
 * The rules are what any asset row must satisfy: a name, a type and a
 * status from their lists, a holder who exists, a warranty date that is a
 * date, and every text within its column. An update checks only the fields
 * it sets. Callers that take text from a person cut it to the column first
 * (as the database used to do silently), so only a value that could never
 * be stored is refused.
 */
class AssetModel extends Model
{
    /**
     * Every type an asset may have. The forms offer the first seven; the API
     * accepts them all.
     */
    public const TYPES = ['Laptop', 'Mobile', 'Printer', 'Server', 'Switch', 'Dock', 'License', 'Desktop', 'Monitor', 'Other'];

    /**
     * Column sizes (characters).
     */
    public const MAX = ['tag' => 12, 'name' => 100, 'type' => 30, 'model' => 100, 'serial' => 80, 'site' => 60, 'status' => 30, 'os' => 60];

    protected $table              = 'assets';
    protected $primaryKey         = 'id';
    protected $returnType         = 'array';
    protected $useTimestamps      = false;
    protected $allowedFields      = ['tag', 'name', 'type', 'model', 'serial', 'user_id', 'site', 'status', 'warranty_until', 'os', 'pdq_device_id', 'pdq_synced_at'];
    protected $validationMessages = [
        'tag'            => ['required' => 'Assets.validation.tag', 'max_length' => 'Assets.validation.tag'],
        'name'           => ['required' => 'Assets.validation.nameRequired', 'max_length' => 'Assets.validation.tooLong'],
        'type'           => ['required' => 'Assets.validation.type', 'in_list' => 'Assets.validation.type'],
        'model'          => ['max_length' => 'Assets.validation.tooLong'],
        'serial'         => ['max_length' => 'Assets.validation.tooLong'],
        'site'           => ['max_length' => 'Assets.validation.tooLong'],
        'os'             => ['max_length' => 'Assets.validation.tooLong'],
        'status'         => ['required' => 'Assets.validation.status', 'in_list' => 'Assets.validation.status'],
        'user_id'        => ['is_natural_no_zero' => 'Assets.validation.holder', 'is_not_unique' => 'Assets.validation.holder'],
        'warranty_until' => ['valid_date' => 'Assets.validation.warranty'],
    ];

    protected function initialize(): void
    {
        // Built here rather than declared: the status list is TH_ASSET_STATUS.
        $this->validationRules = self::rules();
    }

    /**
     * @return array<string, array{label: string, rules: string}>
     */
    public static function rules(): array
    {
        helper('tickethub');
        $max = static fn (string $field): string => 'max_length[' . self::MAX[$field] . ']';

        return [
            'tag'            => ['label' => 'Assets.validation.label.tag', 'rules' => 'required|' . $max('tag')],
            'name'           => ['label' => 'Assets.field.name', 'rules' => 'required|' . $max('name')],
            'type'           => ['label' => 'Assets.field.type', 'rules' => 'required|in_list[' . implode(',', self::TYPES) . ']'],
            'model'          => ['label' => 'Assets.field.model', 'rules' => 'permit_empty|' . $max('model')],
            'serial'         => ['label' => 'Assets.field.serial', 'rules' => 'permit_empty|' . $max('serial')],
            'site'           => ['label' => 'Assets.field.site', 'rules' => 'permit_empty|' . $max('site')],
            'os'             => ['label' => 'Assets.field.os', 'rules' => 'permit_empty|' . $max('os')],
            'status'         => ['label' => 'Assets.field.status', 'rules' => 'required|in_list[' . implode(',', array_keys(TH_ASSET_STATUS)) . ']'],
            'user_id'        => ['label' => 'Assets.field.assignedTo', 'rules' => 'permit_empty|is_natural_no_zero|is_not_unique[users.id]'],
            'warranty_until' => ['label' => 'Assets.field.warranty', 'rules' => 'permit_empty|valid_date[Y-m-d H:i:s]'],
        ];
    }

    /**
     * The first validation error of the last insert()/update(), or ''.
     */
    public function firstError(): string
    {
        return (string) (array_values($this->errors())[0] ?? '');
    }

    /**
     * $value trimmed and cut to the column's size.
     */
    public static function fit(string $field, string $value): string
    {
        return mb_substr(trim($value), 0, self::MAX[$field] ?? 255);
    }
}
