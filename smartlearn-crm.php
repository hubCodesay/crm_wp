<?php
/**
 * Plugin Name: CRM_WP
 * Plugin URI: https://stabion.studio/plugins/smartlearn-lms
 * Description: Незалежна CRM для WordPress та WooCommerce: клієнти, замовлення, ліди, задачі, експорт/імпорт CSV.
 * Version: 1.1.0
 * Author: Stabion Studio
 * Author URI: https://stabion.studio
 * Text Domain: crm-wp
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * License: GPL v2 or later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CRM_WP_PATH', plugin_dir_path( __FILE__ ) );
define( 'CRM_WP_VERSION', '1.1.0' );

require_once CRM_WP_PATH . 'includes/class-crm.php';

register_activation_hook(
	__FILE__,
	static function() {
		if ( class_exists( 'SmartLearn_LMS_CRM' ) ) {
			SmartLearn_LMS_CRM::activate();
		}
	}
);

add_action(
	'plugins_loaded',
	static function() {
		load_plugin_textdomain( 'crm-wp', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
		if ( class_exists( 'SmartLearn_LMS_CRM' ) ) {
			new SmartLearn_LMS_CRM();
		}
	}
);
