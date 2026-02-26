<?php
/**
 * CRM_WP main admin controller.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( class_exists( 'SmartLearn_LMS_CRM', false ) ) {
	return;
}

class SmartLearn_LMS_CRM {
	const VERSION   = '1.1.0';
	const PAGE_SLUG = 'crm-wp';
	const TD        = 'crm-wp';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'add_admin_page' ) );
		add_action( 'admin_post_crm_wp_export', array( $this, 'handle_export' ) );
		add_action( 'admin_post_crm_wp_import_leads', array( $this, 'handle_import_leads' ) );
	}

	public static function activate() {
		self::install_tables();
		update_option( 'crm_wp_version', self::VERSION );
	}

	private static function install_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();
		$leads_table     = self::table_name( 'leads' );
		$tasks_table     = self::table_name( 'tasks' );
		$audit_table     = self::table_name( 'audit_logs' );

		$sql = "
		CREATE TABLE {$leads_table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			title VARCHAR(190) NOT NULL,
			status VARCHAR(40) NOT NULL DEFAULT 'new',
			pipeline_stage VARCHAR(40) NOT NULL DEFAULT 'incoming',
			amount DECIMAL(12,2) NOT NULL DEFAULT 0,
			currency VARCHAR(10) NOT NULL DEFAULT 'USD',
			contact_user_id BIGINT UNSIGNED NULL,
			contact_name VARCHAR(190) NOT NULL DEFAULT '',
			contact_email VARCHAR(190) NOT NULL DEFAULT '',
			source VARCHAR(80) NOT NULL DEFAULT '',
			owner_user_id BIGINT UNSIGNED NULL,
			next_action_at DATETIME NULL,
			meta LONGTEXT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY status (status),
			KEY pipeline_stage (pipeline_stage),
			KEY owner_user_id (owner_user_id),
			KEY contact_email (contact_email)
		) {$charset_collate};

		CREATE TABLE {$tasks_table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			title VARCHAR(190) NOT NULL,
			status VARCHAR(40) NOT NULL DEFAULT 'todo',
			priority VARCHAR(20) NOT NULL DEFAULT 'normal',
			related_lead_id BIGINT UNSIGNED NULL,
			related_user_id BIGINT UNSIGNED NULL,
			assignee_user_id BIGINT UNSIGNED NULL,
			due_at DATETIME NULL,
			note TEXT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY status (status),
			KEY priority (priority),
			KEY assignee_user_id (assignee_user_id),
			KEY due_at (due_at)
		) {$charset_collate};

		CREATE TABLE {$audit_table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			action VARCHAR(80) NOT NULL,
			entity_type VARCHAR(40) NOT NULL,
			entity_id BIGINT UNSIGNED NULL,
			user_id BIGINT UNSIGNED NULL,
			message TEXT NULL,
			context LONGTEXT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY action (action),
			KEY entity_type (entity_type),
			KEY created_at (created_at)
		) {$charset_collate};
		";

		dbDelta( $sql );
	}

	private static function table_name( $suffix ) {
		global $wpdb;
		return $wpdb->prefix . 'crm_wp_' . $suffix;
	}

	private function admin_page_url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE_SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	private function get_user_roles_label( $user_obj ) {
		$user_id = isset( $user_obj->ID ) ? absint( $user_obj->ID ) : 0;
		if ( ! $user_id ) {
			return '';
		}
		$wp_user = get_userdata( $user_id );
		$roles   = ( $wp_user instanceof WP_User && is_array( $wp_user->roles ) ) ? $wp_user->roles : array();
		return implode( ', ', $roles );
	}

	private function log_audit( $action, $entity_type, $entity_id, $message, $context = array() ) {
		global $wpdb;
		$wpdb->insert(
			self::table_name( 'audit_logs' ),
			array(
				'action'      => sanitize_key( $action ),
				'entity_type' => sanitize_key( $entity_type ),
				'entity_id'   => $entity_id ? absint( $entity_id ) : null,
				'user_id'     => get_current_user_id(),
				'message'     => sanitize_text_field( $message ),
				'context'     => wp_json_encode( $context ),
				'created_at'  => current_time( 'mysql' ),
			),
			array( '%s', '%s', '%d', '%d', '%s', '%s', '%s' )
		);
	}

	public function add_admin_page() {
		add_menu_page(
			__( 'CRM_WP', self::TD ),
			__( 'CRM_WP', self::TD ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render_page' ),
			'dashicons-chart-area',
			58
		);
	}

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Недостатньо прав.', self::TD ) );
		}

		$version = (string) get_option( 'crm_wp_version', '' );
		if ( version_compare( $version, self::VERSION, '<' ) ) {
			self::activate();
		}

		if ( isset( $_POST['crm_wp_action'] ) ) {
			$this->handle_inline_actions();
		}

		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview';
		if ( ! in_array( $tab, array( 'overview', 'customers', 'orders', 'leads', 'tasks', 'export' ), true ) ) {
			$tab = 'overview';
		}

		$base_url = $this->admin_page_url();
		$notice   = isset( $_GET['crm_notice'] ) ? sanitize_key( wp_unslash( $_GET['crm_notice'] ) ) : '';
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'CRM_WP', self::TD ); ?></h1>
			<p><?php esc_html_e( 'Незалежна CRM для клієнтів, замовлень, лідів, задач та аналітики.', self::TD ); ?></p>

			<?php $this->render_notice( $notice ); ?>

			<h2 class="nav-tab-wrapper">
				<a class="nav-tab <?php echo 'overview' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( add_query_arg( 'tab', 'overview', $base_url ) ); ?>"><?php esc_html_e( 'Огляд', self::TD ); ?></a>
				<a class="nav-tab <?php echo 'customers' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( add_query_arg( 'tab', 'customers', $base_url ) ); ?>"><?php esc_html_e( 'Користувачі', self::TD ); ?></a>
				<a class="nav-tab <?php echo 'orders' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( add_query_arg( 'tab', 'orders', $base_url ) ); ?>"><?php esc_html_e( 'Замовлення', self::TD ); ?></a>
				<a class="nav-tab <?php echo 'leads' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( add_query_arg( 'tab', 'leads', $base_url ) ); ?>"><?php esc_html_e( 'Ліди', self::TD ); ?></a>
				<a class="nav-tab <?php echo 'tasks' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( add_query_arg( 'tab', 'tasks', $base_url ) ); ?>"><?php esc_html_e( 'Задачі', self::TD ); ?></a>
				<a class="nav-tab <?php echo 'export' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( add_query_arg( 'tab', 'export', $base_url ) ); ?>"><?php esc_html_e( 'Експорт/Імпорт', self::TD ); ?></a>
			</h2>

			<?php
			if ( 'overview' === $tab ) {
				$this->render_overview_tab();
			} elseif ( 'customers' === $tab ) {
				$this->render_customers_tab();
			} elseif ( 'orders' === $tab ) {
				$this->render_orders_tab();
			} elseif ( 'leads' === $tab ) {
				$this->render_leads_tab();
			} elseif ( 'tasks' === $tab ) {
				$this->render_tasks_tab();
			} else {
				$this->render_export_tab();
			}
			?>
		</div>
		<?php
	}

	private function render_notice( $notice ) {
		if ( ! $notice ) {
			return;
		}

		if ( in_array( $notice, array( 'saved', 'import_done' ), true ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Операцію виконано успішно.', self::TD ) . '</p></div>';
			return;
		}

		if ( 'import_error' === $notice ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'Помилка імпорту CSV.', self::TD ) . '</p></div>';
		}
	}

	private function handle_inline_actions() {
		check_admin_referer( 'crm_wp_inline_action' );
		$action = sanitize_key( wp_unslash( $_POST['crm_wp_action'] ) );

		if ( 'create_lead' === $action ) {
			$this->create_lead();
		} elseif ( 'create_task' === $action ) {
			$this->create_task();
		}

		wp_safe_redirect( $this->admin_page_url( array( 'tab' => isset( $_POST['crm_wp_tab'] ) ? sanitize_key( wp_unslash( $_POST['crm_wp_tab'] ) ) : 'overview', 'crm_notice' => 'saved' ) ) );
		exit;
	}

	private function create_lead() {
		global $wpdb;
		$title = isset( $_POST['lead_title'] ) ? sanitize_text_field( wp_unslash( $_POST['lead_title'] ) ) : '';
		if ( '' === $title ) {
			return;
		}

		$amount = isset( $_POST['lead_amount'] ) ? (float) wp_unslash( $_POST['lead_amount'] ) : 0;
		$email  = isset( $_POST['lead_email'] ) ? sanitize_email( wp_unslash( $_POST['lead_email'] ) ) : '';

		$next_action_at = null;
		if ( isset( $_POST['lead_next_action_at'] ) && '' !== $_POST['lead_next_action_at'] ) {
			$next_ts = strtotime( sanitize_text_field( wp_unslash( $_POST['lead_next_action_at'] ) ) );
			if ( false !== $next_ts ) {
				$next_action_at = gmdate( 'Y-m-d H:i:s', $next_ts );
			}
		}

		$wpdb->insert(
			self::table_name( 'leads' ),
			array(
				'title'          => $title,
				'status'         => isset( $_POST['lead_status'] ) ? sanitize_key( wp_unslash( $_POST['lead_status'] ) ) : 'new',
				'pipeline_stage' => isset( $_POST['lead_stage'] ) ? sanitize_key( wp_unslash( $_POST['lead_stage'] ) ) : 'incoming',
				'amount'         => $amount,
				'currency'       => isset( $_POST['lead_currency'] ) ? sanitize_text_field( wp_unslash( $_POST['lead_currency'] ) ) : 'USD',
				'contact_name'   => isset( $_POST['lead_contact_name'] ) ? sanitize_text_field( wp_unslash( $_POST['lead_contact_name'] ) ) : '',
				'contact_email'  => $email,
				'source'         => isset( $_POST['lead_source'] ) ? sanitize_text_field( wp_unslash( $_POST['lead_source'] ) ) : '',
				'owner_user_id'  => isset( $_POST['lead_owner_user_id'] ) ? absint( wp_unslash( $_POST['lead_owner_user_id'] ) ) : 0,
				'next_action_at' => $next_action_at,
				'created_at'     => current_time( 'mysql' ),
				'updated_at'     => current_time( 'mysql' ),
			),
			array( '%s', '%s', '%s', '%f', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s' )
		);

		if ( $wpdb->insert_id ) {
			$this->log_audit( 'create', 'lead', $wpdb->insert_id, 'Lead created' );
		}
	}

	private function create_task() {
		global $wpdb;
		$title = isset( $_POST['task_title'] ) ? sanitize_text_field( wp_unslash( $_POST['task_title'] ) ) : '';
		if ( '' === $title ) {
			return;
		}

		$due_at = null;
		if ( isset( $_POST['task_due_at'] ) && '' !== $_POST['task_due_at'] ) {
			$due_ts = strtotime( sanitize_text_field( wp_unslash( $_POST['task_due_at'] ) ) );
			if ( false !== $due_ts ) {
				$due_at = gmdate( 'Y-m-d H:i:s', $due_ts );
			}
		}

		$wpdb->insert(
			self::table_name( 'tasks' ),
			array(
				'title'            => $title,
				'status'           => isset( $_POST['task_status'] ) ? sanitize_key( wp_unslash( $_POST['task_status'] ) ) : 'todo',
				'priority'         => isset( $_POST['task_priority'] ) ? sanitize_key( wp_unslash( $_POST['task_priority'] ) ) : 'normal',
				'related_lead_id'  => isset( $_POST['task_related_lead_id'] ) ? absint( wp_unslash( $_POST['task_related_lead_id'] ) ) : 0,
				'related_user_id'  => isset( $_POST['task_related_user_id'] ) ? absint( wp_unslash( $_POST['task_related_user_id'] ) ) : 0,
				'assignee_user_id' => isset( $_POST['task_assignee_user_id'] ) ? absint( wp_unslash( $_POST['task_assignee_user_id'] ) ) : 0,
				'due_at'           => $due_at,
				'note'             => isset( $_POST['task_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['task_note'] ) ) : '',
				'created_at'       => current_time( 'mysql' ),
				'updated_at'       => current_time( 'mysql' ),
			),
			array( '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s', '%s' )
		);

		if ( $wpdb->insert_id ) {
			$this->log_audit( 'create', 'task', $wpdb->insert_id, 'Task created' );
		}
	}

	private function render_overview_tab() {
		global $wpdb;
		$total_users = count_users();
		$all_users   = isset( $total_users['total_users'] ) ? (int) $total_users['total_users'] : 0;
		$leads      = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table_name( 'leads' ) );
		$tasks_open = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table_name( 'tasks' ) . ' WHERE status IN (%s,%s)', 'todo', 'in_progress' ) );
		$tasks_due  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table_name( 'tasks' ) . ' WHERE due_at IS NOT NULL AND due_at <= %s AND status <> %s', current_time( 'mysql' ), 'done' ) );

		$wc_orders  = 0;
		$wc_revenue = 0;
		if ( class_exists( 'WooCommerce' ) && function_exists( 'wc_get_orders' ) ) {
			$orders_page = wc_get_orders(
				array(
					'limit'    => 1,
					'paginate' => true,
					'return'   => 'ids',
				)
			);
			$wc_orders  = is_object( $orders_page ) && isset( $orders_page->total ) ? (int) $orders_page->total : 0;
			$wc_revenue = (float) $wpdb->get_var( "SELECT SUM(meta_value) FROM {$wpdb->postmeta} WHERE meta_key = '_order_total'" );
		}
		?>
		<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:16px;margin-top:16px;">
			<?php $this->stat_card( __( 'Користувачі', self::TD ), $all_users ); ?>
			<?php $this->stat_card( __( 'Ліди', self::TD ), $leads ); ?>
			<?php $this->stat_card( __( 'Відкриті задачі', self::TD ), $tasks_open ); ?>
			<?php $this->stat_card( __( 'Прострочені задачі', self::TD ), $tasks_due ); ?>
			<?php $this->stat_card( __( 'Woo замовлення', self::TD ), $wc_orders ); ?>
			<?php $this->stat_card( __( 'Оборот Woo', self::TD ), class_exists( 'WooCommerce' ) && function_exists( 'wc_price' ) ? wp_strip_all_tags( wc_price( $wc_revenue ) ) : number_format_i18n( $wc_revenue, 2 ) ); ?>
		</div>
		<?php
	}

	private function stat_card( $label, $value ) {
		?>
		<div style="background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:16px;">
			<h3 style="margin:0 0 8px;"><?php echo esc_html( $label ); ?></h3>
			<div style="font-size:28px;font-weight:700;"><?php echo esc_html( $value ); ?></div>
		</div>
		<?php
	}

	private function render_customers_tab() {
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$role   = isset( $_GET['role'] ) ? sanitize_key( wp_unslash( $_GET['role'] ) ) : '';

		$args = array(
			'number' => 200,
			'orderby' => 'registered',
			'order' => 'DESC',
			'fields' => array( 'ID', 'display_name', 'user_email', 'user_registered' ),
		);
		if ( '' !== $search ) {
			$args['search']         = '*' . $search . '*';
			$args['search_columns'] = array( 'user_login', 'user_email', 'display_name' );
		}
		if ( '' !== $role ) {
			$args['role'] = $role;
		}

		$users_query     = new WP_User_Query( $args );
		$users           = $users_query->get_results();
		$editable_roles  = wp_roles() ? wp_roles()->get_names() : array();
		?>
		<form method="get" style="margin-top:16px;">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_SLUG ); ?>">
			<input type="hidden" name="tab" value="customers">
			<input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Пошук (ім\'я/email)', self::TD ); ?>">
			<select name="role">
				<option value=""><?php esc_html_e( 'Всі ролі', self::TD ); ?></option>
				<?php foreach ( $editable_roles as $key => $label ) : ?>
					<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $role, $key ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<button class="button button-secondary"><?php esc_html_e( 'Фільтрувати', self::TD ); ?></button>
		</form>

		<table class="widefat striped" style="margin-top:12px;">
			<thead>
			<tr>
				<th>ID</th>
				<th><?php esc_html_e( 'Ім\'я', self::TD ); ?></th>
				<th>Email</th>
				<th><?php esc_html_e( 'Дата реєстрації', self::TD ); ?></th>
				<th><?php esc_html_e( 'Ролі', self::TD ); ?></th>
				<th><?php esc_html_e( 'Замовлень', self::TD ); ?></th>
				<th><?php esc_html_e( 'Витрачено', self::TD ); ?></th>
			</tr>
			</thead>
			<tbody>
			<?php if ( empty( $users ) ) : ?>
				<tr><td colspan="7"><?php esc_html_e( 'Немає даних.', self::TD ); ?></td></tr>
			<?php else : ?>
				<?php foreach ( $users as $user ) : ?>
					<?php
					$orders_count = ( class_exists( 'WooCommerce' ) && function_exists( 'wc_get_customer_order_count' ) ) ? (int) wc_get_customer_order_count( $user->ID ) : 0;
					$total_spent  = ( class_exists( 'WooCommerce' ) && function_exists( 'wc_get_customer_total_spent' ) ) ? (float) wc_get_customer_total_spent( $user->ID ) : 0;
					$spent_label  = ( class_exists( 'WooCommerce' ) && function_exists( 'wc_price' ) ) ? wp_strip_all_tags( wc_price( $total_spent ) ) : number_format_i18n( $total_spent, 2 );
					?>
					<tr>
						<td><?php echo esc_html( $user->ID ); ?></td>
						<td><?php echo esc_html( $user->display_name ); ?></td>
						<td><?php echo esc_html( $user->user_email ); ?></td>
						<td><?php echo esc_html( $user->user_registered ); ?></td>
						<td><?php echo esc_html( $this->get_user_roles_label( $user ) ); ?></td>
						<td><?php echo esc_html( $orders_count ); ?></td>
						<td><?php echo esc_html( $spent_label ); ?></td>
					</tr>
				<?php endforeach; ?>
			<?php endif; ?>
			</tbody>
		</table>
		<?php
	}

	private function render_orders_tab() {
		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_get_orders' ) ) {
			echo '<p>' . esc_html__( 'WooCommerce не активний.', self::TD ) . '</p>';
			return;
		}

		$status    = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$date_from = isset( $_GET['date_from'] ) ? sanitize_text_field( wp_unslash( $_GET['date_from'] ) ) : '';
		$date_to   = isset( $_GET['date_to'] ) ? sanitize_text_field( wp_unslash( $_GET['date_to'] ) ) : '';

		$args = array(
			'limit'   => 200,
			'orderby' => 'date',
			'order'   => 'DESC',
			'return'  => 'objects',
		);
		if ( '' !== $status ) {
			$args['status'] = array( $status );
		}
		if ( '' !== $date_from || '' !== $date_to ) {
			$args['date_created'] = $date_from . '...' . $date_to;
		}

		$orders   = wc_get_orders( $args );
		$statuses = wc_get_order_statuses();
		?>
		<form method="get" style="margin-top:16px;">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_SLUG ); ?>">
			<input type="hidden" name="tab" value="orders">
			<select name="status">
				<option value=""><?php esc_html_e( 'Всі статуси', self::TD ); ?></option>
				<?php foreach ( $statuses as $key => $label ) : ?>
					<?php $clean = str_replace( 'wc-', '', $key ); ?>
					<option value="<?php echo esc_attr( $clean ); ?>" <?php selected( $status, $clean ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<input type="date" name="date_from" value="<?php echo esc_attr( $date_from ); ?>">
			<input type="date" name="date_to" value="<?php echo esc_attr( $date_to ); ?>">
			<button class="button button-secondary"><?php esc_html_e( 'Фільтрувати', self::TD ); ?></button>
		</form>

		<table class="widefat striped" style="margin-top:12px;">
			<thead>
			<tr>
				<th><?php esc_html_e( 'Замовлення', self::TD ); ?></th>
				<th><?php esc_html_e( 'Дата', self::TD ); ?></th>
				<th><?php esc_html_e( 'Статус', self::TD ); ?></th>
				<th><?php esc_html_e( 'Клієнт', self::TD ); ?></th>
				<th>Email</th>
				<th><?php esc_html_e( 'Сума', self::TD ); ?></th>
				<th><?php esc_html_e( 'Позицій', self::TD ); ?></th>
			</tr>
			</thead>
			<tbody>
			<?php if ( empty( $orders ) ) : ?>
				<tr><td colspan="7"><?php esc_html_e( 'Немає даних.', self::TD ); ?></td></tr>
			<?php else : ?>
				<?php foreach ( $orders as $order ) : ?>
					<tr>
						<td>#<?php echo esc_html( $order->get_id() ); ?></td>
						<td><?php echo esc_html( $order->get_date_created() ? $order->get_date_created()->date_i18n( 'Y-m-d H:i' ) : '' ); ?></td>
						<td><?php echo esc_html( wc_get_order_status_name( $order->get_status() ) ); ?></td>
						<td><?php echo esc_html( $order->get_formatted_billing_full_name() ); ?></td>
						<td><?php echo esc_html( $order->get_billing_email() ); ?></td>
						<td><?php echo wp_kses_post( $order->get_formatted_order_total() ); ?></td>
						<td><?php echo esc_html( count( $order->get_items() ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			<?php endif; ?>
			</tbody>
		</table>
		<?php
	}

	private function render_leads_tab() {
		global $wpdb;
		$leads = $wpdb->get_results( 'SELECT * FROM ' . self::table_name( 'leads' ) . ' ORDER BY created_at DESC LIMIT 300' );
		$admins = get_users(
			array(
				'role__in' => array( 'administrator', 'shop_manager' ),
				'fields'   => array( 'ID', 'display_name' ),
				'number'   => 100,
			)
		);
		?>
		<form method="post" style="margin-top:16px;background:#fff;border:1px solid #dcdcde;padding:12px;">
			<?php wp_nonce_field( 'crm_wp_inline_action' ); ?>
			<input type="hidden" name="crm_wp_action" value="create_lead">
			<input type="hidden" name="crm_wp_tab" value="leads">
			<strong><?php esc_html_e( 'Новий лід', self::TD ); ?></strong>
			<p>
				<input type="text" name="lead_title" placeholder="<?php esc_attr_e( 'Назва ліда', self::TD ); ?>" required>
				<input type="text" name="lead_contact_name" placeholder="<?php esc_attr_e( 'Контакт', self::TD ); ?>">
				<input type="email" name="lead_email" placeholder="email@example.com">
				<input type="number" step="0.01" name="lead_amount" placeholder="0.00">
				<input type="text" name="lead_currency" value="USD" style="width:80px;">
				<select name="lead_status">
					<option value="new"><?php esc_html_e( 'new', self::TD ); ?></option>
					<option value="in_progress"><?php esc_html_e( 'in_progress', self::TD ); ?></option>
					<option value="won"><?php esc_html_e( 'won', self::TD ); ?></option>
					<option value="lost"><?php esc_html_e( 'lost', self::TD ); ?></option>
				</select>
				<select name="lead_stage">
					<option value="incoming"><?php esc_html_e( 'incoming', self::TD ); ?></option>
					<option value="qualified"><?php esc_html_e( 'qualified', self::TD ); ?></option>
					<option value="proposal"><?php esc_html_e( 'proposal', self::TD ); ?></option>
					<option value="negotiation"><?php esc_html_e( 'negotiation', self::TD ); ?></option>
				</select>
				<input type="text" name="lead_source" placeholder="<?php esc_attr_e( 'Джерело', self::TD ); ?>">
				<select name="lead_owner_user_id">
					<option value="0"><?php esc_html_e( 'Відповідальний', self::TD ); ?></option>
					<?php foreach ( $admins as $admin ) : ?>
						<option value="<?php echo esc_attr( $admin->ID ); ?>"><?php echo esc_html( $admin->display_name ); ?></option>
					<?php endforeach; ?>
				</select>
				<input type="datetime-local" name="lead_next_action_at">
				<button class="button button-primary"><?php esc_html_e( 'Додати лід', self::TD ); ?></button>
			</p>
		</form>

		<table class="widefat striped" style="margin-top:12px;">
			<thead>
			<tr>
				<th>ID</th>
				<th><?php esc_html_e( 'Лід', self::TD ); ?></th>
				<th><?php esc_html_e( 'Контакт', self::TD ); ?></th>
				<th><?php esc_html_e( 'Email', self::TD ); ?></th>
				<th><?php esc_html_e( 'Статус', self::TD ); ?></th>
				<th><?php esc_html_e( 'Етап', self::TD ); ?></th>
				<th><?php esc_html_e( 'Сума', self::TD ); ?></th>
				<th><?php esc_html_e( 'Створено', self::TD ); ?></th>
			</tr>
			</thead>
			<tbody>
			<?php if ( empty( $leads ) ) : ?>
				<tr><td colspan="8"><?php esc_html_e( 'Лідів ще немає.', self::TD ); ?></td></tr>
			<?php else : ?>
				<?php foreach ( $leads as $lead ) : ?>
					<tr>
						<td><?php echo esc_html( $lead->id ); ?></td>
						<td><?php echo esc_html( $lead->title ); ?></td>
						<td><?php echo esc_html( $lead->contact_name ); ?></td>
						<td><?php echo esc_html( $lead->contact_email ); ?></td>
						<td><?php echo esc_html( $lead->status ); ?></td>
						<td><?php echo esc_html( $lead->pipeline_stage ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (float) $lead->amount, 2 ) . ' ' . $lead->currency ); ?></td>
						<td><?php echo esc_html( $lead->created_at ); ?></td>
					</tr>
				<?php endforeach; ?>
			<?php endif; ?>
			</tbody>
		</table>
		<?php
	}

	private function render_tasks_tab() {
		global $wpdb;
		$tasks = $wpdb->get_results( 'SELECT * FROM ' . self::table_name( 'tasks' ) . ' ORDER BY created_at DESC LIMIT 300' );
		$leads = $wpdb->get_results( 'SELECT id, title FROM ' . self::table_name( 'leads' ) . ' ORDER BY created_at DESC LIMIT 200' );
		$users = get_users( array( 'fields' => array( 'ID', 'display_name' ), 'number' => 200 ) );
		?>
		<form method="post" style="margin-top:16px;background:#fff;border:1px solid #dcdcde;padding:12px;">
			<?php wp_nonce_field( 'crm_wp_inline_action' ); ?>
			<input type="hidden" name="crm_wp_action" value="create_task">
			<input type="hidden" name="crm_wp_tab" value="tasks">
			<strong><?php esc_html_e( 'Нова задача', self::TD ); ?></strong>
			<p>
				<input type="text" name="task_title" placeholder="<?php esc_attr_e( 'Назва задачі', self::TD ); ?>" required>
				<select name="task_status">
					<option value="todo"><?php esc_html_e( 'todo', self::TD ); ?></option>
					<option value="in_progress"><?php esc_html_e( 'in_progress', self::TD ); ?></option>
					<option value="done"><?php esc_html_e( 'done', self::TD ); ?></option>
				</select>
				<select name="task_priority">
					<option value="low"><?php esc_html_e( 'low', self::TD ); ?></option>
					<option value="normal"><?php esc_html_e( 'normal', self::TD ); ?></option>
					<option value="high"><?php esc_html_e( 'high', self::TD ); ?></option>
				</select>
				<select name="task_related_lead_id">
					<option value="0"><?php esc_html_e( 'Лід', self::TD ); ?></option>
					<?php foreach ( $leads as $lead ) : ?>
						<option value="<?php echo esc_attr( $lead->id ); ?>"><?php echo esc_html( $lead->title ); ?></option>
					<?php endforeach; ?>
				</select>
				<select name="task_related_user_id">
					<option value="0"><?php esc_html_e( 'Користувач', self::TD ); ?></option>
					<?php foreach ( $users as $user ) : ?>
						<option value="<?php echo esc_attr( $user->ID ); ?>"><?php echo esc_html( $user->display_name ); ?></option>
					<?php endforeach; ?>
				</select>
				<select name="task_assignee_user_id">
					<option value="0"><?php esc_html_e( 'Виконавець', self::TD ); ?></option>
					<?php foreach ( $users as $user ) : ?>
						<option value="<?php echo esc_attr( $user->ID ); ?>"><?php echo esc_html( $user->display_name ); ?></option>
					<?php endforeach; ?>
				</select>
				<input type="datetime-local" name="task_due_at">
				<input type="text" name="task_note" placeholder="<?php esc_attr_e( 'Нотатка', self::TD ); ?>">
				<button class="button button-primary"><?php esc_html_e( 'Додати задачу', self::TD ); ?></button>
			</p>
		</form>

		<table class="widefat striped" style="margin-top:12px;">
			<thead>
			<tr>
				<th>ID</th>
				<th><?php esc_html_e( 'Задача', self::TD ); ?></th>
				<th><?php esc_html_e( 'Статус', self::TD ); ?></th>
				<th><?php esc_html_e( 'Пріоритет', self::TD ); ?></th>
				<th><?php esc_html_e( 'Дедлайн', self::TD ); ?></th>
				<th><?php esc_html_e( 'Створено', self::TD ); ?></th>
			</tr>
			</thead>
			<tbody>
			<?php if ( empty( $tasks ) ) : ?>
				<tr><td colspan="6"><?php esc_html_e( 'Задач ще немає.', self::TD ); ?></td></tr>
			<?php else : ?>
				<?php foreach ( $tasks as $task ) : ?>
					<tr>
						<td><?php echo esc_html( $task->id ); ?></td>
						<td><?php echo esc_html( $task->title ); ?></td>
						<td><?php echo esc_html( $task->status ); ?></td>
						<td><?php echo esc_html( $task->priority ); ?></td>
						<td><?php echo esc_html( $task->due_at ); ?></td>
						<td><?php echo esc_html( $task->created_at ); ?></td>
					</tr>
				<?php endforeach; ?>
			<?php endif; ?>
			</tbody>
		</table>
		<?php
	}

	private function render_export_tab() {
		?>
		<div style="margin-top:16px;display:grid;grid-template-columns:repeat(auto-fit,minmax(340px,1fr));gap:16px;">
			<div style="background:#fff;border:1px solid #dcdcde;padding:12px;">
				<h3><?php esc_html_e( 'Експорт CSV', self::TD ); ?></h3>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'crm_wp_export' ); ?>
					<input type="hidden" name="action" value="crm_wp_export">
					<p>
						<select name="dataset" required>
							<option value="users"><?php esc_html_e( 'Користувачі', self::TD ); ?></option>
							<option value="orders"><?php esc_html_e( 'Замовлення Woo', self::TD ); ?></option>
							<option value="leads"><?php esc_html_e( 'Ліди', self::TD ); ?></option>
							<option value="tasks"><?php esc_html_e( 'Задачі', self::TD ); ?></option>
						</select>
						<button class="button button-primary"><?php esc_html_e( 'Експортувати', self::TD ); ?></button>
					</p>
				</form>
			</div>
			<div style="background:#fff;border:1px solid #dcdcde;padding:12px;">
				<h3><?php esc_html_e( 'Імпорт лідів CSV', self::TD ); ?></h3>
				<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'crm_wp_import_leads' ); ?>
					<input type="hidden" name="action" value="crm_wp_import_leads">
					<input type="file" name="csv_file" accept=".csv,text/csv" required>
					<p class="description"><?php esc_html_e( 'Колонки: title,status,pipeline_stage,amount,currency,contact_name,contact_email,source', self::TD ); ?></p>
					<button class="button button-secondary"><?php esc_html_e( 'Імпортувати', self::TD ); ?></button>
				</form>
			</div>
		</div>
		<?php
	}

	public function handle_export() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Недостатньо прав.', self::TD ) );
		}
		check_admin_referer( 'crm_wp_export' );

		$dataset = isset( $_POST['dataset'] ) ? sanitize_key( wp_unslash( $_POST['dataset'] ) ) : '';
		$rows    = array();

		if ( 'users' === $dataset ) {
			$rows = $this->get_users_export_rows();
		} elseif ( 'orders' === $dataset ) {
			$rows = $this->get_orders_export_rows();
		} elseif ( 'leads' === $dataset ) {
			$rows = $this->get_leads_export_rows();
		} elseif ( 'tasks' === $dataset ) {
			$rows = $this->get_tasks_export_rows();
		}

		if ( empty( $rows ) ) {
			wp_die( esc_html__( 'Немає даних для експорту.', self::TD ) );
		}

		$columns = array_keys( $rows[0] );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=crm-wp-' . $dataset . '-' . gmdate( 'Ymd-His' ) . '.csv' );

		$output = fopen( 'php://output', 'w' );
		fputcsv( $output, $columns );
		foreach ( $rows as $row ) {
			fputcsv( $output, $row );
		}
		fclose( $output );
		exit;
	}

	private function get_users_export_rows() {
		$users = get_users(
			array(
				'number'  => 2000,
				'orderby' => 'registered',
				'order'   => 'DESC',
				'fields'  => array( 'ID', 'display_name', 'user_email', 'user_registered' ),
			)
		);

		$rows = array();
		foreach ( $users as $user ) {
			$orders_count = ( class_exists( 'WooCommerce' ) && function_exists( 'wc_get_customer_order_count' ) ) ? (int) wc_get_customer_order_count( $user->ID ) : 0;
			$total_spent  = ( class_exists( 'WooCommerce' ) && function_exists( 'wc_get_customer_total_spent' ) ) ? (float) wc_get_customer_total_spent( $user->ID ) : 0;
			$rows[]       = array(
				'id'          => $user->ID,
				'name'        => $user->display_name,
				'email'       => $user->user_email,
				'registered'  => $user->user_registered,
				'roles'       => $this->get_user_roles_label( $user ),
				'orders'      => $orders_count,
				'total_spent' => $total_spent,
			);
		}
		return $rows;
	}

	private function get_orders_export_rows() {
		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}

		$orders = wc_get_orders(
			array(
				'limit'   => 2000,
				'orderby' => 'date',
				'order'   => 'DESC',
				'return'  => 'objects',
			)
		);

		$rows = array();
		foreach ( $orders as $order ) {
			$rows[] = array(
				'id'       => $order->get_id(),
				'date'     => $order->get_date_created() ? $order->get_date_created()->date_i18n( 'Y-m-d H:i:s' ) : '',
				'status'   => $order->get_status(),
				'customer' => $order->get_formatted_billing_full_name(),
				'email'    => $order->get_billing_email(),
				'total'    => $order->get_total(),
				'items'    => count( $order->get_items() ),
			);
		}
		return $rows;
	}

	private function get_leads_export_rows() {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT id,title,status,pipeline_stage,amount,currency,contact_name,contact_email,source,created_at,updated_at FROM ' . self::table_name( 'leads' ) . ' ORDER BY created_at DESC LIMIT 5000', ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	private function get_tasks_export_rows() {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT id,title,status,priority,related_lead_id,related_user_id,assignee_user_id,due_at,note,created_at,updated_at FROM ' . self::table_name( 'tasks' ) . ' ORDER BY created_at DESC LIMIT 5000', ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	public function handle_import_leads() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Недостатньо прав.', self::TD ) );
		}
		check_admin_referer( 'crm_wp_import_leads' );

		$redirect = $this->admin_page_url( array( 'tab' => 'export' ) );

		if ( empty( $_FILES['csv_file']['tmp_name'] ) || ! is_uploaded_file( $_FILES['csv_file']['tmp_name'] ) ) {
			wp_safe_redirect( add_query_arg( 'crm_notice', 'import_error', $redirect ) );
			exit;
		}

		$filetype = wp_check_filetype( sanitize_file_name( wp_unslash( $_FILES['csv_file']['name'] ) ) );
		if ( empty( $filetype['ext'] ) || 'csv' !== strtolower( (string) $filetype['ext'] ) ) {
			wp_safe_redirect( add_query_arg( 'crm_notice', 'import_error', $redirect ) );
			exit;
		}

		$file = fopen( $_FILES['csv_file']['tmp_name'], 'r' );
		if ( ! $file ) {
			wp_safe_redirect( add_query_arg( 'crm_notice', 'import_error', $redirect ) );
			exit;
		}

		$header = fgetcsv( $file );
		if ( empty( $header ) ) {
			fclose( $file );
			wp_safe_redirect( add_query_arg( 'crm_notice', 'import_error', $redirect ) );
			exit;
		}

		$header = array_map(
			static function( $h ) {
				return sanitize_key( strtolower( trim( (string) $h ) ) );
			},
			$header
		);

		$allowed_status = array( 'new', 'in_progress', 'won', 'lost' );
		$allowed_stage  = array( 'incoming', 'qualified', 'proposal', 'negotiation' );

		global $wpdb;
		$table = self::table_name( 'leads' );

		while ( ( $row = fgetcsv( $file ) ) !== false ) {
			$data = array();
			foreach ( $header as $i => $key ) {
				$data[ $key ] = isset( $row[ $i ] ) ? trim( (string) $row[ $i ] ) : '';
			}

			$title = isset( $data['title'] ) ? sanitize_text_field( $data['title'] ) : '';
			if ( '' === $title ) {
				continue;
			}

			$status = isset( $data['status'] ) ? sanitize_key( $data['status'] ) : 'new';
			if ( ! in_array( $status, $allowed_status, true ) ) {
				$status = 'new';
			}
			$stage = isset( $data['pipeline_stage'] ) ? sanitize_key( $data['pipeline_stage'] ) : 'incoming';
			if ( ! in_array( $stage, $allowed_stage, true ) ) {
				$stage = 'incoming';
			}

			$wpdb->insert(
				$table,
				array(
					'title'          => $title,
					'status'         => $status,
					'pipeline_stage' => $stage,
					'amount'         => isset( $data['amount'] ) ? (float) $data['amount'] : 0,
					'currency'       => isset( $data['currency'] ) ? sanitize_text_field( $data['currency'] ) : 'USD',
					'contact_name'   => isset( $data['contact_name'] ) ? sanitize_text_field( $data['contact_name'] ) : '',
					'contact_email'  => isset( $data['contact_email'] ) ? sanitize_email( $data['contact_email'] ) : '',
					'source'         => isset( $data['source'] ) ? sanitize_text_field( $data['source'] ) : '',
					'created_at'     => current_time( 'mysql' ),
					'updated_at'     => current_time( 'mysql' ),
				),
				array( '%s', '%s', '%s', '%f', '%s', '%s', '%s', '%s', '%s', '%s' )
			);
		}

		fclose( $file );
		wp_safe_redirect( add_query_arg( 'crm_notice', 'import_done', $redirect ) );
		exit;
	}
}
