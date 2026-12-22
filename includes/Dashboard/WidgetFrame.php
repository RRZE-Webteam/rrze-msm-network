<?php

namespace RRZE\MsmNetwork\Dashboard;

use RRZE\MsmNetwork\Config;
use RRZE\MultisiteManager\Extension\WidgetInterface;

defined('ABSPATH') || exit;

/**
 * Puts the output of a widget of this plugin into the wrapper of the plugin
 * (SPEC: wrapper class based on the plugin slug, CSS scoped below it;
 * plugin review 22.12.2026). Everything else is passed on unchanged.
 */
final class WidgetFrame implements WidgetInterface {
    private WidgetInterface $widget;

    public function __construct(WidgetInterface $widget) {
        $this->widget = $widget;
    }

    /** All widgets of $widgets wrapped. */
    public static function wrapAll(array $widgets): array {
        $wrapped = [];
        $widget = null;

        foreach ($widgets as $widget) {
            $wrapped[] = $widget instanceof WidgetInterface && !$widget instanceof self ? new self($widget) : $widget;
        }

        return $wrapped;
    }

    /** The widget inside the frame. */
    public function getWidget(): WidgetInterface {
        return $this->widget;
    }

    public function getId(): string {
        return $this->widget->getId();
    }

    public function getTitle(): string {
        return $this->widget->getTitle();
    }

    public function getDescription(): string {
        return $this->widget->getDescription();
    }

    public function getAvailableWidths(): array {
        return $this->widget->getAvailableWidths();
    }

    public function getDefaultWidth(): string {
        return $this->widget->getDefaultWidth();
    }

    /** Markup of the widget (escaped there) inside the wrapper. */
    public function render(): string {
        return '<div class="' . esc_attr(Config::WRAPPER_CLASS) . '">' . $this->widget->render() . '</div>';
    }
}
