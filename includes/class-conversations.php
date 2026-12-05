<?php
/**
 * GrowthAI Chat — Conversations Management
 *
 * @package GrowthAI_Chat
 * @copyright 2026 Global AI
 * @license GPL-2.0-or-later
 */

if (!defined('ABSPATH')) {
    exit;
}

class GrowthAI_Conversations {

    const TABLE = 'growthai_conversations';
    const DB_VERSION_OPTION = 'growthai_conversations_db_version';
    const DB_VERSION = '3.1';
    const LEAD_FIELDS_OPTION = 'growthai_lead_fields';
    const EMAIL_TRIGGERS_OPTION = 'growthai_email_triggers';
    const WEBHOOK_TRIGGERS_OPTION = 'growthai_webhook_triggers';
    const GCAL_REQUIRED_OPTION = 'growthai_gcal_required_fields';

    public function __construct() {
        add_action('admin_menu', [$this, 'add_submenu'], 20);
        add_action('wp_ajax_growthai_load_conversation', [$this, 'ajax_load_conversation']);
        add_action('wp_ajax_growthai_list_conversations', [$this, 'ajax_list_conversations']);
        add_action('wp_ajax_growthai_delete_conversation', [$this, 'ajax_delete_conversation']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
    }

    /**
     * Create DB table on plugin activation.
     */
    public static function create_table(): void {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        $charset = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            session_id VARCHAR(64) NOT NULL,
            ip_address VARCHAR(45) DEFAULT '',
            country VARCHAR(100) DEFAULT '',
            country_code VARCHAR(2) DEFAULT '',
            user_agent TEXT,
            messages LONGTEXT,
            message_count INT UNSIGNED DEFAULT 0,
            summary_sent TINYINT(1) DEFAULT 0,
            meeting_scheduled TINYINT(1) DEFAULT 0,
            meeting_info TEXT,
            lead_name VARCHAR(255) DEFAULT '',
            lead_email VARCHAR(255) DEFAULT '',
            lead_phone VARCHAR(50) DEFAULT '',
            lead_company VARCHAR(255) DEFAULT '',
            lead_data LONGTEXT,
            lead_info_collected TINYINT(1) DEFAULT 0,
            triggered_reasons TEXT,
            human_requested TINYINT(1) DEFAULT 0,
            tokens_used INT UNSIGNED DEFAULT 0,
            agent_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
            admin_read TINYINT(1) NOT NULL DEFAULT 0,
            handoff_active TINYINT(1) NOT NULL DEFAULT 0,
            handoff_started_at DATETIME NULL,
            handoff_owner_device_id VARCHAR(64) DEFAULT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY session_id (session_id),
            KEY updated_at (updated_at),
            KEY agent_id (agent_id)
        ) {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);

        update_option(self::DB_VERSION_OPTION, self::DB_VERSION);

        // Seed default lead fields / triggers if not present
        self::seed_defaults();
    }

    /**
     * Seed default field/trigger configurations if not set.
     */
    public static function seed_defaults(): void {
        if (false === get_option(self::LEAD_FIELDS_OPTION, false)) {
            // Free defaults — only Nome + Email. Pro adds Telefone /
            // Nome da Empresa / unlimited custom fields via its agents
            // admin. Pre-seeded with `enabled => true` so the agent
            // works out of the box without forcing the admin to flip
            // toggles.
            update_option(self::LEAD_FIELDS_OPTION, [
                ['key' => 'name',    'label' => __('Nome', 'global-ai-chat'),           'enabled' => true, 'builtin' => true],
                ['key' => 'email',   'label' => __('Email', 'global-ai-chat'),          'enabled' => true, 'builtin' => true],
                ['key' => 'phone',   'label' => __('Telefone', 'global-ai-chat'),       'enabled' => true, 'builtin' => true],
                ['key' => 'company', 'label' => __('Nome da Empresa', 'global-ai-chat'),'enabled' => true, 'builtin' => true],
            ]);
        }
        if (false === get_option(self::EMAIL_TRIGGERS_OPTION, false)) {
            // Free default — only the "all info collected" trigger.
            // Pro layers extra triggers (human_requested, meeting_scheduled,
            // custom events) on top via its filters.
            update_option(self::EMAIL_TRIGGERS_OPTION, [
                ['key' => 'lead_info_collected', 'label' => __('Quando todas as informacoes forem recolhidas', 'global-ai-chat'), 'enabled' => true, 'builtin' => true],
            ]);
        }
        if (false === get_option(self::WEBHOOK_TRIGGERS_OPTION, false)) {
            update_option(self::WEBHOOK_TRIGGERS_OPTION, [
                ['key' => 'lead_info_collected', 'label' => __('Lead recolhido', 'global-ai-chat'),           'enabled' => false, 'builtin' => true],
                ['key' => 'meeting_scheduled',   'label' => __('Reuniao agendada', 'global-ai-chat'),          'enabled' => false, 'builtin' => true],
                ['key' => 'human_requested',     'label' => __('Contacto humano pedido', 'global-ai-chat'),    'enabled' => false, 'builtin' => true],
            ]);
        }
        if (false === get_option(self::GCAL_REQUIRED_OPTION, false)) {
            update_option(self::GCAL_REQUIRED_OPTION, ['name', 'email', 'phone']);
        }
    }

    /**
     * Get lead fields config.
     */
    public static function get_lead_fields(): array {
        $fields = get_option(self::LEAD_FIELDS_OPTION, []);
        if (!is_array($fields)) return [];
        return array_values(array_filter($fields, function ($f) {
            return !empty($f['key']) && !empty($f['label']);
        }));
    }

    /**
     * Get enabled lead field keys.
     */
    public static function get_enabled_lead_field_keys(): array {
        $keys = [];
        foreach (self::get_lead_fields() as $f) {
            if (!empty($f['enabled'])) {
                $keys[] = $f['key'];
            }
        }
        return $keys;
    }

    /**
     * Final, authoritative allowlist of lead-field keys that the chat
     * pipeline is allowed to handle in this install.
     *
     * Returns the keys the visitor's lead-info save_lead_info call may
     * carry, derived from the agent's own enabled lead_fields. Falls
     * back to the global option when the agent row has nothing usable.
     */
    public static function get_allowed_lead_keys(array $agent_config = []): array {
        $fields = !empty($agent_config['lead_fields']) ? $agent_config['lead_fields'] : self::get_lead_fields();
        $keys = [];
        foreach ($fields as $f) {
            if (!empty($f['enabled']) && !empty($f['key'])) {
                $keys[] = (string) $f['key'];
            }
        }
        if (empty($keys)) {
            // Fallback: every plugin install at least asks for name/email
            // so the agent can identify the visitor and the lead row is
            // never empty.
            $keys = ['name', 'email'];
        }
        return array_values(array_unique($keys));
    }

    /**
     * Look at the most recent user-side messages in a conversation and
     * try to pull out a self-introduced name. Used when the model calls
     * save_lead_info without a name even though the visitor stated one
     * in the same turn — happens often enough on gpt-4o-mini that we
     * need a deterministic fallback.
     */
    public static function extract_name_from_recent_messages(string $messages_json): string {
        $messages = json_decode($messages_json, true);
        if (!is_array($messages)) return '';

        // Walk newest-first across the last few user messages.
        $recent = [];
        for ($i = count($messages) - 1; $i >= 0 && count($recent) < 4; $i--) {
            $m = $messages[$i] ?? null;
            if (is_array($m) && ($m['role'] ?? '') === 'user' && !empty($m['content'])) {
                $recent[] = (string) $m['content'];
            }
        }

        // Patterns ordered from most-explicit to least-explicit.
        // Token = any latin letter (upper or lower) so we also catch
        // visitors who type their own name in lowercase ("meu nome é
        // thiago vaz"). We re-capitalise the captured value before
        // returning so the saved lead row stays Title Case.
        $name_token  = '[A-Za-zÁÉÍÓÚÀÂÊÔÃÕÇáéíóúàâêôãõçñ][A-Za-zÁÉÍÓÚÀÂÊÔÃÕÇáéíóúàâêôãõçñ\'’\-]+';
        $name_phrase = $name_token . '(?:\s+(?:da|de|do|das|dos|von|van|de\s+la)?\s*' . $name_token . '){0,3}';

        $patterns = [
            '/(?:meu\s+nome\s+(?:e|é|é\s+o|é\s+a)|chamo[-\s]me|me\s+chamo|sou\s+(?:o|a|um|uma)|sou)\s+(' . $name_phrase . ')/iu',
            '/(?:my\s+name\s+is|i\s*\'?\s*m|i\s+am)\s+(' . $name_phrase . ')/iu',
            // "Olá, Joao Silva aqui" / "Joao Silva, queria saber..."
            '/^\s*(?:ola[!,\s]+|oi[!,\s]+|hello[!,\s]+|hi[!,\s]+)?(' . $name_phrase . ')\s*[,!]/iu',
        ];

        foreach ($recent as $text) {
            foreach ($patterns as $pat) {
                if (preg_match($pat, $text, $m) && !empty($m[1])) {
                    $candidate = trim($m[1]);
                    // Filter obvious false positives (case-insensitive
                    // because the token regex now accepts lowercase).
                    if (mb_strlen($candidate) < 2) continue;
                    $blacklist_lc = ['bom', 'boa', 'boas', 'ola', 'olá', 'oi', 'hello', 'hi', 'hey'];
                    if (in_array(mb_strtolower($candidate), $blacklist_lc, true)) continue;
                    // Normalise to Title Case so the admin UI / CRMs that
                    // consume the lead row don't get "thiago vaz" for
                    // someone who typed in a rush.
                    return self::title_case_name($candidate);
                }
            }
        }
        return '';
    }

    /**
     * Title-case a name string, preserving lowercase connectors common in
     * Portuguese / Spanish family names ("Joao DA Silva" → "Joao da Silva").
     */
    private static function title_case_name(string $name): string {
        $name = trim(preg_replace('/\s+/', ' ', $name));
        if ($name === '') return $name;
        $lower_connectors = ['da', 'de', 'do', 'das', 'dos', 'von', 'van', 'la', 'di', 'del'];
        $parts = explode(' ', $name);
        $out = [];
        foreach ($parts as $idx => $part) {
            $lc = mb_strtolower($part);
            if ($idx > 0 && in_array($lc, $lower_connectors, true)) {
                $out[] = $lc;
            } else {
                $out[] = mb_convert_case($part, MB_CASE_TITLE, 'UTF-8');
            }
        }
        return implode(' ', $out);
    }

    /**
     * Pull the first email address that appears in the last few user
     * messages. Symmetric to extract_name_from_recent_messages — used
     * when the model omits an email that the visitor clearly typed.
     */
    public static function extract_email_from_recent_messages(string $messages_json): string {
        $messages = json_decode($messages_json, true);
        if (!is_array($messages)) return '';
        for ($i = count($messages) - 1, $seen = 0; $i >= 0 && $seen < 4; $i--) {
            $m = $messages[$i] ?? null;
            if (!is_array($m) || ($m['role'] ?? '') !== 'user' || empty($m['content'])) continue;
            $seen++;
            if (preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', (string) $m['content'], $em)) {
                $candidate = sanitize_email($em[0]);
                if (!empty($candidate) && is_email($candidate)) return $candidate;
            }
        }
        return '';
    }

    /**
     * Get email triggers config.
     */
    public static function get_email_triggers(): array {
        $triggers = get_option(self::EMAIL_TRIGGERS_OPTION, []);
        return is_array($triggers) ? array_values(array_filter($triggers, function ($t) {
            return !empty($t['key']) && !empty($t['label']);
        })) : [];
    }

    /**
     * Get webhook triggers config.
     */
    public static function get_webhook_triggers(): array {
        $triggers = get_option(self::WEBHOOK_TRIGGERS_OPTION, []);
        return is_array($triggers) ? array_values(array_filter($triggers, function ($t) {
            return !empty($t['key']) && !empty($t['label']);
        })) : [];
    }

    /**
     * Get required fields for meeting scheduling.
     */
    public static function get_gcal_required_fields(): array {
        $fields = get_option(self::GCAL_REQUIRED_OPTION, []);
        return is_array($fields) ? $fields : [];
    }

    /**
     * Convert a 2-letter country code to its flag emoji (Unicode regional indicators).
     */
    public static function flag_emoji(string $country_code): string {
        $country_code = strtoupper(trim($country_code));
        if (strlen($country_code) !== 2) return '';
        $offset = 0x1F1E6 - ord('A');
        // Numeric entities instead of mb_chr(): no mbstring dependency.
        $first  = html_entity_decode('&#' . (ord($country_code[0]) + $offset) . ';', ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $second = html_entity_decode('&#' . (ord($country_code[1]) + $offset) . ';', ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return $first . $second;
    }

    /**
     * Country resolution from visitor IP. Free no longer performs the
     * lookup itself (sending a visitor IP to a third-party endpoint is
     * GDPR-relevant and required documenting an extra "External Service"
     * the plugin doesn't otherwise need). The Pro addon keeps a richer
     * geo pipeline; on Free, we just return blanks and let the UI omit
     * the flag for fresh conversations.
     *
     * Pro can hook `global_ai_chat_lookup_country` to plug its own
     * resolver in.
     *
     * @return array{country: string, country_code: string}
     */
    public static function lookup_country(string $ip): array {
        $default = ['country' => '', 'country_code' => ''];
        $result  = apply_filters('global_ai_chat_lookup_country', $default, $ip);
        if (!is_array($result) || !isset($result['country'], $result['country_code'])) {
            return $default;
        }
        return $result;
    }

    /**
     * Save or append to a conversation.
     */
    public static function save_message(string $session_id, string $role, string $content, int $agent_id = 0): void {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;

        if (empty($session_id) || empty($content)) {
            return;
        }

        $now = current_time('mysql');
        $existing = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->prepare("SELECT id, messages FROM {$table} WHERE session_id = %s", $session_id) // phpcs:ignore WordPress.DB
        );

        $message = [
            'role'    => $role,
            'content' => $content,
            'time'    => $now,
        ];

        if ($existing) {
            $messages = json_decode($existing->messages, true);
            if (!is_array($messages)) {
                $messages = [];
            }
            $messages[] = $message;

            $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $table,
                [
                    'messages'      => wp_json_encode($messages),
                    'message_count' => count($messages),
                    'updated_at'    => $now,
                ],
                ['id' => $existing->id]
            );
        } else {
            $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
            $ua = isset($_SERVER['HTTP_USER_AGENT']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])) : '';

            // Resolve country from IP (cached per-IP)
            $geo = self::lookup_country($ip);

            $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $table,
                [
                    'session_id'    => $session_id,
                    'ip_address'    => $ip,
                    'country'       => $geo['country'],
                    'country_code'  => $geo['country_code'],
                    'user_agent'    => $ua,
                    'messages'      => wp_json_encode([$message]),
                    'message_count' => 1,
                    'agent_id'      => $agent_id,
                    'created_at'    => $now,
                    'updated_at'    => $now,
                ]
            );
        }
    }

    /**
     * Add tokens to a conversation's running total.
     */
    public static function add_tokens(string $session_id, int $tokens): void {
        if (empty($session_id) || $tokens <= 0) {
            return;
        }
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->prepare(
                "UPDATE {$table} SET tokens_used = tokens_used + %d, updated_at = %s WHERE session_id = %s", // phpcs:ignore WordPress.DB
                $tokens,
                current_time('mysql'),
                $session_id
            )
        );
    }

    /**
     * Get all conversations (list view).
     */
    public static function get_all(int $limit = 50, int $offset = 0): array {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;

        $rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->prepare("SELECT id, session_id, ip_address, country, country_code, message_count, tokens_used, agent_id, admin_read, human_requested, lead_info_collected, handoff_active, created_at, updated_at, messages, lead_name FROM {$table} ORDER BY updated_at DESC LIMIT %d OFFSET %d", $limit, $offset) // phpcs:ignore WordPress.DB
        );

        return $rows ? $rows : [];
    }

    public static function count_all(): int {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}"); // phpcs:ignore WordPress.DB
    }

    public static function count_unread(): int {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE admin_read = 0 AND (lead_info_collected = 1 OR human_requested = 1)"); // phpcs:ignore WordPress.DB
    }

    public static function mark_as_read(int $id): void {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        $wpdb->update($table, ['admin_read' => 1], ['id' => $id]); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    }

    /**
     * Get a single conversation.
     */
    public static function get(int $id) {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;

        return $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id) // phpcs:ignore WordPress.DB
        );
    }

    /**
     * Delete a conversation.
     */
    public static function delete(int $id): bool {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;

        $result = $wpdb->delete($table, ['id' => $id]); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        return $result !== false;
    }

    /**
     * Mark conversation as having a scheduled meeting.
     */
    public static function mark_meeting(string $session_id, array $meeting_info): void {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $table,
            [
                'meeting_scheduled' => 1,
                'meeting_info'      => wp_json_encode($meeting_info),
            ],
            ['session_id' => $session_id]
        );
    }

    /**
     * Save lead contact info from the AI agent. Supports dynamic fields.
     *
     * On Free this enforces a hard allowlist of {name, email}: any other
     * key the model tries to send (telefone, NIF, morada, custom fields)
     * is silently dropped — nothing is persisted, nothing is emailed.
     */
    public static function save_lead_info(string $session_id, array $info, array $agent_config = []): array {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;

        // Pre-compute the env-aware allowlist before reading existing
        // data so we can also strip legacy values that may sit in the
        // DB row (e.g. lead_phone left over from a pre-3.5 conversation).
        $allowed_keys = self::get_allowed_lead_keys($agent_config);

        // Get current full lead data + recent visitor messages for the
        // server-side name extraction fallback.
        $current = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->prepare("SELECT lead_name, lead_email, lead_phone, lead_company, lead_data, lead_info_collected, messages FROM {$table} WHERE session_id = %s", $session_id) // phpcs:ignore WordPress.DB
        );

        // Track whether the conversation was already known to have lead
        // info before this call — used below to detect the "first capture"
        // transition (zero lead fields → at least one lead field).
        $had_any_lead_before =
            !empty($current->lead_name) ||
            !empty($current->lead_email) ||
            !empty($current->lead_phone) ||
            !empty($current->lead_company);

        // Belt-and-braces name recovery: the model occasionally calls
        // save_lead_info with email-only even when the visitor gave a
        // clear self-introduction in the same message ("sou o Joao..."
        // / "chamo-me Ana..."). Scan the last few user messages with
        // simple Portuguese/English patterns and fill in the gap.
        if (in_array('name', $allowed_keys, true) && empty($info['name']) && empty($current->lead_name)) {
            $extracted = self::extract_name_from_recent_messages($current->messages ?? '');
            if ($extracted !== '') {
                $info['name'] = $extracted;
            }
        }
        // Same fallback for email — model is much more reliable here, but
        // if it ever omits a clear "@" address we recover it.
        if (in_array('email', $allowed_keys, true) && empty($info['email']) && empty($current->lead_email)) {
            $extracted_email = self::extract_email_from_recent_messages($current->messages ?? '');
            if ($extracted_email !== '') {
                $info['email'] = $extracted_email;
            }
        }

        $data = [];
        if ($current) {
            if (in_array('name', $allowed_keys, true)    && !empty($current->lead_name))    $data['name']    = $current->lead_name;
            if (in_array('email', $allowed_keys, true)   && !empty($current->lead_email))   $data['email']   = $current->lead_email;
            if (in_array('phone', $allowed_keys, true)   && !empty($current->lead_phone))   $data['phone']   = $current->lead_phone;
            if (in_array('company', $allowed_keys, true) && !empty($current->lead_company)) $data['company'] = $current->lead_company;
            if (!empty($current->lead_data)) {
                $extra = json_decode($current->lead_data, true);
                if (is_array($extra)) {
                    foreach ($extra as $k => $v) {
                        if (in_array($k, $allowed_keys, true)) {
                            $data[$k] = $v;
                        }
                    }
                }
            }
        }

        $saved_keys = [];

        foreach ($info as $key => $value) {
            if (!in_array($key, $allowed_keys, true)) continue;
            $value = is_string($value) ? sanitize_text_field($value) : $value;
            if ($value === '' || $value === null) continue;
            $data[$key] = $value;
            $saved_keys[] = $key;
        }

        if (empty($saved_keys)) {
            return ['success' => false, 'error' => __('Nenhuma informacao valida fornecida.', 'global-ai-chat')];
        }

        // Build update — built-in fields map to columns; everything else goes to lead_data JSON.
        // The PT keys mirror EN so an agent labeled "telefone"/"nome"/"empresa"
        // (which sanitize_dynamic_list slugifies into "telefone"/"nome"/"empresa"
        // when the row was added without an explicit key) still routes the
        // visitor's data to the dedicated DB columns instead of stashing
        // it into the lead_data JSON blob and losing column-level
        // filtering/display.
        $builtin_map = [
            'name' => 'lead_name', 'nome' => 'lead_name',
            'email' => 'lead_email',
            'phone' => 'lead_phone', 'telefone' => 'lead_phone', 'telemovel' => 'lead_phone', 'tel' => 'lead_phone',
            'company' => 'lead_company', 'empresa' => 'lead_company',
        ];
        $update = [];
        $extra_data = [];
        foreach ($data as $k => $v) {
            if (isset($builtin_map[$k])) {
                $update[$builtin_map[$k]] = $k === 'email' ? sanitize_email($v) : sanitize_text_field($v);
            } else {
                $extra_data[$k] = sanitize_text_field($v);
            }
        }
        $update['lead_data'] = wp_json_encode($extra_data);

        // Check if all allowed fields are collected
        $all_collected = true;
        foreach ($allowed_keys as $fk) {
            if (empty($data[$fk])) {
                $all_collected = false;
                break;
            }
        }
        if ($all_collected && !empty($allowed_keys)) {
            $update['lead_info_collected'] = 1;
        }

        $wpdb->update($table, $update, ['session_id' => $session_id]); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

        // First capture = the conversation had no lead fields before this
        // call and now has at least one. Used by the caller to fire a
        // single "new lead" notification on the visitor becoming
        // identifiable, even when the agent requires more fields than the
        // visitor has provided so far (otherwise admins only ever hear
        // about complete leads — too strict for live-chat handoff).
        $now_has_any_lead_field =
            !empty($update['lead_name']) ||
            !empty($update['lead_email']) ||
            !empty($update['lead_phone']) ||
            !empty($update['lead_company']);
        $first_capture = !$had_any_lead_before && $now_has_any_lead_field && !empty($saved_keys);

        return [
            'success'       => true,
            'saved'         => $saved_keys,
            'all_collected' => $all_collected,
            'first_capture' => $first_capture,
        ];
    }

    /**
     * Add a custom trigger reason to the conversation.
     */
    public static function add_triggered_reason(string $session_id, string $reason_key): void {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        $current = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->prepare("SELECT triggered_reasons FROM {$table} WHERE session_id = %s", $session_id) // phpcs:ignore WordPress.DB
        );
        $reasons = $current ? json_decode($current, true) : [];
        if (!is_array($reasons)) $reasons = [];
        if (!in_array($reason_key, $reasons, true)) {
            $reasons[] = $reason_key;
            $wpdb->update($table, ['triggered_reasons' => wp_json_encode($reasons)], ['session_id' => $session_id]); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        }
    }

    /**
     * Get all collected lead data for a conversation (built-in + custom).
     */
    public static function get_lead_data(object $conv): array {
        $allowed = self::get_allowed_lead_keys();
        $data = [];
        if (in_array('name', $allowed, true)    && !empty($conv->lead_name))    $data['name']    = $conv->lead_name;
        if (in_array('email', $allowed, true)   && !empty($conv->lead_email))   $data['email']   = $conv->lead_email;
        if (in_array('phone', $allowed, true)   && !empty($conv->lead_phone))   $data['phone']   = $conv->lead_phone;
        if (in_array('company', $allowed, true) && !empty($conv->lead_company)) $data['company'] = $conv->lead_company;
        if (!empty($conv->lead_data)) {
            $extra = json_decode($conv->lead_data, true);
            if (is_array($extra)) {
                foreach ($extra as $k => $v) {
                    if (in_array($k, $allowed, true)) {
                        $data[$k] = $v;
                    }
                }
            }
        }
        return $data;
    }

    /**
     * Mark that the visitor requested human contact.
     */
    public static function mark_human_requested(string $session_id, string $reason = ''): array {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $table,
            ['human_requested' => 1],
            ['session_id' => $session_id]
        );
        return ['success' => true, 'message' => __('Pedido de contacto humano registado.', 'global-ai-chat')];
    }

    /**
     * Build agent tools for lead management (dynamic).
     * Accepts optional agent config array; falls back to global wp_options.
     */
    public static function get_agent_tools( array $agent_config = [] ): array {
        $tools = [];

        // Resolve lead fields from agent config or global, then enforce
        // the env-aware allowlist (Free → name+email only; Pro → all).
        $fields = !empty($agent_config['lead_fields']) ? $agent_config['lead_fields'] : self::get_lead_fields();
        $lead_enabled = isset($agent_config['lead_enabled']) ? intval($agent_config['lead_enabled']) : 1;
        $allowed_keys = self::get_allowed_lead_keys($agent_config);
        $enabled_fields = $lead_enabled
            ? array_filter($fields, function ($f) use ($allowed_keys) {
                return !empty($f['enabled']) && in_array(($f['key'] ?? ''), $allowed_keys, true);
            })
            : [];

        // Universal fallback: if the agent has lead collection enabled
        // but the field list ended up empty (malformed config / legacy
        // data), synthesise name+email so the tool schema is always
        // useful instead of degenerate.
        if ($lead_enabled && empty($enabled_fields)) {
            $enabled_fields = [
                ['key' => 'name',  'label' => 'Nome',  'enabled' => true],
                ['key' => 'email', 'label' => 'Email', 'enabled' => true],
            ];
        }

        if (!empty($enabled_fields)) {
            // Stronger property descriptions tell the model exactly when
            // to extract — generic labels like "Nome" weren't enough; the
            // model would skip name when several fields came in a single
            // message and only persist email.
            $rich_descriptions = [
                'name'    => 'Nome do visitante. SEMPRE extrair quando mencionado, mesmo entre outros dados. Aceita primeiro nome ("Joao"), nome completo ("Joao Silva"), abreviacoes ("J. Silva") ou apresentacoes implicitas ("sou o Pedro" → name="Pedro", "chamo-me Ana" → name="Ana").',
                'email'   => 'Endereco de email do visitante. Extrai sempre que houver "@" numa mensagem ou apresentacao explicita.',
                'phone'   => 'Numero de telefone / telemovel do visitante (apenas digitos e separadores).',
                'company' => 'Nome da empresa onde o visitante trabalha ou que representa.',
            ];
            $properties = [];
            foreach ($enabled_fields as $f) {
                $key = $f['key'];
                $properties[$key] = [
                    'type'        => 'string',
                    'description' => $rich_descriptions[$key] ?? (string) ($f['label'] ?? $key),
                ];
            }
            $tools[] = [
                'type' => 'function',
                'name' => 'save_lead_info',
                'description' => 'Guarda dados do lead recolhidos durante a conversa. CRITICO: se o visitante fornecer varios campos numa unica mensagem (ex: "Sou o Joao Silva, joao@x.com" → chama save_lead_info({name: "Joao Silva", email: "joao@x.com"})), inclui TODOS os campos suportados numa UNICA chamada — nao omitas nenhum dos declarados em parameters.properties. Aceita extracao parcial e multiplas chamadas se os campos vierem em mensagens diferentes. NUNCA envies chaves nao declaradas; chaves extra sao silenciosamente descartadas pelo servidor.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => $properties,
                    'required' => [],
                ],
            ];
        }

        // Always offer the human contact tool
        $tools[] = [
            'type' => 'function',
            'name' => 'request_human_contact',
            'description' => 'Regista pedido de atendente humano (visitante pede explicitamente ou mostra insatisfacao).',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'reason' => ['type' => 'string', 'description' => 'Razao do pedido (opcional)'],
                ],
                'required' => [],
            ],
        ];

        // Custom triggers (email + webhook merged, excluding built-ins)
        $email_triggers = !empty($agent_config['email_triggers']) ? $agent_config['email_triggers'] : self::get_email_triggers();
        $webhook_triggers = !empty($agent_config['webhook_triggers']) ? $agent_config['webhook_triggers'] : self::get_webhook_triggers();

        $custom_triggers = [];
        foreach ($email_triggers as $t) {
            if (empty($t['builtin']) && !empty($t['enabled'])) {
                $custom_triggers[$t['key']] = $t['label'];
            }
        }
        foreach ($webhook_triggers as $t) {
            if (empty($t['builtin']) && !empty($t['enabled'])) {
                $custom_triggers[$t['key']] = $t['label'];
            }
        }
        if (!empty($custom_triggers)) {
            $tools[] = [
                'type' => 'function',
                'name' => 'trigger_notification',
                'description' => 'Marca razao de notificacao quando detetares situacao correspondente.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'reason_key' => [
                            'type' => 'string',
                            'enum' => array_keys($custom_triggers),
                            'description' => 'Chave da razao. Valores possiveis: ' . implode(', ', array_map(function ($k, $v) { return "$k ($v)"; }, array_keys($custom_triggers), $custom_triggers)),
                        ],
                    ],
                    'required' => ['reason_key'],
                ],
            ];
        }

        return $tools;
    }

    /**
     * Build instructions to append to the system prompt.
     */
    /**
     * Build instructions to append to the system prompt.
     * Accepts optional agent config array; falls back to global wp_options.
     */
    public static function get_system_prompt_addon( array $agent_config = [] ): string {
        $lines = [];

        // Lead collection — env-aware allowlist guarantees the prompt
        // matches what the tool schema and the save handler accept.
        $allowed_keys = self::get_allowed_lead_keys($agent_config);
        $fields = !empty($agent_config['lead_fields']) ? $agent_config['lead_fields'] : self::get_lead_fields();
        $lead_enabled = isset($agent_config['lead_enabled']) ? intval($agent_config['lead_enabled']) : 1;
        $enabled = $lead_enabled ? array_filter($fields, function ($f) use ($allowed_keys) {
            return !empty($f['enabled']) && in_array(($f['key'] ?? ''), $allowed_keys, true);
        }) : [];

        // Universal fallback: lead collection enabled with no fields
        // configured falls back to name+email so the agent always has a
        // way to identify the visitor.
        if ($lead_enabled && empty($enabled)) {
            $enabled = [
                ['key' => 'name',  'label' => 'Nome',  'enabled' => true],
                ['key' => 'email', 'label' => 'Email', 'enabled' => true],
            ];
        }

        if (!empty($enabled)) {
            $labels = array_map(function ($f) { return strtolower($f['label']); }, $enabled);
            $keys   = array_map(function ($f) { return $f['key']; }, $enabled);
            $lines[] = "\n# RECOLHA DE LEADS (REGRAS OBRIGATORIAS)";
            $lines[] = 'Campos a recolher: ' . implode(', ', $labels) . '.';
            $lines[] = 'Keys EXACTAS para save_lead_info (usa estas, nao traduzas): ' . implode(', ', $keys) . '.';
            $lines[] = 'PEDIR: Pede UM campo por mensagem (mais natural). NUNCA empilhes pedidos.';
            $lines[] = 'GUARDAR: Quando o visitante FORNECE qualquer campo, chama save_lead_info IMEDIATAMENTE.';
            $lines[] = 'CRITICO: Se o visitante fornecer VARIOS campos numa unica mensagem, faz UMA chamada save_lead_info com TODOS os campos juntos. NUNCA omitas um campo que o visitante forneceu — extrai e envia mesmo que so esteja implicito ("sou o X" → name=X).';
            $lines[] = 'Para "name": aceita qualquer forma (primeiro nome, nome completo, iniciais). Se o visitante diz "sou o Thiago" ou "meu nome e Thiago Vaz", o valor e o nome literal — guarda sempre.';
            $lines[] = 'Quando TODAS as informacoes ativas estiverem recolhidas, o visitante e classificado como lead. Nao perguntes campos ja guardados.';
            $lines[] = 'Se o visitante mencionar campos que nao estao na lista acima, ignora-os silenciosamente — extrai apenas as keys autorizadas.';
        }

        // Meeting / Google Calendar
        $gcal_enabled = isset($agent_config['gcal_enabled']) ? intval($agent_config['gcal_enabled']) : (get_option('growthai_gcal_enabled', '0') === '1' ? 1 : 0);
        $gcal_required = !empty($agent_config['gcal_required_fields']) ? $agent_config['gcal_required_fields'] : self::get_gcal_required_fields();

        if ($gcal_enabled) {
            $lines[] = "\n# AGENDAMENTO (Google Calendar real — OBRIGATORIO seguir todos os passos)";
            $lines[] = 'PASSO 1: Visitante pede reuniao → chama check_calendar_availability para o dia pedido. NAO digas horarios sem chamar. Se nao chamaste, diz "vou verificar" e chama.';
            $lines[] = 'PASSO 2: Mostra os horarios livres reais devolvidos pela funcao.';
            $lines[] = 'PASSO 3: Visitante escolhe horario → chama schedule_meeting. So confirmas "agendado/marcado" APOS receberes event_id na resposta da funcao.';
            $lines[] = 'PASSO 4: Se funcao retornar erro → diz honestamente "nao consegui agendar" e sugere email/humano.';
            $lines[] = 'REGRAS: Datas sempre em ISO 8601 com fuso (ex: 2026-05-15T14:00:00+01:00). Ano atual e ' . gmdate('Y') . '. Se visitante diz "dia 17" assume ' . gmdate('Y-m') . '-17. NUNCA uses datas passadas. NUNCA confirmes agendamento sem event_id real.';
            if (!empty($gcal_required)) {
                $req_labels = is_array($gcal_required) ? implode(', ', $gcal_required) : $gcal_required;
                $lines[] = 'PRE-REQUISITO: Antes de schedule_meeting recolhe: ' . $req_labels . '. Se faltar, pede primeiro.';
            }
        }

        $lines[] = "\n# HUMANO";
        $lines[] = 'Se visitante pede atendente real → chama request_human_contact e confirma que a equipa contactara em breve.';

        // Custom trigger instructions (email + webhook, excluding built-ins)
        $email_triggers = !empty($agent_config['email_triggers']) ? $agent_config['email_triggers'] : self::get_email_triggers();
        $webhook_triggers = !empty($agent_config['webhook_triggers']) ? $agent_config['webhook_triggers'] : self::get_webhook_triggers();

        $custom = [];
        foreach ($email_triggers as $t) {
            if (empty($t['builtin']) && !empty($t['enabled'])) {
                $custom[$t['key']] = $t['label'];
            }
        }
        foreach ($webhook_triggers as $t) {
            if (empty($t['builtin']) && !empty($t['enabled']) && !isset($custom[$t['key']])) {
                $custom[$t['key']] = $t['label'];
            }
        }
        if (!empty($custom)) {
            $lines[] = "\n# NOTIFICACOES — chama trigger_notification(reason_key) quando:";
            foreach ($custom as $k => $l) {
                $lines[] = '- ' . $k . ': ' . $l;
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Execute a lead-related function call from the AI.
     */
    public static function execute_function(string $name, array $args, string $session_id, array $agent_config = []): array {
        if (empty($session_id)) {
            return ['error' => __('Sessao nao identificada.', 'global-ai-chat')];
        }

        switch ($name) {
            case 'save_lead_info':
                $result = self::save_lead_info($session_id, $args, $agent_config);
                // Notify when either:
                //   (a) every required field is now collected — strict signal,
                //       was the only fire condition before 3.6.8.
                //   (b) this is the first time the conversation captured any
                //       lead field at all — covers the common case where the
                //       agent's lead_fields list demands more keys than the
                //       visitor has actually provided yet, but admins still
                //       want to know a lead became identifiable.
                if (!empty($result['all_collected']) || !empty($result['first_capture'])) {
                    self::maybe_send_summary($session_id, 'lead_info_collected');
                    do_action('global_ai_chat_notify', 'lead_info_collected', $session_id);
                }
                return $result;

            case 'request_human_contact':
                $reason = isset($args['reason']) ? sanitize_text_field($args['reason']) : '';
                $result = self::mark_human_requested($session_id, $reason);
                self::maybe_send_summary($session_id, 'human_requested');
                do_action('global_ai_chat_notify', 'human_requested', $session_id);
                return $result;

            case 'trigger_notification':
                $key = isset($args['reason_key']) ? sanitize_text_field($args['reason_key']) : '';
                if (empty($key)) return ['error' => __('reason_key obrigatorio.', 'global-ai-chat')];
                self::add_triggered_reason($session_id, $key);
                self::maybe_send_summary($session_id, $key);
                do_action('global_ai_chat_notify', $key, $session_id);
                return ['success' => true, 'triggered' => $key];

            default:
                /* translators: %s: unknown function name returned by the model */
                return ['error' => sprintf(__('Funcao desconhecida: %s', 'global-ai-chat'), $name)];
        }
    }

    /**
     * Legacy — kept for backward compat. Use get_enabled_lead_field_keys().
     */
    public static function get_required_fields(): array {
        return self::get_enabled_lead_field_keys();
    }

    /**
     * Send summary email to admin.
     *
     * @param string $session_id  Conversation session ID.
     * @param string $trigger_key Which trigger fired this (to check if it's enabled).
     */
    public static function maybe_send_summary(string $session_id, string $trigger_key = ''): void {
        // Email lead notifications ship in the Pro addon. Free leaves the
        // legacy summary_enabled/summary_email columns untouched (so an
        // upgrade to Pro re-activates them) but never reaches wp_mail().
        if (!GrowthAI_Extensions::feature_enabled('email_notifications')) {
            return;
        }

        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        $conv = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->prepare("SELECT * FROM {$table} WHERE session_id = %s", $session_id) // phpcs:ignore WordPress.DB
        );

        if (!$conv || $conv->summary_sent) {
            return;
        }

        // Resolve summary config from agent or global
        $agent_id = isset($conv->agent_id) ? intval($conv->agent_id) : 0;
        $summary_enabled = false;
        $to = '';
        $email_triggers = [];

        if ($agent_id > 0 && class_exists('GrowthAI_Agent')) {
            $agent = GrowthAI_Agent::get_by_id($agent_id);
            if ($agent) {
                $cfg = GrowthAI_Agent::row_to_config($agent);
                $summary_enabled = !empty($cfg['summary_enabled']);
                $to = sanitize_email($cfg['summary_email'] ?? '');
                $email_triggers = $cfg['email_triggers'] ?? [];
            }
        }

        // Fallback to global if no agent config
        if (!$summary_enabled && !$to) {
            $summary_enabled = get_option('growthai_summary_enabled', '0') === '1';
            $to = sanitize_email(get_option('growthai_summary_email', ''));
            $email_triggers = self::get_email_triggers();
        }

        if (!$summary_enabled) {
            return;
        }
        if (empty($to) || !is_email($to)) {
            return;
        }

        // Check if the trigger_key is enabled in the configured email triggers
        $trigger_reason = '';
        if (!empty($trigger_key)) {
            foreach ($email_triggers as $t) {
                if (($t['key'] ?? '') === $trigger_key && !empty($t['enabled'])) {
                    $trigger_reason = $t['label'] ?? $trigger_key;
                    break;
                }
            }
        }

        if (empty($trigger_reason)) {
            return;
        }

        $messages = json_decode($conv->messages, true);
        if (!is_array($messages)) {
            return;
        }

        $site_name = get_bloginfo('name');
        if ($conv->human_requested) {
            $subject_prefix = '[Contacto Humano] ';
        } elseif ($conv->meeting_scheduled) {
            $subject_prefix = '[Reuniao Agendada] ';
        } else {
            $subject_prefix = '[Novo Lead] ';
        }
        $subject = $subject_prefix . $site_name . ' — Global AI Chat';

        // Build HTML email
        $html = '<div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;background:#f8fafc;padding:20px;">';
        $html .= '<div style="background:#1e293b;color:#fff;padding:20px;border-radius:8px 8px 0 0;">';
        $html .= '<h2 style="margin:0;">' . esc_html($subject_prefix) . '</h2>';
        $html .= '<p style="margin:4px 0 0;opacity:0.8;">' . esc_html($site_name) . ' — ' . esc_html($trigger_reason) . '</p>';
        $html .= '</div>';
        $html .= '<div style="background:#fff;padding:20px;border-radius:0 0 8px 8px;">';

        // Lead contact info (built-in + custom fields)
        $lead_data = self::get_lead_data($conv);
        if (!empty($lead_data)) {
            $field_map = [];
            foreach (self::get_lead_fields() as $f) {
                $field_map[$f['key']] = $f['label'];
            }
            $html .= '<div style="background:#eef2ff;border:1px solid #c7d2fe;border-radius:8px;padding:16px;margin-bottom:20px;">';
            $html .= '<h3 style="margin:0 0 10px;color:#4338ca;">Dados de Contacto</h3>';
            foreach ($lead_data as $k => $v) {
                $label = $field_map[$k] ?? ucfirst($k);
                if ($k === 'email') {
                    $html .= '<p style="margin:4px 0;"><strong>' . esc_html($label) . ':</strong> <a href="mailto:' . esc_attr($v) . '">' . esc_html($v) . '</a></p>';
                } else {
                    $html .= '<p style="margin:4px 0;"><strong>' . esc_html($label) . ':</strong> ' . esc_html($v) . '</p>';
                }
            }
            $html .= '</div>';
        }

        // Meeting info
        if ($conv->meeting_scheduled && !empty($conv->meeting_info)) {
            $meeting = json_decode($conv->meeting_info, true);
            if (is_array($meeting)) {
                $html .= '<div style="background:#ecfdf5;border:1px solid #a7f3d0;border-radius:8px;padding:16px;margin-bottom:20px;">';
                $html .= '<h3 style="margin:0 0 10px;color:#065f46;">Reuniao Agendada</h3>';
                if (!empty($meeting['title'])) {
                    $html .= '<p style="margin:4px 0;"><strong>Titulo:</strong> ' . esc_html($meeting['title']) . '</p>';
                }
                if (!empty($meeting['start'])) {
                    $html .= '<p style="margin:4px 0;"><strong>Data/Hora:</strong> ' . esc_html($meeting['start']) . '</p>';
                }
                if (!empty($meeting['link'])) {
                    $html .= '<p style="margin:4px 0;"><a href="' . esc_url($meeting['link']) . '">Ver no Google Calendar</a></p>';
                }
                $html .= '</div>';
            }
        }

        // Human contact requested
        if ($conv->human_requested) {
            $html .= '<div style="background:#fef3c7;border:1px solid #fde68a;border-radius:8px;padding:16px;margin-bottom:20px;">';
            $html .= '<h3 style="margin:0 0 6px;color:#92400e;">Contacto Humano Pedido</h3>';
            $html .= '<p style="margin:0;font-size:13px;">O visitante pediu para falar com uma pessoa. Contacte-o o mais rapido possivel.</p>';
            $html .= '</div>';
        }

        // Visitor info
        $html .= '<div style="background:#f1f5f9;border-radius:8px;padding:12px;margin-bottom:20px;font-size:13px;">';
        $html .= '<strong>Info do visitante:</strong><br>';
        $html .= 'IP: ' . esc_html($conv->ip_address ?: '—') . '<br>';
        $html .= 'Mensagens: ' . intval($conv->message_count) . '<br>';
        $html .= 'Iniciada: ' . esc_html($conv->created_at);
        $html .= '</div>';

        // Conversation
        $html .= '<h3 style="margin:20px 0 10px;">Conversa</h3>';
        foreach ($messages as $msg) {
            $role = isset($msg['role']) ? $msg['role'] : '';
            $content = isset($msg['content']) ? $msg['content'] : '';
            if ($role === 'user') {
                $html .= '<div style="margin-bottom:12px;text-align:right;">';
                $html .= '<div style="display:inline-block;background:#4f46e5;color:#fff;padding:10px 14px;border-radius:12px;max-width:80%;text-align:left;font-size:14px;">';
                $html .= nl2br(esc_html($content));
                $html .= '</div>';
                $html .= '<div style="font-size:11px;color:#64748b;margin-top:2px;">Visitante</div>';
                $html .= '</div>';
            } else {
                $html .= '<div style="margin-bottom:12px;">';
                $html .= '<div style="display:inline-block;background:#f1f5f9;color:#1e293b;padding:10px 14px;border-radius:12px;max-width:80%;font-size:14px;">';
                $html .= nl2br(esc_html($content));
                $html .= '</div>';
                $html .= '<div style="font-size:11px;color:#64748b;margin-top:2px;">Agente IA</div>';
                $html .= '</div>';
            }
        }

        $html .= '<div style="margin-top:30px;padding-top:20px;border-top:1px solid #e2e8f0;font-size:12px;color:#64748b;text-align:center;">';
        $html .= 'Email enviado automaticamente pelo Global AI Chat.';
        $html .= '</div>';
        $html .= '</div></div>';

        $headers = ['Content-Type: text/html; charset=UTF-8'];
        $sent = wp_mail($to, $subject, $html, $headers);

        if ($sent) {
            $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $table,
                ['summary_sent' => 1],
                ['id' => $conv->id]
            );
        }
    }

    /**
     * Get first user message as preview.
     */
    public static function get_preview(string $messages_json): string {
        $messages = json_decode($messages_json, true);
        if (!is_array($messages)) {
            return '';
        }
        foreach ($messages as $msg) {
            if (isset($msg['role']) && $msg['role'] === 'user' && !empty($msg['content'])) {
                return mb_substr($msg['content'], 0, 80);
            }
        }
        return '';
    }

    /**
     * Register submenu page.
     */
    public function add_submenu(): void {
        add_submenu_page(
            'global-ai-chat',
            __('Conversas', 'global-ai-chat'),
            __('Conversas', 'global-ai-chat'),
            'manage_options',
            'global-ai-chat-conversations',
            [$this, 'render_page']
        );
    }

    public function enqueue_assets($hook): void {
        if (false === strpos($hook, 'global-ai-chat-conversations')) {
            return;
        }
        wp_enqueue_style(
            'growthai-conversations',
            GROWTHAI_CHAT_PLUGIN_URL . 'admin/css/admin-style.css',
            [],
            GROWTHAI_CHAT_VERSION
        );
        wp_enqueue_script(
            'growthai-conversations',
            GROWTHAI_CHAT_PLUGIN_URL . 'admin/js/conversations.js',
            ['jquery'],
            GROWTHAI_CHAT_VERSION,
            true
        );
        wp_localize_script('growthai-conversations', 'growthaiConversations', [
            'ajaxUrl'   => admin_url('admin-ajax.php'),
            'nonce'     => wp_create_nonce('growthai_conversations_nonce'),
            'restNonce' => wp_create_nonce('wp_rest'),
        ]);
    }

    public function render_page(): void {
        if (!current_user_can('manage_options')) {
            return;
        }

        $per_page = 50;
        $current_page = isset($_GET['paged']) ? max(1, intval($_GET['paged'])) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $offset = ($current_page - 1) * $per_page;
        $total = self::count_all();
        $total_pages = max(1, (int) ceil($total / $per_page));
        $conversations = self::get_all($per_page, $offset);
        ?>
        <div class="wrap growthai-wrap">
            <div class="growthai-admin-header">
                <div class="growthai-admin-header-left">
                    <img src="<?php echo esc_url(GROWTHAI_CHAT_PLUGIN_URL . 'admin/img/logo-globalai-white.png'); ?>" alt="Global AI" />
                </div>
                <span class="growthai-admin-header-title"><?php esc_html_e('Conversas', 'global-ai-chat'); ?></span>
                <span class="growthai-admin-header-version">v<?php echo esc_html(GROWTHAI_CHAT_VERSION); ?></span>
            </div>

            <div class="growthai-conversations-wrapper">
                <!-- Left column: conversation list -->
                <div class="growthai-conversations-list">
                    <div class="growthai-conversations-list-header">
                        <h3 style="margin:0;"><?php esc_html_e('Conversas', 'global-ai-chat'); ?></h3>
                        <span class="growthai-badge" style="background:#e2e8f0;color:var(--gai-text-muted);"><?php echo intval($total); ?></span>
                    </div>
                    <div class="growthai-conversations-items">
                        <?php if (empty($conversations)) : ?>
                            <div class="growthai-conversations-empty">
                                <span class="dashicons dashicons-format-chat"></span>
                                <p><?php esc_html_e('Ainda nao existem conversas.', 'global-ai-chat'); ?></p>
                            </div>
                        <?php else : ?>
                            <?php foreach ($conversations as $conv) :
                                $preview = self::get_preview($conv->messages);
                                $lead_name = !empty($conv->lead_name) ? $conv->lead_name : '';
                                $display_name = $lead_name ?: __('Visitante anónimo', 'global-ai-chat');
                                $flag = !empty($conv->country_code) ? self::flag_emoji($conv->country_code) : '';
                                $location = trim($flag . ' ' . ($conv->country ?? ''));
                            ?>
                                <div class="growthai-conversation-item" data-id="<?php echo esc_attr($conv->id); ?>">
                                    <?php
                                    $agent_label = '';
                                    if (!empty($conv->agent_id) && class_exists('GrowthAI_Agent')) {
                                        $conv_agent = GrowthAI_Agent::get_by_id(intval($conv->agent_id));
                                        if ($conv_agent) {
                                            $agent_label = $conv_agent->name;
                                        }
                                    }
                                    ?>
                                    <div class="growthai-conversation-item-header">
                                        <span class="growthai-conversation-item-name"><?php echo esc_html($display_name); ?></span>
                                        <span class="growthai-conversation-item-count"><?php echo intval($conv->message_count); ?> msgs · <?php echo esc_html( number_format_i18n( intval( $conv->tokens_used ?? 0 ) ) ); ?> tokens</span>
                                    </div>
                                    <?php if (!empty($agent_label)) : ?>
                                        <div style="margin-top:2px;"><span class="growthai-badge" style="font-size:9px;background:#e0e7ff;color:#3730a3;"><?php echo esc_html($agent_label); ?></span></div>
                                    <?php endif; ?>
                                    <div class="growthai-conversation-item-meta">
                                        <span class="growthai-conversation-item-ip"><?php echo esc_html($conv->ip_address ?: '—'); ?></span>
                                        <?php if (!empty($location)) : ?>
                                            <span class="growthai-conversation-item-country"><?php echo esc_html($location); ?></span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="growthai-conversation-item-preview"><?php echo esc_html($preview ?: '(sem mensagens)'); ?></div>
                                    <div style="display:flex;align-items:center;gap:6px;margin-top:4px;">
                                        <span class="growthai-conversation-item-date"><?php echo esc_html(human_time_diff(strtotime($conv->updated_at), current_time('timestamp'))); ?> <?php esc_html_e('atras', 'global-ai-chat'); ?></span>
                                        <?php if (!empty($conv->handoff_active)) : ?>
                                            <span class="growthai-badge" style="font-size:9px;background:#fef3c7;color:#92400e;animation:growthai-pulse 2s infinite;"><?php esc_html_e('Atendimento ativo', 'global-ai-chat'); ?></span>
                                        <?php elseif (!empty($conv->human_requested)) : ?>
                                            <span class="growthai-badge" style="font-size:9px;background:#fee2e2;color:#991b1b;"><?php esc_html_e('Pediu humano', 'global-ai-chat'); ?></span>
                                        <?php endif; ?>
                                        <?php if (empty($conv->admin_read) && (!empty($conv->lead_info_collected) || !empty($conv->human_requested))) : ?>
                                            <span style="width:8px;height:8px;background:#4f46e5;border-radius:50;display:inline-block;" title="<?php esc_attr_e('Nao lida', 'global-ai-chat'); ?>"></span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                    <?php if ($total_pages > 1) : ?>
                        <div style="display:flex;align-items:center;justify-content:center;gap:8px;padding:12px 16px;border-top:1px solid var(--gai-border);font-size:12px;">
                            <?php if ($current_page > 1) : ?>
                                <a href="<?php echo esc_url(add_query_arg('paged', $current_page - 1)); ?>" class="button button-small">&laquo; <?php esc_html_e('Anterior', 'global-ai-chat'); ?></a>
                            <?php endif; ?>
                            <span style="color:var(--gai-text-muted);">
                                <?php
                                /* translators: 1: current page number, 2: total page count */
                                printf(esc_html__('Pagina %1$d de %2$d', 'global-ai-chat'), intval($current_page), intval($total_pages));
                                ?>
                            </span>
                            <?php if ($current_page < $total_pages) : ?>
                                <a href="<?php echo esc_url(add_query_arg('paged', $current_page + 1)); ?>" class="button button-small"><?php esc_html_e('Seguinte', 'global-ai-chat'); ?> &raquo;</a>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Right column: conversation viewer -->
                <div class="growthai-conversations-viewer">
                    <div class="growthai-conversations-viewer-empty" id="growthai-conv-empty">
                        <span class="dashicons dashicons-arrow-left-alt"></span>
                        <p><?php esc_html_e('Selecione uma conversa para ver as mensagens.', 'global-ai-chat'); ?></p>
                    </div>

                    <div class="growthai-conversations-viewer-content" id="growthai-conv-content" style="display:none;">
                        <div class="growthai-conversations-viewer-header">
                            <div>
                                <h3 id="growthai-conv-title" style="margin:0;"></h3>
                                <p class="description" id="growthai-conv-meta" style="margin:4px 0 0;"></p>
                            </div>
                            <button type="button" class="button" id="growthai-conv-delete" style="color:#dc3232;">
                                <span class="dashicons dashicons-trash" style="font-size:14px;width:14px;height:14px;line-height:20px;"></span>
                                <?php esc_html_e('Eliminar', 'global-ai-chat'); ?>
                            </button>
                        </div>
                        <div class="growthai-conversations-messages" id="growthai-conv-messages"></div>
                    </div>
                </div>
            </div>
        </div>
        <?php
    }

    public function ajax_list_conversations(): void {
        check_ajax_referer('growthai_conversations_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error([], 403);
        }

        $per_page = isset($_POST['per_page']) ? absint($_POST['per_page']) : 50;
        $offset   = isset($_POST['offset']) ? absint($_POST['offset']) : 0;

        $conversations = self::get_all($per_page, $offset);
        $items = [];

        foreach ($conversations as $conv) {
            $preview = self::get_preview($conv->messages);
            $lead_name = !empty($conv->lead_name) ? $conv->lead_name : '';
            $display_name = $lead_name ?: 'Visitante anonimo';
            $flag = !empty($conv->country_code) ? self::flag_emoji($conv->country_code) : '';
            $location = trim($flag . ' ' . ($conv->country ?? ''));

            $agent_label = '';
            if (!empty($conv->agent_id) && class_exists('GrowthAI_Agent')) {
                $conv_agent = GrowthAI_Agent::get_by_id(intval($conv->agent_id));
                if ($conv_agent) {
                    $agent_label = $conv_agent->name;
                }
            }

            $items[] = [
                'id'                  => intval($conv->id),
                'display_name'        => $display_name,
                'ip'                  => $conv->ip_address ?: '—',
                'location'            => $location,
                'message_count'       => intval($conv->message_count),
                'tokens_used'         => intval($conv->tokens_used ?? 0),
                'agent_label'         => $agent_label,
                'preview'             => $preview ?: '(sem mensagens)',
                'time_ago'            => human_time_diff(strtotime($conv->updated_at), current_time('timestamp')),
                'human_requested'     => intval($conv->human_requested ?? 0),
                'handoff_active'      => intval($conv->handoff_active ?? 0),
                'admin_read'          => intval($conv->admin_read ?? 0),
                'lead_info_collected' => intval($conv->lead_info_collected ?? 0),
            ];
        }

        wp_send_json_success([
            'items' => $items,
            'total' => self::count_all(),
        ]);
    }

    public function ajax_load_conversation(): void {
        check_ajax_referer('growthai_conversations_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => esc_html__('Sem permissoes.', 'global-ai-chat')], 403);
        }

        $id = isset($_POST['id']) ? intval($_POST['id']) : 0;
        $conv = self::get($id);

        if (!$conv) {
            wp_send_json_error(['message' => esc_html__('Conversa nao encontrada.', 'global-ai-chat')]);
        }

        self::mark_as_read($id);

        $messages = json_decode($conv->messages, true);
        if (!is_array($messages)) {
            $messages = [];
        }

        // Backfill country if missing and we have an IP
        if (empty($conv->country) && !empty($conv->ip_address)) {
            $geo = self::lookup_country($conv->ip_address);
            if (!empty($geo['country'])) {
                global $wpdb;
                $table = $wpdb->prefix . self::TABLE;
                $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                    $table,
                    ['country' => $geo['country'], 'country_code' => $geo['country_code']],
                    ['id' => $conv->id]
                );
                $conv->country = $geo['country'];
                $conv->country_code = $geo['country_code'];
            }
        }

        // Resolve agent name
        $agent_name = '';
        $agent_id_val = isset($conv->agent_id) ? intval($conv->agent_id) : 0;
        if ($agent_id_val > 0 && class_exists('GrowthAI_Agent')) {
            $conv_agent = GrowthAI_Agent::get_by_id($agent_id_val);
            if ($conv_agent) {
                $agent_name = $conv_agent->name;
            }
        }

        wp_send_json_success([
            'id'                => $conv->id,
            'session_id'        => $conv->session_id,
            'ip_address'        => $conv->ip_address,
            'country'           => $conv->country ?? '',
            'country_code'      => $conv->country_code ?? '',
            'country_flag'      => !empty($conv->country_code) ? self::flag_emoji($conv->country_code) : '',
            'user_agent'        => $conv->user_agent,
            'message_count'     => $conv->message_count,
            'created_at'        => $conv->created_at,
            'updated_at'        => $conv->updated_at,
            'messages'          => $messages,
            'lead_name'         => $conv->lead_name ?? '',
            'lead_email'        => $conv->lead_email ?? '',
            'lead_phone'        => $conv->lead_phone ?? '',
            'lead_company'      => $conv->lead_company ?? '',
            'tokens_used'       => (int) ($conv->tokens_used ?? 0),
            'agent_id'          => $agent_id_val,
            'agent_name'        => $agent_name,
            'meeting_scheduled' => (int) ($conv->meeting_scheduled ?? 0),
            'human_requested'   => (int) ($conv->human_requested ?? 0),
            'handoff_active'    => (int) ($conv->handoff_active ?? 0),
            'visitor_typing'    => class_exists('GrowthAI_Live_Chat') ? GrowthAI_Live_Chat::is_typing((string) $conv->session_id, 'visitor') : false,
        ]);
    }

    public function ajax_delete_conversation(): void {
        check_ajax_referer('growthai_conversations_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => esc_html__('Sem permissoes.', 'global-ai-chat')], 403);
        }

        $id = isset($_POST['id']) ? intval($_POST['id']) : 0;

        if (self::delete($id)) {
            wp_send_json_success(['message' => esc_html__('Conversa eliminada.', 'global-ai-chat')]);
        } else {
            wp_send_json_error(['message' => esc_html__('Erro ao eliminar.', 'global-ai-chat')]);
        }
    }
}
