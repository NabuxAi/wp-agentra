<?php
/**
 * Plugin Name: WP Agentra (legacy entry)
 * Description: Compatibility entry point for existing WP Claude Bridge installations.
 * Version: 3.9.10
 * Author: Account City
 * License: GPLv2 or later
 * Text Domain: wp-claude-bridge
 */
defined( 'ABSPATH' ) || exit;
if ( ! defined( 'CB_PLUGIN_FILE' ) ) {
	define( 'CB_PLUGIN_FILE', __FILE__ );
}
require_once __DIR__ . '/wp-agentra.php';
