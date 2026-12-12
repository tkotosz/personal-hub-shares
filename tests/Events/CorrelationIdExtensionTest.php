<?php

declare(strict_types=1);

namespace App\Tests\Events;

use App\Events\CorrelationIdExtension;
use PersonalHub\Sdk\Correlation\CorrelationId;
use PHPUnit\Framework\TestCase;

final class CorrelationIdExtensionTest extends TestCase
{
    public function testRecordedEventsCarryTheRequestsCorrelationId(): void
    {
        $correlationId = new CorrelationId();
        $extension = new CorrelationIdExtension($correlationId);
        self::assertSame(['correlationid' => null], $extension->extensions());

        $correlationId->start('abc');

        self::assertSame(['correlationid' => 'abc'], $extension->extensions());
    }
}
