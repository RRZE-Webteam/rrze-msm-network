<?php

namespace RRZE\MsmNetwork;

defined('ABSPATH') || exit;

/** Paths, URLs and header data of the plugin file. */
class Plugin {
    protected string $pluginFile;
    protected string $basename = '';
    protected string $directory = '';
    protected string $url = '';
    protected array $data = [];

    public function __construct(string $pluginFile) {
        $this->pluginFile = $pluginFile;
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }

    public function loaded(): void {
        $this->basename = plugin_basename($this->pluginFile);
        $this->directory = rtrim(plugin_dir_path($this->pluginFile), '/') . '/';
        $this->url = rtrim(plugin_dir_url($this->pluginFile), '/') . '/';
        $this->data = get_plugin_data($this->pluginFile, false, false);
    }

    public function getFile(): string {
        return $this->pluginFile;
    }

    public function getBasename(): string {
        return $this->basename;
    }

    /** Absolute path below the plugin directory. */
    public function getPath(string $path = ''): string {
        return $this->directory . ltrim($path, '/');
    }

    /** URL below the plugin directory. */
    public function getUrl(string $path = ''): string {
        return $this->url . ltrim($path, '/');
    }

    public function getVersion(): string {
        return (string)($this->data['Version'] ?? '');
    }

    /** Information page of the plugin (header "Plugin URI"). */
    public function getPluginUri(): string {
        return (string)($this->data['PluginURI'] ?? '');
    }
}
