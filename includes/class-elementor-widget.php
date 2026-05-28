<?php
/**
 * GrowthAI Chat — Elementor Widget
 *
 * Registers a native Elementor widget that lets users
 * drag-and-drop an AI chat agent into any page.
 *
 * @package GrowthAI_Chat
 * @since 2.0.1
 */

if (!defined('ABSPATH')) {
    exit;
}

class GrowthAI_Elementor {

    public function __construct() {
        add_action('elementor/widgets/register', [$this, 'register_widget']);
        add_action('elementor/elements/categories_registered', [$this, 'register_category']);
    }

    public function register_category( $elements_manager ): void {
        $elements_manager->add_category('growthai', [
            'title' => 'GrowthAI',
            'icon'  => 'eicon-comments',
        ]);
    }

    public function register_widget( $widgets_manager ): void {
        require_once __DIR__ . '/elementor/widget-chat.php';
        $widgets_manager->register(new GrowthAI_Elementor_Chat_Widget());
    }
}
