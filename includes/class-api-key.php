<?php
/**
 * Global AI Chat — OpenAI API Key management (Free).
 *
 * Free stores the customer's OpenAI key locally in wp_options,
 * encrypted with GrowthAI_Encryption. The plaintext only lives in
 * memory for the duration of a chat request.
 *
 * The Pro addon hooks `global_ai_chat_pre_save_openai_key` to ALSO
 * push the key to the SaaS (so the SaaS proxy can consume it when
 * the customer has opted into platform tokens). When Pro is active
 * the addon's hook returns non-null with success; this class still
 * encrypts locally so deactivating Pro doesn't leave the site
 * without a key.
 *
 * @package Global_AI_Chat
 * @copyright 2026 Global AI
 * @license GPL-2.0-or-later
 */

if (!defined('ABSPATH')) {
    exit;
}

class GrowthAI_Api_Key {

    /**
     * Masked display fingerprint ("sk-pr…abcd"). Shown in the admin UI so
     * the admin can confirm a key is saved without handling plaintext.
     * Option name kept as-is so upgrades from prior versions don't lose
     * the fingerprint — older versions stored just the tail ("…abcd").
     */
    const OPTION_FINGERPRINT = 'growthai_api_key';

    /**
     * Encrypted plaintext (base64(IV::ciphertext)). Present only when
     * Free has stored the key locally.
     */
    const OPTION_CIPHERTEXT = 'growthai_api_key_ciphertext';

    public static function has_any(): bool {
        if (get_option(self::OPTION_FINGERPRINT, '') !== '') {
            return true;
        }
        return (bool) apply_filters('global_ai_chat_has_openai_key', false);
    }

    public static function fingerprint(): string {
        return (string) get_option(self::OPTION_FINGERPRINT, '');
    }

    /**
     * Split the stored fingerprint into ['head' => string, 'tail' => string].
     * Handles both the new format ("sk-pr…1234") and the legacy "…1234"
     * format saved by versions before 3.4.0 — in legacy mode head is
     * empty and the UI falls back to a generic placeholder.
     */
    public static function fingerprint_parts(): array {
        $fp = self::fingerprint();
        if ($fp === '') return ['head' => '', 'tail' => ''];
        $pos = strpos($fp, '…');
        if ($pos === false) {
            return ['head' => '', 'tail' => substr($fp, -4)];
        }
        $head = substr($fp, 0, $pos);
        $tail = substr($fp, $pos + strlen('…'));
        return ['head' => $head, 'tail' => $tail];
    }

    /**
     * Render-ready masked key for UI fields, e.g. "sk-pr••••••••1234".
     * Returns '' when no key is stored.
     */
    public static function masked_display(): string {
        $parts = self::fingerprint_parts();
        if ($parts['tail'] === '' && $parts['head'] === '') return '';
        $head = $parts['head'] !== '' ? $parts['head'] : 'sk-';
        return $head . str_repeat('•', 12) . $parts['tail'];
    }

    /**
     * Decrypt and return the plaintext key. Called on the chat hot path
     * via GrowthAI_Extensions::openai_key(). Returns '' when no key is
     * stored.
     */
    public static function get_plaintext(): string {
        $cipher = get_option(self::OPTION_CIPHERTEXT, '');
        if ($cipher === '') return '';
        return GrowthAI_Encryption::decrypt($cipher);
    }

    /**
     * Persist an OpenAI key. Pro can hook `global_ai_chat_pre_save_openai_key`
     * to also push to SaaS — when Pro returns success, Free still encrypts
     * locally as a fallback in case Pro is deactivated later.
     *
     * @return array{success: bool, message?: string}
     */
    public static function save(string $plain_key): array {
        $plain_key = trim($plain_key);
        if ($plain_key === '') {
            return self::remove();
        }
        if (strlen($plain_key) < 20) {
            return ['success' => false, 'message' => __('Chave OpenAI invalida.', 'global-ai-chat')];
        }

        // Local save is the source of truth — always do it first so a
        // SaaS push failure (Pro addon) cannot block Free.
        // Fingerprint shape: "{head5}…{tail4}" — e.g. "sk-pr…1234".
        // Lets the admin UI show start + end without exposing the rest.
        $head = substr($plain_key, 0, 5);
        $tail = substr($plain_key, -4);
        $fp = $head . '…' . $tail;
        $cipher = GrowthAI_Encryption::encrypt($plain_key);
        update_option(self::OPTION_CIPHERTEXT, $cipher);
        update_option(self::OPTION_FINGERPRINT, $fp);

        // Best-effort SaaS push (Pro addon). On failure we still report
        // success for the local save; Pro is responsible for surfacing
        // its own retry / re-sync UX if the proxy push didn't go through.
        apply_filters('global_ai_chat_pre_save_openai_key', null, $plain_key);

        return ['success' => true, 'fingerprint' => $fp];
    }

    /**
     * Remove the key locally and let Pro clear it from SaaS.
     */
    public static function remove(): array {
        do_action('global_ai_chat_remove_openai_key');
        delete_option(self::OPTION_FINGERPRINT);
        delete_option(self::OPTION_CIPHERTEXT);
        return ['success' => true];
    }
}
