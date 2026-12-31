<?php

declare(strict_types=1);

namespace Webgentic\Local\Cms;

use RuntimeException;

/**
 * The adapter list, in the order they are tried.
 *
 * Order is behaviour, not presentation: PlainPhp matches always, so it must be last, and
 * tests/Unit/DrupalAdapterTest.php asserts that it still is. A new adapter goes in front of it.
 */
final class Registry
{
    /** @var list<AdapterInterface> */
    private array $adapters;

    /** @param list<AdapterInterface>|null $adapters Override, for tests. */
    public function __construct(?array $adapters = null)
    {
        $this->adapters = $adapters ?? [
            new WordPress(),
            new Magento2(),
            new Drupal(),
            new PlainPhp(),
        ];
    }

    /** @return list<AdapterInterface> */
    public function all(): array
    {
        return $this->adapters;
    }

    /** The first adapter that recognises the site. Always one: PlainPhp matches any site. */
    public function detect(string $docRoot): AdapterInterface
    {
        foreach ($this->adapters as $adapter) {
            if ($adapter->detect($docRoot)) {
                return $adapter;
            }
        }

        return new PlainPhp();
    }

    /** @throws RuntimeException when no adapter has that id, naming the ids that do exist. */
    public function byId(string $id): AdapterInterface
    {
        foreach ($this->adapters as $adapter) {
            if ($adapter->id() === $id) {
                return $adapter;
            }
        }

        $known = array_map(static fn (AdapterInterface $a): string => $a->id(), $this->adapters);

        throw new RuntimeException(
            'Unknown CMS adapter "' . $id . '". Known adapters: ' . implode(', ', $known)
        );
    }
}
