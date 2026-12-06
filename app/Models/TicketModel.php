<?php

declare(strict_types=1);

namespace App\Models;

use App\Libraries\TicketValues;
use CodeIgniter\Model;
use InvalidArgumentException;

/**
 * The `tickets` table.
 *
 * Its validation rules are what a ticket row must satisfy whoever writes it:
 * status, priority and type from their closed lists and the source from the
 * sources a row may carry (all taken from App\Libraries\TicketValues, so the
 * lists exist once), and every text within its column. Writes go through
 * insert()/update(), which check the fields being written (an update checks
 * only the fields it sets).
 *
 * Which category a person may pick is narrower and depends on the moment (a
 * new ticket: an active category; an edit: an active one or the one it has),
 * so that is checked where the choice is made, with TicketValues::allowed()
 * / allowedFor(). Here a category only has to be present and fit the column:
 * rows raised by the system legitimately carry a category that has since
 * been deactivated (a template's, or the closed ticket an email follows up).
 *
 * Callers check their input first and say what is wrong in their own words;
 * the model is the last check before the database. insertChecked() and
 * updateChecked() throw when it refuses, for callers whose values a refusal
 * would mean a bug in.
 */
class TicketModel extends Model
{
    /**
     * Column sizes (characters).
     */
    public const SUBJECT_MAX = 255;

    public const CATEGORY_MAX = 40;
    public const SOURCE_MAX   = 20;
    public const SITE_MAX     = 60;
    public const CODE_MAX     = 12;

    protected $table         = 'tickets';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';
    protected $allowedFields = [
        'code', 'subject', 'requester_id', 'agent_id', 'group_id', 'status', 'priority', 'type', 'category', 'source',
        'site', 'tags', 'escalated', 'csat_score', 'csat_comment', 'csat_token', 'csat_rated_at', 'fr_due', 'res_due',
        'responded_at', 'resolved_at', 'created_at', 'updated_at', 'problem_id', 'reopen_count', 'paused_seconds',
        'paused_at', 'change_id',
    ];
    protected $validationMessages = [
        'code'         => ['required' => 'Tickets.validation.code', 'max_length' => 'Tickets.validation.code'],
        'subject'      => ['required' => 'Tickets.validation.subjectRequired', 'max_length' => 'Tickets.validation.tooLong'],
        'requester_id' => ['required' => 'Tickets.validation.requester', 'is_natural_no_zero' => 'Tickets.validation.requester'],
        'agent_id'     => ['is_natural_no_zero' => 'Tickets.validation.agent'],
        'group_id'     => ['required' => 'Tickets.validation.group', 'is_natural_no_zero' => 'Tickets.validation.group'],
        'status'       => ['required' => 'Tickets.validation.status', 'in_list' => 'Tickets.validation.status'],
        'priority'     => ['required' => 'Tickets.validation.priority', 'in_list' => 'Tickets.validation.priority'],
        'type'         => ['required' => 'Tickets.validation.type', 'in_list' => 'Tickets.validation.type'],
        'category'     => ['required' => 'Tickets.validation.categoryRequired', 'max_length' => 'Tickets.validation.tooLong'],
        'source'       => ['required' => 'Tickets.validation.source', 'in_list' => 'Tickets.validation.source'],
        'site'         => ['max_length' => 'Tickets.validation.tooLong'],
        'escalated'    => ['in_list' => 'Tickets.validation.escalated'],
        'csat_score'   => ['in_list' => 'Tickets.validation.csatScore'],
    ];

    protected function initialize(): void
    {
        // Built here rather than declared: the lists come from TicketValues.
        $this->validationRules = self::rules();
    }

    /**
     * The validation rules (see the class comment).
     *
     * @return array<string, array{label: string, rules: string}>
     */
    public static function rules(): array
    {
        $inList = static fn (string $field): string => 'in_list[' . implode(',', TicketValues::allowed($field)) . ']';

        return [
            'code'         => ['label' => 'Tickets.validation.label.code', 'rules' => 'required|max_length[' . self::CODE_MAX . ']'],
            'subject'      => ['label' => 'Tickets.validation.label.subject', 'rules' => 'required|max_length[' . self::SUBJECT_MAX . ']'],
            'requester_id' => ['label' => 'Tickets.field.requester', 'rules' => 'required|is_natural_no_zero'],
            'agent_id'     => ['label' => 'Tickets.field.assignee', 'rules' => 'permit_empty|is_natural_no_zero'],
            'group_id'     => ['label' => 'Tickets.field.group', 'rules' => 'required|is_natural_no_zero'],
            'status'       => ['label' => 'Tickets.field.status', 'rules' => 'required|' . $inList('status')],
            'priority'     => ['label' => 'Tickets.field.priority', 'rules' => 'required|' . $inList('priority')],
            'type'         => ['label' => 'Tickets.field.type', 'rules' => 'required|' . $inList('type')],
            'category'     => ['label' => 'Tickets.field.category', 'rules' => 'required|max_length[' . self::CATEGORY_MAX . ']'],
            'source'       => ['label' => 'Tickets.field.source', 'rules' => 'required|max_length[' . self::SOURCE_MAX . ']|' . $inList('stored_source')],
            'site'         => ['label' => 'Tickets.validation.label.site', 'rules' => 'permit_empty|max_length[' . self::SITE_MAX . ']'],
            'escalated'    => ['label' => 'Tickets.validation.label.escalated', 'rules' => 'in_list[0,1]'],
            'csat_score'   => ['label' => 'Tickets.validation.label.csatScore', 'rules' => 'permit_empty|in_list[1,2,3,4,5]'],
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
     * Insert a full ticket row and return its id; throws when the row is refused.
     */
    public function insertChecked(array $row): int
    {
        $id = $this->insert($row);
        if ($id === false) {
            throw new InvalidArgumentException('Ticket not saved: ' . implode('; ', $this->errors()));
        }

        return (int) $id;
    }

    /**
     * Update one or more tickets; throws when the values are refused (nothing is written then).
     *
     * @param int|list<int> $id
     */
    public function updateChecked(array|int $id, array $row): void
    {
        $this->assertValid($row);
        $this->update($id, $row);
    }

    /**
     * Throw unless $row (a partial row: only its fields are checked) passes the rules.
     */
    public function assertValid(array $row): void
    {
        if (! $this->validate($row)) {
            throw new InvalidArgumentException('Ticket not saved: ' . implode('; ', $this->errors()));
        }
    }
}
