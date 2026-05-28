<?php
/**
 * GrowthAI Chat — Elementor Chat Widget
 *
 * @package GrowthAI_Chat
 * @since 2.0.1
 */

if (!defined('ABSPATH')) {
    exit;
}

class GrowthAI_Elementor_Chat_Widget extends \Elementor\Widget_Base {

    public function get_name(): string {
        return 'growthai_chat';
    }

    public function get_title(): string {
        return __('Global AI Chat', 'global-ai-chat');
    }

    public function get_icon(): string {
        return 'eicon-comments';
    }

    public function get_categories(): array {
        return ['growthai', 'general'];
    }

    public function get_keywords(): array {
        return ['chat', 'ai', 'growthai', 'agente', 'bot', 'assistente'];
    }

    protected function register_controls(): void {

        // --- Content Section ---
        $this->start_controls_section('section_content', [
            'label' => __('Agente de IA', 'global-ai-chat'),
            'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
        ]);

        $this->add_control('width', [
            'label'       => __('Largura', 'global-ai-chat'),
            'type'        => \Elementor\Controls_Manager::TEXT,
            'default'     => '100%',
            'placeholder' => '100%',
            'description' => __('Aceita %, px, vw. Exemplo: 70%, 600px.', 'global-ai-chat'),
        ]);

        $this->add_control('height', [
            'label'       => __('Altura', 'global-ai-chat'),
            'type'        => \Elementor\Controls_Manager::TEXT,
            'default'     => '600px',
            'placeholder' => '600px',
            'description' => __('Aceita px, vh. Exemplo: 600px, 80vh.', 'global-ai-chat'),
        ]);

        $this->end_controls_section();

        // --- Style: Colors ---
        $this->start_controls_section('section_colors', [
            'label' => __('Cores', 'global-ai-chat'),
            'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
        ]);

        $this->add_control('color_note', [
            'type'            => \Elementor\Controls_Manager::RAW_HTML,
            'raw'             => '<small style="color:#64748b;">' . esc_html__('Deixe vazio para usar as cores configuradas no agente.', 'global-ai-chat') . '</small>',
            'content_classes' => 'elementor-descriptor',
        ]);

        $this->add_control('chat_color', [
            'label' => __('Cor principal (header e botao)', 'global-ai-chat'),
            'type'  => \Elementor\Controls_Manager::COLOR,
            'selectors' => [
                '{{WRAPPER}} #growthai-chat-header' => 'background-color: {{VALUE}} !important;',
                '{{WRAPPER}} #growthai-chat-send' => 'background-color: {{VALUE}} !important;',
            ],
        ]);

        $this->add_control('user_bubble_color', [
            'label' => __('Cor do balao do utilizador', 'global-ai-chat'),
            'type'  => \Elementor\Controls_Manager::COLOR,
            'selectors' => [
                '{{WRAPPER}} .growthai-msg-user .growthai-msg-bubble' => 'background-color: {{VALUE}} !important;',
            ],
        ]);

        $this->add_control('bg_color', [
            'label' => __('Cor de fundo do chat', 'global-ai-chat'),
            'type'  => \Elementor\Controls_Manager::COLOR,
            'selectors' => [
                '{{WRAPPER}} #growthai-chat-window' => 'background: {{VALUE}} !important;',
            ],
        ]);

        $this->add_control('text_color', [
            'label' => __('Cor do texto da IA', 'global-ai-chat'),
            'type'  => \Elementor\Controls_Manager::COLOR,
            'selectors' => [
                '{{WRAPPER}} .growthai-msg-ai .growthai-msg-bubble' => 'color: {{VALUE}} !important;',
            ],
        ]);

        $this->end_controls_section();

        // --- Style: Layout ---
        $this->start_controls_section('section_style', [
            'label' => __('Layout', 'global-ai-chat'),
            'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
        ]);

        $this->add_control('border_radius', [
            'label'      => __('Arredondamento', 'global-ai-chat'),
            'type'       => \Elementor\Controls_Manager::SLIDER,
            'size_units' => ['px'],
            'range'      => ['px' => ['min' => 0, 'max' => 30, 'step' => 1]],
            'default'    => ['unit' => 'px', 'size' => 12],
            'selectors'  => [
                '{{WRAPPER}} .growthai-shortcode-wrapper' => 'border-radius: {{SIZE}}{{UNIT}};',
                '{{WRAPPER}} .growthai-shortcode-wrapper #growthai-chat-window' => 'border-radius: {{SIZE}}{{UNIT}} !important;',
            ],
        ]);

        $this->end_controls_section();
    }

    protected function render(): void {
        $settings = $this->get_settings_for_display();
        $width = sanitize_text_field($settings['width'] ?? '100%');
        $height = sanitize_text_field($settings['height'] ?? '600px');

        if (!GrowthAI_Frontend::should_render_chat()) {
            if (\Elementor\Plugin::$instance->editor->is_edit_mode()) {
                echo '<div style="padding:20px;background:#fef2f2;border:1px solid #fecaca;border-radius:8px;text-align:center;color:#991b1b;">'
                    . esc_html__('Chat ainda nao configurado — configura a tua chave OpenAI em Geral.', 'global-ai-chat')
                    . '</div>';
            }
            return;
        }

        // Free always enables shortcode — branch is reachable only when
        // an external (Pro) handler turns it off.
        if (!GrowthAI_Extensions::feature_enabled('shortcode')) {
            if (\Elementor\Plugin::$instance->editor->is_edit_mode()) {
                do_action('global_ai_chat_shortcode_disabled', 'elementor');
            }
            return;
        }

        // wp.org Guideline: render() echoes here, so route the shortcode
        // output through wp_kses_post() to make escaping explicit. The
        // inner shortcode only emits an empty wrapper <div>.
        echo wp_kses_post(do_shortcode('[growthai_chat width="' . esc_attr($width) . '" height="' . esc_attr($height) . '"]'));
    }

    protected function content_template(): void {
        ?>
        <div style="background:linear-gradient(135deg, #0f172a 0%, #1e1b4b 100%);border-radius:12px;padding:40px 20px;text-align:center;color:#fff;min-height:200px;display:flex;flex-direction:column;align-items:center;justify-content:center;">
            <div style="width:48px;height:48px;background:#4f46e5;border-radius:12px;display:flex;align-items:center;justify-content:center;margin-bottom:16px;">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path></svg>
            </div>
            <div style="font-size:16px;font-weight:600;">Global AI Chat</div>
            <div style="font-size:12px;color:rgba(255,255,255,0.6);margin-top:4px;">
                <# if (settings.agent && settings.agent !== 'default') { #>
                    <?php esc_html_e('Agente', 'global-ai-chat'); ?>: {{ settings.agent }}
                <# } else { #>
                    <?php esc_html_e('Agente padrao', 'global-ai-chat'); ?>
                <# } #>
                &middot; {{ settings.width }} &times; {{ settings.height }}
            </div>
        </div>
        <?php
    }
}
