<?php
/**
 * Global AI Chat — Uninstall handler.
 *
 * Runs when the admin clicks "Delete" on the plugin row (not on
 * deactivation). We honour the admin's choice: if the "Eliminar dados ao
 * desinstalar" toggle under Settings → Geral was left off (default),
 * ALL plugin data stays in the database so a future reinstall picks up
 * where the user left off. Only the toggle itself is cleaned up in that
 * case — everything else is the user's to keep.
 *
 * When the admin does opt in, we wipe:
 *   - Every wp_options row with the growthai_* prefix
 *   - Every transient (persistent + timeout) with _transient_growthai_*
 *   - The DB tables (wp_growthai_conversations, wp_growthai_agents)
 *   - Every scheduled cron hook with the growthai_ prefix
 *
 * Wrapped in an IIFE so all locals stay function-scoped — wp.org PCP
 * flags any unprefixed top-level variable in plugin files.
 *
 * @package Global_AI_Chat
 * @copyright 2026 Global AI
 * @license GPL-2.0-or-later
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

(function () {
    $growthai_delete_everything = (bool) get_option('growthai_delete_on_uninstall', 0);

    // Always remove the toggle itself so it doesn't linger forever.
    delete_option('growthai_delete_on_uninstall');

    if (!$growthai_delete_everything) {
        return;
    }

    global $wpdb;

    // Drop the plugin's own tables (identified by const TABLE in each model).
    $growthai_tables = [
        $wpdb->prefix . 'growthai_conversations',
        $wpdb->prefix . 'growthai_agents',
    ];
    foreach ($growthai_tables as $growthai_table) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $wpdb->query("DROP TABLE IF EXISTS `{$growthai_table}`");
    }

    // Wipe DB version markers used to trigger schema migrations.
    delete_option('growthai_conversations_db_version');
    delete_option('growthai_agents_db_version');

    // Dynamic sweep: every growthai_* option row. Covers customer-added
    // settings and anything the Pro addon might have persisted if it was
    // ever installed alongside.
    $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
            $wpdb->esc_like('growthai_') . '%'
        )
    );

    // Transients live under _transient_<name> and _transient_timeout_<name>;
    // catch both.
    $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
            $wpdb->esc_like('_transient_growthai_') . '%',
            $wpdb->esc_like('_transient_timeout_growthai_') . '%',
            $wpdb->esc_like('_transient_grwh_') . '%',
            $wpdb->esc_like('_transient_timeout_grwh_') . '%'
        )
    );

    // Post meta stamped by the content-sync detection (_growthai_outdated,
    // _growthai_a<N>_synced_at etc). Meta keys are prefixed by underscore.
    $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->prepare(
            "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s",
            $wpdb->esc_like('_growthai_') . '%'
        )
    );

    // Scheduled cron hooks the plugin registers.
    $growthai_cron_hooks = [
        'growthai_verify_license_cron',
        'growthai_heartbeat_cron',
        'growthai_content_sync_cron',
    ];
    foreach ($growthai_cron_hooks as $growthai_hook) {
        wp_clear_scheduled_hook($growthai_hook);
    }

    wp_cache_flush();
})();
