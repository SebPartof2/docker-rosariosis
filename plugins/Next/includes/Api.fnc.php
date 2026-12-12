<?php
/**
 * Next API helpers: response, request, session context
 *
 * @package Next plugin
 */

/**
 * Send a JSON response and exit
 *
 * @param int   $status HTTP status code.
 * @param array $body   Response body.
 */
function NextApiSend( $status, $body )
{
	global $next_api_sent;

	$next_api_sent = true;

	// Drop anything RosarioSIS printed (notices, HTML): it would corrupt the JSON.
	while ( ob_get_level() )
	{
		ob_end_clean();
	}

	http_response_code( $status );

	header( 'Content-Type: application/json; charset=utf-8' );
	header( 'Cache-Control: no-store' );
	header( 'X-Content-Type-Options: nosniff' );

	echo json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );

	exit;
}

/**
 * Check the CSRF token of a write request
 * Same token as RosarioSIS ($_SESSION['token']), sent in the X-CSRF-Token header.
 */
function NextApiCheckCsrf()
{
	$token = isset( $_SERVER['HTTP_X_CSRF_TOKEN'] ) ? (string) $_SERVER['HTTP_X_CSRF_TOKEN'] : '';

	if ( empty( $_SESSION['token'] )
		|| ! hash_equals( (string) $_SESSION['token'], $token ) )
	{
		NextApiSend( 403, [ 'error' => 'bad_csrf_token' ] );
	}
}

/**
 * Date request parameter, defaults to the (sim) date
 *
 * @param string $name Parameter name.
 *
 * @return string ISO date.
 */
function NextApiDateParam( $name )
{
	if ( ! isset( $_GET[ $name ] ) || $_GET[ $name ] === '' )
	{
		return DBDate();
	}

	$date = (string) $_GET[ $name ];

	if ( ! NextApiIsDate( $date ) )
	{
		NextApiSend( 400, [ 'error' => 'bad_date' ] );
	}

	return $date;
}

/**
 * Is the value a valid ISO date (YYYY-MM-DD)?
 *
 * @param string $date Value.
 *
 * @return bool
 */
function NextApiIsDate( $date )
{
	return is_string( $date )
		&& preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m )
		&& checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
}

/**
 * Integer request parameter
 *
 * @param string $name Parameter name.
 *
 * @return int 0 when missing.
 */
function NextApiIntParam( $name )
{
	return isset( $_GET[ $name ] ) ? (int) $_GET[ $name ] : 0;
}

/**
 * Answer with a JSON error when RosarioSIS stops the request on its own
 * (database error: db_show_error() prints HTML then exits).
 */
function NextApiShutdown()
{
	global $next_api_sent;

	if ( ! empty( $next_api_sent ) )
	{
		return;
	}

	$output = '';

	while ( ob_get_level() )
	{
		$output .= ob_get_clean();
	}

	if ( $output !== '' )
	{
		error_log( 'Next API: stopped with output: ' . mb_substr( strip_tags( $output ), 0, 500 ) );
	}

	if ( ! headers_sent() )
	{
		http_response_code( 500 );

		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Cache-Control: no-store' );
	}

	echo json_encode( [ 'error' => 'server_error' ] );
}

/**
 * Make sure school, year and marking period are set in the session
 * RosarioSIS sets them from its side menu (Side.php); a teacher who opens Next
 * right after logging in may not have loaded it yet.
 */
function NextApiEnsureContext()
{
	if ( ! UserSyear() )
	{
		$_SESSION['UserSyear'] = Config( 'SYEAR' );
	}

	if ( ! UserSchool() )
	{
		$schools = trim( (string) User( 'SCHOOLS' ), ',' );

		$_SESSION['UserSchool'] = $schools !== '' ? (int) explode( ',', $schools )[0] : 0;
	}

	if ( ! UserMP() )
	{
		$_SESSION['UserMP'] = GetCurrentMP( 'QTR', DBDate(), false );
	}
}

/**
 * Session payload: who is logged in, the context, the date and the CSRF token
 *
 * @return array
 */
function NextApiSession()
{
	$school = DBGet( "SELECT ID,TITLE,SHORT_NAME
		FROM schools
		WHERE ID='" . UserSchool() . "'
		AND SYEAR='" . UserSyear() . "'" );

	$mp = UserMP() ? DBGet( "SELECT MARKING_PERIOD_ID,TITLE,SHORT_NAME,START_DATE,END_DATE
		FROM school_marking_periods
		WHERE MARKING_PERIOD_ID='" . (int) UserMP() . "'" ) : [];

	return [
		'user' => [
			'staffId' => (int) User( 'STAFF_ID' ),
			'name' => User( 'NAME' ),
			'profile' => User( 'PROFILE' ),
		],
		'school' => $school ? [
			'id' => (int) $school[1]['ID'],
			'title' => $school[1]['TITLE'],
			'shortName' => $school[1]['SHORT_NAME'],
		] : null,
		'syear' => (int) UserSyear(),
		'markingPeriod' => $mp ? [
			'id' => (int) $mp[1]['MARKING_PERIOD_ID'],
			'title' => $mp[1]['TITLE'],
			'shortName' => $mp[1]['SHORT_NAME'],
			'startDate' => $mp[1]['START_DATE'],
			'endDate' => $mp[1]['END_DATE'],
		] : null,
		// DBDate() is the sim date when one is set.
		'today' => DBDate(),
		'csrfToken' => $_SESSION['token'],
		'menu' => NextApiMenu(),
	];
}

/**
 * The teacher's RosarioSIS menu: modules and the programs they may use
 * Built by RosarioSIS's own Menu.php (active modules, profile, permissions).
 * Next links these programs to the classic screens.
 *
 * @return array [ { id, title, items: [ { program, title } | { section } ] } ]
 */
function NextApiMenu()
{
	global $_ROSARIO, $RosarioModules;

	require 'Menu.php';

	$menu = [];

	foreach ( (array) $_ROSARIO['Menu'] as $module => $programs )
	{
		$items = [];

		foreach ( (array) $programs as $program => $title )
		{
			if ( $program === 'title' || $program === 'default' )
			{
				continue;
			}

			$title = trim( html_entity_decode( strip_tags( (string) $title ), ENT_QUOTES, 'UTF-8' ) );

			if ( is_numeric( $program ) )
			{
				// Section heading.
				$items[] = [ 'section' => $title ];

				continue;
			}

			$items[] = [ 'program' => $program, 'title' => $title ];
		}

		// Drop headings with no program below them.
		$items = array_values( array_filter( $items, function( $item, $i ) use ( $items )
		{
			return ! isset( $item['section'] )
				|| ( isset( $items[ $i + 1 ] ) && ! isset( $items[ $i + 1 ]['section'] ) );
		}, ARRAY_FILTER_USE_BOTH ) );

		if ( ! $items )
		{
			continue;
		}

		$menu[] = [
			'id' => $module,
			'title' => trim( html_entity_decode( strip_tags( (string) issetVal( $programs['title'], $module ) ), ENT_QUOTES, 'UTF-8' ) ),
			'items' => $items,
		];
	}

	return $menu;
}
