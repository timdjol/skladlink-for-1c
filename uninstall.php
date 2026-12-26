<?php
/**
 * Removes the settings and temporary files. The links between the products and 1C stay:
 * without them the next exchange would create every product again.
 *
 * @package Skladlink
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/src/Settings.php';
require_once __DIR__ . '/src/Report.php';
require_once __DIR__ . '/src/Files.php';

delete_option( Skladlink\Settings::OPTION );
delete_option( Skladlink\Settings::PRICE_TYPES_OPTION );
delete_option( Skladlink\Report::OPTION );
delete_option( 'skladlink_sent_orders' );
Skladlink\Files::delete( Skladlink\Files::root() );
