<?php

namespace App\Enums;

/**
 * An edit request for an approved cash entry: Requested (waits for the super admin) →
 * Granted (the team may edit) → Submitted (the draft waits for the super admin's approval)
 * → Approved (the draft replaced the entry). Declined closes it with nothing changed; a
 * submitted draft sent back is Granted again.
 */
enum EditRequestStatus: string
{
    case Requested = 'requested';
    case Granted = 'granted';
    case Submitted = 'submitted';
    case Approved = 'approved';
    case Declined = 'declined';

    public function label(): string
    {
        return match ($this) {
            self::Requested => 'Edit requested',
            self::Granted => 'Edit allowed',
            self::Submitted => 'Edit waiting approval',
            self::Approved => 'Edit approved',
            self::Declined => 'Edit declined',
        };
    }

    /**
     * Statuses of a request still open (one per entry at a time).
     *
     * @return list<string>
     */
    public static function open(): array
    {
        return [self::Requested->value, self::Granted->value, self::Submitted->value];
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
