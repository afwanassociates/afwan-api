<?php

namespace App\Enums;

/**
 * How a cash-in-hand payment reached the payee (user, 2026-12-24): handed over, deposited
 * at the counter into their bank account, or sent from a mobile banking agent to their
 * number. Each one takes the money from our cash only; our bank and wallet are not touched.
 */
enum CashHandover: string
{
    case Handed = 'handed';
    case BankDeposit = 'bank_deposit';
    case MobileSend = 'mobile_send';

    public function label(): string
    {
        return match ($this) {
            self::Handed => 'Handed over',
            self::BankDeposit => 'Deposited to their bank',
            self::MobileSend => 'Sent by mobile banking',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
