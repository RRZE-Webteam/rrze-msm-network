<?php
/**
 * Software reader with fixed values for the standalone tests
 * (SoftwareSource); one per simulated network.
 */
declare(strict_types=1);

use RRZE\MsmNetwork\Inventory\SoftwareReader;

/** Installed software of a simulated network; the values are set by a test. */
final class FixedSoftwareReader implements SoftwareReader {
    public string $wordpress = '7.2';
    public string $php = '8.3.6';
    public string $database = '10.11.6-MariaDB';
    public array $plugins = [];
    public array $networkPlugins = [];
    public array $muPlugins = [];
    public array $themes = [];

    public function wordpress(): string {
        return $this->wordpress;
    }

    public function php(): string {
        return $this->php;
    }

    public function database(): string {
        return $this->database;
    }

    public function plugins(): array {
        return $this->plugins;
    }

    public function networkPlugins(): array {
        return $this->networkPlugins;
    }

    public function muPlugins(): array {
        return $this->muPlugins;
    }

    public function themes(): array {
        return $this->themes;
    }
}
