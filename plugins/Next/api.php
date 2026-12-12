<?php
/**
 * Next portal JSON API
 *
 * The Next portal (static app served at /next/) calls this endpoint with the
 * user's RosarioSIS session cookie: same origin, same login, same permissions.
 * RosarioSIS is booted in full (Warehouse.php), so reads and writes use core
 * functions, including DBDate() and its sim date.
 *
 * GET  api.php?action=session
 * GET  api.php?action=teaching-center&date=YYYY-MM-DD
 *
 * Writes (POST) must send the X-CSRF-Token header returned by action=session.
 *
 * @package Next plugin
 */

// Never let a PHP notice corrupt the JSON response.
ini_set( 'display_errors', '0' );

require_once __DIR__ . '/includes/Api.fnc.php';

/**
 * No RosarioSIS session cookie: answer before session_start().
 * Starting a session here would set a second "RosarioSIS" cookie scoped to
 * /plugins/Next/, which the browser would then send ahead of the real one
 * and the user would look logged out to this API even after logging in.
 */
if ( empty( $_COOKIE['RosarioSIS'] ) )
{
	NextApiSend( 401, [ 'error' => 'not_logged_in' ] );
}

// RosarioSIS includes files relative to its root.
chdir( __DIR__ . '/../..' );

// Warehouse.php may print HTML (database error, CSRF message): capture it.
ob_start();

require_once 'Warehouse.php';

$boot_output = ob_get_clean();

if ( $boot_output !== '' && trim( $boot_output ) !== '' )
{
	error_log( 'Next API: Warehouse output: ' . mb_substr( strip_tags( $boot_output ), 0, 500 ) );

	NextApiSend( 500, [ 'error' => 'boot_failed' ] );
}

global $RosarioPlugins;

if ( empty( $RosarioPlugins['Next'] ) )
{
	// Plugin not activated in School > Configuration > Plugins.
	NextApiSend( 404, [ 'error' => 'plugin_inactive' ] );
}

if ( empty( $_SESSION['STAFF_ID'] ) )
{
	NextApiSend( 401, [ 'error' => 'not_logged_in' ] );
}

if ( User( 'PROFILE' ) !== 'teacher' )
{
	// Teacher Next only, for now.
	NextApiSend( 403, [ 'error' => 'teachers_only' ] );
}

NextApiEnsureContext();

$method = $_SERVER['REQUEST_METHOD'];

if ( $method !== 'GET' )
{
	NextApiCheckCsrf();
}

// Keep the session open, even for reads: SimDate() (DBDate()) falls back to the
// real date once the session is closed. Requests of one user therefore run one
// at a time (PHP session lock).

$action = isset( $_GET['action'] ) ? (string) $_GET['action'] : '';

switch ( $method . ' ' . $action )
{
	case 'GET session':

		NextApiSend( 200, NextApiSession() );

	case 'GET teaching-center':

		require_once __DIR__ . '/includes/TeachingCenter.fnc.php';

		$date = NextApiDateParam( 'date' );

		NextApiSend( 200, NextTeachingCenter( $date ) );

	default:

		NextApiSend( 404, [ 'error' => 'unknown_action' ] );
}
