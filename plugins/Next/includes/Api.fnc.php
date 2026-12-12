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

	if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m )
		|| ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) )
	{
		NextApiSend( 400, [ 'error' => 'bad_date' ] );
	}

	return $date;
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
	];
}
