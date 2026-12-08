<?php
/**
 * UA Project Manager
 * Administration interface.
 *
 * @package UA_Project_Manager
 */

if (!defined('ABSPATH')) {
    exit;
}

final class UAPM_Admin {

    public static function init() {
        add_action('admin_menu', array(__CLASS__, 'register_menu'), 5);
        add_action('admin_menu', array(__CLASS__, 'hide_legacy_module_menus'), 999);
        add_action('admin_menu', array(__CLASS__, 'organize_module_menus'), 1000);
        add_action('admin_head', array(__CLASS__, 'admin_menu_styles'), 999);
        add_action('adminmenu', array(__CLASS__, 'admin_menu_accordion_script'));
        add_action('admin_footer', array(__CLASS__, 'admin_menu_accordion_script'));
        add_action('admin_enqueue_scripts', array(__CLASS__, 'enqueue_styles'));
        add_action('admin_post_uapm_save_project_paybox', array(__CLASS__, 'handle_save_project_paybox'));
        add_action('admin_post_uapm_save_report_row', array(__CLASS__, 'handle_save_report_row'));
        add_action('admin_post_uapm_refresh_report_github', array(__CLASS__, 'handle_refresh_report_github'));
    }

    /**
     * Групуємо всі сторінки модулів за тематичними розділами у підменю.
     * Старі сторінки та їхні callback-и залишаються зареєстрованими.
     */
    public static function hide_legacy_module_menus() {
        global $submenu;

        if (class_exists('\\UAPM\\PayBox\\UPB_Admin')) {
            remove_menu_page('upb-premiums');
        }
        if (function_exists('\\UAPM\\WebFinder\\cmsf_page_search')) {
            remove_menu_page('cms-checker');
        }

        $menus = array(
            'uapm-hub-projects' => 'Проєкти',
            'uapm-hub-advertising' => 'Реклама',
            'uapm-hub-payments' => 'Оплати',
            'uapm-hub-finder' => 'Збір і розсилка',
            'uapm-hub-tasks' => 'Задачі',
            'uapm-hub-statistics' => 'Статистика',
            'uapm-hub-settings' => 'Налаштування',
        );

        $referral_slugs = array('uapm-referrals', 'uapm-referral', 'uapm-referral-system');
        $has_referrals = false;
        if (!empty($submenu['uapm']) && is_array($submenu['uapm'])) {
            foreach ($submenu['uapm'] as $item) {
                if (!empty($item[2]) && in_array((string) $item[2], $referral_slugs, true)) {
                    $has_referrals = true;
                    break;
                }
            }
        }
        if ($has_referrals) {
            $menus['uapm-hub-referrals'] = 'Реферальна система';
        }

        foreach ($menus as $slug => $label) {
            add_submenu_page('uapm', $label, $label, 'uapm_manage_projects', $slug, array(__CLASS__, 'render_hub'));
        }
    }

    /** Акордеон-оформлення лівого меню адміністратора без втрати сумісності зі сторінками. */
    public static function admin_menu_styles() {
        if (!is_admin()) {
            return;
        }

        echo '<style>
            #toplevel_page_uapm .wp-submenu { padding:6px 0 !important; }
            #toplevel_page_uapm .wp-submenu > li.uapm-menu-heading { margin:4px 0 2px !important; }
            #toplevel_page_uapm .wp-submenu > li > a[href*="page=uapm-hub-"],
            #toplevel_page_uapm .wp-submenu > li.uapm-menu-heading > a {
                display:flex !important;
                align-items:center !important;
                justify-content:space-between !important;
                gap:6px !important;
                padding:7px 10px 7px 11px !important;
                margin:0 6px !important;
                border-radius:4px !important;
                background:#2c3338 !important;
                color:#e6e8ea !important;
                font-weight:600 !important;
                font-size:12.5px !important;
                line-height:1.35 !important;
                cursor:pointer !important;
                pointer-events:auto !important;
                box-shadow:inset 3px 0 0 transparent;
                transition:background .14s ease,color .14s ease,box-shadow .14s ease;
            }
            #toplevel_page_uapm .wp-submenu > li.uapm-menu-heading > a:hover,
            #toplevel_page_uapm .wp-submenu > li.uapm-menu-heading > a:focus {
                background:#384047 !important;
                color:#fff !important;
            }
            #toplevel_page_uapm .wp-submenu > li.uapm-menu-heading.uapm-acc-open > a {
                background:#323940 !important;
                color:#fff !important;
                box-shadow:inset 3px 0 0 #2271b1;
            }
            #toplevel_page_uapm .wp-submenu > li.uapm-menu-heading.uapm-acc-has-current > a {
                box-shadow:inset 3px 0 0 #72aee6;
                color:#fff !important;
            }
            #toplevel_page_uapm .wp-submenu > li.uapm-menu-heading .uapm-acc-label {
                overflow:hidden;
                text-overflow:ellipsis;
            }
            #toplevel_page_uapm .wp-submenu > li.uapm-menu-heading .uapm-acc-meta {
                display:inline-flex;
                align-items:center;
                gap:5px;
                flex-shrink:0;
            }
            #toplevel_page_uapm .wp-submenu > li.uapm-menu-heading .uapm-acc-count {
                font-size:10px;
                font-weight:600;
                line-height:1;
                padding:2px 5px;
                border-radius:9px;
                background:rgba(255,255,255,.12);
                color:#c3c4c7;
            }
            #toplevel_page_uapm .wp-submenu > li.uapm-menu-heading.uapm-acc-open .uapm-acc-count {
                background:rgba(114,174,230,.24);
                color:#fff;
            }
            #toplevel_page_uapm .wp-submenu > li.uapm-menu-heading .uapm-acc-arrow {
                width:0;
                height:0;
                border-top:4px solid transparent;
                border-bottom:4px solid transparent;
                border-left:5px solid #a7aaad;
                transition:transform .15s ease,border-left-color .15s ease;
            }
            #toplevel_page_uapm .wp-submenu > li.uapm-menu-heading.uapm-acc-open .uapm-acc-arrow {
                transform:rotate(90deg);
                border-left-color:#fff;
            }
            #toplevel_page_uapm .wp-submenu.uapm-acc-ready > li.uapm-menu-child:not(.uapm-acc-open) {
                display:none !important;
            }
            #toplevel_page_uapm .wp-submenu.uapm-acc-ready > li.uapm-menu-child.uapm-acc-open {
                display:list-item !important;
            }
            #toplevel_page_uapm .wp-submenu > li.uapm-menu-child > a {
                padding:5px 10px 5px 18px !important;
                margin-left:9px !important;
                border-left:1px solid rgba(255,255,255,.14);
                font-size:12.5px !important;
                line-height:1.35 !important;
                white-space:normal;
            }
            #toplevel_page_uapm .wp-submenu > li.uapm-menu-child.current > a,
            #toplevel_page_uapm .wp-submenu > li.uapm-menu-child > a.current {
                color:#fff !important;
                font-weight:600 !important;
                border-left:2px solid #72aee6 !important;
                background:rgba(255,255,255,.06);
            }
            body.admin-color-light #toplevel_page_uapm .wp-submenu > li.uapm-menu-heading > a {
                background:#e2e4e7 !important;
                color:#1d2327 !important;
            }
            body.admin-color-light #toplevel_page_uapm .wp-submenu > li.uapm-menu-heading.uapm-acc-open > a {
                background:#d0d5db !important;
                color:#1d2327 !important;
            }
            body.admin-color-light #toplevel_page_uapm .wp-submenu > li.uapm-menu-heading .uapm-acc-count {
                background:rgba(0,0,0,.08);
                color:#3c434a;
            }
            body.admin-color-light #toplevel_page_uapm .wp-submenu > li.uapm-menu-child > a {
                border-left-color:rgba(0,0,0,.12);
            }
            .folded #adminmenu #toplevel_page_uapm .wp-submenu,
            #adminmenu #toplevel_page_uapm:not(.wp-menu-open) .wp-submenu {
                min-width:228px !important;
            }
        </style>';
    }

    /** Інтерактивне згортання/розгортання секцій лівого меню відразу після рендеру #adminmenu. */
    public static function admin_menu_accordion_script() {
        static $printed = false;
        if ($printed || !is_admin()) {
            return;
        }
        $printed = true;
        ?>
        <script>
        (function(){
            function initUapmAccordion() {
                var sub = document.querySelector('#toplevel_page_uapm > ul.wp-submenu');
                if (!sub || sub.getAttribute('data-uapm-acc-init') === '1') {
                    return;
                }
                sub.setAttribute('data-uapm-acc-init', '1');

                var storageKey = 'uapm_admin_open_group';
                var items = Array.prototype.slice.call(sub.children);
                var groups = {};
                var groupOrder = [];
                var currentHeading = null;
                var currentGroupKey = null;
                var activeGroupKey = null;

                function getPageSlug(li) {
                    var a = li.querySelector('a');
                    if (!a) return '';
                    var href = a.getAttribute('href') || '';
                    var m = href.match(/[?&]page=([^&#]+)/);
                    return m ? decodeURIComponent(m[1]) : '';
                }

                items.forEach(function(li) {
                    if (li.classList.contains('wp-submenu-head')) {
                        return;
                    }
                    var slug = getPageSlug(li);
                    if (slug.indexOf('uapm-hub-') === 0) {
                        currentGroupKey = slug;
                        currentHeading = li;
                        li.classList.add('uapm-menu-heading');
                        li.setAttribute('data-uapm-group', slug);
                        groups[slug] = { heading: li, children: [], visibleCount: 0 };
                        groupOrder.push(slug);

                        var a = li.querySelector('a');
                        if (a) {
                            a.setAttribute('role', 'button');
                            a.setAttribute('aria-expanded', 'false');
                            var labelText = a.textContent.trim();
                            a.textContent = '';
                            var lbl = document.createElement('span');
                            lbl.className = 'uapm-acc-label';
                            lbl.textContent = labelText;
                            var meta = document.createElement('span');
                            meta.className = 'uapm-acc-meta';
                            var cnt = document.createElement('span');
                            cnt.className = 'uapm-acc-count';
                            cnt.textContent = '0';
                            var arr = document.createElement('span');
                            arr.className = 'uapm-acc-arrow';
                            arr.setAttribute('aria-hidden', 'true');
                            meta.appendChild(cnt);
                            meta.appendChild(arr);
                            a.appendChild(lbl);
                            a.appendChild(meta);
                        }
                        if (li.classList.contains('current') || (a && a.classList.contains('current'))) {
                            activeGroupKey = slug;
                        }
                        return;
                    }

                    if (!currentGroupKey || slug === 'uapm') {
                        return;
                    }

                    li.classList.add('uapm-menu-child');
                    li.setAttribute('data-uapm-group', currentGroupKey);
                    var isCurrent = li.classList.contains('current') || !!li.querySelector('a.current');
                    groups[currentGroupKey].visibleCount++;
                    groups[currentGroupKey].children.push(li);
                    if (isCurrent) {
                        activeGroupKey = currentGroupKey;
                        if (currentHeading) {
                            currentHeading.classList.add('uapm-acc-has-current');
                        }
                    }
                });

                groupOrder.forEach(function(key) {
                    var badge = groups[key].heading.querySelector('.uapm-acc-count');
                    if (badge) {
                        badge.textContent = String(groups[key].visibleCount);
                    }
                });

                function setOpenGroup(targetKey, persist) {
                    groupOrder.forEach(function(key) {
                        var isOpen = (key === targetKey);
                        var g = groups[key];
                        g.heading.classList.toggle('uapm-acc-open', isOpen);
                        var a = g.heading.querySelector('a');
                        if (a) {
                            a.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
                        }
                        g.children.forEach(function(child) {
                            child.classList.toggle('uapm-acc-open', isOpen);
                        });
                    });
                    if (persist) {
                        try {
                            window.localStorage.setItem(storageKey, targetKey || '');
                        } catch (err) {}
                    }
                }

                var initialKey = activeGroupKey;
                if (!initialKey) {
                    var saved = null;
                    try {
                        saved = window.localStorage.getItem(storageKey);
                    } catch (err) {}
                    if (saved === null) {
                        initialKey = groupOrder.length ? groupOrder[0] : '';
                    } else if (saved && groups[saved]) {
                        initialKey = saved;
                    } else {
                        initialKey = '';
                    }
                } else {
                    try {
                        window.localStorage.setItem(storageKey, initialKey);
                    } catch (err) {}
                }

                setOpenGroup(initialKey, false);
                sub.classList.add('uapm-acc-ready');

                groupOrder.forEach(function(key) {
                    var a = groups[key].heading.querySelector('a');
                    if (!a) return;
                    a.addEventListener('click', function(e) {
                        if (e.ctrlKey || e.metaKey || e.shiftKey || e.button === 1) {
                            return;
                        }
                        e.preventDefault();
                        e.stopPropagation();
                        var currentlyOpen = groups[key].heading.classList.contains('uapm-acc-open');
                        setOpenGroup(currentlyOpen ? '' : key, true);
                    });
                });
            }

            initUapmAccordion();
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', initUapmAccordion);
            }
        })();
        </script>
        <?php
    }

    /**
     * WordPress має лише один рівень підменю. Відображаємо категорії як
     * заголовки, а всі реальні сторінки — під ними в правильному порядку.
     * Сторінки та їхні callbacks не видаляються.
     */
    public static function organize_module_menus() {
        global $submenu;

        if (empty($submenu['uapm']) || !is_array($submenu['uapm'])) {
            return;
        }

        $by_slug = array();
        $home = null;
        foreach ($submenu['uapm'] as $item) {
            if (empty($item[2])) {
                continue;
            }
            $slug = (string) $item[2];
            if (strpos($slug, 'admin.php?page=') === 0) {
                $query = array();
                parse_str((string) wp_parse_url($slug, PHP_URL_QUERY), $query);
                $slug = isset($query['page']) ? sanitize_key($query['page']) : $slug;
            }
            if ($slug === 'uapm') {
                $home = $item;
            } else {
                $by_slug[$slug] = $item;
            }
        }

        $groups = array(
            'uapm-hub-projects' => array('uapm-projects', 'uapm-project-report', 'uapm-clients', 'uapm-customers', 'uapm-calendar', 'uapm-notes', 'uapm-comments', 'uapm-attachments', 'uapm-project-activity', 'uapm-activity-feed'),
            'uapm-hub-advertising' => array('uapm-advertisers', 'uapm-ad-blocks', 'uapm-browzira', 'uapm-ad-reports', 'uacc', 'uacc_new', 'uacc_newsletter'),
            'uapm-hub-payments' => array('uapm-payments', 'uapm-licenses', 'uapm-paybox-services', 'uapm-paybox-premiums', 'uapm-paybox-settings'),
            'uapm-hub-finder' => array('uapm-finder-search', 'uapm-finder-import', 'uapm-finder-lists', 'uapm-finder-contacts', 'uapm-finder-templates', 'uapm-finder-settings', 'uapm-mailings', 'uapp', 'uapp-resources', 'uapp-campaigns', 'uapp-settings'),
            'uapm-hub-tasks' => array('uapm-tasks', 'uapm-milestones', 'uapm-task-sync'),
            'uapm-hub-statistics' => array('uapm-analytics', 'uapm-reports'),
            'uapm-hub-referrals' => array('uapm-referrals', 'uapm-referral', 'uapm-referral-system'),
            'uapm-hub-settings' => array('uapm-settings', 'uapm-import', 'uapm-export', 'uapm-dependencies', 'uapm-search', 'uapm-github', 'uapm-code-generator', 'uapm-code-inspector', 'uapm-integrations', 'uapm-downloads', 'uapm-installations', 'uapm-sync'),
        );

        $labels = array(
            'uapm-projects' => 'Усі проєкти',
            'uapm-project-report' => 'Звіт про проєкти',
            'uapm-clients' => 'Клієнти',
            'uapm-customers' => 'Замовники',
            'uapm-calendar' => 'Календар проєктів',
            'uapm-notes' => 'Нотатки',
            'uapm-comments' => 'Коментарі',
            'uapm-attachments' => 'Файли проєктів',
            'uapm-project-activity' => 'Активність проєктів',
            'uapm-activity-feed' => 'Стрічка активності',
            'uapm-advertisers' => 'Рекламодавці',
            'uapm-ad-blocks' => 'Рекламні блоки',
            'uapm-browzira' => 'Browzira Header/Footer',
            'uapm-ad-reports' => 'Звіти реклами',
            'uacc' => 'Кнопки завантаження',
            'uacc_new' => 'Створити кнопку',
            'uacc_newsletter' => 'Розсилка кнопок',
            'uapm-payments' => 'Платежі',
            'uapm-licenses' => 'Ліцензії',
            'uapm-paybox-services' => 'Послуги Pay Box',
            'uapm-paybox-premiums' => 'PRO-ліцензії Freemius',
            'uapm-paybox-settings' => 'Налаштування Pay Box',
            'uapm-finder-search' => 'Пошук сайтів за CMS',
            'uapm-finder-import' => 'Імпорт доменів',
            'uapm-finder-lists' => 'Списки сайтів',
            'uapm-finder-contacts' => 'Збір email та контакти',
            'uapm-finder-templates' => 'Шаблони листів',
            'uapm-finder-settings' => 'Налаштування Web Finder',
            'uapm-mailings' => 'Розсилки клієнтам',
            'uapp' => 'Promo Publisher: Огляд',
            'uapp-resources' => 'Promo Publisher: Майданчики',
            'uapp-campaigns' => 'Promo Publisher: Кампанії',
            'uapp-settings' => 'Promo Publisher: Налаштування',
            'uapm-tasks' => 'Завдання',
            'uapm-milestones' => 'Етапи проєктів',
            'uapm-task-sync' => 'Синхронізація задач',
            'uapm-analytics' => 'Аналітика',
            'uapm-reports' => 'Звіти системи',
            'uapm-referrals' => 'Реферальна система',
            'uapm-referral' => 'Реферальна система',
            'uapm-referral-system' => 'Реферальна система',
            'uapm-settings' => 'Загальні налаштування',
            'uapm-import' => 'Імпорт даних',
            'uapm-export' => 'Експорт проєктів CSV',
            'uapm-dependencies' => 'Залежності системи',
            'uapm-search' => 'Глобальний пошук',
            'uapm-github' => 'GitHub та релізи',
            'uapm-code-generator' => 'Генератор коду',
            'uapm-code-inspector' => 'Перевірка коду',
            'uapm-integrations' => 'Інтеграції',
            'uapm-downloads' => 'Завантаження',
            'uapm-installations' => 'Встановлення',
            'uapm-sync' => 'Синхронізація модулів',
        );

        $group_labels = array(
            'uapm-hub-projects' => 'Проєкти',
            'uapm-hub-advertising' => 'Реклама',
            'uapm-hub-payments' => 'Оплати',
            'uapm-hub-finder' => 'Збір і розсилка',
            'uapm-hub-tasks' => 'Задачі',
            'uapm-hub-statistics' => 'Статистика',
            'uapm-hub-referrals' => 'Реферальна система',
            'uapm-hub-settings' => 'Налаштування',
        );

        $ordered = array();
        if ($home) {
            $ordered[] = $home;
        }

        if (isset($by_slug['uapm-hub-mailings'])) {
            unset($by_slug['uapm-hub-mailings']);
        }
        if (isset($by_slug['uapm-advertising'])) {
            unset($by_slug['uapm-advertising']);
        }

        foreach ($groups as $header_slug => $slugs) {
            if (!isset($by_slug[$header_slug])) {
                continue;
            }
            $header = $by_slug[$header_slug];
            $header[0] = $group_labels[$header_slug];
            $header[4] = trim((isset($header[4]) ? $header[4] . " " : "") . "uapm-menu-heading");

            $group_items = array();
            foreach ($slugs as $slug) {
                if (!isset($by_slug[$slug])) {
                    continue;
                }
                $item = $by_slug[$slug];
                $item[0] = isset($labels[$slug]) ? $labels[$slug] : wp_strip_all_tags($item[0]);
                $group_items[] = $item;
                unset($by_slug[$slug]);
            }
            unset($by_slug[$header_slug]);

            if ($header_slug === 'uapm-hub-settings' && !empty($by_slug)) {
                foreach ($by_slug as $extra_slug => $extra_item) {
                    if (strpos($extra_slug, 'uapm-hub-') === 0) {
                        continue;
                    }
                    $extra_item[0] = isset($labels[$extra_slug]) ? $labels[$extra_slug] : wp_strip_all_tags($extra_item[0]);
                    $group_items[] = $extra_item;
                    unset($by_slug[$extra_slug]);
                }
            }

            if (empty($group_items)) {
                continue;
            }

            $ordered[] = $header;
            foreach ($group_items as $group_item) {
                $ordered[] = $group_item;
            }
        }

        foreach ($by_slug as $slug => $item) {
            if (strpos($slug, 'uapm-hub-') === 0) {
                continue;
            }
            $item[0] = isset($labels[$slug]) ? $labels[$slug] : wp_strip_all_tags($item[0]);
            $ordered[] = $item;
        }

        $submenu['uapm'] = $ordered;
    }

    /** Посилання на наявні сторінки модулів, згруповані за призначенням. */
    private static function hub_sections() {
        return array(
            'uapm-hub-projects' => array('title' => 'Проєкти', 'description' => 'Проєкти, клієнти та матеріали.', 'links' => array(
                array('Усі проєкти', 'uapm-projects', 'Створення та керування проєктами.'),
                array('Клієнти', 'uapm-clients', 'Картки клієнтів.'),
                array('Замовники', 'uapm-customers', 'Замовники та їхні дані.'),
                array('Календар', 'uapm-calendar', 'Календар проєктних подій.'),
                array('Нотатки', 'uapm-notes', 'Робочі нотатки.'),
                array('Коментарі', 'uapm-comments', 'Обговорення проєктів.'),
                array('Файли', 'uapm-attachments', 'Файли проєктів.'),
                array('Активність', 'uapm-project-activity', 'Історія дій у проєктах.')
            )),
            'uapm-hub-advertising' => array('title' => 'Реклама', 'description' => 'Рекламодавці, рекламні блоки та статистика.', 'links' => array(
                array('Рекламодавці', 'uapm-advertisers', 'Картки рекламодавців та контакти.'),
                array('Рекламні блоки', 'uapm-ad-blocks', 'Створення та керування розміщеннями.'),
                array('Browzira Header/Footer', 'uapm-browzira', 'Блоки заголовку та підвалу для Browzira.'),
                array('Звіти реклами', 'uapm-ad-reports', 'Покази, кліки та періоди.'),
                array('Click Counter', 'uacc', 'Кнопки завантаження та статистика.'),
                array('Створити кнопку', 'uacc_new', 'Нова кнопка Click Counter.'),
                array('Розсилка кнопок', 'uacc_newsletter', 'Повідомлення користувачам кнопок.')
            )),
            'uapm-hub-payments' => array('title' => 'Оплати', 'description' => 'Платежі, послуги та ліцензії.', 'links' => array(
                array('Платежі', 'uapm-payments', 'Облік отриманих і часткових оплат.'),
                array('Ліцензії', 'uapm-licenses', 'Керування ліцензіями.'),
                array('Послуги Pay Box', 'uapm-paybox-services', 'Платні послуги проєктів.'),
                array('PRO-ліцензії Freemius', 'uapm-paybox-premiums', 'PRO-плани та ліцензії.'),
                array('Налаштування Pay Box', 'uapm-paybox-settings', 'Параметри платіжного модуля.')
            )),
            'uapm-hub-finder' => array('title' => 'Збір і розсилка', 'description' => 'Пошук сайтів, збір контактів та email-кампанії.', 'links' => array(
                array('Пошук сайтів', 'uapm-finder-search', 'Пошук за CMS, регіоном і мовою.'),
                array('Імпорт доменів', 'uapm-finder-import', 'Завантаження власного списку доменів.'),
                array('Списки сайтів', 'uapm-finder-lists', 'Перегляд і керування результатами.'),
                array('Списки email', 'uapm-finder-contacts', 'Збір адрес, збережені списки контактів і email-кампанії.'),
                array('Шаблони листів', 'uapm-finder-templates', 'Шаблони для Finder.'),
                array('Налаштування Finder', 'uapm-finder-settings', 'Параметри пошуку та збору контактів.'),
                array('Розсилки', 'uapm-mailings', 'Кампанії для клієнтів проєктів.'),
                array('Promo Publisher', 'uapp', 'Майданчики та промо-кампанії просування.')
            )),
            'uapm-hub-tasks' => array('title' => 'Задачі', 'description' => 'Планування та контроль виконання.', 'links' => array(
                array('Задачі', 'uapm-tasks', 'Створення та оновлення завдань.'),
                array('Етапи проєктів', 'uapm-milestones', 'Ключові етапи виконання.')
            )),
            'uapm-hub-statistics' => array('title' => 'Статистика', 'description' => 'Аналітика та системні звіти.', 'links' => array(
                array('Аналітика', 'uapm-analytics', 'Зведені показники.'),
                array('Звіти системи', 'uapm-reports', 'Звіти та експорт даних.')
            )),
            'uapm-hub-referrals' => array('title' => 'Реферальна система', 'description' => 'Реферальні інструменти.', 'links' => array(
                array('Реферальна система', 'uapm-referrals', 'Керування реферальними посиланнями та переходами.')
            )),
            'uapm-hub-settings' => array('title' => 'Налаштування', 'description' => 'Системні параметри та інструменти.', 'links' => array(
                array('Загальні налаштування', 'uapm-settings', 'Параметри UA Project Manager.'),
                array('Імпорт даних', 'uapm-import', 'Імпорт та експорт.'),
                array('Експорт проєктів CSV', 'uapm-export', 'Вибірковий експорт проєктів та шаблони експорту.'),
                array('Залежності', 'uapm-dependencies', 'Перевірка компонентів.'),
                array('GitHub та релізи', 'uapm-github', 'Репозиторії та версії.'),
                array('Генератор коду', 'uapm-code-generator', 'Підготовка коду.'),
                array('Перевірка коду', 'uapm-code-inspector', 'Перевірка файлів і плагінів.'),
                array('Інтеграції', 'uapm-integrations', 'Підключені модулі та сервіси.'),
                array('Завантаження', 'uapm-downloads', 'Файли та пакети.'),
                array('Встановлення', 'uapm-installations', 'Облік встановлень.'),
                array('Синхронізація', 'uapm-sync', 'Стан вбудованих модулів.')
            ))
        );
    }

    /** Відображає вибраний розділ у вигляді простих карток. */
    public static function render_hub() {
        if (!current_user_can('uapm_manage_projects') && !current_user_can('manage_options')) {
            wp_die('Недостатньо прав для перегляду цього розділу.');
        }

        $slug = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        $sections = self::hub_sections();
        if (!isset($sections[$slug])) {
            wp_die('Розділ не знайдено.');
        }

        global $submenu;
        $available = array();
        if (!empty($submenu['uapm']) && is_array($submenu['uapm'])) {
            foreach ($submenu['uapm'] as $menu_item) {
                if (!empty($menu_item[2])) {
                    $menu_slug = (string) $menu_item[2];
                    if (strpos($menu_slug, 'admin.php?page=') === 0) {
                        $query = array();
                        parse_str((string) wp_parse_url($menu_slug, PHP_URL_QUERY), $query);
                        $menu_slug = isset($query['page']) ? sanitize_key($query['page']) : $menu_slug;
                    }
                    $available[$menu_slug] = true;
                }
            }
        }

        $section = $sections[$slug];
        $links = array();
        foreach ($section['links'] as $item) {
            if (isset($available[$item[1]])) {
                $links[] = $item;
            }
        }

        echo '<div class="wrap">';
        self::render_breadcrumb($section['title'], '');
        echo '<h1>' . esc_html($section['title']) . '</h1>';
        echo '<p class="description" style="font-size:14px;margin:8px 0 20px">' . esc_html($section['description']) . '</p>';

        if (!$links) {
            echo '<div class="notice notice-warning"><p>У цьому розділі поки немає зареєстрованих сторінок. Посилання на неіснуючі модулі не показуються.</p></div>';
        } else {
            echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:14px;max-width:1100px">';
            foreach ($links as $item) {
                $url = admin_url('admin.php?page=' . rawurlencode(sanitize_key($item[1])));
                echo '<a href="' . esc_url($url) . '" style="display:block;text-decoration:none;background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:17px;color:#1d2327">';
                echo '<strong style="display:block;font-size:15px;margin-bottom:6px">' . esc_html($item[0]) . ' ›</strong>';
                echo '<span style="color:#646970;font-size:13px">' . esc_html($item[2]) . '</span></a>';
            }
            echo '</div>';
        }
        echo '</div>';
    }

    private static function t($uk, $en) {
        return function_exists('uapm_t') ? uapm_t($uk, $en) : $uk;
    }

    public static function register_menu() {
        // Гарантуємо наявність батьківського меню для адміністраторів,
        // навіть якщо кастомна capability була відсутня до оновлення плагіна.
        $menu_capability = current_user_can('uapm_manage_projects') ? 'uapm_manage_projects' : 'manage_options';

        add_menu_page(
            'UA Project Manager',
            'UA Project Manager',
            $menu_capability,
            'uapm',
            array(__CLASS__, 'render_dashboard'),
            'dashicons-screenoptions',
            3
        );

        add_submenu_page(
            'uapm',
            self::t('Головна сторінка', 'Home'),
            self::t('Головна', 'Home'),
            $menu_capability,
            'uapm',
            array(__CLASS__, 'render_dashboard')
        );

        add_submenu_page(
            'uapm',
            self::t('Проєкти', 'Projects'),
            self::t('Проєкти', 'Projects'),
            'uapm_manage_projects',
            'uapm-projects',
            array(__CLASS__, 'render_projects')
        );

        add_submenu_page(
            'uapm',
            self::t('Звіт про проєкти', 'Projects Report'),
            self::t('Звіт про проєкти', 'Projects Report'),
            'uapm_manage_projects',
            'uapm-project-report',
            array(__CLASS__, 'render_project_report')
        );
 
        // Legacy manual payment ledger is hidden: customers pay through Freemius checkout links.
        // Payment webhooks, Pay Box services and PRO verification remain active internally.

        add_submenu_page(
            'uapm',
            self::t('Імпорт даних', 'Import Data'),
            self::t('Імпорт даних', 'Import Data'),
            'uapm_manage_settings',
            'uapm-import',
            array('UAPM_Import', 'render_page')
        );

        if (class_exists('UAPM_Export')) {
            add_submenu_page(
                'uapm',
                self::t('Експорт проєктів CSV', 'Export Projects CSV'),
                self::t('Експорт проєктів CSV', 'Export Projects CSV'),
                'uapm_manage_settings',
                'uapm-export',
                array('UAPM_Export', 'render_page')
            );
        }

        add_submenu_page('uapm', self::t('Замовники', 'Customers'), self::t('Замовники', 'Customers'), 'uapm_manage_projects', 'uapm-customers', array('UAPM_Customers', 'render_page'));
        // License verification remains available to plugins through the API; legacy admin screen is hidden.
        add_submenu_page('uapm', self::t('Звіти та аналітика', 'Reports & Analytics'), self::t('Звіти системи', 'System Reports'), 'uapm_manage_settings', 'uapm-reports', array('UAPM_Reports', 'render_page'));
    }

    public static function enqueue_styles($hook) {
        if (strpos((string) $hook, 'uapm') === false) {
            return;
        }

        wp_enqueue_media();
        if (isset($_GET['page']) && sanitize_key(wp_unslash($_GET['page'])) === 'uapm-projects' && function_exists('wp_enqueue_editor')) {
            wp_enqueue_editor();
        }
        wp_enqueue_script('jquery');
        wp_register_style('uapm-admin-inline', false, array(), UAPM_VERSION);
        wp_enqueue_style('uapm-admin-inline');

        $css = '
            .uapm-wrap{max-width:1250px;margin:20px 20px 20px 0}
            .uapm-header{background:#173b68;color:#fff;padding:22px 25px;border-radius:10px;margin-bottom:20px}
            .uapm-wrap .uapm-header{background:#173b68!important;color:#fff!important;min-height:105px}
            .uapm-wrap .uapm-header h1,.uapm-wrap .uapm-header p,.uapm-wrap .uapm-brand{color:#fff!important}
            .uapm-wrap .uapm-header p{color:#dce9f7!important}
            .uapm-version-tag{display:inline-block;margin-top:9px;padding:3px 8px;border-radius:4px;background:rgba(255,255,255,.16);color:#fff;font-size:12px;font-weight:600}
            .uapm-field label.uapm-inline-check{display:flex!important;align-items:center;gap:7px;width:auto!important;margin-top:9px;font-weight:400;line-height:1.45}
            .uapm-field label.uapm-inline-check input[type=checkbox]{display:inline-block!important;flex:0 0 16px;width:16px!important;height:16px!important;min-width:16px;margin:0!important;padding:0!important}
            .uapm-field input[type=checkbox]{width:16px!important;height:16px!important;min-width:16px;vertical-align:middle}
            .uapm-openai-test-result{display:flex;flex-direction:column;gap:5px;margin:12px 0;padding:12px 14px;border:1px solid #00a32a;border-left:4px solid #00a32a;border-radius:6px;background:#edfaef;color:#14532d}
            .uapm-openai-test-result.is-error{border-color:#d63638;background:#fcf0f1;color:#8a2424}
            .uapm-openai-test-result small{opacity:.8}
            .uapm-openai-test-actions{display:flex;align-items:center;gap:12px;flex-wrap:wrap}
            .uapm-brand{font-size:13px;font-weight:700;margin-bottom:10px;color:#fff}.uapm-brand span{opacity:.75;font-weight:400;margin-left:5px}
            .uapm-quick-nav{display:flex;flex-wrap:wrap;gap:6px;margin:0 0 13px}.uapm-quick-nav a{display:inline-block;padding:4px 9px;border:1px solid rgba(255,255,255,.35);border-radius:4px;color:#fff;text-decoration:none;font-size:11px;line-height:1.5}.uapm-quick-nav a:hover{background:rgba(255,255,255,.15);color:#fff}
            .uapm-header h1{color:#fff;margin:0 0 6px;font-size:25px}
            .uapm-header p{margin:0;color:#dce9f7}
            .uapm-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:15px;margin:20px 0}
            .uapm-card{background:#fff;border:1px solid #dcdcde;border-radius:9px;padding:18px;box-sizing:border-box}
            .uapm-card h2{margin:0 0 12px;font-size:17px}
            .uapm-number{font-size:30px;font-weight:700;color:#173b68}
            .uapm-muted{color:#646970}
            .uapm-table-wrap{overflow-x:auto;background:#fff;border:1px solid #dcdcde;border-radius:8px;margin-top:15px}
            .uapm-table{width:100%;border-collapse:collapse;min-width:750px}
            .uapm-table th,.uapm-table td{padding:12px;text-align:left;border-bottom:1px solid #eee;vertical-align:top}
            .uapm-table th{background:#f6f7f7;font-weight:600}
            .uapm-form{background:#fff;border:1px solid #dcdcde;border-radius:9px;padding:20px;margin:20px 0}
            .uapm-form h2{margin-top:0}
            .uapm-field{margin-bottom:15px}
            .uapm-field label{display:block;font-weight:600;margin-bottom:6px}
            .uapm-field input,.uapm-field textarea,.uapm-field select{width:100%;max-width:650px}
            .uapm-field textarea{min-height:90px}
            .uapm-actions{display:flex;gap:7px;flex-wrap:wrap}
            .uapm-status{display:inline-block;padding:4px 9px;border-radius:20px;background:#edf2f7;font-size:12px}
            .uapm-status-active,.uapm-status-paid{background:#e2f5e9;color:#176b35}
            .uapm-status-pending,.uapm-status-partial{background:#fff3cd;color:#805b00}
            .uapm-status-revoked,.uapm-status-archived{background:#fbeaea;color:#a12626}
            .uapm-inline-form{display:inline-block;margin:2px}
            .uapm-inline-form input[type=number]{width:100px}
            .uapm-notice{padding:12px 15px;margin:15px 0;border-left:4px solid #2271b1;background:#fff}
            .uapm-notice.error{border-color:#d63638}
            .uapm-notice.success{border-color:#00a32a}
            .uapm-section-title{margin-top:28px}.uapm-project-links{display:inline-flex;gap:8px;flex-wrap:wrap;margin-top:4px;font-size:12px}
            @media(max-width:782px){
                .uapm-wrap{margin-right:10px}
                .uapm-header{padding:17px}
                .uapm-form{padding:14px}
                .uapm-grid{grid-template-columns:repeat(2,minmax(0,1fr))}
                .uapm-number{font-size:24px}
                .uapm-actions .button{margin-bottom:5px}
            }
            @media(max-width:420px){
                .uapm-grid{grid-template-columns:1fr}
            }
        ';

        wp_add_inline_style('uapm-admin-inline', $css);
        wp_add_inline_style('uapm-admin-inline', '.uapm-required-mark{color:#d63638;font-weight:700}.uapm-inline-editor .uapm-invalid,.uapm-inline-editor input:invalid,.uapm-inline-editor select:invalid,.uapm-inline-editor textarea:invalid,.uapm-form .uapm-invalid{border:1px solid #d63638!important;box-shadow:0 0 0 1px #d63638!important}.uapm-inline-editor .uapm-field-invalid label,.uapm-form .uapm-field-invalid label{color:#b32d2e}.uapm-inline-editor .uapm-invalid:focus,.uapm-form .uapm-invalid:focus{border-color:#d63638!important;box-shadow:0 0 0 1px #d63638!important}');
        $media_js = <<<'JS'
jQuery(function($){
    $(document).on('click','.uapm-select-logo',function(e){
        e.preventDefault();
        var scope=$(this).closest('.uapm-form');
        if(!window.wp||!wp.media)return;
        var frame=wp.media({title:'Виберіть логотип проєкту',button:{text:'Використати логотип'},multiple:false,library:{type:'image'}});
        frame.on('select',function(){
            var a=frame.state().get('selection').first().toJSON();
            scope.find('#uapm-logo-url').val(a.url);
            scope.find('#uapm-logo-preview').attr('src',a.url).show();
            scope.find('.uapm-remove-logo').show();
        });
        frame.open();
    });
    $(document).on('click','.uapm-remove-logo',function(e){
        e.preventDefault();
        var scope=$(this).closest('.uapm-form');
        scope.find('#uapm-logo-url').val('');
        scope.find('#uapm-logo-preview').attr('src','').hide();
        $(this).hide();
    });
    $(document).on('click','.uapm-select-project-screenshots',function(e){
        e.preventDefault();
        if(!window.wp||!wp.media)return;
        var form=$(this).closest('form');
        var frame=wp.media({title:'Виберіть скриншоти продукту',button:{text:'Додати вибрані'},multiple:true,library:{type:'image'}});
        frame.on('select',function(){
            var selection=frame.state().get('selection');
            var target=form.find('.uapm-screenshot-ids').empty();
            selection.each(function(attachment){
                var item=attachment.toJSON();
                $('<input>',{type:'hidden',name:'attachment_ids[]',value:item.id}).appendTo(target);
            });
            form.find('.uapm-selected-screenshot-count').text('Вибрано: '+selection.length);
        });
        frame.open();
    });
});
JS;
        wp_add_inline_script('jquery', $media_js);
        $inline_edit_js = <<<'JS'
(function(){
    if (window.uapmInlineEditorsReady) return;
    window.uapmInlineEditorsReady = true;

    function markRequiredLabels(scope) {
        (scope || document).querySelectorAll('.uapm-field').forEach(function(wrapper){
            var required = wrapper.querySelector('input[required],select[required],textarea[required]');
            var label = wrapper.querySelector('label');
            if (required && label && !label.querySelector('.uapm-required-mark')) {
                var star = document.createElement('span');
                star.className = 'uapm-required-mark';
                star.setAttribute('aria-hidden','true');
                star.textContent = ' *';
                label.appendChild(star);
            }
        });
    }
    markRequiredLabels(document);

    function addMessage(box, message, type) {
        var old = box.querySelector('.uapm-inline-message');
        if (old) old.remove();
        var el = document.createElement('div');
        el.className = 'notice ' + (type === 'success' ? 'notice-success' : 'notice-error') + ' uapm-inline-message';
        var p = document.createElement('p');
        p.textContent = message;
        el.appendChild(p);
        box.insertBefore(el, box.firstChild);
    }

    function makeEditorRow(sourceRow, kind) {
        var tr = document.createElement('tr');
        tr.className = 'uapm-inline-editor-row';
        var td = document.createElement('td');
        td.colSpan = sourceRow.children.length || 1;
        var box = document.createElement('div');
        box.className = 'uapm-inline-editor uapm-inline-editor-' + kind;
        box.setAttribute('aria-live', 'polite');
        box.innerHTML = '<p class="description">Завантаження форми…</p>';
        td.appendChild(box);
        tr.appendChild(td);
        sourceRow.parentNode.insertBefore(tr, sourceRow.nextSibling);
        return {row:tr, box:box};
    }

    var editorHtmlCache = Object.create(null);
    function preloadEditor(link) {
        if (!link || editorHtmlCache[link.href]) return;
        editorHtmlCache[link.href] = fetch(link.href, {credentials:'same-origin', headers:{'X-Requested-With':'XMLHttpRequest'}})
            .then(function(r){ if(!r.ok) throw new Error('HTTP '+r.status); return r.text(); })
            .catch(function(err){ delete editorHtmlCache[link.href]; throw err; });
    }

    function loadEditor(link, kind, sourceRow) {
        var existing = sourceRow.nextElementSibling;
        if (existing && existing.classList.contains('uapm-inline-editor-row')) {
            existing.remove();
            return;
        }
        var editor = makeEditorRow(sourceRow, kind);
        var htmlPromise = editorHtmlCache[link.href] || (preloadEditor(link), editorHtmlCache[link.href]);
        htmlPromise
            .then(function(html){
                var doc = new DOMParser().parseFromString(html, 'text/html');
                var root = kind === 'project' ? doc.querySelector('.uapm-form') : doc.querySelector('.upb-wrap');
                if (!root) throw new Error('Не вдалося знайти форму редагування.');
                editor.box.innerHTML = root.outerHTML;
                // Scripts inserted through innerHTML are inert. Recreate them as live
                // script elements so delegated form widgets and wp_editor bootstrap run.
                editor.box.querySelectorAll('script').forEach(function(oldScript){
                    var liveScript = document.createElement('script');
                    Array.prototype.slice.call(oldScript.attributes).forEach(function(attr){ liveScript.setAttribute(attr.name, attr.value); });
                    liveScript.text = oldScript.textContent || '';
                    oldScript.parentNode.replaceChild(liveScript, oldScript);
                });
                markRequiredLabels(editor.box);
                var editorForm = editor.box.querySelector('form');
                if (editorForm) editorForm.noValidate = true;
                editor.box.querySelectorAll('input[required],select[required],textarea[required]').forEach(function(field){
                    var label = field.id ? editor.box.querySelector('label[for="' + field.id.replace(/"/g, '\\"') + '"]') : null;
                    if (!label) label = field.closest('label');
                    if (label && !label.querySelector('.uapm-required-mark')) {
                        var mark = document.createElement('span');
                        mark.className = 'uapm-required-mark';
                        mark.setAttribute('aria-hidden','true');
                        mark.textContent = ' *';
                        label.appendChild(mark);
                    }
                    field.setAttribute('aria-required','true');
                });
                editor.box.dataset.kind = kind;
                editor.box.dataset.sourceUrl = link.href;
                editor.box.dataset.recordId = kind === 'project'
                    ? ((link.href.match(/[?&]edit_project=(\d+)/)||[])[1]||'0')
                    : ((link.href.match(/[?&]id=(\d+)/)||[])[1]||'0');
                editor.box.scrollIntoView({behavior:'smooth',block:'nearest'});
            })
            .catch(function(err){
                addMessage(editor.box, 'Не вдалося відкрити форму: '+err.message, 'error');
            });
    }

    document.addEventListener('pointerover', function(e){
        var link = e.target.closest('.uapm-table a[href*="edit_project="], .upb-wrap table a[href*="action=edit"][href*="id="]');
        if (link) preloadEditor(link);
    }, true);
    document.addEventListener('focusin', function(e){
        var link = e.target.closest('.uapm-table a[href*="edit_project="], .upb-wrap table a[href*="action=edit"][href*="id="]');
        if (link) preloadEditor(link);
    }, true);

    document.addEventListener('click', function(e){
        var projectLink = e.target.closest('.uapm-table a[href*="edit_project="]');
        var serviceLink = e.target.closest('.upb-wrap table a[href*="action=edit"][href*="id="]');
        var link = projectLink || serviceLink;
        if (!link || e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) return;
        var row = link.closest('tr');
        if (!row) return;
        e.preventDefault();
        loadEditor(link, projectLink ? 'project' : 'paybox', row);
    });

    document.addEventListener('change', function(e){
        if (e.target && e.target.id === 'uapm-project-type') {
            var editor = e.target.closest('.uapm-inline-editor, .uapm-form');
            var wrap = editor && editor.querySelector('#uapm-custom-type-wrap');
            var custom = editor && editor.querySelector('#uapm-custom-project-type');
            var isCustom = e.target.value === 'custom';
            if (wrap) wrap.style.display = isCustom ? 'block' : 'none';
            if (custom) {
                custom.required = isCustom;
                custom.setAttribute('aria-required', isCustom ? 'true' : 'false');
                markRequiredLabels(editor);
                if (!isCustom) {
                    custom.classList.remove('uapm-invalid');
                    custom.removeAttribute('aria-invalid');
                    var fieldWrap = custom.closest('.uapm-field');
                    if (fieldWrap) fieldWrap.classList.remove('uapm-field-invalid');
                }
            }
        }
    });

    function markInvalidField(field) {
        if (!field || !field.matches('input,select,textarea')) return;
        field.classList.add('uapm-invalid');
        field.setAttribute('aria-invalid', 'true');
        var wrap = field.closest('.uapm-field');
        if (wrap) wrap.classList.add('uapm-field-invalid');
    }

    document.addEventListener('input', function(e){
        var field = e.target;
        if (!field || !field.matches('.uapm-inline-editor input, .uapm-inline-editor select, .uapm-inline-editor textarea')) return;
        if (field.checkValidity()) {
            field.classList.remove('uapm-invalid');
            field.removeAttribute('aria-invalid');
            var wrap = field.closest('.uapm-field');
            if (wrap) wrap.classList.remove('uapm-field-invalid');
        }
    });

    document.addEventListener('focusout', function(e){
        var field = e.target;
        var form = field && field.closest('.uapm-inline-editor form, .uapm-project-main-form');
        if (!form || !field.matches('input,select,textarea') || !field.checkValidity()) return;
        window.setTimeout(function(){
            var next = form.querySelector('.uapm-invalid');
            if (next && next !== field) {
                next.scrollIntoView({behavior:'smooth',block:'center'});
                if (typeof next.focus === 'function') next.focus({preventScroll:true});
            }
        }, 120);
    });

    document.addEventListener('invalid', function(e){
        var field = e.target;
        if (!field || !field.closest('.uapm-inline-editor')) return;
        markInvalidField(field);
        var editor = field.closest('.uapm-inline-editor');
        if (!editor.dataset.validationScrollPending) {
            editor.dataset.validationScrollPending = '1';
            window.setTimeout(function(){
                delete editor.dataset.validationScrollPending;
                var first = editor.querySelector('.uapm-invalid');
                if (first) {
                    first.scrollIntoView({behavior:'smooth',block:'center'});
                    if (typeof first.focus === 'function') first.focus({preventScroll:true});
                }
            }, 0);
        }
    }, true);

    document.addEventListener('click', function(e){
        var picker = e.target.closest('.uapm-inline-editor .upb-pick-audio');
        if (!picker) return;
        e.preventDefault();
        if (!window.wp || !wp.media) return;
        var scope = picker.closest('.upb-wrap'); var target = scope ? scope.querySelector(picker.getAttribute('data-target')) : null;
        if (!target) return;
        var frame = wp.media({title:'Оберіть аудіофайл',library:{type:'audio'},button:{text:'Використати аудіо'},multiple:false});
        frame.on('select', function(){
            var item = frame.state().get('selection').first().toJSON();
            if (item && item.url) target.value = item.url;
        });
        frame.open();
    });

    function refreshListRow(box, sourceRow, kind, id) {
        var base = kind === 'project'
            ? window.location.origin + window.location.pathname + '?page=uapm-projects'
            : window.location.origin + window.location.pathname + '?page=uapm-paybox-services';
        return fetch(base, {credentials:'same-origin'})
            .then(function(r){return r.text();})
            .then(function(html){
                var doc = new DOMParser().parseFromString(html,'text/html');
                var selector = kind === 'project' ? '.uapm-table tbody tr' : '.upb-wrap table tbody tr';
                var rows = Array.prototype.slice.call(doc.querySelectorAll(selector));
                var fresh = rows.find(function(tr){
                    var a = tr.querySelector('a[href*="' + (kind === 'project' ? 'edit_project=' : 'action=edit') + '"]');
                    if (!a) return false;
                    var match = kind === 'project'
                        ? a.href.match(/[?&]edit_project=(\d+)/)
                        : a.href.match(/[?&]id=(\d+)/);
                    return match && match[1] === String(id);
                });
                if (fresh && sourceRow.parentNode) sourceRow.parentNode.replaceChild(fresh.cloneNode(true), sourceRow);
            })
            .catch(function(){});
    }

    document.addEventListener('click', function(e){
        var aiButton = e.target.closest('#uapm-ai-generate-marketing');
        if (!aiButton) return;
        e.preventDefault();
        var form = aiButton.closest('form');
        var box = aiButton.closest('.uapm-inline-editor') || aiButton.closest('.uapm-form');
        if (!form || !box || aiButton.disabled) return;
        var progress = box.querySelector('#uapm-ai-analysis-progress');
        var bar = box.querySelector('#uapm-ai-analysis-bar');
        var message = box.querySelector('#uapm-ai-analysis-message');
        progress.querySelectorAll('.notice').forEach(function(node){ node.remove(); });
        bar.classList.remove('uapm-ai-progress-error');
        var startNonce = form.querySelector('[name="uapm_ai_nonce"]');
        var statusNonce = form.querySelector('[name="uapm_ai_status_nonce"]');
        var projectId = form.querySelector('[name="project_id"]');
        if (!startNonce || !statusNonce || !projectId) {
            addMessage(box, 'Не знайдено дані безпеки або ID проєкту для AI-аналізу.', 'error');
            return;
        }
        progress.style.display = 'block';
        bar.value = 2;
        message.textContent = 'Запуск аналізу…';
        aiButton.disabled = true;
        var originalText = aiButton.textContent;
        aiButton.textContent = 'Аналіз триває…';
        var startData = new FormData();
        startData.append('action', 'uapm_start_ai_marketing');
        startData.append('project_id', projectId.value);
        startData.append('uapm_ai_nonce', startNonce.value);
        fetch(ajaxurl, {method:'POST', credentials:'same-origin', body:startData})
            .then(function(r){return r.json();})
            .then(function(res){
                if (!res.success) throw new Error(res.data && res.data.message ? res.data.message : 'Не вдалося запустити AI-аналіз.');
                var jobId = res.data.job_id;
                function poll(){
                    var pollData = new FormData();
                    pollData.append('action', 'uapm_poll_ai_marketing');
                    pollData.append('nonce', statusNonce.value);
                    pollData.append('job_id', jobId);
                    fetch(ajaxurl, {method:'POST', credentials:'same-origin', body:pollData})
                        .then(function(r){return r.json();})
                        .then(function(status){
                            if (!status.success) throw new Error(status.data && status.data.message ? status.data.message : 'Не вдалося отримати стан аналізу.');
                            var state = status.data;
                            bar.value = Math.max(0, Math.min(100, parseInt(state.progress || 0, 10)));
                            message.textContent = state.message || 'Аналіз триває…';
                            if (state.status === 'queued' || state.status === 'running') {
                                window.setTimeout(poll, 1200);
                                return;
                            }
                            aiButton.disabled = false;
                            aiButton.textContent = originalText;
                            if (state.status === 'completed') {
                                Object.keys(state.fields || {}).forEach(function(key){
                                    var field = form.querySelector('[name="project[' + key + ']"]');
                                    if (field) {
                                        field.value = state.fields[key];
                                        field.dispatchEvent(new Event('input', {bubbles:true}));
                                        field.dispatchEvent(new Event('change', {bubbles:true}));
                                    }
                                    if (key === 'product_description' && window.tinymce && tinymce.get('uapm_product_description_editor')) {
                                        tinymce.get('uapm_product_description_editor').setContent(state.fields[key] || '');
                                    }
                                });
                                progress.querySelectorAll('.notice').forEach(function(node){ node.remove(); });
                                var result = document.createElement('p');
                                result.className = 'notice notice-success';
                                result.style.padding = '8px 12px';
                                result.textContent = state.message || 'AI-аналіз завершено.';
                                progress.appendChild(result);
                            } else {
                                progress.querySelectorAll('.notice').forEach(function(node){ node.remove(); });
                                var error = document.createElement('p');
                                error.className = 'notice notice-error';
                                error.style.padding = '8px 12px';
                                error.textContent = state.message || state.error || 'AI-аналіз завершився помилкою.';
                                progress.appendChild(error);
                            }
                        })
                        .catch(function(err){
                            aiButton.disabled = false;
                            aiButton.textContent = originalText;
                            message.textContent = 'Помилка: ' + (err.message || err);
                            bar.classList.add('uapm-ai-progress-error');
                        });
                }
                poll();
            })
            .catch(function(err){
                aiButton.disabled = false;
                aiButton.textContent = originalText;
                message.textContent = 'Помилка: ' + (err.message || err);
            });
    });

    document.addEventListener('click', function(e){
        var uploadButton = e.target.closest('.uapm-upload-project-screenshots');
        if (!uploadButton) return;
        e.preventDefault();
        var form = uploadButton.closest('form');
        if (!form || uploadButton.disabled) return;
        var data = new FormData(form);
        data.set('action', 'uapm_upload_project_screenshots');
        uploadButton.disabled = true;
        var oldText = uploadButton.textContent;
        uploadButton.textContent = 'Завантаження…';
        fetch(form.action, {method:'POST', body:data, credentials:'same-origin', redirect:'follow'})
            .then(function(response){
                var url = new URL(response.url || form.action, window.location.href);
                var message = url.searchParams.get('uapm_message');
                if (!response.ok || url.searchParams.get('uapm_notice') === 'error') {
                    throw new Error(message || 'Не вдалося завантажити скриншоти в GitHub.');
                }
                if (url.searchParams.get('uapm_notice') !== 'success') {
                    throw new Error('Сервер не підтвердив завантаження скриншотів.');
                }
                addMessage(form.closest('.uapm-inline-editor') || form.closest('.uapm-form'), message || 'Скриншоти завантажено в GitHub.', 'success');
            })
            .catch(function(error){
                addMessage(form.closest('.uapm-inline-editor') || form.closest('.uapm-form'), error.message, 'error');
            })
            .finally(function(){ uploadButton.disabled = false; uploadButton.textContent = oldText; });
    });

    document.addEventListener('submit', function(e){
        var form = e.target;
        if (!form || !form.classList.contains('uapm-project-main-form')) return;
        var invalid = Array.prototype.slice.call(form.querySelectorAll('input,select,textarea')).filter(function(field){
            if (field.disabled || field.type === 'hidden' || field.closest('[style*="display:none"]')) return false;
            return field.willValidate && !field.checkValidity();
        });
        if (!invalid.length) return;
        e.preventDefault();
        invalid.forEach(markInvalidField);
        var summary = form.querySelector('.uapm-validation-summary');
        if (!summary) {
            summary = document.createElement('div');
            summary.className = 'notice notice-error uapm-validation-summary';
            form.insertBefore(summary, form.firstChild);
        }
        summary.textContent = 'Перевірте поля, позначені червоною рамкою. Помилок: ' + invalid.length + '.';
        invalid[0].scrollIntoView({behavior:'smooth',block:'center'});
        if (typeof invalid[0].focus === 'function') invalid[0].focus({preventScroll:true});
    });

    document.addEventListener('submit', function(e){
        var form = e.target;
        var box = form.closest('.uapm-inline-editor');
        if (!box) return;
        var action = form.querySelector('input[name="action"]');
        if (!action) return;
        var kind = box.dataset.kind;
        var isProject = kind === 'project' && action.value === 'uapm_save_project';
        var isPaybox = kind === 'paybox' && action.value === 'uapm_upb_save_service';
        if (!isProject && !isPaybox) return;

        e.preventDefault();
        var invalidFields = Array.prototype.slice.call(form.querySelectorAll('input,select,textarea')).filter(function(field){
            if (field.disabled || field.type === 'hidden' || (field.closest('[style*="display:none"]'))) return false;
            return field.willValidate && !field.checkValidity();
        });
        if (invalidFields.length) {
            invalidFields.forEach(markInvalidField);
            addMessage(box, 'Перевірте обов’язкові поля та формат значень. Підсвічено всі помилки.', 'error');
            invalidFields[0].scrollIntoView({behavior:'smooth',block:'center'});
            if (typeof invalidFields[0].focus === 'function') invalidFields[0].focus({preventScroll:true});
            return;
        }
        var button = form.querySelector('[type="submit"]');
        if (button) { button.disabled = true; button.dataset.oldText = button.textContent; button.textContent = 'Збереження…'; }
        var data = new FormData(form);
        fetch(form.action, {method:'POST',body:data,credentials:'same-origin',redirect:'follow',headers:{'X-Requested-With':'XMLHttpRequest'}})
            .then(function(response){
                if (isProject) {
                    return response.text().then(function(raw){
                        var payload = null;
                        try { payload = JSON.parse(raw); } catch(parseError) {}
                        if (!response.ok || !payload || !payload.success) {
                            var message = payload && payload.data && payload.data.message
                                ? payload.data.message
                                : (raw && raw.replace(/<[^>]*>/g, ' ').replace(/\\s+/g, ' ').trim().slice(0, 280))
                                    || 'Сервер не підтвердив збереження. Оновіть форму та повторіть спробу.';
                            throw new Error(message + ' (HTTP ' + response.status + ')');
                        }
                        return payload;
                    });
                }
                var finalUrl = response.url || '';
                var finalParams = new URL(finalUrl, window.location.href).searchParams;
                var success = finalParams.get('upb_notice') === 'saved' || finalParams.get('pb_saved') === '1';
                if (!response.ok || !success) {
                    var serverMessage = finalParams.get('upb_message');
                    throw new Error(serverMessage || 'Не вдалося зберегти послугу. Перевірте поля.');
                }
                return {success:true};
            }).then(function(payload){
                if (isProject && payload && payload.data) {
                    var pageField = box.querySelector('#uapm-product-page-url');
                    var pageUrl = payload.data.product_page_url || '';
                    if (pageField) {
                        pageField.value = pageUrl;
                        var pageWrap = pageField.parentNode;
                        var pageLink = pageWrap && pageWrap.querySelector('.uapm-generated-page-link');
                        if (pageUrl && pageWrap) {
                            if (!pageLink) {
                                pageLink = document.createElement('p');
                                pageLink.className = 'uapm-generated-page-link';
                                pageWrap.appendChild(pageLink);
                            }
                            pageLink.innerHTML = '';
                            var link = document.createElement('a');
                            link.href = pageUrl;
                            link.target = '_blank';
                            link.rel = 'noopener noreferrer';
                            link.textContent = 'Відкрити сторінку проєкту';
                            pageLink.appendChild(link);
                        } else if (pageLink) pageLink.remove();
                    }
                    var logoField = box.querySelector('#uapm-logo-url');
                    var logoPreview = box.querySelector('#uapm-logo-preview');
                    if (logoField && payload.data.logo_url) logoField.value = payload.data.logo_url;
                    if (logoPreview && payload.data.logo_url) {
                        logoPreview.src = payload.data.logo_url;
                        logoPreview.style.display = '';
                    }
                    var statusLines = [];
                    if (payload.data.github_asset_sync_status) statusLines.push('GitHub: ' + payload.data.github_asset_sync_status);
                    if (payload.data.product_page_generation_status) statusLines.push('Сторінка: ' + payload.data.product_page_generation_status);
                    if (payload.data.project_sync_status) statusLines.push('Автоматизація: ' + payload.data.project_sync_status);
                    if (statusLines.length) {
                        var statusBox = box.querySelector('.uapm-project-sync-status');
                        if (!statusBox) {
                            statusBox = document.createElement('p');
                            statusBox.className = 'uapm-project-sync-status description';
                            box.querySelector('.uapm-project-main-form').appendChild(statusBox);
                        }
                        statusBox.textContent = statusLines.join(' | ');
                    }
                }
                var editorRow = box.closest('tr');
                var sourceRow = editorRow ? editorRow.previousElementSibling : null;
                var id = box.dataset.recordId || (isProject ? (data.get('project_id')||'0') : (data.get('id')||'0'));
                box.querySelectorAll('.uapm-invalid').forEach(function(field){field.classList.remove('uapm-invalid');field.removeAttribute('aria-invalid');});
                box.querySelectorAll('.uapm-field-invalid').forEach(function(field){field.classList.remove('uapm-field-invalid');});
                var saveMessage = payload && payload.data && payload.data.message ? payload.data.message : 'Зміни збережено.';
                if (payload && payload.data && payload.data.warnings && payload.data.warnings.length) {
                    saveMessage += ' Попередження синхронізації: ' + payload.data.warnings.join(' | ');
                }
                addMessage(box, saveMessage, 'success');
                if (button) { button.disabled = false; button.textContent = button.dataset.oldText || 'Зберегти зміни'; }
                if (sourceRow && isProject) {
                    var editorRow = box.closest('.uapm-inline-editor-row');
                    refreshListRow(box, sourceRow, 'project', id).then(function(){
                        window.setTimeout(function(){ if (editorRow && editorRow.parentNode) editorRow.remove(); }, 900);
                    });
                }
            })
            .catch(function(err){
                addMessage(box, err.message + ' Незбережені значення залишено у формі.', 'error');
                if (button) { button.disabled = false; button.textContent = button.dataset.oldText || 'Зберегти'; }
            });
    });
})();
JS;
        wp_add_inline_script('jquery', $inline_edit_js);
    }

    private static function can_manage_projects() {
        return current_user_can('uapm_manage_projects') || current_user_can('manage_options');
    }

    private static function can_manage_payments() {
        return current_user_can('uapm_manage_payments') || current_user_can('manage_options');
    }

    public static function render_breadcrumb($section, $page = '', $section_url = '') {
        echo '<nav class="uapm-breadcrumb" aria-label="Навігація" style="margin:4px 0 10px;font-size:13px;color:#50575e">';
        echo '<a href="' . esc_url(admin_url('admin.php?page=uapm')) . '">UA Project Manager</a>';
        if ($section !== '') {
            echo ' <span aria-hidden="true">/</span> ';
            if ($section_url !== '') {
                echo '<a href="' . esc_url($section_url) . '">' . esc_html($section) . '</a>';
            } else {
                echo '<span>' . esc_html($section) . '</span>';
            }
        }
        if ($page !== '') {
            echo ' <span aria-hidden="true">/</span> <strong>' . esc_html($page) . '</strong>';
        }
        echo '</nav>';
    }

    public static function plugin_version_label() {
        if (defined('UAPM_FILE') && is_readable(UAPM_FILE)) {
            $headers = get_file_data(UAPM_FILE, array('Version' => 'Version'));
            if (!empty($headers['Version'])) return sanitize_text_field($headers['Version']);
        }
        return defined('UAPM_VERSION') ? sanitize_text_field(UAPM_VERSION) : '';
    }

    private static function github_project_version($project) {
        $repository = trim((string) ($project->github_repository ?? ''));
        if (class_exists('UAPM_GitHub')) {
            $repository = UAPM_GitHub::normalize_repository($repository);
            if (is_wp_error($repository)) return '';
        } else {
            $repository = preg_replace('#^https?://github\\.com/#i', '', $repository);
            $repository = trim(preg_replace('/\\.git$/i', '', $repository), '/');
        }
        if (!preg_match('~^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$~', $repository)) return '';
        $cache_key = 'uapm_project_latest_version_' . md5($repository);
        $cached = get_transient($cache_key);
        if (is_string($cached)) return $cached;
        $response = wp_remote_get('https://api.github.com/repos/' . $repository . '/releases/latest', array(
            'timeout' => 12,
            'redirection' => 2,
            'headers' => array('Accept' => 'application/vnd.github+json', 'User-Agent' => 'UA-Project-Manager-Version'),
        ));
        if (is_wp_error($response) || 200 !== (int) wp_remote_retrieve_response_code($response)) {
            set_transient($cache_key, '', 10 * MINUTE_IN_SECONDS);
            return '';
        }
        $data = json_decode(wp_remote_retrieve_body($response), true);
        $tag = is_array($data) && !empty($data['tag_name']) ? sanitize_text_field($data['tag_name']) : '';
        $version = preg_replace('/^v/i', '', $tag);
        set_transient($cache_key, $version, 30 * MINUTE_IN_SECONDS);
        return $version;
    }

    private static function header($title, $description = '', $section = '') {
        echo '<div class="wrap uapm-wrap">';
        if ($section !== '') {
            self::render_breadcrumb($section, $title);
        }
        echo '<div class="uapm-header">';
        echo '<div class="uapm-brand">UA Project Manager <span>v' . esc_html(self::plugin_version_label()) . '</span></div>';
        echo '<nav class="uapm-quick-nav" aria-label="' . esc_attr(self::t('Швидке меню', 'Quick menu')) . '">';
        $nav_items = array(
            'uapm'                => self::t('Головна', 'Home'),
            'uapm-projects'       => self::t('Проєкти', 'Projects'),
            'uapm-project-report' => self::t('Звіт про проєкти', 'Report'),
            'uapm-tasks'          => self::t('Завдання', 'Tasks'),
            'uapm-import'         => self::t('Імпорт', 'Import'),
            'uapm-export'         => self::t('Експорт CSV', 'Export CSV'),
        );
        foreach ($nav_items as $page_slug => $nav_label) {
            if (($page_slug === 'uapm-payments' && !self::can_manage_payments()) || (in_array($page_slug, array('uapm-import', 'uapm-export'), true) && !current_user_can('uapm_manage_settings') && !current_user_can('manage_options'))) { continue; }
            echo '<a href="' . esc_url(admin_url('admin.php?page=' . rawurlencode(sanitize_key($page_slug)))) . '">' . esc_html($nav_label) . '</a>';
        }
        echo '</nav>';
        echo '<h1>' . esc_html($title) . '</h1>';

        if ($description) {
            echo '<p>' . esc_html($description) . '</p>';
        }

        echo '</div>';

        self::display_notice();
    }

    private static function footer() {
        echo '</div>';
    }

    private static function display_notice() {
        if (empty($_GET['uapm_notice'])) {
            return;
        }

        $type = sanitize_key(wp_unslash($_GET['uapm_notice']));
        $message = isset($_GET['uapm_message'])
            ? sanitize_text_field(rawurldecode(wp_unslash($_GET['uapm_message'])))
            : '';

        if (!in_array($type, array('success', 'error', 'warning'), true) || !$message) {
            return;
        }

        echo '<div class="uapm-notice ' . esc_attr($type) . '">';
        echo esc_html($message);
        echo '</div>';
    }

    public static function render_dashboard() {
        if (!self::can_manage_projects()) {
            wp_die(esc_html(self::t('У вас немає доступу до цієї сторінки.', 'You do not have permission to access this page.')));
        }

        self::header(
            self::t('Головна сторінка', 'Dashboard'),
            self::t('Керування проєктами, релізами, рекламними матеріалами та інтеграціями.', 'Manage projects, releases, promotional materials and integrations.')
        );

        $projects_total = UAPM_Projects::count();
        $projects_active = UAPM_Projects::count(array('status' => 'active'));
        $projects_development = UAPM_Projects::count(array('status' => 'development'));

        echo '<div class="uapm-grid">';

        self::stat_card(self::t('Усі проєкти', 'All projects'), $projects_total);
        self::stat_card(self::t('Активні проєкти', 'Active projects'), $projects_active);
        self::stat_card(self::t('У розробці', 'In development'), $projects_development);

        echo '</div>';

        echo '<div class="uapm-grid">';

        echo '<div class="uapm-card">';
        echo '<h2>' . esc_html(self::t('Проєкти', 'Projects')) . '</h2>';
        echo '<p class="uapm-muted">' . esc_html(self::t('Створення, редагування та супровід ваших продуктів і застосунків.', 'Create and manage your products and applications.')) . '</p>';
        echo '<a class="button button-primary" href="' . esc_url(admin_url('admin.php?page=uapm-projects')) . '">' . esc_html(self::t('Відкрити проєкти', 'Open projects')) . '</a> ';
        echo '<a class="button" href="' . esc_url(admin_url('admin.php?page=uapm-project-report')) . '">' . esc_html(self::t('Звіт про проєкти', 'Projects report')) . '</a>';
        echo '</div>';
        echo '<div class="uapm-card">';
        echo '<h2>' . esc_html(self::t('Pay Box та інтеграції', 'Pay Box & Integrations')) . '</h2>';
        echo '<p class="uapm-muted">' . esc_html(self::t('Централізовані налаштування Freemius, тарифів і перевірки PRO-доступу для плагінів.', 'Central Freemius, plan and PRO access verification settings for plugins.')) . '</p>';
        echo '<a class="button button-primary" href="' . esc_url(admin_url('admin.php?page=uapm-paybox-services')) . '">' . esc_html(self::t('Відкрити послуги Pay Box', 'Open Pay Box services')) . '</a>';
        echo '</div>';

        echo '</div>';

        echo '<h2 class="uapm-section-title">' . esc_html(self::t('Останні проєкти', 'Latest projects')) . '</h2>';

        $latest = UAPM_Projects::get_all(array('limit' => 5));
        self::render_projects_table($latest, false);

        self::footer();
    }

    private static function stat_card($label, $number) {
        echo '<div class="uapm-card">';
        echo '<div class="uapm-muted">' . esc_html($label) . '</div>';
        echo '<div class="uapm-number">' . esc_html(number_format_i18n((int) $number)) . '</div>';
        echo '</div>';
    }

    public static function render_projects() {
        if (!self::can_manage_projects()) {
            wp_die(esc_html(self::t('У вас немає доступу до цієї сторінки.', 'You do not have permission to access this page.')));
        }

        $edit_id = isset($_GET['edit_project']) ? absint($_GET['edit_project']) : 0;
        $project = $edit_id ? UAPM_Projects::get($edit_id) : null;
        self::header(
            $edit_id ? self::t('Редагувати проєкт', 'Edit project') : self::t('Проєкти', 'Projects'),
            self::t('Керування проєктами, оплатами, кнопками завантаження, рекламою та посиланнями.', 'Manage projects, payments, download buttons, ads and links.'),
            self::t('Проєкти', 'Projects')
        );

        if ($edit_id && !$project) {
            echo '<div class="notice notice-error"><p>' . esc_html(self::t('Проєкт не знайдено.', 'Project not found.')) . '</p></div>';
        }

        if (!empty($_GET['uacc_msg'])) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html(sanitize_text_field(wp_unslash($_GET['uacc_msg']))) . '</p></div>';
        }
        if (!empty($_GET['pb_saved'])) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html(self::t('Налаштування оплати Pay Box та Приват Конверту збережено.', 'Pay Box and Privat Konvert payment settings saved.')) . '</p></div>';
        }
        if (!empty($_GET['ai_generated'])) {
            echo '<div class="notice notice-success is-dismissible"><p>AI проаналізував код GitHub (' . absint($_GET['ai_files'] ?? 0) . ' файлів) і створив опис, переваги PRO та рекламний шаблон. Перевірте й відредагуйте результат перед публікацією.</p></div>';
        }
        if (!empty($_GET['ai_error'])) {
            echo '<div class="notice notice-error is-dismissible"><p>AI-аналіз: ' . esc_html(sanitize_text_field(wp_unslash($_GET['ai_error']))) . '</p></div>';
        }

        if ($edit_id) {
            self::render_project_form($project);
        } else {
            echo '<p><button type="button" class="button button-primary" id="uapm-show-project-form">' . esc_html(self::t('Створити проєкт', 'Create project')) . '</button> ';
            echo '<a class="button" href="' . esc_url(admin_url('admin.php?page=uapm-project-report')) . '">' . esc_html(self::t('Звіт про проєкти', 'Projects report')) . '</a></p>';
            echo '<div id="uapm-new-project-form" style="display:none">';
            self::render_project_form(null);
            echo '</div>';
            echo '<script>(function(){var b=document.getElementById("uapm-show-project-form"),w=document.getElementById("uapm-new-project-form");if(b&&w)b.addEventListener("click",function(){w.style.display="block";b.style.display="none";w.scrollIntoView({behavior:"smooth",block:"start"});});})();</script>';
        }

        $search = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';
        $status_filter = isset($_GET['status']) ? sanitize_key(wp_unslash($_GET['status'])) : '';
        if (!in_array($status_filter, array('', 'active', 'archived'), true)) $status_filter = '';
        $orderby = isset($_GET['orderby']) ? sanitize_key(wp_unslash($_GET['orderby'])) : 'name';
        $order = (isset($_GET['order']) && strtoupper(wp_unslash($_GET['order'])) === 'DESC') ? 'DESC' : 'ASC';

        $projects = UAPM_Projects::get_all(array(
            'search' => $search,
            'status' => $status_filter,
            'limit' => 200,
            'orderby' => $orderby,
            'order' => $order,
        ));

        echo '<h2 class="uapm-section-title">' . esc_html(self::t('Список проєктів', 'Projects list')) . '</h2>';

        echo '<form method="get" action="' . esc_url(admin_url('admin.php')) . '" style="margin:15px 0">';
        echo '<input type="hidden" name="page" value="uapm-projects">';
        echo '<input type="hidden" name="orderby" value="' . esc_attr($orderby) . '">';
        echo '<input type="hidden" name="order" value="' . esc_attr($order) . '">';
        echo '<input type="search" name="s" value="' . esc_attr($search) . '" placeholder="' . esc_attr(self::t('Пошук проєктів...', 'Search projects...')) . '"> ';
        echo '<select name="status"><option value="" ' . selected($status_filter, '', false) . '>Усі проєкти</option><option value="active" ' . selected($status_filter, 'active', false) . '>Активні</option><option value="archived" ' . selected($status_filter, 'archived', false) . '>Архів</option></select>';
        echo ' <button class="button">' . esc_html(self::t('Знайти', 'Find')) . '</button>';
        echo '</form>';

        self::render_projects_table($projects, true, $orderby, $order);

        self::footer();
    }

    private static function email_template_options() {
        if (function_exists('UAPM\\WebFinder\\cmsf_sync_project_templates')) {
            \\UAPM\\WebFinder\\cmsf_sync_project_templates();
        }
        global $wpdb;
        $out = array();
        $cmsf_tpl = $wpdb->prefix . 'cmsf_templates';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($cmsf_tpl))) === $cmsf_tpl) {
            $rows = $wpdb->get_results("SELECT id, name FROM {$cmsf_tpl} ORDER BY name ASC");
            foreach ((array) $rows as $r) {
                $out[(int) $r->id] = $r->name;
            }
        }
        return $out;
    }

    private static function render_project_form($project = null) {
        $is_edit = is_object($project);
        $project_id = $is_edit ? absint($project->id) : 0;
        $value = static function ($key, $default = '') use ($project) {
            return $project && isset($project->{$key}) ? $project->{$key} : $default;
        };

        $wporg_url = $project_id ? (string) UAPM_Projects::get_meta($project_id, 'wporg_url', '') : '';
        $tpl_id    = $project_id ? absint(UAPM_Projects::get_meta($project_id, 'email_template_id', 0)) : 0;
        $tpl_opts  = self::email_template_options();
        $pro_benefits = $project_id ? (string) UAPM_Projects::get_meta($project_id, 'pro_benefits', '') : '';
        $product_description = $project_id ? (string) UAPM_Projects::get_meta($project_id, 'product_description', '') : '';
        $promo_short = $project_id ? (string) UAPM_Projects::get_meta($project_id, 'promo_short', '') : '';
        $mailing_text = $project_id ? (string) UAPM_Projects::get_meta($project_id, 'mailing_text', '') : '';
        $mailing_subject = $project_id ? (string) UAPM_Projects::get_meta($project_id, 'mailing_subject', '') : '';
        $promo_title = $project_id ? (string) UAPM_Projects::get_meta($project_id, 'promo_title', '') : '';
        $pro_benefits_en = $project_id ? (string) UAPM_Projects::get_meta($project_id, 'pro_benefits_en', '') : '';
        $mailing_text_en = $project_id ? (string) UAPM_Projects::get_meta($project_id, 'mailing_text_en', '') : '';
        $mailing_subject_en = $project_id ? (string) UAPM_Projects::get_meta($project_id, 'mailing_subject_en', '') : '';
        $promo_title_en = $project_id ? (string) UAPM_Projects::get_meta($project_id, 'promo_title_en', '') : '';
        $page_slug = $project_id ? (string) UAPM_Projects::get_meta($project_id, 'product_page_slug', $value('slug')) : $value('slug');
        $description_shortcode = $project_id ? '[uapm_project_description id="' . $project_id . '"]' : '';

        echo '<div class="uapm-form">';
        echo '<div style="display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap"><h2>' . esc_html($is_edit ? self::t('Редагувати проєкт', 'Edit project') : self::t('Додати проєкт', 'Add project')) . '</h2>';
        if ($is_edit) {
            echo '<div class="uapm-shortcode-copy"><code id="uapm-project-description-shortcode">' . esc_html($description_shortcode) . '</code> <button type="button" class="button" id="uapm-copy-project-description">Скопіювати шорткод</button></div>';
        }
        echo '</div>';

        echo '<form class="uapm-project-main-form" novalidate method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="uapm_save_project">';

        if ($is_edit) {
            echo '<input type="hidden" name="project_id" value="' . esc_attr($project_id) . '">';
        }

        wp_nonce_field('uapm_save_project');
        wp_nonce_field('uapm_generate_project_marketing', 'uapm_ai_nonce');
        wp_nonce_field('uapm_ai_marketing_status', 'uapm_ai_status_nonce');

        self::field('project[name]', self::t('Назва проєкту', 'Project name'), $value('name'), 'text', true);
        self::field('project[slug]', self::t('Системна назва (slug)', 'System slug'), $value('slug'));
        self::field('project[version]', self::t('Версія', 'Version'), $value('version', ''));
        self::field('project[author]', self::t('Автор', 'Author'), $value('author', 'UAServer'));

        echo '<div class="uapm-field">';
        echo '<label for="uapm-project-type">' . esc_html(self::t('Тип проєкту', 'Project type')) . '</label>';
        $known_types = array('wordpress', 'android', 'windows', 'web', 'other');
        $stored_type = (string) $value('project_type', 'wordpress');
        $custom_type = !in_array($stored_type, $known_types, true);
        echo '<select id="uapm-project-type" name="project[project_type]">';

        $types = array(
            'wordpress' => self::t('WordPress-плагін / тема', 'WordPress plugin / theme'),
            'android'   => self::t('Android-застосунок', 'Android app'),
            'windows'   => self::t('Програма для Windows', 'Windows application'),
            'web'       => self::t('Вебсайт / вебсервіс', 'Website / web service'),
            'other'     => self::t('Інший тип', 'Other type'),
        );

        foreach ($types as $key => $label) {
            echo '<option value="' . esc_attr($key) . '" ' . selected($custom_type ? 'custom' : $stored_type, $key, false) . '>' . esc_html($label) . '</option>';
        }
        echo '<option value="custom" ' . selected($custom_type, true, false) . '>' . esc_html(self::t('Власний тип проєкту…', 'Custom project type...')) . '</option>';
        echo '</select></div>';
        echo '<div class="uapm-field" id="uapm-custom-type-wrap"' . ($custom_type ? '' : ' style="display:none"') . '>';
        echo '<label for="uapm-custom-project-type">' . esc_html(self::t('Вкажіть свій тип проєкту', 'Specify custom project type')) . ' <span class="uapm-required-mark" aria-hidden="true">*</span></label>';
        echo '<input type="text" id="uapm-custom-project-type" name="project[custom_project_type]" value="' . esc_attr($custom_type ? ucwords(str_replace(array('-', '_'), ' ', $stored_type)) : '') . '" placeholder="Chrome Extension, Node.js" ' . ($custom_type ? 'required aria-required="true"' : '') . '>';
        echo '</div>';
        echo '<script>(function(){function init(){var s=document.getElementById("uapm-project-type"),w=document.getElementById("uapm-custom-type-wrap");if(s&&w&&!s.dataset.uapmBound){s.dataset.uapmBound="1";s.addEventListener("change",function(){w.style.display=s.value==="custom"?"block":"none";});}}if(document.readyState==="loading"){document.addEventListener("DOMContentLoaded",init);}else{init();}})();</script>';

        echo '<div class="uapm-field">';
        echo '<label for="uapm-project-status">' . esc_html(self::t('Статус', 'Status')) . '</label>';
        echo '<select id="uapm-project-status" name="project[status]">';

        $statuses = array(
            'active'      => self::t('Активний', 'Active'),
            'development' => self::t('У розробці', 'In development'),
            'paused'      => self::t('Призупинений', 'Paused'),
            'archived'    => self::t('Архівний', 'Archived'),
        );

        foreach ($statuses as $key => $label) {
            echo '<option value="' . esc_attr($key) . '" ' . selected($value('status', 'active'), $key, false) . '>' . esc_html($label) . '</option>';
        }

        echo '</select></div>';

        self::field('project[website_url]', self::t('Основний сайт / демо (не сторінка продукту)', 'Main website / demo (not the product page)'), $value('website_url'), 'url');
        self::field('project[github_repository]', self::t('GitHub репозиторій', 'GitHub repository'), $value('github_repository'), 'text', false, '(https?://)?github\\.com/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+(\\.git)?/?|[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+');
        echo '<p class="description">' . esc_html(self::t('Для WordPress-проєкту після збереження посилання автоматично створиться чернетка сторінки продукту з актуальними посиланнями на ZIP останнього релізу.', 'For a WordPress project, saving the repository URL automatically creates a product-page draft with current ZIP links from the latest release.')) . '</p>';
        self::field('project[wporg_url]', self::t('Посилання на WordPress.org', 'WordPress.org URL'), $wporg_url, 'url');
        self::field('project[documentation_url]', self::t('Посилання на документацію', 'Documentation URL'), $value('documentation_url'), 'url');
        self::field('project[product_page_slug]', self::t('Адреса сторінки продукту (аліас)', 'Product page address (slug)'), $page_slug);
        $product_page_url = $project_id ? (string) UAPM_Projects::get_meta($project_id, 'product_page_url', '') : '';
        echo '<div class="uapm-field"><label for="uapm-product-page-url">' . esc_html(self::t('Посилання на сторінку проєкту на сайті (створюється автоматично)', 'Project page on website (generated automatically)')) . '</label><input type="url" id="uapm-product-page-url" class="large-text" readonly value="' . esc_attr($product_page_url) . '" placeholder="З’явиться після синхронізації з GitHub">';
        if ($product_page_url) echo '<p><a href="' . esc_url($product_page_url) . '" target="_blank" rel="noopener noreferrer">Відкрити сторінку проєкту</a></p>';
        if ($project_id) {
            $sync_status = (string) UAPM_Projects::get_meta($project_id, 'project_sync_status', '');
            $page_status = (string) UAPM_Projects::get_meta($project_id, 'product_page_generation_status', '');
            if ($sync_status !== '') echo '<p class="description"><strong>Автоматизація:</strong> ' . esc_html($sync_status) . '</p>';
            if ($page_status !== '') echo '<p class="description"><strong>Сторінка продукту:</strong> ' . esc_html($page_status) . '</p>';
        }
        echo '</div>';


        // Email template link per project
        echo '<div class="uapm-field"><label for="uapm-email-template-id">' . esc_html(self::t('Пов’язаний шаблон листа (для розсилок)', 'Linked Email Template')) . '</label>';
        echo '<select id="uapm-email-template-id" name="project[email_template_id]"><option value="0">— ' . esc_html(self::t('не обрано', 'none')) . ' —</option>';
        foreach ($tpl_opts as $tid => $tname) {
            echo '<option value="' . (int) $tid . '" ' . selected($tpl_id, $tid, false) . '>' . esc_html($tname) . '</option>';
        }
        echo '</select></div>';

        echo '<div class="uapm-field"><label for="uapm-logo-url">' . esc_html(self::t('Логотип проєкту', 'Project logo')) . '</label>';
        echo '<input type="url" id="uapm-logo-url" name="project[logo_url]" value="' . esc_attr($value('logo_url')) . '" placeholder="URL" style="max-width:520px"> ';
        echo '<button type="button" class="button uapm-select-logo">' . esc_html(self::t('Вибрати з медіатеки', 'Select from Media')) . '</button> ';
        echo '<button type="button" class="button uapm-remove-logo"' . ($value('logo_url') ? '' : ' style="display:none"') . '>' . esc_html(self::t('Прибрати', 'Remove')) . '</button>';
        echo '<div style="margin-top:10px"><img id="uapm-logo-preview" src="' . esc_url($value('logo_url')) . '" alt="Logo" style="max-width:120px;max-height:120px;object-fit:contain;' . ($value('logo_url') ? '' : 'display:none;') . '"></div></div>';

        if ($is_edit) {
            $asset_status = (string) UAPM_Projects::get_meta($project_id, 'github_asset_sync_status', '');
            $screenshot_status = (string) UAPM_Projects::get_meta($project_id, 'github_screenshots_sync_status', '');
            echo '<div class="uapm-field" style="padding:12px;border:1px solid #dcdcde;margin:12px 0">';
            echo '<strong>Скріншоти продукту</strong>';
            echo '<p class="description">Виберіть реальні знімки інтерфейсу з медіатеки WordPress і завантажте їх у GitHub. Після цього вони автоматично з’являться на сторінці продукту.</p>';
            echo '<div class="uapm-screenshot-ids"></div>';
            echo '<button type="button" class="button uapm-select-project-screenshots">Вибрати скриншоти</button> ';
            echo '<span class="uapm-selected-screenshot-count">Нічого не вибрано</span> ';
            wp_nonce_field('uapm_upload_project_screenshots_' . $project_id, 'uapm_screenshot_nonce');
            echo '<button type="button" class="button button-secondary uapm-upload-project-screenshots">Завантажити вибрані в GitHub</button>';
            if ($asset_status !== '') echo '<p><strong>GitHub:</strong> ' . esc_html($asset_status) . '</p>';
            if ($screenshot_status !== '') echo '<p><strong>Скріншоти:</strong> ' . esc_html($screenshot_status) . '</p>';
            $gallery = do_shortcode('[uapm_project_screenshots id="' . absint($project_id) . '"]');
            if ($gallery !== '') echo '<div class="uapm-admin-project-gallery">' . $gallery . '</div>';
            else echo '<p class="description">Реальних скриншотів у GitHub поки не знайдено.</p>';
            echo '</div>';
        }

        echo '<div class="uapm-field">';
        echo '<label for="uapm-project-description">' . esc_html(self::t('Короткий опис проєкту', 'Short project description')) . '</label>';
        echo '<textarea id="uapm-project-description" name="project[description]" rows="3">' . esc_textarea($value('description')) . '</textarea>';
        echo '</div>';

        echo '<div class="uapm-form" style="background:#f8fafc;border:1px solid #dcdcde;padding:16px;margin:14px 0">';
        echo '<h3>Опис продукту та матеріали для просування</h3>';
        echo '<p class="description">Опис відкривається окремим вікном, щоб не займав форму проєкту. Логотип і контакти підтягуються автоматично.</p>';
        echo '<div class="uapm-field"><label>Переваги PRO (по одній на рядок)</label><textarea name="project[pro_benefits]" rows="4" class="large-text">' . esc_textarea($pro_benefits) . '</textarea></div>';
        echo '<div class="uapm-field"><label>Короткий опис для сторінки</label><textarea name="project[promo_short]" rows="3" class="large-text">' . esc_textarea($promo_short) . '</textarea></div>';
        echo '<div class="uapm-field"><label>Готовий текст для розсилки та дошок оголошень</label><textarea name="project[mailing_text]" rows="5" class="large-text">' . esc_textarea($mailing_text) . '</textarea><p class="description">Без емодзі. Використовується як основний текст автоматичного шаблону.</p></div>';
        echo '<div class="uapm-field"><label>Заголовок оголошення / сторінки</label><input type="text" name="project[promo_title]" class="large-text" value="' . esc_attr($promo_title) . '" placeholder="Назва проєкту — коротка перевага"></div>';
        echo '<div class="uapm-field"><label>Тема email-розсилки</label><input type="text" name="project[mailing_subject]" class="large-text" value="' . esc_attr($mailing_subject) . '" placeholder="Назва проєкту — короткий опис"></div>';
        echo '<details class="uapm-field" style="margin:12px 0"><summary><strong>English marketing and mailing fields</strong></summary>';
        echo '<div class="uapm-field"><label>English promotional title</label><input type="text" name="project[promo_title_en]" class="large-text" value="' . esc_attr($promo_title_en) . '"></div>';
        echo '<div class="uapm-field"><label>English email subject</label><input type="text" name="project[mailing_subject_en]" class="large-text" value="' . esc_attr($mailing_subject_en) . '"></div>';
        echo '<div class="uapm-field"><label>English mailing text</label><textarea name="project[mailing_text_en]" rows="5" class="large-text">' . esc_textarea($mailing_text_en) . '</textarea></div>';
        echo '<div class="uapm-field"><label>PRO benefits in English (one per line)</label><textarea name="project[pro_benefits_en]" rows="4" class="large-text">' . esc_textarea($pro_benefits_en) . '</textarea></div>';
        echo '</details>';
        echo '<button type="button" class="button button-secondary" id="uapm-open-product-description">Опис</button> ';
        if ($is_edit) {
            echo '<button type="button" class="button button-secondary" id="uapm-ai-generate-marketing">Проаналізувати код GitHub і створити опис за допомогою AI</button>';
            echo '<div id="uapm-ai-analysis-progress" style="display:none;margin:12px 0;padding:12px;border:1px solid #c3c4c7;border-radius:6px;background:#f8fafc"><progress id="uapm-ai-analysis-bar" max="100" value="0" style="display:block;width:100%;height:18px"></progress><p id="uapm-ai-analysis-message" role="status" aria-live="polite" style="margin:8px 0 0">Підготовка…</p></div>';
            echo '<p class="description">AI аналізує репозиторій, а потім заповнює опис, переваги PRO та рекламний текст. Потрібен OpenAI API key у Налаштуваннях.</p>';
        } else {
            echo '<button type="button" class="button" disabled>AI-аналіз доступний після збереження проєкту</button>';
        }
        echo '<div id="uapm-product-description-modal" style="display:none;position:fixed;inset:5vh 4vw;z-index:100100;background:#fff;border:1px solid #8c8f94;border-radius:10px;box-shadow:0 20px 80px rgba(0,0,0,.3);padding:22px;overflow:auto">';
        echo '<div style="display:flex;justify-content:space-between;align-items:center"><h2>Опис продукту</h2><button type="button" class="button" id="uapm-close-product-description">Закрити</button></div>';
        echo '<div class="uapm-description-dynamic-fields" style="display:flex;flex-wrap:wrap;gap:6px;margin:12px 0"><strong style="width:100%">Динамічні блоки — вставити в позицію курсора:</strong>';
        foreach (array('Логотип' => 'logo', 'Назва' => 'title', 'Короткий опис' => 'short', 'Переваги PRO' => 'pro_benefits', 'Ціна' => 'price', 'Кнопка придбання' => 'buy_button', 'Завантажити Free' => 'free_download', 'Завантажити PRO' => 'pro_download', 'Контакти' => 'contacts') as $label => $field) {
            echo '<button type="button" class="button" draggable="true" title="Перетягніть у редактор або натисніть" data-uapm-insert="' . esc_attr('[uapm_project_field id="' . $project_id . '" field="' . $field . '"]') . '">' . esc_html($label) . '</button>';
        }
        echo '</div>';
        if (function_exists('wp_enqueue_editor')) wp_enqueue_editor();
        wp_editor($product_description, 'uapm_product_description_editor', array('textarea_name' => 'project[product_description]', 'textarea_rows' => 14, 'media_buttons' => true, 'teeny' => false, 'quicktags' => true));
        echo '<p><button type="button" class="button" id="uapm-preview-product-description">Попередній перегляд</button> <button type="button" class="button button-primary" id="uapm-save-product-description-modal">Зберегти опис</button></p>';
        echo '<iframe id="uapm-product-description-preview" sandbox="" title="Попередній перегляд опису" style="display:none;width:100%;height:420px;border:1px solid #dcdcde;margin-top:15px;background:#fff"></iframe>';
        echo '</div></div>';
        echo '<script>(function(){var modal=document.getElementById("uapm-product-description-modal"),open=document.getElementById("uapm-open-product-description"),close=document.getElementById("uapm-close-product-description"),save=document.getElementById("uapm-save-product-description-modal"),preview=document.getElementById("uapm-preview-product-description"),pane=document.getElementById("uapm-product-description-preview"),copy=document.getElementById("uapm-copy-project-description"),shortcode=document.getElementById("uapm-project-description-shortcode");function value(){if(window.tinymce&&tinymce.get("uapm_product_description_editor"))return tinymce.get("uapm_product_description_editor").getContent();var t=document.getElementById("uapm_product_description_editor");return t?t.value:"";}if(copy&&shortcode)copy.addEventListener("click",function(){var v=shortcode.textContent;if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(v);return;}var t=document.createElement("textarea");t.value=v;document.body.appendChild(t);t.select();try{document.execCommand("copy");}finally{t.remove();}});document.querySelectorAll("[data-uapm-insert]").forEach(function(btn){btn.addEventListener("click",function(){var code=btn.getAttribute("data-uapm-insert");if(window.tinymce&&tinymce.get("uapm_product_description_editor")){tinymce.get("uapm_product_description_editor").execCommand("mceInsertContent",false,code);return;}var area=document.getElementById("uapm_product_description_editor");if(area){var a=area.selectionStart,b=area.selectionEnd;area.value=area.value.slice(0,a)+code+area.value.slice(b);area.selectionStart=area.selectionEnd=a+code.length;area.focus();}});btn.addEventListener("dragstart",function(e){e.dataTransfer.setData("text/plain",btn.getAttribute("data-uapm-insert"));e.dataTransfer.effectAllowed="copy";});});function bindEditorDrop(){if(!window.tinymce)return;var ed=tinymce.get("uapm_product_description_editor");if(ed&&!ed._uapmDropBound){ed._uapmDropBound=true;ed.on("dragover",function(e){e.preventDefault();});ed.on("drop",function(e){var code=e.dataTransfer&&e.dataTransfer.getData("text/plain");if(code&&code.indexOf("[uapm_project_field")===0){e.preventDefault();ed.selection.setContent(code);}});}}if(open&&modal)open.addEventListener("click",function(){modal.style.display="block";if(window.wp&&wp.editor&&(!window.tinymce||!tinymce.get("uapm_product_description_editor"))){wp.editor.initialize("uapm_product_description_editor",{tinymce:{wpautop:true,toolbar1:"formatselect,bold,italic,bullist,numlist,link,unlink,undo,redo",toolbar2:"alignleft,aligncenter,alignright,removeformat"},quicktags:true,mediaButtons:true});}window.setTimeout(bindEditorDrop,250);});if(close&&modal)close.addEventListener("click",function(){modal.style.display="none";});if(save&&modal)save.addEventListener("click",async function(){var projectId=' . absint($project_id) . ';if(!projectId){modal.style.display="none";return;}var data=new FormData();data.append("action","uapm_save_product_description");data.append("nonce","' . esc_js(wp_create_nonce('uapm_save_product_description')) . '");data.append("project_id",String(projectId));data.append("content",value());save.disabled=true;try{var response=await fetch(ajaxurl,{method:"POST",credentials:"same-origin",body:data});var result=await response.json();if(!response.ok||!result.success)throw new Error(result.data&&result.data.message?result.data.message:"Не вдалося зберегти опис.");modal.style.display="none";}catch(error){window.alert(error.message||error);}finally{save.disabled=false;}});if(preview&&pane)preview.addEventListener("click",async function(){var data=new FormData();data.append("action","uapm_preview_product_description");data.append("nonce","' . esc_js(wp_create_nonce('uapm_preview_product_description')) . '");data.append("project_id","' . absint($project_id) . '");data.append("content",value());try{var response=await fetch(ajaxurl,{method:"POST",credentials:"same-origin",body:data});var result=await response.json();if(!response.ok||!result.success)throw new Error(result.data&&result.data.message?result.data.message:"Не вдалося створити попередній перегляд.");pane.srcdoc="<!doctype html><html><head><meta charset=utf-8><style>body{font:16px/1.65 Arial,sans-serif;padding:24px;color:#202124}img{max-width:100%;height:auto}a{color:#2563eb}</style></head><body>"+result.data.html+"</body></html>";}catch(error){pane.srcdoc="<!doctype html><html><body style=\"font:16px Arial;padding:24px\">"+String(error.message||error)+"</body></html>";}pane.style.display="block";});})();</script>';

        // Рекламні параметри проєкту
        $display = class_exists('UAPM_Advertising') ? UAPM_Advertising::get_project_extras($project_id) : array();
        echo '<hr><h3>' . esc_html(self::t('Відображення проєкту та реклама', 'Project Display & Advertising')) . '</h3>';
        echo '<div class="uapm-field"><label for="uapm-all-projects-url">' . esc_html(self::t('Посилання «Всі проєкти»', 'All Projects URL')) . '</label><input type="url" id="uapm-all-projects-url" name="project[all_projects_url]" value="' . esc_attr(!empty($display['all_projects_url']) ? $display['all_projects_url'] : 'https://uaserver.pp.ua/') . '" placeholder="https://uaserver.pp.ua/"><label class="uapm-inline-check"><input type="checkbox" name="project[all_projects_visible]" value="1" ' . checked(!empty($display['all_projects_visible']), true, false) . '> ' . esc_html(self::t('Відображати посилання у плагіні / додатку', 'Show link in plugin / app')) . '</label></div>';
        echo '<div class="uapm-field"><label for="uapm-project-banner-html">' . esc_html(self::t('HTML банер для цього проєкту', 'Project HTML Banner')) . '</label><textarea id="uapm-project-banner-html" name="project[project_banner_html]" rows="4" class="large-text code">' . esc_textarea($display['project_banner_html'] ?? '') . '</textarea><input type="hidden" name="project[project_banner_visible]" value="0"><label class="uapm-inline-check"><input type="checkbox" name="project[project_banner_visible]" value="1" ' . checked(!empty($display['project_banner_visible']) || empty($display['project_banner_html']), true, false) . '> ' . esc_html(self::t('Відображати банер у плагіні / додатку', 'Display banner in plugin / app')) . '</label></div>';
        if (!empty($display['project_banner_html'])) {
            echo '<div style="margin-bottom:12px;padding:10px;background:#f8fafc;border:1px dashed #c3c4c7;border-radius:6px;"><strong>' . esc_html(self::t('Перегляд банера:', 'Banner preview:')) . '</strong><div style="margin-top:6px;">' . wp_kses_post($display['project_banner_html']) . '</div></div>';
        }
        echo '<div class="uapm-field"><label class="uapm-inline-check"><input type="checkbox" name="project[ads_available]" value="1" ' . checked(!empty($display['ads_available']), true, false) . '> ' . esc_html(self::t('Доступний для розміщення реклами', 'Available for advertising')) . '</label></div>';
        $adsense_settings = class_exists('UAPM_Advertising') ? UAPM_Advertising::get_adsense_settings() : array('enabled'=>0,'publisher_id'=>'');
        $is_android_project = class_exists('UAPM_Advertising') ? !UAPM_Advertising::supports_adsense_project($value('project_type', '')) : true;
        echo '<div class="uapm-field"><label class="uapm-inline-check"><input type="checkbox" name="project[adsense_enabled]" value="1" ' . checked(!empty($display['adsense_enabled']), true, false) . ' ' . disabled(!$adsense_settings['enabled'] || $is_android_project, true, false) . '> ' . esc_html(self::t('Дозволити Google AdSense для цього вебпроєкту / PWA', 'Allow Google AdSense for this web project / PWA')) . '</label>';
        if (!$adsense_settings['enabled']) echo '<p class="description">' . esc_html(self::t('Спочатку додайте Publisher ID та ввімкніть AdSense у меню «Реклама → Налаштування реклами».', 'First add a Publisher ID and enable AdSense under Advertising → Advertising Settings.')) . '</p>';
        if ($is_android_project) echo '<p class="description">' . esc_html(self::t('Для Android APK Google AdSense не використовується. Розміщуйте кампанії реальних рекламодавців.', 'Google AdSense is not used for Android APKs. Use real advertiser campaigns.')) . '</p>';
        echo '</div>';

        if ($is_edit && class_exists('UAPM_Advertising')) {
            echo '<div class="uapm-field"><label>' . esc_html(self::t('Код інтеграції WordPress (банер і керований AdSense)', 'WordPress integration code (banner and managed AdSense)')) . '</label><textarea readonly rows="8" class="large-text code" onclick="this.select()">' . esc_textarea(UAPM_Advertising::project_embed_code($project_id)) . '</textarea></div>';
            if (!$is_android_project) echo '<div class="uapm-field"><label>' . esc_html(self::t('JavaScript-код для PWA / вебдодатка', 'JavaScript code for PWA / web app')) . '</label><textarea readonly rows="8" class="large-text code" onclick="this.select()">' . esc_textarea(UAPM_Advertising::project_pwa_embed_code($project_id)) . '</textarea><p class="description">' . esc_html(self::t('Додай цей код один раз у HTML-шаблон PWA, бажано в секцію head. Він завантажить AdSense лише коли глобально та для цього проєкту реклама ввімкнена.', 'Add this code once to the PWA HTML template, preferably in the head section. It loads AdSense only when enabled globally and for this project.')) . '</p></div>';
        }
        if ($is_edit && class_exists('UAPM_Shared_Sync')) {
            $finder = UAPM_Shared_Sync::project_finder_summary($project_id);
            echo '<hr><h3>' . esc_html(self::t('Пов’язані дані Web Finder', 'Linked Web Finder Data')) . '</h3>';
            echo '<p>' . esc_html(self::t('Списки пошуку', 'Search lists')) . ': <strong>' . count($finder['search_lists']) . '</strong> · ' . esc_html(self::t('Сайтів', 'Sites')) . ': <strong>' . (int) $finder['sites'] . '</strong></p>';
            echo '<p>' . esc_html(self::t('Списки контактів', 'Contact lists')) . ': <strong>' . count($finder['contact_lists']) . '</strong> · Email: <strong>' . (int) $finder['emails'] . '</strong> · ' . esc_html(self::t('Кампанії', 'Campaigns')) . ': <strong>' . (int) $finder['campaigns'] . '</strong></p>';
        }

        echo '<p class="submit">';
        echo '<button type="submit" class="button button-primary">' . esc_html($is_edit ? self::t('Зберегти зміни', 'Save changes') : self::t('Створити проєкт', 'Create project')) . '</button> ';

        if ($is_edit) {
            echo '<a class="button" href="' . esc_url(admin_url('admin.php?page=uapm-projects')) . '">' . esc_html(self::t('Скасувати', 'Cancel')) . '</a>';
        }

        echo '</p>';
        echo '</form>';
        echo '</div>';

        if ($is_edit) {
            if (class_exists('UAPM_Product_Pages')) {
                UAPM_Product_Pages::render_project_panel($project);
            }
            // Quick button: Create Advertiser from Project data
            echo '<div class="uapm-card" style="margin-top:16px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;">';
            echo '<div><strong>' . esc_html(self::t('Рекламодавець із цього проєкту', 'Advertiser from Project')) . '</strong><br><span class="uapm-muted">' . esc_html(self::t('Швидко створити або відкрити картку рекламодавця на основі назви, сайту та контактів проєкту.', 'Quickly create or open an advertiser using this project data.')) . '</span></div>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            echo '<input type="hidden" name="action" value="uapm_ad_create_from_project">';
            echo '<input type="hidden" name="project_id" value="' . $project_id . '">';
            wp_nonce_field('uapm_ad_create_from_project_' . $project_id);
            echo '<button type="submit" class="button button-secondary">📢 ' . esc_html(self::t('Створити рекламодавця з даних проєкту', 'Create advertiser from project data')) . '</button>';
            echo '</form></div>';

            // Inline Pay Box / Privat Konvert / Whitelist card
            self::render_project_paybox_card($project);

            // Inline UA Click Counter card
            self::render_project_click_counter_card($project);

            if (class_exists('UAPM_PRO_Core')) {
                UAPM_PRO_Core::render_project_panel($project);
            }
        }
    }

    private static function render_project_paybox_card($project) {
        if (!class_exists('\\UAPM\\PayBox\\UPB_Services')) {
            return;
        }
        $project_id = absint($project->id);
        $pb_map = get_option('uapm_paybox_project_map', array());
        $pb_sid = is_array($pb_map) && isset($pb_map[$project_id]) ? absint($pb_map[$project_id]) : 0;
        if (!$pb_sid && !empty($project->slug)) {
            $by_slug = \UAPM\PayBox\UPB_Services::by_slug($project->slug);
            if ($by_slug) {
                $pb_sid = (int) $by_slug['id'];
            }
        }
        $svc = $pb_sid ? \UAPM\PayBox\UPB_Services::get($pb_sid) : null;
        if (!$svc && function_exists('\\UAPM\\PayBox\\sync_project_to_paybox')) {
            $pb_sid = \UAPM\PayBox\sync_project_to_paybox($project_id, (array) $project);
            $svc = $pb_sid ? \UAPM\PayBox\UPB_Services::get($pb_sid) : null;
        }
        if (!$svc) {
            return;
        }
        $v = wp_parse_args($svc, \UAPM\PayBox\UPB_Services::defaults());
        $pricing = class_exists('\\UAPM\\PayBox\\UPB_Freemius') ? \UAPM\PayBox\UPB_Freemius::service_pricing($v) : array();
        $edit_pb_url = admin_url('admin.php?page=uapm-paybox-services&action=edit&id=' . (int) $pb_sid);
        $premiums_url = admin_url('admin.php?page=uapm-paybox-premiums');

        echo '<div class="uapm-form" style="margin-top:20px">';
        echo '<h2>💳 ' . esc_html(self::t('Оплата UA Pay Box, Приват Конверт та Білий лист', 'UA Pay Box Payment, Privat Konvert & Whitelist')) . '</h2>';
        echo '<p class="uapm-muted">' . esc_html(self::t('Послуга Pay Box #', 'Pay Box Service #')) . (int) $pb_sid . ': <strong>' . esc_html($v['name']) . '</strong> · ';
        if (!empty($pricing['usd_price'])) {
            echo esc_html('$' . number_format((float) $pricing['usd_price'], 2) . ' / ' . number_format((float) $pricing['uah_price'], 0, '.', ' ') . ' грн') . ' · ';
        }
        echo '<a href="' . esc_url($edit_pb_url) . '">' . esc_html(self::t('Повні налаштування Freemius та код інтеграції →', 'Full Freemius settings & integration code →')) . '</a> · ';
        echo '<a href="' . esc_url($premiums_url) . '">' . esc_html(self::t('Подарувати / перевірити PRO →', 'Gift / verify PRO →')) . '</a></p>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="uapm_save_project_paybox">';
        echo '<input type="hidden" name="project_id" value="' . $project_id . '">';
        echo '<input type="hidden" name="service_id" value="' . (int) $pb_sid . '">';
        wp_nonce_field('uapm_save_project_paybox_' . $project_id);

        echo '<div class="uapm-grid">';
        echo '<div class="uapm-field"><label>' . esc_html(self::t('Спосіб оплати', 'Payment method')) . '</label><select name="payment_mode">';
        echo '<option value="freemius" ' . selected($v['payment_mode'], 'freemius', false) . '>Freemius</option>';
        echo '<option value="privat" ' . selected($v['payment_mode'], 'privat', false) . '>' . esc_html(self::t('Приват Конверт', 'Privat Konvert')) . '</option>';
        echo '<option value="both" ' . selected($v['payment_mode'], 'both', false) . '>' . esc_html(self::t('Обидва (Freemius + Приват Конверт)', 'Both (Freemius + Privat Konvert)')) . '</option>';
        echo '</select></div>';

        echo '<div class="uapm-field"><label>' . esc_html(self::t('Термін Приват Конверт', 'Privat Konvert Term')) . '</label><select name="privat_konvert_term">';
        echo '<option value="30" ' . selected((int) $v['privat_konvert_term'], 30, false) . '>' . esc_html(self::t('1 місяць (30 днів)', '1 month (30 days)')) . '</option>';
        echo '<option value="365" ' . selected((int) $v['privat_konvert_term'], 365, false) . '>' . esc_html(self::t('1 рік (365 днів)', '1 year (365 days)')) . '</option>';
        echo '<option value="9999" ' . selected((int) $v['privat_konvert_term'], 9999, false) . '>' . esc_html(self::t('Безстроково (9999)', 'Lifetime (9999)')) . '</option>';
        echo '</select></div>';

        if (($v['slug'] ?? '') === 'ua-admin-menu') {
            echo '<div class="uapm-field"><label>' . esc_html(self::t('Прив’язка ліцензії до', 'License bound to')) . '</label><input type="hidden" name="privat_konvert_identity" value="domain"><strong>Домен сайту — один сайт + localhost</strong></div>';
        } else {
            echo '<div class="uapm-field"><label>' . esc_html(self::t('Прив’язка ліцензії до', 'License bound to')) . '</label><select name="privat_konvert_identity">';
            echo '<option value="email" ' . selected($v['privat_konvert_identity'], 'email', false) . '>Email</option>';
            echo '<option value="domain" ' . selected($v['privat_konvert_identity'], 'domain', false) . '>' . esc_html(self::t('Домен сайту', 'Site domain')) . '</option>';
            echo '</select></div>';
        }
        echo '<div class="uapm-field"><label>' . esc_html(self::t('Що покупець має вказати в коментарі до платежу', 'What the buyer should put in the payment comment')) . '</label><select name="privat_konvert_comment">';
        echo '<option value="email" ' . selected($v['privat_konvert_comment'] ?? 'email', 'email', false) . '>Email</option>';
        echo '<option value="domain" ' . selected($v['privat_konvert_comment'] ?? 'email', 'domain', false) . '>' . esc_html(self::t('Домен сайту', 'Site domain')) . '</option>';
        echo '</select></div>';
        echo '</div>';

        echo '<div class="uapm-field"><label><input type="checkbox" name="privat_konvert_enabled" value="1" ' . checked(!empty($v['privat_konvert_enabled']), true, false) . '> ' . esc_html(self::t('Увімкнути оплату через Приват Конверт (PRO активується тільки після ручного підтвердження оплати)', 'Enable Privat Konvert payment (PRO activates only after manual confirmation)')) . '</label></div>';
        echo '<div class="uapm-field"><label>' . esc_html(self::t('Посилання Privat Konvert', 'Privat Konvert URL')) . '</label><input type="url" name="privat_konvert_url" value="' . esc_attr($v['privat_konvert_url']) . '" placeholder="https://www.privat24.ua/send/..."></div>';
        echo '<div class="uapm-field"><label>' . esc_html(self::t('Отримувач / примітка карти', 'Payee')) . '</label><input type="text" name="privat_konvert_payee" value="' . esc_attr($v['privat_konvert_payee']) . '"></div>';
        echo '<div class="uapm-field"><label>' . esc_html(self::t('Інструкція перед оплатою для покупця', 'Pre-payment buyer instruction')) . '</label><textarea name="privat_konvert_details" rows="2">' . esc_textarea($v['privat_konvert_details']) . '</textarea></div>';
        echo '<div class="uapm-field"><label><input type="checkbox" name="privat_konvert_block_russian" value="1" ' . checked(!empty($v['privat_konvert_block_russian']), true, false) . '> ' . esc_html(self::t('Перевірка «Чий Крим?» (блокування заборонених відповідей)', 'Require "Whose Crimea?" check')) . '</label></div>';
        echo '<div class="uapm-field"><label>' . esc_html(self::t('Текст повідомлення при блокуванні', 'Rejection message text')) . '</label><textarea name="block_message" rows="2">' . esc_textarea($v['block_message']) . '</textarea></div>';
        echo '<div class="uapm-field"><label>' . esc_html(self::t('Аудіо-повідомлення при блокуванні (URL)', 'Rejection audio URL')) . '</label><input type="url" name="block_audio_url" value="' . esc_attr($v['block_audio_url']) . '"></div>';
        echo '<div class="uapm-grid">';
        echo '<div class="uapm-field"><label>' . esc_html(self::t('Білий лист Email (по 1 на рядок)', 'Whitelist Emails (1 per line)')) . '</label><textarea name="whitelist_emails" rows="3">' . esc_textarea($v['whitelist_emails']) . '</textarea></div>';
        echo '<div class="uapm-field"><label>' . esc_html(self::t('Білий лист Доменів (по 1 на рядок)', 'Whitelist Domains (1 per line)')) . '</label><textarea name="whitelist_domains" rows="3">' . esc_textarea($v['whitelist_domains']) . '</textarea></div>';
        echo '</div>';
        echo '<button type="submit" class="button button-primary">' . esc_html(self::t('Зберегти оплату та білий лист проєкту', 'Save Project Payment & Whitelist')) . '</button>';
        echo '</form></div>';
    }

    public static function handle_save_project_paybox() {
        if (!self::can_manage_projects()) {
            wp_die('Недостатньо прав.');
        }
        $project_id = absint($_POST['project_id'] ?? 0);
        $service_id = absint($_POST['service_id'] ?? 0);
        check_admin_referer('uapm_save_project_paybox_' . $project_id);
        if (!class_exists('\\UAPM\\PayBox\\UPB_Services')) {
            wp_die('Pay Box не активний.');
        }
        $svc = \UAPM\PayBox\UPB_Services::get($service_id);
        if (!$svc) {
            wp_die('Послугу Pay Box не знайдено.');
        }
        $mode = sanitize_key(wp_unslash($_POST['payment_mode'] ?? 'freemius'));
        $term = absint($_POST['privat_konvert_term'] ?? 9999);
        $ident = (($svc['slug'] ?? '') === 'ua-admin-menu') ? 'domain' : ((sanitize_key(wp_unslash($_POST['privat_konvert_identity'] ?? 'domain')) === 'domain') ? 'domain' : 'email');
        $comment = (sanitize_key(wp_unslash($_POST['privat_konvert_comment'] ?? 'email')) === 'domain') ? 'domain' : 'email';

        $svc['payment_mode'] = in_array($mode, array('freemius', 'privat', 'both'), true) ? $mode : 'freemius';
        $svc['privat_konvert_enabled'] = !empty($_POST['privat_konvert_enabled']) ? 1 : 0;
        $svc['privat_konvert_url'] = esc_url_raw(trim(wp_unslash($_POST['privat_konvert_url'] ?? '')), array('http', 'https'));
        $svc['privat_konvert_payee'] = sanitize_text_field(wp_unslash($_POST['privat_konvert_payee'] ?? ''));
        $svc['privat_konvert_details'] = sanitize_textarea_field(wp_unslash($_POST['privat_konvert_details'] ?? ''));
        $svc['privat_konvert_identity'] = $ident;
        $svc['privat_konvert_comment'] = $comment;
        $svc['privat_konvert_term'] = in_array($term, array(30, 365, 9999), true) ? $term : 9999;
        $svc['privat_konvert_block_russian'] = !empty($_POST['privat_konvert_block_russian']) ? 1 : 0;
        $svc['block_message'] = sanitize_textarea_field(wp_unslash($_POST['block_message'] ?? ''));
        $svc['block_audio_url'] = esc_url_raw(trim(wp_unslash($_POST['block_audio_url'] ?? '')), array('http', 'https'));
        $svc['whitelist_emails'] = sanitize_textarea_field(wp_unslash($_POST['whitelist_emails'] ?? ''));
        $svc['whitelist_domains'] = sanitize_textarea_field(wp_unslash($_POST['whitelist_domains'] ?? ''));
        $svc['enabled'] = 1;

        \UAPM\PayBox\UPB_Services::save($service_id, $svc);
        do_action('uapm_paybox_service_saved', $service_id, $svc);

        wp_safe_redirect(admin_url('admin.php?page=uapm-projects&edit_project=' . $project_id . '&pb_saved=1'));
        exit;
    }

    private static function render_project_click_counter_card($project) {
        if (!class_exists('\\UAPM\\ClickCounter\\UACC_Embedded')) {
            return;
        }
        $project_id = absint($project->id);
        $buttons = \UAPM\ClickCounter\UACC_Embedded::get_project_buttons($project_id);
        $back_url = admin_url('admin.php?page=uapm-projects&edit_project=' . $project_id);

        echo '<div class="uapm-form" style="margin-top:20px">';
        echo '<h2>⬇️ ' . esc_html(self::t('Кнопки завантаження проєкту (UA Click Counter)', 'Project Download Buttons (UA Click Counter)')) . '</h2>';
        echo '<p class="uapm-muted">' . esc_html(self::t('Створюйте кнопки скачування плагінів або застосунків зі збором email та обліком кліків прямо в проєкті.', 'Create download buttons with email collection and click tracking directly inside this project.')) . '</p>';

        if ($buttons) {
            echo '<table class="widefat striped" style="margin-bottom:14px"><thead><tr><th>Назва</th><th>Текст кнопки</th><th>Кліки</th><th>Email</th><th>Шорткод</th><th>Дії</th></tr></thead><tbody>';
            foreach ($buttons as $b) {
                $del_url = wp_nonce_url(add_query_arg(array('action' => 'uacc_delete', 'id' => $b['id'], 'redirect_to' => $back_url), admin_url('admin-post.php')), 'uacc_delete_' . $b['id']);
                echo '<tr>';
                echo '<td><strong><a href="' . esc_url(admin_url('admin.php?page=uacc&id=' . (int) $b['id'])) . '">' . esc_html($b['title']) . '</a></strong></td>';
                echo '<td>' . esc_html($b['text']) . '</td>';
                echo '<td><strong>' . (int) $b['clicks'] . '</strong></td>';
                echo '<td><strong>' . (int) $b['emails'] . '</strong></td>';
                echo '<td><input type="text" readonly class="code" value="[ua_click_counter id=&quot;' . (int) $b['id'] . '&quot;]" onclick="this.select()"></td>';
                echo '<td><a href="' . esc_url(admin_url('admin.php?page=uacc_newsletter&id=' . (int) $b['id'])) . '">Розсилка</a> | <a href="' . esc_url($del_url) . '" style="color:#b32d2e" onclick="return confirm(\'Видалити кнопку?\')">Видалити</a></td>';
                echo '</tr>';
            }
            echo '</tbody></table>';
        }

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;">';
        echo '<input type="hidden" name="action" value="uacc_save">';
        echo '<input type="hidden" name="project_id" value="' . $project_id . '">';
        echo '<input type="hidden" name="redirect_to" value="' . esc_attr($back_url) . '">';
        wp_nonce_field('uacc_save');
        echo '<div><label>' . esc_html(self::t('Назва кнопки', 'Button label')) . '<br><input type="text" name="title" required value="' . esc_attr($project->name . ' Download') . '"></label></div>';
        echo '<div><label>' . esc_html(self::t('Текст на кнопці', 'Button text')) . '<br><input type="text" name="text" required value="Завантажити ' . esc_attr($project->name) . '"></label></div>';
        echo '<div><label>' . esc_html(self::t('Посилання на файл / скачування', 'Download URL')) . '<br><input type="url" name="url" class="regular-text" required value="' . esc_attr((string) $project->website_url) . '" placeholder="https://...zip"></label></div>';
        echo '<div><button type="submit" class="button button-secondary">+ ' . esc_html(self::t('Створити кнопку завантаження', 'Create Download Button')) . '</button></div>';
        echo '</form></div>';
    }

    private static function field($name, $label, $value = '', $type = 'text', $required = false, $pattern = '') {
        $id = 'uapm-' . sanitize_html_class(str_replace(array('[', ']'), '-', $name));

        echo '<div class="uapm-field">';
        echo '<label for="' . esc_attr($id) . '">' . esc_html($label) . ($required ? ' <span class="uapm-required-mark" aria-hidden="true">*</span>' : '') . '</label>';
        echo '<input type="' . esc_attr($type) . '" id="' . esc_attr($id) . '" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '" ' . ($required ? 'required aria-required="true"' : '') . ($pattern !== '' ? ' pattern="' . esc_attr($pattern) . '" title="' . esc_attr(self::t('Вкажіть GitHub URL або власник/репозиторій.', 'Enter a GitHub URL or owner/repository.')) . '"' : '') . '>';
        echo '</div>';
    }

    private static function render_projects_table($projects, $show_actions = true, $current_orderby = 'name', $current_order = 'ASC') {
        if (empty($projects)) {
            echo '<div class="uapm-card"><p>' . esc_html(self::t('Проєктів не знайдено.', 'No projects found.')) . '</p></div>';
            return;
        }

        $sort_th = static function ($col, $label) use ($current_orderby, $current_order, $show_actions) {
            if (!$show_actions) {
                return '<th>' . esc_html($label) . '</th>';
            }
            $next_order = ($current_orderby === $col && $current_order === 'ASC') ? 'DESC' : 'ASC';
            $arrow = ($current_orderby === $col) ? ($current_order === 'ASC' ? ' ▲' : ' ▼') : '';
            $url = add_query_arg(array(
                'page'    => 'uapm-projects',
                'orderby' => $col,
                'order'   => $next_order,
                's'       => isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '',
            ), admin_url('admin.php'));
            return '<th><a href="' . esc_url($url) . '" style="text-decoration:none;color:inherit;">' . esc_html($label . $arrow) . '</a></th>';
        };

        echo '<div class="uapm-table-wrap">';
        echo '<table class="uapm-table">';
        echo '<thead><tr>';
        echo $sort_th('id', 'ID');
        echo $sort_th('name', self::t('Назва проєкту', 'Project Name'));
        echo $sort_th('project_type', self::t('Тип', 'Type'));
        echo $sort_th('version', self::t('Версія', 'Version'));
        echo $sort_th('status', self::t('Статус', 'Status'));
        echo '<th>' . esc_html(self::t('Реклама / Завантаження', 'Ads / Downloads')) . '</th>';

        if ($show_actions) {
            echo '<th>' . esc_html(self::t('Дії', 'Actions')) . '</th>';
        }

        echo '</tr></thead><tbody>';

        foreach ($projects as $project) {
            $edit_url = add_query_arg(
                array(
                    'page' => 'uapm-projects',
                    'edit_project' => (int) $project->id,
                ),
                admin_url('admin.php')
            );

            echo '<tr>';
            echo '<td>' . esc_html((int) $project->id) . '</td>';
            echo '<td><strong><a href="' . esc_url($edit_url) . '" style="text-decoration:none">' . esc_html($project->name) . '</a></strong><br><span class="uapm-muted">' . esc_html($project->slug) . '</span>';
            $project_links = array();
            if (!empty($project->website_url)) {
                $project_links[] = '<a href="' . esc_url($project->website_url) . '" target="_blank" rel="noopener noreferrer">' . esc_html(self::t('Сайт', 'Website')) . '</a>';
            }
            $wporg_url = UAPM_Projects::get_meta($project->id, 'wporg_url', '');
            if (!empty($wporg_url)) {
                $project_links[] = '<a href="' . esc_url($wporg_url) . '" target="_blank" rel="noopener noreferrer">WP.org</a>';
            }
            if (!empty($project->documentation_url)) {
                $project_links[] = '<a href="' . esc_url($project->documentation_url) . '" target="_blank" rel="noopener noreferrer">' . esc_html(self::t('Документація', 'Docs')) . '</a>';
            }
            if (!empty($project->github_repository)) {
                $github_url = trim($project->github_repository);
                if (!preg_match('#^https?://#i', $github_url)) {
                    $github_url = (stripos($github_url, 'github.com/') === 0) ? 'https://' . $github_url : 'https://github.com/' . ltrim($github_url, '/');
                }
                $project_links[] = '<a href="' . esc_url($github_url) . '" target="_blank" rel="noopener noreferrer">GitHub</a>';
            }
            if ($project_links) {
                echo '<br><span class="uapm-project-links">' . implode(' · ', $project_links) . '</span>';
            }
            echo '</td>';
            echo '<td>' . esc_html(ucwords(str_replace(array('-', '_'), ' ', $project->project_type))) . '</td>';
            $github_version = self::github_project_version($project);
            $display_version = $github_version !== '' ? $github_version : ((string) $project->version !== '1.0.0' ? (string) $project->version : '—');
            echo '<td>' . esc_html($display_version) . '</td>';
            echo '<td>' . self::status_badge($project->status) . '</td>';
            echo '<td>';
            if (class_exists('UAPM_Advertising')) {
                $ad = UAPM_Advertising::project_ad_summary($project->id);
                if ($ad) {
                    echo '<strong>' . esc_html($ad['advertiser']) . '</strong><br>' . esc_html(self::t('Покази', 'Views')) . ': ' . (int)$ad['impressions'] . ' · ' . esc_html(self::t('Кліки', 'Clicks')) . ': ' . (int)$ad['clicks'] . '<br>';
                }
            }
            if (class_exists('\\UAPM\\ClickCounter\\UACC_Embedded')) {
                $cc = \UAPM\ClickCounter\UACC_Embedded::project_summary_counts($project->id);
                if ($cc['buttons'] > 0) {
                    echo '<small>⬇️ ' . esc_html(self::t('Кнопок', 'Buttons')) . ': <strong>' . (int) $cc['buttons'] . '</strong> · ' . esc_html(self::t('Кліків', 'Clicks')) . ': <strong>' . (int) $cc['clicks'] . '</strong> · Email: <strong>' . (int) $cc['emails'] . '</strong></small>';
                }
            }
            echo '</td>';

            if ($show_actions) {
                echo '<td><div class="uapm-actions">';
                echo '<a class="button button-small" href="' . esc_url($edit_url) . '">' . esc_html(self::t('Редагувати', 'Edit')) . '</a>';

                if ($project->status !== 'archived') {
                    $archive_url = wp_nonce_url(
                        add_query_arg(
                            array(
                                'action' => 'uapm_delete_project',
                                'project_id' => (int) $project->id,
                            ),
                            admin_url('admin-post.php')
                        ),
                        'uapm_delete_project'
                    );

                    echo '<a class="button button-small" href="' . esc_url($archive_url) . '" onclick="return confirm(' . esc_attr(wp_json_encode(self::t('Перемістити проєкт в архів?', 'Archive this project?'))) . ')">' . esc_html(self::t('В архів', 'Archive')) . '</a>';
                } else {
                    $purge_url = wp_nonce_url(add_query_arg(array('action' => 'uapm_permanently_delete_project', 'project_id' => (int) $project->id), admin_url('admin-post.php')), 'uapm_permanently_delete_project');
                    echo '<a class="button button-small button-link-delete" href="' . esc_url($purge_url) . '" onclick="return confirm(' . esc_attr(wp_json_encode(self::t('Остаточно видалити проєкт і пов’язані матеріали? Цю дію неможливо скасувати.', 'Permanently delete this project and linked content? This cannot be undone.'))) . ')">' . esc_html(self::t('Видалити назавжди', 'Delete permanently')) . '</a>';
                }

                echo '</div></td>';
            }

            echo '</tr>';
        }

        echo '</tbody></table></div>';
    }

    private static function status_badge($status) {
        $status = sanitize_key($status);
        $class = 'uapm-status-' . $status;

        $labels = array(
            'active'      => self::t('Активний', 'Active'),
            'development' => self::t('У розробці', 'In development'),
            'paused'      => self::t('Призупинений', 'Paused'),
            'archived'    => self::t('Архівний', 'Archived'),
            'pending'     => self::t('Очікує', 'Pending'),
            'partial'     => self::t('Частково оплачено', 'Partial'),
            'paid'        => self::t('Оплачено', 'Paid'),
            'revoked'     => self::t('Скасовано', 'Revoked'),
            'provisional' => self::t('Очікує', 'Pending'),
            'confirmed'   => self::t('Підтверджено', 'Confirmed'),
        );
        $label = isset($labels[$status]) ? $labels[$status] : ucfirst($status);
        return '<span class="uapm-status ' . esc_attr($class) . '">' . esc_html($label) . '</span>';
    }

    public static function render_payments() {
        if (!self::can_manage_payments()) {
            wp_die(esc_html(self::t('У вас немає доступу до цієї сторінки.', 'You do not have permission to access this page.')));
        }

        self::header(
            self::t('Платежі та Приват Конверт', 'Payments & Privat Konvert'),
            self::t('Облік фактичних надходжень. Доступ PRO активується лише після ручного підтвердження оплати.', 'Record actual receipts. PRO access is confirmed only after manual verification.'),
            self::t('Оплати', 'Payments')
        );

        echo '<p><a class="button button-secondary" href="' . esc_url(admin_url('admin.php?page=uapm-paybox-services')) . '">💳 ' . esc_html(self::t('Послуги Pay Box', 'Pay Box Services')) . '</a> ';
        echo '<a class="button button-secondary" href="' . esc_url(admin_url('admin.php?page=uapm-paybox-premiums')) . '">🎁 ' . esc_html(self::t('PRO-ліцензії / Подарувати PRO', 'PRO Licenses / Gift PRO')) . '</a> ';
        if (class_exists('\\UAPM\\ClickCounter\\UACC_Embedded')) {
            echo '<a class="button" href="' . esc_url(admin_url('admin.php?page=uacc')) . '">⬇️ ' . esc_html(self::t('Кнопки завантаження (Click Counter)', 'Download Buttons (Click Counter)')) . '</a>';
        }
        echo '</p>';

        $status = isset($_GET['status']) ? sanitize_key(wp_unslash($_GET['status'])) : '';
        $allowed_statuses = array('pending', 'partial', 'paid', 'revoked');
        if (!in_array($status, $allowed_statuses, true)) {
            $status = '';
        }

        $payments = UAPM_Payments::get_all(array(
            'status' => $status,
            'limit' => 200,
        ));

        echo '<form method="get" action="' . esc_url(admin_url('admin.php')) . '" style="margin:15px 0">';
        echo '<input type="hidden" name="page" value="uapm-payments">';
        echo '<select name="status">';
        echo '<option value="">' . esc_html(self::t('Усі статуси', 'All statuses')) . '</option>';

        $status_names = array(
            'pending' => self::t('Очікує', 'Pending'),
            'partial' => self::t('Частково', 'Partial'),
            'paid'    => self::t('Оплачено', 'Paid'),
            'revoked' => self::t('Скасовано', 'Revoked'),
        );
        foreach ($allowed_statuses as $item) {
            echo '<option value="' . esc_attr($item) . '" ' . selected($status, $item, false) . '>' . esc_html($status_names[$item] ?? $item) . '</option>';
        }

        echo '</select> ';
        echo '<button class="button">' . esc_html(self::t('Фільтр', 'Filter')) . '</button>';
        echo '</form>';

        if (empty($payments)) {
            echo '<div class="uapm-card"><p>' . esc_html(self::t('Запитів на оплату поки немає.', 'No payment requests found.')) . '</p></div>';
            self::footer();
            return;
        }

        echo '<div class="uapm-table-wrap">';
        echo '<table class="uapm-table">';
        echo '<thead><tr>';
        echo '<th>ID</th>';
        echo '<th>' . esc_html(self::t('Проєкт', 'Project')) . '</th>';
        echo '<th>' . esc_html(self::t('Покупець / Ціль', 'Customer / Target')) . '</th>';
        echo '<th>' . esc_html(self::t('Сума', 'Amount')) . '</th>';
        echo '<th>' . esc_html(self::t('Отримано', 'Received')) . '</th>';
        echo '<th>' . esc_html(self::t('Статус', 'Status')) . '</th>';
        echo '<th>' . esc_html(self::t('Активація PRO', 'PRO Activation')) . '</th>';
        echo '<th>' . esc_html(self::t('Дії', 'Actions')) . '</th>';
        echo '</tr></thead><tbody>';

        foreach ($payments as $payment) {
            $project = UAPM_Projects::get((int) $payment->project_id);
            $project_name = $project ? $project->name : self::t('Невідомий проєкт', 'Unknown project');

            $customer = isset($payment->customer_email) ? $payment->customer_email : '';
            $target = isset($payment->activation_target) ? $payment->activation_target : '';
            $activation_type = isset($payment->activation_type) ? $payment->activation_type : '';

            echo '<tr>';
            echo '<td>#' . esc_html((int) $payment->id) . '</td>';
            echo '<td>' . esc_html($project_name) . '</td>';
            echo '<td>' . esc_html($customer) . '<br><span class="uapm-muted">' . esc_html($target) . '</span></td>';
            echo '<td>' . esc_html(number_format_i18n((float) $payment->amount, 2)) . ' ' . esc_html($payment->currency) . '</td>';
            echo '<td>' . esc_html(number_format_i18n((float) $payment->received_amount, 2)) . ' ' . esc_html($payment->currency) . '</td>';
            echo '<td>' . self::status_badge($payment->payment_status) . '</td>';
            echo '<td>' . esc_html($activation_type) . '<br>' . self::status_badge($payment->activation_status) . '</td>';
            echo '<td>';

            if (in_array($payment->payment_status, array('pending', 'partial'), true)) {
                self::render_receipt_form($payment);
                self::render_payment_action('uapm_confirm_payment', 'uapm_confirm_payment', $payment->id, self::t('Підтвердити і активувати PRO', 'Confirm & Activate PRO'));
            }

            if ($payment->payment_status !== 'revoked') {
                self::render_revoke_form($payment);
            }

            echo '</td>';
            echo '</tr>';
        }

        echo '</tbody></table></div>';

        echo '<div class="uapm-card" style="margin-top:18px">';
        echo '<strong>' . esc_html(self::t('Важливо:', 'Important:')) . '</strong> ';
        echo esc_html(self::t('Перехід на сторінку Приват Конверту не активує PRO автоматично. Спочатку перевірте надходження коштів на карту, після чого натисніть «Підтвердити і активувати PRO».', 'Redirecting to Privat Konvert does not activate PRO automatically. Verify the transfer first, then click Confirm & Activate PRO.'));
        echo '</div>';

        self::footer();
    }

    private static function render_receipt_form($payment) {
        echo '<form class="uapm-inline-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="uapm_record_payment">';
        echo '<input type="hidden" name="payment_id" value="' . esc_attr((int) $payment->id) . '">';
        wp_nonce_field('uapm_record_payment');
        echo '<input type="number" name="amount" min="0.01" step="0.01" required placeholder="' . esc_attr(self::t('Отримано', 'Received')) . '">';
        echo '<button class="button button-small">' . esc_html(self::t('Записати суму', 'Record receipt')) . '</button>';
        echo '</form>';
    }

    private static function render_payment_action($action, $nonce, $payment_id, $label) {
        echo '<form class="uapm-inline-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="' . esc_attr($action) . '">';
        echo '<input type="hidden" name="payment_id" value="' . esc_attr((int) $payment_id) . '">';
        wp_nonce_field($nonce);
        echo '<button class="button button-primary button-small">' . esc_html($label) . '</button>';
        echo '</form>';
    }

    private static function render_revoke_form($payment) {
        echo '<form class="uapm-inline-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" onsubmit="return confirm(' . esc_attr(wp_json_encode(self::t('Скасувати PRO-доступ для цього платежу?', 'Revoke PRO access for this payment?'))) . ')">';
        echo '<input type="hidden" name="action" value="uapm_revoke_payment">';
        echo '<input type="hidden" name="payment_id" value="' . esc_attr((int) $payment->id) . '">';
        wp_nonce_field('uapm_revoke_payment');
        echo '<button class="button button-small">' . esc_html(self::t('Скасувати PRO', 'Revoke PRO')) . '</button>';
        echo '</form>';
    }

    /* ================================================================== */
    /* Звіт про проєкти (uapm-project-report)                             */
    /* ================================================================== */
    private static function fetch_github_release_version($repo, $refresh = false) {
        $repo = trim((string) $repo);
        if (!$repo) {
            return '—';
        }
        if (preg_match('~github\.com/([^/]+/[^/]+)~i', $repo, $m)) {
            $repo = preg_replace('/\.git$/i', '', $m[1]);
        }
        if (!preg_match('~^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$~', $repo)) {
            return '—';
        }
        $key = 'uapm_rep_gh_' . md5($repo);
        if (!$refresh) {
            $cached = get_transient($key);
            if ($cached !== false) {
                return (string) $cached;
            }
        }
        $r = wp_remote_get('https://api.github.com/repos/' . $repo . '/releases/latest', array(
            'timeout' => 8,
            'headers' => array('Accept' => 'application/vnd.github+json', 'User-Agent' => 'UA-Project-Manager/' . UAPM_VERSION),
        ));
        if (is_wp_error($r) || (int) wp_remote_retrieve_response_code($r) !== 200) {
            return '—';
        }
        $body = json_decode(wp_remote_retrieve_body($r), true);
        $tag = !empty($body['tag_name']) ? sanitize_text_field($body['tag_name']) : '—';
        set_transient($key, $tag, HOUR_IN_SECONDS);
        return $tag;
    }

    public static function handle_refresh_report_github() {
        if (!self::can_manage_projects()) {
            wp_die('Недостатньо прав.');
        }
        check_admin_referer('uapm_refresh_report_github');
        $projects = UAPM_Projects::get_all(array('limit' => 200));
        foreach ((array) $projects as $p) {
            if (!empty($p->github_repository)) {
                self::fetch_github_release_version($p->github_repository, true);
            }
        }
        wp_safe_redirect(admin_url('admin.php?page=uapm-project-report&gh_refreshed=1'));
        exit;
    }

    public static function handle_save_report_row() {
        if (!self::can_manage_projects()) {
            wp_die('Недостатньо прав.');
        }
        $project_id = absint($_POST['project_id'] ?? 0);
        check_admin_referer('uapm_save_report_row_' . $project_id);
        $project = UAPM_Projects::get($project_id);
        if (!$project) {
            wp_die('Проєкт не знайдено.');
        }
        $upd = array();
        if (isset($_POST['version'])) {
            $upd['version'] = sanitize_text_field(wp_unslash($_POST['version']));
        }
        if (isset($_POST['website_url'])) {
            $upd['website_url'] = esc_url_raw(trim(wp_unslash($_POST['website_url'])));
        }
        if ($upd) {
            UAPM_Projects::update($project_id, $upd);
        }
        UAPM_Projects::save_meta($project_id, 'wporg_url', esc_url_raw(trim(wp_unslash($_POST['wporg_url'] ?? ''))));
        UAPM_Projects::save_meta($project_id, 'email_template_id', absint($_POST['email_template_id'] ?? 0));
        UAPM_Projects::save_meta($project_id, 'mailing_attached', !empty($_POST['mailing_attached']) ? '1' : '0');
        UAPM_Projects::save_meta($project_id, 'mailing_email_attached', !empty($_POST['mailing_email_attached']) ? '1' : '0');

        wp_safe_redirect(admin_url('admin.php?page=uapm-project-report&row_saved=' . $project_id));
        exit;
    }

    public static function render_project_report() {
        if (!self::can_manage_projects()) {
            wp_die('Недостатньо прав.');
        }
        self::header(
            self::t('Звіт про проєкти', 'Projects Report'),
            self::t('Повна зведена таблиця всіх проєктів із швидким редагуванням версій, посилань, шаблонів та статусів розсилок.', 'Complete overview of all projects with inline editing for versions, URLs, email templates and mailing statuses.'),
            self::t('Проєкти', 'Projects')
        );

        if (!empty($_GET['gh_refreshed'])) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html(self::t('Версії GitHub оновлено.', 'GitHub versions refreshed.')) . '</p></div>';
        }
        if (!empty($_GET['row_saved'])) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html(self::t('Рядок проєкту #' . absint($_GET['row_saved']) . ' збережено.', 'Project row #' . absint($_GET['row_saved']) . ' saved.')) . '</p></div>';
        }

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin-bottom:14px;">';
        echo '<input type="hidden" name="action" value="uapm_refresh_report_github">';
        wp_nonce_field('uapm_refresh_report_github');
        echo '<button type="submit" class="button button-secondary">🔄 ' . esc_html(self::t('Оновити версії з GitHub', 'Refresh GitHub versions')) . '</button>';
        echo '</form>';

        $projects = UAPM_Projects::get_all(array('limit' => 200, 'orderby' => 'name', 'order' => 'ASC'));
        $tpl_opts = self::email_template_options();
        $pb_map = get_option('uapm_paybox_project_map', array());

        echo '<div class="uapm-table-wrap"><table class="widefat striped uapm-table">';
        echo '<thead><tr>';
        echo '<th>ID / ' . esc_html(self::t('Назва', 'Name')) . '</th>';
        echo '<th>' . esc_html(self::t('Версія / GitHub', 'Version / GitHub')) . '</th>';
        echo '<th>Freemius (Product / Plan / ' . esc_html(self::t('Ціна', 'Price')) . ')</th>';
        echo '<th>' . esc_html(self::t('Приват Конверт', 'Privat Konvert')) . '</th>';
        echo '<th>' . esc_html(self::t('Сайт / WP.org', 'Website / WP.org')) . '</th>';
        echo '<th>' . esc_html(self::t('Email-шаблон', 'Email Template')) . '</th>';
        echo '<th>' . esc_html(self::t('Web Finder (сайти / email / розсилка)', 'Web Finder (sites / emails / mailing)')) . '</th>';
        echo '<th>' . esc_html(self::t('Збереження', 'Save')) . '</th>';
        echo '</tr></thead><tbody>';

        foreach ((array) $projects as $p) {
            $pid = (int) $p->id;
            $form_id = 'uapm-rep-form-' . $pid;
            $wporg_url = (string) UAPM_Projects::get_meta($pid, 'wporg_url', '');
            $tpl_id    = absint(UAPM_Projects::get_meta($pid, 'email_template_id', 0));
            $site_mail = UAPM_Projects::get_meta($pid, 'mailing_attached', '');
            $mail_mail = UAPM_Projects::get_meta($pid, 'mailing_email_attached', '');

            $gh_ver = !empty($p->github_repository) ? self::fetch_github_release_version($p->github_repository, false) : '—';

            // Pay Box info
            $sid = is_array($pb_map) && isset($pb_map[$pid]) ? absint($pb_map[$pid]) : 0;
            $svc = ($sid && class_exists('\\UAPM\\PayBox\\UPB_Services')) ? \UAPM\PayBox\UPB_Services::get($sid) : null;
            $fs_txt = '—';
            $pk_txt = '—';
            if ($svc) {
                $pr = class_exists('\\UAPM\\PayBox\\UPB_Freemius') ? \UAPM\PayBox\UPB_Freemius::service_pricing($svc) : array();
                $p_str = !empty($pr['usd_price']) ? '$' . number_format((float) $pr['usd_price'], 2) . ' (' . number_format((float) $pr['uah_price'], 0, '.', '') . ' грн)' : ($svc['price'] ?: '—');
                $fs_txt = (!empty($svc['freemius_product_id']) ? 'Prod: ' . esc_html($svc['freemius_product_id']) . '<br>Plan: ' . esc_html($svc['freemius_plan_id']) : 'Не налаштовано') . '<br><strong>' . esc_html($p_str) . '</strong>';
                $pk_on = !empty($svc['privat_konvert_enabled']);
                $pk_txt = $pk_on ? '<strong style="color:#166534">✓ Увімкнено</strong><br><small>' . (int) ($svc['privat_konvert_term'] ?? 9999) . ' дн.</small>' : '<span class="uapm-muted">Вимкнено</span>';
            }

            $finder = class_exists('UAPM_Shared_Sync') ? UAPM_Shared_Sync::project_finder_summary($pid) : array('sites' => 0, 'emails' => 0, 'campaigns' => 0);
            $edit_url = admin_url('admin.php?page=uapm-projects&edit_project=' . $pid);

            echo '<tr>';
            echo '<td><strong>#' . $pid . '</strong> <a href="' . esc_url($edit_url) . '"><strong>' . esc_html($p->name) . '</strong></a><br><small class="uapm-muted">' . esc_html($p->slug) . '</small>';
            echo '<form id="' . esc_attr($form_id) . '" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            echo '<input type="hidden" name="action" value="uapm_save_report_row"><input type="hidden" name="project_id" value="' . $pid . '">';
            wp_nonce_field('uapm_save_report_row_' . $pid);
            echo '</form></td>';

            echo '<td><input form="' . esc_attr($form_id) . '" type="text" name="version" value="' . esc_attr($p->version) . '" style="width:90px"><br><small>GitHub: <strong>' . esc_html($gh_ver) . '</strong></small></td>';
            echo '<td>' . $fs_txt . '</td>';
            echo '<td>' . $pk_txt . '</td>';
            echo '<td><input form="' . esc_attr($form_id) . '" type="url" name="website_url" value="' . esc_attr($p->website_url) . '" placeholder="Сайт URL" style="width:180px;margin-bottom:4px"><br><input form="' . esc_attr($form_id) . '" type="url" name="wporg_url" value="' . esc_attr($wporg_url) . '" placeholder="WordPress.org URL" style="width:180px"></td>';

            echo '<td><select form="' . esc_attr($form_id) . '" name="email_template_id" style="max-width:160px"><option value="0">—</option>';
            foreach ($tpl_opts as $tid => $tname) {
                echo '<option value="' . (int) $tid . '" ' . selected($tpl_id, $tid, false) . '>' . esc_html($tname) . '</option>';
            }
            echo '</select></td>';

            echo '<td>';
            echo '<div><small>Сайтів: <strong>' . (int) ($finder['sites'] ?? 0) . '</strong> · Email: <strong>' . (int) ($finder['emails'] ?? 0) . '</strong> · Кампаній: <strong>' . (int) ($finder['campaigns'] ?? 0) . '</strong></small></div>';
            echo '<label style="display:block;margin-top:4px;font-size:12px;"><input form="' . esc_attr($form_id) . '" type="checkbox" name="mailing_attached" value="1" ' . checked($site_mail === '1' || (!empty($finder['sites']) && $site_mail === ''), true, false) . '> ' . esc_html(self::t('Розсилка по сайтах', 'Site mailing')) . '</label>';
            echo '<label style="display:block;font-size:12px;"><input form="' . esc_attr($form_id) . '" type="checkbox" name="mailing_email_attached" value="1" ' . checked($mail_mail === '1' || (!empty($finder['campaigns']) && $mail_mail === ''), true, false) . '> ' . esc_html(self::t('Розсилка по email', 'Email mailing')) . '</label>';
            echo '</td>';

            echo '<td><button form="' . esc_attr($form_id) . '" type="submit" class="button button-primary button-small">' . esc_html(self::t('Зберегти', 'Save')) . '</button></td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>';
        self::footer();
    }
}
