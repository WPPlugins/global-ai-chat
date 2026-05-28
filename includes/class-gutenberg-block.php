<?php
/**
 * GrowthAI Chat — Gutenberg Block
 *
 * Registers a native Gutenberg block for the chat widget.
 *
 * @package GrowthAI_Chat
 * @since 2.0.1
 */

if (!defined('ABSPATH')) {
    exit;
}

class GrowthAI_Gutenberg {

    public function __construct() {
        add_action('init', [$this, 'register_block']);
        add_action('enqueue_block_editor_assets', [$this, 'enqueue_editor_assets']);
    }

    public function register_block(): void {
        register_block_type('growthai/chat', [
            'render_callback' => [$this, 'render_block'],
            'attributes'      => [
                'width'           => ['type' => 'string',  'default' => '100%'],
                'height'          => ['type' => 'string',  'default' => '600px'],
                'chatColor'       => ['type' => 'string',  'default' => ''],
                'userBubbleColor' => ['type' => 'string',  'default' => ''],
                'bgColor'         => ['type' => 'string',  'default' => ''],
            ],
        ]);
    }

    public function enqueue_editor_assets(): void {
        wp_enqueue_script(
            'growthai-gutenberg-block',
            GROWTHAI_CHAT_PLUGIN_URL . 'admin/js/gutenberg-block.js',
            ['wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor'],
            GROWTHAI_CHAT_VERSION,
            true
        );

        wp_localize_script('growthai-gutenberg-block', 'growthaiBlock', [
            'hasShortcode' => GrowthAI_Extensions::feature_enabled('shortcode') ? '1' : '0',
        ]);
    }

    public function render_block( array $attributes ): string {
        $width  = sanitize_text_field($attributes['width'] ?? '100%');
        $height = sanitize_text_field($attributes['height'] ?? '600px');

        if (!GrowthAI_Frontend::should_render_chat()) {
            return '';
        }
        if (!GrowthAI_Extensions::feature_enabled('shortcode')) {
            return '';
        }

        // Color overrides via inline style
        $chat_color   = $attributes['chatColor'] ?? '';
        $bubble_color = $attributes['userBubbleColor'] ?? '';
        $bg_color     = $attributes['bgColor'] ?? '';

        // wp.org Guideline: deliver inline overrides through
        // wp_add_inline_style instead of echoing raw <style> tags.
        GrowthAI_Frontend::add_shortcode_color_overrides($chat_color, $bubble_color, $bg_color);

        $shortcode = sprintf(
            '[growthai_chat width="%s" height="%s"]',
            esc_attr($width),
            esc_attr($height)
        );

        // wp.org Guideline: render_callback output is echoed by core, so
        // run the shortcode's HTML through wp_kses_post() before returning.
        // The shortcode itself only emits an empty wrapper <div>, which
        // wp_kses_post passes unchanged.
        return wp_kses_post(do_shortcode($shortcode));
    }
}
