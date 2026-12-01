<?php

namespace Cube\Tests\Units\Data;

use Cube\Data\DateTimeConfiguration;
use Cube\Env\Configuration;
use Cube\Event\Events\FrameworkLoaded;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
class DateTimeConfigurationTest extends TestCase
{
    protected string $timezone;

    protected function setUp(): void
    {
        $this->timezone = date_default_timezone_get();
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
    }

    public function testTheTimezoneBecomesTheDefaultOne()
    {
        (new DateTimeConfiguration(timezone: 'Asia/Tokyo'))->applyTimezone();

        $this->assertEquals('Asia/Tokyo', date_default_timezone_get());
    }

    public function testWithoutTimezoneTheDefaultOneIsKept()
    {
        (new DateTimeConfiguration())->applyTimezone();

        $this->assertEquals($this->timezone, date_default_timezone_get());
    }

    public function testAnUnknownTimezoneIsRefused()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('got [Europe/Lyon]');

        (new DateTimeConfiguration(timezone: 'Europe/Lyon'))->applyTimezone();
    }

    public function testTheConfiguredTimezoneIsAppliedWhenTheFrameworkLoads()
    {
        (new Configuration(new DateTimeConfiguration(timezone: 'America/Montreal')))->asGlobalInstance(
            fn () => (new FrameworkLoaded())->dispatch()
        );

        $this->assertEquals('America/Montreal', date_default_timezone_get());
    }
}
