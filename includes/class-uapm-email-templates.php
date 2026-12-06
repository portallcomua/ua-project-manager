<?php
/**
 * UA Project Manager — Email Templates.
 *
 * @package UA_Project_Manager
 */

if (!defined('ABSPATH')) {
    exit;
}

class UAPM_Email_Templates {

    const OPTION_KEY = 'uapm_email_templates';

    public static function init() {
        add_action('admin_init', array(__CLASS__, 'register_settings'));
    }

    public static function defaults() {
        return array(
            'payment_received' => array(
                'subject' => 'Оплату отримано',
                'body' => "Вітаємо, {name}!\n\nМи отримали ваш платіж у розмірі {amount}.\n\nДякуємо!",
            ),
            'payment_pending' => array(
                'subject' => 'Очікується підтвердження оплати',
                'body' => "Вітаємо, {name}!\n\nВаш платіж на суму {amount} очікує підтвердження адміністратором.",
            ),
            'payment_confirmed' => array(
                'subject' => 'Оплату підтверджено',
                'body' => "Вітаємо, {name}!\n\nВаш платіж на суму {amount} підтверджено.",
            ),
            'payment_rejected' => array(
                'subject' => 'Платіж не підтверджено',
                'body' => "Вітаємо, {name}!\n\nНа жаль, ваш платіж не вдалося підтвердити. Зверніться до адміністратора.",
            ),
            'commission_accrued' => array(
                'subject' => 'Нараховано комісію',
                'body' => "Вітаємо, {name}!\n\nВам нараховано комісію у розмірі {amount} за клієнта {client}.",
            ),
            'new_client' => array(
                'subject' => 'Новий клієнт',
                'body' => "Вітаємо, {name}!\n\nДо вашого кабінету додано нового клієнта: {client}.",
            ),
            'project_updated' => array(
                'subject' => 'Оновлено проєкт',
                'body' => "Вітаємо, {name}!\n\nІнформацію про проєкт {project} оновлено.",
            ),
            'admin_alert' => array(
                'subject' => 'Повідомлення UA Project Manager',
                'body' => "Нове повідомлення системи:\n\n{message}",
            ),
            'plugins_general' => array(
                'name' => 'Каталог плагінів UAServer',
                'subject' => 'Інструменти UAServer для WordPress',
                'body' => '<p><img src="https://raw.githubusercontent.com/portallcomua/Hivepress-Shops/main/marketing-assets/icon.svg" alt="plugin_hivepress_shops" width="64" height="64" style="width:64px;height:64px;margin:4px"><img src="https://raw.githubusercontent.com/portallcomua/UA-Forms/main/marketing-assets/icon.svg" alt="plugin_ua_forms" width="64" height="64" style="width:64px;height:64px;margin:4px"><img src="https://raw.githubusercontent.com/portallcomua/ua-backup/main/marketing-assets/icon.svg" alt="plugin_ua_backup" width="64" height="64" style="width:64px;height:64px;margin:4px"><img src="https://raw.githubusercontent.com/portallcomua/UA-Admin-menu/main/marketing-assets/icon.svg" alt="plugin_ua_admin_menu" width="64" height="64" style="width:64px;height:64px;margin:4px"><img src="https://raw.githubusercontent.com/portallcomua/UA-HP-Nova-Poshta/main/marketing-assets/icon.svg" alt="plugin_nova_poshta" width="64" height="64" style="width:64px;height:64px;margin:4px"><img src="https://raw.githubusercontent.com/portallcomua/ua-backup-pro/main/marketing-assets/icon.svg" alt="plugin_ua_backup_pro" width="64" height="64" style="width:64px;height:64px;margin:4px"><img src="https://raw.githubusercontent.com/portallcomua/ua-backdoor-guard/main/marketing-assets/icon.svg" alt="plugin_backdoor_guard" width="64" height="64" style="width:64px;height:64px;margin:4px"></p><div style="font-family:Arial,sans-serif;line-height:1.6;color:#202124"><h2>Інструменти UAServer для WordPress</h2><p>Вітаємо, {{name}}!</p><p>Перегляньте добірку плагінів UAServer для адміністрування, безпеки, резервного копіювання, автоматизації та роботи з WordPress.</p><p><a href="https://uaserver.pp.ua" target="_blank" rel="noopener">Переглянути всі плагіни UAServer</a></p><p>Деталі та оновлення: <a href="https://github.com/portallcomua">GitHub UAServer</a>.</p></div>',
            ),
            'plugin_hivepress_shops' => array(
                'name' => 'HivePress Shops',
                'subject' => 'HivePress Shops — каталог магазинів для HivePress',
                'body' => '<p><img src="https://raw.githubusercontent.com/portallcomua/Hivepress-Shops/main/marketing-assets/banner.svg" alt="plugin_hivepress_shops" style="display:block;max-width:100%;height:auto"></p><div style="font-family:Arial,sans-serif;line-height:1.6"><h2>HivePress Shops</h2><p>Створіть каталог магазинів на базі HivePress: кабінети продавців, заявки, логотипи, контакти та масове додавання оголошень.</p><p><a href="https://github.com/portallcomua/Hivepress-Shops/releases/latest/download/hivepress-shops.zip">Деталі та завантаження HivePress Shops</a></p><p><a href="https://uaserver.pp.ua">Усі плагіни UAServer</a></p></div>',
            ),
            'plugin_ua_forms' => array(
                'name' => 'UA Forms',
                'subject' => 'UA Forms — форми, калькулятори та багатокрокові заявки',
                'body' => '<p><img src="https://raw.githubusercontent.com/portallcomua/UA-Forms/main/marketing-assets/banner.svg" alt="plugin_ua_forms" style="display:block;max-width:100%;height:auto"></p><div style="font-family:Arial,sans-serif;line-height:1.6"><h2>UA Forms</h2><p>Створюйте форми з полями-калькуляторами, багатокроковими сценаріями та гнучкими налаштуваннями на WordPress.</p><p><a href="https://github.com/portallcomua/UA-Forms/releases/latest/download/ua-forms-pro.zip">Деталі та завантаження UA Forms</a> <a href="https://github.com/portallcomua/UA-Forms/releases/latest/download/ua-forms.zip">Завантажити Free</a></p><p><a href="https://uaserver.pp.ua">Усі плагіни UAServer</a></p></div>',
            ),
            'plugin_ua_backup' => array(
                'name' => 'UA Backup',
                'subject' => 'UA Backup — резервне копіювання та перенесення WordPress',
                'body' => '<p><img src="https://raw.githubusercontent.com/portallcomua/ua-backup/main/marketing-assets/banner.svg" alt="plugin_ua_backup" style="display:block;max-width:100%;height:auto"></p><div style="font-family:Arial,sans-serif;line-height:1.6"><h2>UA Backup</h2><p>Створюйте резервні копії сайту разом із базою даних та відновлюйте WordPress на іншому сервері.</p><p><a href="https://github.com/portallcomua/ua-backup/releases/latest/download/ua-backup-free.zip">Деталі та завантаження UA Backup</a> <a href="https://github.com/portallcomua/ua-backup-pro/releases/latest/download/ua-backup-pro.zip">Завантажити PRO</a></p><p><a href="https://uaserver.pp.ua">Усі плагіни UAServer</a></p></div>',
            ),
            'plugin_ua_admin_menu' => array(
                'name' => 'UA Admin Menu',
                'subject' => 'UA Admin Menu — зручне керування меню WordPress',
                'body' => '<p><img src="https://raw.githubusercontent.com/portallcomua/UA-Admin-menu/main/marketing-assets/banner.svg" alt="plugin_ua_admin_menu" style="display:block;max-width:100%;height:auto"></p><div style="font-family:Arial,sans-serif;line-height:1.6"><h2>UA Admin Menu</h2><p>Налаштовуйте порядок пунктів адміністративного меню WordPress та спрощуйте щоденну роботу в адмінці.</p><p><a href="https://github.com/portallcomua/UA-Admin-menu/releases/latest/download/ua-admin-menu-pro.zip">Деталі та завантаження UA Admin Menu</a> <a href="https://github.com/portallcomua/UA-Admin-menu/releases/latest/download/ua-admin-menu.zip">Завантажити Free</a></p><p><a href="https://uaserver.pp.ua">Усі плагіни UAServer</a></p></div>',
            ),
            'plugin_nova_poshta' => array(
                'name' => 'UA HP Nova Poshta',
                'subject' => 'UA HP Nova Poshta — доставка для HivePress',
                'body' => '<p><img src="https://raw.githubusercontent.com/portallcomua/UA-HP-Nova-Poshta/main/marketing-assets/banner.svg" alt="plugin_nova_poshta" style="display:block;max-width:100%;height:auto"></p><div style="font-family:Arial,sans-serif;line-height:1.6"><h2>UA HP Nova Poshta</h2><p>Інтегруйте оформлення доставки Новою поштою у ваш сайт на HivePress.</p><p><a href="https://github.com/portallcomua/UA-HP-Nova-Poshta/releases/latest/download/ua-hp-nova-poshta.zip">Деталі та завантаження UA HP Nova Poshta</a></p><p><a href="https://uaserver.pp.ua">Усі плагіни UAServer</a></p></div>',
            ),
            'plugin_ua_backup_pro' => array(
                'name' => 'UA Backup PRO',
                'subject' => 'UA Backup PRO — синхронізація змін між сайтами',
                'body' => '<p><img src="https://raw.githubusercontent.com/portallcomua/ua-backup-pro/main/marketing-assets/banner.svg" alt="plugin_ua_backup_pro" style="display:block;max-width:100%;height:auto"></p><div style="font-family:Arial,sans-serif;line-height:1.6"><h2>UA Backup PRO</h2><p>Переносьте зміни з локального WordPress на хостинг за допомогою PRO-можливостей UA Backup.</p><p><a href="https://raw.githubusercontent.com/portallcomua/ua-backup-pro/main/dist/ua-backup-pro.zip">Деталі UA Backup PRO</a></p><p><a href="https://uaserver.pp.ua">Усі плагіни UAServer</a></p></div>',
            ),
            'plugin_backdoor_guard' => array(
                'name' => 'UA Backdoor Guard',
                'subject' => 'UA Backdoor Guard — перевірка безпеки WordPress',
                'body' => '<p><img src="https://raw.githubusercontent.com/portallcomua/ua-backdoor-guard/main/marketing-assets/banner.svg" alt="plugin_backdoor_guard" style="display:block;max-width:100%;height:auto"></p><div style="font-family:Arial,sans-serif;line-height:1.6"><h2>UA Backdoor Guard</h2><p>Перевіряйте файли WordPress, адміністративні облікові записи, cron-завдання та підозрілі ознаки втручання.</p><p><a href="https://github.com/portallcomua/ua-backdoor-guard/releases/latest/download/ua-backdoor-guard.zip">Деталі та завантаження UA Backdoor Guard</a></p><p><a href="https://uaserver.pp.ua">Усі плагіни UAServer</a></p></div>',
            ),
        );
    }

    public static function get_all() {
        $saved = get_option(self::OPTION_KEY, array());

        if (!is_array($saved)) {
            $saved = array();
        }

        return wp_parse_args($saved, self::defaults());
    }

    public static function get($template_key) {
        $templates = self::get_all();
        $template_key = sanitize_key($template_key);

        return isset($templates[$template_key])
            ? $templates[$template_key]
            : false;
    }

    public static function save_project_template($project_id) {
        $project_id = absint($project_id);
        $project = class_exists('UAPM_Projects') ? UAPM_Projects::get($project_id) : null;
        if (!$project) return false;

        $key = 'project_' . $project_id;
        $title = (string) UAPM_Projects::get_meta($project_id, 'promo_title', '');
        if ($title === '') $title = $project->name;
        $short = (string) UAPM_Projects::get_meta($project_id, 'promo_short', $project->description);
        $benefits = preg_split('/\r\n|\r|\n/', (string) UAPM_Projects::get_meta($project_id, 'pro_benefits', ''), -1, PREG_SPLIT_NO_EMPTY);
        $logo = !empty($project->logo_url) ? '<p><img src="' . esc_url($project->logo_url) . '" alt="' . esc_attr($project->name) . '" style="display:block;float:left;max-width:110px;height:auto;margin:0 16px 12px 0"></p>' : '';
        $page_url = (string) UAPM_Projects::get_meta($project_id, 'product_page_url', '');
        $contacts = class_exists('UAPM_Settings') ? UAPM_Settings::get_all() : array();
        $price = '';
        if (class_exists('\\UAPM\\PayBox\\UPB_Services')) {
            $service = \UAPM\PayBox\UPB_Services::by_slug($project->slug);
            if ($service && class_exists('\\UAPM\\PayBox\\UPB_Freemius')) {
                $pricing = \UAPM\PayBox\UPB_Freemius::service_pricing($service);
                if (!empty($pricing['usd_price'])) {
                    $price = '$' . number_format_i18n((float) $pricing['usd_price'], 2);
                    if (!empty($pricing['uah_price'])) {
                        $price .= ' (≈ ' . number_format_i18n((float) $pricing['uah_price'], 0) . ' грн)';
                    }
                }
            }
        }

        $body = $logo . '<div style="font-family:Arial,sans-serif;line-height:1.6;color:#202124">';
        $body .= '<h2>' . esc_html($title) . '</h2><p>' . esc_html($short) . '</p>';
        if ($price) $body .= '<p><strong>Ціна PRO:</strong> ' . esc_html($price) . '</p>';
        if ($benefits) {
            $body .= '<h3>Переваги PRO</h3><ul>';
            foreach ($benefits as $benefit) $body .= '<li>' . esc_html(trim($benefit)) . '</li>';
            $body .= '</ul>';
        }
        if ($page_url) $body .= '<p><a href="' . esc_url($page_url) . '">Детальний опис і придбання</a></p>';
        if (!empty($contacts['public_contact_name'])) $body .= '<p>' . esc_html($contacts['public_contact_name']) . '</p>';
        if (!empty($contacts['public_contact_email'])) $body .= '<p>Email: <a href="mailto:' . esc_attr($contacts['public_contact_email']) . '">' . esc_html($contacts['public_contact_email']) . '</a></p>';
        if (!empty($contacts['public_contact_phone'])) $body .= '<p>Телефон: ' . esc_html($contacts['public_contact_phone']) . '</p>';
        if (!empty($contacts['public_contact_url'])) $body .= '<p><a href="' . esc_url($contacts['public_contact_url']) . '">' . esc_html($contacts['public_contact_url']) . '</a></p>';
        $body .= '</div>';

        $templates = self::get_all();
        $templates[$key] = array(
            'name' => sanitize_text_field($project->name . ' — рекламний шаблон'),
            'subject' => sanitize_text_field($title),
            'body' => wp_kses_post($body),
        );
        return update_option(self::OPTION_KEY, $templates, false);
    }

    public static function save($template_key, $subject, $body) {
        $template_key = sanitize_key($template_key);
        $templates = self::get_all();

        if (!isset($templates[$template_key])) {
            return false;
        }

        $templates[$template_key] = array(
            'name' => isset($templates[$template_key]['name']) ? sanitize_text_field($templates[$template_key]['name']) : '',
            'subject' => sanitize_text_field($subject),
            'body' => wp_kses_post($body),
        );

        return update_option(self::OPTION_KEY, $templates, false);
    }

    public static function render($template_key, $variables = array()) {
        $template = self::get($template_key);

        if (!$template) {
            return false;
        }

        $variables = self::sanitize_variables($variables);

        return array(
            'subject' => self::replace_variables($template['subject'], $variables),
            'body' => self::replace_variables($template['body'], $variables),
        );
    }

    public static function replace_variables($content, $variables = array()) {
        $content = (string) $content;

        foreach ($variables as $key => $value) {
            $placeholder = '{' . sanitize_key($key) . '}';
            $content = str_replace($placeholder, (string) $value, $content);
        }

        return $content;
    }

    private static function sanitize_variables($variables) {
        if (!is_array($variables)) {
            return array();
        }

        $clean = array();

        foreach ($variables as $key => $value) {
            $key = sanitize_key($key);

            if (is_scalar($value)) {
                $clean[$key] = sanitize_text_field((string) $value);
            }
        }

        return $clean;
    }

    public static function send($template_key, $email, $variables = array(), $args = array()) {
        if (!is_email($email)) {
            return false;
        }

        $rendered = self::render($template_key, $variables);

        if (!$rendered) {
            return false;
        }

        $args = wp_parse_args($args, array(
            'headers' => array('Content-Type: text/plain; charset=UTF-8'),
        ));

        return wp_mail(
            sanitize_email($email),
            $rendered['subject'],
            $rendered['body'],
            $args['headers']
        );
    }

    public static function send_to_user($template_key, $user_id, $variables = array(), $args = array()) {
        $user = get_userdata(absint($user_id));

        if (!$user || !is_email($user->user_email)) {
            return false;
        }

        if (empty($variables['name'])) {
            $variables['name'] = $user->display_name;
        }

        return self::send(
            $template_key,
            $user->user_email,
            $variables,
            $args
        );
    }

    public static function register_settings() {
        register_setting(
            'uapm_email_templates_group',
            self::OPTION_KEY,
            array(
                'type' => 'array',
                'sanitize_callback' => array(__CLASS__, 'sanitize_templates'),
                'default' => self::defaults(),
            )
        );
    }

    public static function sanitize_templates($input) {
        $defaults = self::defaults();
        $clean = array();

        if (!is_array($input)) {
            return $defaults;
        }

        foreach ($defaults as $key => $default) {
            $item = isset($input[$key]) && is_array($input[$key]) ? $input[$key] : array();
            $clean[$key] = array(
                'name' => isset($item['name']) ? sanitize_text_field($item['name']) : (isset($default['name']) ? $default['name'] : ''),
                'subject' => isset($item['subject']) ? sanitize_text_field($item['subject']) : $default['subject'],
                'body' => isset($item['body']) ? wp_kses_post($item['body']) : $default['body'],
            );
        }
        foreach ($input as $key => $item) {
            if (preg_match('/^project_\\d+$/', (string) $key) && is_array($item)) {
                $clean[$key] = array(
                    'name' => sanitize_text_field($item['name'] ?? ''),
                    'subject' => sanitize_text_field($item['subject'] ?? ''),
                    'body' => wp_kses_post($item['body'] ?? ''),
                );
            }
        }
        return $clean;
    }

    public static function get_available_variables() {
        return array(
            'name' => 'Ім’я отримувача',
            'email' => 'Email отримувача',
            'amount' => 'Сума платежу',
            'client' => 'Ім’я клієнта',
            'project' => 'Назва проєкту',
            'message' => 'Текст повідомлення',
            'date' => 'Дата',
            'site_url' => 'Адреса сайту',
        );
    }

    public static function reset($template_key = '') {
        $defaults = self::defaults();

        if ($template_key !== '') {
            $template_key = sanitize_key($template_key);

            if (!isset($defaults[$template_key])) {
                return false;
            }

            $templates = self::get_all();
            $templates[$template_key] = $defaults[$template_key];

            return update_option(self::OPTION_KEY, $templates, false);
        }

        return update_option(self::OPTION_KEY, $defaults, false);
    }
}

UAPM_Email_Templates::init();
 . number_format_i18n((float) $pricing['usd_price'], 2);
                    if (!empty($pricing['uah_price'])) $price .= ' (≈ ' . number_format_i18n((float) $pricing['uah_price'], 0) . ' грн)';
                }
            }
        }
        $body = $logo . '<div style="font-family:Arial,sans-serif;line-height:1.6;color:#202124"><h2>' . esc_html($title) . '</h2><p>' . esc_html($short) . '</p>';
        if ($price) $body .= '<p><strong>Ціна PRO:</strong> ' . esc_html($price) . '</p>';
        if ($benefits) {
            $body .= '<h3>Переваги PRO</h3><ul>';
            foreach ($benefits as $benefit) $body .= '<li>' . esc_html(trim($benefit)) . '</li>';
            $body .= '</ul>';
        }
        if ($page_url) $body .= '<p><a href="' . esc_url($page_url) . '">Детальний опис і придбання</a></p>';
        if (!empty($contacts['public_contact_name'])) $body .= '<p>' . esc_html($contacts['public_contact_name']) . '</p>';
        if (!empty($contacts['public_contact_email'])) $body .= '<p>Email: <a href="mailto:' . esc_attr($contacts['public_contact_email']) . '">' . esc_html($contacts['public_contact_email']) . '</a></p>';
        if (!empty($contacts['public_contact_phone'])) $body .= '<p>Телефон: ' . esc_html($contacts['public_contact_phone']) . '</p>';
        if (!empty($contacts['public_contact_url'])) $body .= '<p><a href="' . esc_url($contacts['public_contact_url']) . '">' . esc_html($contacts['public_contact_url']) . '</a></p>';
        $body .= '</div>';
        $templates = self::get_all();
        $templates[$key] = array('name' => sanitize_text_field($project->name . ' — рекламний шаблон'), 'subject' => sanitize_text_field($title), 'body' => wp_kses_post($body));
        return update_option(self::OPTION_KEY, $templates, false);
    }

    public static function save($template_key, $subject, $body) {
        $template_key = sanitize_key($template_key);
        $templates = self::get_all();

        if (!isset($templates[$template_key])) {
            return false;
        }

        $templates[$template_key] = array(
            'name' => isset($templates[$template_key]['name']) ? sanitize_text_field($templates[$template_key]['name']) : '',
            'subject' => sanitize_text_field($subject),
            'body' => wp_kses_post($body),
        );

        return update_option(self::OPTION_KEY, $templates, false);
    }

    public static function render($template_key, $variables = array()) {
        $template = self::get($template_key);

        if (!$template) {
            return false;
        }

        $variables = self::sanitize_variables($variables);

        return array(
            'subject' => self::replace_variables($template['subject'], $variables),
            'body' => self::replace_variables($template['body'], $variables),
        );
    }

    public static function replace_variables($content, $variables = array()) {
        $content = (string) $content;

        foreach ($variables as $key => $value) {
            $placeholder = '{' . sanitize_key($key) . '}';
            $content = str_replace($placeholder, (string) $value, $content);
        }

        return $content;
    }

    private static function sanitize_variables($variables) {
        if (!is_array($variables)) {
            return array();
        }

        $clean = array();

        foreach ($variables as $key => $value) {
            $key = sanitize_key($key);

            if (is_scalar($value)) {
                $clean[$key] = sanitize_text_field((string) $value);
            }
        }

        return $clean;
    }

    public static function send($template_key, $email, $variables = array(), $args = array()) {
        if (!is_email($email)) {
            return false;
        }

        $rendered = self::render($template_key, $variables);

        if (!$rendered) {
            return false;
        }

        $args = wp_parse_args($args, array(
            'headers' => array('Content-Type: text/plain; charset=UTF-8'),
        ));

        return wp_mail(
            sanitize_email($email),
            $rendered['subject'],
            $rendered['body'],
            $args['headers']
        );
    }

    public static function send_to_user($template_key, $user_id, $variables = array(), $args = array()) {
        $user = get_userdata(absint($user_id));

        if (!$user || !is_email($user->user_email)) {
            return false;
        }

        if (empty($variables['name'])) {
            $variables['name'] = $user->display_name;
        }

        return self::send(
            $template_key,
            $user->user_email,
            $variables,
            $args
        );
    }

    public static function register_settings() {
        register_setting(
            'uapm_email_templates_group',
            self::OPTION_KEY,
            array(
                'type' => 'array',
                'sanitize_callback' => array(__CLASS__, 'sanitize_templates'),
                'default' => self::defaults(),
            )
        );
    }

    public static function sanitize_templates($input) {
        $defaults = self::defaults();
        $clean = array();

        if (!is_array($input)) {
            return $defaults;
        }

        foreach ($defaults as $key => $default) {
            $item = isset($input[$key]) && is_array($input[$key]) ? $input[$key] : array();
            $clean[$key] = array(
                'name' => isset($item['name']) ? sanitize_text_field($item['name']) : (isset($default['name']) ? $default['name'] : ''),
                'subject' => isset($item['subject']) ? sanitize_text_field($item['subject']) : $default['subject'],
                'body' => isset($item['body']) ? wp_kses_post($item['body']) : $default['body'],
            );
        }
        foreach ($input as $key => $item) {
            if (preg_match('/^project_\\d+$/', (string) $key) && is_array($item)) {
                $clean[$key] = array(
                    'name' => sanitize_text_field($item['name'] ?? ''),
                    'subject' => sanitize_text_field($item['subject'] ?? ''),
                    'body' => wp_kses_post($item['body'] ?? ''),
                );
            }
        }
        return $clean;
    }

    public static function get_available_variables() {
        return array(
            'name' => 'Ім’я отримувача',
            'email' => 'Email отримувача',
            'amount' => 'Сума платежу',
            'client' => 'Ім’я клієнта',
            'project' => 'Назва проєкту',
            'message' => 'Текст повідомлення',
            'date' => 'Дата',
            'site_url' => 'Адреса сайту',
        );
    }

    public static function reset($template_key = '') {
        $defaults = self::defaults();

        if ($template_key !== '') {
            $template_key = sanitize_key($template_key);

            if (!isset($defaults[$template_key])) {
                return false;
            }

            $templates = self::get_all();
            $templates[$template_key] = $defaults[$template_key];

            return update_option(self::OPTION_KEY, $templates, false);
        }

        return update_option(self::OPTION_KEY, $defaults, false);
    }
}

UAPM_Email_Templates::init();
