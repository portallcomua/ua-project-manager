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
        add_action('admin_menu', array(__CLASS__, 'register_menu'));
        add_action('admin_menu', array(__CLASS__, 'hide_legacy_module_menus'), 999);
        add_action('admin_menu', array(__CLASS__, 'organize_module_menus'), 1000);
        add_action('admin_head', array(__CLASS__, 'admin_menu_styles'), 999);
        add_action('adminmenu', array(__CLASS__, 'admin_menu_accordion_script'));
        add_action('admin_footer', array(__CLASS__, 'admin_menu_accordion_script'));
        add_action('admin_enqueue_scripts', array(__CLASS__, 'enqueue_styles'));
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
            #toplevel_page_uapm .wp-submenu > li.uapm-menu-hidden-item:not(.current) {
                display:none !important;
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
                    var isHiddenEdit = (slug === 'uacc_edit');
                    var isCurrent = li.classList.contains('current') || !!li.querySelector('a.current');
                    if (isHiddenEdit && !isCurrent) {
                        li.classList.add('uapm-menu-hidden-item');
                    } else {
                        groups[currentGroupKey].visibleCount++;
                    }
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
            if ($slug === 'uapm') {
                $home = $item;
            } else {
                $by_slug[$slug] = $item;
            }
        }

        $groups = array(
            'uapm-hub-projects' => array('uapm-projects', 'uapm-clients', 'uapm-customers', 'uapm-calendar', 'uapm-notes', 'uapm-comments', 'uapm-attachments', 'uapm-project-activity', 'uapm-activity-feed'),
            'uapm-hub-advertising' => array('uapm-advertisers', 'uapm-ad-blocks', 'uapm-browzira', 'uapm-ad-reports', 'uacc', 'uacc_new', 'uacc_edit', 'uacc_newsletter'),
            'uapm-hub-payments' => array('uapm-payments', 'uapm-licenses', 'uapm-paybox-services', 'uapm-paybox-premiums', 'uapm-paybox-settings'),
            'uapm-hub-finder' => array('uapm-finder-search', 'uapm-finder-import', 'uapm-finder-lists', 'uapm-finder-contacts', 'uapm-finder-templates', 'uapm-finder-settings', 'uapm-mailings'),
            'uapm-hub-tasks' => array('uapm-tasks', 'uapm-milestones', 'uapm-task-sync'),
            'uapm-hub-statistics' => array('uapm-analytics', 'uapm-reports'),
            'uapm-hub-referrals' => array('uapm-referrals', 'uapm-referral', 'uapm-referral-system'),
            'uapm-hub-settings' => array('uapm-settings', 'uapm-import', 'uapm-dependencies', 'uapm-search', 'uapm-github', 'uapm-code-generator', 'uapm-code-inspector', 'uapm-integrations', 'uapm-downloads', 'uapm-installations', 'uapm-sync'),
        );

        $labels = array(
            'uapm-projects' => 'Усі проєкти',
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
            'uacc' => 'Click Counter: Кнопки та статистика',
            'uacc_new' => 'Click Counter: Створити кнопку',
            'uacc_edit' => 'Click Counter: Редагувати кнопку',
            'uacc_newsletter' => 'Click Counter: Розсилка',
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
                array('Розсилки', 'uapm-mailings', 'Кампанії для клієнтів проєктів.')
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
                    $available[(string) $menu_item[2]] = true;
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

    public static function register_menu() {
        add_menu_page(
            __('UA Project Manager', 'ua-project-manager'),
            __('UA Project Manager', 'ua-project-manager'),
            'uapm_manage_projects',
            'uapm',
            array(__CLASS__, 'render_dashboard'),
            'dashicons-screenoptions',
            3
        );

        add_submenu_page(
            'uapm',
            __('Головна', 'ua-project-manager'),
            __('Головна', 'ua-project-manager'),
            'uapm_manage_projects',
            'uapm',
            array(__CLASS__, 'render_dashboard')
        );

        add_submenu_page(
            'uapm',
            __('Проєкти', 'ua-project-manager'),
            __('Проєкти', 'ua-project-manager'),
            'uapm_manage_projects',
            'uapm-projects',
            array(__CLASS__, 'render_projects')
        );

        add_submenu_page(
            'uapm',
            __('Оплати', 'ua-project-manager'),
            __('Оплати', 'ua-project-manager'),
            'uapm_manage_payments',
            'uapm-payments',
            array(__CLASS__, 'render_payments')
        );

        add_submenu_page(
            'uapm',
            __('Import / Export', 'ua-project-manager'),
            __('Імпорт даних', 'ua-project-manager'),
            'uapm_manage_settings',
            'uapm-import',
            array('UAPM_Import', 'render_page')
        );
        add_submenu_page('uapm', 'Замовники', 'Замовники', 'uapm_manage_projects', 'uapm-customers', array('UAPM_Customers', 'render_page'));
        add_submenu_page('uapm', 'Ліцензії', 'Ліцензії', 'uapm_manage_payments', 'uapm-licenses', array('UAPM_License_Manager', 'render_page'));
        add_submenu_page('uapm', 'Звіти та аналітика', 'Звіти системи', 'uapm_manage_settings', 'uapm-reports', array('UAPM_Reports', 'render_page'));
    }

    public static function enqueue_styles($hook) {
        if (strpos((string) $hook, 'uapm') === false) {
            return;
        }

        wp_enqueue_media();
        wp_enqueue_script('jquery');
        wp_register_style('uapm-admin-inline', false, array(), UAPM_VERSION);
        wp_enqueue_style('uapm-admin-inline');

        $css = '
            .uapm-wrap{max-width:1250px;margin:20px 20px 20px 0}
            .uapm-header{background:#173b68;color:#fff;padding:22px 25px;border-radius:10px;margin-bottom:20px}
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
        $media_js = "jQuery(function($){var frame;$(document).on('click','.uapm-select-logo',function(e){e.preventDefault();if(frame){frame.open();return;}frame=wp.media({title:'Виберіть логотип проєкту',button:{text:'Використати логотип'},multiple:false,library:{type:'image'}});frame.on('select',function(){var a=frame.state().get('selection').first().toJSON();$('#uapm-logo-url').val(a.url);$('#uapm-logo-preview').attr('src',a.url).show();$('.uapm-remove-logo').show();});frame.open();});$(document).on('click','.uapm-remove-logo',function(e){e.preventDefault();$('#uapm-logo-url').val('');$('#uapm-logo-preview').attr('src','').hide();$(this).hide();});});";
        wp_add_inline_script('jquery', $media_js);
    }

    private static function can_manage_projects() {
        return current_user_can('uapm_manage_projects') || current_user_can('manage_options');
    }

    private static function can_manage_payments() {
        return current_user_can('uapm_manage_payments') || current_user_can('manage_options');
    }

    public static function render_breadcrumb($section, $page = '') {
        echo '<nav class="uapm-breadcrumb" aria-label="Навігація" style="margin:4px 0 10px;font-size:13px;color:#50575e">';
        echo '<a href="' . esc_url(admin_url('admin.php?page=uapm')) . '">UA Project Manager</a>';
        if ($section !== '') {
            echo ' <span aria-hidden="true">/</span> <span>' . esc_html($section) . '</span>';
        }
        if ($page !== '') {
            echo ' <span aria-hidden="true">/</span> <strong>' . esc_html($page) . '</strong>';
        }
        echo '</nav>';
    }

    private static function header($title, $description = '', $section = '') {
        echo '<div class="wrap uapm-wrap">';
        if ($section !== '') {
            self::render_breadcrumb($section, $title);
        }
        echo '<div class="uapm-header">';
        echo '<div class="uapm-brand">UA Project Manager <span>v' . esc_html(UAPM_VERSION) . '</span></div>';
        echo '<nav class="uapm-quick-nav" aria-label="Швидке меню">';
        $nav_items = array('uapm' => 'Головна', 'uapm-projects' => 'Проєкти', 'uapm-payments' => 'Платежі', 'uapm-import' => 'Імпорт даних');
        foreach ($nav_items as $page_slug => $nav_label) {
            if (($page_slug === 'uapm-payments' && !self::can_manage_payments()) || ($page_slug === 'uapm-import' && !current_user_can('uapm_manage_settings') && !current_user_can('manage_options'))) { continue; }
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
            wp_die(esc_html__('You do not have permission to access this page.', 'ua-project-manager'));
        }

        self::header(
            'UA Project Manager v' . (defined('UAPM_VERSION') ? UAPM_VERSION : '1.2.0'),
            __('Central management of projects, releases, installations and payments.', 'ua-project-manager')
        );

        $projects_total = UAPM_Projects::count();
        $projects_active = UAPM_Projects::count(array('status' => 'active'));
        $projects_development = UAPM_Projects::count(array('status' => 'development'));

        $payments = array();

        if (self::can_manage_payments()) {
            $payments = UAPM_Payments::get_all(array('limit' => 200));
        }

        $pending = 0;
        $paid = 0;
        $partial = 0;

        foreach ($payments as $payment) {
            if ($payment->payment_status === 'pending') {
                $pending++;
            } elseif ($payment->payment_status === 'paid') {
                $paid++;
            } elseif ($payment->payment_status === 'partial') {
                $partial++;
            }
        }

        echo '<div class="uapm-grid">';

        self::stat_card(
            __('All projects', 'ua-project-manager'),
            $projects_total
        );

        self::stat_card(
            __('Active projects', 'ua-project-manager'),
            $projects_active
        );

        self::stat_card(
            __('У розробці', 'ua-project-manager'),
            $projects_development
        );

        if (self::can_manage_payments()) {
            self::stat_card(__('Pending payments', 'ua-project-manager'), $pending);
            self::stat_card(__('Partial payments', 'ua-project-manager'), $partial);
            self::stat_card(__('Confirmed payments', 'ua-project-manager'), $paid);
        }

        echo '</div>';

        echo '<div class="uapm-grid">';

        echo '<div class="uapm-card">';
        echo '<h2>' . esc_html__('Проєкти', 'ua-project-manager') . '</h2>';
        echo '<p class="uapm-muted">' . esc_html__('Create and manage your products and applications.', 'ua-project-manager') . '</p>';
        echo '<a class="button button-primary" href="' . esc_url(admin_url('admin.php?page=uapm-projects')) . '">' . esc_html__('Open projects', 'ua-project-manager') . '</a>';
        echo '</div>';

        if (self::can_manage_payments()) {
            echo '<div class="uapm-card">';
            echo '<h2>' . esc_html__('Платежі', 'ua-project-manager') . '</h2>';
            echo '<p class="uapm-muted">' . esc_html__('Record received amounts and manually confirm or revoke PRO access.', 'ua-project-manager') . '</p>';
            echo '<a class="button button-primary" href="' . esc_url(admin_url('admin.php?page=uapm-payments')) . '">' . esc_html__('Open payments', 'ua-project-manager') . '</a>';
            echo '</div>';
        }

        echo '</div>';

        echo '<h2 class="uapm-section-title">' . esc_html__('Latest projects', 'ua-project-manager') . '</h2>';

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
            wp_die(esc_html__('You do not have permission to access this page.', 'ua-project-manager'));
        }

        $edit_id = isset($_GET['edit_project']) ? absint($_GET['edit_project']) : 0;
        $project = $edit_id ? UAPM_Projects::get($edit_id) : null;
        self::header($edit_id ? 'Редагувати проєкт' : 'Додати проєкт', 'Керування проєктами та їхніми посиланнями.', 'Проєкти');

        if ($edit_id && !$project) {
            echo '<div class="notice notice-error"><p>' . esc_html__('Проєкт не знайдено.', 'ua-project-manager') . '</p></div>';
        }

        if ($edit_id) {
            self::render_project_form($project);
        } else {
            echo '<p><button type="button" class="button button-primary" id="uapm-show-project-form">Створити проєкт</button></p>';
            echo '<div id="uapm-new-project-form" style="display:none">';
            self::render_project_form(null);
            echo '</div>';
            echo '<script>(function(){var b=document.getElementById("uapm-show-project-form"),w=document.getElementById("uapm-new-project-form");if(b&&w)b.addEventListener("click",function(){w.style.display="block";b.style.display="none";w.scrollIntoView({behavior:"smooth",block:"start"});});})();</script>';
        }

        $search = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';

        $projects = UAPM_Projects::get_all(array(
            'search' => $search,
            'limit' => 200,
            'orderby' => 'name',
            'order' => 'ASC',
        ));

        echo '<h2 class="uapm-section-title">' . esc_html__('Список проєктів', 'ua-project-manager') . '</h2>';

        echo '<form method="get" action="' . esc_url(admin_url('admin.php')) . '" style="margin:15px 0">';
        echo '<input type="hidden" name="page" value="uapm-projects">';
        echo '<input type="search" name="s" value="' . esc_attr($search) . '" placeholder="' . esc_attr__('Пошук проєктів...', 'ua-project-manager') . '">';
        echo ' <button class="button">' . esc_html__('Знайти', 'ua-project-manager') . '</button>';
        echo '</form>';

        self::render_projects_table($projects, true);

        self::footer();
    }

    private static function render_project_form($project = null) {
        $is_edit = is_object($project);
        $value = static function ($key, $default = '') use ($project) {
            return $project && isset($project->{$key}) ? $project->{$key} : $default;
        };

        echo '<div class="uapm-form">';
        echo '<h2>' . esc_html($is_edit ? __('Редагувати проєкт', 'ua-project-manager') : __('Додати проєкт', 'ua-project-manager')) . '</h2>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="uapm_save_project">';

        if ($is_edit) {
            echo '<input type="hidden" name="project_id" value="' . esc_attr((int) $project->id) . '">';
        }

        wp_nonce_field('uapm_save_project');

        self::field('project[name]', __('Назва проєкту', 'ua-project-manager'), $value('name'), 'text', true);
        self::field('project[slug]', __('Системна назва (slug)', 'ua-project-manager'), $value('slug'));
        self::field('project[version]', __('Версія', 'ua-project-manager'), $value('version', '1.0.0'));
        self::field('project[author]', __('Автор', 'ua-project-manager'), $value('author', 'UAServer'));

        echo '<div class="uapm-field">';
        echo '<label for="uapm-project-type">' . esc_html__('Тип проєкту', 'ua-project-manager') . '</label>';
        $known_types = array('wordpress', 'android', 'windows', 'web', 'other');
        $stored_type = (string) $value('project_type', 'wordpress');
        $custom_type = !in_array($stored_type, $known_types, true);
        echo '<select id="uapm-project-type" name="project[project_type]">';

        $types = array(
            'wordpress' => 'WordPress',
            'android' => 'Android / Android-додаток',
            'windows' => 'Windows / програма',
            'web' => 'Вебсайт / вебсервіс',
            'other' => __('Інший тип (вказати власний)', 'ua-project-manager'),
        );

        foreach ($types as $key => $label) {
            echo '<option value="' . esc_attr($key) . '" ' . selected($custom_type ? 'custom' : $stored_type, $key, false) . '>' . esc_html($label) . '</option>';
        }
        echo '<option value="custom" ' . selected($custom_type, true, false) . '>Власний тип проєкту…</option>';
        echo '</select></div>';
        echo '<div class="uapm-field" id="uapm-custom-type-wrap"' . ($custom_type ? '' : ' style="display:none"') . '>';
        echo '<label for="uapm-custom-project-type">Вкажіть свій тип проєкту</label>';
        echo '<input type="text" id="uapm-custom-project-type" name="project[custom_project_type]" value="' . esc_attr($custom_type ? ucwords(str_replace(array('-', '_'), ' ', $stored_type)) : '') . '" placeholder="Наприклад: Chrome Extension, Node.js програма">';
        echo '</div>';
        echo '<script>document.addEventListener("DOMContentLoaded",function(){var s=document.getElementById("uapm-project-type"),w=document.getElementById("uapm-custom-type-wrap");if(s&&w){s.addEventListener("change",function(){w.style.display=s.value==="custom"?"block":"none";});}});</script>';

        echo '<div class="uapm-field">';
        echo '<label for="uapm-project-status">' . esc_html__('Статус', 'ua-project-manager') . '</label>';
        echo '<select id="uapm-project-status" name="project[status]">';

        $statuses = array(
            'active' => __('Активний', 'ua-project-manager'),
            'development' => __('У розробці', 'ua-project-manager'),
            'paused' => __('Призупинений', 'ua-project-manager'),
            'archived' => __('Архівний', 'ua-project-manager'),
        );

        foreach ($statuses as $key => $label) {
            echo '<option value="' . esc_attr($key) . '" ' . selected($value('status', 'active'), $key, false) . '>' . esc_html($label) . '</option>';
        }

        echo '</select></div>';

        self::field('project[website_url]', __('Посилання на сайт', 'ua-project-manager'), $value('website_url'), 'url');
        self::field('project[documentation_url]', __('Посилання на документацію', 'ua-project-manager'), $value('documentation_url'), 'url');
        self::field('project[github_repository]', __('Репозиторій GitHub (власник/репозиторій або повне посилання)', 'ua-project-manager'), $value('github_repository'));
        // GitHub branch is managed internally; keep stored legacy values untouched.
        echo '<div class="uapm-field"><label for="uapm-logo-url">Логотип проєкту</label>';
        echo '<input type="url" id="uapm-logo-url" name="project[logo_url]" value="' . esc_attr($value('logo_url')) . '" placeholder="URL логотипа або виберіть файл з медіатеки" style="max-width:520px"> ';
        echo '<button type="button" class="button uapm-select-logo">Завантажити / вибрати з медіатеки</button> ';
        echo '<button type="button" class="button uapm-remove-logo"' . ($value('logo_url') ? '' : ' style="display:none"') . '>Прибрати</button>';
        echo '<div style="margin-top:10px"><img id="uapm-logo-preview" src="' . esc_url($value('logo_url')) . '" alt="Попередній перегляд логотипа" style="max-width:120px;max-height:120px;object-fit:contain;' . ($value('logo_url') ? '' : 'display:none;') . '"></div></div>';

        echo '<div class="uapm-field">';
        echo '<label for="uapm-project-description">' . esc_html__('Опис', 'ua-project-manager') . '</label>';
        echo '<textarea id="uapm-project-description" name="project[description]">' . esc_textarea($value('description')) . '</textarea>';
        echo '</div>';

        // Додаткові параметри відображення та рекламні налаштування проєкту.
        $display = class_exists('UAPM_Advertising') ? UAPM_Advertising::get_project_extras($value('id', 0)) : array();
        echo '<hr><h3>Відображення проєкту та реклама</h3>';
        echo '<div class="uapm-field"><label for="uapm-all-projects-url">Посилання «Всі проєкти»</label><input type="url" id="uapm-all-projects-url" name="project[all_projects_url]" value="' . esc_attr($display['all_projects_url'] ?? '') . '" placeholder="https://uaserver.pp.ua/..."> <label><input type="checkbox" name="project[all_projects_visible]" value="1" ' . checked(!empty($display['all_projects_visible']), true, false) . '> Відображати посилання у плагіні / додатку</label></div>';
        echo '<div class="uapm-field"><label for="uapm-project-banner-html">HTML banner для цього проєкту</label><textarea id="uapm-project-banner-html" name="project[project_banner_html]" rows="5" class="large-text code">' . esc_textarea($display['project_banner_html'] ?? '') . '</textarea><label><input type="checkbox" name="project[project_banner_visible]" value="1" ' . checked(!empty($display['project_banner_visible']), true, false) . '> Відображати банер у плагіні / додатку</label></div>';
        echo '<div class="uapm-field"><label><input type="checkbox" name="project[ads_available]" value="1" ' . checked(!empty($display['ads_available']), true, false) . '> Доступний для розміщення реклами</label><p class="description">Якщо галочка вимкнена, проєкт не з’являється у виборі рекламного блоку.</p></div>';
        if ($is_edit) {
            $pb_map = get_option('uapm_paybox_project_map', array());
            $pb_sid = is_array($pb_map) && isset($pb_map[(int) $value('id', 0)]) ? absint($pb_map[(int) $value('id', 0)]) : 0;
            if ($pb_sid && class_exists('\\UAPM\\PayBox\\UPB_Services')) {
                $pb_svc = \UAPM\PayBox\UPB_Services::get($pb_sid);
                if ($pb_svc) {
                    $edit_pb_url = admin_url('admin.php?page=uapm-paybox-services&action=edit&id=' . $pb_sid);
                    echo '<div class="uapm-field"><strong>Пов’язана послуга Pay Box:</strong> ' . esc_html($pb_svc['name']) . ' (ID ' . $pb_sid . ') · <a href="' . esc_url($edit_pb_url) . '">Налаштувати Freemius / ціну →</a></div>';
                }
            }
        }
        if ($is_edit && class_exists('UAPM_Advertising')) {
            echo '<div class="uapm-field"><label>Код підключення банера та реклами (REST для зовнішнього плагіна)</label><textarea readonly rows="7" class="large-text code" onclick="this.select()">' . esc_textarea(UAPM_Advertising::project_embed_code($value('id', 0))) . '</textarea></div>';
        }
        if ($is_edit && class_exists('UAPM_Shared_Sync')) {
            $finder = UAPM_Shared_Sync::project_finder_summary($value('id', 0));
            echo '<hr><h3>Пов’язані дані Web Finder</h3>';
            echo '<p>Списки пошуку: <strong>' . count($finder['search_lists']) . '</strong> · Сайтів: <strong>' . (int)$finder['sites'] . '</strong></p>';
            echo '<p>Списки контактів: <strong>' . count($finder['contact_lists']) . '</strong> · Email: <strong>' . (int)$finder['emails'] . '</strong> · Кампанії: <strong>' . (int)$finder['campaigns'] . '</strong></p>';
            if ($finder['search_lists']) echo '<p><strong>Списки сайтів:</strong> ' . esc_html(implode(', ', $finder['search_lists'])) . '</p>';
            if ($finder['contact_lists']) echo '<p><strong>Списки контактів:</strong> ' . esc_html(implode(', ', $finder['contact_lists'])) . '</p>';
            if (!$finder['search_lists'] && !$finder['contact_lists']) echo '<p class="description">Ще немає пов’язаних списків. У Finder можна створити новий список або прив’язати наявний до цього проєкту.</p>';
        }

        echo '<p class="submit">';
        echo '<button type="submit" class="button button-primary">' . esc_html($is_edit ? __('Зберегти зміни', 'ua-project-manager') : __('Створити проєкт', 'ua-project-manager')) . '</button> ';

        if ($is_edit) {
            echo '<a class="button" href="' . esc_url(admin_url('admin.php?page=uapm-projects')) . '">' . esc_html__('Скасувати', 'ua-project-manager') . '</a>';
        }

        echo '</p>';
        echo '</form>';
        echo '</div>';

        if ($is_edit && class_exists('UAPM_PRO_Core')) {
            UAPM_PRO_Core::render_project_panel($project);
        }
    }

    private static function field($name, $label, $value = '', $type = 'text', $required = false) {
        $id = 'uapm-' . sanitize_html_class(str_replace(array('[', ']'), '-', $name));

        echo '<div class="uapm-field">';
        echo '<label for="' . esc_attr($id) . '">' . esc_html($label) . '</label>';
        echo '<input type="' . esc_attr($type) . '" id="' . esc_attr($id) . '" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '" ' . ($required ? 'required' : '') . '>';
        echo '</div>';
    }

    private static function render_projects_table($projects, $show_actions = true) {
        if (empty($projects)) {
            echo '<div class="uapm-card"><p>' . esc_html__('Проєктів не знайдено.', 'ua-project-manager') . '</p></div>';
            return;
        }

        echo '<div class="uapm-table-wrap">';
        echo '<table class="uapm-table">';
        echo '<thead><tr>';
        echo '<th>ID</th>';
        echo '<th>' . esc_html__('Назва', 'ua-project-manager') . '</th>';
        echo '<th>' . esc_html__('Тип', 'ua-project-manager') . '</th>';
        echo '<th>' . esc_html__('Версія', 'ua-project-manager') . '</th>';
        echo '<th>' . esc_html__('Статус', 'ua-project-manager') . '</th>';
        echo '<th>Рекламодавець / покази / кліки / період</th>';

        if ($show_actions) {
            echo '<th>' . esc_html__('Дії', 'ua-project-manager') . '</th>';
        }

        echo '</tr></thead><tbody>';

        foreach ($projects as $project) {
            echo '<tr>';
            echo '<td>' . esc_html((int) $project->id) . '</td>';
            echo '<td><strong>' . esc_html($project->name) . '</strong><br><span class="uapm-muted">' . esc_html($project->slug) . '</span>';
            $project_links = array();
            if (!empty($project->website_url)) {
                $project_links[] = '<a href="' . esc_url($project->website_url) . '" target="_blank" rel="noopener noreferrer">Сайт</a>';
            }
            if (!empty($project->documentation_url)) {
                $project_links[] = '<a href="' . esc_url($project->documentation_url) . '" target="_blank" rel="noopener noreferrer">Документація</a>';
            }
            if (!empty($project->github_repository)) {
                $github_url = trim($project->github_repository);
                if (!preg_match('#^https?://#i', $github_url)) {
                    if (stripos($github_url, 'github.com/') === 0) {
                        $github_url = 'https://' . $github_url;
                    } else {
                        $github_url = 'https://github.com/' . ltrim($github_url, '/');
                    }
                }
                $project_links[] = '<a href="' . esc_url($github_url) . '" target="_blank" rel="noopener noreferrer">GitHub</a>';
            }
            if ($project_links) {
                echo '<br><span class="uapm-project-links">' . implode(' · ', $project_links) . '</span>';
            }
            echo '</td>';
            echo '<td>' . esc_html(ucwords(str_replace(array('-', '_'), ' ', $project->project_type))) . '</td>';
            echo '<td>' . esc_html($project->version) . '</td>';
            echo '<td>' . self::status_badge($project->status) . '</td>';
            echo '<td>';
            if (class_exists('UAPM_Advertising')) {
                $ad = UAPM_Advertising::project_ad_summary($project->id);
                if ($ad) {
                    echo '<strong>' . esc_html($ad['advertiser']) . '</strong><br>Покази: ' . (int)$ad['impressions'] . ' · Кліки: ' . (int)$ad['clicks'] . '<br><small>' . esc_html($ad['start'] . ' — ' . $ad['end']) . '</small>';
                } else { echo '—'; }
            } else { echo '—'; }
            echo '</td>';

            if ($show_actions) {
                echo '<td><div class="uapm-actions">';

                $edit_url = add_query_arg(
                    array(
                        'page' => 'uapm-projects',
                        'edit_project' => (int) $project->id,
                    ),
                    admin_url('admin.php')
                );

                echo '<a class="button button-small" href="' . esc_url($edit_url) . '">' . esc_html__('Редагувати', 'ua-project-manager') . '</a>';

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

                    echo '<a class="button button-small" href="' . esc_url($archive_url) . '" onclick="return confirm(' . esc_attr(wp_json_encode(__('Archive this project?', 'ua-project-manager'))) . ')">' . esc_html__('В архів', 'ua-project-manager') . '</a>';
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
            'active' => 'Активний',
            'development' => 'У розробці',
            'paused' => 'Призупинений',
            'archived' => 'Архівний',
            'pending' => 'Очікує',
            'partial' => 'Частково оплачено',
            'paid' => 'Оплачено',
            'revoked' => 'Скасовано',
            'provisional' => 'Попередній',
            'confirmed' => 'Підтверджено',
        );
        $label = isset($labels[$status]) ? $labels[$status] : ucfirst($status);
        return '<span class="uapm-status ' . esc_attr($class) . '">' . esc_html($label) . '</span>';
    }

    public static function render_payments() {
        if (!self::can_manage_payments()) {
            wp_die(esc_html__('You do not have permission to access this page.', 'ua-project-manager'));
        }

        self::header(
            __('Платежі', 'ua-project-manager'),
            __('Record actual receipts. PRO access is confirmed only after manual verification.', 'ua-project-manager'),
            'Оплати'
        );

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
        echo '<option value="">' . esc_html__('All statuses', 'ua-project-manager') . '</option>';

        foreach ($allowed_statuses as $item) {
            echo '<option value="' . esc_attr($item) . '" ' . selected($status, $item, false) . '>' . esc_html(ucfirst($item)) . '</option>';
        }

        echo '</select> ';
        echo '<button class="button">' . esc_html__('Filter', 'ua-project-manager') . '</button>';
        echo '</form>';

        if (empty($payments)) {
            echo '<div class="uapm-card"><p>' . esc_html__('No payment requests found.', 'ua-project-manager') . '</p></div>';
            self::footer();
            return;
        }

        echo '<div class="uapm-table-wrap">';
        echo '<table class="uapm-table">';
        echo '<thead><tr>';
        echo '<th>ID</th>';
        echo '<th>' . esc_html__('Project', 'ua-project-manager') . '</th>';
        echo '<th>' . esc_html__('Customer', 'ua-project-manager') . '</th>';
        echo '<th>' . esc_html__('Amount', 'ua-project-manager') . '</th>';
        echo '<th>' . esc_html__('Received', 'ua-project-manager') . '</th>';
        echo '<th>' . esc_html__('Статус', 'ua-project-manager') . '</th>';
        echo '<th>' . esc_html__('Activation', 'ua-project-manager') . '</th>';
        echo '<th>' . esc_html__('Дії', 'ua-project-manager') . '</th>';
        echo '</tr></thead><tbody>';

        foreach ($payments as $payment) {
            $project = UAPM_Projects::get((int) $payment->project_id);
            $project_name = $project ? $project->name : __('Unknown project', 'ua-project-manager');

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

                self::render_payment_action(
                    'uapm_confirm_payment',
                    'uapm_confirm_payment',
                    $payment->id,
                    __('Confirm PRO', 'ua-project-manager')
                );
            }

            if ($payment->payment_status !== 'revoked') {
                self::render_revoke_form($payment);
            }

            echo '</td>';
            echo '</tr>';
        }

        echo '</tbody></table></div>';

        echo '<div class="uapm-card" style="margin-top:18px">';
        echo '<strong>' . esc_html__('Important:', 'ua-project-manager') . '</strong> ';
        echo esc_html__('A redirect to Privat Envelope or another payment page does not prove that money was received. Record the actual amount first, then confirm PRO manually after verification.', 'ua-project-manager');
        echo '</div>';

        self::footer();
    }

    private static function render_receipt_form($payment) {
        echo '<form class="uapm-inline-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="uapm_record_payment">';
        echo '<input type="hidden" name="payment_id" value="' . esc_attr((int) $payment->id) . '">';
        wp_nonce_field('uapm_record_payment');
        echo '<input type="number" name="amount" min="0.01" step="0.01" required placeholder="' . esc_attr__('Received', 'ua-project-manager') . '">';
        echo '<button class="button button-small">' . esc_html__('Record receipt', 'ua-project-manager') . '</button>';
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
        echo '<form class="uapm-inline-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" onsubmit="return confirm(' . esc_attr(wp_json_encode(__('Revoke PRO access for this payment?', 'ua-project-manager'))) . ')">';
        echo '<input type="hidden" name="action" value="uapm_revoke_payment">';
        echo '<input type="hidden" name="payment_id" value="' . esc_attr((int) $payment->id) . '">';
        wp_nonce_field('uapm_revoke_payment');
        echo '<button class="button button-small">' . esc_html__('Revoke PRO', 'ua-project-manager') . '</button>';
        echo '</form>';
    }
}