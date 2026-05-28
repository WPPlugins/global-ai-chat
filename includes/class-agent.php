<?php
/**
 * Global AI Chat — Single-agent helper.
 *
 * Free ships a single agent. The configuration lives in `wp_options`
 * under `growthai_agent`. There is no `growthai_agents` table created
 * or managed by Free; the multi-agent system is layered on top by the
 * Pro addon which owns its own table and hooks the filters defined
 * below to redirect get/update calls to specific rows.
 *
 * The legacy method names (`get_by_id`, `get_by_slug`, `get_all`, etc.)
 * are kept so existing callers in Free's builders and Pro's classes
 * continue to work; when Pro is not loaded they all resolve to the
 * single agent regardless of the argument.
 *
 * @package GrowthAI_Chat
 * @copyright 2026 Global AI
 * @license GPL-2.0-or-later
 */

if (!defined('ABSPATH')) {
    exit;
}

class GrowthAI_Agent {

    const OPTION = 'growthai_agent';

    /**
     * Get the single agent config (merged with defaults).
     */
    public static function get(): array {
        $stored = get_option(self::OPTION, []);
        if (!is_array($stored) || empty($stored)) {
            $stored = [];
        }
        return array_merge(self::default_config(), $stored);
    }

    /**
     * Update the single agent config.
     */
    public static function update_single(array $data): bool {
        $merged = array_merge(self::get(), $data);
        return (bool) update_option(self::OPTION, $merged);
    }

    /**
     * Make sure the wp_options entry exists; called on activation.
     */
    public static function ensure_default(): void {
        if (get_option(self::OPTION, null) === null) {
            update_option(self::OPTION, self::default_config());
        }
    }

    // ------------------------------------------------------------------
    // Compat lookup methods.
    //
    // These keep the legacy API surface so Pro and the page-builder
    // integrations don't have to know whether multi-agent is available.
    // Pro hooks the filters to return a specific row from its own
    // table; with no listener the single Free agent is returned.
    // ------------------------------------------------------------------

    public static function get_by_id(int $id) {
        $pro = apply_filters('global_ai_chat_resolve_agent_by_id', null, $id);
        if (is_object($pro)) return $pro;
        return self::as_object(self::get());
    }

    public static function get_by_slug(string $slug) {
        $pro = apply_filters('global_ai_chat_resolve_agent_by_slug', null, $slug);
        if (is_object($pro)) return $pro;
        return self::as_object(self::get());
    }

    public static function get_default() {
        return self::as_object(self::get());
    }

    public static function get_all(array $args = []): array {
        $pro = apply_filters('global_ai_chat_resolve_all_agents', null, $args);
        if (is_array($pro)) return $pro;
        return [self::as_object(self::get())];
    }

    public static function get_active(): array {
        return self::get_all(['status' => 'active']);
    }

    /**
     * Update an agent. Pro intercepts to write to its multi-agent table;
     * Free always writes to the single wp_options entry.
     *
     * @param int   $id   Ignored by Free; consumed by the Pro filter.
     * @param array $data Field => value map.
     */
    public static function update(int $id, array $data): bool {
        $intercepted = apply_filters('global_ai_chat_pre_update_agent', null, $id, $data);
        if ($intercepted !== null) return (bool) $intercepted;
        return self::update_single($data);
    }

    /**
     * Get the agent config as an array. Decodes JSON columns.
     *
     * @param int $id Ignored by Free; consumed by the Pro filter.
     */
    public static function get_config(int $id = 0): array {
        $agent = $id > 0 ? self::get_by_id($id) : self::get_default();
        return self::row_to_config($agent);
    }

    /**
     * Convert an agent object (DB row or Free's wp_options shape) to a
     * config array with JSON columns decoded.
     */
    public static function row_to_config($agent): array {
        if (!is_object($agent)) return self::default_config();
        $config = (array) $agent;

        foreach (['documents', 'gcal_tokens', 'gcal_required_fields', 'lead_fields', 'email_triggers', 'webhook_triggers', 'push_triggers'] as $key) {
            if (isset($config[$key]) && is_string($config[$key])) {
                $decoded = json_decode($config[$key], true);
                $config[$key] = is_array($decoded) ? $decoded : [];
            } elseif (!isset($config[$key]) || !is_array($config[$key])) {
                $config[$key] = [];
            }
        }

        if (!empty($config['gcal_client_secret']) && is_string($config['gcal_client_secret']) && class_exists('GrowthAI_Encryption')) {
            $decrypted = GrowthAI_Encryption::decrypt($config['gcal_client_secret']);
            if ($decrypted) {
                $config['gcal_client_secret'] = $decrypted;
            }
        }

        return array_merge(self::default_config(), $config);
    }

    /**
     * Migrate the first row of the legacy `growthai_agents` table (kept
     * from earlier installs) into `wp_options['growthai_agent']`. Safe
     * to call repeatedly — the sentinel option prevents re-runs.
     *
     * The table itself is left in place so the Pro addon — when
     * installed later — can adopt it and add the multi-agent rows.
     */
    public static function migrate_legacy_table_to_option(): void {
        if (get_option('growthai_agent_migrated_to_option', false)) return;
        global $wpdb;

        // Table name is `{$wpdb->prefix}growthai_agents` — a hardcoded
        // suffix on the trusted $wpdb->prefix property. $wpdb does not
        // accept table identifiers as %s placeholders, so the name is
        // interpolated directly from the property. No user input touches
        // the query string.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
        $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->prefix . 'growthai_agents'));

        if ($exists === $wpdb->prefix . 'growthai_agents') {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
            $row = $wpdb->get_row("SELECT * FROM {$wpdb->prefix}growthai_agents ORDER BY id ASC LIMIT 1", ARRAY_A);
            if (is_array($row) && !empty($row)) {
                update_option(self::OPTION, array_merge(self::default_config(), $row));
            }
        }
        update_option('growthai_agent_migrated_to_option', true);
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    private static function as_object(array $cfg) {
        return (object) array_merge(self::default_config(), $cfg);
    }

    private static function default_config(): array {
        return [
            'id'                    => 1,
            'slug'                  => 'default',
            'name'                  => __('Agente Principal', 'global-ai-chat'),
            'type'                  => 'support',
            'model'                 => 'gpt-4o-mini',
            'custom_prompt'         => '',
            'vector_store_id'       => '',
            'documents'             => [],
            'gcal_enabled'          => 0,
            'gcal_client_id'        => '',
            'gcal_client_secret'    => '',
            'gcal_calendar_id'      => 'primary',
            'gcal_duration'         => 30,
            'gcal_tokens'           => [],
            'gcal_required_fields'  => [],
            'lead_fields'           => [
                ['key' => 'name',    'label' => 'Nome',    'enabled' => true, 'builtin' => true],
                ['key' => 'email',   'label' => 'Email',   'enabled' => true, 'builtin' => true],
            ],
            'email_triggers'        => [],
            'webhook_triggers'      => [],
            'push_triggers'         => [],
            'lead_enabled'          => 1,
            'summary_enabled'       => 0,
            'summary_email'         => '',
            'webhook_enabled'       => 0,
            'webhook_url'           => '',
            'webhook_secret'        => '',
            'auto_sync_page'        => 0,
            'auto_sync_post'        => 0,
            'auto_sync_product'     => 0,
            'auto_update_indexed'   => 0,
            'chat_enabled'          => 1,
            'appearance_mode'       => 'global',
            'chat_title'            => '',
            'chat_color'            => '',
            'welcome_title'         => '',
            'welcome_message'       => '',
            'icon_type'             => 'preset',
            'icon_preset'           => 'chat-bubble',
            'icon_custom'           => '',
            'icon_horizontal'       => 'right',
            'icon_vertical'         => 'bottom',
            'button_color'          => '#4f46e5',
            'display_mode'          => 'widget',
            'status'                => 'active',
            'sort_order'            => 0,
        ];
    }
}
