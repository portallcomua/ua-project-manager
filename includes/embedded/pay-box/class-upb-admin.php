<?php
namespace UAPM\PayBox;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class UPB_Admin {

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_uapm_upb_save_service', array( __CLASS__, 'save_service' ) );
		add_action( 'admin_post_uapm_upb_test_whitelist', array( __CLASS__, 'test_whitelist' ) );
		// The inline editor saves through admin-ajax.php; retain admin-post for regular form submissions.
		add_action( 'wp_ajax_uapm_upb_save_service', array( __CLASS__, 'save_service' ) );
		add_action( 'admin_post_uapm_upb_delete_service', array( __CLASS__, 'delete_service' ) );
		add_action( 'admin_post_uapm_upb_save_settings', array( __CLASS__, 'save_settings' ) );
		add_action( 'admin_post_uapm_upb_sync_freemius', array( __CLASS__, 'sync_freemius' ) );
		add_action( 'admin_post_uapm_upb_grant_manual', array( __CLASS__, 'grant_manual' ) );
		add_action( 'admin_post_uapm_upb_revoke_manual', array( __CLASS__, 'revoke_manual' ) );
		add_action( 'admin_notices', array( __CLASS__, 'missing_url_notice' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( UPB_FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=uapm-paybox-services' ) ) . '">Послуги</a>' );
		return $links;
	}

	/** Нагадування про активні послуги без жодного способу оплати. */
	public static function missing_url_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$missing = array();
		foreach ( UPB_Services::all() as $s ) {
			$freemius_ready = ! empty( $s['freemius_product_id'] ) && ! empty( $s['freemius_plan_id'] ) && ! empty( $s['freemius_secret_key'] );
			$privat_ready   = ! empty( $s['privat_konvert_enabled'] ) && '' !== ( ! empty( $s['privat_konvert_url'] ) ? $s['privat_konvert_url'] : (string) UPB_Settings::get( 'privat_default_url' ) );
			if ( ! empty( $s['enabled'] ) && ! $freemius_ready && ! $privat_ready ) {
				$missing[] = esc_html( $s['name'] );
			}
		}
		if ( $missing ) {
			printf(
				'<div class="notice notice-warning"><p><strong>UA Pay Box:</strong> налаштуйте Freemius або Приват Конверт для: %s. <a href="%s">Відкрити послуги</a></p></div>',
				implode( ', ', $missing ), // phpcs:ignore -- уже екрановано вище
				esc_url( admin_url( 'admin.php?page=uapm-paybox-services' ) )
			);
		}
	}

	public static function menu() {
		add_submenu_page( 'uapm', 'Оплати — послуги Pay Box', 'Оплати: послуги', 'manage_options', 'uapm-paybox-services', array( __CLASS__, 'page_services' ) );
		add_submenu_page( 'uapm', 'PRO ліцензії та Приват Конверт', 'Оплати: PRO ліцензії', 'manage_options', 'uapm-paybox-premiums', array( __CLASS__, 'page_premiums' ) );
		add_submenu_page( 'uapm', 'Налаштування Pay Box', 'Оплати: налаштування', 'manage_options', 'uapm-paybox-settings', array( __CLASS__, 'page_settings' ) );
	}

	public static function assets( $hook ) {
		if ( false === strpos( $hook, 'upb' ) && false === strpos( $hook, 'uapm-paybox-' ) && false === strpos( $hook, 'uapm-projects' ) ) {
			return;
		}
		wp_enqueue_media();
		wp_enqueue_style( 'upb-admin', UPB_URL . 'assets/css/admin.css', array(), UPB_VERSION );
	}

	private static function url( $page, array $args = array() ) {
		return add_query_arg( $args, admin_url( 'admin.php?page=' . $page ) );
	}

	private static function guard() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Недостатньо прав.' );
		}
	}

	private static function notice() {
		$map = array(
			'saved'         => array( 'updated', 'Послугу збережено.' ),
			'deleted'       => array( 'updated', 'Послугу видалено.' ),
			'settings'      => array( 'updated', 'Налаштування збережено.' ),
			'fs_synced'     => array( 'updated', 'Дані та ціну Freemius (+ курс НБУ) успішно оновлено.' ),
			'fs_sync_err'   => array( 'error', 'Не вдалося отримати ціну з Freemius. Перевірте Product ID, Plan ID та API Bearer Token.' ),
			'manual_granted'=> array( 'updated', 'PRO-доступ успішно активовано.' ),
			'manual_revoked'=> array( 'updated', 'PRO-доступ скасовано.' ),
			'manual_err'    => array( 'error', 'Вкажіть коректну послугу та email або домен для активації PRO.' ),
			'err_required'  => array( 'error', 'Заповніть назву послуги та налаштуйте Freemius (Product ID, Plan ID, Secret Key) або Приват Конверт (URL).' ),
			'save_failed'   => array( 'error', 'Помилка збереження послуги. Дані не підтверджені після запису в базу WordPress.' ),
		);
		$key = isset( $_GET['upb_notice'] ) ? sanitize_key( wp_unslash( $_GET['upb_notice'] ) ) : '';
		if ( isset( $map[ $key ] ) ) {
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( 'error' === $map[ $key ][0] ? 'error' : 'success' ), esc_html( $map[ $key ][1] ) );
		}
	}

	/* ================================================================== */
	/* Контроль Преміумів (Freemius + Приват Конверт + Білий лист)       */
	/* ================================================================== */
	public static function page_premiums() {
		self::guard();
		global $wpdb;
		$table    = $wpdb->prefix . 'upb_licenses';
		$services = UPB_Services::all();
		ksort( $services );
		$per   = 50;
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		$s     = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$where = '1=1';
		$args  = array();
		if ( '' !== $s ) {
			$like  = '%' . $wpdb->esc_like( $s ) . '%';
			$where = '(email LIKE %s OR license_id LIKE %s)';
			$args  = array( $like, $like );
		}
		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where}";
		$total     = (int) ( $args ? $wpdb->get_var( $wpdb->prepare( $count_sql, $args ) ) : $wpdb->get_var( $count_sql ) );
		$list_sql  = "SELECT * FROM {$table} WHERE {$where} ORDER BY updated_at DESC, id DESC LIMIT %d OFFSET %d";
		$list_args = array_merge( $args, array( $per, ( $paged - 1 ) * $per ) );
		$rows      = $wpdb->get_results( $wpdb->prepare( $list_sql, $list_args ) );
		$pages     = max( 1, (int) ceil( $total / $per ) );

		$pending_privat = class_exists( '\\UAPM_Payments' ) ? \UAPM_Payments::get_all( array( 'status' => 'pending', 'limit' => 50 ) ) : array();
		?>
		<div class="wrap upb-wrap">
			<?php if ( class_exists( '\\UAPM_Admin' ) ) { \UAPM_Admin::render_breadcrumb( 'Оплати', 'PRO ліцензії та Приват Конверт' ); } ?>
			<h1>PRO ліцензії (Freemius, Приват Конверт, Подарунок / Білий лист)</h1>
			<?php self::notice(); ?>
			<p>Перевірка заявок на оплату через Приват Конверт (PRO уже активовано; тут адміністратор лише підтверджує оплату або скасовує доступ), ручне надання PRO («собі / куму») та перегляд ліцензій Freemius.</p>

			<div style="background:#fff;border:1px solid #c3c4c7;border-radius:6px;padding:16px;margin:14px 0;">
				<h2 style="margin-top:0;">🎁 Подарувати / активувати PRO вручну (1 клік)</h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;">
					<input type="hidden" name="action" value="uapm_upb_grant_manual">
					<?php wp_nonce_field( 'uapm_upb_grant_manual' ); ?>
					<div>
						<label><strong>Послуга / проєкт</strong><br>
						<select name="service_id" required>
							<?php foreach ( $services as $sid => $svc ) : ?>
								<option value="<?php echo (int) $sid; ?>"><?php echo esc_html( $svc['name'] . ' (#' . $sid . ')' ); ?></option>
							<?php endforeach; ?>
						</select></label>
					</div>
					<div>
						<label><strong>Тип</strong><br>
						<select name="target_type">
							<option value="email">Email</option>
							<option value="domain">Домен сайту</option>
						</select></label>
					</div>
					<div>
						<label><strong>Email або домен</strong><br>
						<input type="text" name="target" class="regular-text" required placeholder="user@gmail.com або example.com"></label>
					</div>
					<div>
						<label><strong>Термін</strong><br>
						<select name="term_days">
							<option value="9999">Безстроково (9999 дн.)</option>
							<option value="365">1 рік (365 дн.)</option>
							<option value="30">1 місяць (30 дн.)</option>
						</select></label>
					</div>
					<div>
						<label><strong>Джерело</strong><br>
						<select name="env">
							<option value="gift">Подарунок / собі</option>
							<option value="privat_konvert">Приват Конверт</option>
							<option value="manual">Ручна активація</option>
						</select></label>
					</div>
					<div>
						<button type="submit" class="button button-primary">Активувати PRO</button>
					</div>
				</form>
			</div>

			<?php if ( ! empty( $pending_privat ) ) : ?>
				<div style="background:#fff8e5;border:1px solid #dba617;border-radius:6px;padding:14px 16px;margin:14px 0;">
					<h2 style="margin-top:0;">⏳ Privat Konvert: доступ активовано, очікується перевірка оплати (<?php echo count( $pending_privat ); ?>)</h2>
					<table class="widefat striped">
						<thead><tr><th>ID</th><th>Проєкт ID</th><th>Email / Домен</th><th>Сума</th><th>Дата</th><th>Дія</th></tr></thead>
						<tbody>
						<?php foreach ( $pending_privat as $p ) : ?>
							<tr>
								<td><strong>#<?php echo (int) $p->id; ?></strong></td>
								<td><?php echo (int) $p->project_id; ?></td>
								<td><code><?php echo esc_html( $p->activation_target ); ?></code> (<?php echo esc_html( $p->activation_type ); ?>)</td>
								<td><?php echo esc_html( $p->amount . ' ' . $p->currency ); ?></td>
								<td><?php echo esc_html( $p->created_at ); ?></td>
								<td>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:6px;">
										<input type="hidden" name="action" value="uapm_confirm_payment">
										<input type="hidden" name="payment_id" value="<?php echo (int) $p->id; ?>">
										<?php wp_nonce_field( 'uapm_confirm_payment' ); ?>
										<button type="submit" class="button button-primary button-small">✓ Підтвердити отримання оплати</button>
									</form>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;">
										<input type="hidden" name="action" value="uapm_revoke_payment">
										<input type="hidden" name="payment_id" value="<?php echo (int) $p->id; ?>">
										<input type="hidden" name="reason" value="Оплата не надійшла на Приват Конверт">
										<?php wp_nonce_field( 'uapm_revoke_payment' ); ?>
										<button type="submit" class="button button-small" onclick="return confirm('Відхилити заявку?');">✕ Не надійшла</button>
									</form>
								</td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>

			<form method="get" class="upb-search">
				<input type="hidden" name="page" value="uapm-paybox-premiums">
				<input type="search" name="s" value="<?php echo esc_attr( $s ); ?>" placeholder="Email, domain:site.com або ID ліцензії">
				<button class="button">Пошук</button>
				<?php if ( '' !== $s ) : ?><a class="button-link" href="<?php echo esc_url( self::url( 'uapm-paybox-premiums' ) ); ?>">Скинути</a><?php endif; ?>
			</form>
			<table class="widefat striped upb-table">
				<thead><tr><th>Оновлено</th><th>Послуга</th><th>Email або Домен</th><th>ID ліцензії</th><th>Оплата</th><th>Джерело / Середовище</th><th>Діє до</th><th>Статус</th><th>Дія</th></tr></thead>
				<tbody>
				<?php if ( ! $rows ) : ?><tr><td colspan="9">Ліцензій поки немає.</td></tr><?php endif; ?>
				<?php foreach ( $rows as $r ) :
					$sid          = (int) $r->service_id;
					$service_name = isset( $services[ $sid ]['name'] ) ? $services[ $sid ]['name'] : 'Послуга #' . $sid;
					$status       = 'active' === $r->status ? 'Активна' : ( 'revoked' === $r->status ? 'Скасована / заблокована' : esc_html( $r->status ) );
					$env          = ! empty( $r->environment ) ? $r->environment : 'production';
					$paid_amt     = isset( $r->payment_amount ) ? (float) $r->payment_amount : 0.0;
					$paid_cur     = isset( $r->payment_currency ) ? (string) $r->payment_currency : '';
					$is_manual    = in_array( $env, array( 'privat_konvert', 'manual', 'gift', 'whitelist' ), true );
					$target_raw   = (string) $r->email;
					$target_type  = ( 0 === strpos( $target_raw, 'domain:' ) ) ? 'domain' : 'email';
					$target_clean = ( 'domain' === $target_type ) ? substr( $target_raw, 7 ) : $target_raw;
					$env_badge    = '<strong style="color:#0a7d32">Production</strong>';
					if ( 'sandbox' === $env ) {
						$env_badge = '<strong style="color:#b45309">Sandbox</strong>';
					} elseif ( 'privat_konvert' === $env ) {
						$env_badge = '<strong style="color:#1d4ed8">Приват Конверт</strong>';
					} elseif ( 'gift' === $env ) {
						$env_badge = '<strong style="color:#7c3aed">Подарунок / собі</strong>';
					} elseif ( 'manual' === $env || 'whitelist' === $env ) {
						$env_badge = '<strong style="color:#0369a1">' . esc_html( $env ) . '</strong>';
					}
				?>
				<tr>
					<td><?php echo esc_html( $r->updated_at ); ?></td>
					<td><?php echo esc_html( $service_name ); ?> <span class="upb-id">ID <?php echo $sid; ?></span></td>
					<td><?php echo esc_html( $r->email ? $r->email : '—' ); ?></td>
					<td><code><?php echo esc_html( $r->license_id ); ?></code></td>
					<td><?php echo $paid_amt > 0 ? esc_html( number_format_i18n( $paid_amt, 2 ) . ' ' . $paid_cur ) : '—'; ?></td>
					<td><?php echo $env_badge; // phpcs:ignore ?></td>
					<td><?php echo (int) $r->expires ? esc_html( UPB_Util::fmt_ts( (int) $r->expires ) ) : 'Безстроково'; ?></td>
					<td><?php echo esc_html( $status ); ?></td>
					<td>
						<?php if ( $is_manual && 'active' === $r->status && '' !== $target_clean ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;" onsubmit="return confirm('Заблокувати / скасувати PRO для <?php echo esc_js( $target_clean ); ?>?');">
								<input type="hidden" name="action" value="uapm_upb_revoke_manual">
								<input type="hidden" name="service_id" value="<?php echo $sid; ?>">
								<input type="hidden" name="target_type" value="<?php echo esc_attr( $target_type ); ?>">
								<input type="hidden" name="target" value="<?php echo esc_attr( $target_clean ); ?>">
								<?php wp_nonce_field( 'uapm_upb_revoke_manual_' . $sid ); ?>
								<button type="submit" class="button button-small">Заблокувати PRO</button>
							</form>
						<?php elseif ( $is_manual && 'revoked' === $r->status && '' !== $target_clean ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
								<input type="hidden" name="action" value="uapm_upb_grant_manual">
								<input type="hidden" name="service_id" value="<?php echo $sid; ?>">
								<input type="hidden" name="target_type" value="<?php echo esc_attr( $target_type ); ?>">
								<input type="hidden" name="target" value="<?php echo esc_attr( $target_clean ); ?>">
								<input type="hidden" name="term_days" value="9999">
								<input type="hidden" name="env" value="<?php echo esc_attr( $env ); ?>">
								<?php wp_nonce_field( 'uapm_upb_grant_manual' ); ?>
								<button type="submit" class="button button-small">Поновити PRO</button>
							</form>
						<?php else : ?>
							—
						<?php endif; ?>
					</td>
				</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php if ( $pages > 1 ) : ?><div class="tablenav"><div class="tablenav-pages"><?php echo wp_kses_post( paginate_links( array( 'base' => add_query_arg( 'paged', '%#%' ), 'format' => '', 'current' => $paged, 'total' => $pages, 'prev_text' => '«', 'next_text' => '»' ) ) ); ?></div></div><?php endif; ?>
		</div>
		<?php
	}

	public static function grant_manual() {
		self::guard();
		check_admin_referer( 'uapm_upb_grant_manual' );
		$sid   = isset( $_POST['service_id'] ) ? absint( $_POST['service_id'] ) : 0;
		$type  = isset( $_POST['target_type'] ) && 'domain' === $_POST['target_type'] ? 'domain' : 'email';
		$raw   = isset( $_POST['target'] ) ? sanitize_text_field( wp_unslash( $_POST['target'] ) ) : '';
		$term  = isset( $_POST['term_days'] ) ? absint( $_POST['term_days'] ) : 9999;
		$env   = isset( $_POST['env'] ) ? sanitize_key( wp_unslash( $_POST['env'] ) ) : 'gift';
		if ( ! in_array( $env, array( 'gift', 'privat_konvert', 'manual', 'whitelist' ), true ) ) {
			$env = 'gift';
		}
		$ok = UPB_Freemius::activate_manual_license( $sid, $raw, $type, $term, 0, 'UAH', $env );
		wp_safe_redirect( self::url( 'uapm-paybox-premiums', array( 'upb_notice' => $ok ? 'manual_granted' : 'manual_err' ) ) );
		exit;
	}

	public static function revoke_manual() {
		self::guard();
		$sid = isset( $_POST['service_id'] ) ? absint( $_POST['service_id'] ) : 0;
		check_admin_referer( 'uapm_upb_revoke_manual_' . $sid );
		$type = isset( $_POST['target_type'] ) && 'domain' === $_POST['target_type'] ? 'domain' : 'email';
		$raw  = isset( $_POST['target'] ) ? sanitize_text_field( wp_unslash( $_POST['target'] ) ) : '';
		UPB_Freemius::revoke_manual_license( $sid, $raw, $type );
		wp_safe_redirect( self::url( 'uapm-paybox-premiums', array( 'upb_notice' => 'manual_revoked' ) ) );
		exit;
	}

	/* ================================================================== */
	/* Послуги                                                             */
	/* ================================================================== */
	public static function page_services() {
		self::guard();
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
		if ( 'add' === $action || 'edit' === $action ) {
			self::service_form( 'edit' === $action && isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0 );
			return;
		}
		$services = UPB_Services::all();
		// Групуємо лише точні дублі назв без втрати записів
		$groups = array();
		foreach ( $services as $service_id => $service ) {
			$name_key = strtolower( trim( preg_replace( '/\s+/u', ' ', (string) ( $service['name'] ?? '' ) ) ) );
			if ( '' === $name_key ) { $name_key = 'service-' . (int) $service_id; }
			if ( ! isset( $groups[ $name_key ] ) ) { $groups[ $name_key ] = array(); }
			$groups[ $name_key ][ (int) $service_id ] = $service;
		}
		$services = array();
		foreach ( $groups as $group ) {
			$primary_id = (int) array_key_first( $group );
			foreach ( $group as $candidate_id => $candidate ) {
				$candidate_ready = ( ! empty( $candidate['freemius_product_id'] ) && ! empty( $candidate['freemius_plan_id'] ) && ! empty( $candidate['freemius_secret_key'] ) ) || ! empty( $candidate['privat_konvert_enabled'] );
				$primary = $group[ $primary_id ];
				$primary_ready = ( ! empty( $primary['freemius_product_id'] ) && ! empty( $primary['freemius_plan_id'] ) && ! empty( $primary['freemius_secret_key'] ) ) || ! empty( $primary['privat_konvert_enabled'] );
				if ( $candidate_ready && ! $primary_ready ) { $primary_id = (int) $candidate_id; }
			}
			$primary = $group[ $primary_id ];
			$duplicate_ids = array_values( array_diff( array_map( 'intval', array_keys( $group ) ), array( $primary_id ) ) );
			if ( $duplicate_ids ) { $primary['_uapm_duplicate_ids'] = $duplicate_ids; }
			$services[ $primary_id ] = $primary;
		}
		$sort_order = isset( $_GET['order'] ) && 'DESC' === strtoupper( sanitize_text_field( wp_unslash( $_GET['order'] ) ) ) ? 'DESC' : 'ASC';
		uasort( $services, static function ( $a, $b ) use ( $sort_order ) {
			$an = trim( (string) ( $a['name'] ?? '' ) );
			$bn = trim( (string) ( $b['name'] ?? '' ) );
			if ( function_exists( 'mb_strtolower' ) ) {
				$an = mb_strtolower( $an, 'UTF-8' );
				$bn = mb_strtolower( $bn, 'UTF-8' );
			}
			$cmp = strnatcasecmp( $an, $bn );
			return 'DESC' === $sort_order ? -$cmp : $cmp;
		} );
		$nbu = UPB_Freemius::nbu_usd_rate();
		?>
		<div class="wrap upb-wrap">
			<?php if ( class_exists( '\\UAPM_Admin' ) ) { \UAPM_Admin::render_breadcrumb( 'Оплати', 'Послуги Pay Box' ); } ?>
			<h1 class="wp-heading-inline">Послуги Pay Box</h1>
			<a href="<?php echo esc_url( self::url( 'uapm-paybox-services', array( 'action' => 'add' ) ) ); ?>" class="page-title-action">Додати послугу</a>
			<?php if ( $nbu > 0 ) : ?><span style="margin-left:12px;color:#50575e;">Курс НБУ USD: <strong><?php echo esc_html( number_format( $nbu, 2, '.', ' ' ) ); ?> грн</strong></span><?php endif; ?>
			<hr class="wp-header-end">
			<?php self::notice(); ?>

			<table class="widefat striped">
				<thead><tr><th>ID</th><th><a href="<?php echo esc_url( add_query_arg( array( 'order' => 'ASC' === $sort_order ? 'DESC' : 'ASC' ), self::url( 'uapm-paybox-services' ) ) ); ?>" style="text-decoration:none;color:inherit;">Назва / плагін<?php echo 'DESC' === $sort_order ? ' ▼' : ' ▲'; ?></a></th><th>Призначення</th><th>Вартість</th><th>Платіжні системи</th><th>Шорткод</th><th>PHP-перевірка</th><th>Статус</th><th></th></tr></thead>
				<tbody>
				<?php if ( ! $services ) : ?>
					<tr><td colspan="9">Послуг ще немає. Натисніть «Додати послугу».</td></tr>
				<?php endif; ?>
				<?php foreach ( $services as $id => $s ) :
					$fs_ok = ! empty( $s['freemius_product_id'] ) && ! empty( $s['freemius_plan_id'] ) && ! empty( $s['freemius_secret_key'] );
					$pk_ok = ! empty( $s['privat_konvert_enabled'] ) && '' !== ( ! empty( $s['privat_konvert_url'] ) ? $s['privat_konvert_url'] : (string) UPB_Settings::get( 'privat_default_url' ) );
					$methods = array();
					if ( $fs_ok ) { $methods[] = 'Freemius'; }
					if ( $pk_ok ) { $methods[] = 'Приват Конверт'; }
				?>
					<tr>
						<td><strong><?php echo (int) $id; ?></strong></td>
						<td><a href="<?php echo esc_url( self::url( 'uapm-paybox-services', array( 'action' => 'edit', 'id' => (int) $id ) ) ); ?>"><strong><?php echo esc_html( $s['name'] ); ?></strong></a><?php if ( ! empty( $s['slug'] ) ) : ?><br><span class="upb-id"><?php echo esc_html( $s['slug'] ); ?></span><?php endif; ?><?php if ( ! $fs_ok && ! $pk_ok ) : ?><br><strong style="color:#b32d2e">⚠️ Оплату не налаштовано</strong><?php endif; ?><?php if ( ! empty( $s['_uapm_duplicate_ids'] ) ) : ?><br><small>Збережені дублікати: <?php foreach ( $s['_uapm_duplicate_ids'] as $duplicate_id ) : ?><a href="<?php echo esc_url( self::url( 'uapm-paybox-services', array( 'action' => 'edit', 'id' => (int) $duplicate_id ) ) ); ?>">#<?php echo (int) $duplicate_id; ?></a> <?php endforeach; ?></small><?php endif; ?></td>
						<td><?php echo esc_html( ( $s['service_type'] ?? 'license' ) === 'advertising' ? 'Реклама' : 'PRO / ліцензія' ); ?></td>
						<td><?php echo esc_html( $s['price'] ); ?></td>
						<td><?php echo $methods ? esc_html( implode( ' + ', $methods ) ) : '—'; ?></td>
						<td><input type="text" readonly class="upb-code" value="[universal_pay_box id=&quot;<?php echo (int) $id; ?>&quot;]" onclick="this.select()"></td>
						<td><input type="text" readonly class="upb-code" value="wcc_check_user_premium($user_id, <?php echo (int) $id; ?>)" onclick="this.select()"></td>
						<td><?php echo ! empty( $s['enabled'] ) ? '🟢 Увімкнено' : '⚪ Вимкнено'; ?></td>
						<td class="upb-actions">
							<a href="<?php echo esc_url( self::url( 'uapm-paybox-services', array( 'action' => 'edit', 'id' => $id ) ) ); ?>">Редагувати</a> |
							<a class="upb-del" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=uapm_upb_delete_service&id=' . (int) $id ), 'uapm_upb_delete_' . (int) $id ) ); ?>" onclick="return confirm('Видалити послугу?');">Видалити</a>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	private static function service_form( $id ) {
		$svc = $id ? UPB_Services::get( $id ) : null;
		if ( $id && ! $svc ) {
			echo '<div class="wrap"><p>Послугу не знайдено.</p></div>';
			return;
		}
		$v = $svc ? wp_parse_args( $svc, UPB_Services::defaults() ) : UPB_Services::defaults();
		$pricing = $id ? UPB_Freemius::service_pricing( $v ) : array();
		if ( ! empty( $pricing['usd_price'] ) ) {
			$price_hint = '$' . number_format( (float) $pricing['usd_price'], 2, '.', '' ) . ( ! empty( $pricing['uah_price'] ) ? ' / ' . number_format( (float) $pricing['uah_price'], 0, '.', ' ' ) . ' грн (НБУ: ' . number_format( (float) $pricing['exchange_rate'], 2, '.', '' ) . ')' : '' );
			if ( '' === $v['price'] ) {
				$v['price'] = $price_hint;
			}
		} else {
			$price_hint = '';
		}
		?>
		<div class="wrap upb-wrap">
			<?php if ( class_exists( '\\UAPM_Admin' ) ) { \UAPM_Admin::render_breadcrumb( 'Оплати', $id ? 'Редагувати послугу #' . (int) $id : 'Нова послуга', self::url( 'uapm-paybox-services' ) ); } ?>
			<h1><?php echo $id ? 'Редагувати послугу #' . (int) $id : 'Нова послуга'; ?></h1>
			<?php self::notice(); ?>

			<?php if ( $id && ! empty( $v['freemius_product_id'] ) && ! empty( $v['freemius_plan_id'] ) && ! empty( $v['freemius_api_token'] ) ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom:12px;">
					<input type="hidden" name="action" value="uapm_upb_sync_freemius">
					<input type="hidden" name="id" value="<?php echo (int) $id; ?>">
					<?php wp_nonce_field( 'uapm_upb_sync_freemius_' . (int) $id ); ?>
					<button type="submit" class="button button-secondary">🔄 Отримати дані та ціну з Freemius (+ курс НБУ)</button>
					<?php if ( $price_hint ) : ?>
						<span style="margin-left:10px;color:#0a7d32;font-weight:600;">Актуально: <?php echo esc_html( $price_hint ); ?></span>
					<?php endif; ?>
				</form>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="uapm_upb_save_service">
				<input type="hidden" name="id" value="<?php echo (int) $id; ?>">
				<?php wp_nonce_field( 'uapm_upb_save_service_' . (int) $id ); ?>

				<table class="form-table" role="presentation">
					<tr>
						<th><label for="upb-service-type">Призначення послуги</label></th>
						<td><select id="upb-service-type" name="svc[service_type]"><option value="license" <?php selected( $v['service_type'] ?? 'license', 'license' ); ?>>PRO / ліцензія розширення</option><option value="advertising" <?php selected( $v['service_type'] ?? 'license', 'advertising' ); ?>>Розміщення реклами</option></select></td>
					</tr>
					<tr>
						<th><label for="upb-payment-mode">Спосіб оплати</label></th>
						<td>
							<select id="upb-payment-mode" name="svc[payment_mode]">
								<option value="freemius" <?php selected( $v['payment_mode'], 'freemius' ); ?>>Тільки Freemius</option>
								<option value="privat" <?php selected( $v['payment_mode'], 'privat' ); ?>>Тільки Приват Конверт</option>
								<option value="both" <?php selected( $v['payment_mode'], 'both' ); ?>>Обидва (Freemius + Приват Конверт)</option>
							</select>
						</td>
					</tr>
					<tr>
						<th><label for="upb-slug">Slug плагіна</label></th>
						<td><input id="upb-slug" name="svc[slug]" type="text" class="regular-text code" value="<?php echo esc_attr( $v['slug'] ); ?>" placeholder="voice-add-woocommerce"></td>
					</tr>
					<tr>
						<th><label for="upb-name">Назва послуги *</label></th>
						<td><input id="upb-name" name="svc[name]" type="text" class="regular-text" required value="<?php echo esc_attr( $v['name'] ); ?>" placeholder="Напр., Voice ADD PRO"></td>
					</tr>
					<tr>
						<th><label for="upb-price">Вартість (текст / грн або $)</label></th>
						<td><input id="upb-price" name="svc[price]" type="text" class="regular-text" value="<?php echo esc_attr( $v['price'] ); ?>" placeholder="Автоматично з Freemius або напр. 250 грн">
						<?php if ( $price_hint ) : ?><p class="description">Синхронізовано з Freemius: <?php echo esc_html( $price_hint ); ?></p><?php endif; ?></td>
					</tr>
					<tr>
						<th><label for="upb-desc">Короткий опис (на картці)</label></th>
						<td><textarea id="upb-desc" name="svc[description]" rows="3" class="large-text"><?php echo esc_textarea( $v['description'] ); ?></textarea></td>
					</tr>

					<tr><th colspan="2"><hr><h2>💳 Оплата через Приват Конверт + перевірка «Чий Крим?»</h2><p class="description">Покупець вводить email/домен, відповідає на запитання «Чий Крим?» і переходить за вашим посиланням. PRO активується одразу після переходу; заявка залишається в очікуванні перевірки оплати. Якщо кошти не надійшли, адміністратор скасовує доступ.</p></th></tr>
					<tr>
						<th>Приват Конверт</th>
						<td><label><input type="checkbox" name="svc[privat_konvert_enabled]" value="1" <?php checked( ! empty( $v['privat_konvert_enabled'] ) ); ?>> Увімкнути оплату на карту / Приват Конверт</label></td>
					</tr>
					<tr>
						<th><label for="upb-pk-url">Посилання Приват Конверт</label></th>
						<td><input id="upb-pk-url" name="svc[privat_konvert_url]" type="url" class="large-text" value="<?php echo esc_attr( $v['privat_konvert_url'] ); ?>" placeholder="https://www.privat24.ua/send/..."><p class="description">Залиште URL порожнім, щоб використовувати один спільний Приват Конверт із загальних налаштувань Pay Box для всіх плагінів.</p><?php $default_konvert = (string) UPB_Settings::get( 'privat_default_url' ); if ( $default_konvert ) : ?><p><a href="<?php echo esc_url( $default_konvert ); ?>" target="_blank" rel="noopener">Загальний Приват-Конверт: <?php echo esc_html( $default_konvert ); ?></a> <button type="button" class="button" id="upb-use-default-kover">Додати в поле</button></p><script>document.getElementById('upb-use-default-kover')?.addEventListener('click',function(){var f=document.getElementById('upb-pk-url');if(f){f.value=<?php echo wp_json_encode( $default_konvert ); ?>;f.dispatchEvent(new Event('change',{bubbles:true}));}});</script><?php endif; ?></td>
					</tr>
					<tr>
						<th><label for="upb-pk-payee">Отримувач / примітка карти</label></th>
						<td><input id="upb-pk-payee" name="svc[privat_konvert_payee]" type="text" class="regular-text" value="<?php echo esc_attr( $v['privat_konvert_payee'] ); ?>" placeholder="ПІБ або назва конверту"></td>
					</tr>
					<tr>
						<th><label for="upb-pk-details">Інструкція для покупця (передоплата)</label></th>
						<td><textarea id="upb-pk-details" name="svc[privat_konvert_details]" rows="3" class="large-text"><?php echo esc_textarea( $v['privat_konvert_details'] ); ?></textarea></td>
					</tr>
					<tr>
						<th><label for="upb-pk-identity">До чого прив’язати ліцензію</label></th>
						<td>
							<?php if ( ( $v['slug'] ?? '' ) === 'ua-admin-menu' ) : ?>
								<input type="hidden" name="svc[privat_konvert_identity]" value="domain"><strong>Домен сайту — один сайт + localhost</strong>
							<?php else : ?>
								<select id="upb-pk-identity" name="svc[privat_konvert_identity]">
									<option value="domain" <?php selected( $v['privat_konvert_identity'], 'domain' ); ?>>Домен</option>
									<option value="email" <?php selected( $v['privat_konvert_identity'], 'email' ); ?>>Email</option>
									<option value="domain_email" <?php selected( $v['privat_konvert_identity'], 'domain_email' ); ?>>Домен і email</option>
								</select>
							<?php endif; ?>
							<p class="description">Для ліцензії на один сайт вибирайте домен. Це поле визначає, до чого буде прив’язана активація PRO.</p>
						</td>
					</tr>
					<tr>
						<th><label for="upb-pk-comment">Що вказати в коментарі до платежу</label></th>
						<td>
							<select id="upb-pk-comment" name="svc[privat_konvert_comment]">
								<option value="email" <?php selected( $v['privat_konvert_comment'], 'email' ); ?>>Email покупця</option>
								<option value="domain" <?php selected( $v['privat_konvert_comment'], 'domain' ); ?>>Домен сайту</option>
								<option value="domain_email" <?php selected( $v['privat_konvert_comment'], 'domain_email' ); ?>>Домен і email</option>
							</select>
							<p class="description">До email або домену автоматично додається назва плагіна. Покупець копіює весь коментар однією кнопкою.</p>
						</td>
					</tr>
					<tr>
						<th><label for="upb-pk-term">Термін дії Приват Конверт</label></th>
						<td>
							<select id="upb-pk-term" name="svc[privat_konvert_term]">
								<option value="30" <?php selected( (int) $v['privat_konvert_term'], 30 ); ?>>1 місяць (30 днів)</option>
								<option value="365" <?php selected( (int) $v['privat_konvert_term'], 365 ); ?>>1 рік (365 днів)</option>
								<option value="9999" <?php selected( (int) $v['privat_konvert_term'], 9999 ); ?>>Безстроково (9999)</option>
							</select>
						</td>
					</tr>
					<tr>
						<th>Перевірка «Чий Крим?»</th>
						<td><label><input type="checkbox" name="svc[privat_konvert_block_russian]" value="1" <?php checked( ! empty( $v['privat_konvert_block_russian'] ) ); ?>> Обов'язкове питання «Чий Крим?» та блокування заборонених відповідей</label></td>
					</tr>
					<tr>
						<th><label for="upb-block-msg">Текст відмови при блокуванні</label></th>
						<td><textarea id="upb-block-msg" name="svc[block_message]" rows="2" class="large-text" placeholder="Залиште порожнім, щоб використати текст із налаштувань Pay Box"><?php echo esc_textarea( $v['block_message'] ); ?></textarea></td>
					</tr>
					<tr>
						<th><label for="upb-block-audio">Аудіо-відповідь при блокуванні (MP3/OGG)</label></th>
						<td>
							<input id="upb-block-audio" name="svc[block_audio_url]" type="url" class="large-text" value="<?php echo esc_attr( $v['block_audio_url'] ); ?>" placeholder="https://.../audio.mp3">
							<button type="button" class="button upb-pick-audio" data-target="#upb-block-audio">🔊 Обрати аудіо з медіатеки</button>
						</td>
					</tr>

					<tr><th colspan="2"><hr><h2>🎁 Білий лист (безкоштовний PRO для друзів / кумів / своїх сайтів)</h2></th></tr>
					<tr>
						<th><label for="upb-wl-emails">Email білого списку</label></th>
						<td><textarea id="upb-wl-emails" name="svc[whitelist_emails]" rows="3" class="regular-text code" placeholder="friend@gmail.com&#10;kum@ukr.net"><?php echo esc_textarea( $v['whitelist_emails'] ); ?></textarea><p class="description">По одному email у рядку.</p></td>
					</tr>
					<tr>
						<th><label for="upb-wl-domains">Домени білого списку</label></th>
						<td><textarea id="upb-wl-domains" name="svc[whitelist_domains]" rows="3" class="regular-text code" placeholder="mysite.com.ua&#10;test.pp.ua"><?php echo esc_textarea( $v['whitelist_domains'] ); ?></textarea><p class="description">По одному домену у рядку.</p>
						<?php if ( $id ) : ?>
							<p><a class="button button-secondary" href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'uapm_upb_test_whitelist', 'id' => (int) $id ), admin_url( 'admin-post.php' ) ), 'uapm_upb_test_whitelist_' . (int) $id ) ); ?>">Перевірити білий список</a></p>
							<?php if ( isset( $_GET['whitelist_test'] ) && isset( $_GET['whitelist_test_message'] ) ) : ?>
								<div style="margin-top:8px;padding:10px 12px;border-left:4px solid <?php echo 'success' === sanitize_key( wp_unslash( $_GET['whitelist_test'] ) ) ? '#00a32a' : '#d63638'; ?>;background:#fff;">
									<strong style="color:<?php echo 'success' === sanitize_key( wp_unslash( $_GET['whitelist_test'] ) ) ? '#008a20' : '#b32d2e'; ?>;"><?php echo 'success' === sanitize_key( wp_unslash( $_GET['whitelist_test'] ) ) ? 'Працює' : 'Не працює'; ?></strong><br>
									<?php echo esc_html( sanitize_text_field( wp_unslash( $_GET['whitelist_test_message'] ) ) ); ?>
								</div>
							<?php endif; ?>
						<?php endif; ?>
					</td>
					</tr>

					<tr><th colspan="2"><hr><h2>🔐 Freemius Checkout (міжнародні картки)</h2></th></tr>
					<tr>
						<th><label for="upb-fs-product">Freemius Product ID</label></th>
						<td><input id="upb-fs-product" name="svc[freemius_product_id]" type="text" class="regular-text code" value="<?php echo esc_attr( $v['freemius_product_id'] ); ?>"></td>
					</tr>
					<tr>
						<th><label for="upb-fs-plan">Freemius Plan ID</label></th>
						<td><input id="upb-fs-plan" name="svc[freemius_plan_id]" type="text" class="regular-text code" value="<?php echo esc_attr( $v['freemius_plan_id'] ); ?>"></td>
					</tr>
					<tr>
						<th><label for="upb-fs-secret">Freemius Product Secret Key</label></th>
						<td><input id="upb-fs-secret" name="svc[freemius_secret_key]" type="password" class="large-text code" value="" autocomplete="new-password" placeholder="<?php echo ! empty( $v['freemius_secret_key'] ) ? 'Ключ збережено — залиште порожнім, щоб не змінювати' : 'Вставте Product Secret Key'; ?>"></td>
					</tr>
					<tr>
						<th><label for="upb-fs-api-token">API Bearer Authorization Token</label></th>
						<td><input id="upb-fs-api-token" name="svc[freemius_api_token]" type="password" class="large-text code" value="" autocomplete="new-password" placeholder="<?php echo ! empty( $v['freemius_api_token'] ) ? 'Токен збережено — залиште порожнім, щоб не змінювати' : 'Вставте API Bearer Authorization Token'; ?>"></td>
					</tr>
					<tr>
						<th><label for="upb-fs-checkout">Freemius Checkout URL</label></th>
						<td><input id="upb-fs-checkout" name="svc[freemius_checkout_url]" type="url" class="large-text" value="<?php echo esc_attr( $v['freemius_checkout_url'] ); ?>" placeholder="https://checkout.freemius.com/...">
						<?php if ( $id ) : ?><p class="description">Webhook URL (вкажіть його у Freemius → Webhooks):</p><input id="upb-fs-webhook" type="text" readonly class="large-text code" onclick="this.select()" value="<?php echo esc_attr( rest_url( 'upb/v1/freemius/webhook/' . (int) $id ) ); ?>"><button type="button" class="button" onclick="var f=document.getElementById('upb-fs-webhook');f.select();document.execCommand('copy');this.textContent='Скопійовано';">Копіювати webhook</button><?php endif; ?></td>
					</tr>
					<tr>
						<th><label for="upb-days">Загальний термін дії (днів)</label></th>
						<td><input id="upb-days" name="svc[days]" type="number" min="1" max="9999" value="<?php echo (int) $v['days']; ?>"> <span class="description">30 = місяць, 365 = рік, 9999 = безстроково.</span></td>
					</tr>
					<tr>
						<th>Статус</th>
						<td><label><input type="checkbox" name="svc[enabled]" value="1" <?php checked( ! empty( $v['enabled'] ) ); ?>> Послуга увімкнена (доступна для купівлі)</label></td>
					</tr>
				</table>
				<?php submit_button( 'Зберегти послугу' ); ?>
				<a href="<?php echo esc_url( self::url( 'uapm-paybox-services' ) ); ?>">← До списку</a>
			</form>
			<script>
			jQuery(function($){
				$('.upb-pick-audio').on('click', function(e){
					e.preventDefault();
					var target = $($(this).data('target'));
					if (!wp || !wp.media) return;
					var frame = wp.media({ title: 'Оберіть аудіофайл', library: { type: 'audio' }, button: { text: 'Використати аудіо' }, multiple: false });
					frame.on('select', function(){
						var att = frame.state().get('selection').first().toJSON();
						if (att && att.url) target.val(att.url);
					});
					frame.open();
				});
			});
			</script>

			<?php if ( $id && $svc ) : $svc['id'] = $id; ?>
				<hr>
				<h2>🔌 Код інтеграції для цього проекту</h2>
				<textarea readonly rows="20" class="large-text code" onclick="this.select()"><?php echo esc_textarea( UPB_Snippet::php( $svc ) ); ?></textarea>
				<h3>HTML / JavaScript</h3>
				<textarea readonly rows="4" class="large-text code" onclick="this.select()"><?php echo esc_textarea( UPB_Snippet::html( $svc ) ); ?></textarea>
				<h3>REST (Android, Chrome, інші сайти)</h3>
				<textarea readonly rows="2" class="large-text code" onclick="this.select()"><?php echo esc_textarea( rest_url( 'upb/v1/check' ) . '?service=' . ( ! empty( $svc['slug'] ) ? $svc['slug'] : $id ) . '&username=LOGIN&api_key=' . UPB_Rest::api_key() ); ?></textarea>
				<?php if ( ! empty( $svc['freemius_checkout_url'] ) && ! empty( $svc['freemius_product_id'] ) && ! empty( $svc['freemius_plan_id'] ) && ! empty( $svc['freemius_secret_key'] ) ) : ?>
					<h3>WordPress / PHP (Freemius + Приват Конверт)</h3>
					<textarea readonly rows="18" class="large-text code" onclick="this.select()"><?php echo esc_textarea( UPB_Snippet::freemius_php( $svc ) ); ?></textarea>
					<h3>Android / Kotlin</h3>
					<textarea readonly rows="14" class="large-text code" onclick="this.select()"><?php echo esc_textarea( UPB_Snippet::android_kotlin( $svc ) ); ?></textarea>
					<h3>Chrome Extension / JavaScript</h3>
					<textarea readonly rows="12" class="large-text code" onclick="this.select()"><?php echo esc_textarea( UPB_Snippet::chrome_js( $svc ) ); ?></textarea>
				<?php endif; ?>
				<?php if ( ! empty( $svc['freemius_product_id'] ) && ! empty( $svc['freemius_plan_id'] ) && ! empty( $svc['freemius_secret_key'] ) ) : ?>
					<h3>Freemius Webhook URL</h3>
					<p><input type="text" readonly class="large-text code" onclick="this.select()" value="<?php echo esc_attr( rest_url( 'upb/v1/freemius/webhook/' . (int) $id ) ); ?>"></p>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	public static function sync_freemius() {
		self::guard();
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		check_admin_referer( 'uapm_upb_sync_freemius_' . $id );
		$svc = $id ? UPB_Services::get( $id ) : null;
		if ( ! $svc ) {
			wp_safe_redirect( self::url( 'uapm-paybox-services', array( 'upb_notice' => 'fs_sync_err' ) ) );
			exit;
		}
		delete_transient( 'upb_fs_price_' . md5( (string) $svc['freemius_product_id'] . ':' . (string) $svc['freemius_plan_id'] ) );
		delete_transient( 'upb_nbu_usd_rate' );
		$pricing = UPB_Freemius::service_pricing( $svc, true );
		if ( empty( $pricing['usd_price'] ) ) {
			wp_safe_redirect( self::url( 'uapm-paybox-services', array( 'action' => 'edit', 'id' => $id, 'upb_notice' => 'fs_sync_err' ) ) );
			exit;
		}
		$svc['price'] = '$' . number_format( (float) $pricing['usd_price'], 2, '.', '' ) . ( ! empty( $pricing['uah_price'] ) ? ' / ' . number_format( (float) $pricing['uah_price'], 0, '.', ' ' ) . ' грн' : '' );
		if ( empty( $svc['freemius_checkout_url'] ) ) {
			$svc['freemius_checkout_url'] = UPB_Freemius::checkout_url( $svc );
		}
		UPB_Services::save( $id, $svc );
		do_action( 'uapm_paybox_service_saved', $id, $svc );
		wp_safe_redirect( self::url( 'uapm-paybox-services', array( 'action' => 'edit', 'id' => $id, 'upb_notice' => 'fs_synced' ) ) );
		exit;
	}

	public static function save_service() {
		self::guard();
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		check_admin_referer( 'uapm_upb_save_service_' . $id );

		$raw  = isset( $_POST['svc'] ) && is_array( $_POST['svc'] ) ? wp_unslash( $_POST['svc'] ) : array();
		$old  = $id ? UPB_Services::get( $id ) : null;
		$data = UPB_Services::sanitize( $raw );
		if ( ( $data['slug'] ?? '' ) === 'ua-admin-menu' ) { $data['privat_konvert_identity'] = 'domain'; }

		if ( $old ) {
			$data = array_merge( UPB_Services::defaults(), $old, $data );
			// Boolean checkboxes explicitly reflect submitted form state
			$data['privat_konvert_enabled']       = ! empty( $raw['privat_konvert_enabled'] ) ? 1 : 0;
			$data['privat_konvert_block_russian'] = ! empty( $raw['privat_konvert_block_russian'] ) ? 1 : 0;
			$data['enabled']                      = ! empty( $raw['enabled'] ) ? 1 : 0;
		}

		if ( '' === $data['freemius_secret_key'] && $old && ! empty( $old['freemius_secret_key'] ) ) {
			$data['freemius_secret_key'] = $old['freemius_secret_key'];
		}
		if ( '' === $data['freemius_api_token'] && $old && ! empty( $old['freemius_api_token'] ) ) {
			$data['freemius_api_token'] = $old['freemius_api_token'];
		}

		$freemius_ready = '' !== $data['freemius_product_id'] && '' !== $data['freemius_plan_id'] && '' !== $data['freemius_secret_key'];
		$privat_url     = '' !== $data['privat_konvert_url'] ? $data['privat_konvert_url'] : (string) UPB_Settings::get( 'privat_default_url' );
		$privat_ready   = ! empty( $data['privat_konvert_enabled'] ) && '' !== $privat_url;

		if ( '' === $data['freemius_checkout_url'] && $freemius_ready ) {
			$data['freemius_checkout_url'] = UPB_Freemius::checkout_url( $data );
		}

		if ( '' === $data['name'] || ( ! $freemius_ready && ! $privat_ready ) ) {
			$message = 'Заповніть назву послуги та налаштуйте Freemius або Приват Конверт. Білий список можна зберігати разом із чинними налаштуваннями послуги.';
			if ( ! empty( $_POST['uapm_ajax'] ) ) {
				wp_send_json_error( array( 'message' => $message ), 422 );
			}
			wp_safe_redirect( self::url( 'uapm-paybox-services', $id ? array( 'action' => 'edit', 'id' => $id, 'upb_notice' => 'err_required' ) : array( 'action' => 'add', 'upb_notice' => 'err_required' ) ) );
			exit;
		}

		if ( $id && ! $old ) {
			$id = 0;
		}
		$saved_id = UPB_Services::save( $id, $data );
		$saved    = UPB_Services::get( $saved_id );
		$verified = is_array( $saved )
			&& (string) ( $saved['name'] ?? '' ) === (string) $data['name']
			&& (string) ( $saved['whitelist_emails'] ?? '' ) === (string) $data['whitelist_emails']
			&& (string) ( $saved['whitelist_domains'] ?? '' ) === (string) $data['whitelist_domains'];

		if ( ! $verified ) {
			$message = 'WordPress не підтвердив збереження послуги та білого списку в базі даних.';
			if ( ! empty( $_POST['uapm_ajax'] ) ) {
				wp_send_json_error( array( 'message' => $message ), 500 );
			}
			wp_safe_redirect( self::url( 'uapm-paybox-services', array( 'action' => 'edit', 'id' => $saved_id, 'upb_notice' => 'save_failed' ) ) );
			exit;
		}

		do_action( 'uapm_paybox_service_saved', $saved_id, $saved );
		if ( ! empty( $_POST['uapm_ajax'] ) ) {
			wp_send_json_success( array( 'message' => 'Послугу та білий список збережено.' ) );
		}
		wp_safe_redirect( self::url( 'uapm-paybox-services', array( 'action' => 'edit', 'id' => $saved_id, 'upb_notice' => 'saved' ) ) );
		exit;
	}

	/**
	 * Test the saved whitelist against the same public status resolver used by clients.
	 */
	public static function test_whitelist() {
		self::guard();
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		check_admin_referer( 'uapm_upb_test_whitelist_' . $id );
		$svc = $id ? UPB_Services::get( $id ) : null;
		$passed = 0;
		$total = 0;
		$failures = array();
		if ( $svc ) {
			$emails = preg_split( '/[\\r\\n,;\\s]+/', (string) ( $svc['whitelist_emails'] ?? '' ), -1, PREG_SPLIT_NO_EMPTY );
			$domains = preg_split( '/[\\r\\n,;\\s]+/', (string) ( $svc['whitelist_domains'] ?? '' ), -1, PREG_SPLIT_NO_EMPTY );
			foreach ( $emails as $email ) {
				++$total;
				$request = new \WP_REST_Request( 'GET', '/upb/v1/status' );
				$request->set_param( 'service', $svc['slug'] ?? (string) $id );
				$request->set_param( 'email', sanitize_email( $email ) );
				$response = UPB_Rest::status( $request );
				$data = $response instanceof \WP_REST_Response ? $response->get_data() : array();
				if ( ! empty( $data['premium'] ) ) { ++$passed; } else { $failures[] = 'Email: ' . $email; }
			}
			foreach ( $domains as $domain ) {
				++$total;
				$request = new \WP_REST_Request( 'GET', '/upb/v1/status' );
				$request->set_param( 'service', $svc['slug'] ?? (string) $id );
				$request->set_param( 'domain', $domain );
				$response = UPB_Rest::status( $request );
				$data = $response instanceof \WP_REST_Response ? $response->get_data() : array();
				if ( empty( $data['premium'] ) ) {
					$failures[] = 'Домен: ' . $domain;
					continue;
				}
				++$passed;
				// Also verify backwards compatibility for legacy clients sending "site".
				$legacy = new \WP_REST_Request( 'GET', '/upb/v1/status' );
				$legacy->set_param( 'service', $svc['slug'] ?? (string) $id );
				$legacy->set_param( 'site', $domain );
				$legacy_response = UPB_Rest::status( $legacy );
				$legacy_data = $legacy_response instanceof \WP_REST_Response ? $legacy_response->get_data() : array();
				if ( ! empty( $legacy_data['premium'] ) ) { ++$passed; } else { $failures[] = 'Старий параметр site: ' . $domain; }
			}
		}
		if ( ! $svc ) {
			$message = 'Послугу не знайдено.';
		} elseif ( 0 === $total ) {
			$message = 'У збереженому білому списку немає email або доменів. Спочатку додайте записи та збережіть послугу.';
		} elseif ( $passed === $total + count( $domains ?? array() ) ) {
			$message = 'Усі записи білого списку підтверджені через механізм перевірки PRO (' . $passed . ' перевірок).';
		} else {
			$message = 'Успішно: ' . $passed . '. Не пройшли: ' . implode( ', ', $failures );
		}
		$status = ( $svc && $total > 0 && empty( $failures ) ) ? 'success' : 'failed';
		wp_safe_redirect( self::url( 'uapm-paybox-services', array(
			'action' => 'edit',
			'id' => $id,
			'whitelist_test' => $status,
			'whitelist_test_message' => $message,
		) ) );
		exit;
	}

	public static function delete_service() {
		self::guard();
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		check_admin_referer( 'uapm_upb_delete_' . $id );
		UPB_Services::delete( $id );
		wp_safe_redirect( self::url( 'uapm-paybox-services', array( 'upb_notice' => 'deleted' ) ) );
		exit;
	}

	/* ================================================================== */
	/* Налаштування + довідка                                              */
	/* ================================================================== */
	public static function page_settings() {
		self::guard();
		$o = UPB_Settings::all();
		?>
		<div class="wrap upb-wrap">
			<?php if ( class_exists( '\\UAPM_Admin' ) ) { \UAPM_Admin::render_breadcrumb( 'Оплати', 'Налаштування Pay Box' ); } ?>
			<h1>Налаштування Pay Box</h1>
			<?php self::notice(); ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="uapm_upb_save_settings">
				<?php wp_nonce_field( 'uapm_upb_save_settings' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th><label for="upb-warn">Попереджати за (днів)</label></th>
						<td><input id="upb-warn" type="number" min="1" max="60" name="opt[warn_days]" value="<?php echo (int) $o['warn_days']; ?>"></td>
					</tr>
					<tr>
						<th>Скрипти на всіх сторінках</th>
						<td><label><input type="checkbox" name="opt[load_everywhere]" value="1" <?php checked( ! empty( $o['load_everywhere'] ) ); ?>> Завантажувати JS/CSS на всьому сайті</label></td>
					</tr>
					<tr>
						<th><label for="upb-def-pk-url">Приват Конверт (URL за замовчуванням)</label></th>
						<td><input id="upb-def-pk-url" type="url" class="large-text" name="opt[privat_default_url]" value="<?php echo esc_attr( $o['privat_default_url'] ); ?>" placeholder="https://www.privat24.ua/send/..."></td>
					</tr>
					<tr>
						<th><label for="upb-def-pk-payee">Отримувач за замовчуванням</label></th>
						<td><input id="upb-def-pk-payee" type="text" class="regular-text" name="opt[privat_default_payee]" value="<?php echo esc_attr( $o['privat_default_payee'] ); ?>"></td>
					</tr>
					<tr>
						<th><label for="upb-def-pk-details">Інструкція передоплати (за замовчуванням)</label></th>
						<td><textarea id="upb-def-pk-details" rows="2" class="large-text" name="opt[privat_default_details]"><?php echo esc_textarea( $o['privat_default_details'] ); ?></textarea></td>
					</tr>
					<tr>
						<th><label for="upb-def-block-msg">Текст блокування («Чий Крим?»)</label></th>
						<td><textarea id="upb-def-block-msg" rows="2" class="large-text" name="opt[privat_block_message]"><?php echo esc_textarea( $o['privat_block_message'] ); ?></textarea></td>
					</tr>
					<tr>
						<th><label for="upb-def-block-audio">Аудіо-відповідь при блокуванні</label></th>
						<td>
							<input id="upb-def-block-audio" type="url" class="large-text" name="opt[privat_block_audio_url]" value="<?php echo esc_attr( $o['privat_block_audio_url'] ); ?>">
							<button type="button" class="button upb-pick-audio" data-target="#upb-def-block-audio">🔊 Обрати аудіо з медіатеки</button>
						</td>
					</tr>
					<?php UPB_SMS::render_fields(); ?>
					<?php UPB_Push::render_fields(); ?>
					<tr>
						<th>Видалення плагіна</th>
						<td><label><input type="checkbox" name="opt[delete_data]" value="1" <?php checked( ! empty( $o['delete_data'] ) ); ?>> Видалити ВСІ дані при видаленні плагіна</label></td>
					</tr>
				</table>
				<?php submit_button( 'Зберегти' ); ?>
			</form>
			<script>
			jQuery(function($){
				$('.upb-pick-audio').on('click', function(e){
					e.preventDefault();
					var target = $($(this).data('target'));
					if (!wp || !wp.media) return;
					var frame = wp.media({ title: 'Оберіть аудіофайл', library: { type: 'audio' }, button: { text: 'Використати аудіо' }, multiple: false });
					frame.on('select', function(){
						var att = frame.state().get('selection').first().toJSON();
						if (att && att.url) target.val(att.url);
					});
					frame.open();
				});
			});
			</script>

			<hr>
			<h2>Ключ REST API</h2>
			<p><input type="text" readonly class="regular-text code" value="<?php echo esc_attr( UPB_Rest::api_key() ); ?>" onclick="this.select()"> — <code>/wp-json/upb/v1/check</code>.</p>
		</div>
		<?php
	}

	public static function save_settings() {
		self::guard();
		check_admin_referer( 'uapm_upb_save_settings' );
		$in   = isset( $_POST['opt'] ) && is_array( $_POST['opt'] ) ? wp_unslash( $_POST['opt'] ) : array();
		$warn = isset( $in['warn_days'] ) ? absint( $in['warn_days'] ) : 10;
		$warn = min( 60, max( 1, $warn ) );
		update_option(
			'upb_settings',
			array(
				'warn_days'              => $warn,
				'load_everywhere'        => ! empty( $in['load_everywhere'] ) ? 1 : 0,
				'delete_data'            => ! empty( $in['delete_data'] ) ? 1 : 0,
				'privat_default_url'     => esc_url_raw( trim( $in['privat_default_url'] ?? '' ), array( 'http', 'https' ) ),
				'privat_default_payee'   => sanitize_text_field( $in['privat_default_payee'] ?? '' ),
				'privat_default_details' => sanitize_textarea_field( $in['privat_default_details'] ?? '' ),
				'privat_block_message'   => sanitize_textarea_field( $in['privat_block_message'] ?? '' ),
				'privat_block_audio_url' => esc_url_raw( trim( $in['privat_block_audio_url'] ?? '' ), array( 'http', 'https' ) ),
			),
			false
		);
		UPB_SMS::save_from_post( $in );
		UPB_Push::save_from_post( $in );
		wp_safe_redirect( self::url( 'uapm-paybox-settings', array( 'upb_notice' => 'settings' ) ) );
		exit;
	}
}
