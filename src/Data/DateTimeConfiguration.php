<?php

namespace Cube\Data;

use Cube\Env\Configuration\ConfigurationElement;

class DateTimeConfiguration extends ConfigurationElement
{
    public const RFC3339_FORMATS = [DATE_ATOM, DATE_RFC3339_EXTENDED];

    /**
     * @param string $outputFormat How a date with a time is written in a model's `toArray()` and a JSON response, as `DateTimeInterface::format()` reads it
     */
    public function __construct(
        public readonly string $outputFormat = DATE_ATOM,
        public readonly ?string $timezone = null,
        public readonly ?string $storageTimezone = 'UTC',
    ) {}

    public function getStorageTimezone(): \DateTimeZone
    {
        return new \DateTimeZone($this->storageTimezone ?? date_default_timezone_get());
    }

    public function applyTimezone(): void
    {
        if (null === $this->timezone)
            return;
        if (!in_array($this->timezone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true))
            throw new \InvalidArgumentException("DateTimeConfiguration timezone must be a timezone identifier such as [Europe/Paris], got [{$this->timezone}]");

        date_default_timezone_set($this->timezone);
    }

    public function isRfc3339(): bool
    {
        return in_array($this->outputFormat, self::RFC3339_FORMATS, true);
    }
}
