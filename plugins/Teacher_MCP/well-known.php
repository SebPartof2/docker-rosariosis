<?php
/**
 * OAuth discovery documents for Claude
 *
 * Apache maps these root URLs here (conf/apache-teacher-mcp.conf):
 * - /.well-known/oauth-protected-resource[/...]  Protected resource metadata (RFC 9728)
 * - /.well-known/oauth-authorization-server[/...] Authorization server metadata (RFC 8414)
 * - /.well-known/openid-configuration[/...]      Same, for clients that look there first
 *
 * The issuer is the site root; the MCP server is plugins/Teacher_MCP/mcp.php.
 * Claude registers no client: the client ID and secret come from a connector
 * made in Next.
 *
 * @package Teacher MCP plugin
 */

ini_set( 'display_errors', '0' );

// TEACHER_MCP_BASE_URL may be defined there.
@include_once __DIR__ . '/../../config.inc.php';

require_once __DIR__ . '/includes/Common.fnc.php';

$path = (string) parse_url( isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '', PHP_URL_PATH );

$doc = isset( $_GET['doc'] ) ? (string) $_GET['doc'] : '';

if ( strpos( $path, '/.well-known/oauth-protected-resource' ) === 0 )
{
	$doc = 'resource';
}
elseif ( strpos( $path, '/.well-known/oauth-authorization-server' ) === 0
	|| strpos( $path, '/.well-known/openid-configuration' ) === 0 )
{
	$doc = 'server';
}

$base = TeacherMcpBaseUrl();

$plugin = $base . '/plugins/Teacher_MCP';

if ( $doc === 'resource' )
{
	$body = [
		'resource' => TeacherMcpServerUrl(),
		'authorization_servers' => [ $base ],
		'scopes_supported' => [ 'teacher' ],
		'bearer_methods_supported' => [ 'header' ],
		'resource_name' => 'RosarioSIS (teacher)',
	];
}
elseif ( $doc === 'server' )
{
	$body = [
		'issuer' => $base,
		'authorization_endpoint' => $plugin . '/authorize.php',
		'token_endpoint' => $plugin . '/token.php',
		'scopes_supported' => [ 'teacher' ],
		'response_types_supported' => [ 'code' ],
		'grant_types_supported' => [ 'authorization_code', 'refresh_token' ],
		'code_challenge_methods_supported' => [ 'S256' ],
		'token_endpoint_auth_methods_supported' => [ 'client_secret_post', 'client_secret_basic' ],
		'service_documentation' => $base . '/next/#/connectors',
	];
}
else
{
	http_response_code( 404 );

	header( 'Content-Type: application/json' );

	echo '{"error":"not_found"}';

	exit;
}

header( 'Content-Type: application/json; charset=utf-8' );
header( 'Cache-Control: public, max-age=300' );
header( 'Access-Control-Allow-Origin: *' );

echo json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );
