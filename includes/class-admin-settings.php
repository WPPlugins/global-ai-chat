<?php
/**
 * GrowthAI Chat — Admin Settings
 *
 * @package GrowthAI_Chat
 * @copyright 2026 Global AI
 * @license GPL-2.0-or-later
 */

if (!defined('ABSPATH')) {
    exit;
}

class GrowthAI_Admin_Settings {

    private $option_group = 'growthai_chat_options';
    private $page_slug = 'global-ai-chat';

    public function __construct() {
        add_action('admin_menu', [$this, 'add_menu_page']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_admin_assets']);
        add_action('wp_ajax_growthai_upload_document', [$this, 'handle_document_upload']);
        add_action('wp_ajax_growthai_delete_document', [$this, 'handle_document_delete']);
        add_action('wp_ajax_growthai_remove_api_key', [$this, 'handle_remove_api_key']);
        add_action('wp_ajax_growthai_check_unread', [$this, 'handle_check_unread']);
        add_filter('wp_redirect', [$this, 'redirect_after_save']);
        add_action('admin_notices', [$this, 'show_outdated_notice']);
        // Pro addon hooks any additional admin-ajax endpoints and admin_notices
        // via the `global_ai_chat_admin_boot` action (see GrowthAI_Extensions).
        do_action('global_ai_chat_admin_boot');
    }

    public function show_outdated_notice() {
        if (!current_user_can('manage_options')) return;
        if (get_option('growthai_chat_enabled', '0') !== '1') return;
        // The `_growthai_outdated` post meta is only ever set by the Pro
        // addon's auto-sync feature. Skip the query (and the notice) entirely
        // in Free so we don't run a WP_Query on every admin pageview.
        if (!GrowthAI_Extensions::feature_enabled('content_sync')) return;

        // Count outdated posts
        $outdated = get_posts([
            'post_type'      => ['page', 'post', 'product'],
            'post_status'    => 'publish',
            'meta_key'       => '_growthai_outdated', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
            'meta_value'     => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
            'posts_per_page' => -1,
            'fields'         => 'ids',
        ]);

        $count = count($outdated);
        if ($count === 0) return;

        $url = admin_url('admin.php?page=global-ai-chat&tab=knowledge');
        ?>
        <div class="notice is-dismissible" style="border-left:4px solid #dc3232;background:repeating-linear-gradient(135deg,#fff,#fff 10px,#fff5f5 10px,#fff5f5 20px);padding:0;overflow:hidden;">
            <div style="padding:12px 16px;display:flex;align-items:center;gap:12px;">
                <span style="font-size:28px;line-height:1;">&#9888;</span>
                <div>
                    <p style="margin:0 0 4px;font-weight:700;color:#dc3232;font-size:14px;">
                        <?php esc_html_e('Global AI Chat — Conteudo Desatualizado', 'global-ai-chat'); ?>
                    </p>
                    <p style="margin:0;color:#50575e;">
                        <?php
                        printf(
                            /* translators: %1$d: number of outdated content items */
                            esc_html__('Existem %1$d conteudo(s) com alteracoes nao sincronizadas. O agente de IA pode estar a fornecer informacoes incorretas aos visitantes.', 'global-ai-chat'),
                            intval( $count )
                        ); ?>
                        <a href="<?php echo esc_url($url); ?>" style="font-weight:600;color:#dc3232;text-decoration:underline;"><?php esc_html_e('Sincronize agora', 'global-ai-chat'); ?></a>
                    </p>
                </div>
            </div>
        </div>
        <?php
    }

    public function redirect_after_save( $location ) {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by options.php before this filter runs
        if ( isset($_POST['growthai_active_tab']) && strpos($location, 'options.php') === false ) {
            $tab = sanitize_key(wp_unslash($_POST['growthai_active_tab'])); // phpcs:ignore WordPress.Security.NonceVerification.Missing
            $allowed_tabs = apply_filters('global_ai_chat_allowed_tabs', ['general', 'appearance', 'compliance', 'cookies']);
            if ( in_array($tab, $allowed_tabs, true)
                 && strpos($location, 'page=global-ai-chat') !== false
                 && strpos($location, 'tab=') === false ) {
                $location = add_query_arg('tab', $tab, $location);
            }
        }
        return $location;
    }

    public function add_menu_page(): void {
        $menu_title = __('Global AI Chat', 'global-ai-chat');

        // Badge counter for unread conversations
        if (GrowthAI_Extensions::feature_enabled('push_notifications')) {
            $unread = GrowthAI_Conversations::count_unread();
            if ($unread > 0) {
                $menu_title .= ' <span class="awaiting-mod">' . $unread . '</span>';
            }
        }

        add_menu_page(
            __('Global AI Chat', 'global-ai-chat'),
            $menu_title,
            'manage_options',
            $this->page_slug,
            [$this, 'render_settings_page'],
            'dashicons-format-chat',
            80
        );

        // Rename the auto-created submenu from "GrowthAI Chat" to "Configuracoes"
        add_submenu_page(
            $this->page_slug,
            __('Configuracoes', 'global-ai-chat'),
            __('Configuracoes', 'global-ai-chat'),
            'manage_options',
            $this->page_slug,
            [$this, 'render_settings_page']
        );
    }

    public function enqueue_admin_assets(string $hook): void {
        // Push notifications script runs on ALL admin pages (for badge + browser notifications)
        if (GrowthAI_Extensions::feature_enabled('push_notifications') && current_user_can('manage_options')) {
            wp_enqueue_script('growthai-push-notifications', GROWTHAI_CHAT_PLUGIN_URL . 'admin/js/push-notifications.js', [], GROWTHAI_CHAT_VERSION, true);
            wp_localize_script('growthai-push-notifications', 'growthaiPush', [
                'ajaxUrl'   => admin_url('admin-ajax.php'),
                'nonce'     => wp_create_nonce('growthai_admin_nonce'),
                'pluginUrl' => GROWTHAI_CHAT_PLUGIN_URL,
            ]);
        }

        if ($hook !== 'toplevel_page_' . $this->page_slug) {
            return;
        }

        // Bust the browser cache on every CSS edit — wp.org installs
        // share the same version so a static GROWTHAI_CHAT_VERSION leaves
        // stale styles after a hot patch. filemtime() is the canonical
        // WP pattern for asset versioning.
        $css_path = GROWTHAI_CHAT_PLUGIN_DIR . 'admin/css/admin-style.css';
        $css_ver  = file_exists($css_path) ? filemtime($css_path) : GROWTHAI_CHAT_VERSION;

        wp_enqueue_style(
            'growthai-admin-style',
            GROWTHAI_CHAT_PLUGIN_URL . 'admin/css/admin-style.css',
            [],
            $css_ver
        );

        wp_enqueue_media();
        wp_enqueue_style('wp-color-picker');
        wp_enqueue_script('wp-color-picker');

        $js_path = GROWTHAI_CHAT_PLUGIN_DIR . 'admin/js/admin-script.js';
        $js_ver  = file_exists($js_path) ? filemtime($js_path) : GROWTHAI_CHAT_VERSION;
        wp_enqueue_script(
            'growthai-admin-script',
            GROWTHAI_CHAT_PLUGIN_URL . 'admin/js/admin-script.js',
            ['jquery', 'wp-color-picker'],
            $js_ver,
            true
        );

        wp_localize_script('growthai-admin-script', 'growthaiAdmin', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('growthai_admin_nonce'),
            'pluginUrl' => GROWTHAI_CHAT_PLUGIN_URL,
            'icons' => $this->get_available_icons(),
            'promptCharLimit' => GrowthAI_Extensions::prompt_char_limit(),
        ]);

        // Mobile pairing + QR library are Pro-side concerns (the mobile
        // app ships with the addon). Pro's GrowthAI_Mobile_Pairing
        // enqueues them when it boots, so Free no longer touches them.
    }

    private function get_available_icons(): array {
        $icons_dir = GROWTHAI_CHAT_PLUGIN_DIR . 'admin/icons/';
        $icons = [];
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
        return $icons;
    }

    public function register_settings(): void {
        // Determine active tab — nonce is verified by Settings API / options.php
        $active_tab = 'general';
        if ( isset($_GET['tab']) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $active_tab = sanitize_text_field(wp_unslash($_GET['tab'])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        } elseif ( isset($_POST['growthai_active_tab']) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
            $active_tab = sanitize_text_field(wp_unslash($_POST['growthai_active_tab'])); // phpcs:ignore WordPress.Security.NonceVerification.Missing
        }

        // The Pro addon registers its own tab-scoped settings via this action
        // (license, plan preference, etc). Free keeps its built-in cases below.
        do_action('global_ai_chat_register_settings', $active_tab, $this->option_group);

        switch ( $active_tab ) {
            case 'general':
                // OpenAI API key — sanitize_api_key validates the shape and
                // delegates to GrowthAI_Api_Key::save(), which encrypts
                // (AES-256-CBC) and stores ciphertext locally. The Pro
                // addon may additionally push the plaintext to its SaaS
                // by hooking `global_ai_chat_pre_save_openai_key`; Free
                // never leaves the site.
                register_setting($this->option_group, 'growthai_api_key', [
                    'type' => 'string',
                    'sanitize_callback' => [$this, 'sanitize_api_key'],
                    'default' => '',
                ]);
                // Opt-in: wipe all plugin data at uninstall. Default is off
                // so an accidental delete-and-reinstall doesn't cost the
                // admin their agents and conversation history.
                register_setting($this->option_group, 'growthai_delete_on_uninstall', [
                    'type' => 'boolean',
                    'sanitize_callback' => function ($v) { return $v ? 1 : 0; },
                    'default' => 0,
                ]);

                // Built-in SMTP relay lives in the Pro addon — Pro hooks
                // global_ai_chat_register_settings to add its own SMTP
                // setting registrations when the 'general' tab is active.
                break;

            case 'appearance':
                register_setting($this->option_group, 'growthai_welcome_title', [
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_text_field',
                    'default' => __('Como posso ajuda-lo hoje?', 'global-ai-chat'),
                ]);
                register_setting($this->option_group, 'growthai_welcome_message', [
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_textarea_field',
                    'default' => __('Envie uma mensagem e farei o meu melhor para o ajudar!', 'global-ai-chat'),
                ]);
                register_setting($this->option_group, 'growthai_icon_type', [
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_text_field',
                    'default' => 'preset',
                ]);
                register_setting($this->option_group, 'growthai_icon_preset', [
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_text_field',
                    'default' => 'chat-bubble',
                ]);
                register_setting($this->option_group, 'growthai_icon_custom', [
                    'type' => 'string',
                    'sanitize_callback' => 'esc_url_raw',
                    'default' => '',
                ]);
                register_setting($this->option_group, 'growthai_chat_title', [
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_text_field',
                    'default' => __('Assistente IA', 'global-ai-chat'),
                ]);
                // Colors, button position and the advanced widget knobs ship in
                // the Pro addon — Free uses the brand defaults via CSS variables.
                break;

            case 'compliance':
                register_setting($this->option_group, 'growthai_policy_page', [
                    'type' => 'integer',
                    'sanitize_callback' => 'absint',
                    'default' => 0,
                ]);
                register_setting($this->option_group, 'growthai_compliance_text', [
                    'type' => 'string',
                    'sanitize_callback' => 'wp_kses_post',
                    'default' => 'Este chat e operado por inteligencia artificial. Ao utilizar, aceita a nossa {policy_link}.',
                ]);
                break;

            case 'cookies':
                register_setting($this->option_group, 'growthai_cookie_banner_enabled', [
                    'type' => 'integer', 'sanitize_callback' => 'absint', 'default' => 0,
                ]);
                register_setting($this->option_group, 'growthai_cookie_banner_text', [
                    'type' => 'string', 'sanitize_callback' => 'wp_kses_post',
                    'default' => 'Utilizamos cookies essenciais para manter a sua conversa com o assistente de IA. Sem o seu consentimento, o chat nao funciona. Pode ver a lista detalhada antes de aceitar.',
                ]);
                register_setting($this->option_group, 'growthai_cookie_banner_bg', [
                    'type' => 'string', 'sanitize_callback' => 'sanitize_hex_color', 'default' => '#0f172a',
                ]);
                register_setting($this->option_group, 'growthai_cookie_banner_text_color', [
                    'type' => 'string', 'sanitize_callback' => 'sanitize_hex_color', 'default' => '#ffffff',
                ]);
                register_setting($this->option_group, 'growthai_cookie_banner_accept_label', [
                    'type' => 'string', 'sanitize_callback' => 'sanitize_text_field', 'default' => 'Aceitar',
                ]);
                register_setting($this->option_group, 'growthai_cookie_banner_reject_label', [
                    'type' => 'string', 'sanitize_callback' => 'sanitize_text_field', 'default' => 'Recusar',
                ]);
                register_setting($this->option_group, 'growthai_cookie_banner_details_label', [
                    'type' => 'string', 'sanitize_callback' => 'sanitize_text_field', 'default' => 'Ver cookies',
                ]);
                register_setting($this->option_group, 'growthai_cookie_banner_vertical', [
                    'type' => 'string',
                    'sanitize_callback' => function ($v) { return in_array($v, ['top', 'center', 'bottom'], true) ? $v : 'bottom'; },
                    'default' => 'bottom',
                ]);
                register_setting($this->option_group, 'growthai_cookie_banner_horizontal', [
                    'type' => 'string',
                    'sanitize_callback' => function ($v) { return in_array($v, ['left', 'center', 'right'], true) ? $v : 'center'; },
                    'default' => 'center',
                ]);
                register_setting($this->option_group, 'growthai_cookie_banner_width', [
                    'type' => 'integer',
                    'sanitize_callback' => function ($v) { $n = absint($v); return $n > 0 ? min($n, 2000) : 820; },
                    'default' => 820,
                ]);
                register_setting($this->option_group, 'growthai_cookie_banner_width_unit', [
                    'type' => 'string',
                    'sanitize_callback' => function ($v) { return $v === '%' ? '%' : 'px'; },
                    'default' => 'px',
                ]);
                break;
        }
    }

    /**
     * Sanitize a dynamic list of {key, label, enabled, builtin} entries.
     */
    public function sanitize_field_list( $value ) {
        if (!is_array($value)) return [];
        $out = [];
        $used_keys = [];
        foreach ($value as $entry) {
            if (!is_array($entry) || empty($entry['label'])) continue;
            $label = sanitize_text_field($entry['label']);
            $builtin = !empty($entry['builtin']) ? true : false;
            $enabled = !empty($entry['enabled']) ? true : false;
            $key = !empty($entry['key']) ? sanitize_key($entry['key']) : '';
            if (empty($key)) {
                // Auto-generate from label
                $key = sanitize_key(mb_substr(sanitize_title($label), 0, 40));
                if (empty($key)) $key = 'custom_' . substr(md5($label), 0, 6);
            }
            // Ensure unique
            $orig = $key;
            $n = 2;
            while (in_array($key, $used_keys, true)) {
                $key = $orig . '_' . $n;
                $n++;
            }
            $used_keys[] = $key;
            $out[] = [
                'key'     => $key,
                'label'   => $label,
                'enabled' => $enabled,
                'builtin' => $builtin,
            ];
        }
        return $out;
    }

    /**
     * Sanitize an array of slug keys.
     */
    public function sanitize_key_array( $value ) {
        if (!is_array($value)) return [];
        $out = [];
        foreach ($value as $v) {
            $v = sanitize_key($v);
            if (!empty($v)) $out[] = $v;
        }
        return array_values(array_unique($out));
    }

    /**
     * Render one row of a dynamic field/trigger list.
     */
    private function render_dynamic_row(string $option, int $index, array $item): void {
        $key     = $item['key'] ?? '';
        $label   = $item['label'] ?? '';
        $enabled = !empty($item['enabled']);
        $builtin = !empty($item['builtin']);
        ?>
        <div class="growthai-dynamic-row" data-builtin="<?php echo $builtin ? '1' : '0'; ?>">
            <label class="growthai-toggle" style="flex-shrink:0;">
                <input type="hidden" name="<?php echo esc_attr($option); ?>[<?php echo esc_attr( absint( $index ) ); ?>][enabled]" value="0" />
                <input type="checkbox" name="<?php echo esc_attr($option); ?>[<?php echo esc_attr( absint( $index ) ); ?>][enabled]" value="1" <?php checked($enabled); ?> />
                <span class="growthai-toggle-slider"></span>
            </label>
            <input type="text" name="<?php echo esc_attr($option); ?>[<?php echo esc_attr( absint( $index ) ); ?>][label]"
                   value="<?php echo esc_attr($label); ?>"
                   <?php echo $builtin ? 'readonly' : ''; ?> class="growthai-dynamic-label" />
            <input type="hidden" name="<?php echo esc_attr($option); ?>[<?php echo esc_attr( absint( $index ) ); ?>][key]" value="<?php echo esc_attr($key); ?>" />
            <input type="hidden" name="<?php echo esc_attr($option); ?>[<?php echo esc_attr( absint( $index ) ); ?>][builtin]" value="<?php echo $builtin ? '1' : '0'; ?>" />
            <?php if (!$builtin) : ?>
                <button type="button" class="button-link growthai-remove-row" title="<?php esc_attr_e('Remover', 'global-ai-chat'); ?>" style="color:#dc3232;">
                    <span class="dashicons dashicons-trash"></span>
                </button>
            <?php else : ?>
                <span class="growthai-dynamic-badge" title="<?php esc_attr_e('Campo padrao', 'global-ai-chat'); ?>">
                    <span class="dashicons dashicons-lock" style="font-size:14px;width:14px;height:14px;line-height:14px;"></span>
                </span>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Settings API callback for the OpenAI key field.
     *
     * Preserves the raw bytes of the submitted key (do NOT call
     * sanitize_text_field — it strips some valid key characters per
     * the wp.org reviewer feedback). The actual storage is delegated
     * to GrowthAI_Api_Key::save(), which encrypts locally and lets
     * the Pro addon push to SaaS via the
     * global_ai_chat_pre_save_openai_key filter.
     *
     * The value returned here is what Settings API writes into
     * `growthai_api_key` — which we repurpose as the masked display
     * fingerprint, not the plaintext.
     */
    public function sanitize_api_key( $value ) {
        // Re-entrancy guard. Two distinct WP behaviours can re-enter this
        // callback within one request:
        //   (1) Settings API calls the sanitize callback twice per submit
        //       (long-standing core quirk).
        //   (2) update_option('growthai_api_key', $fp) inside save() fires
        //       the `sanitize_option_growthai_api_key` filter, which WP
        //       routes back to this same callback. If we re-enter the
        //       validation flow there, the placeholder check would return
        //       an empty string and update_option would persist nothing.
        //
        // Once we have decided what the fingerprint should be, every
        // subsequent invocation in this request must echo the input
        // unchanged so writes propagate intact.
        static $already_handled = false;
        if ($already_handled) {
            return is_string($value) ? $value : '';
        }

        $current_fingerprint = get_option('growthai_api_key', '');

        if (is_null($value) || !is_string($value) || trim($value) === '') {
            return $current_fingerprint;
        }

        // Keep the currently saved key when the form re-rendered the
        // masked placeholder back to us (user didn't change anything).
        if (strpos($value, '•') !== false || strpos($value, '*') !== false || strpos($value, '…') !== false) {
            return $current_fingerprint;
        }

        // Whitespace trim is safe (cosmetic) but we do NOT call
        // sanitize_text_field — the reviewer flagged that explicitly.
        $raw = trim($value);

        // Shape check: OpenAI keys are URL-safe alphanumerics with
        // dashes/underscores, 20-200 chars.
        if (!preg_match('/^[A-Za-z0-9_\\-]{20,200}$/', $raw)) {
            $already_handled = true;
            add_settings_error(
                'growthai_messages',
                'invalid_openai_key',
                esc_html__('Chave OpenAI invalida — formato nao reconhecido.', 'global-ai-chat'),
                'error'
            );
            return $current_fingerprint;
        }

        // Trip the guard BEFORE save() so the recursive sanitize_option
        // call (fired by update_option inside save) is short-circuited.
        $already_handled = true;
        $result = GrowthAI_Api_Key::save($raw);

        if (empty($result['success'])) {
            add_settings_error(
                'growthai_messages',
                'api_key_save_failed',
                esc_html(sprintf(
                    /* translators: %s: error message from the save handler */
                    __('Erro ao guardar a chave OpenAI: %s', 'global-ai-chat'),
                    $result['message'] ?? __('erro desconhecido.', 'global-ai-chat')
                )),
                'error'
            );
            return $current_fingerprint;
        }

        $new_fp = $result['fingerprint'] ?? get_option('growthai_api_key', '');
        $tail = substr($new_fp, -4);
        add_settings_error(
            'growthai_messages',
            'api_key_saved',
            $tail !== ''
                ? sprintf(
                    /* translators: %s: last 4 chars of the saved key */
                    esc_html__('Chave OpenAI guardada com sucesso (termina em %s).', 'global-ai-chat'),
                    esc_html($tail)
                )
                : esc_html__('Chave OpenAI guardada com sucesso.', 'global-ai-chat'),
            'updated'
        );
        return $new_fp;
    }

    public function render_settings_page(): void {
        if (!current_user_can('manage_options')) {
            return;
        }

        $active_tab = isset($_GET['tab']) ? sanitize_text_field(wp_unslash($_GET['tab'])) : 'general'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $tabs = [
            'general' => __('Geral', 'global-ai-chat'),
            'appearance' => __('Aparência Global', 'global-ai-chat'),
            'compliance' => __('Conformidade', 'global-ai-chat'),
            'cookies' => __('Cookies', 'global-ai-chat'),
        ];
        // Pro addon injects extra tabs (License, Plan, Mobile, Analytics).
        // Each entry must be ['key' => ..., 'label' => ..., 'icon' => ...].
        $extra_tabs = apply_filters('global_ai_chat_admin_tabs', []);
        if (is_array($extra_tabs)) {
            foreach ($extra_tabs as $t) {
                if (isset($t['key'], $t['label'])) {
                    $tabs[$t['key']] = $t['label'];
                }
            }
        }

        $tab_icons = [
            'general' => 'dashicons-admin-generic',
            'appearance' => 'dashicons-art',
            'compliance' => 'dashicons-privacy',
            // Dashicons has no cookie glyph; we render an inline SVG below
            // when this empty value is detected.
            'cookies' => '',
        ];
        if (is_array($extra_tabs)) {
            foreach ($extra_tabs as $t) {
                if (isset($t['key'])) {
                    $tab_icons[$t['key']] = $t['icon'] ?? 'dashicons-admin-plugins';
                }
            }
        }

        $cookie_svg = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px;margin-right:4px;"><path d="M12 2a10 10 0 1 0 10 10 4 4 0 0 1-5-5 4 4 0 0 1-5-5z"/><circle cx="8.5" cy="8.5" r="0.8"/><circle cx="15" cy="11" r="0.8"/><circle cx="10" cy="14" r="0.8"/><circle cx="15.5" cy="16.5" r="0.8"/></svg>';
        ?>
        <div class="wrap growthai-wrap">
            <h1 class="wp-heading-inline" style="display:none;"><?php echo esc_html(get_admin_page_title()); ?></h1>
            <hr class="wp-header-end" />
            <?php
            // This page is registered with add_menu_page (not add_options_page),
            // so the Settings API does not auto-flush its notices. Call it
            // explicitly so success / error messages from sanitize callbacks
            // appear after the options.php redirect.
            settings_errors('growthai_messages');
            ?>

            <div class="growthai-admin-header">
                <div class="growthai-admin-header-left">
                    <img src="<?php echo esc_url(GROWTHAI_CHAT_PLUGIN_URL . 'admin/img/logo-globalai-white.png'); ?>" alt="Global AI" />
                </div>
                <span class="growthai-admin-header-title">Global AI Chat</span>
                <span class="growthai-admin-header-version">v<?php echo esc_html(GROWTHAI_CHAT_VERSION); ?></span>
            </div>

            <nav class="growthai-tabs">
                <?php foreach ($tabs as $tab_key => $tab_label) : ?>
                    <a href="?page=<?php echo esc_attr($this->page_slug); ?>&tab=<?php echo esc_attr($tab_key); ?>"
                       class="growthai-tab <?php echo $active_tab === $tab_key ? 'growthai-tab-active' : ''; ?>">
                        <?php if ($tab_key === 'cookies') : ?>
                            <?php echo $cookie_svg; // phpcs:ignore WordPress.Security.EscapeOutput ?>
                        <?php else : ?>
                            <span class="dashicons <?php echo esc_attr($tab_icons[$tab_key] ?? ''); ?>"></span>
                        <?php endif; ?>
                        <?php echo esc_html($tab_label); ?>
                    </a>
                <?php endforeach; ?>
            </nav>
            <form method="post" action="options.php" class="growthai-form">
                <?php settings_fields($this->option_group); ?>
                <input type="hidden" name="growthai_active_tab" value="<?php echo esc_attr($active_tab); ?>" />

                <?php if ($active_tab === 'general') : ?>
                    <?php $this->render_general_tab(); ?>
                <?php elseif ($active_tab === 'appearance') : ?>
                    <?php $this->render_appearance_tab(); ?>
                <?php elseif ($active_tab === 'compliance') : ?>
                    <?php $this->render_compliance_tab(); ?>
                <?php elseif ($active_tab === 'cookies') : ?>
                    <?php $this->render_cookies_tab(); ?>
                <?php else : ?>
                    <?php
                    // Pro-injected tabs render through this action.
                    do_action('global_ai_chat_render_tab', $active_tab);
                    ?>
                <?php endif; ?>

                <?php
                // Pro-injected tabs render their own submit buttons; the
                // built-in tabs use the standard Settings API submit.
                $builtin = ['general', 'appearance', 'compliance', 'cookies'];
                if (in_array($active_tab, $builtin, true)) :
                    submit_button(__('Guardar Alteracoes', 'global-ai-chat'));
                endif;
                ?>
            </form>
        </div>
        <?php
    }


    /**
     * "Geral" tab — currently hosts the customer-supplied OpenAI API key.
     * The plaintext is encrypted (AES-256-CBC) and stored locally; only
     * the masked fingerprint is shown back in the form. Saving an empty
     * value removes the key. Pro may optionally push the plaintext to
     * its SaaS via the global_ai_chat_pre_save_openai_key filter.
     */
    private function render_general_tab(): void {
        $fingerprint = GrowthAI_Api_Key::fingerprint();
        $has_key = $fingerprint !== '';
        ?>
        <div class="growthai-section">

            <?php
            // Info-only promotional card pointing to the separately-
            // distributed Pro addon. No locked features, no buy CTA inside
            // the plugin — just an outbound link to globalai.software.
            // Filter `global_ai_chat_show_pro_banner` lets installations
            // (or the Pro addon itself) hide it.
            $banner_visible = (bool) apply_filters('global_ai_chat_show_pro_banner', true);
            if ($banner_visible) :
                $pro_url = 'https://globalai.software/plugin-global-ai-chat';
                $pro_features = [
                    ['icon' => 'groups',           'label' => __('Multi-agente avancado', 'global-ai-chat')],
                    ['icon' => 'smartphone',       'label' => __('App movel iOS + Android', 'global-ai-chat')],
                    ['icon' => 'format-chat',      'label' => __('Atendimento humano em tempo real', 'global-ai-chat')],
                    ['icon' => 'calendar-alt',     'label' => __('Agendamento Google Calendar', 'global-ai-chat')],
                    ['icon' => 'rest-api',         'label' => __('Webhooks para CRM / Zapier / n8n', 'global-ai-chat')],
                    ['icon' => 'update',           'label' => __('Sync automatico de paginas e artigos', 'global-ai-chat')],
                    ['icon' => 'welcome-write-blog','label' => __('Gerador de prompts com IA', 'global-ai-chat')],
                    ['icon' => 'chart-bar',        'label' => __('Analytics e relatorios', 'global-ai-chat')],
                ];
                ?>
                <div class="growthai-pro-banner">
                    <div class="growthai-pro-banner-header">
                        <div class="growthai-pro-banner-title">
                            <span class="growthai-pro-banner-eyebrow"><?php esc_html_e('Disponivel separadamente', 'global-ai-chat'); ?></span>
                            <h2><?php esc_html_e('Global AI Chat Pro', 'global-ai-chat'); ?></h2>
                            <p><?php esc_html_e('Tudo o que precisas para escalar o teu chat — funcionalidades extra distribuidas como addon separado, instalado em paralelo a este plugin.', 'global-ai-chat'); ?></p>
                        </div>
                        <a href="<?php echo esc_url($pro_url); ?>" target="_blank" rel="noopener" class="growthai-pro-banner-cta">
                            <?php esc_html_e('Saber mais', 'global-ai-chat'); ?>
                            <span class="dashicons dashicons-external" style="font-size:14px;width:14px;height:14px;line-height:14px;vertical-align:-2px;"></span>
                        </a>
                    </div>
                    <div class="growthai-pro-banner-grid">
                        <?php foreach ($pro_features as $f) : ?>
                            <div class="growthai-pro-banner-item">
                                <span class="dashicons dashicons-<?php echo esc_attr($f['icon']); ?>"></span>
                                <span><?php echo esc_html($f['label']); ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

            <?php
            // Optional extension point — extensions can render content
            // above the OpenAI-key card (license panels, etc.). Free ships
            // nothing here.
            do_action('global_ai_chat_render_above_api_key');
            ?>

            <div class="growthai-card" style="margin-bottom:16px;">
                <h2 style="margin:0 0 8px;display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                    <span class="dashicons dashicons-admin-network" style="color:#4f46e5;"></span>
                    <?php esc_html_e('Chave OpenAI', 'global-ai-chat'); ?>
                    <?php if ($has_key) : ?>
                        <span style="display:inline-flex;align-items:center;gap:4px;background:#dcfce7;color:#166534;border:1px solid #86efac;padding:2px 10px;border-radius:999px;font-size:11px;font-weight:600;letter-spacing:0.02em;">
                            <span class="dashicons dashicons-yes-alt" style="font-size:14px;width:14px;height:14px;line-height:14px;"></span>
                            <?php esc_html_e('Configurada', 'global-ai-chat'); ?>
                        </span>
                    <?php endif; ?>
                </h2>
                <p style="color:#64748b;margin:0 0 16px;font-size:13px;">
                    <?php esc_html_e('A chave e usada para gerar respostas do agente IA. Fica armazenada cifrada (AES-256-CBC) na base de dados do site e so e descifrada no momento da chamada a OpenAI.', 'global-ai-chat'); ?>
                </p>

                <?php
                // Free always BYOK. Pro plans that route through a managed-
                // token quota render their own "you don't need a key" notice
                // via the `global_ai_chat_render_general_extras` action below.
                ?>
                <div id="growthai-openai-key-box">
                    <label for="growthai_api_key" style="display:block;font-weight:600;margin-bottom:6px;">
                        <?php esc_html_e('OpenAI API Key', 'global-ai-chat'); ?>
                    </label>

                    <?php if ($has_key) : $masked = GrowthAI_Api_Key::masked_display(); ?>
                        <!-- Locked view: shows the saved key as head•••tail. -->
                        <div id="growthai-key-locked-view" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;max-width:520px;">
                            <input
                                type="text"
                                id="growthai-key-locked-display"
                                value="<?php echo esc_attr($masked); ?>"
                                readonly
                                aria-readonly="true"
                                class="regular-text"
                                style="flex:1;min-width:280px;font-family:monospace;background:#f1f5f9;color:#475569;cursor:not-allowed;"
                            />
                            <button type="button" id="growthai-replace-openai-key" class="button">
                                <span class="dashicons dashicons-edit" style="font-size:14px;width:14px;height:14px;line-height:14px;vertical-align:-2px;"></span>
                                <?php esc_html_e('Substituir', 'global-ai-chat'); ?>
                            </button>
                            <button type="button" id="growthai-remove-openai-key" class="button" style="color:#dc3232;border-color:#fecaca;">
                                <span class="dashicons dashicons-trash" style="font-size:14px;width:14px;height:14px;line-height:14px;vertical-align:-2px;"></span>
                                <?php esc_html_e('Remover', 'global-ai-chat'); ?>
                            </button>
                        </div>
                        <p style="color:#16a34a;margin:8px 0 0;font-size:12px;">
                            <span class="dashicons dashicons-shield" style="font-size:13px;width:13px;height:13px;line-height:13px;vertical-align:-2px;"></span>
                            <?php esc_html_e('Chave activa, cifrada AES-256-CBC. So as iniciais e finais sao mostradas.', 'global-ai-chat'); ?>
                        </p>

                        <!-- Editable view: hidden until user clicks Substituir. -->
                        <div id="growthai-key-edit-view" style="display:none;margin-top:4px;">
                            <input
                                type="password"
                                id="growthai_api_key"
                                name="growthai_api_key"
                                value=""
                                placeholder="sk-..."
                                autocomplete="new-password"
                                class="regular-text"
                                style="width:100%;max-width:520px;font-family:monospace;"
                            />
                            <p style="margin:6px 0 0;font-size:12px;color:#94a3b8;">
                                <?php esc_html_e('Cola a nova chave e clica em "Guardar Alteracoes". Deixa em branco e cancela para manter a actual.', 'global-ai-chat'); ?>
                                &nbsp;
                                <a href="#" id="growthai-cancel-replace-openai-key" style="color:#64748b;"><?php esc_html_e('Cancelar', 'global-ai-chat'); ?></a>
                            </p>
                        </div>

                        <?php
                        $remove_q  = esc_html__('Remover a chave OpenAI? O agente deixara de responder ate configurares uma nova.', 'global-ai-chat');
                        $remove_err = esc_html__('Erro ao remover. Tenta novamente.', 'global-ai-chat');
                        $key_replace_js = "(function(){\n"
                            . "  var lockedView=document.getElementById('growthai-key-locked-view');\n"
                            . "  var editView=document.getElementById('growthai-key-edit-view');\n"
                            . "  var replaceBtn=document.getElementById('growthai-replace-openai-key');\n"
                            . "  var cancelLink=document.getElementById('growthai-cancel-replace-openai-key');\n"
                            . "  var removeBtn=document.getElementById('growthai-remove-openai-key');\n"
                            . "  var input=document.getElementById('growthai_api_key');\n"
                            . "  replaceBtn&&replaceBtn.addEventListener('click',function(){lockedView.style.display='none';editView.style.display='block';if(input)input.focus();});\n"
                            . "  cancelLink&&cancelLink.addEventListener('click',function(e){e.preventDefault();editView.style.display='none';lockedView.style.display='flex';if(input)input.value='';});\n"
                            . "  removeBtn&&removeBtn.addEventListener('click',function(){if(!confirm(" . wp_json_encode($remove_q) . "))return;jQuery.post(ajaxurl,{action:'growthai_remove_api_key',nonce:(window.growthaiAdmin&&window.growthaiAdmin.nonce)||''}).done(function(){window.location.reload();}).fail(function(){alert(" . wp_json_encode($remove_err) . ");});});\n"
                            . "})();";
                        wp_add_inline_script('growthai-admin-script', $key_replace_js);
                        ?>
                    <?php else : ?>
                        <input
                            type="password"
                            id="growthai_api_key"
                            name="growthai_api_key"
                            value=""
                            placeholder="sk-..."
                            autocomplete="new-password"
                            class="regular-text"
                            style="width:100%;max-width:520px;font-family:monospace;"
                            <?php disabled($needs_license_first); ?>
                        />
                        <p style="color:#94a3b8;margin:6px 0 0;font-size:12px;">
                            <?php esc_html_e('Obtem a tua chave em platform.openai.com/api-keys.', 'global-ai-chat'); ?>
                        </p>
                    <?php endif; ?>
                </div>
            </div>

            <?php $delete_on_uninstall = (bool) get_option('growthai_delete_on_uninstall', 0); ?>
            <div class="growthai-card" style="margin-bottom:16px;">
                <h2 style="margin:0 0 8px;display:flex;align-items:center;gap:8px;">
                    <span class="dashicons dashicons-database" style="color:#dc3232;"></span>
                    <?php esc_html_e('Remover dados ao desinstalar', 'global-ai-chat'); ?>
                </h2>
                <p style="color:#64748b;margin:0 0 14px;font-size:13px;">
                    <?php esc_html_e('Por defeito, ao eliminar o plugin o WordPress apaga apenas os ficheiros — as tuas conversas, agentes e definicoes ficam guardados no caso de reinstalares. Ativa a opcao abaixo apenas se queres que TUDO seja eliminado na proxima desinstalacao.', 'global-ai-chat'); ?>
                </p>

                <label style="display:flex;align-items:flex-start;gap:10px;cursor:pointer;">
                    <input type="hidden" name="growthai_delete_on_uninstall" value="0" />
                    <input type="checkbox" name="growthai_delete_on_uninstall" value="1" <?php checked($delete_on_uninstall, true); ?> style="margin-top:3px;" />
                    <span>
                        <strong><?php esc_html_e('Eliminar todos os dados ao desinstalar', 'global-ai-chat'); ?></strong><br>
                        <span style="color:#64748b;font-size:12px;">
                            <?php esc_html_e('Inclui: tabela de conversas, agentes, todas as definicoes (growthai_*), transients e cron jobs. Irreversivel.', 'global-ai-chat'); ?>
                        </span>
                    </span>
                </label>
            </div>

            <?php
            // Pro injects extra cards into Geral here (e.g. white-label
            // toggle to hide the upsell footer in the chat widget).
            do_action('global_ai_chat_render_general_extras');
            ?>
        </div>
        <?php
    }

    private function render_appearance_tab(): void {
        $icon_type = get_option('growthai_icon_type', 'preset');
        $icon_preset = get_option('growthai_icon_preset', 'chat-bubble');
        $icon_custom = get_option('growthai_icon_custom', '');
        // Translate the fallback at render-time so the admin sees its current
        // locale rather than the raw default stored in register_setting.
        $chat_title = get_option('growthai_chat_title') ?: __('Assistente IA', 'global-ai-chat');
        $welcome_title = get_option('growthai_welcome_title') ?: __('Como posso ajuda-lo hoje?', 'global-ai-chat');
        $welcome_message = get_option('growthai_welcome_message') ?: __('Envie uma mensagem e farei o meu melhor para o ajudar!', 'global-ai-chat');
        ?>
        <div class="growthai-section">

            <!-- Card: Icon -->
            <div class="growthai-card">
                <h3 style="margin-top:0;"><?php esc_html_e('Icone do Botao', 'global-ai-chat'); ?></h3>
                <div class="growthai-field-group">
                    <fieldset>
                        <label style="margin-right:16px;">
                            <input type="radio" name="growthai_icon_type" value="preset"
                                <?php checked($icon_type, 'preset'); ?> />
                            <?php esc_html_e('Escolher da galeria', 'global-ai-chat'); ?>
                        </label>
                        <label>
                            <input type="radio" name="growthai_icon_type" value="custom"
                                <?php checked($icon_type, 'custom'); ?> />
                            <?php esc_html_e('Upload personalizado', 'global-ai-chat'); ?>
                        </label>
                    </fieldset>

                    <div id="growthai-icons-gallery" class="growthai-icons-gallery" style="<?php echo $icon_type === 'custom' ? 'display:none;' : ''; ?>">
                    </div>
                    <input type="hidden" name="growthai_icon_preset" id="growthai_icon_preset"
                           value="<?php echo esc_attr($icon_preset); ?>" />

                    <div id="growthai-icon-upload" style="<?php echo $icon_type === 'preset' ? 'display:none;' : ''; ?>">
                        <button type="button" class="button" id="growthai-upload-icon-btn">
                            <?php esc_html_e('Selecionar Imagem', 'global-ai-chat'); ?>
                        </button>
                        <?php if ($icon_custom) : ?>
                            <img src="<?php echo esc_url($icon_custom); ?>" class="growthai-icon-preview" />
                        <?php endif; ?>
                        <input type="hidden" name="growthai_icon_custom" id="growthai_icon_custom"
                               value="<?php echo esc_url($icon_custom); ?>" />
                    </div>
                </div>
            </div>

            <!-- Card: Texts -->
            <div class="growthai-card">
                <h3 style="margin-top:0;"><?php esc_html_e('Textos', 'global-ai-chat'); ?></h3>
                <div class="growthai-field-group">
                    <label class="growthai-field-label" for="growthai_chat_title"><?php esc_html_e('Titulo do Chat', 'global-ai-chat'); ?></label>
                    <input type="text" name="growthai_chat_title" id="growthai_chat_title"
                           value="<?php echo esc_attr($chat_title); ?>" style="width:100%;max-width:400px;" />
                </div>
                <div class="growthai-field-group">
                    <label class="growthai-field-label" for="growthai_welcome_title"><?php esc_html_e('Balao de chamada (icone)', 'global-ai-chat'); ?></label>
                    <input type="text" name="growthai_welcome_title" id="growthai_welcome_title"
                           value="<?php echo esc_attr($welcome_title); ?>" style="width:100%;max-width:400px;" />
                    <p class="description"><?php esc_html_e('Texto do balao que aparece junto ao icone do chat para chamar a atencao do visitante.', 'global-ai-chat'); ?></p>
                </div>
                <div class="growthai-field-group">
                    <label class="growthai-field-label" for="growthai_welcome_message"><?php esc_html_e('Mensagem inicial do chat', 'global-ai-chat'); ?></label>
                    <textarea name="growthai_welcome_message" id="growthai_welcome_message" rows="3" style="width:100%;"><?php echo esc_textarea($welcome_message); ?></textarea>
                    <p class="description"><?php esc_html_e('Primeira mensagem mostrada quando o chat abre. Aceita varias linhas.', 'global-ai-chat'); ?></p>
                </div>
            </div>

            <?php
            // Pro injects the colour pickers + advanced widget knobs here
            // (gated on `advanced_widget` plan feature). Free renders the
            // upsell banner above instead.
            do_action('global_ai_chat_render_appearance_extras');
            ?>

            <!-- Preview -->
            <div class="growthai-card">
                <h3 style="margin-top:0;"><?php esc_html_e('Preview', 'global-ai-chat'); ?></h3>
                <div id="growthai-preview" class="growthai-preview"></div>
            </div>

        </div>
        <?php
    }

    public function handle_check_unread(): void {
        check_ajax_referer('growthai_admin_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error([], 403);
        }
        $count = GrowthAI_Conversations::count_unread();

        // Get latest unread for notification
        global $wpdb;
        $table = $wpdb->prefix . GrowthAI_Conversations::TABLE;
        $latest = $wpdb->get_row("SELECT id, lead_name, lead_email, human_requested, lead_info_collected FROM {$table} WHERE admin_read = 0 AND (lead_info_collected = 1 OR human_requested = 1) ORDER BY updated_at DESC LIMIT 1"); // phpcs:ignore WordPress.DB

        $notification = null;
        if ($latest) {
            $name = $latest->lead_name ?: ($latest->lead_email ?: __('Visitante', 'global-ai-chat'));
            if ($latest->human_requested) {
                $notification = [
                    'title' => esc_html__('Contacto humano pedido', 'global-ai-chat'),
                    /* translators: %s: visitor name or email */
                    'body'  => sprintf(esc_html__('%s pediu para falar com um humano.', 'global-ai-chat'), $name),
                ];
            } else {
                $notification = [
                    'title' => esc_html__('Novo lead recolhido', 'global-ai-chat'),
                    /* translators: %s: visitor name or email */
                    'body'  => sprintf(esc_html__('%s foi classificado como lead.', 'global-ai-chat'), $name),
                ];
            }
        }

        wp_send_json_success(['count' => $count, 'notification' => $notification]);
    }

    private function render_compliance_tab(): void {
        $policy_page = get_option('growthai_policy_page', 0);
        $compliance_text = get_option('growthai_compliance_text') ?:
            __('Este chat e operado por inteligencia artificial. Ao utilizar, aceita a nossa {policy_link}.', 'global-ai-chat');
        ?>
        <div class="growthai-section">

            <div class="growthai-card">
                <h3 style="margin-top:0;"><?php esc_html_e('Conformidade e Politica', 'global-ai-chat'); ?></h3>
                <div class="growthai-field-group">
                    <label class="growthai-field-label" for="growthai_policy_page"><?php esc_html_e('Pagina de Politica de Uso de IA', 'global-ai-chat'); ?></label>
                    <?php wp_dropdown_pages([
                        'name' => 'growthai_policy_page',
                        'id' => 'growthai_policy_page',
                        'selected' => absint( $policy_page ),
                        'show_option_none' => esc_html__('-- Selecionar pagina --', 'global-ai-chat'),
                        'option_none_value' => '0',
                    ]); ?>
                    <p class="description"><?php esc_html_e('Pagina com a politica de uso de IA do site.', 'global-ai-chat'); ?></p>
                </div>
                <div class="growthai-field-group">
                    <label class="growthai-field-label" for="growthai_compliance_text"><?php esc_html_e('Texto de Conformidade UE', 'global-ai-chat'); ?></label>
                    <textarea name="growthai_compliance_text" id="growthai_compliance_text"
                              rows="4" style="width:100%;"
                    ><?php echo esc_textarea($compliance_text); ?></textarea>
                    <p class="description">
                        <?php esc_html_e('Use {policy_link} onde deseja que o link para a politica apareca.', 'global-ai-chat'); ?>
                    </p>
                </div>
            </div>

            <div class="growthai-card">
                <h3 style="margin-top:0;"><?php esc_html_e('Preview', 'global-ai-chat'); ?></h3>
                <div id="growthai-compliance-preview" class="growthai-compliance-preview"></div>
            </div>

        </div>
        <?php
    }

    /**
     * Single source of truth for the cookies / local storage this plugin
     * sets on a visitor's browser. Used both by the admin tab (to list
     * them) and localised to the frontend JS so the banner modal shows
     * exactly the same content — no drift.
     *
     * purpose values align with the ePrivacy / GDPR wording:
     *   - "strictly_necessary": still needs consent when the chat itself
     *     is an optional, visitor-initiated feature (as is our case).
     *   - "functional": remembers user's preferences.
     */
    public static function get_cookie_catalog(): array {
        return [
            [
                'name'     => 'growthai_cookie_consent',
                'storage'  => 'localStorage',
                'purpose'  => 'functional',
                'duration' => '12 meses',
                'label'    => __('Registo de consentimento', 'global-ai-chat'),
                'desc'     => __('Guarda a sua escolha (aceitar/recusar) para nao pedir o consentimento novamente em cada visita. Nao contem dados pessoais — apenas "aceite" ou "recusado" e a data.', 'global-ai-chat'),
            ],
            [
                'name'     => 'growthai_chat_session',
                'storage'  => 'localStorage',
                'purpose'  => 'strictly_necessary',
                'duration' => 'Persistente',
                'label'    => __('ID da sessão de chat', 'global-ai-chat'),
                'desc'     => __('Identificador unico aleatorio atribuido ao seu browser. Permite o agente de IA continuar a mesma conversa entre paginas e carregamentos. Sem este cookie o chat nao funciona.', 'global-ai-chat'),
            ],
            [
                'name'     => 'growthai_chat',
                'storage'  => 'localStorage',
                'purpose'  => 'strictly_necessary',
                'duration' => 'Persistente',
                'label'    => __('Historico da conversa', 'global-ai-chat'),
                'desc'     => __('Guarda localmente as mensagens trocadas com o agente de IA para que ao recarregar a pagina o historico nao se perca. Fica apenas no seu browser.', 'global-ai-chat'),
            ],
            [
                'name'     => 'growthai_chat_agent',
                'storage'  => 'localStorage',
                'purpose'  => 'functional',
                'duration' => 'Persistente',
                'label'    => __('Agente selecionado', 'global-ai-chat'),
                'desc'     => __('Quando o site tem varios agentes, memoriza qual escolheu da ultima vez para retomar na mesma conversa.', 'global-ai-chat'),
            ],
        ];
    }

    private function render_cookies_tab(): void {
        $enabled = get_option('growthai_cookie_banner_enabled', 0);
        // Translate fallbacks at render-time (defaults persisted by
        // register_setting remain in PT for back-compat but the admin
        // form shows them in the active locale until the user saves).
        $text    = get_option('growthai_cookie_banner_text')          ?: __('Utilizamos cookies essenciais para manter a sua conversa com o assistente de IA. Sem o seu consentimento, o chat nao funciona. Pode ver a lista detalhada antes de aceitar.', 'global-ai-chat');
        $bg      = get_option('growthai_cookie_banner_bg', '#0f172a');
        $color   = get_option('growthai_cookie_banner_text_color', '#ffffff');
        $accept  = get_option('growthai_cookie_banner_accept_label')  ?: __('Aceitar', 'global-ai-chat');
        $reject  = get_option('growthai_cookie_banner_reject_label')  ?: __('Recusar', 'global-ai-chat');
        $details = get_option('growthai_cookie_banner_details_label') ?: __('Ver cookies', 'global-ai-chat');
        $vert    = get_option('growthai_cookie_banner_vertical', 'bottom');
        $horiz   = get_option('growthai_cookie_banner_horizontal', 'center');
        $width      = intval(get_option('growthai_cookie_banner_width', 820));
        $width_unit = get_option('growthai_cookie_banner_width_unit', 'px') === '%' ? '%' : 'px';
        $cookies = self::get_cookie_catalog();
        ?>
        <div class="growthai-section">

            <div class="growthai-card">
                <h3 style="margin-top:0;"><?php esc_html_e('Cookies utilizados pelo plugin', 'global-ai-chat'); ?></h3>
                <p class="description" style="margin-bottom:14px;">
                    <?php esc_html_e('Lista completa do armazenamento que o Global AI Chat usa no browser do visitante. Esta lista e apresentada no banner de consentimento ao visitante.', 'global-ai-chat'); ?>
                </p>
                <table class="widefat striped" style="border-radius:8px;overflow:hidden;">
                    <thead>
                        <tr>
                            <th><?php esc_html_e('Nome', 'global-ai-chat'); ?></th>
                            <th><?php esc_html_e('Local', 'global-ai-chat'); ?></th>
                            <th><?php esc_html_e('Duração', 'global-ai-chat'); ?></th>
                            <th><?php esc_html_e('Finalidade', 'global-ai-chat'); ?></th>
                            <th><?php esc_html_e('Descrição', 'global-ai-chat'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($cookies as $c) : ?>
                            <tr>
                                <td><code><?php echo esc_html($c['name']); ?></code></td>
                                <td><?php echo esc_html($c['storage']); ?></td>
                                <td><?php echo esc_html($c['duration']); ?></td>
                                <td><?php echo esc_html($c['purpose'] === 'strictly_necessary' ? __('Essencial', 'global-ai-chat') : __('Funcional', 'global-ai-chat')); ?></td>
                                <td>
                                    <strong><?php echo esc_html($c['label']); ?></strong><br>
                                    <span style="color:var(--gai-text-muted);font-size:12px;"><?php echo esc_html($c['desc']); ?></span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="growthai-card">
                <h3 style="margin-top:0;"><?php esc_html_e('Banner de consentimento no site', 'global-ai-chat'); ?></h3>
                <p class="description" style="margin-bottom:14px;">
                    <?php esc_html_e('Ativa quando o site nao tem um sistema RGPD proprio. O banner e mostrado antes do chat gravar qualquer cookie. Se o visitante recusar, o agente de IA nao funciona e nada e gravado no browser.', 'global-ai-chat'); ?>
                </p>
                <label style="display:flex;align-items:center;gap:10px;margin-bottom:16px;">
                    <span class="growthai-toggle">
                        <input type="hidden" name="growthai_cookie_banner_enabled" value="0" />
                        <input type="checkbox" name="growthai_cookie_banner_enabled" value="1" <?php checked($enabled, 1); ?> />
                        <span class="growthai-toggle-slider"></span>
                    </span>
                    <strong><?php esc_html_e('Mostrar banner de consentimento', 'global-ai-chat'); ?></strong>
                </label>

                <div class="growthai-field-group">
                    <label class="growthai-field-label" for="growthai_cookie_banner_text"><?php esc_html_e('Texto do banner', 'global-ai-chat'); ?></label>
                    <textarea name="growthai_cookie_banner_text" id="growthai_cookie_banner_text" rows="3" style="width:100%;"><?php echo esc_textarea($text); ?></textarea>
                    <p class="description"><?php esc_html_e('HTML basico permitido (strong, em, a, br).', 'global-ai-chat'); ?></p>
                </div>

                <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;">
                    <div class="growthai-field-group">
                        <label class="growthai-field-label" for="growthai_cookie_banner_bg"><?php esc_html_e('Cor de fundo', 'global-ai-chat'); ?></label>
                        <input type="color" name="growthai_cookie_banner_bg" id="growthai_cookie_banner_bg" value="<?php echo esc_attr($bg); ?>" style="height:40px;width:100%;" />
                    </div>
                    <div class="growthai-field-group">
                        <label class="growthai-field-label" for="growthai_cookie_banner_text_color"><?php esc_html_e('Cor do texto', 'global-ai-chat'); ?></label>
                        <input type="color" name="growthai_cookie_banner_text_color" id="growthai_cookie_banner_text_color" value="<?php echo esc_attr($color); ?>" style="height:40px;width:100%;" />
                    </div>
                </div>

                <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:16px;">
                    <div class="growthai-field-group">
                        <label class="growthai-field-label" for="growthai_cookie_banner_accept_label"><?php esc_html_e('Texto do botão Aceitar', 'global-ai-chat'); ?></label>
                        <input type="text" name="growthai_cookie_banner_accept_label" id="growthai_cookie_banner_accept_label" value="<?php echo esc_attr($accept); ?>" style="width:100%;" />
                    </div>
                    <div class="growthai-field-group">
                        <label class="growthai-field-label" for="growthai_cookie_banner_reject_label"><?php esc_html_e('Texto do botão Recusar', 'global-ai-chat'); ?></label>
                        <input type="text" name="growthai_cookie_banner_reject_label" id="growthai_cookie_banner_reject_label" value="<?php echo esc_attr($reject); ?>" style="width:100%;" />
                    </div>
                    <div class="growthai-field-group">
                        <label class="growthai-field-label" for="growthai_cookie_banner_details_label"><?php esc_html_e('Texto do botão Ver Cookies', 'global-ai-chat'); ?></label>
                        <input type="text" name="growthai_cookie_banner_details_label" id="growthai_cookie_banner_details_label" value="<?php echo esc_attr($details); ?>" style="width:100%;" />
                    </div>
                </div>

                <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;">
                    <div class="growthai-field-group">
                        <label class="growthai-field-label" for="growthai_cookie_banner_vertical"><?php esc_html_e('Posição vertical', 'global-ai-chat'); ?></label>
                        <select name="growthai_cookie_banner_vertical" id="growthai_cookie_banner_vertical" style="width:100%;">
                            <option value="top" <?php selected($vert, 'top'); ?>><?php esc_html_e('Topo', 'global-ai-chat'); ?></option>
                            <option value="center" <?php selected($vert, 'center'); ?>><?php esc_html_e('Centro', 'global-ai-chat'); ?></option>
                            <option value="bottom" <?php selected($vert, 'bottom'); ?>><?php esc_html_e('Baixo', 'global-ai-chat'); ?></option>
                        </select>
                    </div>
                    <div class="growthai-field-group">
                        <label class="growthai-field-label" for="growthai_cookie_banner_horizontal"><?php esc_html_e('Posição horizontal', 'global-ai-chat'); ?></label>
                        <select name="growthai_cookie_banner_horizontal" id="growthai_cookie_banner_horizontal" style="width:100%;">
                            <option value="left" <?php selected($horiz, 'left'); ?>><?php esc_html_e('Esquerda', 'global-ai-chat'); ?></option>
                            <option value="center" <?php selected($horiz, 'center'); ?>><?php esc_html_e('Centro', 'global-ai-chat'); ?></option>
                            <option value="right" <?php selected($horiz, 'right'); ?>><?php esc_html_e('Direita', 'global-ai-chat'); ?></option>
                        </select>
                    </div>
                </div>

                <div class="growthai-field-group">
                    <label class="growthai-field-label"><?php esc_html_e('Largura do banner', 'global-ai-chat'); ?></label>
                    <div style="display:flex;gap:8px;align-items:center;max-width:320px;">
                        <input type="number"
                               name="growthai_cookie_banner_width"
                               id="growthai_cookie_banner_width"
                               min="1" max="2000" step="1"
                               value="<?php echo esc_attr($width); ?>"
                               style="flex:1;" />
                        <select name="growthai_cookie_banner_width_unit" id="growthai_cookie_banner_width_unit" style="width:80px;">
                            <option value="px" <?php selected($width_unit, 'px'); ?>>px</option>
                            <option value="%" <?php selected($width_unit, '%'); ?>>%</option>
                        </select>
                    </div>
                    <p class="description">
                        <?php esc_html_e('Em px define a largura máxima; em % é relativo à largura do ecrã. Ex: 820px (default), 100% para ocupar toda a largura.', 'global-ai-chat'); ?>
                    </p>
                </div>

                <div style="margin-top:16px;padding:14px;background:var(--gai-bg);border:1px solid var(--gai-border);border-radius:8px;">
                    <p style="margin:0 0 8px;font-weight:600;font-size:13px;"><?php esc_html_e('Preview do banner', 'global-ai-chat'); ?></p>
                    <div id="growthai-cookie-preview" style="padding:14px 16px;border-radius:8px;background:<?php echo esc_attr($bg); ?>;color:<?php echo esc_attr($color); ?>;display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
                        <div style="flex:1;min-width:240px;font-size:13px;"><?php echo wp_kses_post($text); ?></div>
                        <button type="button" class="button" style="pointer-events:none;"><?php echo esc_html($details); ?></button>
                        <button type="button" class="button" style="pointer-events:none;"><?php echo esc_html($reject); ?></button>
                        <button type="button" class="button button-primary" style="pointer-events:none;"><?php echo esc_html($accept); ?></button>
                    </div>
                </div>
            </div>

            <div class="growthai-card" style="border-left:3px solid #f59e0b;">
                <h3 style="margin-top:0;display:flex;align-items:center;gap:8px;">
                    <span class="dashicons dashicons-info" style="color:#f59e0b;"></span>
                    <?php esc_html_e('Conformidade RGPD', 'global-ai-chat'); ?>
                </h3>
                <ul style="margin:0;padding-left:20px;font-size:13px;line-height:1.7;">
                    <li><?php esc_html_e('Se o banner estiver desligado (toggle acima), assume-se que o site ja tem um mecanismo de consentimento proprio — nesse caso o plugin ira respeitar uma destas convencoes: cookieyes, complianz, cookie-law-info ou um cookie generico "cookie_consent=accepted".', 'global-ai-chat'); ?></li>
                    <li><?php esc_html_e('Se o banner estiver ligado, o chat so grava qualquer cookie/localStorage depois do visitante clicar em Aceitar.', 'global-ai-chat'); ?></li>
                    <li><?php esc_html_e('Se o visitante recusar, aparece uma mensagem no lugar do chat a explicar que sem consentimento o agente de IA nao pode funcionar.', 'global-ai-chat'); ?></li>
                    <li><?php esc_html_e('O registo da escolha (aceite/recusado) e guardado localmente durante 12 meses para nao pedir novamente em cada visita.', 'global-ai-chat'); ?></li>
                </ul>
            </div>
        </div>
        <?php
    }

    public function handle_document_upload(): void {
        check_ajax_referer('growthai_admin_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => esc_html__('Sem permissoes.', 'global-ai-chat')], 403);
        }

        if ( empty($_FILES['document']) || ! isset( $_FILES['document']['name'], $_FILES['document']['type'], $_FILES['document']['tmp_name'], $_FILES['document']['error'], $_FILES['document']['size'] ) ) {
            wp_send_json_error(['message' => esc_html__('Nenhum ficheiro recebido.', 'global-ai-chat')]);
        }

        $growthai_upload = $_FILES['document']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized per field below
        $file = array(
            'name'     => sanitize_file_name( wp_unslash( $growthai_upload['name'] ) ),
            'type'     => sanitize_mime_type( wp_unslash( $growthai_upload['type'] ) ),
            'tmp_name' => isset($growthai_upload['tmp_name']) ? wp_unslash($growthai_upload['tmp_name']) : '',
            'error'    => intval( $growthai_upload['error'] ),
            'size'     => intval( $growthai_upload['size'] ),
        );

        if ($file['error'] !== UPLOAD_ERR_OK) {
            wp_send_json_error(['message' => esc_html__('Erro a receber o ficheiro.', 'global-ai-chat')]);
        }

        // Tmp_name must be an actual uploaded file path (not arbitrary path).
        if ($file['tmp_name'] === '' || !is_uploaded_file($file['tmp_name'])) {
            wp_send_json_error(['message' => esc_html__('Ficheiro invalido.', 'global-ai-chat')]);
        }

        if ($file['size'] > 20 * 1024 * 1024) {
            wp_send_json_error(['message' => esc_html__('Ficheiro demasiado grande. Maximo 20MB.', 'global-ai-chat')]);
        }

        // Server-side MIME validation: don't trust the client-supplied
        // $_FILES['type']. wp_check_filetype_and_ext sniffs the real file
        // and compares it against the WordPress whitelist; only PDF/TXT/DOCX
        // are accepted here.
        $allowed_mimes = [
            'pdf'  => 'application/pdf',
            'txt'  => 'text/plain',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ];
        $check = wp_check_filetype_and_ext($file['tmp_name'], $file['name'], $allowed_mimes);
        if (empty($check['type']) || empty($check['ext']) || !in_array($check['type'], $allowed_mimes, true)) {
            wp_send_json_error(['message' => esc_html__('Tipo de ficheiro nao suportado. Use PDF, DOCX ou TXT.', 'global-ai-chat')]);
        }
        // Use the verified MIME from now on (overrides the client value).
        $file['type'] = $check['type'];

        $agent_id = isset($_POST['agent_id']) ? intval($_POST['agent_id']) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing

        $vector_store = GrowthAI_Extensions::vector_store();
        if ($vector_store === null) {
            wp_send_json_error(['message' => esc_html__('Configura a tua chave OpenAI em Geral antes de carregar documentos.', 'global-ai-chat')], 400);
        }

        $max_docs = GrowthAI_Extensions::max_training_docs();
        if ($max_docs < PHP_INT_MAX) {
            $documents = $vector_store->get_documents($agent_id);
            if (count($documents) >= $max_docs) {
                wp_send_json_error([
                    /* translators: %d: max documents */
                    'message' => sprintf(esc_html__('Limite de %d documento(s) atingido. Remove o existente para carregar outro.', 'global-ai-chat'), $max_docs),
                ]);
            }
        }

        $result = $vector_store->upload_document($file, $agent_id);

        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()]);
        }

        wp_send_json_success($result);
    }

    public function handle_document_delete(): void {
        check_ajax_referer('growthai_admin_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => esc_html__('Sem permissoes.', 'global-ai-chat')], 403);
        }

        $file_id = isset( $_POST['file_id'] ) ? sanitize_text_field( wp_unslash( $_POST['file_id'] ) ) : '';
        if (empty($file_id)) {
            wp_send_json_error(['message' => esc_html__('ID do ficheiro nao fornecido.', 'global-ai-chat')]);
        }

        $agent_id = isset($_POST['agent_id']) ? intval($_POST['agent_id']) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing

        $vector_store = GrowthAI_Extensions::vector_store();
        if ($vector_store === null) {
            wp_send_json_error(['message' => esc_html__('Vector store indisponivel.', 'global-ai-chat')], 400);
        }
        $result = $vector_store->delete_document($file_id, $agent_id);

        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()]);
        }

        wp_send_json_success();
    }

    public function handle_remove_api_key(): void {
        check_ajax_referer('growthai_admin_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => esc_html__('Sem permissoes.', 'global-ai-chat')], 403);
        }
        $result = GrowthAI_Api_Key::remove();
        if (!empty($result['success'])) {
            wp_send_json_success();
        }
        wp_send_json_error(['message' => $result['message'] ?? esc_html__('Erro ao remover.', 'global-ai-chat')]);
    }

}
