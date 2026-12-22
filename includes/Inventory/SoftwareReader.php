<?php

namespace RRZE\MsmNetwork\Inventory;

defined('ABSPATH') || exit;

/**
 * Reads the installed software of this network (SoftwareSource). The
 * WordPress implementation is WordPressSoftwareReader; the standalone tests
 * use a reader with fixed values per simulated network.
 */
interface SoftwareReader {
    public function wordpress(): string;

    public function php(): string;

    /** Server of the database, e.g. "10.11.6-MariaDB". */
    public function database(): string;

    /** @return array<string, array{name: string, version: string}> plugin file => header */
    public function plugins(): array;

    /** @return list<string> plugin files active on the whole network */
    public function networkPlugins(): array;

    /** @return array<string, array{name: string, version: string}> file => header */
    public function muPlugins(): array;

    /** @return array<string, array{name: string, version: string, parent: string, network: bool}> stylesheet => theme */
    public function themes(): array;
}
