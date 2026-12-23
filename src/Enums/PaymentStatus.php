<?php

declare(strict_types=1);

namespace Ivanange\Billing\Enums;

enum PaymentStatus: string
{
    use HasOptions;

    /** Recorded by a person, waiting for confirmation (maker-checker). */
    case Recorded = 'recorded';

    /** Started online (hosted checkout); waiting for the provider. No cover yet. */
    case Pending = 'pending';
    case Confirmed = 'confirmed';

    /**
     * The provider says it was paid, but the amount or currency differs or
     * cannot be read. No cover until staff accept it.
     */
    case AmountToCheck = 'amount_to_check';

    /** Declined, abandoned or never verified. No cover. */
    case Failed = 'failed';

    /** A refund was sent to the provider; blocks a second one. Cover is unchanged until it completes. */
    case Refunding = 'refunding';

    /** Money returned through the provider; its cover is void. */
    case Refunded = 'refunded';
    case Void = 'void';

    /**
     * Final states a provider callback can no longer change.
     *
     * @return list<self>
     */
    public static function settled(): array
    {
        return [self::Confirmed, self::Refunding, self::Refunded, self::Void];
    }

    protected static function translationKey(): string
    {
        return 'payment_status';
    }
}
