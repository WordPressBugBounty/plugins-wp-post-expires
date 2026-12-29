<?php
/**
 * Uninstall routine: removes every trace of the plugin.
 *
 * Only runs when the administrator explicitly deletes the plugin, never on
 * deactivation. The paid copy runs the same routine from the Freemius
 * after_uninstall hook (see freemius.php).
 *
 * @package WPPostExpires
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/src/uninstall-routine.php';

wppe_uninstall_all();
