<?php
/**
 * Plugin Name: Global AI Chat
 * Description: Chat com IA para o seu site WordPress. Configure o agente, modelo, aparência e base de conhecimento.
 * Version: 3.6.17
 * Author: Global AI
 * Author URI: https://globalai.software/
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 * Text Domain: global-ai-chat
 * Domain Path: /languages
 * Requires PHP: 7.4
 *
 * Copyright (C) 2026 Global AI
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, write to the Free Software
 * Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301, USA.
 */

if (!defined('ABSPATH')) {
    exit;
}

define('GROWTHAI_CHAT_VERSION', '3.6.17');
define('GROWTHAI_CHAT_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('GROWTHAI_CHAT_PLUGIN_URL', plugin_dir_url(__FILE__));
define('GROWTHAI_CHAT_BASENAME', plugin_basename(__FILE__));

// Translations. Source strings are Portuguese; the bundled catalog ships
// en_US, pt_PT and es_ES. We map the site locale → the closest shipped
// catalog and default everything else to English (Portuguese site → PT,
// Spanish site → ES, anything else → English), then load the bundled files
// explicitly so the behaviour doesn't depend on translate.wordpress.org.
add_filter('plugin_locale', function ($locale, $domain) {
    if ($domain !== 'global-ai-chat') {
        return $locale;
    }
    $l = strtolower((string) $locale);
    if (strpos($l, 'pt') === 0) return 'pt_PT';
    if (strpos($l, 'es') === 0) return 'es_ES';
    return 'en_US';
}, 10, 2);

add_action('init', function () {
    load_plugin_textdomain('global-ai-chat', false, dirname(GROWTHAI_CHAT_BASENAME) . '/languages');
});

require_once GROWTHAI_CHAT_PLUGIN_DIR . 'includes/class-encryption.php';
require_once GROWTHAI_CHAT_PLUGIN_DIR . 'includes/class-api-key.php';
require_once GROWTHAI_CHAT_PLUGIN_DIR . 'includes/class-extensions.php';
require_once GROWTHAI_CHAT_PLUGIN_DIR . 'includes/class-vector-store.php';
require_once GROWTHAI_CHAT_PLUGIN_DIR . 'includes/class-agent.php';
require_once GROWTHAI_CHAT_PLUGIN_DIR . 'includes/class-admin-agents.php';
require_once GROWTHAI_CHAT_PLUGIN_DIR . 'includes/class-admin-settings.php';
require_once GROWTHAI_CHAT_PLUGIN_DIR . 'includes/class-api-handler.php';
require_once GROWTHAI_CHAT_PLUGIN_DIR . 'includes/class-frontend.php';
require_once GROWTHAI_CHAT_PLUGIN_DIR . 'includes/class-conversations.php';

// Elementor integration (only if Elementor is active)
if (did_action('elementor/loaded') || class_exists('\\Elementor\\Plugin')) {
    require_once GROWTHAI_CHAT_PLUGIN_DIR . 'includes/class-elementor-widget.php';
    new GrowthAI_Elementor();
} else {
    add_action('elementor/loaded', function () {
        require_once GROWTHAI_CHAT_PLUGIN_DIR . 'includes/class-elementor-widget.php';
        new GrowthAI_Elementor();
    });
}

// Live Chat Handoff
require_once GROWTHAI_CHAT_PLUGIN_DIR . 'includes/class-live-chat.php';
new GrowthAI_Live_Chat();

// Gutenberg block
require_once GROWTHAI_CHAT_PLUGIN_DIR . 'includes/class-gutenberg-block.php';
new GrowthAI_Gutenberg();

// WPBakery integration (only if WPBakery is active)
if (defined('WPB_VC_VERSION')) {
    require_once GROWTHAI_CHAT_PLUGIN_DIR . 'includes/class-wpbakery-element.php';
    new GrowthAI_WPBakery();
} else {
    add_action('vc_before_init', function () {
        require_once GROWTHAI_CHAT_PLUGIN_DIR . 'includes/class-wpbakery-element.php';
        new GrowthAI_WPBakery();
    });
}

// Beaver Builder integration (only if BB is active)
if (class_exists('FLBuilder')) {
    require_once GROWTHAI_CHAT_PLUGIN_DIR . 'includes/class-beaver-module.php';
    new GrowthAI_Beaver();
} else {
    add_action('init', function () {
        if (class_exists('FLBuilder')) {
            require_once GROWTHAI_CHAT_PLUGIN_DIR . 'includes/class-beaver-module.php';
            new GrowthAI_Beaver();
        }
    }, 5);
}

// Divi integration (only if Divi Builder is active)
if (defined('ET_BUILDER_VERSION')) {
    require_once GROWTHAI_CHAT_PLUGIN_DIR . 'includes/class-divi-module.php';
    new GrowthAI_Divi();
} else {
    add_action('divi_extensions_init', function () {
        if (defined('ET_BUILDER_VERSION')) {
            require_once GROWTHAI_CHAT_PLUGIN_DIR . 'includes/class-divi-module.php';
            new GrowthAI_Divi();
        }
    });
}

// DB tables on activation. Free ships only the conversations table —
// the agent configuration lives in wp_options ('growthai_agent'). The
// Pro addon owns its own `growthai_agents` table for the multi-agent
// system and creates it on its own activation hook.
register_activation_hook(__FILE__, function () {
    GrowthAI_Conversations::create_table();
    GrowthAI_Agent::ensure_default();
    GrowthAI_Agent::migrate_legacy_table_to_option();
});

// Admin boot
if (is_admin()) {
    new GrowthAI_Admin_Settings();
    new GrowthAI_Admin_Agents();
    new GrowthAI_Conversations();

    // Ensure the conversations schema is current (handles upgrades).
    if (get_option('growthai_conversations_db_version') !== GrowthAI_Conversations::DB_VERSION) {
        GrowthAI_Conversations::create_table();
    }

    // Make sure the single-agent wp_option exists and migrate the row
    // from a legacy `growthai_agents` table if upgrading from < 3.6.4.
    GrowthAI_Agent::ensure_default();
    GrowthAI_Agent::migrate_legacy_table_to_option();

    // One-shot purge of obsolete options left behind by the removed
    // optional "Global AI account" registration card. Wrapping it in a
    // db_version sentinel so we only run it once per site.
    if (get_option('growthai_account_purged_v1') !== '1') {
        $growthai_obsolete_options = [
            'growthai_account_registered',
            'growthai_account_email',
            'growthai_account_name',
            'growthai_account_token',
            'growthai_account_license_secret',
        ];
        foreach ($growthai_obsolete_options as $growthai_opt) {
            delete_option($growthai_opt);
        }
        delete_transient('growthai_account_coupons');
        update_option('growthai_account_purged_v1', '1', false);
    }
}

// Signal that Free is fully loaded. The Pro addon boots after this
// fires and registers all of its filters/actions.
do_action('global_ai_chat_loaded');

// REST API handler
new GrowthAI_API_Handler();

// Frontend chat widget
if (!is_admin()) {
    new GrowthAI_Frontend();
}
