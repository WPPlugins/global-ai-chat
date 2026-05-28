<?php
/**
 * GrowthAI Chat — Beaver Builder Module
 *
 * @package GrowthAI_Chat
 * @since 2.0.1
 */

if (!defined('ABSPATH')) {
    exit;
}

class GrowthAI_Beaver {

    public function __construct() {
        add_action('init', [$this, 'register_module']);
    }

    public function register_module(): void {
        if (!class_exists('FLBuilder')) {
            return;
        }

        require_once __DIR__ . '/beaver/module-chat.php';

        FLBuilder::register_module('GrowthAI_Beaver_Chat_Module', [
            'general' => [
                'title'    => __('Agente de IA', 'global-ai-chat'),
                'sections' => [
                    'agent' => [
                        'title'  => __('Configuracao', 'global-ai-chat'),
                        'fields' => [
                            'chat_width' => [
                                'type'        => 'text',
                                'label'       => __('Largura', 'global-ai-chat'),
                                'default'     => '100%',
                                'placeholder' => '100%',
                                'help'        => __('Aceita %, px, vw.', 'global-ai-chat'),
                            ],
                            'chat_height' => [
                                'type'        => 'text',
                                'label'       => __('Altura', 'global-ai-chat'),
                                'default'     => '600px',
                                'placeholder' => '600px',
                                'help'        => __('Aceita px, vh.', 'global-ai-chat'),
                            ],
                        ],
                    ],
                ],
            ],
            'style' => [
                'title'    => __('Cores', 'global-ai-chat'),
                'sections' => [
                    'colors' => [
                        'title'  => __('Personalizacao', 'global-ai-chat'),
                        'fields' => [
                            'chat_color' => [
                                'type'       => 'color',
                                'label'      => __('Cor principal (header e botao)', 'global-ai-chat'),
                                'default'    => '',
                                'show_reset' => true,
                                'show_alpha' => true,
                                'help'       => __('Deixe vazio para usar as cores do agente.', 'global-ai-chat'),
                            ],
                            'user_bubble_color' => [
                                'type'       => 'color',
                                'label'      => __('Cor do balao do utilizador', 'global-ai-chat'),
                                'default'    => '',
                                'show_reset' => true,
                                'show_alpha' => true,
                            ],
                            'bg_color' => [
                                'type'       => 'color',
                                'label'      => __('Cor de fundo do chat', 'global-ai-chat'),
                                'default'    => '',
                                'show_reset' => true,
                                'show_alpha' => true,
                            ],
                        ],
                    ],
                ],
            ],
        ]);
    }

}
