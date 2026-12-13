<?php
/**
 * OAuth token endpoint
 *
 * POST application/x-www-form-urlencoded, client authenticated with the
 * connector's client ID and secret (HTTP Basic or form fields):
 * - grant_type=authorization_code: code, redirect_uri, code_verifier (PKCE S256);
 * - grant_type=refresh_token: refresh_token. Refresh tokens are used once (rotated).
 *
 * Access tokens last 1 hour, refresh tokens 30 days.
 *
 * @package Teacher MCP plugin
 */

ini_set( 'display_errors', '0' );

require_once __DIR__ . '/includes/Common.fnc.php';

define( 'TEACHER_MCP_ACCESS_SECONDS', 3600 );
define( 'TEACHER_MCP_REFRESH_SECONDS', 30 * 86400 );

/**
 * Send a JSON response and exit
 *
 * @param int   $status  HTTP status.
 * @param array $body    Body.
 * @param array $headers Additional headers.
 */
function TeacherMcpTokenSend( $status, $body, $headers = [] )
{
	while ( ob_get_level() )
	{
		ob_end_clean();
	}

	http_response_code( $status );

	foreach ( $headers as $header )
	{
		header( $header );
	}

	header( 'Content-Type: application/json; charset=utf-8' );
	header( 'Cache-Control: no-store' );
	header( 'Pragma: no-cache' );

	echo json_encode( $body, JSON_UNESCAPED_SLASHES );

	exit;
}

if ( $_SERVER['REQUEST_METHOD'] !== 'POST' )
{
	TeacherMcpTokenSend( 405, [ 'error' => 'invalid_request' ], [ 'Allow: POST' ] );
}

// Raw form values: Warehouse.php escapes and strips $_REQUEST.
parse_str( (string) file_get_contents( 'php://input', false, null, 0, 65536 ), $form );

$param = function( $name ) use ( $form )
{
	return isset( $form[ $name ] ) && is_string( $form[ $name ] ) ? $form[ $name ] : '';
};

$client_id = $param( 'client_id' );

$client_secret = $param( 'client_secret' );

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

if ( preg_match( '/^Basic\s+(\S+)$/i', trim( $authorization ), $matches ) )
{
	$pair = explode( ':', (string) base64_decode( $matches[1] ), 2 );

	if ( count( $pair ) === 2 )
	{
		// RFC 6749 2.3.1: form-urlencoded before Base64.
		$client_id = urldecode( $pair[0] );
		$client_secret = urldecode( $pair[1] );
	}
}

TeacherMcpBootPrepare( false );

require_once 'Warehouse.php';

if ( ! TeacherMcpBootCheck() )
{
	TeacherMcpTokenSend( 500, [ 'error' => 'server_error' ] );
}

if ( ! TeacherMcpActive() )
{
	TeacherMcpTokenSend( 400, [ 'error' => 'invalid_client', 'error_description' => 'Claude connectors are turned off.' ] );
}

TeacherMcpInstall();

$connector = TeacherMcpConnector( 'CLIENT_ID', $client_id );

if ( ! $connector
	|| ! hash_equals( (string) $connector['CLIENT_SECRET_HASH'], TeacherMcpHash( $client_secret ) ) )
{
	TeacherMcpTokenSend(
		401,
		[ 'error' => 'invalid_client', 'error_description' => 'Unknown client ID or wrong client secret.' ],
		[ 'WWW-Authenticate: Basic realm="RosarioSIS"' ]
	);
}

if ( ! TeacherMcpOwner( $connector ) )
{
	TeacherMcpTokenSend( 400, [ 'error' => 'invalid_grant', 'error_description' => 'This connector can no longer be used. Make a new one in Next.' ] );
}

$grant_type = $param( 'grant_type' );

if ( $grant_type === 'authorization_code' )
{
	$code = TeacherMcpTokenFind( 'code', $param( 'code' ) );

	if ( ! $code
		|| (int) $code['CONNECTOR_ID'] !== (int) $connector['ID'] )
	{
		TeacherMcpTokenSend( 400, [ 'error' => 'invalid_grant', 'error_description' => 'Unknown or expired code.' ] );
	}

	// Used once, whatever happens next.
	TeacherMcpTokenDelete( $code['TOKEN_HASH'] );

	if ( $param( 'redirect_uri' ) !== (string) $code['REDIRECT_URI'] )
	{
		TeacherMcpTokenSend( 400, [ 'error' => 'invalid_grant', 'error_description' => 'redirect_uri does not match.' ] );
	}

	$verifier = $param( 'code_verifier' );

	$challenge = rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );

	if ( ! preg_match( '/^[A-Za-z0-9._~-]{43,128}$/', $verifier )
		|| ! hash_equals( (string) $code['CODE_CHALLENGE'], $challenge ) )
	{
		TeacherMcpTokenSend( 400, [ 'error' => 'invalid_grant', 'error_description' => 'PKCE verification failed.' ] );
	}
}
elseif ( $grant_type === 'refresh_token' )
{
	$refresh = TeacherMcpTokenFind( 'refresh', $param( 'refresh_token' ) );

	if ( ! $refresh
		|| (int) $refresh['CONNECTOR_ID'] !== (int) $connector['ID'] )
	{
		TeacherMcpTokenSend( 400, [ 'error' => 'invalid_grant', 'error_description' => 'Unknown or expired refresh token.' ] );
	}

	TeacherMcpTokenDelete( $refresh['TOKEN_HASH'] );
}
else
{
	TeacherMcpTokenSend( 400, [ 'error' => 'unsupported_grant_type' ] );
}

// Expired tokens of this connector: clean up.
DBQuery( "DELETE FROM teacher_mcp_tokens
	WHERE CONNECTOR_ID='" . (int) $connector['ID'] . "'
	AND EXPIRES_AT<'" . date( 'Y-m-d H:i:s' ) . "'" );

TeacherMcpTokenSend( 200, [
	'access_token' => TeacherMcpTokenCreate( 'access', $connector['ID'], TEACHER_MCP_ACCESS_SECONDS ),
	'token_type' => 'Bearer',
	'expires_in' => TEACHER_MCP_ACCESS_SECONDS,
	'refresh_token' => TeacherMcpTokenCreate( 'refresh', $connector['ID'], TEACHER_MCP_REFRESH_SECONDS ),
	'scope' => 'teacher',
] );
