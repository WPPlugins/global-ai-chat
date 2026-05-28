<?php
/**
 * Extension-point API for Global AI Chat.
 *
 * Centralises the filters/actions that third-party add-ons can hook
 * into to alter or extend the plugin's behaviour. Free callers should
 * use these helpers instead of raw apply_filters() so the contract is
 * documented in one place.
 *
 * @package Global_AI_Chat
 * @since 3.4.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class GrowthAI_Extensions {

    /**
     * Is a given capability enabled for this site right now? Defaults
     * to true for capabilities that are fully implemented locally and
     * false for capabilities Free does not ship. Add-ons can override
     * any answer via the filter.
     */
    public static function feature_enabled(string $feature): bool {
        $local_features = [
            'shortcode',
            'lead_collection',
            'auto_language',
            'push_notifications',
        ];
        $default = in_array($feature, $local_features, true);
        return (bool) apply_filters('global_ai_chat_feature_enabled', $default, $feature);
    }

    /**
     * Per-agent training-document cap. Free ships with a single document
     * to keep the KB tab simple out of the box. Add-ons can raise the
     * cap via the filter.
     */
    public static function max_training_docs(): int {
        $default = 1;
        $value = apply_filters('global_ai_chat_max_training_docs', $default);
        return is_int($value) && $value > 0 ? $value : $default;
    }

    /**
     * Resolve the active vector-store implementation. Free ships
     * `GrowthAI_Vector_Store_Free`, which calls api.openai.com directly
     * with the customer's own API key. Add-ons can register a different
     * implementation under the class name `GrowthAI_Vector_Store`.
     *
     * @return GrowthAI_Vector_Store_Free|object|null
     */
    public static function vector_store() {
        if (class_exists('GrowthAI_Vector_Store')) {
            return new GrowthAI_Vector_Store();
        }
        if (class_exists('GrowthAI_Vector_Store_Free')) {
            return new GrowthAI_Vector_Store_Free();
        }
        return null;
    }

    /**
     * Max number of active agents this install allows.
     */
    public static function max_agents(): int {
        $default = PHP_INT_MAX;
        $value = apply_filters('global_ai_chat_max_agents', $default);
        return is_int($value) && $value > 0 ? $value : $default;
    }

    /**
     * The OpenAI API key to use for chat calls. By default the
     * customer-supplied key stored locally; the filter lets add-ons
     * swap it for a different source if they need to.
     */
    public static function openai_key(): string {
        $local = class_exists('GrowthAI_Api_Key') ? GrowthAI_Api_Key::get_plaintext() : '';
        return (string) apply_filters('global_ai_chat_openai_key', $local);
    }

    /**
     * Max number of characters allowed in an agent's custom prompt.
     * 0 (the default) means no cap.
     */
    public static function prompt_char_limit(): int {
        return (int) apply_filters('global_ai_chat_prompt_char_limit', 0);
    }

    /**
     * Optional allow-list filtering the model catalog. Returning a
     * non-empty array restricts the agent settings dropdown to those
     * model IDs; the default empty list keeps every catalog entry.
     *
     * @return string[]
     */
    public static function allowed_models(): array {
        $value = apply_filters('global_ai_chat_allowed_models', []);
        return is_array($value) ? array_values(array_map('strval', $value)) : [];
    }

    /**
     * Model catalog used by the agent settings dropdown. Schema:
     *   ['model_key' => string, 'label' => string,
     *    'multiplier' => float, 'is_base' => bool]
     *
     * @return array<int,array{model_key:string,label:string,multiplier:float,is_base:bool}>
     */
    public static function model_catalog(): array {
        $default = [
            ['model_key' => 'gpt-4o-mini', 'label' => 'GPT-4o Mini', 'multiplier' => 1.0, 'is_base' => true],
        ];
        $value = apply_filters('global_ai_chat_model_catalog', $default);
        return is_array($value) ? $value : $default;
    }

    /**
     * Allowed agent type presets. Add-ons can extend the list via the
     * filter and provide matching base prompts via
     * `global_ai_chat_base_prompt`.
     *
     * @return string[]
     */
    public static function allowed_agent_types(): array {
        $default = ['support'];
        $value = apply_filters('global_ai_chat_allowed_agent_types', $default);
        return is_array($value) ? array_values(array_filter(array_map('strval', $value))) : $default;
    }
}
