<?php
namespace UAPM\WebFinder;

if (!defined('ABSPATH')) exit;

function cmsfc_call_table() {
    global $wpdb;
    return $wpdb->prefix . 'uapm_call_records';
}
function cmsfc_call_history_table() {
    global $wpdb;
    return $wpdb->prefix . 'uapm_call_history';
}
function cmsfc_call_install() {
    if (get_option('uapm_call_schema_version') === '3') return;
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $c = $wpdb->get_charset_collate();
    dbDelta("CREATE TABLE " . cmsfc_call_table() . " (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        client_uuid char(36) NOT NULL DEFAULT '',
        revision bigint(20) unsigned NOT NULL DEFAULT 1,
        deleted_at datetime NULL,
        domain varchar(190) NOT NULL DEFAULT '',
        country varchar(120) NOT NULL DEFAULT '',
        site_type varchar(120) NOT NULL DEFAULT '',
        email text NULL,
        phone varchar(255) NOT NULL DEFAULT '',
        viber varchar(255) NOT NULL DEFAULT '',
        telegram varchar(255) NOT NULL DEFAULT '',
        whatsapp varchar(255) NOT NULL DEFAULT '',
        socials text NULL,
        comments longtext NULL,
        project_id bigint(20) unsigned NOT NULL DEFAULT 0,
        advertiser_id bigint(20) unsigned NOT NULL DEFAULT 0,
        call_status varchar(40) NOT NULL DEFAULT 'not_called',
        done tinyint(1) NOT NULL DEFAULT 0,
        last_call datetime NULL,
        next_call datetime NULL,
        reminder_date date DEFAULT NULL,
        source varchar(40) NOT NULL DEFAULT 'manual',
        created_at datetime NOT NULL,
        updated_at datetime NOT NULL,
        PRIMARY KEY  (id),
        KEY client_uuid (client_uuid),
        KEY deleted_at (deleted_at),
        KEY domain (domain),
        KEY country (country),
        KEY project_id (project_id),
        KEY done (done),
        KEY call_status (call_status),
        KEY reminder_date (reminder_date)
    ) $c;");
    dbDelta("CREATE TABLE " . cmsfc_call_history_table() . " (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        record_id bigint(20) unsigned NOT NULL,
        result varchar(40) NOT NULL DEFAULT '',
        note text NULL,
        created_at datetime NOT NULL,
        PRIMARY KEY  (id),
        KEY record_id (record_id)
    ) $c;");
    update_option('uapm_call_schema_version', '3', false);
}
add_action('plugins_loaded', __NAMESPACE__ . '\\cmsfc_call_install', 30);

function cmsfc_call_capable() {
    return current_user_can('uapm_manage_projects') || current_user_can('manage_options');
}
function cmsfc_call_domain($value) {
    $v = strtolower(trim((string)$value));
    if ($v === '') return '';
    if (strpos($v, '://') === false) $v = 'https://' . $v;
    $host = wp_parse_url($v, PHP_URL_HOST);
    if (!$host) $host = preg_replace('~/.*$~', '', preg_replace('~^https?://~', '', $v));
    $host = preg_replace('/^www\./i', '', strtolower((string)$host));
    return sanitize_text_field($host);
}
function cmsfc_call_project_id($value) {
    $id = absint($value);
    if ($id || !class_exists('\\UAPM_Projects')) return $id;
    $needle = strtolower(trim((string) $value));
    if ($needle === '') return 0;
    foreach ((array) \UAPM_Projects::get_all(array('limit' => 500, 'orderby' => 'name', 'order' => 'ASC')) as $project) {
        $names = array(
            strtolower((string) ($project->name ?? '')),
            strtolower((string) ($project->slug ?? '')),
            strtolower((string) ($project->project_key ?? '')),
        );
        if (in_array($needle, array_filter($names), true)) return absint($project->id ?? 0);
    }
    return 0;
}
function cmsfc_call_clean($row) {
    $domain = cmsfc_call_domain($row['domain'] ?? $row['url'] ?? '');
    return array(
        'domain' => $domain,
        'country' => sanitize_text_field($row['country'] ?? ''),
        'site_type' => sanitize_text_field($row['site_type'] ?? $row['activity'] ?? $row['cms'] ?? ''),
        'email' => sanitize_textarea_field($row['email'] ?? $row['emails'] ?? ''),
        'phone' => sanitize_text_field($row['phone'] ?? ''),
        'viber' => sanitize_text_field($row['viber'] ?? ''),
        'telegram' => sanitize_text_field($row['telegram'] ?? ''),
        'whatsapp' => sanitize_text_field($row['whatsapp'] ?? ''),
        'socials' => sanitize_textarea_field($row['socials'] ?? $row['social_networks'] ?? ''),
        'comments' => sanitize_textarea_field($row['comments'] ?? $row['note'] ?? ''),
        'project_id' => cmsfc_call_project_id($row['project_id'] ?? $row['project'] ?? ''),
        'advertiser_id' => absint($row['advertiser_id'] ?? 0),
        'call_status' => sanitize_key($row['call_status'] ?? 'not_called'),
        'next_call' => !empty($row['next_call']) ? str_replace('T', ' ', sanitize_text_field($row['next_call'])) : null,
        'reminder_date' => !empty($row['reminder_date']) && preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', (string) $row['reminder_date']) ? sanitize_text_field($row['reminder_date']) : null,
        'done' => in_array(strtolower(trim((string)($row['done'] ?? ''))), array('1','yes','true','так','виконано','done'), true) ? 1 : 0,
        'source' => sanitize_key($row['source'] ?? 'import'),
    );
}
function cmsfc_call_insert($data, $allow_duplicate = false) {
    global $wpdb;
    $data = cmsfc_call_clean($data);
    if (!$data['domain']) return new \WP_Error('uapm_call_domain', 'У рядку немає коректного домену.');
    if (!$allow_duplicate && $wpdb->get_var($wpdb->prepare("SELECT id FROM " . cmsfc_call_table() . " WHERE domain=%s AND deleted_at IS NULL LIMIT 1", $data['domain']))) {
        return new \WP_Error('uapm_call_duplicate', 'Такий домен уже є у списку.');
    }
    $data['created_at'] = current_time('mysql');
    $data['updated_at'] = current_time('mysql');
    $ok = $wpdb->insert(cmsfc_call_table(), $data);
    return $ok ? (int)$wpdb->insert_id : new \WP_Error('uapm_call_insert', 'Не вдалося зберегти рядок.');
}
function cmsfc_call_redirect($args = array()) {
    $url = add_query_arg(array_merge(array('page'=>'uapm-finder-calls'), $args), admin_url('admin.php'));
    wp_safe_redirect($url); exit;
}
add_action('admin_post_uapm_call_save', function () {
    if (!cmsfc_call_capable()) wp_die('Недостатньо прав.');
    check_admin_referer('uapm_call_save');
    global $wpdb;
    $id = absint($_POST['id'] ?? 0);
    $data = cmsfc_call_clean(wp_unslash($_POST));
    if (!$data['domain']) cmsfc_call_redirect(array('error'=>'domain'));
    $data['updated_at'] = current_time('mysql');
    if ($id) {
        $old = $wpdb->get_row($wpdb->prepare("SELECT * FROM " . cmsfc_call_table() . " WHERE id=%d", $id), ARRAY_A);
        if (!$old) cmsfc_call_redirect(array('error'=>'missing'));
        $duplicate = $wpdb->get_var($wpdb->prepare("SELECT id FROM " . cmsfc_call_table() . " WHERE domain=%s AND id<>%d AND deleted_at IS NULL LIMIT 1", $data['domain'], $id));
        if ($duplicate) cmsfc_call_redirect(array('error'=>'duplicate'));
        $data['revision'] = max(1, (int) ($old['revision'] ?? 1)) + 1;
        $wpdb->update(cmsfc_call_table(), $data, array('id'=>$id));
        $result = sanitize_key($_POST['history_result'] ?? '');
        $note = sanitize_textarea_field(wp_unslash($_POST['history_note'] ?? ''));
        if ($result || $note) {
            $wpdb->insert(cmsfc_call_history_table(), array('record_id'=>$id,'result'=>$result,'note'=>$note,'created_at'=>current_time('mysql')));
            $wpdb->update(cmsfc_call_table(), array('last_call'=>current_time('mysql'),'call_status'=>$result ?: $data['call_status']), array('id'=>$id));
        }
    } else {
        $data['created_at'] = current_time('mysql');
        $wpdb->insert(cmsfc_call_table(), $data);
        $id = (int)$wpdb->insert_id;
    }
    cmsfc_call_redirect(array('saved'=>1,'edit'=>$id));
});
add_action('admin_post_uapm_call_set_reminder', function () {
    if (!cmsfc_call_capable()) wp_die('Недостатньо прав.');
    $id = absint($_REQUEST['id'] ?? 0);
    check_admin_referer('uapm_call_set_reminder_' . $id);
    $date = sanitize_text_field(wp_unslash($_REQUEST['reminder_date'] ?? ''));
    if ($date !== '' && !preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $date)) {
        cmsfc_call_redirect(array('error' => 'Некоректна дата нагадування.'));
    }
    global $wpdb;
    $row = $wpdb->get_row($wpdb->prepare("SELECT revision FROM " . cmsfc_call_table() . " WHERE id=%d", $id), ARRAY_A);
    if ($row) {
        $wpdb->update(cmsfc_call_table(), array(
            'reminder_date' => $date !== '' ? $date : null,
            'updated_at' => current_time('mysql'),
            'revision' => max(1, (int) ($row['revision'] ?? 1)) + 1,
        ), array('id' => $id));
    }
    cmsfc_call_redirect(array('reminder_saved' => 1));
});
add_action('admin_post_uapm_call_delete', function () {
    if (!cmsfc_call_capable()) wp_die('Недостатньо прав.');
    $id=absint($_GET['id'] ?? 0); check_admin_referer('uapm_call_delete_'.$id);
    global $wpdb; $old=$wpdb->get_row($wpdb->prepare("SELECT revision FROM ".cmsfc_call_table()." WHERE id=%d",$id),ARRAY_A); if($old){$wpdb->update(cmsfc_call_table(),array('deleted_at'=>current_time('mysql'),'updated_at'=>current_time('mysql'),'revision'=>max(1,(int)($old['revision']??1))+1),array('id'=>$id));}
    cmsfc_call_redirect(array('deleted'=>1));
});
add_action('admin_post_uapm_call_toggle_done', function () {
    if (!cmsfc_call_capable()) wp_die('Недостатньо прав.');
    $id=absint($_GET['id'] ?? 0); check_admin_referer('uapm_call_done_'.$id);
    global $wpdb; $done=absint($_GET['done'] ?? 0);
    $wpdb->update(cmsfc_call_table(), array('done'=>$done,'updated_at'=>current_time('mysql')), array('id'=>$id));
    cmsfc_call_redirect();
});

function cmsfc_call_headers() {
    return array('domain'=>'Домен','country'=>'Країна','site_type'=>'Вид діяльності','email'=>'Email','phone'=>'Телефон','viber'=>'Viber','telegram'=>'Telegram','whatsapp'=>'WhatsApp','socials'=>'Соцмережі','comments'=>'Мої коментарі','project_id'=>'Проєкт','advertiser_id'=>'Рекламодавець ID','call_status'=>'Результат','done'=>'Виконано','last_call'=>'Останній контакт','next_call'=>'Наступний контакт','reminder_date'=>'Нагадати');
}
function cmsfc_call_parse_file($file) {
    $name = strtolower((string)($file['name'] ?? ''));
    $tmp = $file['tmp_name'] ?? '';
    if (!$tmp || !is_uploaded_file($tmp)) return new \WP_Error('uapm_call_upload','Файл не завантажено.');
    $rows = array();
    if (substr($name,-5)==='.xlsx') {
        if (!class_exists('\\ZipArchive')) return new \WP_Error('uapm_call_zip','На сервері немає ZipArchive для читання XLSX.');
        $zip=new \ZipArchive();
        if ($zip->open($tmp)!==true) return new \WP_Error('uapm_call_xlsx','Не вдалося відкрити XLSX.');
        $shared=array();
        $ss=$zip->getFromName('xl/sharedStrings.xml');
        if ($ss) { $xml=@simplexml_load_string($ss); if($xml) foreach($xml->si as $si){$txt=''; if(isset($si->t))$txt=(string)$si->t; else foreach($si->r as $run)$txt.=(string)$run->t; $shared[]=$txt;} }
        $sheet=$zip->getFromName('xl/worksheets/sheet1.xml'); $zip->close();
        if(!$sheet) return new \WP_Error('uapm_call_sheet','У XLSX не знайдено перший аркуш.');
        $xml=@simplexml_load_string($sheet); if(!$xml) return new \WP_Error('uapm_call_xml','Помилка читання XLSX.');
        $matrix=array();
        foreach($xml->sheetData->row as $row){$line=array(); foreach($row->c as $cell){$ref=(string)$cell['r']; preg_match('/([A-Z]+)/',$ref,$m); $col=0; foreach(str_split($m[1]??'A') as $ch)$col=$col*26+ord($ch)-64; $col=max(1,$col)-1; $v=(string)$cell->v; if((string)$cell['t']==='s')$v=$shared[(int)$v]??''; if((string)$cell['t']==='inlineStr')$v=(string)$cell->is->t; $line[$col]=$v;} if($line){ksort($line);$matrix[]= $line;} }
        if(!$matrix) return array();
        $header=array_map('cmsfc_call_header_key',array_shift($matrix));
        foreach($matrix as $line){$assoc=array();foreach($header as $i=>$key)if($key!=='')$assoc[$key]=$line[$i]??'';$rows[]=$assoc;}
    } else {
        $h=fopen($tmp,'r'); if(!$h)return new \WP_Error('uapm_call_csv','Не вдалося прочитати CSV.');
        $first=fgets($h); if($first===false){fclose($h);return array();}
        $delim=(substr_count($first,';')>substr_count($first,',')?';':(substr_count($first,"\t")>substr_count($first,',')?"\t":','));
        rewind($h); $header=fgetcsv($h,0,$delim); $header=array_map('cmsfc_call_header_key',(array)$header);
        while(($line=fgetcsv($h,0,$delim))!==false){$assoc=array();foreach($header as $i=>$key)if($key!=='')$assoc[$key]=$line[$i]??'';$rows[]=$assoc;} fclose($h);
    }
    return array_values(array_filter($rows,function($r){return !empty($r['domain']) || !empty($r['url']);}));
}
function cmsfc_call_header_key($h) {
    $h=strtolower(trim(preg_replace('/^\xEF\xBB\xBF/','',(string)$h)));
    $map=array('домен'=>'domain','domain'=>'domain','сайт'=>'domain','url'=>'url','країна'=>'country','country'=>'country','вид діяльності'=>'site_type','діяльність'=>'site_type','cms'=>'site_type','email'=>'email','e-mail'=>'email','емейл'=>'email','телефон'=>'phone','phone'=>'phone','viber'=>'viber','вайбер'=>'viber','telegram'=>'telegram','телеграм'=>'telegram','whatsapp'=>'whatsapp','ватсап'=>'whatsapp','соцмережі'=>'socials','социальные сети'=>'socials','socials'=>'socials','мої коментарі'=>'comments','коментарі'=>'comments','comments'=>'comments','примітка'=>'comments','проєкт'=>'project_id','проект'=>'project_id','project'=>'project_id','project name'=>'project_id','project_id'=>'project_id','рекламодавець id'=>'advertiser_id','advertiser_id'=>'advertiser_id','наступний контакт'=>'next_call','next_call'=>'next_call','нагадати'=>'reminder_date','дата нагадування'=>'reminder_date','reminder_date'=>'reminder_date','останній контакт'=>'last_call','last_call'=>'last_call','результат'=>'call_status','call_status'=>'call_status','виконано'=>'done');
    return $map[$h]??sanitize_key(str_replace(' ','_',$h));
}
add_action('admin_post_uapm_call_import_preview', function () {
    if (!cmsfc_call_capable()) wp_die('Недостатньо прав.');
    check_admin_referer('uapm_call_import');
    $rows=cmsfc_call_parse_file($_FILES['call_file']??array());
    if (is_wp_error($rows)) cmsfc_call_redirect(array('error'=>rawurlencode($rows->get_error_message())));
    $token=wp_generate_password(20,false,false);
    set_transient('uapm_call_import_'.get_current_user_id().'_'.$token,$rows,30*MINUTE_IN_SECONDS);
    cmsfc_call_redirect(array('preview'=>$token));
});
add_action('admin_post_uapm_call_import_commit', function () {
    if (!cmsfc_call_capable()) wp_die('Недостатньо прав.');
    $token=sanitize_text_field(wp_unslash($_POST['token']??'')); check_admin_referer('uapm_call_import_commit_'.$token);
    $key='uapm_call_import_'.get_current_user_id().'_'.$token; $rows=get_transient($key);
    if(!is_array($rows)) cmsfc_call_redirect(array('error'=>'preview_expired'));
    $allow=array_map('absint',(array)($_POST['allow_duplicate']??array())); $added=0;$skipped=0;
    foreach($rows as $i=>$row){$d=cmsfc_call_clean($row);if(!$d['domain']){$skipped++;continue;}
        global $wpdb; $dup=$wpdb->get_var($wpdb->prepare("SELECT id FROM ".cmsfc_call_table()." WHERE domain=%s AND deleted_at IS NULL LIMIT 1",$d['domain']));
        if($dup && !in_array((int)$i,$allow,true)){$skipped++;continue;}
        $res=cmsfc_call_insert($d,(bool)$dup); if(!is_wp_error($res))$added++;else $skipped++;
    }
    delete_transient($key); cmsfc_call_redirect(array('imported'=>$added,'skipped'=>$skipped));
});
add_action('admin_post_uapm_call_export', function () {
    if(!cmsfc_call_capable())wp_die('Недостатньо прав.');
    check_admin_referer('uapm_call_export');
    global $wpdb; $rows=$wpdb->get_results("SELECT * FROM ".cmsfc_call_table()." ORDER BY id ASC",ARRAY_A); $headers=cmsfc_call_headers();
    $format=sanitize_key($_GET['format']??'csv');
    if($format==='xlsx' && !class_exists('\\ZipArchive')) wp_die('Експорт XLSX недоступний: на сервері не ввімкнено PHP ZipArchive. CSV залишається доступним.');
    if($format==='xlsx' && class_exists('\\ZipArchive')){
        $tmp=wp_tempnam('uapm-calls.xlsx');$z=new \ZipArchive();$z->open($tmp,\ZipArchive::CREATE|\ZipArchive::OVERWRITE);
        $z->addFromString('[Content_Types].xml','<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
        $z->addFromString('_rels/.rels','<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $z->addFromString('xl/workbook.xml','<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Обзвон" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $z->addFromString('xl/_rels/workbook.xml.rels','<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
        $xml='<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
        $all=array(array_values($headers)); foreach($rows as $r){$line=array();foreach($headers as $k=>$label){$v=$r[$k]??'';if($k==='done')$v=$v?'Так':'Ні';$line[]=$v;} $all[]=$line;}
        foreach($all as $ri=>$line){$xml.='<row r="'.($ri+1).'">';foreach($line as $ci=>$v){$col='';$n=$ci+1;while($n){$rem=($n-1)%26;$col=chr(65+$rem).$col;$n=(int)(($n-1)/26);} $xml.='<c r="'.$col.($ri+1).'" t="inlineStr"><is><t xml:space="preserve">'.esc_html((string)$v).'</t></is></c>';} $xml.='</row>';}
        $xml.='</sheetData></worksheet>';$z->addFromString('xl/worksheets/sheet1.xml',$xml);$z->close();
        nocache_headers();header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');header('Content-Disposition: attachment; filename="uapm-call-list.xlsx"');readfile($tmp);@unlink($tmp);exit;
    }
    nocache_headers();header('Content-Type: text/csv; charset=UTF-8');header('Content-Disposition: attachment; filename="uapm-call-list.csv"');echo "\xEF\xBB\xBF";$out=fopen('php://output','w');fputcsv($out,array_values($headers),';');foreach($rows as $r){$line=array();foreach($headers as $k=>$v)$line[]=($k==='done'?(($r[$k]??0)?'Так':'Ні'):($r[$k]??''));fputcsv($out,$line,';');}fclose($out);exit;
});
function cmsfc_call_import_from_existing() {
    global $wpdb;
    $added = 0;
    $skipped = 0;
    $merged = array();
    $sites_table = $wpdb->prefix . 'cmsf_sites';
    $site_lists_table = $wpdb->prefix . 'cmsf_lists';
    $contacts_table = $wpdb->prefix . 'cmsfc_contacts';
    $contact_lists_table = $wpdb->prefix . 'cmsfc_lists';

    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($sites_table))) === $sites_table) {
        $join = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($site_lists_table))) === $site_lists_table
            ? " LEFT JOIN {$site_lists_table} l ON l.id=s.list_id"
            : '';
        $project_select = $join ? 'l.project_ids' : "'' AS project_ids";
        $sites = $wpdb->get_results("SELECT s.*, {$project_select} FROM {$sites_table} s {$join} ORDER BY s.id ASC", ARRAY_A);
        foreach ((array) $sites as $site) {
            $domain = cmsfc_call_domain($site['domain'] ?? $site['url'] ?? '');
            if (!$domain) continue;
            $emails = array_merge(
                preg_split('/[,;\\s]+/', (string) ($site['email'] ?? ''), -1, PREG_SPLIT_NO_EMPTY),
                preg_split('/[,;\\s]+/', (string) ($site['emails'] ?? ''), -1, PREG_SPLIT_NO_EMPTY)
            );
            $project_ids = json_decode((string) ($site['project_ids'] ?? ''), true);
            $project_id = is_array($project_ids) && $project_ids ? absint(reset($project_ids)) : 0;
            if (!isset($merged[$domain])) {
                $merged[$domain] = array(
                    'domain' => $domain, 'country' => '', 'site_type' => '', 'email' => array(),
                    'phone' => '', 'viber' => '', 'telegram' => '', 'whatsapp' => '',
                    'socials' => '', 'comments' => '', 'project_id' => 0, 'source' => 'web_finder',
                );
            }
            $merged[$domain]['country'] = $merged[$domain]['country'] ?: sanitize_text_field($site['country'] ?? '');
            $merged[$domain]['site_type'] = $merged[$domain]['site_type'] ?: sanitize_text_field($site['site_type'] ?? $site['cms'] ?? '');
            $merged[$domain]['phone'] = $merged[$domain]['phone'] ?: sanitize_text_field($site['phone'] ?? '');
            $merged[$domain]['comments'] = $merged[$domain]['comments'] ?: sanitize_textarea_field($site['note'] ?? '');
            $merged[$domain]['project_id'] = $merged[$domain]['project_id'] ?: $project_id;
            foreach ($emails as $email) {
                $email = strtolower(sanitize_email(trim((string) $email)));
                if ($email !== '' && is_email($email)) $merged[$domain]['email'][$email] = $email;
            }
        }
    }

    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($contacts_table))) === $contacts_table) {
        $join = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($contact_lists_table))) === $contact_lists_table
            ? " LEFT JOIN {$contact_lists_table} l ON l.id=c.list_id"
            : '';
        $project_select = $join ? 'l.project_ids' : "'' AS project_ids";
        $contacts = $wpdb->get_results("SELECT c.email, c.source_url, {$project_select} FROM {$contacts_table} c {$join} ORDER BY c.id ASC", ARRAY_A);
        foreach ((array) $contacts as $contact) {
            $domain = cmsfc_call_domain($contact['source_url'] ?? '');
            if (!$domain) continue;
            if (!isset($merged[$domain])) {
                $merged[$domain] = array(
                    'domain' => $domain, 'country' => '', 'site_type' => '', 'email' => array(),
                    'phone' => '', 'viber' => '', 'telegram' => '', 'whatsapp' => '',
                    'socials' => '', 'comments' => '', 'project_id' => 0, 'source' => 'contact_list',
                );
            }
            $email = strtolower(sanitize_email(trim((string) ($contact['email'] ?? ''))));
            if ($email !== '' && is_email($email)) $merged[$domain]['email'][$email] = $email;
            if (empty($merged[$domain]['project_id'])) {
                $project_ids = json_decode((string) ($contact['project_ids'] ?? ''), true);
                if (is_array($project_ids) && $project_ids) $merged[$domain]['project_id'] = absint(reset($project_ids));
            }
        }
    }

    foreach ($merged as $domain => $data) {
        $data['email'] = implode(', ', array_values($data['email']));
        $existing = $wpdb->get_row($wpdb->prepare("SELECT * FROM " . cmsfc_call_table() . " WHERE domain=%s AND deleted_at IS NULL ORDER BY id ASC LIMIT 1", $domain), ARRAY_A);
        if ($existing) {
            $update = array();
            foreach (array('country','site_type','email','phone','comments') as $field) {
                if (empty($existing[$field]) && !empty($data[$field])) $update[$field] = $data[$field];
            }
            if (empty($existing['project_id']) && !empty($data['project_id'])) $update['project_id'] = absint($data['project_id']);
            if ($update) {
                $update['updated_at'] = current_time('mysql');
                $update['revision'] = max(1, (int) ($existing['revision'] ?? 1)) + 1;
                $wpdb->update(cmsfc_call_table(), $update, array('id' => (int) $existing['id']));
            }
            $skipped++;
            continue;
        }
        $result = cmsfc_call_insert($data, false);
        if (!is_wp_error($result)) $added++; else $skipped++;
    }
    return array($added, $skipped);
}
add_action('admin_post_uapm_call_sync_sources',function(){
    if(!cmsfc_call_capable())wp_die('Недостатньо прав.');
    check_admin_referer('uapm_call_sync_sources');$r=cmsfc_call_import_from_existing();
    cmsfc_call_redirect(array('synced'=>$r[0],'skipped'=>$r[1]));
});

function cmsfc_call_page() {
    if(!cmsfc_call_capable())wp_die('Недостатньо прав.');
    if (!get_transient('uapm_call_sources_synced')) { cmsfc_call_import_from_existing(); set_transient('uapm_call_sources_synced', 1, 5 * MINUTE_IN_SECONDS); }
    global $wpdb;
    $table=cmsfc_call_table();$projects=class_exists('\\UAPM_Projects')?\UAPM_Projects::get_all(array('limit'=>200,'orderby'=>'name','order'=>'ASC')):array();$has_edit=isset($_GET['edit']);$edit=absint($_GET['edit']??0);$record=$edit?$wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d",$edit),ARRAY_A):null;
    echo '<div class="wrap"><h1>Обзвон</h1><p>Єдина робоча таблиця контактів для дзвінків, нотаток та подальшого зв’язку.</p>';
    if(isset($_GET['reminder_saved']))echo '<div class="notice notice-success"><p>Дату нагадування збережено.</p></div>';
    if(isset($_GET['saved']))echo '<div class="notice notice-success"><p>Запис збережено.</p></div>';
    if(isset($_GET['imported']))echo '<div class="notice notice-success"><p>Додано: '.absint($_GET['imported']).'; пропущено: '.absint($_GET['skipped']??0).'.</p></div>';
    if(isset($_GET['synced']))echo '<div class="notice notice-success"><p>Підтягнуто нових записів: '.absint($_GET['synced']).'; наявні записи перевірено та доповнено порожні поля.</p></div>';
    if(isset($_GET['error']))echo '<div class="notice notice-error"><p>'.esc_html(sanitize_text_field(wp_unslash($_GET['error']))).'</p></div>';
    if(isset($_GET['preview'])){
        $token=sanitize_text_field(wp_unslash($_GET['preview']));$rows=get_transient('uapm_call_import_'.get_current_user_id().'_'.$token);
        if(is_array($rows)){
            echo '<h2>Перевірка імпорту — '.count($rows).' рядків</h2><p>Якщо домен уже є в таблиці, повторне додавання вимкнене. Постав галочку «Так» лише для тих дублів, які потрібно додати повторно.</p>';
            echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="uapm_call_import_commit"><input type="hidden" name="token" value="'.esc_attr($token).'">';wp_nonce_field('uapm_call_import_commit_'.$token);
            echo '<table class="widefat striped"><thead><tr><th>Додати дубль?</th><th>Домен</th><th>Країна</th><th>Email</th><th>Телефон</th></tr></thead><tbody>';
            $seen_domains=array(); foreach($rows as $i=>$row){$d=cmsfc_call_clean($row);$dup=$wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE domain=%s AND deleted_at IS NULL LIMIT 1",$d['domain']));$dup=$dup || isset($seen_domains[$d['domain']]);$seen_domains[$d['domain']]=true;echo '<tr><td>'.($dup?'<label><input type="checkbox" name="allow_duplicate[]" value="'.(int)$i.'"> Так</label>':'Ні — новий').'</td><td>'.esc_html($d['domain']).'</td><td>'.esc_html($d['country']).'</td><td>'.esc_html($d['email']).'</td><td>'.esc_html($d['phone']).'</td></tr>';}
            echo '</tbody></table><p><button class="button button-primary">Підтвердити імпорт</button> <a class="button" href="'.esc_url(admin_url('admin.php?page=uapm-finder-calls')).'">Скасувати</a></p></form>';
        }
    }
    echo '<div style="display:flex;gap:10px;flex-wrap:wrap;margin:14px 0">';
    echo '<form method="post" enctype="multipart/form-data" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="uapm_call_import_preview">';wp_nonce_field('uapm_call_import');echo '<input type="file" name="call_file" accept=".csv,.xlsx" required> <button class="button">Імпорт CSV / XLSX</button></form>';
    echo '<a class="button" href="'.esc_url(wp_nonce_url(admin_url('admin-post.php?action=uapm_call_export&format=csv'),'uapm_call_export')).'">Експорт CSV</a> <a class="button" href="'.esc_url(wp_nonce_url(admin_url('admin-post.php?action=uapm_call_export&format=xlsx'),'uapm_call_export')).'">Експорт XLSX</a>';
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="uapm_call_sync_sources">';wp_nonce_field('uapm_call_sync_sources');echo '<button class="button">Підтягнути зі списків контактів і сайтів</button></form>';
    echo '<a class="button button-primary" href="'.esc_url(admin_url('admin.php?page=uapm-finder-calls&edit=0')).'">Додати контакт</a></div>';
    if($has_edit){
        $r=$record?:array();echo '<h2>'.($record?'Редагувати контакт':'Новий контакт').'</h2><form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="uapm_call_save"><input type="hidden" name="id" value="'.(int)$edit.'">';wp_nonce_field('uapm_call_save');
        $fields=array('domain'=>'Домен','country'=>'Країна','site_type'=>'Вид діяльності','email'=>'Email','phone'=>'Телефон','viber'=>'Viber','telegram'=>'Telegram','whatsapp'=>'WhatsApp','socials'=>'Соцмережі','comments'=>'Мої коментарі');
        echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:10px;max-width:1100px">';
        foreach($fields as $k=>$label){$val=$r[$k]??'';echo '<label>'.esc_html($label).'<br>'.($k==='comments'||$k==='socials'?'<textarea name="'.$k.'" rows="3" style="width:100%">'.esc_textarea($val).'</textarea>':'<input style="width:100%" name="'.$k.'" value="'.esc_attr($val).'">').'</label>';}
        echo '</div><p><label>Нагадати <input type="date" name="reminder_date" value="'.esc_attr($r['reminder_date']??'').'"> </label></p>';
        echo '<p><label>Результат дзвінка <select name="call_status">';$statuses=array('not_called'=>'Не дзвонив','no_answer'=>'Не відповів','talked'=>'Поговорили','viber'=>'Написав у Viber','messenger'=>'Написав у месенджер','callback'=>'Передзвонити','not_interested'=>'Не цікаво','customer'=>'Клієнт');foreach($statuses as $k=>$v)echo '<option value="'.esc_attr($k).'" '.selected($r['call_status']??'not_called',$k,false).'>'.esc_html($v).'</option>';echo '</select></label> <label><input type="checkbox" name="done" value="1" '.checked(!empty($r['done']),true,false).'> Виконано</label></p>';
        echo '<p><label>Проєкт <select name="project_id"><option value="0">— не прив’язано —</option>';foreach($projects as $p)echo '<option value="'.(int)$p->id.'" '.selected((int)($r['project_id']??0),(int)$p->id,false).'>'.esc_html($p->name).'</option>';echo '</select></label> <label>Рекламодавець <select name="advertiser_id"><option value="0">— не прив’язано —</option>';$advertisers=$wpdb->get_results("SELECT id,name FROM ".$wpdb->prefix."uapm_ad_advertisers ORDER BY name ASC");foreach((array)$advertisers as $ad)echo '<option value="'.(int)$ad->id.'" '.selected((int)($r['advertiser_id']??0),(int)$ad->id,false).'>'.esc_html($ad->name).'</option>';echo '</select></label></p>';
        echo '<p>Додати запис в історію: <input name="history_result" placeholder="Результат"> <input name="history_note" class="regular-text" placeholder="Наприклад: написав у Viber, Оксана попросила передзвонити"></p><button class="button button-primary">Зберегти контакт</button></form>';
        if($record){$hist=$wpdb->get_results($wpdb->prepare("SELECT * FROM ".cmsfc_call_history_table()." WHERE record_id=%d ORDER BY id DESC LIMIT 30",$edit));echo '<h3>Історія контактів</h3><ul>';foreach($hist as $h)echo '<li>'.esc_html($h->created_at.' · '.$h->result.' · '.$h->note).'</li>';echo '</ul>';}
    }
    $project=absint($_GET['project']??0);$country=sanitize_text_field(wp_unslash($_GET['country']??''));$empty=sanitize_key($_GET['empty']??'');$search=sanitize_text_field(wp_unslash($_GET['s']??''));$where=array('deleted_at IS NULL');$args=array();
    if($project){$where[]='project_id=%d';$args[]=$project;}if($country!==''){$where[]='country=%s';$args[]=$country;}
    if($empty){$col=sanitize_key($_GET['field']??'email');$allowed=array('email','phone','viber','telegram','whatsapp','country');if(in_array($col,$allowed,true))$where[]=$empty==='empty'?"($col='' OR $col IS NULL)":"($col<>'' AND $col IS NOT NULL)";}
    $filter_fields=array('domain','country','site_type','email','phone','viber','telegram','whatsapp','comments');
    foreach($filter_fields as $ff){$fv=sanitize_text_field(wp_unslash($_GET['f_'.$ff]??''));if($fv!==''){$where[]="$ff LIKE %s";$args[]='%'.$wpdb->esc_like($fv).'%';}}
    foreach(array('email','phone','viber','telegram','whatsapp') as $ef){$ev=sanitize_key($_GET['e_'.$ef]??'');if($ev==='empty')$where[]="($ef='' OR $ef IS NULL)";elseif($ev==='filled')$where[]="($ef<>'' AND $ef IS NOT NULL)";}
    if($search){$where[]='(domain LIKE %s OR email LIKE %s OR phone LIKE %s OR comments LIKE %s)';$like='%'.$wpdb->esc_like($search).'%';array_push($args,$like,$like,$like,$like);}
    $sql="SELECT * FROM $table WHERE ".implode(' AND ',$where)." ORDER BY done ASC, id DESC LIMIT 500";
    $rows=$args?$wpdb->get_results($wpdb->prepare($sql,$args),ARRAY_A):$wpdb->get_results($sql,ARRAY_A);
    $countries=$wpdb->get_col("SELECT DISTINCT country FROM $table WHERE country<>'' ORDER BY country");
    $projects=class_exists('\\UAPM_Projects')?\UAPM_Projects::get_all(array('limit'=>200,'orderby'=>'name','order'=>'ASC')):array();
    $today = current_time('Y-m-d');
    $today_reminders = $wpdb->get_results($wpdb->prepare("SELECT id, domain, reminder_date FROM $table WHERE deleted_at IS NULL AND reminder_date=%s ORDER BY domain ASC LIMIT 200", $today), ARRAY_A);
    echo '<div style="border:1px solid #dba617;background:#fff8df;padding:12px 14px;margin:14px 0;border-radius:6px"><strong>Нагадування на сьогодні ('.count($today_reminders).')</strong>';
    if ($today_reminders) { echo '<ul style="margin:8px 0 0;display:flex;gap:12px;flex-wrap:wrap">'; foreach ($today_reminders as $reminder) { $rid=(int)$reminder['id']; echo '<li><a href="'.esc_url(admin_url('admin.php?page=uapm-finder-calls#uapm-call-record-'.$rid)).'"><strong>'.esc_html($reminder['domain']).'</strong></a> · '.esc_html($reminder['reminder_date']).'</li>'; } echo '</ul>'; } else { echo '<p style="margin:6px 0 0">На сьогодні нагадувань немає.</p>'; }
    echo '</div><h2>Контакти ('.count($rows).')</h2><form method="get"><input type="hidden" name="page" value="uapm-finder-calls"><input name="s" placeholder="Пошук домену, email, телефону" value="'.esc_attr($search).'"><select name="project"><option value="0">Усі проєкти</option>';foreach($projects as $p)echo '<option value="'.(int)$p->id.'" '.selected($project,(int)$p->id,false).'>'.esc_html($p->name).'</option>';echo '</select><select name="country"><option value="">Усі країни</option>';foreach($countries as $c)echo '<option '.selected($country,$c,false).'>'.esc_html($c).'</option>';echo '</select><select name="field"><option value="email">Email</option><option value="phone">Телефон</option><option value="viber">Viber</option></select><select name="empty"><option value="">Усі значення</option><option value="empty" '.selected($empty,'empty',false).'>Порожні</option><option value="filled" '.selected($empty,'filled',false).'>Не порожні</option></select><button class="button">Фільтрувати</button></form>';
    echo '<form method="get"><input type="hidden" name="page" value="uapm-finder-calls"><div style="overflow:auto;margin-top:12px"><table class="widefat striped" style="min-width:1600px"><thead><tr><th>Проєкт</th><th>Домен</th><th>Країна</th><th>Вид діяльності</th><th>Email</th><th>Телефон</th><th>Viber</th><th>Telegram</th><th>WhatsApp</th><th>Коментарі / результат</th><th>Виконано</th><th>Нагадати</th><th>Дії</th></tr><tr><th><select name="project" onchange="this.form.submit()"><option value="0">Усі</option>';foreach($projects as $p)echo '<option value="'.(int)$p->id.'" '.selected($project,(int)$p->id,false).'>'.esc_html($p->name).'</option>';echo '</select></th>';
    foreach(array('domain'=>'Домен','country'=>'Країна','site_type'=>'Діяльність','email'=>'Email','phone'=>'Телефон','viber'=>'Viber','telegram'=>'Telegram','whatsapp'=>'WhatsApp','comments'=>'Коментар') as $fk=>$fl){echo '<th><input style="width:100px" name="f_'.$fk.'" value="'.esc_attr(wp_unslash($_GET['f_'.$fk]??'')).'" placeholder="'.esc_attr($fl).'">';if(in_array($fk,array('email','phone','viber','telegram','whatsapp'),true)){echo '<select name="e_'.$fk.'"><option value="">Усі</option><option value="empty" '.selected($_GET['e_'.$fk]??'','empty',false).'>Порожні</option><option value="filled" '.selected($_GET['e_'.$fk]??'','filled',false).'>Не порожні</option></select>';}echo '</th>';}
    echo '<th>—</th><th>—</th><th><button class="button">Фільтр</button> <a href="'.esc_url(admin_url('admin.php?page=uapm-finder-calls')).'">Скинути</a></th></tr></thead><tbody>';
    foreach($rows as $r){$pname='';foreach($projects as $p)if((int)$p->id===(int)$r['project_id']){$pname=$p->name;break;}$style=!empty($r['done'])?'background:#e2f6e8;':'';echo '<tr id="uapm-call-record-'.(int)$r['id'].'" style="'.$style.'"><td>'.esc_html($pname).'</td><td>'.esc_html($r['domain']).'</td><td>'.esc_html($r['country']).'</td><td>'.esc_html($r['site_type']).'</td><td>'.esc_html($r['email']).'</td><td>'.esc_html($r['phone']).'</td><td>'.esc_html($r['viber']).'</td><td>'.esc_html($r['telegram']).'</td><td>'.esc_html($r['whatsapp']).'</td><td>'.esc_html($r['comments']).'<br><small>'.esc_html($r['call_status']).'</small></td><td>'.(!empty($r['done'])?'Так':'Ні').'</td><td><input aria-label="Нагадати" title="Нагадати" type="date" value="'.esc_attr($r['reminder_date']??'').'" data-url="'.esc_url(wp_nonce_url(admin_url('admin-post.php?action=uapm_call_set_reminder&id='.(int)$r['id']),'uapm_call_set_reminder_'.(int)$r['id'])).'" onchange="window.location.href=this.dataset.url+&quot;&amp;reminder_date=&quot;+encodeURIComponent(this.value)" style="width:130px"></td><td><a href="'.esc_url(admin_url('admin.php?page=uapm-finder-calls&edit='.(int)$r['id'])).'">Редагувати</a> · <a href="'.esc_url(wp_nonce_url(admin_url('admin-post.php?action=uapm_call_toggle_done&id='.(int)$r['id'].'&done='.(empty($r['done'])?1:0)),'uapm_call_done_'.(int)$r['id'])).'">'.(empty($r['done'])?'Виконано':'Повернути').'</a> · <a onclick="return confirm(\'Видалити запис?\')" href="'.esc_url(wp_nonce_url(admin_url('admin-post.php?action=uapm_call_delete&id='.(int)$r['id']),'uapm_call_delete_'.(int)$r['id'])).'">Видалити</a></td></tr>';}
    if(!$rows)echo '<tr><td colspan="13">Записів поки немає. Імпортуй CSV/XLSX або підтягни з готових списків.</td></tr>';
    echo '</tbody></table></div></form><style>tr[id^="uapm-call-record-"]:target{outline:3px solid #dba617;outline-offset:-3px;background:#fff0b3!important}</style><p class="description">Показано до 500 записів. Дублікати за доменом дозволяються лише після явного підтвердження під час імпорту.</p></div>';
}
