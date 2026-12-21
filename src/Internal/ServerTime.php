<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Internal;

use DateTimeImmutable;
use DateTimeZone;

use function date_default_timezone_get;

/**
 * Doctrine's `datetime_immutable` columns hold a date and time without a zone, and are read back in the server's zone
 * (`date_default_timezone_get()`). A value in another zone has to be converted before it is stored or compared, or it
 * moves by the offset between the two (2.10.0). Stateless.
 *
 * @internal
 */
final class ServerTime
{
    /**
     * The same instant, expressed in the zone the database values are read in.
     */
    public static function of(DateTimeImmutable $instant): DateTimeImmutable
    {
        return $instant->setTimezone(new DateTimeZone(date_default_timezone_get()));
    }
}
