<?php
/**
 * GrowthAI Chat — Encryption
 *
 * @package GrowthAI_Chat
 * @copyright 2026 Global AI
 * @license GPL-2.0-or-later
 */

if (!defined('ABSPATH')) {
    exit;
}

class GrowthAI_Encryption {

    private static function get_key(): string {
        if (defined('GROWTHAI_ENCRYPTION_KEY')) {
            return GROWTHAI_ENCRYPTION_KEY;
        }
        return wp_salt('auth');
    }

    public static function encrypt(string $value): string {
        $key = self::get_key();
        $iv = openssl_random_pseudo_bytes(16);
        $encrypted = openssl_encrypt($value, 'aes-256-cbc', $key, 0, $iv);
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- base64 wraps the IV+ciphertext envelope for safe wp_options storage; not used for obfuscation.
        return base64_encode($iv . '::' . $encrypted);
    }

    public static function decrypt(string $value): string {
        $key = self::get_key();
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decoding the IV+ciphertext envelope created by encrypt() above.
        $decoded = base64_decode($value);
        $parts = explode('::', $decoded, 2);
        if (count($parts) !== 2) {
            return '';
        }
        [$iv, $encrypted] = $parts;
        $decrypted = openssl_decrypt($encrypted, 'aes-256-cbc', $key, 0, $iv);
        return $decrypted !== false ? $decrypted : '';
    }
}
