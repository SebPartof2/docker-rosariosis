<?php
/**
 * OAuth authorization endpoint: the page Claude opens to connect
 *
 * The connector's owner signs in to RosarioSIS (through Next) and approves.
 * The answer goes back to Claude's redirect URI with a code (10 minutes, used
 * once, PKCE S256 required).
 *
 * The RosarioSIS cookie is SameSite=Strict: the browser does not send it when
 * claude.ai opens this page. The page then reloads itself once (a same-site
 * navigation, which carries the cookie) before asking to sign in.
 *
 * @package Teacher MCP plugin
 */

ini_set( 'display_errors', '0' );

require_once __DIR__ . '/includes/Common.fnc.php';

define( 'TEACHER_MCP_CODE_SECONDS', 600 );

$keys = [ 'response_type', 'client_id', 'redirect_uri', 'state', 'code_challenge', 'code_challenge_method', 'scope', 'resource' ];

// Raw values (Warehouse.php escapes $_REQUEST only).
$source = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;

$oauth = [];

foreach ( $keys as $key )
{
	if ( isset( $source[ $key ] ) && is_string( $source[ $key ] ) )
	{
		$oauth[ $key ] = $source[ $key ];
	}
}

$self = '/plugins/Teacher_MCP/authorize.php?' . http_build_query( $oauth );

/**
 * HTML escape
 *
 * @param string $text Text.
 *
 * @return string
 */
function TeacherMcpH( $text )
{
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

/**
 * Output a page and exit
 *
 * @param string $title Title.
 * @param string $html  Body HTML.
 * @param int    $status HTTP status.
 */
function TeacherMcpPage( $title, $html, $status = 200 )
{
	while ( ob_get_level() )
	{
		ob_end_clean();
	}

	http_response_code( $status );

	header( 'Content-Type: text/html; charset=utf-8' );
	header( 'Cache-Control: no-store' );
	header( 'X-Frame-Options: DENY' );
	header( "Content-Security-Policy: frame-ancestors 'none'" );
	header( 'Referrer-Policy: no-referrer' );
	?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo TeacherMcpH( $title ); ?></title>
<style>
	* { box-sizing: border-box; }
	body { margin: 0; font: 14px/1.45 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color: #1f2933; background: #eef1f4; }
	header { background: #12355b; color: #fff; padding: 10px 18px; font-size: 18px; }
	header b { letter-spacing: .5px; }
	main { max-width: 520px; margin: 32px auto; background: #fff; border: 1px solid #cfd6dd; border-radius: 4px; }
	h1 { font-size: 17px; margin: 0; padding: 14px 18px; border-bottom: 1px solid #e1e6eb; background: #f7f9fa; }
	.body { padding: 16px 18px; }
	dl { margin: 0 0 14px; display: grid; grid-template-columns: 120px 1fr; gap: 6px 10px; }
	dt { color: #5b6b79; }
	dd { margin: 0; }
	ul { margin: 0; padding-left: 18px; }
	.note { color: #5b6b79; font-size: 13px; margin: 12px 0 0; }
	.err { color: #9b1c1c; }
	.actions { display: flex; gap: 8px; justify-content: flex-end; padding: 12px 18px; border-top: 1px solid #e1e6eb; background: #f7f9fa; }
	button, .btn { font: inherit; padding: 6px 14px; border-radius: 3px; border: 1px solid #9aa8b5; background: #fff; color: #1f2933; cursor: pointer; text-decoration: none; }
	button.primary { background: #1d5fa8; border-color: #1d5fa8; color: #fff; }
	a { color: #1d5fa8; }
</style>
</head>
<body>
<header><b>next</b> · RosarioSIS</header>
<main>
<h1><?php echo TeacherMcpH( $title ); ?></h1>
<?php echo $html; ?>
</main>
</body>
</html>
	<?php
	exit;
}

/**
 * Error page (the redirect URI is not trusted yet, or Claude cannot be told)
 *
 * @param string $message Message (HTML).
 */
function TeacherMcpErrorPage( $message )
{
	TeacherMcpPage( 'Cannot connect Claude', '<div class="body"><p class="err">' . $message . '</p></div>', 400 );
}

/**
 * Send the browser back to Claude
 *
 * @param string $redirect_uri Redirect URI (checked).
 * @param array  $params       code or error, state.
 */
function TeacherMcpBackToClaude( $redirect_uri, $params )
{
	while ( ob_get_level() )
	{
		ob_end_clean();
	}

	$params['iss'] = TeacherMcpBaseUrl();

	header( 'Cache-Control: no-store' );
	header( 'Location: ' . $redirect_uri . ( strpos( $redirect_uri, '?' ) === false ? '?' : '&' ) . http_build_query( $params ) );

	http_response_code( 302 );

	exit;
}

/**
 * Sign in through Next, then come back here
 *
 * @param string $self This page's URL (path and query).
 */
function TeacherMcpSignIn( $self )
{
	header( 'Cache-Control: no-store' );
	header( 'Location: /next/?return=' . rawurlencode( $self ) );

	http_response_code( 302 );

	exit;
}

if ( empty( $_COOKIE['RosarioSIS'] ) )
{
	if ( empty( $_GET['_b'] ) )
	{
		// Maybe signed in: the Strict cookie was held back. Reload once, same-site.
		$again = $self . '&_b=1';

		TeacherMcpPage(
			'Connecting Claude…',
			'<div class="body"><p>Checking your RosarioSIS sign-in…</p>' .
			'<p class="note"><a href="' . TeacherMcpH( $again ) . '">Continue</a></p></div>' .
			'<script>location.replace(' . json_encode( $again, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP ) . ');</script>'
		);
	}

	TeacherMcpSignIn( $self );
}

TeacherMcpBootPrepare( true );

require_once 'Warehouse.php';

if ( ! TeacherMcpBootCheck() )
{
	TeacherMcpErrorPage( 'RosarioSIS is not available. Try again in a moment.' );
}

if ( ! TeacherMcpActive() )
{
	TeacherMcpErrorPage( 'Claude connectors are turned off. An administrator can activate the "Teacher MCP" and "Next" plugins in School &gt; Configuration &gt; Plugins.' );
}

TeacherMcpInstall();

$connector = TeacherMcpConnector( 'CLIENT_ID', issetVal( $oauth['client_id'], '' ) );

if ( ! $connector )
{
	TeacherMcpErrorPage( 'Unknown connector. Check the OAuth Client ID in Claude\'s connector settings, or make a new connector in Next.' );
}

$redirect_uri = issetVal( $oauth['redirect_uri'], '' );

if ( ! TeacherMcpRedirectAllowed( $redirect_uri ) )
{
	TeacherMcpErrorPage( 'This address cannot receive RosarioSIS access: ' . TeacherMcpH( $redirect_uri ) );
}

$state = issetVal( $oauth['state'], '' );

$back = $state !== '' ? [ 'state' => $state ] : [];

if ( issetVal( $oauth['response_type'] ) !== 'code' )
{
	TeacherMcpBackToClaude( $redirect_uri, [ 'error' => 'unsupported_response_type' ] + $back );
}

$challenge = issetVal( $oauth['code_challenge'], '' );

if ( issetVal( $oauth['code_challenge_method'] ) !== 'S256'
	|| ! preg_match( '/^[A-Za-z0-9_-]{43,128}$/', $challenge ) )
{
	TeacherMcpBackToClaude( $redirect_uri, [ 'error' => 'invalid_request', 'error_description' => 'PKCE S256 is required.' ] + $back );
}

require_once __DIR__ . '/../Next/includes/FirstLogin.fnc.php';

// Not signed in, or the first-login password step is pending: Next handles both.
if ( empty( $_SESSION['STAFF_ID'] )
	|| NextFirstLoginPending() )
{
	TeacherMcpSignIn( $self );
}

$owner = TeacherMcpOwner( $connector );

if ( ! $owner )
{
	TeacherMcpErrorPage( 'This connector can no longer be used (new school year, or its owner changed profile). Make a new one in Next.' );
}

if ( (int) User( 'STAFF_ID' ) !== (int) $owner['STAFF_ID'] )
{
	TeacherMcpErrorPage( 'This connector belongs to <b>' . TeacherMcpH( $owner['NAME'] ) . '</b>. You are signed in as ' .
		TeacherMcpH( User( 'NAME' ) ) . '. <a href="/index.php?modfunc=logout&amp;token=' . TeacherMcpH( $_SESSION['token'] ) .
		'">Sign out</a>, then connect again from Claude.' );
}

if ( $_SERVER['REQUEST_METHOD'] === 'POST' )
{
	if ( empty( $_POST['csrf'] )
		|| ! hash_equals( (string) $_SESSION['token'], (string) $_POST['csrf'] ) )
	{
		TeacherMcpErrorPage( 'This page expired. Connect again from Claude.' );
	}

	if ( issetVal( $_POST['decision'] ) !== 'allow' )
	{
		TeacherMcpBackToClaude( $redirect_uri, [ 'error' => 'access_denied' ] + $back );
	}

	$code = TeacherMcpTokenCreate( 'code', $connector['ID'], TEACHER_MCP_CODE_SECONDS, [
		'REDIRECT_URI' => $redirect_uri,
		'CODE_CHALLENGE' => $challenge,
	] );

	error_log( 'Teacher_MCP: ' . User( 'USERNAME' ) . ' connected Claude with connector ' . (int) $connector['ID'] );

	TeacherMcpBackToClaude( $redirect_uri, [ 'code' => $code ] + $back );
}

$teachers = TeacherMcpConnectorTeachers( $connector );

$can = $teachers ? [ 'View your sections, rosters, students, attendance, grade books and final grades' ] : [];

if ( $connector['CAN_ATTENDANCE'] === 'Y' )
{
	$can[] = 'Take attendance';
}

if ( $connector['CAN_GRADES'] === 'Y' )
{
	$can[] = 'Enter grades, add and edit assignments and categories, post final grades';
}

$owner_permissions = TeacherMcpConnectorOwnerPermissions( $connector );

foreach ( $owner_permissions as $permission )
{
	$can[] = $permission['label'];
}

$owner_short = implode( ' and ', array_column( $owner_permissions, 'short' ) );

$hidden = '';

foreach ( $oauth as $key => $value )
{
	$hidden .= '<input type="hidden" name="' . TeacherMcpH( $key ) . '" value="' . TeacherMcpH( $value ) . '">';
}

$client_host = parse_url( $redirect_uri, PHP_URL_HOST );

TeacherMcpPage(
	'Connect Claude to RosarioSIS',
	'<form method="post" action="/plugins/Teacher_MCP/authorize.php">' . $hidden .
	'<input type="hidden" name="csrf" value="' . TeacherMcpH( $_SESSION['token'] ) . '">' .
	'<div class="body"><dl>' .
	'<dt>Connector</dt><dd><b>' . TeacherMcpH( $connector['TITLE'] ) . '</b></dd>' .
	'<dt>Acts as</dt><dd>' . ( $teachers ? '<ul><li>' . implode( '</li><li>', array_map( 'TeacherMcpH', $teachers ) ) . '</li></ul>' : ( $owner_permissions ? 'No teacher: ' . TeacherMcpH( $owner_short ) . ' only' : '<span class="err">No teacher</span>' ) ) . '</dd>' .
	'<dt>Claude can</dt><dd><ul><li>' . implode( '</li><li>', array_map( 'TeacherMcpH', $can ) ) . '</li></ul></dd>' .
	'<dt>Signed in as</dt><dd>' . TeacherMcpH( User( 'NAME' ) ) . '</dd>' .
	'</dl>' .
	'<p class="note">Claude (' . TeacherMcpH( $client_host ) . ') works with ' .
	( $teachers ? 'the same permissions these teachers have in RosarioSIS' .
		( $owner_permissions ? ', and with your permissions for ' . TeacherMcpH( $owner_short ) : '' ) :
		'your RosarioSIS permissions, for ' . TeacherMcpH( $owner_short ) . ' only' ) . '. ' .
	'Student information you let Claude read is sent to Anthropic. Disconnect at any time on the Claude connectors page in Next.</p></div>' .
	'<div class="actions"><button type="submit" name="decision" value="deny">Cancel</button>' .
	'<button type="submit" name="decision" value="allow" class="primary">Allow</button></div>' .
	'</form>'
);
