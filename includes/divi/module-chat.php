<?php
/**
 * GrowthAI Chat — Divi Chat Module
 *
 * @package GrowthAI_Chat
 * @since 2.0.1
 */

if (!defined('ABSPATH')) {
    exit;
}

class GrowthAI_Divi_Chat_Module extends ET_Builder_Module {

    public $slug       = 'growthai_divi_chat';
    public $vb_support = 'on';

    public function init() {
        $this->name       = 'Global AI Chat';
        $this->icon_path  = '';
        $this->folder_name = 'et_pb_growthai';

        $this->settings_modal_toggles = [
            'general' => [
                'toggles' => [
                    'main_content' => esc_html__('Agente de IA', 'global-ai-chat'),
                    'dimensions'   => esc_html__('Dimensoes', 'global-ai-chat'),
                ],
            ],
            'advanced' => [
                'toggles' => [
                    'colors' => esc_html__('Cores', 'global-ai-chat'),
                ],
            ],
        ];
    }

    public function get_fields() {
        return [
            'chat_width' => [
                'label'       => esc_html__('Largura', 'global-ai-chat'),
                'type'        => 'text',
                'default'     => '100%',
                'toggle_slug' => 'dimensions',
                'description' => esc_html__('Aceita %, px, vw. Exemplo: 70%, 600px.', 'global-ai-chat'),
            ],
            'chat_height' => [
                'label'       => esc_html__('Altura', 'global-ai-chat'),
                'type'        => 'text',
                'default'     => '600px',
                'toggle_slug' => 'dimensions',
                'description' => esc_html__('Aceita px, vh. Exemplo: 600px, 80vh.', 'global-ai-chat'),
            ],
            'chat_color' => [
                'label'       => esc_html__('Cor principal (header e botao)', 'global-ai-chat'),
                'type'        => 'color-alpha',
                'default'     => '',
                'toggle_slug' => 'colors',
                'description' => esc_html__('Deixe vazio para usar as cores do agente.', 'global-ai-chat'),
            ],
            'user_bubble_color' => [
                'label'       => esc_html__('Cor do balao do utilizador', 'global-ai-chat'),
                'type'        => 'color-alpha',
                'default'     => '',
                'toggle_slug' => 'colors',
            ],
            'bg_color' => [
                'label'       => esc_html__('Cor de fundo do chat', 'global-ai-chat'),
                'type'        => 'color-alpha',
                'default'     => '',
                'toggle_slug' => 'colors',
            ],
        ];
    }

    public function render( $attrs, $content, $render_slug ) {
        $width      = sanitize_text_field($this->props['chat_width'] ?? '100%');
        $height     = sanitize_text_field($this->props['chat_height'] ?? '600px');

        if (!GrowthAI_Frontend::should_render_chat()) {
            return '<div style="padding:20px;background:#fef2f2;border:1px solid #fecaca;border-radius:8px;text-align:center;color:#991b1b;">'
                . esc_html__('Chat ainda nao configurado (chave OpenAI necessaria).', 'global-ai-chat')
                . '</div>';
        }

        // Free always enables shortcode — branch is reachable only when
        // an external (Pro) handler turns it off.
        if (!GrowthAI_Extensions::feature_enabled('shortcode')) {
            ob_start();
            do_action('global_ai_chat_shortcode_disabled', 'divi');
            $output = trim((string) ob_get_clean());
            // do_action handlers can echo arbitrary HTML — run the
            // captured buffer through wp_kses_post() before returning so
            // unsafe markup from a third-party handler is stripped.
            return wp_kses_post($output);
        }

        $chat_color   = $this->props['chat_color'] ?? '';
        $bubble_color = $this->props['user_bubble_color'] ?? '';
        $bg_color     = $this->props['bg_color'] ?? '';

        // Color overrides ride along on the registered chat stylesheet
        // via wp_add_inline_style — no inline <style> tags echoed.
        GrowthAI_Frontend::add_shortcode_color_overrides($chat_color, $bubble_color, $bg_color);

        $shortcode = sprintf(
            '[growthai_chat width="%s" height="%s"]',
            esc_attr($width),
            esc_attr($height)
        );

        // wp.org Guideline: Divi echoes render() return values, so run the
        // shortcode output through wp_kses_post() before returning. The
        // inner shortcode only emits an empty wrapper <div>.
        return wp_kses_post(do_shortcode($shortcode));
    }
}

new GrowthAI_Divi_Chat_Module();
