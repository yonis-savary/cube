<?php

namespace Cube\Tests\Units\Database;

use Cube\Data\Database\Database;
use Cube\Data\Database\Migration\Plan;
use Cube\Tests\Units\Database\Classes\Meeting;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
class StoredTimeTest extends TestCase
{
    use TestMultipleDrivers;

    protected string $timezone;

    protected function setUp(): void
    {
        $this->timezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Paris');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
    }

    protected function saveMeeting(Database $database, string $startsAt, ?int $follows = null): Meeting
    {
        Plan::forDatabase($database)->create('meeting', Meeting::fields());

        $meeting = new Meeting(['starts_at' => $startsAt, 'follows' => $follows]);
        $meeting->save($database);

        return $meeting;
    }

    #[DataProvider('getDatabases')]
    public function testATimeIsStoredInUtcAndReadInTheApplicationTimezone(Database $database)
    {
        $meeting = $this->saveMeeting($database, '2026-12-01 10:00:00');

        $this->assertEquals('2026-12-01 09:00:00', $database->query('SELECT starts_at FROM meeting')[0]['starts_at']);

        $read = Meeting::find($meeting->id, database: $database);
        $this->assertEquals('2026-12-01T10:00:00+01:00', $read->starts_at->format(DATE_ATOM));
        $this->assertEquals('Europe/Paris', $read->starts_at->getTimezone()->getName());
    }

    #[DataProvider('getDatabases')]
    public function testAJoinedRelationReadsItsTimeTheSameWay(Database $database)
    {
        $first = $this->saveMeeting($database, '2026-12-01 10:00:00');
        $second = new Meeting(['starts_at' => '2026-12-02 10:00:00', 'follows' => $first->id]);
        $second->save($database);

        $read = Meeting::find($second->id, ['_follows'], $database);

        $this->assertEquals('2026-12-01T10:00:00+01:00', $read->_follows->starts_at->format(DATE_ATOM));
    }

    #[DataProvider('getDatabases')]
    public function testSavingATimeReadBackKeepsItsValue(Database $database)
    {
        $meeting = $this->saveMeeting($database, '2026-12-01 10:00:00');

        $read = Meeting::find($meeting->id, database: $database);
        $read->save($database);

        $this->assertEquals('2026-12-01 09:00:00', $database->query('SELECT starts_at FROM meeting')[0]['starts_at']);
    }

    #[DataProvider('getDatabases')]
    public function testAWhereComparesInUtc(Database $database)
    {
        $this->saveMeeting($database, '2026-12-01 10:00:00');

        $this->assertCount(1, Meeting::select()->where('starts_at', new \DateTimeImmutable('2026-12-01 10:00:00'))->fetch($database));
        $this->assertCount(1, Meeting::select()->where('starts_at', new \DateTimeImmutable('2026-12-01T09:00:00Z'))->fetch($database));
    }
}
