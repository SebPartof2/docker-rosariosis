<?php
/**
 * Sim Date module Menu entries
 *
 * Sim Date is in the School menu (admins), in its own "Sim Date" section after
 * the stock entries. Only users allowed to use and edit the program see it:
 * install.sql gives it to the Administrator profiles, and SimDate.php also
 * checks the user is an admin who can edit.
 *
 * Works whichever of School_Setup and Sim_Date loads its Menu.php first:
 * School_Setup appends what is already there after its own entries.
 *
 * @see docs/sim-date.md
 *
 * @package RosarioSIS
 * @subpackage modules
 */

$menu['School_Setup']['admin'] = issetVal( $menu['School_Setup']['admin'], [] ) + [
	// Section header (numeric key), past stock School's 1-3.
	90 => _( 'Sim Date' ),
	'Sim_Date/SimDate.php' => _( 'Sim Date' ),
];

// Changing the sim date requires the "Can Edit" permission.
$exceptions['School_Setup']['Sim_Date/SimDate.php'] = true;
