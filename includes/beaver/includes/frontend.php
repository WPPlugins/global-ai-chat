<?php
/**
 * Beaver Builder — Frontend render for GrowthAI Chat module.
 *
 * @var object $module  The module instance.
 * @var object $settings The module settings.
 *
 * Wrapped in an IIFE so locals stay function-scoped (wp.org PCP flags
 * unprefixed top-level variables).
 */

if (!defined('ABSPATH')) {
    exit;
}

(function ($settings) {
    $growthai_agent_slug = $settings->agent ?? '';
    $growthai_width      = sanitize_text_field($settings->chat_width ?? '100%');
    $growthai_height     = sanitize_text_field($settings->chat_height ?? '600px');

    if (!GrowthAI_Frontend::should_render_chat()) {
        if (FLBuilderModel::is_builder_active()) {
            echo '<div style="padding:20px;background:#fef2f2;border:1px solid #fecaca;border-radius:8px;text-align:center;color:#991b1b;">';
            esc_html_e('Chat ainda nao configurado (chave OpenAI necessaria).', 'global-ai-chat');
            echo '</div>';
        }
        return;
    }

    // Free always enables shortcode — branch is reachable only when
    // an external (Pro) handler turns it off.
    if (!GrowthAI_Extensions::feature_enabled('shortcode')) {
        if (FLBuilderModel::is_builder_active()) {
            do_action('global_ai_chat_shortcode_disabled', 'beaver');
        }
        return;
    }

    $growthai_chat_color   = !empty($settings->chat_color) ? '#' . ltrim($settings->chat_color, '#') : '';
    $growthai_bubble_color = !empty($settings->user_bubble_color) ? '#' . ltrim($settings->user_bubble_color, '#') : '';
    $growthai_bg_color     = !empty($settings->bg_color) ? '#' . ltrim($settings->bg_color, '#') : '';

    GrowthAI_Frontend::add_shortcode_color_overrides($growthai_chat_color, $growthai_bubble_color, $growthai_bg_color);

    $growthai_shortcode = sprintf(
        '[growthai_chat agent="%s" width="%s" height="%s"]',
        esc_attr($growthai_agent_slug),
        esc_attr($growthai_width),
        esc_attr($growthai_height)
    );

    // wp.org Guideline: route shortcode output through wp_kses_post() to
    // make escaping explicit. Inner shortcode only emits an empty wrapper.
    echo wp_kses_post(do_shortcode($growthai_shortcode));
})($settings);
