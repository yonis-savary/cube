<?php

namespace Cube\Data\Models;

use Cube\Core\Autoloader;
use Cube\Data\Date;
use Cube\Data\DateTimeConfiguration;
use Cube\Utils\Utils;
use Cube\Web\Http\Rules\Param;
use Cube\Web\Http\Rules\Rule;

class ModelField
{
    public const FLAG_GENERATED = 0b0000_0001;

    public const STRING = 'STRING';
    public const INTEGER = 'INTEGER';
    public const FLOAT = 'FLOAT';
    public const BOOLEAN = 'BOOLEAN';
    public const DECIMAL = 'DECIMAL';
    public const DATE = 'DATE';
    public const DATETIME = 'DATETIME';
    public const TIMESTAMP = 'TIMESTAMP';
    public const JSON = 'JSON';
    public const JSONB = 'JSONB';

    public const JSON_ENCODE_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;

    public const ON_DELETE_CASCADE = 'cascade';
    public const ON_DELETE_SET_NULL = 'set_null';

    public const ALLOWED_TYPES = [
        self::STRING,
        self::INTEGER,
        self::FLOAT,
        self::BOOLEAN,
        self::DECIMAL,
        self::DATE,
        self::DATETIME,
        self::TIMESTAMP,
        self::JSON,
        self::JSONB,
    ];

    public string $type = self::STRING;
    public bool $nullable = true;
    public bool $hasDefault = false;
    public mixed $default = null;
    /** `$default` is a SQL expression (`CURRENT_TIMESTAMP`), written as is rather than bound as a value */
    public bool $defaultIsExpression = false;

    public int $flags = 0;

    public bool $isPrimaryKey = false;

    public Model|string|null $referenceModel = null;
    public ?string $referenceField = null;
    public ?string $onDeleteBehavior = null;

    public bool $autoIncrement = false;
    public ?int $maximumLength = null;

    public ?int $decimalMaximumDigits = null;
    public ?int $decimalDigitsToTheRight = null;

    public ?bool $isUnique = null;

    public static function string(string $name, ?int $maximumLength = null)
    {
        return (new self($name))->type(self::STRING)->maximumLength($maximumLength);
    }

    public static function id(string $name = 'id')
    {
        return static::integer($name)->autoIncrement()->primaryKey();
    }

    public static function integer(string $name)
    {
        return (new self($name))->type(self::INTEGER);
    }

    public static function float(string $name)
    {
        return (new self($name))->type(self::FLOAT);
    }

    public static function boolean(string $name)
    {
        return (new self($name))->type(self::BOOLEAN);
    }

    public static function decimal(string $name, ?int $maxiumDigits = null, ?int $precisionToTheRight = null)
    {
        return (new self($name))->type(self::DECIMAL)->precision($maxiumDigits, $precisionToTheRight);
    }

    public static function date(string $name)
    {
        return (new self($name))->type(self::DATE);
    }

    public static function datetime(string $name)
    {
        return (new self($name))->type(self::DATETIME);
    }

    public static function timestamp(string $name)
    {
        return (new self($name))->type(self::TIMESTAMP);
    }

    public static function json(string $name): self
    {
        return (new self($name))->type(self::JSON);
    }

    public static function jsonb(string $name): self
    {
        return (new self($name))->type(self::JSONB);
    }

    public function __construct(
        public string $name
    ) {}

    public function primaryKey(bool $isPrimaryKey = true): self
    {
        $this->isPrimaryKey = $isPrimaryKey;
        $this->notNull();
        return $this;
    }

    public function unique(): self
    {
        $this->isUnique = true;
        return $this;
    }

    public function type(string $type): self
    {
        if (!in_array($type, self::ALLOWED_TYPES)) {
            throw new \InvalidArgumentException('Model field $type must be in '.join(', ', self::ALLOWED_TYPES));
        }

        $this->type = $type;

        return $this;
    }

    /**
     * @param ?int $m Maximum number of digit
     * @param ?int $d Digits to the right of the decimal point
     */
    public function precision(?int $m = null, ?int $d = null): self
    {
        $m ??= 10;
        $d ??= 5;

        if ($d > $m)
            throw new \Exception('Decimal precision to the right (d) cannot exceed the maximum number of digit (m)');

        $this->decimalMaximumDigits = $m;
        $this->decimalDigitsToTheRight = $d;
        return $this;
    }

    public function generated(): self
    {
        $this->flags |= self::FLAG_GENERATED;
        return $this;
    }

    public function isGenerated(): bool
    {
        return Utils::valueHasFlag($this->flags, self::FLAG_GENERATED);
    }

    public function autoIncrement(): self
    {
        $this->autoIncrement = true;

        return $this;
    }

    public function nullable(bool $nullable = true): self
    {
        $this->nullable = $nullable;

        return $this;
    }

    public function notNull(): self
    {
        return $this->nullable(false);
    }

    public function maximumLength(?int $maximumLength = null): self
    {
        $this->maximumLength = $maximumLength;
        return $this;
    }

    public function default(mixed $defaultValue): self
    {
        $this->default = $defaultValue;
        $this->hasDefault = true;
        $this->defaultIsExpression = false;

        return $this;
    }

    /**
     * A default computed by the database, such as `CURRENT_TIMESTAMP`. The expression is written as is
     * in the `DEFAULT` clause : wrap anything other than a keyword in parentheses, as MySQL and SQLite
     * require. Unlike a `generated()` field, the field stays writable : the default only fills a row
     * inserted without it.
     */
    public function defaultExpression(string $expression): self
    {
        $this->default = $expression;
        $this->hasDefault = true;
        $this->defaultIsExpression = true;

        return $this;
    }

    public function hasDefault(bool $hasDefault = true): self
    {
        $this->hasDefault = $hasDefault;

        return $this;
    }

    public function references(string $modelOrTable, string $field): self
    {
        $this->referenceModel = $modelOrTable;
        $this->referenceField = $field;

        return $this;
    }

    public function getReferenceTable(): ?string
    {
        if (!$this->referenceModel)
            return null;
        return Autoloader::extends($this->referenceModel, Model::class)
            ? $this->referenceModel::table()
            : $this->referenceModel;
    }

    public function onDeleteCascade(): self
    {
        $this->onDeleteBehavior = self::ON_DELETE_CASCADE;
        return $this;
    }

    public function onDeleteSetNull(): self
    {
        $this->onDeleteBehavior = self::ON_DELETE_SET_NULL;
        return $this;
    }

    public function hasReference(): bool
    {
        return $this->referenceModel && $this->referenceField;
    }

    public function isInsertable(): bool
    {
        return true;
    }

    protected function getDefaultPHPExpression(): string
    {
        return match (true) {
            !$this->hasDefault => '->hasDefault(false)',
            $this->defaultIsExpression => '->defaultExpression('.var_export($this->default, true).')',
            default => '->default('.var_export($this->default, true).')',
        };
    }

    public function toPHPExpression(): string
    {
        return
            "(new ModelField('".$this->name."'))"
            ."->type('".$this->type."')"
            .($this->isPrimaryKey ? '->primaryKey()' : '')
            .($this->autoIncrement ? '->autoIncrement()' : '')
            .(($this->nullable && !$this->autoIncrement) ? '->nullable()' : '->notNull()')
            .($this->isUnique ? '->unique()' : '')
            .$this->getDefaultPHPExpression()
            .($this->referenceModel ? '->references('.$this->referenceModel."::class,'".$this->referenceField."')" : '')
            .(self::ON_DELETE_CASCADE === $this->onDeleteBehavior ? '->onDeleteCascade()' : '')
            .(self::ON_DELETE_SET_NULL === $this->onDeleteBehavior ? '->onDeleteSetNull()' : '')
            .($this->isGenerated() ? '->generated()' : '')
            .($this->maximumLength ? '->maximumLength('.$this->maximumLength.')' : '')
            .(null !== $this->decimalMaximumDigits
                ? '->precision('.$this->decimalMaximumDigits.', '.$this->decimalDigitsToTheRight.')'
                : '');
    }

    public function parse(mixed $value): mixed
    {
        if (null === $value) {
            return null;
        }
        if ($this->holdsADate())
            return $this->toDateValue($value);
        switch ($this->type) {
            case self::INTEGER:
                return (int) $value;
            case self::FLOAT:
                return (float) $value;
            case self::BOOLEAN:
                return strtolower((string) $value) |> in_array(?, ['1', 'true', 't', 'y', 'yes', 'on']);
            default:
                return $value;
        }
    }

    public function fromStorage(mixed $value): mixed
    {
        if (null === $value)
            return null;
        if ($this->holdsJson())
            return json_decode((string) $value, true, flags: JSON_THROW_ON_ERROR);
        if ($this->holdsATime() && is_string($value))
            return self::fromStoredTime($value);
        return $this->parse($value);
    }

    public function isConvertedFromStorage(): bool
    {
        return $this->holdsJson() || $this->holdsATime();
    }

    public function format(mixed $value): mixed
    {
        if ($this->holdsJson())
            return null === $value ? null : json_encode($value, self::JSON_ENCODE_FLAGS);
        if (self::BOOLEAN === $this->type)
            return $this->parse($value);
        if ($this->holdsATime() && is_string($value) && preg_match(Param::RFC3339_DATE_TIME, $value))
            $value = new \DateTimeImmutable($value);
        if (!$value instanceof \DateTimeInterface) {
            return $value;
        }

        return self::DATE === $this->type
            ? $value->format(Date::FORMAT)
            : self::toStoredTime($value);
    }

    public static function toStoredTime(\DateTimeInterface $value, ?DateTimeConfiguration $configuration = null): string
    {
        $configuration ??= DateTimeConfiguration::resolve();

        return \DateTimeImmutable::createFromInterface($value)
            ->setTimezone($configuration->getStorageTimezone())
            ->format('Y-m-d H:i:s')
        ;
    }

    public static function fromStoredTime(string $value, ?DateTimeConfiguration $configuration = null): \DateTimeImmutable
    {
        $configuration ??= DateTimeConfiguration::resolve();

        return new \DateTimeImmutable($value, $configuration->getStorageTimezone())
            ->setTimezone(new \DateTimeZone(date_default_timezone_get()))
        ;
    }

    public function toOutput(mixed $value, ?string $dateTimeFormat = null): mixed
    {
        if ($this->holdsJson())
            return $value;
        if (!$this->holdsATime() || null === $value)
            return $this->format($value);
        $dateTimeFormat ??= DateTimeConfiguration::resolve()->outputFormat;

        $date = $value instanceof \DateTimeInterface ? $value : new \DateTime($value);

        return $date->format($dateTimeFormat);
    }

    public function toResponseRule(?DateTimeConfiguration $configuration = null): Rule
    {
        if (!$this->holdsATime())
            return $this->toRule();
        $configuration ??= DateTimeConfiguration::resolve();

        $rule = Param::string(false, $this->nullable);

        return $configuration->isRfc3339()
            ? $rule->withMetadata([Rule::META_FORMAT => 'date-time'])
            : $rule;
    }

    public function holdsATime(): bool
    {
        return in_array($this->type, [self::DATETIME, self::TIMESTAMP], true);
    }

    public function holdsJson(): bool
    {
        return in_array($this->type, [self::JSON, self::JSONB], true);
    }

    public function holdsADate(): bool
    {
        return self::DATE === $this->type || $this->holdsATime();
    }

    /**
     * @return \DateTimeImmutable A `Date` for a `DATE` field
     */
    protected function toDateValue(\DateTimeInterface|string $value): \DateTimeImmutable
    {
        $class = self::DATE === $this->type ? Date::class : \DateTimeImmutable::class;
        // Keeping the instance given : a model compares it to its original value to know what to save
        if ($value instanceof \DateTimeImmutable && $class === $value::class)
            return $value;
        return $value instanceof \DateTimeInterface
            ? $class::createFromInterface($value)
            : new $class($value);
    }

    public function toRule(?bool $forceNullable = null): Rule
    {
        $nullable = is_null($forceNullable) ? $this->nullable : $forceNullable;

        return match ($this->type) {
            self::STRING => Param::string(false, $nullable),
            self::INTEGER => Param::integer($nullable),
            self::FLOAT => Param::float($nullable),
            self::BOOLEAN => Param::boolean($nullable),
            self::DECIMAL => Param::string(true, $nullable),
            self::DATE => Param::date($nullable),
            self::DATETIME => Param::datetime($nullable),
            self::TIMESTAMP => Param::datetime($nullable),
            self::JSON, self::JSONB => (new Param($nullable))->withMetadata([Rule::META_TYPE => 'any']),
            default => Param::string(true, $nullable),
        };
    }
}
