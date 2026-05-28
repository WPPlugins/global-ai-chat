<?php
/**
 * GrowthAI Chat — Beaver Builder Chat Module
 *
 * @package GrowthAI_Chat
 * @since 2.0.1
 */

if (!defined('ABSPATH')) {
    exit;
}

class GrowthAI_Beaver_Chat_Module extends FLBuilderModule {

    public function __construct() {
        parent::__construct([
            'name'          => 'Global AI Chat',
            'description'   => __('Chat com IA no seu site.', 'global-ai-chat'),
            'group'         => 'GrowthAI',
            'category'      => __('Conteudo', 'global-ai-chat'),
            'icon'          => 'format-chat.svg',
            'dir'           => __DIR__ . '/',
            'url'           => GROWTHAI_CHAT_PLUGIN_URL . 'includes/beaver/',
        ]);
    }
}

// Register the module templates directory
FLBuilder::register_module('GrowthAI_Beaver_Chat_Module', []);
