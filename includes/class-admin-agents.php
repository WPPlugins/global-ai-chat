<?php
/**
 * GrowthAI Chat — Admin Agents Management
 *
 * List, create, edit and delete agents. Each agent has its own
 * configuration page with tabs for prompt, knowledge base, calendar
 * and lead collection settings.
 *
 * @package GrowthAI_Chat
 * @since 2.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class GrowthAI_Admin_Agents {

    public function __construct() {
        add_action('admin_menu', [$this, 'add_menu_pages']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);

        // Hide the edit page from the visible menu (runs after menu is built)
        add_action('admin_head', [$this, 'hide_edit_submenu']);
        add_filter('submenu_file', [$this, 'fix_submenu_highlight']);

        // AJAX handlers — Free only handles SAVE (update existing). The
        // delete/duplicate handlers live in the Pro addon's
        // GrowthAI_Pro_Agents_List class.
        add_action('wp_ajax_growthai_agent_save', [$this, 'ajax_save']);
        add_action('wp_ajax_growthai_agent_toggle_status', [$this, 'ajax_toggle_status']);
    }

    /**
     * Send a sample lead-summary email so the admin can confirm wp_mail
     * is wired correctly (SMTP plugin / hosting MTA / SPF + DKIM record).
     */
    /**
     * Whitelist sanitiser for the agent type field. The set of allowed
     * types comes from GrowthAI_Extensions::allowed_agent_types(),
     * which Pro extends via filter. Free ships only "support" because
     * that's the only base prompt shipped in the Free zip.
     */
    private function sanitize_agent_type($value): string {
        $value = is_string($value) ? sanitize_text_field($value) : 'support';
        $allowed = GrowthAI_Extensions::allowed_agent_types();
        if (empty($allowed)) {
            $allowed = ['support'];
        }
        return in_array($value, $allowed, true) ? $value : $allowed[0];
    }

    /**
     * Whitelist sanitiser for the OpenAI model field. The catalog is
     * fully accessible — every base model the customer's OpenAI key
     * can call is in the dropdown. Pro hooks `global_ai_chat_model_catalog`
     * to add SaaS-routed models (Claude etc.). The sanitiser only rejects
     * strings outside the catalog, never coerces based on plan state.
     */
    private function sanitize_agent_model($value): string {
        $catalog = GrowthAI_Extensions::model_catalog();
        $allowed = [];
        foreach ($catalog as $m) {
            $key = $m['model_key'] ?? ($m['id'] ?? '');
            if ($key !== '') $allowed[] = $key;
        }
        $fallback = $allowed[0] ?? 'gpt-4o-mini';
        $value = is_string($value) ? sanitize_text_field($value) : $fallback;
        return in_array($value, $allowed, true) ? $value : $fallback;
    }

    /**
     * Keep the GrowthAI Chat parent menu open when editing an agent.
     */
    /**
     * Remove the "Editar Agente" entry from the visible sidebar menu.
     * The page is still registered so WP opens the parent menu correctly.
     */
    public function hide_edit_submenu(): void {
        remove_submenu_page('global-ai-chat', 'global-ai-chat-agent-edit');
    }

    /**
     * Highlight the "Agente" entry in the sidebar when editing an agent.
     * Filterable so extensions that register a different parent slug can
     * redirect the highlight without modifying this file.
     */
    public function fix_submenu_highlight( $submenu_file ) {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (isset($_GET['page']) && $_GET['page'] === 'global-ai-chat-agent-edit') {
            return apply_filters('global_ai_chat_agent_submenu_highlight', 'global-ai-chat-agent');
        }
        return $submenu_file;
    }

    public function add_menu_pages(): void {
        // Free ships single-agent admin only — one entry "Agente"
        // (singular) that opens the edit form for the only agent on
        // the site. The Pro addon (GrowthAI_Pro_Agents_List) removes
        // this submenu and registers a multi-agent "Agentes" list.
        add_submenu_page(
            'global-ai-chat',
            __('Agente', 'global-ai-chat'),
            __('Agente', 'global-ai-chat'),
            'manage_options',
            'global-ai-chat-agent',
            [$this, 'render_single_agent_edit']
        );

        // Edit page (used by both Free single mode and Pro multi mode).
        add_submenu_page(
            'global-ai-chat',
            __('Editar Agente', 'global-ai-chat'),
            __('Editar Agente', 'global-ai-chat'),
            'manage_options',
            'global-ai-chat-agent-edit',
            [$this, 'render_edit_page']
        );
    }

    /**
     * Free's single-agent menu entry. The plugin ships with one agent
     * stored in wp_options; the edit page reads from that helper, no
     * lookup by ID needed.
     */
    public function render_single_agent_edit(): void {
        if (!current_user_can('manage_options')) return;
        GrowthAI_Agent::ensure_default();
        $this->render_edit_page();
    }

    public function enqueue_assets(string $hook): void {
        // Pro adds 'global-ai-chat_page_global-ai-chat-agents' (list)
        // dynamically. Free covers the single-agent + edit pages.
        $allowed = [
            'global-ai-chat_page_global-ai-chat-agent',
            'global-ai-chat_page_global-ai-chat-agent-edit',
            'admin_page_global-ai-chat-agent-edit',
            // Pro list page
            'global-ai-chat_page_global-ai-chat-agents',
        ];
        if (!in_array($hook, $allowed, true)) {
            return;
        }

        // filemtime() so every edit to the CSS/JS busts the browser cache.
        $css_path  = GROWTHAI_CHAT_PLUGIN_DIR . 'admin/css/admin-style.css';
        $agents_js = GROWTHAI_CHAT_PLUGIN_DIR . 'admin/js/agents.js';
        $admin_js  = GROWTHAI_CHAT_PLUGIN_DIR . 'admin/js/admin-script.js';
        $css_ver       = file_exists($css_path)  ? filemtime($css_path)  : GROWTHAI_CHAT_VERSION;
        $agents_js_ver = file_exists($agents_js) ? filemtime($agents_js) : GROWTHAI_CHAT_VERSION;
        $admin_js_ver  = file_exists($admin_js)  ? filemtime($admin_js)  : GROWTHAI_CHAT_VERSION;

        wp_enqueue_style(
            'growthai-admin-style',
            GROWTHAI_CHAT_PLUGIN_URL . 'admin/css/admin-style.css',
            [],
            $css_ver
        );

        // Media library for icon upload
        wp_enqueue_media();
        wp_enqueue_style('wp-color-picker');
        wp_enqueue_script('wp-color-picker');

        wp_enqueue_script(
            'growthai-agents-script',
            GROWTHAI_CHAT_PLUGIN_URL . 'admin/js/agents.js',
            ['jquery', 'wp-color-picker'],
            $agents_js_ver,
            true
        );

        // Load the main admin script too (for prompt generator wizard)
        wp_enqueue_script(
            'growthai-admin-script',
            GROWTHAI_CHAT_PLUGIN_URL . 'admin/js/admin-script.js',
            ['jquery', 'wp-color-picker'],
            $admin_js_ver,
            true
        );

        $icons = [];
        $icons_dir = GROWTHAI_CHAT_PLUGIN_DIR . 'admin/icons/';
        if (is_dir($icons_dir)) {
            foreach (glob($icons_dir . '*.svg') as $file) {
                $name = basename($file, '.svg');
                $icons[] = [
                    'name' => $name,
                    'label' => ucwords(str_replace('-', ' ', $name)),
                    'url' => GROWTHAI_CHAT_PLUGIN_URL . 'admin/icons/' . basename($file),
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- plugin-local SVG asset
                    'svg' => file_get_contents($file),
                ];
            }
        }

        wp_localize_script('growthai-agents-script', 'growthaiAgents', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce'   => wp_create_nonce('growthai_agents_nonce'),
            'listUrl' => admin_url('admin.php?page=global-ai-chat-agents'),
            'icons'   => $icons,
        ]);

        // Localize admin script (prompt generator needs this)
        wp_localize_script('growthai-admin-script', 'growthaiAdmin', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('growthai_admin_nonce'),
            'pluginUrl' => GROWTHAI_CHAT_PLUGIN_URL,
            'icons' => $icons,
            'promptCharLimit' => GrowthAI_Extensions::prompt_char_limit(),
        ]);
    }

    // ------------------------------------------------------------------
    // List Page
    // ------------------------------------------------------------------

    public function render_edit_page(): void {
        if (!current_user_can('manage_options')) return;

        // Pro's multi-agent admin replaces this render path; the param
        // is consumed by the Pro-side filter that resolves the right row.
        $agent_id = isset($_GET['agent_id']) ? sanitize_text_field(wp_unslash($_GET['agent_id'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification
        $agent_id = ctype_digit((string) $agent_id) ? intval($agent_id) : 0;
        $is_new = false;

        $agent = $agent_id > 0 ? GrowthAI_Agent::get_by_id($agent_id) : GrowthAI_Agent::get_default();
        if (!$agent) {
            echo '<div class="wrap"><div class="notice notice-error"><p>' . esc_html__('Agente nao encontrado.', 'global-ai-chat') . '</p></div></div>';
            return;
        }
        $config = GrowthAI_Agent::row_to_config($agent);

        $active_tab = isset($_GET['tab']) ? sanitize_text_field(wp_unslash($_GET['tab'])) : 'config'; // phpcs:ignore WordPress.Security.NonceVerification

        // Free ships only the always-on tabs. Per-agent appearance, gcal,
        // webhook are added back by Pro via global_ai_chat_agent_tabs.
        // (Free has a single agent — global appearance lives in Settings.)
        $tabs = apply_filters('global_ai_chat_agent_tabs', [
            'config' => __('Configuracao', 'global-ai-chat'),
            'prompt' => __('Prompt', 'global-ai-chat'),
            'kb'     => __('Base de Conhecimento', 'global-ai-chat'),
            'leads'  => __('Leads & Notificacoes', 'global-ai-chat'),
        ]);

        $tab_icons = apply_filters('global_ai_chat_agent_tab_icons', [
            'config' => 'dashicons-admin-generic',
            'prompt' => 'dashicons-edit',
            'kb'     => 'dashicons-database',
            'leads'  => 'dashicons-email-alt',
        ]);

        $all_type_labels = [
            'sdr'           => __('SDR (Qualificacao de Leads)', 'global-ai-chat'),
            'support'       => __('Suporte ao Cliente', 'global-ai-chat'),
            'faq'           => __('FAQ (Perguntas Frequentes)', 'global-ai-chat'),
            'personalizado' => __('Personalizado (define-se a funcao)', 'global-ai-chat'),
        ];
        // Render only types that actually have a base prompt available.
        // Free ships 'support'; Pro extends via the allowed_agent_types
        // filter (and provides the matching base prompt via
        // global_ai_chat_base_prompt). Types without a backing prompt
        // never appear in the dropdown — no disabled "(Pro)" placeholders.
        $allowed_types = GrowthAI_Extensions::allowed_agent_types();
        $type_labels = array_intersect_key($all_type_labels, array_flip($allowed_types));
        if (empty($type_labels)) {
            $type_labels = ['support' => $all_type_labels['support']];
        }

        $remote_models = GrowthAI_Extensions::model_catalog();
        if (empty($remote_models)) {
            $remote_models = [
                ['model_key' => 'gpt-4o-mini', 'label' => 'GPT-4o Mini', 'multiplier' => 1.0, 'is_base' => true],
            ];
        }
        $plan_allowed = GrowthAI_Extensions::allowed_models();
        if (!empty($plan_allowed)) {
            $remote_models = array_values(array_filter($remote_models, function ($m) use ($plan_allowed) {
                return in_array($m['model_key'], $plan_allowed, true);
            }));
        }

        $base_url = admin_url('admin.php?page=global-ai-chat-agent-edit&agent_id=' . (int) ($agent->id ?? 0));
        $has_woocommerce = class_exists('WooCommerce');
        ?>
        <div class="wrap growthai-wrap">
            <h1 class="wp-heading-inline" style="display:none;"><?php echo esc_html($is_new ? 'Novo Agente' : $agent->name); ?></h1>
            <hr class="wp-header-end" />

            <div class="growthai-admin-header">
                <div class="growthai-admin-header-left">
                    <img src="<?php echo esc_url(GROWTHAI_CHAT_PLUGIN_URL . 'admin/img/logo-globalai-white.png'); ?>" alt="Global AI" />
                </div>
                <span class="growthai-admin-header-title">
                    <a href="<?php echo esc_url(admin_url('admin.php?page=global-ai-chat-agents')); ?>" style="color:rgba(255,255,255,0.6);text-decoration:none;">Agentes</a>
                    <span style="color:rgba(255,255,255,0.3);margin:0 8px;">/</span>
                    <?php echo esc_html($is_new ? 'Novo Agente' : $agent->name); ?>
                </span>
                <span class="growthai-admin-header-version">v<?php echo esc_html(GROWTHAI_CHAT_VERSION); ?></span>
            </div>

            <nav class="growthai-tabs growthai-tabs-agent">
                <?php foreach ($tabs as $key => $label) : ?>
                    <a href="<?php echo esc_url($base_url . '&tab=' . $key); ?>"
                       class="growthai-tab <?php echo $active_tab === $key ? 'growthai-tab-active' : ''; ?>">
                        <span class="dashicons <?php echo esc_attr($tab_icons[$key] ?? ''); ?>"></span>
                        <?php echo esc_html($label); ?>
                    </a>
                <?php endforeach; ?>
            </nav>
                <div id="growthai-agent-form" data-agent-id="<?php echo esc_attr((int) ($agent->id ?? 0)); ?>" data-tab="<?php echo esc_attr($active_tab); ?>">

                    <?php if ($active_tab === 'config') : ?>
                        <?php $this->render_tab_config($config, $is_new, $type_labels, $remote_models, $has_woocommerce); ?>
                    <?php elseif ($active_tab === 'prompt') : ?>
                        <?php $this->render_tab_prompt($config); ?>
                    <?php elseif ($active_tab === 'kb') : ?>
                        <?php $this->render_tab_kb($config, $has_woocommerce); ?>
                    <?php elseif ($active_tab === 'leads') : ?>
                        <?php $this->render_tab_leads($config); ?>
                    <?php else : ?>
                        <?php do_action('global_ai_chat_render_agent_tab', $active_tab, $config, $is_new); ?>
                    <?php endif; ?>

                    <div class="growthai-card" style="margin-top:16px;">
                        <div style="display:flex;justify-content:flex-end;gap:8px;">
                            <a href="<?php echo esc_url(admin_url('admin.php?page=global-ai-chat-agents')); ?>" class="button"><?php esc_html_e('Voltar', 'global-ai-chat'); ?></a>
                            <button type="button" id="growthai-agent-save" class="button button-primary" style="min-width:140px;">
                                <?php echo $is_new ? esc_html__('Criar Agente', 'global-ai-chat') : esc_html__('Guardar', 'global-ai-chat'); ?>
                            </button>
                        </div>
                        <div id="growthai-agent-msg" style="display:none;margin-top:12px;"></div>
                    </div>
                </div>
        </div>
        <?php
        wp_add_inline_script(
            'growthai-agents-script',
            "jQuery(function($){\n  $('#agent-appearance-mode').on('change', function(){\n    $('#agent-appearance-custom').toggle($(this).val() === 'custom');\n  });\n});"
        );
    }

    // ------------------------------------------------------------------
    // Tab: Configuracao
    // ------------------------------------------------------------------

    private function render_tab_config(array $c, bool $is_new, array $type_labels, array $remote_models, bool $has_woo): void {
        ?>
        <?php do_action('global_ai_chat_render_agent_config_extras', $c, $has_woo); ?>
        <!-- Card: Agent Config -->
        <div class="growthai-card">
            <!-- Toggle: Chat Ativo -->
            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:20px;padding-bottom:16px;border-bottom:1px solid var(--gai-border);">
                <div style="display:flex;align-items:center;gap:14px;">
                    <span class="dashicons dashicons-format-chat" style="font-size:24px;width:24px;height:24px;color:var(--gai-accent);"></span>
                    <div>
                        <h3 style="margin:0;font-size:15px;"><?php esc_html_e('Chat Ativo', 'global-ai-chat'); ?></h3>
                        <p class="description" style="margin:2px 0 0;"><?php esc_html_e('Ativa ou desativa este agente no site.', 'global-ai-chat'); ?></p>
                    </div>
                </div>
                <label class="growthai-toggle">
                    <input type="hidden" id="agent-chat-enabled-hidden" value="0" />
                    <input type="checkbox" id="agent-chat-enabled" value="1" <?php checked($c['chat_enabled'] ?? 1, 1); ?> />
                    <span class="growthai-toggle-slider"></span>
                </label>
            </div>

            <div class="growthai-field-group">
                <label class="growthai-field-label"><?php esc_html_e('Nome do Agente *', 'global-ai-chat'); ?></label>
                <input type="text" id="agent-name" value="<?php echo esc_attr($c['name'] ?? ''); ?>" placeholder="<?php esc_attr_e('Ex: SDR Vendas, FAQ Produtos', 'global-ai-chat'); ?>" style="width:100%;" />
            </div>

            <div class="growthai-field-group" style="display:grid;grid-template-columns:1fr 1fr;gap:16px;">
                <div>
                    <label class="growthai-field-label"><?php esc_html_e('Tipo de Agente', 'global-ai-chat'); ?></label>
                    <?php $current_type = $c['type'] ?? 'support'; ?>
                    <select id="agent-type" style="width:100%;">
                        <?php foreach ($type_labels as $val => $lbl) : ?>
                            <option value="<?php echo esc_attr($val); ?>" <?php selected($current_type, $val); ?>><?php echo esc_html($lbl); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="growthai-field-label"><?php esc_html_e('Modelo OpenAI', 'global-ai-chat'); ?></label>
                    <?php
                    $fallback_model = !empty($remote_models) ? ($remote_models[0]['model_key'] ?? 'gpt-4o-mini') : 'gpt-4o-mini';
                    $current_model  = $c['model'] ?? $fallback_model;
                    ?>
                    <select id="agent-model" style="width:100%;">
                        <?php foreach ($remote_models as $rm) :
                            $key = $rm['model_key'] ?? ($rm['id'] ?? '');
                            if ($key === '') continue;
                            $label = (string) ($rm['label'] ?? $key);
                            // Extensions can decorate the visible label (e.g.
                            // append a price multiplier) via this filter; Free
                            // renders it as-is.
                            $label = (string) apply_filters('global_ai_chat_model_dropdown_label', $label, $rm);
                        ?>
                            <option value="<?php echo esc_attr($key); ?>"
                                    <?php selected($current_model, $key); ?>><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="growthai-field-group" style="display:grid;grid-template-columns:1fr 1fr;gap:16px;">
                <div>
                    <label class="growthai-field-label"><?php esc_html_e('Exibicao', 'global-ai-chat'); ?></label>
                    <select id="agent-display-mode" style="width:100%;">
                        <option value="widget" <?php selected($c['display_mode'] ?? 'widget', 'widget'); ?>><?php esc_html_e('Widget', 'global-ai-chat'); ?></option>
                        <?php
                        // Pro injects "shortcode" / "both" entries here.
                        do_action('global_ai_chat_render_agent_display_modes', $c);
                        ?>
                    </select>
                </div>
                <div>
                    <label class="growthai-field-label"><?php esc_html_e('Estado', 'global-ai-chat'); ?></label>
                    <select id="agent-status" style="width:100%;">
                        <option value="active" <?php selected($c['status'] ?? 'active', 'active'); ?>><?php esc_html_e('Ativo', 'global-ai-chat'); ?></option>
                        <option value="draft" <?php selected($c['status'] ?? '', 'draft'); ?>><?php esc_html_e('Rascunho', 'global-ai-chat'); ?></option>
                    </select>
                </div>
            </div>

            <?php if (!$is_new && !empty($c['slug'])) : ?>
                <div style="margin-top:16px;padding:12px 14px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;">
                    <p class="description" style="margin:0;font-size:12px;">
                        <strong>Slug:</strong> <code><?php echo esc_html($c['slug']); ?></code>
                        &nbsp;&middot;&nbsp;
                        <strong>Shortcode:</strong> <code>[growthai_chat agent="<?php echo esc_attr($c['slug']); ?>"]</code>
                    </p>
                </div>
            <?php endif; ?>
        </div>

        <?php
    }


    // ------------------------------------------------------------------
    // Tab: Prompt
    // ------------------------------------------------------------------

    private function render_tab_prompt(array $c): void {
        ?>
        <?php do_action('global_ai_chat_render_agent_prompt_extras', $c); ?>
        <div class="growthai-card">
            <details class="growthai-prompt-info" style="margin-bottom:16px;">
                <summary style="cursor:pointer;font-weight:600;color:var(--gai-accent);padding:10px 14px;background:#eef2ff;border:1px solid #c7d2fe;border-radius:8px;">
                    <span class="dashicons dashicons-info-outline" style="vertical-align:middle;font-size:16px;width:16px;height:16px;line-height:16px;"></span>
                    <?php esc_html_e('Como e composto o prompt enviado a IA?', 'global-ai-chat'); ?>
                </summary>
                <div style="padding:16px;background:var(--gai-bg);border:1px solid var(--gai-border);border-top:none;border-radius:0 0 8px 8px;font-size:13px;line-height:1.6;">
                    <p style="margin:0 0 12px;"><?php esc_html_e('O prompt final que a IA recebe e montado automaticamente juntando varios blocos pela seguinte ordem:', 'global-ai-chat'); ?></p>
                    <ol style="margin:0 0 12px 20px;padding:0;" id="growthai-prompt-explainer-list">
                        <li><strong><?php esc_html_e('Base do agente', 'global-ai-chat'); ?></strong> — <?php esc_html_e('comportamento geral conforme o Tipo de Agente escolhido na tab Configuracao (SDR, Suporte ou FAQ). Aplicado automaticamente.', 'global-ai-chat'); ?></li>
                        <li><strong><?php esc_html_e('Estilo e integridade', 'global-ai-chat'); ?></strong> — <?php esc_html_e('regras automaticas para respostas curtas e humanas, anti-alucinacao (nunca inventar dados) e uso correto da base de conhecimento. Aplicado sempre.', 'global-ai-chat'); ?></li>
                        <li><strong><?php esc_html_e('Prompt Personalizado', 'global-ai-chat'); ?></strong> — <?php esc_html_e('o texto que escrever no campo abaixo. Use para dar personalidade, contexto do negocio, instrucoes especificas, tom de voz, idioma, etc.', 'global-ai-chat'); ?></li>
                        <li><strong><?php esc_html_e('Recolha de informacoes', 'global-ai-chat'); ?></strong> — <?php esc_html_e('lista dos campos configurados na tab Leads & Notificacoes. A IA pede estes dados conversacionalmente.', 'global-ai-chat'); ?></li>
                        <li><strong><?php esc_html_e('Pedido de contacto humano', 'global-ai-chat'); ?></strong> — <?php esc_html_e('como detetar e responder quando o visitante pede uma pessoa real.', 'global-ai-chat'); ?></li>
                        <li><strong><?php esc_html_e('Notificacoes por email', 'global-ai-chat'); ?></strong> — <?php esc_html_e('criterios configurados em Leads ("Enviar Email Quando..."). A IA deteta e dispara automaticamente.', 'global-ai-chat'); ?></li>
                        <?php do_action('global_ai_chat_prompt_explainer_extras'); ?>
                    </ol>
                    <p style="margin:0;background:#f0fdf4;border:1px solid #bbf7d0;border-radius:6px;padding:10px 12px;">
                        <strong><?php esc_html_e('Dica:', 'global-ai-chat'); ?></strong>
                        <?php esc_html_e('Use o Prompt Personalizado para dar personalidade (ex: "Fala como um barista simpatico"), contexto do negocio (servicos, horarios, morada) e regras especificas. Nao precisa repetir instrucoes de recolha de dados ou notificacoes — isso e adicionado automaticamente a partir das outras tabs.', 'global-ai-chat'); ?>
                    </p>
                </div>
            </details>

            <div class="growthai-field-group">
                <label class="growthai-field-label"><?php esc_html_e('Prompt Personalizado', 'global-ai-chat'); ?></label>
                <?php $prompt_limit = GrowthAI_Extensions::prompt_char_limit(); ?>
                <div style="background:#eef2ff;border:1px solid #c7d2fe;border-radius:8px;padding:10px 14px;margin:6px 0 10px;font-size:13px;line-height:1.55;color:var(--gai-text);">
                    <strong style="color:#3730a3;"><?php esc_html_e('Recomendacao', 'global-ai-chat'); ?>:</strong>
                    <?php esc_html_e('prompts mais curtos produzem respostas mais fiaveis e seguem melhor as regras. Evite repetir instrucoes de recolha de dados, agendamento ou notificacoes — isso e adicionado automaticamente.', 'global-ai-chat'); ?>
                    <br>
                    <span style="color:var(--gai-text-muted);">
                        <?php esc_html_e('Tamanho ideal por idioma do prompt', 'global-ai-chat'); ?>:
                        <strong>PT, ES, IT, FR</strong> 2.000–4.000 <?php esc_html_e('caracteres', 'global-ai-chat'); ?>
                        · <strong>EN</strong> 3.000–5.000
                        · <strong>ZH, JA</strong> 500–1.500
                    </span>
                </div>
                <textarea id="agent-prompt" rows="14" style="width:100%;font-size:13px;"
                          placeholder="<?php esc_attr_e('Instrucoes adicionais para o agente...', 'global-ai-chat'); ?>"
                          <?php echo $prompt_limit > 0 ? 'maxlength="' . esc_attr( $prompt_limit ) . '"' : ''; ?>
                ><?php echo esc_textarea($c['custom_prompt'] ?? ''); ?></textarea>
                <p class="description">
                    <span id="agent-prompt-counter"><?php echo esc_html( mb_strlen( $c['custom_prompt'] ?? '' ) ); ?></span>
                    <?php if ($prompt_limit > 0) : ?>
                        / <?php echo esc_html( $prompt_limit ); ?> <?php esc_html_e('caracteres', 'global-ai-chat'); ?>
                    <?php else : ?>
                        <?php esc_html_e('caracteres', 'global-ai-chat'); ?>
                    <?php endif; ?>
                </p>
            </div>
        </div>
        <?php
        // Pro adds the prompt-wizard chat modal here.
        do_action('global_ai_chat_render_agent_prompt_modals', $c);
    }

    // ------------------------------------------------------------------
    // Tab: Base de Conhecimento
    // ------------------------------------------------------------------

    private function render_tab_kb(array $c, bool $has_woo): void {
        $documents = $c['documents'] ?? [];
        if (!is_array($documents)) $documents = [];
        $agent_id = intval($c['id'] ?? 0);
        $vector_store_available = (GrowthAI_Extensions::vector_store() !== null);
        ?>

        <?php
        // Pro injects the page/post sync UI (auto-update toggle, site-content
        // tables, sync-all button) here.
        do_action('global_ai_chat_kb_tab_top', $c, $has_woo);
        ?>

        <?php if (!$vector_store_available) : ?>
            <div class="growthai-card" style="margin-top:8px;">
                <p><?php esc_html_e('Configura a tua chave OpenAI em Geral para activar o upload de documentos de treino.', 'global-ai-chat'); ?></p>
            </div>
            <?php return; endif; ?>

        <!-- Document Upload -->
        <?php
        // NULL = unlimited, 0 = disabled (feature excluded), N = cap at N.
        $plan_doc_limit = GrowthAI_Extensions::max_training_docs();
        $total_docs = count($documents);
        $is_unlimited_docs = ($plan_doc_limit >= PHP_INT_MAX);
        $excess_count = $is_unlimited_docs ? 0 : max(0, $total_docs - intval($plan_doc_limit));
        $limit_reached = !$is_unlimited_docs && $total_docs >= intval($plan_doc_limit);
        ?>
        <div class="growthai-card" style="margin-top:8px;">
            <h3 style="margin-top:0;display:flex;align-items:center;gap:8px;">
                <span class="dashicons dashicons-cloud-upload" style="font-size:20px;width:20px;height:20px;"></span>
                <?php esc_html_e('Documentos de Treino', 'global-ai-chat'); ?>
                <span style="font-size:12px;font-weight:400;color:var(--gai-text-muted);">
                    <?php if ($is_unlimited_docs) : ?>
                        (<?php
                        /* translators: %d: number of uploaded documents */
                        printf(esc_html__('%d carregados', 'global-ai-chat'), intval($total_docs));
                        ?>)
                    <?php else : ?>
                        (<?php
                        /* translators: 1: number of uploaded documents, 2: max documents allowed */
                        printf(esc_html__('%1$d de %2$d', 'global-ai-chat'), intval($total_docs), intval($plan_doc_limit));
                        ?>)
                    <?php endif; ?>
                </span>
            </h3>
            <p class="description" style="margin-bottom:16px;">
                <?php if ($is_unlimited_docs) : ?>
                    <?php esc_html_e('Faca upload de documentos para treinar o agente de IA com informacoes personalizadas.', 'global-ai-chat'); ?>
                <?php else : ?>
                    <?php
                    /* translators: %d: max documents allowed */
                    printf(esc_html__('Carrega ate %d documento(s) de treino para este agente.', 'global-ai-chat'), intval($plan_doc_limit));
                    ?>
                <?php endif; ?>
            </p>

            <?php if ($excess_count > 0) : ?>
                <div class="growthai-limit-notice" style="background:#fef2f2;border-color:#fecaca;color:#991b1b;">
                    <span class="dashicons dashicons-warning"></span>
                    <div>
                        <strong>
                        <?php
                        /* translators: 1: number of excess documents, 2: max documents allowed */
                        printf(esc_html__('%1$d documento(s) acima do limite (max %2$d).', 'global-ai-chat'), intval($excess_count), intval($plan_doc_limit));
                        ?>
                        </strong>
                    </div>
                </div>
            <?php endif; ?>

            <?php if (!empty($documents)) : ?>
                <div class="growthai-knowledge-scroll" style="margin-bottom:16px;">
                <table class="wp-list-table widefat fixed striped growthai-knowledge-table">
                    <thead>
                        <tr>
                            <th><?php esc_html_e('Documento', 'global-ai-chat'); ?></th>
                            <th style="width:130px;"><?php esc_html_e('Estado', 'global-ai-chat'); ?></th>
                            <th style="width:100px;"><?php esc_html_e('Tamanho', 'global-ai-chat'); ?></th>
                            <th style="width:60px;"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($documents as $idx => $doc) :
                            $is_excess = (!$is_unlimited_docs && $idx >= $plan_doc_limit);
                            $row_style = $is_excess ? 'opacity:0.6;' : '';
                            $name_style = $is_excess ? 'text-decoration:line-through;' : '';
                        ?>
                            <tr style="<?php echo esc_attr($row_style); ?>">
                                <td style="<?php echo esc_attr($name_style); ?>"><?php echo esc_html($doc['name']); ?></td>
                                <td>
                                    <?php if ($is_excess) : ?>
                                        <span class="growthai-badge" style="background:#fee2e2;color:#991b1b;"><?php esc_html_e('Desconsiderado', 'global-ai-chat'); ?></span>
                                    <?php else : ?>
                                        <span class="growthai-badge growthai-badge-success"><?php esc_html_e('Ativo', 'global-ai-chat'); ?></span>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo esc_html(size_format($doc['size'])); ?></td>
                                <td>
                                    <button type="button" class="button growthai-delete-doc" data-file-id="<?php echo esc_attr($doc['file_id']); ?>" style="color:#dc3232;" title="<?php esc_attr_e('Eliminar', 'global-ai-chat'); ?>">
                                        <span class="dashicons dashicons-trash" style="font-size:14px;width:14px;height:14px;line-height:20px;"></span>
                                    </button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
            <?php endif; ?>

            <?php if ($limit_reached && !$is_unlimited_docs) : ?>
                <div class="growthai-limit-notice">
                    <span class="dashicons dashicons-info"></span>
                    <?php
                    /* translators: %d: max documents allowed */
                    printf(esc_html__('Limite de %d documento(s) atingido. Remove o existente para carregar outro.', 'global-ai-chat'), intval($plan_doc_limit));
                    ?>
                </div>
            <?php else : ?>
                <div class="growthai-dropzone" id="growthai-dropzone">
                    <div class="growthai-dropzone-content">
                        <span class="dashicons dashicons-cloud-upload"></span>
                        <p><?php esc_html_e('Arraste o ficheiro aqui ou clique para selecionar', 'global-ai-chat'); ?></p>
                        <p class="description"><?php esc_html_e('PDF, DOCX, TXT (max 20MB)', 'global-ai-chat'); ?></p>
                    </div>
                    <input type="file" id="growthai-file-input" accept=".pdf,.docx,.txt" <?php echo $is_unlimited_docs || $plan_doc_limit > 1 ? 'multiple' : ''; ?> style="display:none;" />
                </div>
            <?php endif; ?>

            <div id="growthai-upload-progress" style="display:none;">
                <div class="growthai-progress-bar">
                    <div class="growthai-progress-fill"></div>
                </div>
                <p class="growthai-progress-text"></p>
            </div>
        </div>
        <?php
    }

    // ------------------------------------------------------------------
    // Tab: Leads & Notificacoes
    // ------------------------------------------------------------------

    private function render_tab_leads(array $c): void {
        $lead_enabled    = $c['lead_enabled'] ?? 1;
        $summary_enabled = $c['summary_enabled'] ?? 0;
        $summary_email   = $c['summary_email'] ?? get_option('admin_email', '');
        $lead_fields     = is_array($c['lead_fields'] ?? null) ? $c['lead_fields'] : [];
        $email_triggers  = is_array($c['email_triggers'] ?? null) ? $c['email_triggers'] : [];

        // Hide the GCal-dependent built-in trigger when the GCal class
        // isn't loaded — the trigger never fires without the calendar
        // integration, so showing it would be misleading regardless of
        // plan. This is a code-availability check, not a license check.
        $gcal_available = class_exists('GrowthAI_Google_Calendar');
        if (!$gcal_available) {
            $email_triggers = array_values(array_filter($email_triggers, function ($t) {
                return !(($t['key'] ?? '') === 'meeting_scheduled' && !empty($t['builtin']));
            }));
        }
        ?>

        <?php do_action('global_ai_chat_render_agent_leads_extras', $c); ?>

        <!-- ============ SECAO 1: RECOLHA DE LEADS ============ -->

        <!-- Toggle: Recolha de Leads -->
        <div class="growthai-card" style="display:flex;align-items:center;justify-content:space-between;">
            <div style="display:flex;align-items:center;gap:14px;">
                <span class="dashicons dashicons-id-alt" style="font-size:24px;width:24px;height:24px;color:var(--gai-accent);"></span>
                <div>
                    <h3 style="margin:0;font-size:15px;"><?php esc_html_e('Recolha de Leads', 'global-ai-chat'); ?></h3>
                    <p class="description" style="margin:2px 0 0;"><?php esc_html_e('O agente recolhe informacoes do visitante durante a conversa de forma natural.', 'global-ai-chat'); ?></p>
                </div>
            </div>
            <label class="growthai-toggle">
                <input type="hidden" value="0" />
                <input type="checkbox" id="agent-lead-enabled" value="1" <?php checked($lead_enabled, 1); ?> />
                <span class="growthai-toggle-slider"></span>
            </label>
        </div>

        <!-- Lead Fields -->
        <div class="growthai-card">
            <h3 style="margin-top:0;"><?php esc_html_e('Informacoes a Recolher para Classificar como Lead', 'global-ai-chat'); ?></h3>
            <p class="description" style="margin:0 0 10px;"><?php esc_html_e('O agente recolhe estes dados de forma conversacional. Quando todos forem obtidos o visitante e classificado como lead e os eventos associados sao disparados.', 'global-ai-chat'); ?></p>
            <div class="growthai-dynamic-list" id="agent-lead-fields-list">
                <?php foreach ($lead_fields as $i => $f) :
                    self::render_agent_dynamic_row('lead_fields', $i, $f);
                endforeach; ?>
            </div>

            <?php
            // Pro injects extra lead field UI (custom field rows + add
            // button) here when its plan + codebase are loaded. Free
            // ships only the four canonical rows above with no add UI.
            do_action('global_ai_chat_render_lead_fields_extras');
            ?>
        </div>

        <?php
        // Pro injects email notifications + custom triggers here when
        // its plan and codebase are loaded. Free ships only the lead
        // collection card above — no email sending, no SMTP, no test
        // button, no extra triggers.
        do_action('global_ai_chat_render_agent_notifications_section', $c);
        ?>

        <?php
    }

    // ------------------------------------------------------------------
    // Helper: Render Dynamic Row (for agent editor - AJAX based)
    // ------------------------------------------------------------------

    public static function render_agent_dynamic_row(string $list_name, int $index, array $item): void {
        $key     = $item['key'] ?? '';
        $label   = $item['label'] ?? '';
        $enabled = !empty($item['enabled']);
        $builtin = !empty($item['builtin']);
        ?>
        <div class="growthai-dynamic-row" data-builtin="<?php echo $builtin ? '1' : '0'; ?>">
            <label class="growthai-toggle" style="flex-shrink:0;">
                <input type="hidden" value="0" />
                <input type="checkbox" class="agent-dynamic-enabled" value="1" <?php checked($enabled); ?> />
                <span class="growthai-toggle-slider"></span>
            </label>
            <input type="text" class="agent-dynamic-label growthai-dynamic-label" value="<?php echo esc_attr($label); ?>" />
            <input type="hidden" class="agent-dynamic-key" value="<?php echo esc_attr($key); ?>" />
            <input type="hidden" class="agent-dynamic-builtin" value="<?php echo $builtin ? '1' : '0'; ?>" />
            <button type="button" class="button-link growthai-agent-remove-row" title="<?php esc_attr_e('Remover', 'global-ai-chat'); ?>" style="color:#dc3232;">
                <span class="dashicons dashicons-trash"></span>
            </button>
        </div>
        <?php
    }

    // ------------------------------------------------------------------
    // AJAX Handlers
    // ------------------------------------------------------------------

    public function ajax_save(): void {
        check_ajax_referer('growthai_agents_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => esc_html__('Sem permissoes.', 'global-ai-chat')], 403);
        }

        // Free uses a single agent. The Pro filter resolves any agent_id
        // POSTed by the multi-agent admin; Free always saves the single one.
        $agent_id = isset($_POST['agent_id']) ? intval($_POST['agent_id']) : 0;
        $tab = isset($_POST['tab']) ? sanitize_text_field(wp_unslash($_POST['tab'])) : 'config';

        // Fields may be nested arrays (dynamic lists), so use wp_unslash + custom sanitize
        $fields = isset($_POST['fields']) ? wp_unslash($_POST['fields']) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

        // Build data from the active tab's fields
        $data = [];

        if ($tab === 'config') {
            $name = sanitize_text_field($fields['name'] ?? '');
            if (empty($name)) {
                wp_send_json_error(['message' => esc_html__('O nome do agente e obrigatorio.', 'global-ai-chat')]);
            }
            $data = [
                'name'          => $name,
                'type'          => $this->sanitize_agent_type($fields['type'] ?? 'support'),
                'model'         => $this->sanitize_agent_model($fields['model'] ?? 'gpt-4o-mini'),
                'display_mode'  => sanitize_text_field($fields['display_mode'] ?? 'widget'),
                'status'        => sanitize_text_field($fields['status'] ?? 'active'),
                'chat_enabled'  => intval($fields['chat_enabled'] ?? 1),
                'auto_sync_page'    => intval($fields['sync_page'] ?? 0),
                'auto_sync_post'    => intval($fields['sync_post'] ?? 0),
                'auto_sync_product' => intval($fields['sync_product'] ?? 0),
            ];
        } elseif ($tab === 'appearance') {
            $data = [
                'appearance_mode'  => sanitize_text_field($fields['appearance_mode'] ?? 'global'),
                'button_color'     => sanitize_hex_color($fields['color'] ?? '#4f46e5') ?: '#4f46e5',
                'chat_color'       => sanitize_hex_color($fields['chat_color'] ?? '') ?: '',
                'chat_title'       => sanitize_text_field($fields['chat_title'] ?? ''),
                'welcome_title'    => sanitize_text_field($fields['welcome_title'] ?? ''),
                'welcome_message'  => sanitize_textarea_field($fields['welcome_message'] ?? ''),
                'icon_type'        => sanitize_text_field($fields['icon_type'] ?? 'preset'),
                'icon_preset'      => sanitize_text_field($fields['icon_preset'] ?? 'chat-bubble'),
                'icon_custom'      => esc_url_raw($fields['icon_custom'] ?? ''),
                'icon_horizontal'  => sanitize_text_field($fields['icon_horizontal'] ?? 'right'),
                'icon_vertical'    => sanitize_text_field($fields['icon_vertical'] ?? 'bottom'),
            ];
        } elseif ($tab === 'prompt') {
            $data = [
                'custom_prompt' => wp_kses_post($fields['prompt'] ?? ''),
            ];
        } elseif ($tab === 'kb') {
            $data = [
                'auto_update_indexed' => intval($fields['auto_update_indexed'] ?? 0),
            ];
        } elseif ($tab === 'gcal') {
            $data = [
                'gcal_enabled'          => intval($fields['gcal_enabled'] ?? 0),
                'gcal_client_id'        => sanitize_text_field($fields['gcal_client_id'] ?? ''),
                'gcal_client_secret'    => $fields['gcal_client_secret'] ?? '',
                'gcal_calendar_id'      => sanitize_text_field($fields['gcal_calendar_id'] ?? 'primary'),
                'gcal_duration'         => intval($fields['gcal_duration'] ?? 30),
                'gcal_required_fields'  => wp_json_encode(is_array($fields['gcal_required_fields'] ?? null) ? array_map('sanitize_key', $fields['gcal_required_fields']) : []),
            ];
            // Encrypt client secret
            if (!empty($data['gcal_client_secret']) && class_exists('GrowthAI_Encryption')) {
                $data['gcal_client_secret'] = GrowthAI_Encryption::encrypt($data['gcal_client_secret']);
            }
        } elseif ($tab === 'leads') {
            $data = [
                'lead_enabled'    => intval($fields['lead_enabled'] ?? 0),
                'summary_enabled' => intval($fields['summary_enabled'] ?? 0),
                'summary_email'   => sanitize_email($fields['summary_email'] ?? ''),
                'lead_fields'     => wp_json_encode($this->sanitize_dynamic_list($fields['lead_fields'] ?? [], 'lead_fields')),
                'email_triggers'  => wp_json_encode($this->sanitize_dynamic_list($fields['email_triggers'] ?? [], 'email_triggers')),
                'push_triggers'   => wp_json_encode($this->sanitize_dynamic_list($fields['push_triggers'] ?? [])),
            ];
        } elseif ($tab === 'webhook') {
            $data = [
                'webhook_enabled'  => intval($fields['webhook_enabled'] ?? 0),
                'webhook_url'      => esc_url_raw($fields['webhook_url'] ?? ''),
                'webhook_secret'   => sanitize_text_field($fields['webhook_secret'] ?? ''),
                'webhook_triggers' => wp_json_encode($this->sanitize_dynamic_list($fields['webhook_triggers'] ?? [])),
            ];

            // Lead field → payload-key mapping. We merge the overrides into
            // the agent's existing lead_fields so the admin never loses the
            // original enabled/label state set on the Leads tab.
            if (isset($fields['lead_field_map']) && is_array($fields['lead_field_map'])) {
                $current = $agent_id > 0 ? GrowthAI_Agent::get_by_id($agent_id) : GrowthAI_Agent::get_default();
                if ($current) {
                    $lead_fields = json_decode($current->lead_fields ?? '[]', true);
                    if (!is_array($lead_fields)) $lead_fields = [];

                    $map = [];
                    foreach ($fields['lead_field_map'] as $src => $dst) {
                        $src = sanitize_key((string) $src);
                        $dst = self::sanitize_json_key((string) $dst);
                        if ($src !== '') {
                            $map[$src] = $dst;
                        }
                    }
                    foreach ($lead_fields as &$f) {
                        $k = $f['key'] ?? '';
                        if ($k === '' || !array_key_exists($k, $map)) continue;
                        $override = $map[$k];
                        if ($override === '' || $override === $k) {
                            unset($f['output_key']);
                        } else {
                            $f['output_key'] = $override;
                        }
                    }
                    unset($f);
                    $data['lead_fields'] = wp_json_encode(array_values($lead_fields));
                }
            }
        }

        if (empty($data)) {
            wp_send_json_error(['message' => esc_html__('Nenhum campo para guardar.', 'global-ai-chat')]);
        }

        $result = GrowthAI_Agent::update($agent_id, $data);
        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()]);
        }
        wp_send_json_success(['message' => esc_html__('Agente atualizado.', 'global-ai-chat')]);
    }

    /**
     * Sanitize dynamic list entries (lead fields, triggers).
     *
     * Sanitises lead_fields / email_triggers row arrays — strips invalid
     * shapes, normalises keys, dedupes. The set of allowed keys is open:
     * any field/trigger the admin posts is accepted as long as it has a
     * label. Filter `global_ai_chat_dynamic_list_allow` lets future code
     * narrow the allowlist per-context if needed.
     */
    private function sanitize_dynamic_list($value, string $context = ''): array {
        if (!is_array($value)) return [];
        $allow = apply_filters('global_ai_chat_dynamic_list_allow', null, $context);
        $out = [];
        $used_keys = [];
        foreach ($value as $entry) {
            if (!is_array($entry) || empty($entry['label'])) continue;
            $candidate_key = !empty($entry['key']) ? sanitize_key($entry['key']) : '';
            if (is_array($allow) && !in_array($candidate_key, $allow, true)) {
                continue;
            }
            $label = sanitize_text_field($entry['label']);
            $builtin = !empty($entry['builtin']);
            $enabled = !empty($entry['enabled']);
            $key = !empty($entry['key']) ? sanitize_key($entry['key']) : '';
            if (empty($key)) {
                $key = sanitize_key(mb_substr(sanitize_title($label), 0, 40));
                if (empty($key)) $key = 'custom_' . substr(md5($label), 0, 6);
            }
            $orig = $key;
            $n = 2;
            while (in_array($key, $used_keys, true)) {
                $key = $orig . '_' . $n++;
            }
            $used_keys[] = $key;
            $row = [
                'key'     => $key,
                'label'   => $label,
                'enabled' => $enabled,
                'builtin' => $builtin,
            ];
            if (!empty($entry['output_key'])) {
                $row['output_key'] = self::sanitize_json_key($entry['output_key']);
            }
            $out[] = $row;
        }
        return $out;
    }

    /**
     * Sanitize a JSON property name.
     * Keeps only [a-zA-Z0-9_], must start with a letter or underscore.
     * Returns '' when the input can't be rescued — callers then fall back
     * to the canonical `key`.
     */
    private static function sanitize_json_key(string $value): string {
        $value = trim($value);
        if ($value === '') return '';
        $value = preg_replace('/[^a-zA-Z0-9_]/', '', $value);
        if (!preg_match('/^[a-zA-Z_]/', $value)) {
            $value = '_' . $value;
        }
        return substr($value, 0, 64);
    }

    public function ajax_toggle_status(): void {
        check_ajax_referer('growthai_agents_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => esc_html__('Sem permissoes.', 'global-ai-chat')], 403);
        }

        $id = isset($_POST['id']) ? intval($_POST['id']) : 0;
        $current = isset($_POST['status']) ? sanitize_text_field(wp_unslash($_POST['status'])) : 'active';
        $new_status = $current === 'active' ? 'draft' : 'active';

        GrowthAI_Agent::update($id, ['status' => $new_status]);
        wp_send_json_success(['status' => $new_status]);
    }
}
