<?php
/**
 * Generate branded repository logos and illustrative product screenshots from analyzed source.
 *
 * @package UA_Project_Manager
 */
if (!defined('ABSPATH')) { exit; }

final class UAPM_AI_Graphics {
    const IMAGE_MODEL = 'gpt-image-1';

    public static function generate($project, $snapshot) {
        // Several image generations are performed sequentially; allow a longer worker budget.
        @set_time_limit(600);
        if (!$project) {
            return new WP_Error('uapm_graphics_project', 'Проєкт не знайдено для генерації графіки.');
        }
        $api_key = class_exists('UAPM_Settings') ? UAPM_Settings::get_openai_key() : '';
        if (is_wp_error($api_key) || trim((string) $api_key) === '') {
            return new WP_Error('uapm_graphics_openai_key', 'Не налаштований OpenAI API key для генерації графіки.');
        }
        $repository = trim((string) ($project->github_repository ?? ''));
        if (class_exists('UAPM_GitHub')) {
            $repository = UAPM_GitHub::normalize_repository($repository);
            if (is_wp_error($repository)) return $repository;
        } else {
            $repository = preg_replace('#^https?://github\\.com/#i', '', $repository);
            $repository = trim(preg_replace('/\\.git$/i', '', $repository), '/');
        }
        if (!preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repository)) {
            return new WP_Error('uapm_graphics_repo', 'Не вдалося визначити GitHub-репозиторій для графіки.');
        }
        $settings = class_exists('UAPM_GitHub') ? UAPM_GitHub::get_settings() : array();
        $all_settings = class_exists('UAPM_Settings') ? UAPM_Settings::get_all() : array();
        $token = !empty($settings['token']) ? trim((string) $settings['token']) : (!empty($all_settings['github_token']) ? trim((string) $all_settings['github_token']) : '');
        if ($token === '') {
            return new WP_Error('uapm_graphics_github_token', 'Для збереження графіки потрібен GitHub token із правом Contents: Read and write.');
        }
        $branch = !empty($project->github_branch) ? sanitize_text_field($project->github_branch) : 'main';
        $name = sanitize_text_field($project->name);
        $project_type = sanitize_key($project->project_type ?? 'other');
        $platforms = array(
            'wordpress' => 'WordPress plugin',
            'joomla' => 'Joomla extension',
            'android' => 'Android application',
            'windows' => 'Windows desktop application',
            'web' => 'web application',
            'other' => 'software product',
        );
        $platform = $platforms[$project_type] ?? 'software product';
        $source = isset($snapshot['source']) ? substr((string) $snapshot['source'], 0, 10000) : '';
        $context = "Product: {$name}. Platform: {$platform}. Description: " . sanitize_textarea_field((string) ($project->description ?? '')) . "\nVerified source-code context:\n" . $source;
        $assets = array();
        // Preserve existing human-made branding; only create a logo when the repository has none.
        $has_logo = false;
        foreach (array('assets/icon-256x256.png', 'assets/icon-128x128.png', 'assets/icon.png', 'assets/logo.png', 'logo.png', 'icon.png') as $logo_path) {
            $exists = self::github_exists($repository, $branch, $logo_path, $token);
            if (is_wp_error($exists)) return $exists;
            if ($exists) { $has_logo = true; break; }
        }
        if (!$has_logo) {
        $icon_prompt = "Create a premium, instantly recognizable software product icon for '{$name}', a {$platform}. {$context} Visual direction: clean contemporary vector-like 3D-free graphic, bold simple central symbol, excellent contrast, polished professional software identity, balanced composition, no words, no letters, no watermark, square 1:1.";
        $icon = self::request_image($api_key, $icon_prompt, '1024x1024');
        if (is_wp_error($icon)) return $icon;
        $icon_256 = self::resize_png($icon, 256, 256, true);
        $icon_128 = self::resize_png($icon, 128, 128, true);
        foreach (array('assets/icon-256x256.png' => $icon_256, 'assets/icon-128x128.png' => $icon_128) as $path => $bytes) {
            $saved = self::github_put($repository, $branch, $path, $bytes, $token);
            if (is_wp_error($saved)) return $saved;
            $assets[] = $path;
        }
        }
        $features = array();
        foreach (array('free_benefits', 'pro_benefits') as $key) {
            $value = (string) UAPM_Projects::get_meta($project->id, $key, '');
            if ($value !== '') $features[] = $value;
        }
        $feature_context = implode("\n", $features);
        $scenes = array(
            "Головний екран {$platform} із центральним робочим процесом продукту",
            "Основний користувацький екран або результат роботи {$platform}",
            "Налаштування продукту та одна з його ключових функцій",
        );
        foreach ($scenes as $index => $scene) {
            $number = $index + 1;
            $path = 'assets/screenshot-' . $number . '.png';
            $already_exists = self::github_exists($repository, $branch, $path, $token);
            if (is_wp_error($already_exists)) return $already_exists;
            if ($already_exists) { $assets[] = $path; continue; }
            $prompt = "Create a polished, realistic product-interface illustration for a {$platform} showcase, landscape 16:9. Product: '{$name}'. Scene: {$scene}. Confirmed product context: {$context}. Feature notes: {$feature_context}. Show a plausible, clean interface appropriate to the named platform that visually communicates only workflows supported by the source context. Use restrained readable UI labels, realistic spacing, crisp controls and meaningful sample content. This is an illustrative interface mockup, not a claim to be a pixel-exact screenshot. No fake brand logos, no watermark, no promotional poster layout.";
            $image = self::request_image($api_key, $prompt, '1536x1024');
            if (is_wp_error($image)) return $image;
            $shot = self::resize_png($image, 1280, 720, false);
            $saved = self::github_put($repository, $branch, $path, $shot, $token);
            if (is_wp_error($saved)) return $saved;
            $assets[] = $path;
        }
        delete_transient('uapm_project_logo_' . md5(strtolower($repository . ':' . $branch)));
        delete_transient('uapm_project_shots_' . md5(strtolower($repository . ':' . $branch)));
        UAPM_Projects::save_meta($project->id, 'ai_graphics_status', 'generated_review_required');
        UAPM_Projects::save_meta($project->id, 'ai_graphics_generated_at', current_time('mysql'));
        UAPM_Projects::save_meta($project->id, 'ai_graphics_files', $assets);
        return array('status' => 'generated_review_required', 'assets' => $assets);
    }

    private static function request_image($api_key, $prompt, $size) {
        $response = wp_remote_post('https://api.openai.com/v1/images/generations', array(
            'timeout' => 120,
            'redirection' => 1,
            'headers' => array('Authorization' => 'Bearer ' . trim((string) $api_key), 'Content-Type' => 'application/json'),
            'body' => wp_json_encode(array('model' => self::IMAGE_MODEL, 'prompt' => $prompt, 'size' => $size, 'quality' => 'medium', 'output_format' => 'png', 'n' => 1)),
        ));
        if (is_wp_error($response)) return new WP_Error('uapm_graphics_request', $response->get_error_message());
        $status = (int) wp_remote_retrieve_response_code($response);
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if ($status < 200 || $status >= 300 || empty($data['data'][0]['b64_json'])) {
            $message = sanitize_text_field($data['error']['message'] ?? ('OpenAI Images API HTTP ' . $status));
            return new WP_Error('uapm_graphics_api', $message);
        }
        $bytes = base64_decode((string) $data['data'][0]['b64_json'], true);
        return ($bytes !== false && strlen($bytes) > 1000) ? $bytes : new WP_Error('uapm_graphics_image', 'OpenAI повернув некоректний файл зображення.');
    }

    private static function resize_png($bytes, $width, $height, $crop) {
        $tmp = wp_tempnam('uapm-ai-graphics.png');
        if (!$tmp || file_put_contents($tmp, $bytes) === false) return $bytes;
        $editor = wp_get_image_editor($tmp);
        if (is_wp_error($editor)) { @unlink($tmp); return $bytes; }
        if ($crop) $editor->resize($width, $height, true);
        else {
            $size = $editor->get_size();
            if (!empty($size['width']) && !empty($size['height']) && ($size['width'] / $size['height']) > ($width / $height)) {
                $crop_width = (int) round($size['height'] * $width / $height);
                $editor->crop((int) (($size['width'] - $crop_width) / 2), 0, $crop_width, (int) $size['height'], $width, $height);
            } else {
                $editor->resize($width, $height, true);
            }
        }
        $saved = $editor->save($tmp, 'image/png');
        $result = (!is_wp_error($saved) && is_readable($tmp)) ? file_get_contents($tmp) : $bytes;
        @unlink($tmp);
        return is_string($result) && strlen($result) > 1000 ? $result : $bytes;
    }

    private static function github_exists($repository, $branch, $path, $token) {
        $api = 'https://api.github.com/repos/' . $repository . '/contents/' . implode('/', array_map('rawurlencode', explode('/', $path)));
        $response = wp_remote_get($api . '?ref=' . rawurlencode($branch), array(
            'timeout' => 15,
            'headers' => array('Accept' => 'application/vnd.github+json', 'Authorization' => 'Bearer ' . $token, 'User-Agent' => 'UA-Project-Manager-AI-Graphics', 'X-GitHub-Api-Version' => '2022-11-28'),
        ));
        if (is_wp_error($response)) return new WP_Error('uapm_graphics_github', $response->get_error_message());
        $status = (int) wp_remote_retrieve_response_code($response);
        if ($status === 200) return true;
        if ($status === 404) return false;
        return new WP_Error('uapm_graphics_github', 'GitHub не дозволив перевірити ' . $path . ' (HTTP ' . $status . ').');
    }

    private static function github_put($repository, $branch, $path, $bytes, $token) {
        $api = 'https://api.github.com/repos/' . $repository . '/contents/' . implode('/', array_map('rawurlencode', explode('/', $path)));
        $headers = array('Accept' => 'application/vnd.github+json', 'Authorization' => 'Bearer ' . $token, 'User-Agent' => 'UA-Project-Manager-AI-Graphics', 'X-GitHub-Api-Version' => '2022-11-28');
        $existing = wp_remote_get($api . '?ref=' . rawurlencode($branch), array('timeout' => 20, 'headers' => $headers));
        if (is_wp_error($existing)) return new WP_Error('uapm_graphics_github', $existing->get_error_message());
        $existing_status = (int) wp_remote_retrieve_response_code($existing);
        $sha = '';
        if ($existing_status === 200) {
            $current = json_decode(wp_remote_retrieve_body($existing), true);
            $sha = sanitize_text_field($current['sha'] ?? '');
        } elseif ($existing_status !== 404) {
            return new WP_Error('uapm_graphics_github', 'GitHub не дозволив прочитати ' . $path . ' (HTTP ' . $existing_status . '). Перевірте Contents: Read and write.');
        }
        $body = array('message' => 'Add/update AI-generated WordPress.org assets: ' . $path, 'content' => base64_encode($bytes), 'branch' => $branch);
        if ($sha !== '') $body['sha'] = $sha;
        $saved = wp_remote_request($api, array('method' => 'PUT', 'timeout' => 45, 'headers' => $headers, 'body' => wp_json_encode($body)));
        if (is_wp_error($saved)) return new WP_Error('uapm_graphics_github', $saved->get_error_message());
        $code = (int) wp_remote_retrieve_response_code($saved);
        if ($code < 200 || $code >= 300) {
            $payload = json_decode(wp_remote_retrieve_body($saved), true);
            return new WP_Error('uapm_graphics_github', 'Не вдалося записати ' . $path . ' у GitHub (HTTP ' . $code . '): ' . sanitize_text_field($payload['message'] ?? 'перевірте права токена'));
        }
        return true;
    }
}
