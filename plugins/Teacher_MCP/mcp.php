<?php
/**
 * Teacher MCP endpoint (Streamable HTTP transport, stateless, JSON responses)
 *
 * Claude sends JSON-RPC messages with `Authorization: Bearer <access token>`.
 * Without a valid token: 401 and the protected resource metadata URL
 * (WWW-Authenticate), which starts the OAuth flow (well-known.php,
 * authorize.php, token.php).
 *
 * @link https://modelcontextprotocol.io/specification/2025-11-25/basic/authorization
 *
 * @package Teacher MCP plugin
 */

define( 'TEACHER_MCP_VERSION', '1.6' );

ini_set( 'display_errors', '0' );

require_once __DIR__ . '/includes/Common.fnc.php';
require_once __DIR__ . '/includes/Protocol.fnc.php';
require_once __DIR__ . '/includes/Tools.fnc.php';
require_once __DIR__ . '/includes/Requests.fnc.php';
require_once __DIR__ . '/includes/Students.fnc.php';
require_once __DIR__ . '/includes/OfficeAttendance.fnc.php';
require_once __DIR__ . '/includes/Departments.fnc.php';
require_once __DIR__ . '/includes/Messages.fnc.php';
require_once __DIR__ . '/includes/StudentMessages.fnc.php';
require_once __DIR__ . '/includes/Interventions.fnc.php';
require_once __DIR__ . '/includes/Bulk.fnc.php';

/**
 * Send a JSON response and exit
 *
 * @param int        $status  HTTP status.
 * @param array|null $body    Body, null for none.
 * @param array      $headers Additional headers.
 */
function TeacherMcpSend( $status, $body = null, $headers = [] )
{
	global $teacher_mcp_sent;

	$teacher_mcp_sent = true;

	while ( ob_get_level() )
	{
		ob_end_clean();
	}

	http_response_code( $status );

	header( 'Cache-Control: no-store' );
	header( 'X-Content-Type-Options: nosniff' );

	foreach ( $headers as $header )
	{
		header( $header );
	}

	if ( $body !== null )
	{
		header( 'Content-Type: application/json; charset=utf-8' );

		echo json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );
	}

	exit;
}

/**
 * Answer JSON when RosarioSIS stops the request on its own (database error)
 */
function TeacherMcpShutdown()
{
	global $teacher_mcp_sent,
		$teacher_mcp_id;

	if ( ! empty( $teacher_mcp_sent ) )
	{
		return;
	}

	$output = '';

	while ( ob_get_level() )
	{
		$output .= ob_get_clean();
	}

	error_log( 'Teacher_MCP: stopped' . ( $output !== '' ? ' with output: ' . mb_substr( strip_tags( $output ), 0, 500 ) : '' ) );

	if ( ! headers_sent() )
	{
		http_response_code( 500 );

		header( 'Content-Type: application/json; charset=utf-8' );
	}

	echo json_encode( TeacherMcpRpcError( $teacher_mcp_id, -32603, 'Internal error. Details were written to the server log.' ) );
}

/**
 * 401: start (or restart) the OAuth flow
 *
 * @param string $error Bearer error (invalid_token) or ''.
 */
function TeacherMcpUnauthorized( $error = '' )
{
	TeacherMcpSend(
		401,
		TeacherMcpRpcError( null, -32001, $error ? 'Invalid or expired access token.' : 'Authorization required.' ),
		[ 'WWW-Authenticate: Bearer resource_metadata="' . TeacherMcpResourceMetadataUrl() . '"' .
			( $error ? ', error="' . $error . '"' : '' ) . ', scope="teacher"' ]
	);
}

/**
 * Bearer token from the Authorization header
 *
 * @return string
 */
function TeacherMcpBearer()
{
	$authorization = isset( $_SERVER['HTTP_AUTHORIZATION'] ) ? $_SERVER['HTTP_AUTHORIZATION'] :
		( isset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] : '' );

	if ( ! $authorization && function_exists( 'getallheaders' ) )
	{
		foreach ( getallheaders() as $name => $value )
		{
			if ( strtolower( $name ) === 'authorization' )
			{
				$authorization = $value;
			}
		}
	}

	return preg_match( '/^Bearer\s+(\S+)$/i', trim( $authorization ), $matches ) ? $matches[1] : '';
}

if ( $_SERVER['REQUEST_METHOD'] !== 'POST' )
{
	// Stateless: no server-sent event stream (GET), no session to end (DELETE).
	TeacherMcpSend( 405, null, [ 'Allow: POST' ] );
}

// DNS rebinding protection: browsers send Origin, Claude's servers do not.
if ( ! empty( $_SERVER['HTTP_ORIGIN'] ) )
{
	$origin_host = parse_url( $_SERVER['HTTP_ORIGIN'], PHP_URL_HOST );

	$host = preg_replace( '/:\d+$/', '', isset( $_SERVER['HTTP_HOST'] ) ? $_SERVER['HTTP_HOST'] : '' );

	if ( ! $origin_host || strcasecmp( $origin_host, $host ) !== 0 )
	{
		TeacherMcpSend( 403, TeacherMcpRpcError( null, -32000, 'Forbidden origin.' ) );
	}
}

if ( ! empty( $_SERVER['HTTP_MCP_PROTOCOL_VERSION'] )
	&& ! in_array( $_SERVER['HTTP_MCP_PROTOCOL_VERSION'], TeacherMcpProtocolVersions(), true ) )
{
	TeacherMcpSend( 400, TeacherMcpRpcError( null, -32600, 'Unsupported MCP-Protocol-Version.' ) );
}

$token = TeacherMcpBearer();

if ( ! $token )
{
	TeacherMcpUnauthorized();
}

$raw = file_get_contents( 'php://input', false, null, 0, 1048576 );

// At most a few calls work in RosarioSIS at once; the others wait their turn (a burst cannot overload the server).
$teacher_mcp_slot = TeacherMcpSlot();

if ( ! $teacher_mcp_slot )
{
	TeacherMcpSend( 503, TeacherMcpRpcError( null, -32000, 'The server is busy. Retry in a few seconds.' ), [ 'Retry-After: 5' ] );
}

TeacherMcpBootPrepare( false );

require_once 'Warehouse.php';

if ( ! TeacherMcpBootCheck() )
{
	TeacherMcpSend( 503, TeacherMcpRpcError( null, -32603, 'RosarioSIS is not available.' ) );
}

register_shutdown_function( 'TeacherMcpShutdown' );

ob_start();

if ( ! TeacherMcpActive() )
{
	TeacherMcpSend( 403, TeacherMcpRpcError( null, -32000, 'Claude connectors are turned off (Teacher MCP plugin).' ) );
}

TeacherMcpInstall();

$access = TeacherMcpTokenFind( 'access', $token );

$connector = $access ? TeacherMcpConnector( 'ID', $access['CONNECTOR_ID'] ) : null;

if ( ! $connector || ! TeacherMcpOwner( $connector ) )
{
	TeacherMcpUnauthorized( 'invalid_token' );
}

$message = json_decode( (string) $raw, true );

if ( json_last_error() !== JSON_ERROR_NONE )
{
	TeacherMcpSend( 400, TeacherMcpRpcError( null, -32700, 'Parse error.' ) );
}

$teacher_mcp_id = is_array( $message ) && isset( $message['id'] ) ? $message['id'] : null;

// Next portal functions the tools use.
foreach ( [ 'Api', 'TeachingCenter', 'Section', 'Attendance', 'Gradebook', 'Assignments', 'AssignmentTypes', 'FinalGrades', 'Student', 'AdminStudents', 'Graduation', 'Departments', 'Messaging', 'Interventions' ] as $file )
{
	require_once __DIR__ . '/../Next/includes/' . $file . '.fnc.php';
}

DBQuery( "UPDATE teacher_mcp_connectors
	SET LAST_USED_AT=CURRENT_TIMESTAMP
	WHERE ID='" . (int) $connector['ID'] . "'" );

$response = TeacherMcpHandleMessage( $message, $connector );

if ( $response === null )
{
	TeacherMcpSend( 202 );
}

TeacherMcpSend( 200, $response );
