<?php
/**
 * Free vector store: direct calls to api.openai.com using the
 * customer's OpenAI key. No SaaS proxy, no licence, no domain
 * verification. Pro replaces this entirely with its own class
 * that proxies through the SaaS for managed-token plans.
 *
 * @package Global_AI_Chat
 * @since 3.6.1
 */

if (!defined('ABSPATH')) {
    exit;
}

class GrowthAI_Vector_Store_Free {

    private $api_base = 'https://api.openai.com/v1';

    private function api_key(): string {
        return GrowthAI_Api_Key::get_plaintext();
    }

    private function auth_headers(): array {
        return [
            'Authorization' => 'Bearer ' . $this->api_key(),
            'OpenAI-Beta'   => 'assistants=v2',
        ];
    }

    private function json_request(string $endpoint, string $method = 'GET', ?array $body = null) {
        $key = $this->api_key();
        if ($key === '') {
            return new WP_Error('no_api_key', __('Configura a tua chave OpenAI em Geral antes de carregar documentos.', 'global-ai-chat'));
        }

        $args = [
            'method'  => $method,
            'headers' => array_merge($this->auth_headers(), [
                'Content-Type' => 'application/json',
            ]),
            'timeout' => 60,
        ];
        if ($body !== null) {
            $args['body'] = wp_json_encode($body);
        }

        $response = wp_remote_request($this->api_base . $endpoint, $args);
        if (is_wp_error($response)) return $response;

        $code = wp_remote_retrieve_response_code($response);
        $data = json_decode(wp_remote_retrieve_body($response), true);

        if ($code >= 400) {
            $msg = isset($data['error']['message']) ? $data['error']['message'] : sprintf('OpenAI API error (HTTP %d)', $code);
            return new WP_Error('openai_error', $msg);
        }
        return is_array($data) ? $data : [];
    }

    public function get_store_id(int $agent_id = 0): string {
        if ($agent_id > 0 && class_exists('GrowthAI_Agent')) {
            $agent = GrowthAI_Agent::get_by_id($agent_id);
            if ($agent) return (string) ($agent->vector_store_id ?: '');
        }
        return (string) get_option('growthai_vector_store_id', '');
    }

    private function set_store_id(string $store_id, int $agent_id): void {
        if ($agent_id > 0 && class_exists('GrowthAI_Agent')) {
            GrowthAI_Agent::update($agent_id, ['vector_store_id' => $store_id]);
            return;
        }
        update_option('growthai_vector_store_id', $store_id);
    }

    public function ensure_vector_store(int $agent_id = 0) {
        $store_id = $this->get_store_id($agent_id);
        if ($store_id !== '') return $store_id;

        $label = '';
        if ($agent_id > 0 && class_exists('GrowthAI_Agent')) {
            $agent = GrowthAI_Agent::get_by_id($agent_id);
            if ($agent) $label = ' [' . $agent->name . ']';
        }

        $result = $this->json_request('/vector_stores', 'POST', [
            'name' => 'Global AI Chat - ' . get_bloginfo('name') . $label,
        ]);
        if (is_wp_error($result)) return $result;

        $store_id = isset($result['id']) ? (string) $result['id'] : '';
        if ($store_id === '') {
            return new WP_Error('vector_store_error', __('Falha ao criar Vector Store na OpenAI.', 'global-ai-chat'));
        }
        $this->set_store_id($store_id, $agent_id);
        return $store_id;
    }

    public function get_documents(int $agent_id = 0): array {
        if ($agent_id > 0 && class_exists('GrowthAI_Agent')) {
            $agent = GrowthAI_Agent::get_by_id($agent_id);
            if ($agent) {
                $docs = $agent->documents;
                if (is_string($docs)) {
                    $decoded = json_decode($docs, true);
                    return is_array($decoded) ? $decoded : [];
                }
                return is_array($docs) ? $docs : [];
            }
        }
        $docs = get_option('growthai_documents', []);
        return is_array($docs) ? $docs : [];
    }

    public function save_documents(array $documents, int $agent_id = 0): void {
        if ($agent_id > 0 && class_exists('GrowthAI_Agent')) {
            GrowthAI_Agent::update($agent_id, ['documents' => wp_json_encode(array_values($documents))]);
            return;
        }
        update_option('growthai_documents', array_values($documents));
    }

    public function upload_document(array $file, int $agent_id = 0) {
        $key = $this->api_key();
        if ($key === '') {
            return new WP_Error('no_api_key', __('Configura a tua chave OpenAI em Geral antes de carregar documentos.', 'global-ai-chat'));
        }

        $boundary  = wp_generate_password(24, false);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading the uploaded tmp file to forward as multipart/form-data to OpenAI; wp_handle_upload would move the file out of tmp before we can stream it.
        $contents  = file_get_contents($file['tmp_name']);
        $body  = '--' . $boundary . "\r\n";
        $body .= 'Content-Disposition: form-data; name="purpose"' . "\r\n\r\n";
        $body .= 'assistants' . "\r\n";
        $body .= '--' . $boundary . "\r\n";
        $body .= 'Content-Disposition: form-data; name="file"; filename="' . $file['name'] . '"' . "\r\n";
        $body .= 'Content-Type: ' . $file['type'] . "\r\n\r\n";
        $body .= $contents . "\r\n";
        $body .= '--' . $boundary . '--' . "\r\n";

        $response = wp_remote_post($this->api_base . '/files', [
            'headers' => array_merge($this->auth_headers(), [
                'Content-Type' => 'multipart/form-data; boundary=' . $boundary,
            ]),
            'body'    => $body,
            'timeout' => 120,
        ]);
        if (is_wp_error($response)) return $response;

        $code = wp_remote_retrieve_response_code($response);
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if ($code >= 400) {
            $msg = isset($data['error']['message']) ? $data['error']['message'] : sprintf('OpenAI upload error (HTTP %d)', $code);
            return new WP_Error('upload_error', $msg);
        }

        $file_id = isset($data['id']) ? (string) $data['id'] : '';
        if ($file_id === '') {
            return new WP_Error('upload_error', __('Falha ao obter ID do ficheiro na OpenAI.', 'global-ai-chat'));
        }

        $store_id = $this->ensure_vector_store($agent_id);
        if (is_wp_error($store_id)) return $store_id;

        $attach = $this->json_request('/vector_stores/' . $store_id . '/files', 'POST', ['file_id' => $file_id]);
        if (is_wp_error($attach)) return $attach;

        $documents = $this->get_documents($agent_id);
        $entry = [
            'file_id'     => $file_id,
            'name'        => sanitize_file_name($file['name']),
            'size'        => intval($file['size']),
            'uploaded_at' => time(),
        ];
        $documents[] = $entry;
        $this->save_documents($documents, $agent_id);

        return $entry;
    }

    public function delete_document(string $file_id, int $agent_id = 0) {
        $store_id = $this->get_store_id($agent_id);
        if ($store_id !== '') {
            $this->json_request('/vector_stores/' . $store_id . '/files/' . $file_id, 'DELETE');
        }
        $this->json_request('/files/' . $file_id, 'DELETE');

        $documents = $this->get_documents($agent_id);
        $documents = array_values(array_filter($documents, function ($d) use ($file_id) {
            return isset($d['file_id']) && $d['file_id'] !== $file_id;
        }));
        $this->save_documents($documents, $agent_id);

        return true;
    }
}
