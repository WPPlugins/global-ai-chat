<?php
/**
 * Global AI Chat — Visitor-side live chat polling.
 *
 * Free ships only the read endpoints the public widget needs to
 * surface admin replies + admin-typing indicator. The admin-side
 * (taking over a conversation, posting replies, ending handoff) is
 * code that lives exclusively in the Pro addon — wp.org compliant
 * because the feature literally isn't present in this plugin's code,
 * not just hidden behind a flag.
 *
 * Helper statics (mark_typing / is_typing / session_exists) live
 * here because the visitor-typing endpoint uses them too.
 *
 * @package Global_AI_Chat
 */

if (!defined('ABSPATH')) {
    exit;
}

class GrowthAI_Live_Chat {

    const TYPING_TTL = 5;

    public function __construct() {
        add_action('rest_api_init', [$this, 'register_routes']);

        // Frontend poll — works for logged-in AND non-logged-in visitors
        add_action('wp_ajax_growthai_live_poll', [$this, 'ajax_visitor_poll']);
        add_action('wp_ajax_nopriv_growthai_live_poll', [$this, 'ajax_visitor_poll']);
        add_action('wp_ajax_growthai_live_typing', [$this, 'ajax_visitor_typing']);
        add_action('wp_ajax_nopriv_growthai_live_typing', [$this, 'ajax_visitor_typing']);
    }

    public function register_routes(): void {
        register_rest_route('growthai/v1', '/live-chat/poll', [
            'methods'  => 'GET',
            'callback' => [$this, 'handle_visitor_poll'],
            'permission_callback' => '__return_true',
        ]);
    }

    public static function mark_typing(string $session_id, string $who): void {
        $session_id = trim($session_id);
        if ($session_id === '') return;
        $who = ($who === 'admin') ? 'a' : 'v';
        set_transient('growthai_typing_' . $who . '_' . md5($session_id), 1, self::TYPING_TTL);
    }

    public static function is_typing(string $session_id, string $who): bool {
        $session_id = trim($session_id);
        if ($session_id === '') return false;
        $who = ($who === 'admin') ? 'a' : 'v';
        return (bool) get_transient('growthai_typing_' . $who . '_' . md5($session_id));
    }

    public function ajax_visitor_typing(): void {
        if (!check_ajax_referer('wp_rest', 'nonce', false)) {
            wp_send_json_error(['error' => 'bad_nonce'], 403);
        }
        $session_id = isset($_POST['session_id']) ? sanitize_text_field(wp_unslash($_POST['session_id'])) : '';
        if ($session_id === '') {
            wp_send_json_error([], 400);
        }
        if (!self::session_exists($session_id)) {
            wp_send_json_error(['error' => 'unknown_session'], 404);
        }
        if (self::rate_limit_hit('typ', $session_id, 2)) {
            wp_send_json_error(['error' => 'rate_limit'], 429);
        }
        self::mark_typing($session_id, 'visitor');
        wp_send_json_success();
    }

    public static function session_exists(string $session_id): bool {
        $cache_key = 'growthai_session_' . md5($session_id);
        $cached = get_transient($cache_key);
        if ($cached !== false) return $cached === '1';
        global $wpdb;
        $table = $wpdb->prefix . GrowthAI_Conversations::TABLE;
        $exists = (bool) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE session_id = %s", $session_id)); // phpcs:ignore WordPress.DB
        set_transient($cache_key, $exists ? '1' : '0', 60);
        return $exists;
    }

    public static function rate_limit_hit(string $bucket, string $session_id, int $window_seconds): bool {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : 'na';
        $key = 'growthai_ratelimit_' . $bucket . '_' . md5($session_id . '|' . $ip);
        if (get_transient($key) !== false) {
            return true;
        }
        set_transient($key, 1, $window_seconds);
        return false;
    }

    public function handle_visitor_poll( $request ) {
        // Live data: never let a page cache (LiteSpeed, Varnish, CDN) store it.
        nocache_headers();
        // LiteSpeed Cache's own hook, so it can't carry our prefix.
        do_action('litespeed_control_set_nocache', 'live chat state'); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
        $session_id = sanitize_text_field($request->get_param('session_id') ?? '');
        $last_index = intval($request->get_param('last_index') ?? 0);

        if (empty($session_id)) {
            return new WP_REST_Response(['error' => __('session_id obrigatorio.', 'global-ai-chat')], 400);
        }

        global $wpdb;
        $table = $wpdb->prefix . GrowthAI_Conversations::TABLE;
        $conv = $wpdb->get_row($wpdb->prepare("SELECT messages, handoff_active FROM {$table} WHERE session_id = %s", $session_id)); // phpcs:ignore WordPress.DB

        if (!$conv) {
            return new WP_REST_Response(['messages' => [], 'handoff' => false]);
        }

        $messages = json_decode($conv->messages, true) ?: [];
        $new_messages = [];

        for ($i = $last_index; $i < count($messages); $i++) {
            if (isset($messages[$i]['role']) && $messages[$i]['role'] === 'admin') {
                $new_messages[] = [
                    'content' => $messages[$i]['content'],
                    'time'    => $messages[$i]['time'] ?? '',
                    'name'    => $messages[$i]['name'] ?? '',
                    'index'   => $i,
                ];
            }
        }

        return new WP_REST_Response([
            'messages'     => $new_messages,
            'handoff'      => (bool) $conv->handoff_active,
            'total_count'  => count($messages),
            'admin_typing' => self::is_typing($session_id, 'admin'),
        ]);
    }

    public function ajax_visitor_poll(): void {
        if (!check_ajax_referer('wp_rest', 'nonce', false)) {
            wp_send_json_error(['error' => 'bad_nonce'], 403);
        }
        $session_id = isset($_POST['session_id']) ? sanitize_text_field(wp_unslash($_POST['session_id'])) : '';
        $last_index = isset($_POST['last_index']) ? intval($_POST['last_index']) : 0;

        if (empty($session_id)) {
            wp_send_json_success(['messages' => [], 'handoff' => false, 'total_count' => 0]);
        }
        if (self::rate_limit_hit('poll', $session_id, 1)) {
            wp_send_json_error(['error' => 'rate_limit'], 429);
        }

        global $wpdb;
        $table = $wpdb->prefix . GrowthAI_Conversations::TABLE;
        $conv = $wpdb->get_row($wpdb->prepare("SELECT messages, handoff_active FROM {$table} WHERE session_id = %s", $session_id)); // phpcs:ignore WordPress.DB

        if (!$conv) {
            wp_send_json_success(['messages' => [], 'handoff' => false, 'total_count' => 0]);
        }

        $all_msgs = json_decode($conv->messages, true) ?: [];
        $new_admin = [];

        for ($i = $last_index; $i < count($all_msgs); $i++) {
            if (isset($all_msgs[$i]['role']) && $all_msgs[$i]['role'] === 'admin') {
                $new_admin[] = [
                    'content' => $all_msgs[$i]['content'],
                    'name'    => $all_msgs[$i]['name'] ?? '',
                    'index'   => $i,
                ];
            }
        }

        wp_send_json_success([
            'messages'     => $new_admin,
            'handoff'      => (bool) $conv->handoff_active,
            'total_count'  => count($all_msgs),
            'admin_typing' => self::is_typing($session_id, 'admin'),
        ]);
    }
}
