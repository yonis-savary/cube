<?php

namespace Cube\Env;

use Composer\InstalledVersions;
use Cube\Core\Component;
use Cube\Env\Cache\CacheConfiguration;
use Cube\Env\Cache\LocalDiskCache\LocalDiskCache;
use Cube\Env\Configuration\ConfigurationElement;
use Cube\Env\Configuration\GenericElement;
use Cube\Env\Configuration\Import;
use Cube\Utils\Path;

class Configuration
{
    use Component;

    public const DEFAULT_IDENTIFIER = 'cube-default';

    /** @var array<string,GenericElement> */
    protected array $generics = [];

    /** @var array<string,ConfigurationElement> */
    protected array $classElements = [];

    protected ?string $identifier = null;

    public function __construct(ConfigurationElement ...$elements)
    {
        foreach ($elements as $element) {
            $this->add($element);
        }
    }

    public static function getDefaultInstance(): static
    {
        $instance = (new static())->identify(self::getDefaultIdentifier());

        return $instance->loadFromCache()
            ? $instance
            : static::fromProjectFile();
    }

    public static function fromProjectFile(): static
    {
        $instance = new static();
        $instance->identify(self::getDefaultIdentifier());

        $file = Path::relative('cube.php');
        if (is_file($file))
            $instance->loadFile($file);

        return $instance;
    }

    public static function getDefaultIdentifier(): string
    {
        // Elements cached by another Cube version may lack the properties their classes gained since
        $cubeVersion = InstalledVersions::getReference('yonis-savary/cube') ?? InstalledVersions::getPrettyVersion('yonis-savary/cube');

        return self::DEFAULT_IDENTIFIER.'-'.md5((string) $cubeVersion);
    }

    public static function getDefaultConfigurationCache(): Cache
    {
        return new Cache(
            new CacheConfiguration(
                new LocalDiskCache(Storage::getInstance()->child('cube/configuration'))
            )
        );
    }

    public function identify(string $newIdentifier): self
    {
        $this->identifier = $newIdentifier;

        return $this;
    }

    public function addFromImport(Import $element): self
    {
        foreach ($element->getElements() as $sub) {
            $this->add($sub);
        }

        return $this;
    }

    public function add(ConfigurationElement $element): self
    {
        if ($element instanceof GenericElement) {
            $this->generics[$element->getName()] = $element;
        } elseif ($element instanceof Import) {
            $this->addFromImport($element);
        } else {
            $this->classElements[$element->getName()] = $element;
        }

        return $this;
    }

    public function loadFile(string $fileToLoad): void
    {
        if (!is_file($fileToLoad)) {
            throw new \RuntimeException("Configuration file [{$fileToLoad}] does not exist");
        }

        $return = include $fileToLoad;

        if (!is_array($return)) {
            throw new \RuntimeException(sprintf('Returned value from configuration file must be an array, %s returned', gettype($return)));
        }

        foreach ($return as $element) {
            if (!$element instanceof ConfigurationElement) {
                throw new \Exception(sprintf('Returned values from a configuration file must extends ConfigurationElement, found '.gettype($element).' element'));
            }

            $this->add($element);
        }
    }

    /**
     * @template TClass of ConfigurationElement
     *
     * @param class-string<TClass> $class
     *
     * @return TClass
     */
    public function resolve(string $class, mixed $default = null): mixed
    {
        return $this->classElements[$class] ?? $default;
    }

    public function resolveGeneric(string $class, mixed $default = null): mixed
    {
        if ($existing = $this->generics[$class] ?? false) {
            return $existing->getValue();
        }

        return $default;
    }

    public function loadFromCache(?Cache $cache = null): bool
    {
        if (!$this->identifier) {
            throw new \InvalidArgumentException('Please use Configuration->identify() before loading it from cache');
        }

        $cache ??= self::getDefaultConfigurationCache();

        if (!$cache->has($this->identifier)) {
            return false;
        }

        list($this->generics, $this->classElements) = $cache->get($this->identifier, []);

        return true;
    }

    public function putToCache(?Cache $cache = null): void
    {
        if (!$this->identifier) {
            throw new \InvalidArgumentException('Please use Configuration->identify() before putting it to cache');
        }

        $cache ??= self::getDefaultConfigurationCache();
        $cache->set($this->identifier, [$this->generics, $this->classElements], Cache::PERMANENT);
    }

    public function removeFromCache(?Cache $cache = null): void
    {
        if (!$this->identifier) {
            throw new \InvalidArgumentException('Please use Configuration->identify() before removing it from cache');
        }

        $cache ??= self::getDefaultConfigurationCache();
        $cache->delete($this->identifier);
    }
}
