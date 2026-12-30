<?php

namespace CoenJacobs\Mozart\Autoload;

use CoenJacobs\Mozart\Config\Package;

/**
 * Order eager loads independently of the order in which packages were copied.
 */
class FilesAutoloadSorter
{
    /** @var array<string, string[]> */
    private array $dependents = [];

    /** @var array<string, int> */
    private array $cachedWeights = [];

    /**
     * @param array<string, Package> $packages Moved packages keyed by name, including those without files.
     */
    public function __construct(array $packages)
    {
        // Visit dependents in a consistent order even when the graph contains cycles.
        ksort($packages);
        foreach ($packages as $name => $package) {
            foreach ($package->getDependencies() as $dependency) {
                $this->dependents[$dependency->getName()][] = $name;
            }
        }
    }

    /**
     * @param array<string, array<string, string>> $targets Destinations keyed by package and declaration.
     * @return string[]
     */
    public function sort(array $targets): array
    {
        // PHP's stable sort retains Composer's natural alphabetical order for equal weights.
        ksort($targets, SORT_NATURAL | SORT_FLAG_CASE);
        $weights = [];
        foreach (array_keys($targets) as $name) {
            $weights[$name] = $this->weight($name);
        }
        arsort($weights);

        $files = [];
        foreach (array_keys($weights) as $name) {
            // Aliases share a destination. Keep its first occurrence in load order.
            foreach ($targets[$name] as $target) {
                $files[$target] = true;
            }
        }

        return array_keys($files);
    }

    private function weight(string $name): int
    {
        if (isset($this->cachedWeights[$name])) {
            return $this->cachedWeights[$name];
        }

        // Like Composer, count each dependent and its dependents. Back edges contribute no further weight.
        $this->cachedWeights[$name] = 0;
        $weight = 0;
        foreach ($this->dependents[$name] ?? [] as $dependent) {
            $weight += 1 + $this->weight($dependent);
        }

        $this->cachedWeights[$name] = $weight;
        return $weight;
    }
}
