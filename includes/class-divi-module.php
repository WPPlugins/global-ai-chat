<?php
/**
 * GrowthAI Chat — Divi Builder Module
 *
 * Registers a native Divi module that lets users
 * drag-and-drop an AI chat agent into any page.
 *
 * @package GrowthAI_Chat
 * @since 2.0.1
 */

if (!defined('ABSPATH')) {
    exit;
}

class GrowthAI_Divi {

    public function __construct() {
        add_action('et_builder_ready', [$this, 'register_module']);
    }

    public function register_module(): void {
        if (!class_exists('ET_Builder_Module')) {
            return;
        }
        require_once __DIR__ . '/divi/module-chat.php';
    }
}
