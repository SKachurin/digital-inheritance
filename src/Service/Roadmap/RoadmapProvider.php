<?php

declare(strict_types=1);

namespace App\Service\Roadmap;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Yaml\Yaml;

final class RoadmapProvider
{
    private const LOCALES = ['en', 'es', 'ru'];
    private readonly string $directory;

    public function __construct(KernelInterface $kernel)
    {
        $this->directory = $kernel->getProjectDir() . '/content/roadmap';
    }

    public function getRoadmap(string $locale): array
    {
        $this->validateLocale($locale);
        return $this->withLock(LOCK_SH, function () use ($locale): array {
            $files = $this->readAll();
            $data = $files[$locale];
            $totals = $this->aggregate($files);
            foreach ($data['features'] as &$feature) {
                $feature['votes'] = $totals[$feature['id']];
            }
            unset($feature);
            return $data;
        });
    }

    public function getTotals(): array
    {
        return $this->withLock(LOCK_SH, fn (): array => $this->aggregate($this->readAll()));
    }

    public function vote(string $locale, string $featureId): array
    {
        $this->validateLocale($locale);
        return $this->withLock(LOCK_EX, function () use ($locale, $featureId): array {
            $files = $this->readAll();
            $found = false;
            foreach ($files[$locale]['features'] as &$feature) {
                if ($feature['id'] === $featureId) {
                    ++$feature['votes'];
                    $found = true;
                    break;
                }
            }
            unset($feature);
            if (!$found) {
                throw new \InvalidArgumentException('Unknown feature.');
            }
            // Validate and aggregate before committing; all reads use the same lock.
            $totals = $this->aggregate($files);
            (new Filesystem())->dumpFile(
                $this->directory . '/' . $locale . '.yaml',
                Yaml::dump($files[$locale], 8, 2)
            );
            return $totals;
        });
    }

    private function readAll(): array
    {
        $files = [];
        foreach (self::LOCALES as $locale) {
            $data = Yaml::parseFile($this->directory . '/' . $locale . '.yaml');
            if (!is_array($data) || !isset($data['ui'], $data['timeline'], $data['features']) || !is_array($data['features'])) {
                throw new \RuntimeException('Invalid roadmap file.');
            }
            $seen = [];
            foreach ($data['features'] as $feature) {
                if (!is_string($feature['id'] ?? null) || isset($seen[$feature['id']]) || !is_int($feature['votes'] ?? null) || $feature['votes'] < 0) {
                    throw new \RuntimeException('Invalid roadmap feature.');
                }
                $seen[$feature['id']] = true;
            }
            $files[$locale] = $data;
        }
        $expected = array_column($files['en']['features'], 'id');
        sort($expected);
        foreach ($files as $data) {
            $ids = array_column($data['features'], 'id');
            sort($ids);
            if ($ids !== $expected) {
                throw new \RuntimeException('Roadmap feature IDs differ between locales.');
            }
        }
        return $files;
    }

    private function aggregate(array $files): array
    {
        $totals = [];
        foreach ($files as $data) {
            foreach ($data['features'] as $feature) {
                $id = $feature['id'];
                $totals[$id] = ($totals[$id] ?? 0) + $feature['votes'];
            }
        }
        return $totals;
    }

    private function validateLocale(string $locale): void
    {
        if (!in_array($locale, self::LOCALES, true)) {
            throw new \InvalidArgumentException('Unsupported locale.');
        }
    }

    private function withLock(int $mode, callable $callback): array
    {
        // Lock a separate, stable file: YAML files are atomically replaced on write.
        $handle = fopen($this->directory . '/.votes.lock', 'c');
        if ($handle === false) {
            throw new \RuntimeException('Cannot open roadmap lock.');
        }
        try {
            if (!flock($handle, $mode)) {
                throw new \RuntimeException('Cannot lock roadmap.');
            }
            return $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}