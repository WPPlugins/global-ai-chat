<?php
/**
 * GrowthAI Chat — WPBakery (Visual Composer) Element
 *
 * @package GrowthAI_Chat
 * @since 2.0.1
 */

if (!defined('ABSPATH')) {
    exit;
}

class GrowthAI_WPBakery {

    public function __construct() {
        add_action('vc_before_init', [$this, 'register_element']);
    }

    public function register_element(): void {
        if (!function_exists('vc_map')) {
            return;
        }

        vc_map([
            'name'        => 'Global AI Chat',
            'base'        => 'growthai_chat_vc',
            'icon'        => GROWTHAI_CHAT_PLUGIN_URL . 'admin/icons/chat-bubble.svg',
            'category'    => 'GrowthAI',
            'description' => __('Chat com IA no seu site.', 'global-ai-chat'),
            'params'      => [
                [
                    'type'        => 'textfield',
                    'heading'     => __('Largura', 'global-ai-chat'),
                    'param_name'  => 'width',
                    'value'       => '100%',
                    'description' => __('Aceita %, px, vw. Exemplo: 70%, 600px.', 'global-ai-chat'),
                    'group'       => __('Agente de IA', 'global-ai-chat'),
                ],
                [
                    'type'        => 'textfield',
                    'heading'     => __('Altura', 'global-ai-chat'),
                    'param_name'  => 'height',
                    'value'       => '600px',
                    'description' => __('Aceita px, vh. Exemplo: 600px, 80vh.', 'global-ai-chat'),
                    'group'       => __('Agente de IA', 'global-ai-chat'),
                ],
                [
                    'type'        => 'colorpicker',
                    'heading'     => __('Cor principal (header e botao)', 'global-ai-chat'),
                    'param_name'  => 'chat_color',
                    'description' => __('Deixe vazio para usar as cores do agente.', 'global-ai-chat'),
                    'group'       => __('Cores', 'global-ai-chat'),
                ],
                [
                    'type'        => 'colorpicker',
                    'heading'     => __('Cor do balao do utilizador', 'global-ai-chat'),
                    'param_name'  => 'user_bubble_color',
                    'group'       => __('Cores', 'global-ai-chat'),
                ],
                [
                    'type'        => 'colorpicker',
                    'heading'     => __('Cor de fundo do chat', 'global-ai-chat'),
                    'param_name'  => 'bg_color',
                    'group'       => __('Cores', 'global-ai-chat'),
                ],
            ],
        ]);

        add_shortcode('growthai_chat_vc', [$this, 'render']);
    }

    public function render( $atts ): string {
        $atts = shortcode_atts([
            'width'             => '100%',
            'height'            => '600px',
            'chat_color'        => '',
            'user_bubble_color' => '',
            'bg_color'          => '',
        ], $atts, 'growthai_chat_vc');

        if (!GrowthAI_Frontend::should_render_chat()) {
            return '';
        }
        if (!GrowthAI_Extensions::feature_enabled('shortcode')) {
            // Free always enables shortcode — branch is reachable only when
            // an external (Pro) handler turns it off. Pro can opt into
            // rendering its own message via this action.
            if (function_exists('vc_is_inline') && vc_is_inline()) {
                ob_start();
                do_action('global_ai_chat_shortcode_disabled', 'wpbakery');
                $output = trim((string) ob_get_clean());
                // do_action handlers can echo arbitrary HTML — run the
                // captured buffer through wp_kses_post() before returning
                // so unsafe markup from a third-party handler is stripped.
                if ($output !== '') return wp_kses_post($output);
            }
            return '';
        }

        // Color overrides delivered via wp_add_inline_style (wp.org rule)
        GrowthAI_Frontend::add_shortcode_color_overrides(
            $atts['chat_color']        ?? '',
            $atts['user_bubble_color'] ?? '',
            $atts['bg_color']          ?? ''
        );

        $shortcode = sprintf(
            '[growthai_chat width="%s" height="%s"]',
            esc_attr($atts['width']),
            esc_attr($atts['height'])
        );

        // wp.org Guideline: shortcode callback return is echoed by core, so
        // run the inner shortcode's HTML through wp_kses_post() before
        // returning. The inner shortcode only emits an empty wrapper <div>,
        // which wp_kses_post passes unchanged.
        return wp_kses_post(do_shortcode($shortcode));
    }
}
