<?php

namespace App\Enums;

/**
 * Who a cash payment goes to: a party (client), an owner, or any other payee
 * typed by name (e.g. office rent) until the Expense module exists.
 */
enum PayeeType: string
{
    case Client = 'client';
    case Owner = 'owner';
    case Other = 'other';
    // A recruitment agent (App\Models\RecruitmentAgent): the company pays agents, never the other way.
    case Agent = 'agent';
    // A Malaysia agent (App\Models\MalaysiaAgent): the company pays them, part payments only.
    case MalaysiaAgent = 'malaysia_agent';

    public function label(): string
    {
        return match ($this) {
            self::Client => 'Party / Client',
            self::Owner => 'Owner',
            self::Other => 'Other',
            self::Agent => 'Recruitment Agent',
            self::MalaysiaAgent => 'Malaysia Agent',
        };
    }

    /**
     * The party type of the payee, or null for other payees.
     */
    public function partyType(): ?PartyType
    {
        return match ($this) {
            self::Client => PartyType::Client,
            self::Owner => PartyType::Owner,
            self::Other, self::Agent, self::MalaysiaAgent => null,
        };
    }

    /**
     * The payment types allowed for this payee.
     *
     * @return list<CashPaymentType>
     */
    public function paymentTypes(): array
    {
        return match ($this) {
            // The company lends an owner money (an owner loan); owners do not draw
            // money out of capital.
            self::Client => [CashPaymentType::Refund],
            self::Owner => [CashPaymentType::OwnerLoan],
            self::Other => [CashPaymentType::Expense],
            self::Agent => [CashPaymentType::AgentPayment],
            self::MalaysiaAgent => [CashPaymentType::MalaysiaAgentPayment],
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
