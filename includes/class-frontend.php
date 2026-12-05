<?php
/**
 * GrowthAI Chat — Frontend Widget (v2.0 multi-agent)
 *
 * @package GrowthAI_Chat
 * @copyright 2026 Global AI
 * @license GPL-2.0-or-later
 */

if (!defined('ABSPATH')) {
    exit;
}

class GrowthAI_Frontend {

    public function __construct() {
        add_action('wp_enqueue_scripts', [$this, 'enqueue_assets']);
        add_shortcode('growthai_chat', [$this, 'render_shortcode']);
    }

    /**
     * Global gate for the chat widget.
     *
     * The widget only renders when the install is usable end-to-end — the
     * earlier version leaked a broken icon onto the frontend whenever the
     * license option said 'active' but no OpenAI key was actually usable.
     *
     * Usable means:
     *   - license option is 'active' (free plan registered or pro activated), AND
     *   - an OpenAI key is available: either the customer configured one
     *     locally (fingerprint present) or the plan's use_platform_key is
     *     true AND there are tokens to spend.
     */
    public static function should_render_chat(): bool {
        // Render when an OpenAI key is resolvable — either the customer
        // configured one locally or the Pro addon has provided a
        // platform-minted key. No license gate here: wp.org Guideline 5
        // forbids blocking built-in code behind a license.
        $key = GrowthAI_Extensions::openai_key();
        return !empty($key);
    }

    /**
     * Inject per-shortcode colour overrides as inline CSS attached to the
     * registered chat stylesheet. Used by every builder integration
     * (Elementor, Beaver, Divi, WPBakery, Gutenberg) so they don't echo
     * raw <style> tags — wp.org Guideline requires wp_add_inline_style.
     *
     * Each colour is run through sanitize_hex_color() so anything that
     * isn't a strict hex value is dropped. Caller is expected to ensure
     * the chat asset bundle is enqueued (the shortcode handler does this
     * before its content is rendered, and so does this method as a
     * defensive fallback).
     */
    public static function add_shortcode_color_overrides(string $chat_color = '', string $bubble_color = '', string $bg_color = ''): void {
        if (!wp_style_is('growthai-chat-style', 'registered')) {
            wp_register_style(
                'growthai-chat-style',
                GROWTHAI_CHAT_PLUGIN_URL . 'public/css/chat-style.css',
                [],
                GROWTHAI_CHAT_VERSION
            );
            wp_enqueue_style('growthai-chat-style');
        } elseif (!wp_style_is('growthai-chat-style', 'enqueued')) {
            wp_enqueue_style('growthai-chat-style');
        }

        $chat_color   = $chat_color   ? sanitize_hex_color($chat_color)   : '';
        $bubble_color = $bubble_color ? sanitize_hex_color($bubble_color) : '';
        $bg_color     = $bg_color     ? sanitize_hex_color($bg_color)     : '';

        $css = '';
        if ($chat_color) {
            $css .= ".growthai-shortcode-wrapper #growthai-chat-header,.growthai-shortcode-wrapper #growthai-chat-send{background-color:{$chat_color} !important}";
        }
        if ($bubble_color) {
            $css .= ".growthai-shortcode-wrapper .growthai-msg-user .growthai-msg-bubble{background-color:{$bubble_color} !important}";
        }
        if ($bg_color) {
            $css .= ".growthai-shortcode-wrapper #growthai-chat-window{background:{$bg_color} !important}";
        }
        if ($css !== '') {
            wp_add_inline_style('growthai-chat-style', $css);
        }
    }

    public function enqueue_assets(): void {
        if (!self::should_render_chat()) {
            return;
        }

        // Get agents for the widget (active + widget or both)
        $widget_agents = GrowthAI_Agent::get_all([
            'status' => 'active',
            'display_mode' => ['widget', 'both'],
        ]);

        // Fallback: if no agents table yet or empty, check global option
        if (empty($widget_agents)) {
            if (get_option('growthai_chat_enabled', '0') !== '1') {
                return;
            }
            // Pre-v2 fallback: enqueue with global config
            $this->enqueue_chat_assets([]);
            return;
        }

        // Filter: at least one agent must have chat_enabled
        $enabled_agents = array_filter($widget_agents, function ($a) {
            return !empty($a->chat_enabled);
        });

        if (empty($enabled_agents)) {
            return;
        }

        $this->enqueue_chat_assets(array_values($enabled_agents));
    }

    /**
     * Enqueue CSS + JS and localize config.
     *
     * @param array $agents Array of agent objects. Empty = use global config (v1 compat).
     */
    private function enqueue_chat_assets(array $agents = []): void {
        static $enqueued = false;
        if ($enqueued) {
            return;
        }
        $enqueued = true;

        // Cache-bust by file mtime so JS/CSS edits reach browsers even when the
        // plugin version constant is unchanged (e.g. a hotfix shipped under the
        // same release). Falls back to the version constant if mtime is absent.
        $js_path  = GROWTHAI_CHAT_PLUGIN_DIR . 'public/js/chat-script.js';
        $css_path = GROWTHAI_CHAT_PLUGIN_DIR . 'public/css/chat-style.css';
        $js_ver   = file_exists($js_path)  ? filemtime($js_path)  : GROWTHAI_CHAT_VERSION;
        $css_ver  = file_exists($css_path) ? filemtime($css_path) : GROWTHAI_CHAT_VERSION;

        wp_enqueue_style(
            'growthai-chat-style',
            GROWTHAI_CHAT_PLUGIN_URL . 'public/css/chat-style.css',
            [],
            $css_ver
        );

        wp_enqueue_script(
            'growthai-chat-script',
            GROWTHAI_CHAT_PLUGIN_URL . 'public/js/chat-script.js',
            [],
            $js_ver,
            false
        );

        // Compliance / privacy
        $policy_page_id = (int) get_option('growthai_policy_page', 0);
        $policy_url = $policy_page_id ? get_permalink($policy_page_id) : '';
        $policy_title = $policy_page_id ? get_the_title($policy_page_id) : '';

        // The default mirrors the seed in register_setting() — get_option
        // does not consume that default automatically when the row is
        // missing in wp_options, so we duplicate it here.
        $compliance_default = __('Este chat e operado por inteligencia artificial. Ao utilizar, aceita a nossa {policy_link}.', 'global-ai-chat');
        $compliance_text = get_option('growthai_compliance_text', $compliance_default);
        if ($compliance_text === '') {
            $compliance_text = $compliance_default;
        }
        if (!empty($policy_url)) {
            $link_html = '<a href="' . esc_url($policy_url) . '" target="_blank" rel="noopener">' . esc_html($policy_title) . '</a>';
            $compliance_text = str_replace('{policy_link}', $link_html, $compliance_text);
        } else {
            // No privacy page set — drop the placeholder cleanly.
            $compliance_text = trim(str_replace(['Ao utilizar, aceita a nossa {policy_link}.', '{policy_link}'], '', $compliance_text));
        }

        // Build agents array for JS
        $js_agents = [];
        $type_labels = ['sdr' => 'SDR', 'support' => 'Suporte', 'faq' => 'FAQ'];
        foreach ($agents as $a) {
            $icon_data = $this->resolve_icon($a);
            $cfg = class_exists('GrowthAI_Agent') ? GrowthAI_Agent::row_to_config($a) : (array) $a;
            $is_custom = ($cfg['appearance_mode'] ?? 'global') === 'custom';
            $js_agents[] = [
                'id'             => intval($a->id),
                'slug'           => $a->slug,
                'name'           => $a->name,
                'type'           => $a->type,
                'typeLabel'      => $type_labels[$a->type] ?? $a->type,
                'buttonColor'    => sanitize_hex_color($a->button_color ?: '#4f46e5') ?: '#4f46e5',
                'chatColor'      => $is_custom ? (sanitize_hex_color($cfg['chat_color'] ?? '') ?: '') : '',
                'chatTitle'      => $is_custom ? ($cfg['chat_title'] ?? '') : '',
                'welcomeTitle'   => $is_custom ? ($cfg['welcome_title'] ?? '') : '',
                'welcomeMessage' => $is_custom ? ($cfg['welcome_message'] ?? '') : '',
                'icon'           => $icon_data,
            ];
        }

        // For single agent (or v1 compat), use global appearance settings
        if (empty($js_agents)) {
            // v1 fallback
            $icon_data = $this->resolve_icon_global();
            $config = [
                'restUrl'         => esc_url_raw(rest_url('growthai/v1/chat')),
                'ajaxUrl'         => admin_url('admin-ajax.php'),
                'nonce'           => wp_create_nonce('wp_rest'),
                'title'           => esc_html(get_option('growthai_chat_title', __('Assistente IA', 'global-ai-chat'))) ?: esc_html__('Assistente IA', 'global-ai-chat'),
                'buttonColor'     => sanitize_hex_color(get_option('growthai_button_color', '#4f46e5')) ?: '#4f46e5',
                'chatColor'       => sanitize_hex_color(get_option('growthai_chat_color', '#4f46e5')) ?: '#4f46e5',
                'icon'            => $icon_data,
                'complianceText'  => wp_kses_post($compliance_text),
                'welcomeTitle'    => esc_html(get_option('growthai_welcome_title', __('Como posso ajuda-lo hoje?', 'global-ai-chat'))),
                'welcomeMessage'  => esc_html(get_option('growthai_welcome_message', __('Envie uma mensagem e farei o meu melhor para o ajudar!', 'global-ai-chat'))),
                'iconHorizontal'  => get_option('growthai_icon_horizontal', 'right'),
                'iconVertical'    => get_option('growthai_icon_vertical', 'bottom'),
                'agents'          => [],
                'multiAgent'      => false,
                'whiteLabel'      => GrowthAI_Extensions::feature_enabled('white_label'),
                'offsetX'         => intval(get_option('growthai_widget_offset_x', 20)),
                'offsetY'         => intval(get_option('growthai_widget_offset_y', 20)),
                'animation'       => get_option('growthai_widget_animation', 'fade'),
                'autoOpenDelay'   => intval(get_option('growthai_widget_auto_open_delay', 0)),
                'proactiveMessage' => get_option('growthai_widget_proactive_message', ''),
                'proactiveDelay'  => intval(get_option('growthai_widget_proactive_delay', 5)),
                'theme'           => get_option('growthai_widget_theme', 'dark'),
            ];
        } else {
            // v2 multi-agent
            $first = $agents[0];
            $config = [
                'restUrl'         => esc_url_raw(rest_url('growthai/v1/chat')),
                'ajaxUrl'         => admin_url('admin-ajax.php'),
                'nonce'           => wp_create_nonce('wp_rest'),
                'title'           => esc_html(get_option('growthai_chat_title', __('Assistente IA', 'global-ai-chat'))) ?: esc_html__('Assistente IA', 'global-ai-chat'),
                'buttonColor'     => sanitize_hex_color($first->button_color ?: '#4f46e5') ?: '#4f46e5',
                'chatColor'       => sanitize_hex_color(get_option('growthai_chat_color', '#4f46e5')) ?: '#4f46e5',
                'icon'            => $js_agents[0]['icon'] ?? '',
                'complianceText'  => wp_kses_post($compliance_text),
                'welcomeTitle'    => esc_html(get_option('growthai_welcome_title', __('Como posso ajuda-lo hoje?', 'global-ai-chat'))),
                'welcomeMessage'  => esc_html(get_option('growthai_welcome_message', __('Envie uma mensagem e farei o meu melhor para o ajudar!', 'global-ai-chat'))),
                'iconHorizontal'  => get_option('growthai_icon_horizontal', 'right'),
                'iconVertical'    => get_option('growthai_icon_vertical', 'bottom'),
                'agents'          => $js_agents,
                'multiAgent'      => count($js_agents) > 1,
                'whiteLabel'      => GrowthAI_Extensions::feature_enabled('white_label'),
                'offsetX'         => intval(get_option('growthai_widget_offset_x', 20)),
                'offsetY'         => intval(get_option('growthai_widget_offset_y', 20)),
                'animation'       => get_option('growthai_widget_animation', 'fade'),
                'autoOpenDelay'   => intval(get_option('growthai_widget_auto_open_delay', 0)),
                'proactiveMessage' => get_option('growthai_widget_proactive_message', ''),
                'proactiveDelay'  => intval(get_option('growthai_widget_proactive_delay', 5)),
                'theme'           => get_option('growthai_widget_theme', 'dark'),
            ];
        }

        // Cookie consent banner config (GDPR). The frontend reads this to
        // decide whether the chat may persist anything to localStorage.
        $config['cookieConsent'] = [
            'bannerEnabled' => get_option('growthai_cookie_banner_enabled', 0) ? true : false,
            'text'          => wp_kses_post(get_option('growthai_cookie_banner_text', 'Utilizamos cookies essenciais para manter a sua conversa com o assistente de IA. Sem o seu consentimento, o chat nao funciona.')),
            'bg'            => sanitize_hex_color(get_option('growthai_cookie_banner_bg', '#0f172a')) ?: '#0f172a',
            'textColor'     => sanitize_hex_color(get_option('growthai_cookie_banner_text_color', '#ffffff')) ?: '#ffffff',
            'acceptLabel'   => esc_html(get_option('growthai_cookie_banner_accept_label', 'Aceitar')),
            'rejectLabel'   => esc_html(get_option('growthai_cookie_banner_reject_label', 'Recusar')),
            'detailsLabel'  => esc_html(get_option('growthai_cookie_banner_details_label', 'Ver cookies')),
            'vertical'      => in_array(get_option('growthai_cookie_banner_vertical', 'bottom'), ['top','center','bottom'], true) ? get_option('growthai_cookie_banner_vertical', 'bottom') : 'bottom',
            'horizontal'    => in_array(get_option('growthai_cookie_banner_horizontal', 'center'), ['left','center','right'], true) ? get_option('growthai_cookie_banner_horizontal', 'center') : 'center',
            'width'         => intval(get_option('growthai_cookie_banner_width', 820)),
            'widthUnit'     => get_option('growthai_cookie_banner_width_unit', 'px') === '%' ? '%' : 'px',
            'cookies'       => array_map(function ($c) {
                return [
                    'name'     => $c['name'],
                    'storage'  => $c['storage'],
                    'purpose'  => $c['purpose'],
                    'duration' => $c['duration'],
                    'label'    => $c['label'],
                    'desc'     => $c['desc'],
                ];
            }, GrowthAI_Admin_Settings::get_cookie_catalog()),
        ];

        // Built-in visitor-facing strings, in the site's language.
        $config['i18n'] = [
            'assistant'      => __('Assistente IA', 'global-ai-chat'),
            'welcomeTitle'   => __('Como posso ajuda-lo hoje?', 'global-ai-chat'),
            'welcomeMessage' => __('Envie uma mensagem e farei o meu melhor para o ajudar!', 'global-ai-chat'),
            'pickTitle'      => __('Como podemos ajudar?', 'global-ai-chat'),
            'pickSubtitle'   => __('Escolha um assistente para iniciar a conversa.', 'global-ai-chat'),
            'placeholder'    => __('Escreva a sua mensagem...', 'global-ai-chat'),
            'attendantLeft'  => __('O atendente encerrou. A IA esta de volta.', 'global-ai-chat'),
            'processError'   => __('Erro ao processar a mensagem. Tente novamente.', 'global-ai-chat'),
            'networkError'   => __('Erro de conexao. Verifique a sua internet e tente novamente.', 'global-ai-chat'),
            'cookieConsent'  => __('Consentimento de cookies', 'global-ai-chat'),
            'seeCookies'     => __('Ver cookies', 'global-ai-chat'),
            'close'          => __('Fechar', 'global-ai-chat'),
            'openChat'       => __('Abrir chat', 'global-ai-chat'),
            'closeChat'      => __('Fechar chat', 'global-ai-chat'),
            'newChat'        => __('Nova conversa', 'global-ai-chat'),
            'switchAgent'    => __('Trocar agente', 'global-ai-chat'),
            'send'           => __('Enviar', 'global-ai-chat'),
            'attendant'      => __('Atendente', 'global-ai-chat'),
            'cookiesTitle'   => __('Cookies utilizados pelo chat', 'global-ai-chat'),
            'cookiesSub'     => __('Lista completa dos itens que o chat guarda no seu navegador e para que servem.', 'global-ai-chat'),
            'essential'      => __('Essencial', 'global-ai-chat'),
            'functional'     => __('Funcional', 'global-ai-chat'),
        ];

        wp_localize_script('growthai-chat-script', 'growthaiChat', $config);
    }

    /**
     * Shortcode: [growthai_chat width="100%" height="600px"]
     *
     * Free renders the single agent stored in wp_options. Multi-agent
     * routing (e.g., per-shortcode selection) is layered on by the Pro
     * addon, which can filter the rendered markup to inject its own
     * agent identifier.
     */
    public function render_shortcode( $atts ): string {
        if (!self::should_render_chat()) {
            return '';
        }
        if (!GrowthAI_Extensions::feature_enabled('shortcode')) {
            return '';
        }

        $atts = shortcode_atts([
            'width'  => '100%',
            'height' => '600px',
        ], $atts, 'growthai_chat');

        $width = sanitize_text_field($atts['width']);
        $height = sanitize_text_field($atts['height']);

        $default = GrowthAI_Agent::get_default();
        $this->enqueue_chat_assets($default ? [$default] : []);

        // Extension point: third-party code (e.g. the Pro addon) can attach
        // extra data-* attributes to the wrapper by returning an associative
        // array of name => value. Names must match /^data-[a-z0-9-]+$/ and
        // values are run through esc_attr() — anything else is dropped, so
        // the filter cannot inject arbitrary HTML / event handlers.
        $extra_attrs = apply_filters('global_ai_chat_shortcode_wrapper_attrs', [], $atts);
        $extra_html  = self::build_safe_wrapper_attrs($extra_attrs);

        $html = sprintf(
            '<div class="growthai-shortcode-wrapper" data-growthai-shortcode="1"%s style="width:%s;height:%s;margin:0 auto;"></div>',
            $extra_html,
            esc_attr($width),
            esc_attr($height)
        );

        // wp.org Guideline: shortcode callback return is echoed by core.
        // The string above is already escaped piece-by-piece, but pass it
        // through wp_kses_post() so the escape contract is visible at the
        // boundary and any future edit that forgets to escape is caught.
        return wp_kses_post($html);
    }

    private static function build_safe_wrapper_attrs( $attrs ): string {
        if (!is_array($attrs)) {
            return '';
        }
        $html = '';
        foreach ($attrs as $name => $value) {
            if (!is_string($name)) {
                continue;
            }
            if (!preg_match('/^data-[a-z0-9-]+$/', $name)) {
                continue;
            }
            if (!is_scalar($value)) {
                continue;
            }
            $html .= ' ' . $name . '="' . esc_attr((string) $value) . '"';
        }
        return $html;
    }

    // ------------------------------------------------------------------
    // Icon helpers
    // ------------------------------------------------------------------

    private function resolve_icon(object $agent): string {
        $icon_type = $agent->icon_type ?? 'preset';
        if ($icon_type === 'preset') {
            return self::load_preset_icon($agent->icon_preset ?? 'chat-bubble');
        }
        $icon_url = $agent->icon_custom ?? '';
        if (!empty($icon_url)) {
            return '<img src="' . esc_url($icon_url) . '" alt="Chat" />';
        }
        return '';
    }

    private function resolve_icon_global(): string {
        $icon_type = get_option('growthai_icon_type', 'preset');
        if ($icon_type === 'preset') {
            return self::load_preset_icon(get_option('growthai_icon_preset', 'chat-bubble'));
        }
        $icon_url = get_option('growthai_icon_custom', '');
        if (!empty($icon_url)) {
            return '<img src="' . esc_url($icon_url) . '" alt="Chat" />';
        }
        return '';
    }

    /**
     * Load a preset SVG from admin/icons/ safely. sanitize_file_name + basename
     * prevent path traversal; wp_kses with an SVG allowlist strips any
     * script/event-handler injection before the SVG is emitted to visitors.
     */
    private static function load_preset_icon(string $name): string {
        $name = basename(sanitize_file_name($name));
        if ($name === '' || $name === '.' || $name === '..') {
            return '';
        }
        $icon_path = GROWTHAI_CHAT_PLUGIN_DIR . 'admin/icons/' . $name . '.svg';
        if (!file_exists($icon_path)) {
            return '';
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- plugin-local SVG asset
        $svg = file_get_contents($icon_path);
        if (!is_string($svg) || $svg === '') {
            return '';
        }
        return wp_kses($svg, self::svg_kses_allowed());
    }

    /**
     * Allowlist of SVG tags + attributes accepted from admin/icons/. Used by
     * wp_kses to strip <script>, on* handlers, foreignObject, etc.
     */
    private static function svg_kses_allowed(): array {
        $common = ['fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true, 'stroke-miterlimit' => true, 'transform' => true, 'opacity' => true, 'fill-rule' => true, 'clip-rule' => true, 'class' => true, 'style' => true];
        return [
            'svg'      => array_merge($common, ['xmlns' => true, 'viewbox' => true, 'width' => true, 'height' => true, 'preserveaspectratio' => true, 'aria-hidden' => true, 'role' => true, 'focusable' => true]),
            'g'        => $common,
            'path'     => array_merge($common, ['d' => true]),
            'circle'   => array_merge($common, ['cx' => true, 'cy' => true, 'r' => true]),
            'ellipse'  => array_merge($common, ['cx' => true, 'cy' => true, 'rx' => true, 'ry' => true]),
            'rect'     => array_merge($common, ['x' => true, 'y' => true, 'width' => true, 'height' => true, 'rx' => true, 'ry' => true]),
            'line'     => array_merge($common, ['x1' => true, 'y1' => true, 'x2' => true, 'y2' => true]),
            'polygon'  => array_merge($common, ['points' => true]),
            'polyline' => array_merge($common, ['points' => true]),
            'title'    => [],
            'desc'     => [],
            'defs'     => [],
            'use'      => array_merge($common, ['href' => true, 'xlink:href' => true, 'x' => true, 'y' => true, 'width' => true, 'height' => true]),
        ];
    }
}
